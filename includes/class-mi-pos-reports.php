<?php
/**
 * Mi_POS_Reports
 *
 * Calcula los reportes de período (últimas 7 o 30 SESIONES DE CAJA
 * cerradas, no días de calendario, tal como se definió para el reporte
 * diario) y expone el endpoint REST que consume la pantalla de Reportes.
 *
 * Incluye, además de lo esencial (ingresos, ganancia, desglose de pago):
 *  - Comparación con el período anterior (mismo número de sesiones,
 *    inmediatamente antes del rango actual).
 *  - Top 10 productos por unidades vendidas y por ingreso.
 *  - Unidades vendidas por marca y por categoría.
 *  - Ticket promedio.
 *  - Desempeño por cajero (sesiones, ventas e ingresos).
 */

// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mi_POS_Reports {

	const NAMESPACE_ = 'mi-pos/v1';

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		register_rest_route(
			self::NAMESPACE_,
			'/reports/period',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_period_report' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'count' => array(
						'required'          => true,
						'validate_callback' => function ( $value ) {
							return in_array( (int) $value, array( 7, 30 ), true );
						},
					),
				),
			)
		);
	}

	public function check_permission() {
		return current_user_can( 'manage_woocommerce' );
	}

	public function get_period_report( WP_REST_Request $request ) {
		$count = (int) $request->get_param( 'count' );

		return rest_ensure_response( $this->build_period_report( $count ) );
	}

	/**
	 * Construye el reporte de período completo. Público para que también
	 * lo reutilice la exportación a Excel.
	 *
	 * @param int $count 7 o 30 (cantidad de sesiones cerradas a incluir).
	 * @return array
	 */
	public function build_period_report( $count ) {
		$sessions          = $this->get_recent_closed_sessions( $count, 0 );
		$previous_sessions = $this->get_recent_closed_sessions( $count, $count );

		$current  = $this->aggregate_sessions( $sessions );
		$previous = $this->aggregate_sessions( $previous_sessions );

		return array(
			'requested_count'        => $count,
			'session_count'          => count( $sessions ),
			'previous_session_count' => count( $previous_sessions ),
			'total_income'           => $current['total_income'],
			'total_cogs'             => $current['total_cogs'],
			'total_profit'           => $current['total_profit'],
			'total_cash'             => $current['total_cash'],
			'total_card'             => $current['total_card'],
			'total_transfer'         => $current['total_transfer'],
			'order_count'            => $current['order_count'],
			'average_ticket'         => $current['order_count'] > 0
				? mi_pos_round_price( $current['total_income'] / $current['order_count'] )
				: 0,
			'income_change_pct'      => $this->percent_change( $previous['total_income'], $current['total_income'] ),
			'profit_change_pct'      => $this->percent_change( $previous['total_profit'], $current['total_profit'] ),
			'top_products_by_qty'     => $current['top_products_by_qty'],
			'top_products_by_revenue' => $current['top_products_by_revenue'],
			'by_brand'               => $current['by_brand'],
			'by_category'            => $current['by_category'],
			'by_cashier'             => $current['by_cashier'],
		);
	}

	/**
	 * Cambio porcentual entre dos valores. Null si no hay base de
	 * comparación (período anterior en cero o inexistente) — evitamos
	 * mostrar un "+infinito%" sin sentido.
	 *
	 * @param float $old
	 * @param float $new
	 * @return float|null
	 */
	private function percent_change( $old, $new ) {
		if ( 0.0 === (float) $old ) {
			return null;
		}

		return round( ( ( $new - $old ) / $old ) * 100, 1 );
	}

	/**
	 * Trae las últimas $count sesiones CERRADAS, saltando $offset — así
	 * el mismo método sirve tanto para el período actual (offset 0) como
	 * para el período de comparación inmediatamente anterior.
	 *
	 * @param int $count
	 * @param int $offset
	 * @return array
	 */
	private function get_recent_closed_sessions( $count, $offset = 0 ) {
		global $wpdb;
		$table = Mi_POS_Cash_Session::table_name();

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = 'closed' ORDER BY closed_at DESC LIMIT %d OFFSET %d",
				$count,
				$offset
			)
		);
	}

	/**
	 * Agrega los totales de un conjunto de sesiones de caja: ingresos,
	 * costo, ganancia, desglose de pago, top productos, marca, categoría
	 * y desempeño por cajero.
	 *
	 * @param array $sessions
	 * @return array
	 */
	private function aggregate_sessions( array $sessions ) {
		$result = array(
			'total_income'   => 0.0,
			'total_cogs'     => 0.0,
			'total_profit'   => 0.0,
			'total_cash'     => 0.0,
			'total_card'     => 0.0,
			'total_transfer' => 0.0,
			'order_count'    => 0,
			'top_products_by_qty'     => array(),
			'top_products_by_revenue' => array(),
			'by_brand'       => array(),
			'by_category'    => array(),
			'by_cashier'     => array(),
		);

		if ( empty( $sessions ) ) {
			return $result;
		}

		$session_ids        = wp_list_pluck( $sessions, 'id' );
		$cashier_by_session = array();
		$by_cashier         = array();

		foreach ( $sessions as $session ) {
			$cashier_by_session[ $session->id ] = $session->cashier_name;

			if ( ! isset( $by_cashier[ $session->cashier_name ] ) ) {
				$by_cashier[ $session->cashier_name ] = array(
					'cashier_name'  => $session->cashier_name,
					'session_count' => 0,
					'order_count'   => 0,
					'total_income'  => 0.0,
				);
			}
			$by_cashier[ $session->cashier_name ]['session_count']++;
		}

		$orders = wc_get_orders(
			array(
				'type'       => 'shop_order', // Excluye 'shop_order_refund': ambos comparten la misma meta de sesión.
				'limit'      => -1,
				'status'     => array( 'completed', 'refunded' ), // 'refunded': WooCommerce cambia el estado automáticamente al reembolsar el 100% — sigue siendo una venta real de esa sesión.
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array(
						'key'     => '_mi_pos_cash_session_id',
						'value'   => $session_ids,
						'compare' => 'IN',
					),
				),
			)
		);

		$brand_taxonomy  = class_exists( 'Mi_POS_Settings' ) ? Mi_POS_Settings::get_brand_taxonomy() : '';
		$products_by_id  = array();
		$qty_by_brand    = array();
		$qty_by_category = array();

		foreach ( $orders as $order ) {
			$session_id   = (int) $order->get_meta( '_mi_pos_cash_session_id' );
			$cashier_name = isset( $cashier_by_session[ $session_id ] ) ? $cashier_by_session[ $session_id ] : __( 'Desconocido', 'mi-pos' );

			$order_total    = (float) $order->get_total();
			$order_cash     = (float) $order->get_meta( '_mi_pos_payment_cash_amount' );
			$order_card     = (float) $order->get_meta( '_mi_pos_payment_card_amount' );
			$order_transfer = (float) $order->get_meta( '_mi_pos_payment_transfer_amount' );

			$result['total_income']   += $order_total;
			$result['total_cash']     += $order_cash;
			$result['total_card']     += $order_card;
			$result['total_transfer'] += $order_transfer;
			$result['order_count']++;

			if ( method_exists( $order, 'get_cogs_total_value' ) ) {
				$result['total_cogs'] += (float) $order->get_cogs_total_value();
			}

			if ( ! isset( $by_cashier[ $cashier_name ] ) ) {
				$by_cashier[ $cashier_name ] = array(
					'cashier_name'  => $cashier_name,
					'session_count' => 0,
					'order_count'   => 0,
					'total_income'  => 0.0,
				);
			}
			$by_cashier[ $cashier_name ]['order_count']++;
			$by_cashier[ $cashier_name ]['total_income'] += $order_total;

			foreach ( $order->get_items() as $item ) {
				$product_id = $item->get_product_id();
				$product    = $item->get_product();
				$quantity   = $item->get_quantity();

				$line_total_incl_tax = (float) $item->get_total() + (float) $item->get_total_tax();

				if ( ! isset( $products_by_id[ $product_id ] ) ) {
					$products_by_id[ $product_id ] = array(
						'product_id' => $product_id,
						'sku'        => $product ? $product->get_sku() : '',
						'name'       => $item->get_name(),
						'quantity'   => 0,
						'revenue'    => 0.0,
					);
				}
				$products_by_id[ $product_id ]['quantity'] += $quantity;
				$products_by_id[ $product_id ]['revenue']  += $line_total_incl_tax;

				if ( $brand_taxonomy && $product ) {
					$brand_names = wp_get_post_terms( $product_id, $brand_taxonomy, array( 'fields' => 'names' ) );
					foreach ( $brand_names as $brand_name ) {
						if ( ! isset( $qty_by_brand[ $brand_name ] ) ) {
							$qty_by_brand[ $brand_name ] = 0;
						}
						$qty_by_brand[ $brand_name ] += $quantity;
					}
				}

				if ( $product ) {
					$category_names = wp_get_post_terms( $product_id, 'product_cat', array( 'fields' => 'names' ) );
					foreach ( $category_names as $category_name ) {
						if ( ! isset( $qty_by_category[ $category_name ] ) ) {
							$qty_by_category[ $category_name ] = 0;
						}
						$qty_by_category[ $category_name ] += $quantity;
					}
				}
			}
		}

		$result['total_profit'] = $result['total_income'] - $result['total_cogs'];

		$by_qty = array_values( $products_by_id );
		usort(
			$by_qty,
			function ( $a, $b ) {
				return $b['quantity'] <=> $a['quantity'];
			}
		);
		$result['top_products_by_qty'] = array_slice( $by_qty, 0, 10 );

		$by_revenue = array_values( $products_by_id );
		usort(
			$by_revenue,
			function ( $a, $b ) {
				return $b['revenue'] <=> $a['revenue'];
			}
		);
		$result['top_products_by_revenue'] = array_slice( $by_revenue, 0, 10 );

		$result['by_brand']    = $this->sort_kv_desc( $qty_by_brand );
		$result['by_category'] = $this->sort_kv_desc( $qty_by_category );
		$result['by_cashier']  = array_values( $by_cashier );

		$result['total_income']   = mi_pos_round_price( $result['total_income'] );
		$result['total_cogs']     = mi_pos_round_price( $result['total_cogs'] );
		$result['total_profit']   = mi_pos_round_price( $result['total_profit'] );
		$result['total_cash']     = mi_pos_round_price( $result['total_cash'] );
		$result['total_card']     = mi_pos_round_price( $result['total_card'] );
		$result['total_transfer'] = mi_pos_round_price( $result['total_transfer'] );

		return $result;
	}

	/**
	 * Convierte un mapa nombre => cantidad en una lista ordenada
	 * descendente por cantidad, lista para pintar en una tabla.
	 *
	 * @param array $map
	 * @return array
	 */
	private function sort_kv_desc( array $map ) {
		$rows = array();

		foreach ( $map as $name => $quantity ) {
			$rows[] = array(
				'name'     => $name,
				'quantity' => $quantity,
			);
		}

		usort(
			$rows,
			function ( $a, $b ) {
				return $b['quantity'] <=> $a['quantity'];
			}
		);

		return $rows;
	}
}