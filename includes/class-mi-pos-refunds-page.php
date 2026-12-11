<?php
/**
 * Mi_POS_Refunds_Page
 *
 * Registra la pantalla "Devoluciones" bajo el menú "Mi POS": buscar un
 * pedido por número, elegir qué se devuelve (y si repone stock), y
 * procesar el reembolso registrando cómo se le devolvió el dinero al
 * cliente.
 */

// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mi_POS_Refunds_Page {

	/** @var string */
	private $page_hook;

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	public function register_menu() {
		$this->page_hook = add_submenu_page(
			'mi-pos',
			__( 'Devoluciones — Mi POS', 'mi-pos' ),
			__( 'Devoluciones', 'mi-pos' ),
			'manage_woocommerce',
			'mi-pos-refunds',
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

		wp_enqueue_script(
			'mi-pos-utils-script',
			MI_POS_URL . 'assets/js/utils.js',
			array(),
			mi_pos_asset_version( 'assets/js/utils.js' ),
			true
		);

		wp_enqueue_script(
			'mi-pos-refunds-script',
			MI_POS_URL . 'assets/js/refunds.js',
			array( 'mi-pos-utils-script', 'mi-pos-bootstrap' ),
			mi_pos_asset_version( 'assets/js/refunds.js' ),
			true
		);

		wp_localize_script(
			'mi-pos-refunds-script',
			'miPosData',
			array(
				'root'          => esc_url_raw( rest_url( 'mi-pos/v1/' ) ),
				'nonce'         => wp_create_nonce( 'wp_rest' ),
				'priceDecimals' => mi_pos_get_price_decimals(),
				'thousandSep'   => wc_get_price_thousand_separator(),
				'decimalSep'    => wc_get_price_decimal_separator(),
			)
		);
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'No tienes permiso para acceder a esta página.', 'mi-pos' ) );
		}

		require MI_POS_PATH . 'templates/refunds-screen.php';
	}
}