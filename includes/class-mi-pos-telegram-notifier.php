<?php
/**
 * Mi_POS_Telegram_Notifier
 *
 * Envía un resumen del cierre de caja a un bot de Telegram. Es un extra:
 * si falla (token no configurado, Telegram caído, error de red, etc.) NO
 * debe afectar el cierre de caja bajo ninguna circunstancia. Por eso corre
 * de forma asíncrona vía Action Scheduler, en su propia acción encolada,
 * en un request completamente aparte del que cierra la caja.
 */

// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mi_POS_Telegram_Notifier {

	/**
	 * Hook de Action Scheduler que dispara el envío real.
	 */
	const ACTION_HOOK = 'mi_pos_send_telegram_report';

	/**
	 * Grupo de Action Scheduler, para poder filtrar/depurar estas
	 * acciones en Herramientas > Acciones programadas.
	 */
	const AS_GROUP = 'mi-pos';

	public function __construct() {
		add_action( self::ACTION_HOOK, array( $this, 'handle' ) );
	}

	/**
	 * Encola el envío del resumen de una sesión ya cerrada.
	 *
	 * Se llama desde Mi_POS_Cash_Session::close_session(), inmediatamente
	 * después de armar el reporte de cierre. as_enqueue_async_action() es
	 * una operación instantánea (solo inserta una fila en la tabla de
	 * acciones programadas) — no golpea la red ni bloquea la respuesta
	 * REST del cierre de caja.
	 *
	 * @param int $session_id
	 */
	public static function schedule( $session_id ) {
		// Defensivo: si por algún motivo Action Scheduler no está
		// disponible, jamás debe romper el cierre de caja — solo lo
		// registramos y seguimos.
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			self::log( 'Action Scheduler no disponible; no se pudo encolar el aviso de la sesión ' . $session_id . '.' );
			return;
		}

		as_enqueue_async_action(
			self::ACTION_HOOK,
			array( 'session_id' => (int) $session_id ),
			self::AS_GROUP
		);
	}

	/**
	 * Callback ejecutado por Action Scheduler en su propio request, ya
	 * lejos del cierre de caja. Todo el cuerpo va envuelto en try/catch:
	 * cualquier excepción queda contenida acá adentro.
	 *
	 * @param int $session_id
	 */
	public function handle( $session_id ) {
		try {
			$this->send_report( (int) $session_id );
		} catch ( Throwable $e ) {
			self::log( 'Excepción al enviar resumen de sesión ' . $session_id . ': ' . $e->getMessage() );
		}
	}

	/**
	 * Arma y envía el mensaje a la API de Telegram.
	 *
	 * @param int $session_id
	 */
	private function send_report( $session_id ) {
		// TODO: reemplazar por una pantalla de configuración del plugin.
		// Por ahora se leen directo de wp_options (deben cargarse a mano
		// vía update_option(), o con WP-CLI, hasta que exista la UI).
		$bot_token = get_option( 'mi_pos_telegram_bot_token', '' );
		$chat_id   = get_option( 'mi_pos_telegram_chat_id', '' );

		// Sin configuración todavía -> no es un error, simplemente no hay
		// nada que enviar.
		if ( empty( $bot_token ) || empty( $chat_id ) ) {
			return;
		}

		// Reconstruimos el reporte desde el session_id en vez de arrastrar
		// el array ya armado desde el cierre: así, si pasan unos minutos
		// entre que se cierra la caja y corre este job, el mensaje refleja
		// el estado más actualizado de la sesión (ej. un reembolso hecho
		// justo después de cerrar).
		$cash_session = new Mi_POS_Cash_Session();
		$report       = $cash_session->get_report_for_export( $session_id );

		if ( ! $report ) {
			self::log( 'No se encontró la sesión ' . $session_id . ' al intentar enviar el resumen.' );
			return;
		}

		$message = $this->format_message( $report );

		self::log( 'Enviando resumen de sesión ' . $session_id . ' a chat_id ' . $chat_id . '.' );

		$result = $this->post_message( $bot_token, $chat_id, $message );

		if ( ! $result['success'] ) {
			if ( isset( $result['error'] ) ) {
				self::log( 'Error de red al enviar resumen de sesión ' . $session_id . ': ' . $result['error'] );
			} else {
				self::log( 'Telegram respondió con error (HTTP ' . $result['status'] . ') para sesión ' . $session_id . ': ' . $result['body'] );
			}
			return;
		}

		self::log( 'Resumen de sesión ' . $session_id . ' enviado correctamente (HTTP ' . $result['status'] . ').' );
	}

	/**
	 * Envía un mensaje de prueba con las credenciales indicadas. A
	 * diferencia de send_report(), este método corre SÍNCRONO a propósito
	 * — se llama desde la pantalla de ajustes, donde el usuario está
	 * esperando activamente una respuesta ("¿llegó o no?"), no desde el
	 * flujo de cierre de caja.
	 *
	 * @param string $bot_token
	 * @param string $chat_id
	 * @return array{success: bool, status?: int, body?: string, error?: string}
	 */
	public function test_message( $bot_token, $chat_id ) {
		if ( empty( $bot_token ) || empty( $chat_id ) ) {
			return array(
				'success' => false,
				'error'   => __( 'Falta el token del bot o el chat_id.', 'mi-pos' ),
			);
		}

		self::log( 'Enviando mensaje de prueba a chat_id ' . $chat_id . '.' );

		$result = $this->post_message(
			$bot_token,
			$chat_id,
			'✅ <b>Mi POS</b>: este es un mensaje de prueba. Si lo ves, la configuración de Telegram está funcionando correctamente.'
		);

		if ( $result['success'] ) {
			self::log( 'Mensaje de prueba enviado correctamente (HTTP ' . $result['status'] . ').' );
		} elseif ( isset( $result['error'] ) ) {
			self::log( 'Error de red al enviar mensaje de prueba: ' . $result['error'] );
		} else {
			self::log( 'Telegram respondió con error (HTTP ' . $result['status'] . ') al mensaje de prueba: ' . $result['body'] );
		}

		return $result;
	}

	/**
	 * Hace el POST real a la API de Telegram. Compartido por send_report()
	 * (async) y test_message() (síncrono) para no duplicar la llamada
	 * HTTP ni el manejo de errores.
	 *
	 * @param string $bot_token
	 * @param string $chat_id
	 * @param string $text
	 * @return array{success: bool, status?: int, body?: string, error?: string}
	 */
	private function post_message( $bot_token, $chat_id, $text ) {
		$url = 'https://api.telegram.org/bot' . $bot_token . '/sendMessage';

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 10,
				'body'    => array(
					'chat_id'    => $chat_id,
					'text'       => $text,
					'parse_mode' => 'HTML',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'error'   => $response->get_error_message(),
			);
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = wp_remote_retrieve_body( $response );

		return array(
			'success' => ( $status_code >= 200 && $status_code < 300 ),
			'status'  => $status_code,
			'body'    => $body,
		);
	}

	/**
	 * Arma el texto del mensaje en HTML (parse_mode=HTML de Telegram),
	 * que evita tener que escapar los caracteres especiales que exige
	 * MarkdownV2.
	 *
	 * @param array $report Resultado de generate_session_report() / get_report_for_export().
	 * @return string
	 */
	private function format_message( array $report ) {
		$lines = array(
			'<b>Cierre de caja</b>',
			'Cajero: ' . esc_html( $report['cashier_name'] ),
			'Cerrada: ' . esc_html( $report['closed_at'] ),
			'',
			'Ventas: ' . (int) $report['order_count'],
			'Ingreso total: $' . number_format_i18n( $report['total_income'], 0 ),
			'Ganancia: $' . number_format_i18n( $report['total_profit'], 0 ),
			'',
			'Efectivo: $' . number_format_i18n( $report['total_cash'], 0 ),
			'Tarjeta: $' . number_format_i18n( $report['total_card'], 0 ),
			'Transferencia: $' . number_format_i18n( $report['total_transfer'], 0 ),
			'',
			'Efectivo esperado en caja: $' . number_format_i18n( $report['expected_final_cash'], 0 ),
		);

		if ( $report['total_refunded'] > 0 ) {
			$lines[] = '';
			$lines[] = 'Reembolsos: $' . number_format_i18n( $report['total_refunded'], 0 );
		}

		return implode( "\n", $lines );
	}

	/**
	 * Registra en el log de PHP cuándo se hizo la llamada a la API de
	 * Telegram y qué se obtuvo como respuesta (o qué falló). Prefijo
	 * propio para poder filtrarlo fácil, ej. grep "Mi POS Telegram" en
	 * debug.log.
	 *
	 * @param string $message
	 */
	private static function log( $message ) {
		error_log( '[' . current_time( 'mysql' ) . '] Mi POS Telegram: ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}