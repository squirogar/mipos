<?php
/**
 * Mi_POS_Checkout
 *
 * Registra el endpoint que recibe el carrito completo (armado en el
 * navegador, ver assets/js/cart.js) y crea una orden real de WooCommerce.
 *
 * GARANTÍA DE STOCK, SIN DEPENDER DE NINGÚN PLUGIN EXTERNO:
 *
 * El descuento de stock se hace con una consulta SQL condicional y
 * atómica:
 *
 *   UPDATE wp_postmeta
 *   SET meta_value = meta_value - [cantidad]
 *   WHERE post_id = [id] AND meta_key = '_stock' AND meta_value >= [cantidad]
 *
 * La condición "AND meta_value >= [cantidad]" es la pieza clave: la base
 * de datos solo aplica el descuento si en ESE PRECISO INSTANTE hay stock
 * suficiente, y todo ocurre en una sola operación indivisible de MySQL.
 * Esto elimina por completo la ventana de tiempo entre "verificar stock"
 * y "descontar stock" que existiría si lo hiciéramos como dos pasos
 * separados (leer en PHP, comparar, luego guardar) — que es justamente
 * lo que permitiría a dos cajas vendiendo al mismo tiempo terminar con
 * stock negativo.
 *
 * Flujo:
 *  1. Validación de forma del payload (normalize_items).
 *  2. Chequeo informativo de stock (para dar un mensaje claro y agrupado
 *     si algo obviamente no alcanza, sin tocar la base de datos todavía).
 *  3. Reserva atómica real (reserve_stock) — la única fuente de verdad.
 *     Si por una condición de carrera algo falla aquí a pesar de haber
 *     pasado el paso 2, se revierte todo lo ya reservado y se aborta.
 *  4. Creación de la orden de WooCommerce, marcada para no volver a
 *     descontar el stock (ya lo hicimos nosotros en el paso 3).
 *
 * NOTA: esto asume que el stock de los productos se guarda en la forma
 * estándar de WooCommerce (post meta '_stock'). Si en el futuro se activa
 * el almacenamiento de productos en tablas propias (feature en beta de
 * WooCommerce, distinto del HPOS de órdenes), esta consulta habría que
 * adaptarla a esa tabla.
 */

// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mi_POS_Checkout {

	const NAMESPACE_ = 'mi-pos/v1';

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		register_rest_route(
			self::NAMESPACE_,
			'/checkout',
			array(
				'methods'             => WP_REST_Server::CREATABLE, // POST
				'callback'            => array( $this, 'create_order' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'items' => array(
						'required'          => true,
						'type'              => 'array',
						'validate_callback' => function ( $value ) {
							return is_array( $value ) && count( $value ) > 0;
						},
					),
					'payments' => array(
						'required'          => true,
						'type'              => 'array',
						'validate_callback' => function ( $value ) {
							return is_array( $value ) && count( $value ) > 0;
						},
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_,
			'/calculate-total',
			array(
				'methods'             => WP_REST_Server::CREATABLE, // POST
				'callback'            => array( $this, 'get_calculated_total' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'items' => array(
						'required'          => true,
						'type'              => 'array',
						'validate_callback' => function ( $value ) {
							return is_array( $value ) && count( $value ) > 0;
						},
					),
				),
			)
		);
	}

	public function check_permission() {
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Callback de /calculate-total: calcula subtotal, impuesto y total real
	 * para el carrito actual, ANTES de abrir el modal de pago. Así el
	 * cajero cobra el monto correcto incluyendo impuesto, en vez de basarse
	 * en el total (sin impuesto) que se muestra mientras arma el carrito.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_calculated_total( WP_REST_Request $request ) {
		$raw_items = $request->get_param( 'items' );

		$items = $this->normalize_items( $raw_items );

		if ( is_wp_error( $items ) ) {
			return $items;
		}

		return rest_ensure_response( $this->compute_total( $items ) );
	}

	/**
	 * Callback principal del checkout.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_order( WP_REST_Request $request ) {
		// --- Paso 0: no se puede vender sin una caja abierta ---
		if ( class_exists( 'Mi_POS_Cash_Session' ) && ! Mi_POS_Cash_Session::is_open() ) {
			return new WP_Error(
				'mi_pos_no_open_session',
				__( 'Debes abrir la caja antes de realizar una venta.', 'mi-pos' ),
				array( 'status' => 400 )
			);
		}

		$raw_items    = $request->get_param( 'items' );
		$raw_payments = $request->get_param( 'payments' );

		// --- Paso 1: normalizar y validar la forma básica del payload ---
		$items = $this->normalize_items( $raw_items );

		if ( is_wp_error( $items ) ) {
			return $items;
		}

		$payments = $this->normalize_payments( $raw_payments );

		if ( is_wp_error( $payments ) ) {
			return $payments;
		}

		// --- Paso 2: el total pagado debe cuadrar con el total de la venta ---
		$payment_check = $this->validate_payment_total( $items, $payments );

		if ( is_wp_error( $payment_check ) ) {
			return $payment_check;
		}

		// --- Paso 3: chequeo informativo de stock (rápido, sin escribir nada) ---
		$precheck = $this->precheck_stock( $items );

		if ( is_wp_error( $precheck ) ) {
			return $precheck;
		}

		// --- Paso 4: reserva atómica real (fuente de verdad) ---
		$reserved = $this->reserve_stock( $items );

		if ( is_wp_error( $reserved ) ) {
			return $reserved;
		}

		// --- Paso 5: crear la orden de WooCommerce ---
		$order = $this->create_woocommerce_order( $items, $payments );

		if ( is_wp_error( $order ) ) {
			// Si la orden falló después de reservar el stock, hay que
			// devolver ese stock reservado — si no, quedaría descontado
			// sin que exista ninguna orden real que lo respalde.
			$this->release_stock( $reserved );
			return $order;
		}

		return rest_ensure_response(
			array(
				'success'      => true,
				'order_id'     => $order->get_id(),
				'order_number' => $order->get_order_number(),
				'total'        => $order->get_total(),
				'change'       => $payments['cash_change'],
			)
		);
	}

	/**
	 * Sanea y valida la estructura de cada ítem recibido desde cart.js.
	 * cart.js envía cada ítem como:
	 *   { product_id, quantity, price?, reason? }
	 * `price` y `reason` son opcionales: solo vienen presentes si el
	 * cajero modificó manualmente el precio de venta de esa línea (ej.
	 * producto dañado). Si `price` viene, `reason` es obligatorio.
	 *
	 * @param mixed $raw_items
	 * @return array|WP_Error
	 */
	private function normalize_items( $raw_items ) {
		if ( ! is_array( $raw_items ) || empty( $raw_items ) ) {
			return new WP_Error(
				'mi_pos_empty_cart',
				__( 'El carrito está vacío.', 'mi-pos' ),
				array( 'status' => 400 )
			);
		}

		$items = array();

		foreach ( $raw_items as $raw_item ) {
			$product_id = isset( $raw_item['product_id'] ) ? absint( $raw_item['product_id'] ) : 0;
			$quantity   = isset( $raw_item['quantity'] ) ? absint( $raw_item['quantity'] ) : 0;

			if ( ! $product_id || ! $quantity ) {
				return new WP_Error(
					'mi_pos_invalid_item',
					__( 'Uno de los productos del carrito tiene datos inválidos.', 'mi-pos' ),
					array( 'status' => 400 )
				);
			}

			$normalized = array(
				'product_id'    => $product_id,
				'quantity'      => $quantity,
				'custom_price'  => null,
				'reason'        => '',
			);

			// El precio manual es opcional: solo lo procesamos si viene presente.
			if ( isset( $raw_item['price'] ) && '' !== $raw_item['price'] && null !== $raw_item['price'] ) {
				$custom_price = floatval( $raw_item['price'] );

				if ( $custom_price <= 0 ) {
					return new WP_Error(
						'mi_pos_invalid_price',
						__( 'El precio modificado debe ser mayor a cero.', 'mi-pos' ),
						array( 'status' => 400 )
					);
				}

				$reason = isset( $raw_item['reason'] ) ? sanitize_text_field( $raw_item['reason'] ) : '';

				if ( '' === trim( $reason ) ) {
					return new WP_Error(
						'mi_pos_missing_reason',
						__( 'Debes indicar un motivo si modificas el precio de un producto.', 'mi-pos' ),
						array( 'status' => 400 )
					);
				}

				$normalized['custom_price'] = $custom_price;
				$normalized['reason']       = $reason;
			}

			$items[] = $normalized;
		}

		return $items;
	}

	/**
	 * Sanea y valida el desglose de métodos de pago enviado por cart.js.
	 *
	 * Formato esperado (cada método aparece como mucho una vez):
	 *   [
	 *     { method: 'card',     amount: 20000 },
	 *     { method: 'transfer', amount: 10000 },
	 *     { method: 'cash',     amount: 30000, received: 50000 },
	 *   ]
	 *
	 * Para 'cash', `amount` es lo que ese método debe cubrir de la venta, y
	 * `received` es el dinero físico que entregó el cliente (siempre debe
	 * ser mayor o igual a `amount`; la diferencia es el vuelto).
	 *
	 * @param mixed $raw_payments
	 * @return array|WP_Error Mapa con 'cash', 'card', 'transfer', 'cash_received', 'cash_change'.
	 */
	private function normalize_payments( $raw_payments ) {
		if ( ! is_array( $raw_payments ) || empty( $raw_payments ) ) {
			return new WP_Error(
				'mi_pos_empty_payments',
				__( 'Debes indicar al menos un método de pago.', 'mi-pos' ),
				array( 'status' => 400 )
			);
		}

		$allowed_methods = array( 'cash', 'card', 'transfer' );

		$result = array(
			'cash'          => 0.0,
			'card'          => 0.0,
			'transfer'      => 0.0,
			'cash_received' => 0.0,
			'cash_change'   => 0.0,
		);

		$seen_methods = array();

		foreach ( $raw_payments as $raw_payment ) {
			$method = isset( $raw_payment['method'] ) ? sanitize_key( $raw_payment['method'] ) : '';

			if ( ! in_array( $method, $allowed_methods, true ) ) {
				return new WP_Error(
					'mi_pos_invalid_payment_method',
					__( 'Uno de los métodos de pago no es válido.', 'mi-pos' ),
					array( 'status' => 400 )
				);
			}

			if ( in_array( $method, $seen_methods, true ) ) {
				return new WP_Error(
					'mi_pos_duplicate_payment_method',
					__( 'Cada método de pago solo puede usarse una vez por venta.', 'mi-pos' ),
					array( 'status' => 400 )
				);
			}
			$seen_methods[] = $method;

			$amount = isset( $raw_payment['amount'] ) ? floatval( $raw_payment['amount'] ) : 0.0;

			if ( $amount <= 0 ) {
				return new WP_Error(
					'mi_pos_invalid_payment_amount',
					__( 'El monto de un método de pago debe ser mayor a cero.', 'mi-pos' ),
					array( 'status' => 400 )
				);
			}

			if ( 'cash' === $method ) {
				$received = isset( $raw_payment['received'] ) ? floatval( $raw_payment['received'] ) : 0.0;

				if ( $received < $amount ) {
					return new WP_Error(
						'mi_pos_insufficient_cash_received',
						__( 'El efectivo recibido no puede ser menor al monto que cubre.', 'mi-pos' ),
						array( 'status' => 400 )
					);
				}

				$result['cash']          = $amount;
				$result['cash_received'] = $received;
				$result['cash_change']   = mi_pos_round_price( $received - $amount );
			} else {
				$result[ $method ] = $amount;
			}
		}

		return $result;
	}

	/**
	 * Calcula subtotal, impuesto y total real de un conjunto de ítems,
	 * usando las tasas de impuesto configuradas en WooCommerce para cada
	 * producto (WC_Tax) — la misma fuente de verdad que usará
	 * $order->calculate_totals() más adelante, para que ambos números
	 * siempre coincidan.
	 *
	 * @param array $items
	 * @return array{subtotal: float, tax: float, total: float}
	 */
	private function compute_total( array $items ) {
		$prices_include_tax = wc_prices_include_tax();
		$tax_enabled        = wc_tax_enabled();

		$subtotal = 0.0;
		$tax      = 0.0;

		foreach ( $items as $item ) {
			$product = wc_get_product( $item['product_id'] );

			if ( ! $product ) {
				continue; // precheck_stock()/validate_stock() reportan esto con detalle.
			}

			$unit_price    = null !== $item['custom_price'] ? $item['custom_price'] : (float) $product->get_price();
			$line_subtotal = $unit_price * $item['quantity'];

			if ( $tax_enabled && $product->is_taxable() ) {
				$tax_rates = WC_Tax::get_rates( $product->get_tax_class() );

				if ( ! empty( $tax_rates ) ) {
					$line_taxes = WC_Tax::calc_tax( $line_subtotal, $tax_rates, $prices_include_tax );
					$tax       += array_sum( $line_taxes );
				}
			}

			$subtotal += $line_subtotal;
		}

		// Si los precios del catálogo YA incluyen impuesto, el subtotal
		// calculado arriba ya es el total final (el impuesto es solo
		// informativo, la parte del precio que corresponde a impuesto).
		// Si los precios son SIN impuesto, hay que sumarlo aparte.
		$total = $prices_include_tax ? $subtotal : ( $subtotal + $tax );

		return array(
			'subtotal' => mi_pos_round_price( $subtotal ),
			'tax'      => mi_pos_round_price( $tax ),
			'total'    => mi_pos_round_price( $total ),
		);
	}

	/**
	 * Verifica que la suma de los métodos de pago coincida exactamente con
	 * el valor real de la venta (subtotal + impuesto, calculado del lado
	 * del servidor con compute_total() — nunca se confía en ningún total
	 * que mande el navegador).
	 *
	 * @param array $items
	 * @param array $payments
	 * @return true|WP_Error
	 */
	private function validate_payment_total( array $items, array $payments ) {
		$calc           = $this->compute_total( $items );
		$expected_total = $calc['total'];
		$paid_total     = $payments['cash'] + $payments['card'] + $payments['transfer'];

		if ( abs( $expected_total - $paid_total ) > mi_pos_price_tolerance() ) {
			return new WP_Error(
				'mi_pos_payment_mismatch',
				sprintf(
					/* translators: 1: total pagado, 2: total de la venta */
					__( 'El monto pagado (%1$s) no coincide con el total de la venta (%2$s).', 'mi-pos' ),
					wc_price( $paid_total ),
					wc_price( $expected_total )
				),
				array(
					'status'         => 400,
					'expected_total' => $expected_total,
					'paid_total'     => $paid_total,
				)
			);
		}

		return true;
	}

	/**
	 * Chequeo rápido e informativo (NO atómico, NO es la garantía real).
	 * Su único propósito es dar un mensaje claro y agrupado por producto
	 * en el caso común (el carrito pide más de lo que hay, sin ninguna
	 * condición de carrera de por medio), evitando llegar hasta la reserva
	 * atómica solo para enterarnos ítem por ítem.
	 *
	 * @param array $items
	 * @return true|WP_Error
	 */
	private function precheck_stock( array $items ) {
		$insufficient = array();

		foreach ( $items as $item ) {
			$product = wc_get_product( $item['product_id'] );

			if ( ! $product || 'publish' !== $product->get_status() ) {
				return new WP_Error(
					'mi_pos_product_not_found',
					sprintf(
						/* translators: %d: product ID */
						__( 'El producto con ID %d ya no existe o no está disponible.', 'mi-pos' ),
						$item['product_id']
					),
					array( 'status' => 400 )
				);
			}

			if ( ! $product->managing_stock() ) {
				continue;
			}

			$available = $product->get_stock_quantity();

			if ( null !== $available && $item['quantity'] > $available ) {
				$insufficient[] = array(
					'product_id' => $product->get_id(),
					'name'       => $product->get_name(),
					'requested'  => $item['quantity'],
					'available'  => $available,
				);
			}
		}

		if ( ! empty( $insufficient ) ) {
			return new WP_Error(
				'mi_pos_insufficient_stock',
				__( 'No hay stock suficiente para uno o más productos.', 'mi-pos' ),
				array(
					'status' => 400,
					'items'  => $insufficient,
				)
			);
		}

		return true;
	}

	/**
	 * LA GARANTÍA REAL: reserva (descuenta) el stock de cada producto de
	 * forma atómica y condicional. Si algún producto falla, revierte todo
	 * lo ya reservado en esta misma petición antes de responder con error.
	 *
	 * @param array $items
	 * @return array|WP_Error Mapa [product_id => cantidad reservada] en éxito.
	 */
	private function reserve_stock( array $items ) {
		global $wpdb;

		$reserved = array();

		foreach ( $items as $item ) {
			$product = wc_get_product( $item['product_id'] );

			if ( ! $product || ! $product->managing_stock() ) {
				continue; // No administra stock: nada que reservar para este ítem.
			}

			$product_id = $product->get_id();
			$quantity   = $item['quantity'];

			// La consulta clave: solo resta si "meta_value >= quantity" es
			// cierto EN EL MOMENTO EXACTO en que MySQL ejecuta la fila.
			$updated_rows = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->postmeta}
					 SET meta_value = meta_value - %d
					 WHERE post_id = %d
					   AND meta_key = '_stock'
					   AND meta_value >= %d",
					$quantity,
					$product_id,
					$quantity
				)
			);

			if ( 1 !== (int) $updated_rows ) {
				// No se pudo reservar: o no había fila de stock, o el
				// stock disponible ya no alcanzaba en este instante.
				$this->release_stock( $reserved );

				// Releemos el stock real (post-intento) para dar un
				// mensaje preciso de cuánto queda ahora mismo.
				wp_cache_delete( $product_id, 'post_meta' );
				$fresh_product = wc_get_product( $product_id );

				return new WP_Error(
					'mi_pos_insufficient_stock',
					__( 'El stock cambió justo ahora para uno de los productos. Ajusta el carrito e intenta de nuevo.', 'mi-pos' ),
					array(
						'status' => 409,
						'items'  => array(
							array(
								'product_id' => $product_id,
								'name'       => $fresh_product ? $fresh_product->get_name() : '',
								'requested'  => $quantity,
								'available'  => $fresh_product ? $fresh_product->get_stock_quantity() : 0,
							),
						),
					)
				);
			}

			// Invalidamos la caché de este producto: la consulta directa
			// no pasa por el ciclo normal de guardado de WordPress/WC, así
			// que hay que limpiar a mano para que el resto del request (y
			// futuras peticiones) vean el stock real actualizado.
			wp_cache_delete( $product_id, 'post_meta' );

			// La resta atómica solo tocó el NÚMERO de stock (_stock).
			// WooCommerce usa un campo aparte, _stock_status
			// ('instock'/'outofstock'), para decidir si el producto se
			// muestra como agotado — hay que sincronizarlo a mano, o el
			// producto seguiría viéndose "In stock" aunque ya esté en 0.
			$this->sync_stock_status( $product_id );

			$reserved[ $product_id ] = $quantity;
		}

		return $reserved;
	}

	/**
	 * Revierte una reserva de stock (le devuelve las unidades al producto).
	 * Se usa si algún ítem posterior falla, o si la creación de la orden
	 * falla después de haber reservado stock exitosamente.
	 *
	 * @param array $reserved Mapa [product_id => cantidad] a devolver.
	 */
	private function release_stock( array $reserved ) {
		global $wpdb;

		foreach ( $reserved as $product_id => $quantity ) {
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->postmeta}
					 SET meta_value = meta_value + %d
					 WHERE post_id = %d AND meta_key = '_stock'",
					$quantity,
					$product_id
				)
			);

			wp_cache_delete( $product_id, 'post_meta' );
			$this->sync_stock_status( $product_id );
		}
	}

	/**
	 * Sincroniza la etiqueta _stock_status ('instock' / 'outofstock') con
	 * el número real de _stock, después de una resta o reversión atómica.
	 *
	 * Se relee el producto DESPUÉS de limpiar la caché (para obtener el
	 * número ya actualizado por la consulta SQL directa), y se usa el
	 * método nativo de WooCommerce ($product->save()) para persistir el
	 * cambio — esto además sincroniza automáticamente cachés y tablas
	 * internas relacionadas (ej. wc_product_meta_lookup), en vez de que
	 * nosotros tengamos que replicar esa lógica a mano.
	 *
	 * @param int $product_id
	 */
	private function sync_stock_status( $product_id ) {
		$product = wc_get_product( $product_id );

		if ( ! $product ) {
			return;
		}

		$stock_quantity = $product->get_stock_quantity();

		$new_status = ( $stock_quantity > 0 || $product->backorders_allowed() )
			? 'instock'
			: 'outofstock';

		if ( $product->get_stock_status() !== $new_status ) {
			$product->set_stock_status( $new_status );
			$product->save();
		}
	}

	/**
	 * Crea la orden de WooCommerce a partir de los ítems ya reservados y el
	 * desglose de pagos ya validado.
	 *
	 * Importante: como el stock YA fue descontado por reserve_stock(), se
	 * marca la orden con '_order_stock_reduced' = 'yes' para que
	 * WooCommerce no intente descontarlo de nuevo al cambiar el estado a
	 * "completed" (lo cual causaría un doble descuento).
	 *
	 * El desglose de pagos se guarda como metadatos individuales por
	 * método (pensado para los reportes de ventas: poder sumar "todo lo
	 * cobrado por tarjeta" es una consulta directa, sin tener que leer y
	 * decodificar JSON en cada orden), además de una nota legible en la
	 * orden y un título de método de pago descriptivo (ej. "Efectivo +
	 * Tarjeta") para verlo de un vistazo en el admin.
	 *
	 * @param array $items
	 * @param array $payments
	 * @return WC_Order|WP_Error
	 */
	private function create_woocommerce_order( array $items, array $payments ) {
		$order = null;

		try {
			$order = wc_create_order();

			if ( is_wp_error( $order ) ) {
				throw new Exception( $order->get_error_message() );
			}

			$prices_include_tax = wc_prices_include_tax();

			foreach ( $items as $item ) {
				$product = wc_get_product( $item['product_id'] );

				// Precio de catálogo, calculado del lado del servidor (nunca
				// se confía en un "precio original" que mande el navegador,
				// solo en el precio que el cajero decide cobrar).
				$catalog_price = (float) $product->get_price();
				$unit_price    = null !== $item['custom_price'] ? $item['custom_price'] : $catalog_price;
				$line_amount   = $unit_price * $item['quantity'];

				// WooCommerce guarda internamente el total de cada línea de
				// orden SIN impuesto (el impuesto se registra aparte), sin
				// importar si la tienda muestra los precios con impuesto
				// incluido o no. Si nuestro precio YA incluye impuesto, hay
				// que descontarlo antes de guardar la línea — si no,
				// WooCommerce volvería a sumarlo encima al calcular los
				// totales, cobrando el impuesto dos veces.
				$line_total_excl_tax = $line_amount;

				if ( $prices_include_tax && $product->is_taxable() ) {
					$tax_rates = WC_Tax::get_rates( $product->get_tax_class() );

					if ( ! empty( $tax_rates ) ) {
						$embedded_tax         = array_sum( WC_Tax::calc_tax( $line_amount, $tax_rates, true ) );
						$line_total_excl_tax  = $line_amount - $embedded_tax;
					}
				}

				$order_item = new WC_Order_Item_Product();
				$order_item->set_product( $product );
				$order_item->set_quantity( $item['quantity'] );
				$order_item->set_subtotal( $line_total_excl_tax );
				$order_item->set_total( $line_total_excl_tax );

				// Si el cajero modificó el precio, dejamos constancia en la
				// propia línea de la orden: precio de catálogo y motivo.
				// Esto queda visible en el detalle del pedido en WooCommerce,
				// dando trazabilidad sin ponerle fricción al cajero.
				if ( null !== $item['custom_price'] && abs( $item['custom_price'] - $catalog_price ) > 0.001 ) {
					$order_item->add_meta_data( __( 'Precio de catálogo', 'mi-pos' ), wc_price( $catalog_price ), true );
					$order_item->add_meta_data( __( 'Motivo del cambio de precio', 'mi-pos' ), $item['reason'], true );
				}

				$order_item->save();
				$order->add_item( $order_item );
			}

			$order->set_created_via( 'mi-pos' );

			// Evita que WooCommerce vuelva a descontar stock: ya lo hicimos
			// nosotros de forma atómica en reserve_stock().
			$order->update_meta_data( '_order_stock_reduced', 'yes' );

			// Etiqueta la venta con la sesión de caja activa, para que los
			// futuros reportes puedan agrupar por sesión en vez de por día
			// calendario.
			$open_session = class_exists( 'Mi_POS_Cash_Session' ) ? Mi_POS_Cash_Session::get_open_session() : null;
			if ( $open_session ) {
				$order->update_meta_data( '_mi_pos_cash_session_id', (int) $open_session->id );
			}

			// --- Desglose de pagos: un metadato por método (para reportes) ---
			$payment_labels = array();
			$note_lines     = array();

			if ( $payments['card'] > 0 ) {
				$order->update_meta_data( '_mi_pos_payment_card_amount', $payments['card'] );
				$payment_labels[] = __( 'Tarjeta', 'mi-pos' );
				$note_lines[]     = sprintf(
					/* translators: %s: monto */
					__( 'Tarjeta: %s', 'mi-pos' ),
					wc_price( $payments['card'] )
				);
			}

			if ( $payments['transfer'] > 0 ) {
				$order->update_meta_data( '_mi_pos_payment_transfer_amount', $payments['transfer'] );
				$payment_labels[] = __( 'Transferencia', 'mi-pos' );
				$note_lines[]     = sprintf(
					/* translators: %s: monto */
					__( 'Transferencia: %s', 'mi-pos' ),
					wc_price( $payments['transfer'] )
				);
			}

			if ( $payments['cash'] > 0 ) {
				$order->update_meta_data( '_mi_pos_payment_cash_amount', $payments['cash'] );
				$order->update_meta_data( '_mi_pos_payment_cash_received', $payments['cash_received'] );
				$order->update_meta_data( '_mi_pos_payment_cash_change', $payments['cash_change'] );
				$payment_labels[] = __( 'Efectivo', 'mi-pos' );
				$note_lines[]     = sprintf(
					/* translators: 1: monto, 2: recibido, 3: vuelto */
					__( 'Efectivo: %1$s (recibido %2$s, vuelto %3$s)', 'mi-pos' ),
					wc_price( $payments['cash'] ),
					wc_price( $payments['cash_received'] ),
					wc_price( $payments['cash_change'] )
				);
			}

			$order->set_payment_method( 'mi-pos' );
			$order->set_payment_method_title( implode( ' + ', $payment_labels ) );

			$order->calculate_totals();
			$order->save();

			// Salvaguarda final: si por alguna razón el total calculado por
			// WooCommerce (ej. si hubiera impuestos configurados) no calza
			// con lo pagado, abortamos en vez de dejar una orden inconsistente.
			$paid_total = $payments['cash'] + $payments['card'] + $payments['transfer'];

			if ( abs( $order->get_total() - $paid_total ) > mi_pos_price_tolerance() ) {
				throw new Exception(
					__( 'El total final de la orden no coincide con los pagos registrados.', 'mi-pos' )
				);
			}

			$order->add_order_note(
				__( 'Venta finalizada desde Mi POS. ', 'mi-pos' ) . implode( ' | ', $note_lines )
			);

			// Pago ya recibido físicamente en el punto de venta.
			$order->update_status( 'completed', __( 'Venta finalizada desde Mi POS.', 'mi-pos' ) );

		} catch ( Exception $e ) {
			if ( $order instanceof WC_Order ) {
				$order->delete( true );
			}

			return new WP_Error(
				'mi_pos_order_failed',
				$e->getMessage(),
				array( 'status' => 400 )
			);
		}

		return $order;
	}
}