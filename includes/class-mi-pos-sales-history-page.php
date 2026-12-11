<?php
/**
 * Mi_POS_Sales_History_Page
 *
 * Registra la pantalla "Historial" bajo el menú "Mi POS": buscar ventas
 * pasadas (de cualquier sesión) por número de pedido, producto/SKU, o
 * rango de fechas.
 */

// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mi_POS_Sales_History_Page {

	/** @var string */
	private $page_hook;

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	public function register_menu() {
		$this->page_hook = add_submenu_page(
			'mi-pos',
			__( 'Historial de Ventas — Mi POS', 'mi-pos' ),
			__( 'Historial', 'mi-pos' ),
			'manage_woocommerce',
			'mi-pos-sales-history',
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
			'mi-pos-sales-history-script',
			MI_POS_URL . 'assets/js/sales-history.js',
			array( 'mi-pos-utils-script', 'mi-pos-bootstrap' ),
			mi_pos_asset_version( 'assets/js/sales-history.js' ),
			true
		);

		wp_localize_script(
			'mi-pos-sales-history-script',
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

		require MI_POS_PATH . 'templates/sales-history-screen.php';
	}
}