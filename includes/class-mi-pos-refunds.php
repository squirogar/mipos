<?php
/**
 * Mi_POS_Refunds
 *
 * Maneja la funcionalidad de devoluciones y cambios:
 *  - Buscar un pedido por número y ver qué cantidad de cada línea todavía
 *    se puede devolver (WooCommerce ya lleva la cuenta de cuánto se ha
 *    reembolsado previamente por línea, así que la usamos en vez de
 *    llevar nuestra propia cuenta aparte).
 *  - Procesar el reembolso: crea el registro real en WooCommerce, repone
 *    stock donde el cajero lo pida, y registra cómo se le devolvió el
 *    dinero al cliente, etiquetado con la sesión de caja activa.
 */

// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mi_POS_Refunds {

	const NAMESPACE_ = 'mi-pos/v1';

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		register_rest_route(
			self::NAMESPACE_,
			'/orders/search',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'search_order' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'number' => array(
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_,
			'/refund',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_refund' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'order_id' => array( 'required' => true ),
					'items'    => array( 'required' => true, 'type' => 'array' ),
					'payments' => array( 'required' => true, 'type' => 'array' ),
					'reason'   => array( 'required' => false ),
				),
			)
		);
	}

	public function check_permission() {
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Busca un pedido por su número. Acepta el número con o sin el "#"
	 * que suele mostrarse en el comprobante (ej. "#1234" o "1234").
	 *
	 * No se restringe a pedidos hechos por el POS: una tienda física
	 * normalmente acepta devoluciones sin importar si la compra se hizo
	 * en línea o en el mostrador.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function search_order( WP_REST_Request $request ) {
		$raw_number = (string) $request->get_param( 'number' );
		$order_id   = (int) preg_replace( '/[^0-9]/', '', $raw_number );

		if ( ! $order_id ) {
			return new WP_Error(
				'mi_pos_invalid_order_number',
				__( 'Ingresa un número de pedido válido.', 'mi-pos' ),
				array( 'status' => 400 )
			);
		}

		$order = wc_get_order( $order_id );

		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return new WP_Error(
				'mi_pos_order_not_found',
				__( 'No se encontró ningún pedido con ese número.', 'mi-pos' ),
				array( 'status' => 404 )
			);
		}

		if ( ! $order->has_status( 'completed' ) ) {
			return new WP_Error(
				'mi_pos_order_not_refundable',
				__( 'Solo se pueden devolver pedidos completados.', 'mi-pos' ),
				array( 'status' => 400 )
			);
		}

		$formatted = $this->format_order_for_refund( $order );

		if ( empty( $formatted['items'] ) ) {
			return new WP_Error(
				'mi_pos_order_fully_refunded',
				__( 'Este pedido ya fue devuelto por completo — no queda nada pendiente de reembolsar.', 'mi-pos' ),
				array( 'status' => 400 )
			);
		}

		return rest_ensure_response( $formatted );
	}

	/**
	 * Da forma al pedido y sus líneas para el flujo de devolución:
	 * cuánto se compró, cuánto ya se devolvió antes, y cuánto queda
	 * disponible para devolver ahora.
	 *
	 * @param WC_Order $order
	 * @return array
	 */
	private function format_order_for_refund( WC_Order $order ) {
		$items = array();

		foreach ( $order->get_items() as $item_id => $item ) {
			$product  = $item->get_product();
			$quantity = $item->get_quantity();

			// WooCommerce guarda las cantidades ya reembolsadas como
			// números NEGATIVOS — por eso el abs().
			$refunded_qty   = abs( (int) $order->get_qty_refunded_for_item( $item_id ) );
			$refundable_qty = max( 0, $quantity - $refunded_qty );

			if ( $refundable_qty <= 0 ) {
				continue; // Esta línea ya se devolvió por completo.
			}

			$line_total_incl_tax = (float) $item->get_total() + (float) $item->get_total_tax();
			$unit_price           = $quantity > 0 ? $line_total_incl_tax / $quantity : 0;

			$items[] = array(
				'item_id'        => $item_id,
				'product_id'     => $item->get_product_id(),
				'sku'            => $product ? $product->get_sku() : '',
				'name'           => $item->get_name(),
				'image_url'      => $product ? wp_get_attachment_image_url( $product->get_image_id(), 'thumbnail' ) : '',
				'quantity'       => $quantity,
				'refunded_qty'   => $refunded_qty,
				'refundable_qty' => $refundable_qty,
				'unit_price'     => mi_pos_round_price( $unit_price ),
				'manages_stock'  => $product ? $product->managing_stock() : false,
			);
		}

		return array(
			'order_id'             => $order->get_id(),
			'order_number'         => $order->get_order_number(),
			'date_created'         => $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d H:i' ) : '',
			'total'                => (float) $order->get_total(),
			'payment_method_title' => $order->get_payment_method_title(),
			'items'                => $items,
		);
	}

	/**
	 * Procesa un reembolso: valida los ítems y montos del lado del
	 * servidor (nunca confía en lo que calculó el navegador), crea el
	 * reembolso real en WooCommerce, repone stock donde corresponda, y
	 * registra cómo se le devolvió el dinero al cliente — etiquetado con
	 * la sesión de caja activa, para que el cierre de caja lo descuente
	 * del efectivo esperado si aplica.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_refund( WP_REST_Request $request ) {
		// No se puede devolver dinero sin una caja abierta — es una
		// operación de caja, igual que una venta.
		if ( ! Mi_POS_Cash_Session::is_open() ) {
			return new WP_Error(
				'mi_pos_no_open_session',
				__( 'Debes abrir la caja antes de procesar una devolución.', 'mi-pos' ),
				array( 'status' => 400 )
			);
		}

		$order_id = absint( $request->get_param( 'order_id' ) );
		$order    = wc_get_order( $order_id );

		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return new WP_Error(
				'mi_pos_order_not_found',
				__( 'No se encontró el pedido a devolver.', 'mi-pos' ),
				array( 'status' => 404 )
			);
		}

		// --- Paso 1: validar los ítems del lado del servidor ---
		$items = $this->normalize_refund_items( $order, $request->get_param( 'items' ) );

		if ( is_wp_error( $items ) ) {
			return $items;
		}

		// --- Paso 2: validar el desglose de pago (devolución del dinero) ---
		$payments = $this->normalize_refund_payments( $request->get_param( 'payments' ) );

		if ( is_wp_error( $payments ) ) {
			return $payments;
		}

		// Redondeamos aquí (no solo al final) porque dividir/multiplicar
		// por cantidades puede arrastrar un residuo microscópico de coma
		// flotante (ej. 100.00000000000001 en vez de 100) — WooCommerce
		// valida este monto sin ningún margen de tolerancia, así que ese
		// residuo por sí solo bastaría para que rechace la devolución con
		// "Invalid refund amount.".
		$refund_total = mi_pos_round_price( array_sum( wp_list_pluck( $items, 'refund_total_incl_tax' ) ) );
		$paid_total   = $payments['cash'] + $payments['card'] + $payments['transfer'];

		if ( abs( $refund_total - $paid_total ) > mi_pos_price_tolerance() ) {
			return new WP_Error(
				'mi_pos_refund_payment_mismatch',
				sprintf(
					/* translators: 1: monto a devolver, 2: monto registrado */
					__( 'El monto a devolver (%1$s) no coincide con lo registrado (%2$s).', 'mi-pos' ),
					wc_price( $refund_total ),
					wc_price( $paid_total )
				),
				array( 'status' => 400 )
			);
		}

		// Salvaguarda adicional: nunca pedir más de lo que WooCommerce
		// reconoce como disponible para devolver en este pedido (mismo
		// tipo de residuo de coma flotante podría hacer que nuestro
		// cálculo quede una fracción de centavo por encima).
		$remaining_refundable = (float) $order->get_remaining_refund_amount();
		$refund_total          = min( $refund_total, $remaining_refundable );

		// --- Paso 3: armar las líneas para wc_create_refund() ---
		$line_items = array();

		foreach ( $items as $item ) {
			$line_items[ $item['item_id'] ] = array(
				'qty'          => $item['refund_qty'],
				'refund_total' => $item['refund_total_excl_tax'],
				'refund_tax'   => $item['refund_tax'],
			);
		}

		$reason = sanitize_text_field( (string) $request->get_param( 'reason' ) );

		$refund = wc_create_refund(
			array(
				'amount'         => $refund_total,
				'reason'         => $reason,
				'order_id'       => $order_id,
				'line_items'     => $line_items,
				// No reversa el pago automáticamente vía la pasarela — el
				// dinero se devuelve en persona (efectivo/tarjeta/
				// transferencia), lo registramos nosotros manualmente abajo.
				'refund_payment' => false,
			)
		);


		if ( is_wp_error( $refund ) ) {
			return new WP_Error(
				'mi_pos_refund_failed',
				$refund->get_error_message(),
				array( 'status' => 400 )
			);
		}

		// --- Paso 4: reponer stock donde el cajero lo pidió ---
		foreach ( $items as $item ) {
			if ( $item['restock'] ) {
				$this->restock_item( $item['product_id'], $item['refund_qty'] );
			}
		}

		// --- Paso 5: registrar cómo se devolvió el dinero, y en qué sesión ---
		$open_session = Mi_POS_Cash_Session::get_open_session();

		$refund->update_meta_data( '_mi_pos_refund_cash_amount', $payments['cash'] );
		$refund->update_meta_data( '_mi_pos_refund_card_amount', $payments['card'] );
		$refund->update_meta_data( '_mi_pos_refund_transfer_amount', $payments['transfer'] );

		if ( $open_session ) {
			$refund->update_meta_data( '_mi_pos_cash_session_id', (int) $open_session->id );
		}

		$refund->save();

		$payment_parts = array();
		if ( $payments['cash'] > 0 ) {
			$payment_parts[] = sprintf( 'Efectivo: %s', wc_price( $payments['cash'] ) );
		}
		if ( $payments['card'] > 0 ) {
			$payment_parts[] = sprintf( 'Tarjeta: %s', wc_price( $payments['card'] ) );
		}
		if ( $payments['transfer'] > 0 ) {
			$payment_parts[] = sprintf( 'Transferencia: %s', wc_price( $payments['transfer'] ) );
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: monto, 2: desglose de pago */
				__( 'Devolución de %1$s realizada desde Mi POS. %2$s', 'mi-pos' ),
				wc_price( $refund_total ),
				implode( ' | ', $payment_parts )
			)
		);

		return rest_ensure_response(
			array(
				'success'   => true,
				'refund_id' => $refund->get_id(),
				'amount'    => mi_pos_round_price( $refund_total ),
			)
		);
	}

	/**
	 * Valida los ítems a devolver contra los datos REALES del pedido
	 * (nunca contra lo que mande el navegador), recalculando cuánto se
	 * puede devolver de cada línea justo en este momento.
	 *
	 * @param WC_Order $order
	 * @param mixed    $raw_items
	 * @return array|WP_Error
	 */
	private function normalize_refund_items( WC_Order $order, $raw_items ) {
		if ( ! is_array( $raw_items ) || empty( $raw_items ) ) {
			return new WP_Error(
				'mi_pos_empty_refund',
				__( 'Selecciona al menos un producto para devolver.', 'mi-pos' ),
				array( 'status' => 400 )
			);
		}

		$items = array();

		foreach ( $raw_items as $raw_item ) {
			$item_id = isset( $raw_item['item_id'] ) ? absint( $raw_item['item_id'] ) : 0;
			$qty     = isset( $raw_item['quantity'] ) ? absint( $raw_item['quantity'] ) : 0;
			$restock = ! empty( $raw_item['restock'] );

			$order_item = $order->get_item( $item_id );

			if ( ! $order_item || ! $qty ) {
				return new WP_Error(
					'mi_pos_invalid_refund_item',
					__( 'Uno de los productos a devolver no es válido.', 'mi-pos' ),
					array( 'status' => 400 )
				);
			}

			$original_qty   = $order_item->get_quantity();
			$refunded_qty    = abs( (int) $order->get_qty_refunded_for_item( $item_id ) );
			$refundable_qty = max( 0, $original_qty - $refunded_qty );

			if ( $qty > $refundable_qty ) {
				return new WP_Error(
					'mi_pos_refund_qty_exceeds_available',
					sprintf(
						/* translators: %s: nombre del producto */
						__( 'La cantidad a devolver de "%s" supera lo disponible (puede que ya se haya devuelto parte de este producto).', 'mi-pos' ),
						$order_item->get_name()
					),
					array( 'status' => 400 )
				);
			}

			$unit_total_excl_tax = $original_qty > 0 ? (float) $order_item->get_total() / $original_qty : 0;
			$unit_tax             = $original_qty > 0 ? (float) $order_item->get_total_tax() / $original_qty : 0;

			$refund_total_excl_tax = $unit_total_excl_tax * $qty;
			$refund_tax_total      = $unit_tax * $qty;

			// Desglose de impuesto por tasa (formato que espera wc_create_refund()).
			$item_taxes    = $order_item->get_taxes();
			$refund_tax    = array();
			$total_by_rate = isset( $item_taxes['total'] ) ? $item_taxes['total'] : array();

			foreach ( $total_by_rate as $rate_id => $tax_amount ) {
				$unit_rate_tax           = $original_qty > 0 ? (float) $tax_amount / $original_qty : 0;
				$refund_tax[ $rate_id ] = $unit_rate_tax * $qty;
			}

			$product = $order_item->get_product();

			$items[] = array(
				'item_id'               => $item_id,
				'product_id'            => $order_item->get_product_id(),
				'refund_qty'            => $qty,
				'restock'               => $restock && $product && $product->managing_stock(),
				'refund_total_excl_tax' => $refund_total_excl_tax,
				'refund_tax'            => $refund_tax,
				'refund_total_incl_tax' => $refund_total_excl_tax + $refund_tax_total,
			);
		}

		return $items;
	}

	/**
	 * Valida el desglose de cómo se le devolvió el dinero al cliente.
	 * A diferencia del pago de una venta, en un reembolso no existe el
	 * concepto de "vuelto" — cada método simplemente indica el monto
	 * exacto devuelto por ese medio.
	 *
	 * @param mixed $raw_payments
	 * @return array|WP_Error
	 */
	private function normalize_refund_payments( $raw_payments ) {
		if ( ! is_array( $raw_payments ) || empty( $raw_payments ) ) {
			return new WP_Error(
				'mi_pos_empty_refund_payments',
				__( 'Debes indicar cómo se le devolvió el dinero al cliente.', 'mi-pos' ),
				array( 'status' => 400 )
			);
		}

		$allowed_methods = array( 'cash', 'card', 'transfer' );
		$result           = array(
			'cash'     => 0.0,
			'card'     => 0.0,
			'transfer' => 0.0,
		);
		$seen_methods = array();

		foreach ( $raw_payments as $raw_payment ) {
			$method = isset( $raw_payment['method'] ) ? sanitize_key( $raw_payment['method'] ) : '';

			if ( ! in_array( $method, $allowed_methods, true ) ) {
				return new WP_Error(
					'mi_pos_invalid_refund_method',
					__( 'Uno de los métodos de devolución no es válido.', 'mi-pos' ),
					array( 'status' => 400 )
				);
			}

			if ( in_array( $method, $seen_methods, true ) ) {
				return new WP_Error(
					'mi_pos_duplicate_refund_method',
					__( 'Cada método solo puede usarse una vez.', 'mi-pos' ),
					array( 'status' => 400 )
				);
			}
			$seen_methods[] = $method;

			$amount = isset( $raw_payment['amount'] ) ? floatval( $raw_payment['amount'] ) : 0.0;

			if ( $amount <= 0 ) {
				return new WP_Error(
					'mi_pos_invalid_refund_amount',
					__( 'El monto de un método de devolución debe ser mayor a cero.', 'mi-pos' ),
					array( 'status' => 400 )
				);
			}

			$result[ $method ] = $amount;
		}

		return $result;
	}

	/**
	 * Repone stock de un producto (usa el helper nativo de WooCommerce,
	 * que hace el incremento con una consulta SQL directa — el mismo
	 * mecanismo que usa el núcleo de WooCommerce para evitar condiciones
	 * de carrera), y sincroniza su estado "agotado"/"en stock" después.
	 *
	 * @param int $product_id
	 * @param int $qty
	 */
	private function restock_item( $product_id, $qty ) {
		$product = wc_get_product( $product_id );

		if ( ! $product || ! $product->managing_stock() ) {
			return;
		}

		wc_update_product_stock( $product, $qty, 'increase' );
		wp_cache_delete( $product_id, 'post_meta' );

		$fresh_product = wc_get_product( $product_id );

		if ( ! $fresh_product ) {
			return;
		}

		$new_status = ( $fresh_product->get_stock_quantity() > 0 || $fresh_product->backorders_allowed() )
			? 'instock'
			: 'outofstock';

		if ( $fresh_product->get_stock_status() !== $new_status ) {
			$fresh_product->set_stock_status( $new_status );
			$fresh_product->save();
		}
	}
}