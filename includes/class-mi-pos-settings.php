<?php
/**
 * Mi_POS_Settings
 *
 * Pantalla mínima de ajustes: permite elegir qué taxonomía de producto
 * representa "Marca" (varía según el tema o plugin que use la tienda —
 * ej. la nativa de WooCommerce 'product_brand', una creada por el tema,
 * o una de un plugin de marcas de terceros). Se guarda como una opción
 * simple de WordPress y la usa el reporte de cierre de caja.
 */

// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mi_POS_Settings {

	const OPTION_KEY = 'mi_pos_brand_taxonomy';

	const TELEGRAM_TOKEN_OPTION   = 'mi_pos_telegram_bot_token';
	const TELEGRAM_CHAT_ID_OPTION = 'mi_pos_telegram_chat_id';

	/** @var string */
	private $page_hook;

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	public function register_menu() {
		$this->page_hook = add_submenu_page(
			'mi-pos',
			__( 'Ajustes de Mi POS', 'mi-pos' ),
			__( 'Ajustes', 'mi-pos' ),
			'manage_woocommerce',
			'mi-pos-settings',
			array( $this, 'render_page' )
		);
	}

	public function enqueue_assets( $hook_suffix ) {
		if ( $hook_suffix !== $this->page_hook ) {
			return;
		}

		mi_pos_enqueue_bootstrap();

		wp_enqueue_style(
			'mi-pos-styles',
			MI_POS_URL . 'assets/css/pos.css',
			array( 'mi-pos-bootstrap' ),
			mi_pos_asset_version( 'assets/css/pos.css' )
		);
	}

	/**
	 * Devuelve las taxonomías registradas para el tipo de contenido
	 * 'product' (categorías, etiquetas, marcas de cualquier origen, etc.),
	 * para que el usuario elija cuál corresponde a "Marca" sin que
	 * nosotros tengamos que adivinar un nombre fijo.
	 *
	 * @return array<string, string> slug => etiqueta legible
	 */
	private function get_product_taxonomies() {
		$taxonomies = get_object_taxonomies( 'product', 'objects' );
		$options    = array();

		foreach ( $taxonomies as $taxonomy ) {
			$options[ $taxonomy->name ] = $taxonomy->label . ' (' . $taxonomy->name . ')';
		}

		return $options;
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'No tienes permiso para acceder a esta página.', 'mi-pos' ) );
		}

		$saved         = false;
		$telegram_saved = false;
		$test_result    = null;

		// Guardar el cambio si el formulario fue enviado.
		if ( isset( $_POST['mi_pos_settings_nonce'] ) && wp_verify_nonce( sanitize_key( $_POST['mi_pos_settings_nonce'] ), 'mi_pos_save_settings' ) ) {
			$selected = isset( $_POST['mi_pos_brand_taxonomy'] ) ? sanitize_key( $_POST['mi_pos_brand_taxonomy'] ) : '';
			update_option( self::OPTION_KEY, $selected );
			$saved = true;
		}

		// Guardar (y opcionalmente probar) las credenciales de Telegram.
		// Ambos botones del form de Telegram ("Guardar" y "Enviar prueba")
		// pasan por acá: primero siempre se guarda lo que haya en los
		// campos, y solo si se apretó "Enviar prueba" se dispara además
		// el mensaje de prueba con esos mismos valores recién guardados.
		if ( isset( $_POST['mi_pos_telegram_nonce'] ) && wp_verify_nonce( sanitize_key( $_POST['mi_pos_telegram_nonce'] ), 'mi_pos_save_telegram' ) ) {
			$bot_token = isset( $_POST['mi_pos_telegram_bot_token'] ) ? sanitize_text_field( wp_unslash( $_POST['mi_pos_telegram_bot_token'] ) ) : '';
			$chat_id   = isset( $_POST['mi_pos_telegram_chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['mi_pos_telegram_chat_id'] ) ) : '';

			update_option( self::TELEGRAM_TOKEN_OPTION, $bot_token );
			update_option( self::TELEGRAM_CHAT_ID_OPTION, $chat_id );
			$telegram_saved = true;

			if ( isset( $_POST['mi_pos_telegram_action'] ) && 'test' === $_POST['mi_pos_telegram_action'] ) {
				// La clase ya existe y está cargada por el bootstrap del
				// plugin (se usa también desde el cierre de caja);
				// instanciarla acá solo registra su listener de Action
				// Scheduler, no tiene efectos secundarios adicionales.
				$notifier    = new Mi_POS_Telegram_Notifier();
				$test_result = $notifier->test_message( $bot_token, $chat_id );
			}
		}

		$current_value   = get_option( self::OPTION_KEY, '' );
		$taxonomies      = $this->get_product_taxonomies();
		$mi_pos_decimals = mi_pos_get_price_decimals();
		$telegram_token  = get_option( self::TELEGRAM_TOKEN_OPTION, '' );
		$telegram_chat_id = get_option( self::TELEGRAM_CHAT_ID_OPTION, '' );
		?>
		<div class="wrap mi-pos-wrap">
			<div class="container-fluid px-0">
				<h1 class="h3 mb-3"><?php esc_html_e( 'Ajustes de Mi POS', 'mi-pos' ); ?></h1>

				<?php if ( $saved ) : ?>
					<div class="alert alert-success"><?php esc_html_e( 'Ajustes guardados.', 'mi-pos' ); ?></div>
				<?php endif; ?>

				<div class="card mb-3" style="max-width: 640px;">
					<div class="card-body">
						<form method="post">
							<?php wp_nonce_field( 'mi_pos_save_settings', 'mi_pos_settings_nonce' ); ?>

							<label for="mi_pos_brand_taxonomy" class="form-label fw-bold">
								<?php esc_html_e( 'Taxonomía de "Marca"', 'mi-pos' ); ?>
							</label>
							<select name="mi_pos_brand_taxonomy" id="mi_pos_brand_taxonomy" class="form-select mb-2">
								<option value=""><?php esc_html_e( '— No usar marca en los reportes —', 'mi-pos' ); ?></option>
								<?php foreach ( $taxonomies as $slug => $label ) : ?>
									<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $current_value, $slug ); ?>>
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="text-muted small">
								<?php esc_html_e( 'Elige qué taxonomía de tu catálogo representa la marca del producto (puede llamarse distinto según el tema o plugin que uses). Se usará en el reporte de cierre de caja.', 'mi-pos' ); ?>
							</p>

							<button type="submit" class="btn btn-primary">
								<?php esc_html_e( 'Guardar ajustes', 'mi-pos' ); ?>
							</button>
						</form>
					</div>
				</div>

				<div class="card mb-3" style="max-width: 640px;">
					<div class="card-body">
						<h2 class="h6 mb-3"><?php esc_html_e( 'Notificación de cierre de caja por Telegram', 'mi-pos' ); ?></h2>

						<?php if ( $telegram_saved && null === $test_result ) : ?>
							<div class="alert alert-success"><?php esc_html_e( 'Credenciales de Telegram guardadas.', 'mi-pos' ); ?></div>
						<?php endif; ?>

						<?php if ( null !== $test_result ) : ?>
							<?php if ( $test_result['success'] ) : ?>
								<div class="alert alert-success">
									<?php esc_html_e( 'Credenciales guardadas y mensaje de prueba enviado correctamente. Revisa el chat de Telegram.', 'mi-pos' ); ?>
								</div>
							<?php else : ?>
								<div class="alert alert-danger">
									<?php
									if ( isset( $test_result['error'] ) ) {
										echo esc_html(
											sprintf(
												/* translators: %s: mensaje de error */
												__( 'Credenciales guardadas, pero no se pudo enviar el mensaje de prueba: %s', 'mi-pos' ),
												$test_result['error']
											)
										);
									} else {
										echo esc_html(
											sprintf(
												/* translators: 1: código HTTP 2: respuesta de Telegram */
												__( 'Credenciales guardadas, pero Telegram respondió con error (HTTP %1$d): %2$s', 'mi-pos' ),
												$test_result['status'],
												$test_result['body']
											)
										);
									}
									?>
								</div>
							<?php endif; ?>
						<?php endif; ?>

						<form method="post">
							<?php wp_nonce_field( 'mi_pos_save_telegram', 'mi_pos_telegram_nonce' ); ?>

							<label for="mi_pos_telegram_bot_token" class="form-label fw-bold">
								<?php esc_html_e( 'Token del bot', 'mi-pos' ); ?>
							</label>
							<input
								type="password"
								name="mi_pos_telegram_bot_token"
								id="mi_pos_telegram_bot_token"
								class="form-control mb-2"
								autocomplete="off"
								value="<?php echo esc_attr( $telegram_token ); ?>"
							/>

							<label for="mi_pos_telegram_chat_id" class="form-label fw-bold">
								<?php esc_html_e( 'Chat ID', 'mi-pos' ); ?>
							</label>
							<input
								type="text"
								name="mi_pos_telegram_chat_id"
								id="mi_pos_telegram_chat_id"
								class="form-control mb-2"
								autocomplete="off"
								value="<?php echo esc_attr( $telegram_chat_id ); ?>"
							/>

							<p class="text-muted small">
								<?php esc_html_e( 'Se usan para avisar por Telegram cada vez que se cierra la caja. Si se dejan vacíos, simplemente no se envía ningún aviso.', 'mi-pos' ); ?>
							</p>

							<button type="submit" name="mi_pos_telegram_action" value="save" class="btn btn-primary">
								<?php esc_html_e( 'Guardar credenciales', 'mi-pos' ); ?>
							</button>
							<button type="submit" name="mi_pos_telegram_action" value="test" class="btn btn-outline-secondary">
								<?php esc_html_e( 'Guardar y enviar mensaje de prueba', 'mi-pos' ); ?>
							</button>
						</form>
					</div>
				</div>

				<div class="card" style="max-width: 640px;">
					<div class="card-body">
						<h2 class="h6"><?php esc_html_e( 'Decimales de la moneda', 'mi-pos' ); ?></h2>
						<p class="fs-5 fw-bold text-primary mb-2">
							<?php
							echo esc_html(
								0 === $mi_pos_decimals
									? __( 'Sin decimales (números enteros)', 'mi-pos' )
									: sprintf(
										/* translators: %d: cantidad de decimales */
										__( '%d decimales', 'mi-pos' ),
										$mi_pos_decimals
									)
							);
							?>
						</p>
						<p class="text-muted small mb-0">
							<?php
							printf(
								/* translators: %s: enlace a los ajustes de WooCommerce */
								esc_html__( 'El POS respeta automáticamente el ajuste nativo de WooCommerce (%s → Número de decimales) para mostrar y calcular montos — no hace falta configurarlo por separado aquí. Cámbialo ahí si necesitas activar o desactivar el uso de centavos.', 'mi-pos' ),
								'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=general' ) ) . '">' . esc_html__( 'WooCommerce → Ajustes → General → Opciones de moneda', 'mi-pos' ) . '</a>'
							);
							?>
						</p>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Atajo usado por el reporte para obtener la taxonomía configurada.
	 *
	 * @return string Slug de la taxonomía, o '' si no se ha configurado.
	 */
	public static function get_brand_taxonomy() {
		return get_option( self::OPTION_KEY, '' );
	}
}