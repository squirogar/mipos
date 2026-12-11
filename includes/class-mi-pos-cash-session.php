<?php
/**
 * Mi_POS_Cash_Session
 *
 * Maneja el estado de la "sesión de caja": apertura (nombre del cajero +
 * monto inicial), consulta de si hay una sesión activa, y cierre simple.
 *
 * Por ahora esto es solo la base: el cierre no calcula cuadre de efectivo
 * ni genera ningún reporte todavía — eso se agrega en un paso posterior.
 *
 * Cada venta realizada mientras la caja está abierta queda etiquetada con
 * el ID de esta sesión (metadato '_mi_pos_cash_session_id' en la orden),
 * para que más adelante los reportes puedan basarse en "sesiones de caja"
 * en vez de días de calendario.
 */

// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mi_POS_Cash_Session {

	const NAMESPACE_ = 'mi-pos/v1';

	/**
	 * Nombre de la tabla (con el prefijo de WordPress ya aplicado).
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mi_pos_cash_sessions';
	}

	/**
	 * Nombre de la tabla de movimientos de caja (con el prefijo de
	 * WordPress ya aplicado).
	 *
	 * @return string
	 */
	public static function movements_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mi_pos_cash_movements';
	}

	/**
	 * Crea la tabla de movimientos de caja (retiros/ingresos manuales
	 * durante una sesión, ej. "saqué $10.000 para depositar"). Se llama
	 * en la activación del plugin, igual que create_table().
	 */
	public static function create_movements_table() {
		global $wpdb;

		$table_name      = self::movements_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			session_id BIGINT UNSIGNED NOT NULL,
			wp_user_id BIGINT UNSIGNED NOT NULL,
			type VARCHAR(10) NOT NULL,
			amount DECIMAL(10,2) NOT NULL,
			reason VARCHAR(255) NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY session_id (session_id)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Crea la tabla de sesiones de caja. Se llama en la activación del
	 * plugin (ver mi-pos.php). Usa dbDelta(), que es idempotente: correrla
	 * de nuevo (ej. al reactivar el plugin, o en una futura actualización
	 * que agregue columnas) no duplica ni borra datos existentes.
	 */
	public static function create_table() {
		global $wpdb;

		$table_name      = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			wp_user_id BIGINT UNSIGNED NOT NULL,
			cashier_name VARCHAR(191) NOT NULL,
			opening_amount DECIMAL(10,2) NOT NULL,
			opened_at DATETIME NOT NULL,
			closed_at DATETIME NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'open',
			PRIMARY KEY  (id),
			KEY status (status)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		register_rest_route(
			self::NAMESPACE_,
			'/cash-session/current',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_current' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_,
			'/cash-session/open',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'open_session' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'cashier_name'   => array( 'required' => true ),
					'opening_amount' => array( 'required' => true ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_,
			'/cash-session/close',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'close_session' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_,
			'/cash-session/movement',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'add_movement' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'type'   => array( 'required' => true ),
					'amount' => array( 'required' => true ),
					'reason' => array( 'required' => true ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_,
			'/cash-session/movements',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_movements' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);
	}

	public function check_permission() {
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Devuelve la sesión de caja actualmente abierta, o null si no hay
	 * ninguna. Es la fuente de verdad que usa tanto el frontend (para
	 * decidir si mostrar el POS o el formulario de apertura) como el
	 * checkout (para bloquear ventas sin caja abierta).
	 *
	 * @return object|null
	 */
	public static function get_open_session() {
		global $wpdb;
		$table = self::table_name();

		return $wpdb->get_row(
			"SELECT * FROM {$table} WHERE status = 'open' ORDER BY id DESC LIMIT 1"
		);
	}

	/**
	 * Busca una sesión por su ID, sin importar si está abierta o cerrada
	 * — usado para poder exportar/reconsultar el reporte de cualquier
	 * sesión pasada, no solo la que está activa ahora mismo.
	 *
	 * @param int $session_id
	 * @return object|null
	 */
	public static function get_session_by_id( $session_id ) {
		global $wpdb;
		$table = self::table_name();

		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $session_id )
		);
	}

	/**
	 * Wrapper público para regenerar el reporte completo de una sesión a
	 * partir de su ID (usado por la exportación a Excel).
	 *
	 * @param int $session_id
	 * @return array|null
	 */
	public function get_report_for_export( $session_id ) {
		$session = self::get_session_by_id( $session_id );

		if ( ! $session ) {
			return null;
		}

		return $this->generate_session_report( $session );
	}

	/**
	 * Atajo para el checkout: ¿hay una caja abierta ahora mismo?
	 *
	 * @return bool
	 */
	public static function is_open() {
		return null !== self::get_open_session();
	}

	public function get_current( WP_REST_Request $request ) {
		$session = self::get_open_session();

		if ( ! $session ) {
			return rest_ensure_response( array( 'open' => false ) );
		}

		return rest_ensure_response(
			array(
				'open'           => true,
				'session_id'     => (int) $session->id,
				'cashier_name'   => $session->cashier_name,
				'opening_amount' => (float) $session->opening_amount,
				'opened_at'      => $session->opened_at,
			)
		);
	}

	/**
	 * Abre una nueva sesión de caja. Rechaza la operación si ya hay una
	 * abierta (hay que cerrarla primero).
	 */
	public function open_session( WP_REST_Request $request ) {
		if ( self::get_open_session() ) {
			return new WP_Error(
				'mi_pos_session_already_open',
				__( 'Ya hay una caja abierta. Ciérrala antes de abrir una nueva.', 'mi-pos' ),
				array( 'status' => 400 )
			);
		}

		$cashier_name   = sanitize_text_field( $request->get_param( 'cashier_name' ) );
		$opening_amount = floatval( $request->get_param( 'opening_amount' ) );

		if ( '' === trim( $cashier_name ) ) {
			return new WP_Error(
				'mi_pos_missing_cashier_name',
				__( 'Debes indicar el nombre del cajero.', 'mi-pos' ),
				array( 'status' => 400 )
			);
		}

		if ( $opening_amount < 0 ) {
			return new WP_Error(
				'mi_pos_invalid_opening_amount',
				__( 'El monto inicial no puede ser negativo.', 'mi-pos' ),
				array( 'status' => 400 )
			);
		}

		global $wpdb;

		$wpdb->insert(
			self::table_name(),
			array(
				'wp_user_id'     => get_current_user_id(),
				'cashier_name'   => $cashier_name,
				'opening_amount' => $opening_amount,
				'opened_at'      => current_time( 'mysql' ),
				'status'         => 'open',
			),
			array( '%d', '%s', '%f', '%s', '%s' )
		);

		return rest_ensure_response(
			array(
				'success'        => true,
				'session_id'     => (int) $wpdb->insert_id,
				'cashier_name'   => $cashier_name,
				'opening_amount' => $opening_amount,
			)
		);
	}

	/**
	 * Registra un movimiento manual de caja (retiro o ingreso) durante la
	 * sesión actualmente abierta. Requiere motivo, igual que los cambios
	 * de precio, para dejar trazabilidad de por qué se movió el dinero.
	 */
	public function add_movement( WP_REST_Request $request ) {
		$session = self::get_open_session();

		if ( ! $session ) {
			return new WP_Error(
				'mi_pos_no_open_session',
				__( 'No hay una caja abierta para registrar el movimiento.', 'mi-pos' ),
				array( 'status' => 400 )
			);
		}

		$type   = sanitize_key( $request->get_param( 'type' ) );
		$amount = floatval( $request->get_param( 'amount' ) );
		$reason = sanitize_text_field( $request->get_param( 'reason' ) );

		if ( ! in_array( $type, array( 'in', 'out' ), true ) ) {
			return new WP_Error(
				'mi_pos_invalid_movement_type',
				__( 'El tipo de movimiento debe ser "in" (ingreso) o "out" (retiro).', 'mi-pos' ),
				array( 'status' => 400 )
			);
		}

		if ( $amount <= 0 ) {
			return new WP_Error(
				'mi_pos_invalid_movement_amount',
				__( 'El monto debe ser mayor a cero.', 'mi-pos' ),
				array( 'status' => 400 )
			);
		}

		if ( '' === trim( $reason ) ) {
			return new WP_Error(
				'mi_pos_missing_movement_reason',
				__( 'Debes indicar un motivo para el movimiento.', 'mi-pos' ),
				array( 'status' => 400 )
			);
		}

		global $wpdb;

		$wpdb->insert(
			self::movements_table_name(),
			array(
				'session_id' => $session->id,
				'wp_user_id' => get_current_user_id(),
				'type'       => $type,
				'amount'     => $amount,
				'reason'     => $reason,
				'created_at' => current_time( 'mysql' ),
			),
			array( '%d', '%d', '%s', '%f', '%s', '%s' )
		);

		return rest_ensure_response(
			array(
				'success' => true,
				'type'    => $type,
				'amount'  => $amount,
				'reason'  => $reason,
			)
		);
	}

	/**
	 * Lista los movimientos de la sesión ACTUALMENTE abierta (usado por el
	 * frontend para mostrar un historial mientras se vende).
	 */
	public function get_movements( WP_REST_Request $request ) {
		$session = self::get_open_session();

		if ( ! $session ) {
			return rest_ensure_response( array() );
		}

		return rest_ensure_response( $this->get_movements_for_session( $session->id ) );
	}

	/**
	 * Trae los movimientos de CUALQUIER sesión por su ID (usado por el
	 * reporte, incluso de sesiones ya cerradas).
	 *
	 * @param int $session_id
	 * @return array
	 */
	private function get_movements_for_session( $session_id ) {
		global $wpdb;
		$table = self::movements_table_name();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE session_id = %d ORDER BY created_at ASC",
				$session_id
			)
		);

		$movements = array();

		foreach ( $rows as $row ) {
			$movements[] = array(
				'type'       => $row->type,
				'amount'     => (float) $row->amount,
				'reason'     => $row->reason,
				'created_at' => $row->created_at,
			);
		}

		return $movements;
	}

	/**
	 * Cierra la sesión de caja actual y devuelve el reporte completo de la
	 * sesión (ingresos, ganancia, desglose de pago, detalle de productos).
	 *
	 * Nota: por ahora no se pide contar el efectivo físico ni se calcula
	 * diferencia de caja (sobrante/faltante) — eso queda pendiente para
	 * más adelante si se necesita.
	 */
	public function close_session( WP_REST_Request $request ) {
		$session = self::get_open_session();

		if ( ! $session ) {
			return new WP_Error(
				'mi_pos_no_open_session',
				__( 'No hay ninguna caja abierta para cerrar.', 'mi-pos' ),
				array( 'status' => 400 )
			);
		}

		global $wpdb;

		$wpdb->update(
			self::table_name(),
			array(
				'closed_at' => current_time( 'mysql' ),
				'status'    => 'closed',
			),
			array( 'id' => $session->id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		$session->closed_at = current_time( 'mysql' );

		$report = $this->generate_session_report( $session );

		// Notificación a Telegram: es un extra, nunca debe bloquear ni
		// afectar el cierre de caja. Por eso acá solo se ENCOLA la acción
		// (operación instantánea, en memoria) — el envío real a la API de
		// Telegram ocurre después, en un request aparte manejado por
		// Action Scheduler. Si el envío falla, el cajero ni se entera.
		Mi_POS_Telegram_Notifier::schedule( $session->id );

		return rest_ensure_response( $report );
	}

	/**
	 * Genera el reporte de una sesión de caja: ingresos, ganancia (usando
	 * COGS de WooCommerce si está habilitado), desglose por método de pago,
	 * y el detalle de productos vendidos (SKU, nombre, unidades, marca,
	 * categoría).
	 *
	 * @param object $session Fila de la tabla de sesiones (stdClass de $wpdb).
	 * @return array
	 */
	private function generate_session_report( $session ) {
		$orders = wc_get_orders(
			array(
				'type'       => 'shop_order', // Excluye 'shop_order_refund': ambos comparten la misma meta de sesión.
				'limit'      => -1,
				'status'     => array( 'completed', 'refunded' ), // 'refunded': WooCommerce cambia el estado automáticamente al reembolsar el 100% — sigue siendo una venta real de esta sesión.
				'meta_key'   => '_mi_pos_cash_session_id', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => $session->id, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);

		$total_income   = 0.0;
		$total_cogs     = 0.0;
		$total_cash     = 0.0;
		$total_card     = 0.0;
		$total_transfer = 0.0;

		// Una entrada por venta (orden), cada una con su propio desglose de
		// pago y la lista de productos que incluyó — así el pago se ve una
		// sola vez por venta, no repetido por cada producto.
		$sales = array();

		foreach ( $orders as $order ) {
			$total_income += (float) $order->get_total();
			$total_cash   += (float) $order->get_meta( '_mi_pos_payment_cash_amount' );
			$total_card   += (float) $order->get_meta( '_mi_pos_payment_card_amount' );
			$total_transfer += (float) $order->get_meta( '_mi_pos_payment_transfer_amount' );

			// get_cogs_total_value() es nativo de WooCommerce 10.3+. Si la
			// tienda no tiene esa función habilitada, el método existe
			// pero devuelve 0 — así que la ganancia simplemente coincidiría
			// con el ingreso (no hay error, solo falta ese dato).
			if ( method_exists( $order, 'get_cogs_total_value' ) ) {
				$total_cogs += (float) $order->get_cogs_total_value();
			}

			$sales[] = mi_pos_format_sale_for_display( $order );
		}

		$movements = $this->get_movements_for_session( $session->id );

		$total_cash_in  = 0.0;
		$total_cash_out = 0.0;

		foreach ( $movements as $movement ) {
			if ( 'in' === $movement['type'] ) {
				$total_cash_in += $movement['amount'];
			} else {
				$total_cash_out += $movement['amount'];
			}
		}

		// --- Reembolsos hechos durante esta sesión ---
		// Se buscan por tipo 'shop_order_refund' (así funciona tanto con
		// almacenamiento clásico como con HPOS), filtrados por la misma
		// etiqueta de sesión que usamos en las ventas.
		//
		// Todo esto va envuelto en try/catch a propósito: si algo falla
		// acá (ej. una incompatibilidad puntual de la instalación), NO
		// debe impedir cerrar la caja — en el peor caso, el reporte
		// simplemente no reflejará los reembolsos de esta sesión.
		$total_refund_cash     = 0.0;
		$total_refund_card     = 0.0;
		$total_refund_transfer = 0.0;
		$total_refunded_amount = 0.0;
		$total_refund_cogs     = 0.0;

		try {
			$refund_ids = wc_get_orders(
				array(
					'type'       => 'shop_order_refund',
					'limit'      => -1,
					'return'     => 'ids',
					'meta_key'   => '_mi_pos_cash_session_id', // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_value' => $session->id, // phpcs:ignore WordPress.DB.SlowDBQuery
				)
			);

			foreach ( $refund_ids as $refund_id ) {
				$refund = wc_get_order( $refund_id );

				if ( ! $refund || ! is_a( $refund, 'WC_Order_Refund' ) ) {
					continue;
				}

				$total_refund_cash     += (float) $refund->get_meta( '_mi_pos_refund_cash_amount' );
				$total_refund_card     += (float) $refund->get_meta( '_mi_pos_refund_card_amount' );
				$total_refund_transfer += (float) $refund->get_meta( '_mi_pos_refund_transfer_amount' );
				// El monto del reembolso en WooCommerce se guarda en negativo.
				$total_refunded_amount += abs( (float) $refund->get_amount() );

				// El costo asociado al reembolso también viene en negativo
				// (WooCommerce lo calcula así cuando COGS está habilitado):
				// hay que revertirlo del costo total, o el producto
				// devuelto quedaría "descontando costo" sin haber
				// generado ingreso, inflando la pérdida artificialmente.
				if ( method_exists( $refund, 'get_cogs_total_value' ) ) {
					$total_refund_cogs += abs( (float) $refund->get_cogs_total_value() );
				}
			}
		} catch ( Throwable $e ) {
			error_log( 'Mi POS: error al calcular reembolsos de la sesión ' . $session->id . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}

		// El efectivo que DEBERÍA haber físicamente en la caja al cerrar:
		// lo que había al abrir + lo que entró por ventas en efectivo +
		// ingresos manuales - retiros manuales - devoluciones en efectivo.
		$expected_final_cash = (float) $session->opening_amount + $total_cash + $total_cash_in - $total_cash_out - $total_refund_cash;

		return array(
			'success'               => true,
			'session_id'            => (int) $session->id,
			'cashier_name'          => $session->cashier_name,
			'opened_at'             => $session->opened_at,
			'closed_at'             => $session->closed_at,
			'opening_amount'        => (float) $session->opening_amount,
			'order_count'           => count( $orders ),
			'total_income'          => mi_pos_round_price( $total_income ),
			'total_cogs'            => mi_pos_round_price( $total_cogs ),
			'total_profit'          => mi_pos_round_price( $total_income - $total_cogs - $total_refunded_amount + $total_refund_cogs ),
			'total_cash'            => mi_pos_round_price( $total_cash ),
			'total_card'            => mi_pos_round_price( $total_card ),
			'total_transfer'        => mi_pos_round_price( $total_transfer ),
			'total_cash_in'         => mi_pos_round_price( $total_cash_in ),
			'total_cash_out'        => mi_pos_round_price( $total_cash_out ),
			'total_refunded'        => mi_pos_round_price( $total_refunded_amount ),
			'total_refund_cash'     => mi_pos_round_price( $total_refund_cash ),
			'total_refund_card'     => mi_pos_round_price( $total_refund_card ),
			'total_refund_transfer' => mi_pos_round_price( $total_refund_transfer ),
			'net_income'            => mi_pos_round_price( $total_income - $total_refunded_amount ),
			'expected_final_cash'   => mi_pos_round_price( $expected_final_cash ),
			'cash_movements'        => $movements,
			'sales'                 => $sales,
		);
	}
}