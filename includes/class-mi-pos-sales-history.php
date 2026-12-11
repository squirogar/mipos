<?php
/**
 * Mi_POS_Sales_History
 *
 * Endpoint de búsqueda del historial de ventas hechas por el POS (no
 * incluye ventas de la tienda online — mismo criterio que usan los
 * reportes: se identifican por tener la etiqueta de sesión de caja).
 *
 * Pensado como una alternativa simple a la pantalla "Pedidos" nativa de
 * WooCommerce, que resulta abrumadora para un cajero que solo necesita
 * consultar "¿qué se vendió y cuándo?".
 */

// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mi_POS_Sales_History {

	const NAMESPACE_ = 'mi-pos/v1';
	const PER_PAGE    = 20;

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		register_rest_route(
			self::NAMESPACE_,
			'/sales/search',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'search_sales' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);
	}

	public function check_permission() {
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Busca ventas del POS con los filtros dados. Todos los filtros son
	 * opcionales y se pueden combinar, excepto el número de pedido, que
	 * al usarse busca ese pedido específico directamente.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response
	 */
	public function search_sales( WP_REST_Request $request ) {
		$page         = max( 1, absint( $request->get_param( 'page' ) ) ?: 1 );
		$order_number = trim( (string) $request->get_param( 'order_number' ) );
		$product_term = trim( (string) $request->get_param( 'product' ) );
		$date_from    = sanitize_text_field( (string) $request->get_param( 'date_from' ) );
		$date_to      = sanitize_text_field( (string) $request->get_param( 'date_to' ) );

		// --- Caso especial: búsqueda directa por número de pedido ---
		if ( '' !== $order_number ) {
			$order_id = (int) preg_replace( '/[^0-9]/', '', $order_number );
			$order    = $order_id ? wc_get_order( $order_id ) : false;

			if ( ! $order || ! is_a( $order, 'WC_Order' ) || ! $this->order_is_pos_sale( $order ) ) {
				return rest_ensure_response(
					array(
						'sales'    => array(),
						'total'    => 0,
						'page'     => 1,
						'per_page' => self::PER_PAGE,
					)
				);
			}

			return rest_ensure_response(
				array(
					'sales'    => array( mi_pos_format_sale_for_display( $order ) ),
					'total'    => 1,
					'page'     => 1,
					'per_page' => self::PER_PAGE,
				)
			);
		}

		$query_args = array(
			'type'       => 'shop_order', // Excluye reembolsos, que comparten la misma etiqueta de sesión.
			'status'     => array( 'completed', 'refunded' ),
			'orderby'    => 'date',
			'order'      => 'DESC',
			'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery
				array(
					'key'     => '_mi_pos_cash_session_id',
					'compare' => 'EXISTS',
				),
			),
		);

		if ( '' !== $date_from || '' !== $date_to ) {
			$query_args['date_created'] = trim( $date_from ) . '...' . trim( $date_to );
		}

		// --- Búsqueda por producto/SKU ---
		// No existe una forma nativa de filtrar órdenes por el contenido
		// de sus líneas de forma abstraída entre almacenamiento clásico y
		// HPOS, así que se trae un lote acotado de candidatos y se filtra
		// en PHP. Para mantenerlo razonable, si no se especificó un rango
		// de fechas, se acota automáticamente a los últimos 90 días.
		if ( '' !== $product_term ) {
			if ( '' === $date_from && '' === $date_to ) {
				$query_args['date_created'] = '>' . ( time() - 90 * DAY_IN_SECONDS );
			}

			$query_args['limit'] = 500;

			$candidate_orders = wc_get_orders( $query_args );
			$matching_orders  = array_values(
				array_filter(
					$candidate_orders,
					function ( $order ) use ( $product_term ) {
						return $this->order_matches_product( $order, $product_term );
					}
				)
			);

			$total       = count( $matching_orders );
			$offset      = ( $page - 1 ) * self::PER_PAGE;
			$page_orders = array_slice( $matching_orders, $offset, self::PER_PAGE );
		} else {
			$query_args['limit']    = self::PER_PAGE;
			$query_args['page']     = $page;
			$query_args['paginate'] = true;

			$result      = wc_get_orders( $query_args );
			$page_orders = $result->orders;
			$total        = $result->total;
		}

		$sales = array_map( 'mi_pos_format_sale_for_display', $page_orders );

		return rest_ensure_response(
			array(
				'sales'    => $sales,
				'total'    => $total,
				'page'     => $page,
				'per_page' => self::PER_PAGE,
			)
		);
	}

	/**
	 * ¿Esta orden fue vendida a través del POS? Se identifica por tener
	 * la etiqueta de sesión de caja — el mismo criterio que usan los
	 * reportes, para que el historial sea consistente con ellos.
	 *
	 * @param WC_Order $order
	 * @return bool
	 */
	private function order_is_pos_sale( WC_Order $order ) {
		return '' !== $order->get_meta( '_mi_pos_cash_session_id' );
	}

	/**
	 * ¿Alguna línea de esta orden coincide con el término de búsqueda,
	 * por nombre de producto o SKU?
	 *
	 * @param WC_Order $order
	 * @param string   $term
	 * @return bool
	 */
	private function order_matches_product( WC_Order $order, $term ) {
		$term = mb_strtolower( $term );

		foreach ( $order->get_items() as $item ) {
			if ( false !== mb_strpos( mb_strtolower( $item->get_name() ), $term ) ) {
				return true;
			}

			$product = $item->get_product();

			if ( $product && false !== mb_strpos( mb_strtolower( $product->get_sku() ), $term ) ) {
				return true;
			}
		}

		return false;
	}
}