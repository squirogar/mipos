<?php
/**
 * Mi_POS_Admin_Page
 *
 * Registra el menú de primer nivel "Mi POS" y su pantalla de venta
 * ("Vender"), y se encarga de cargar el JS/CSS del POS únicamente en esa
 * pantalla (no en todo el admin, por rendimiento).
 */

// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mi_POS_Admin_Page {

	/**
	 * Slug único de nuestra página de admin.
	 * Se usa tanto para registrar el menú como para identificar la pantalla
	 * al momento de decidir si cargamos o no nuestros assets.
	 */
	const PAGE_SLUG = 'mi-pos';

	/**
	 * Guarda el "hook suffix" que WordPress devuelve al registrar la página,
	 * necesario para comparar contra el hook actual en admin_enqueue_scripts.
	 *
	 * @var string
	 */
	private $page_hook;

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Registra el menú de primer nivel "Mi POS" (que agrupa Vender, Ajustes
	 * y Reportes en un solo lugar, en vez de mezclarse con los menús de
	 * WooCommerce), con la pantalla de venta como su primera entrada.
	 *
	 * Usamos 'manage_woocommerce' como capability, la misma que exige
	 * nuestro endpoint REST — así el acceso al menú y el acceso a los datos
	 * quedan consistentes: quien ve el menú, también puede usar la API.
	 */
	public function register_menu() {
		add_menu_page(
			__( 'Mi POS', 'mi-pos' ),
			__( 'Mi POS', 'mi-pos' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_page' ),
			'dashicons-cart',
			56 // Justo debajo de WooCommerce en el menú lateral.
		);

		// Submenú con el MISMO slug que el padre: WordPress lo usa para
		// renombrar la primera entrada (si no, se repetiría "Mi POS" dos
		// veces — una como título del menú y otra como primer submenú).
		$this->page_hook = add_submenu_page(
			self::PAGE_SLUG,
			__( 'Punto de Venta', 'mi-pos' ),
			__( 'Vender', 'mi-pos' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Carga el JS y CSS del POS, pero SOLO en nuestra propia pantalla.
	 *
	 * Esto es importante: si cargáramos estos assets en admin_enqueue_scripts
	 * sin condición, se cargarían en TODAS las pantallas del admin
	 * (Entradas, Páginas, etc.), afectando el rendimiento del admin entero
	 * de forma innecesaria.
	 *
	 * @param string $hook_suffix Identificador de la pantalla actual del admin.
	 */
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

		// utils.js (formateo de dinero) se carga primero — todos los demás
		// scripts dependen de él.
		wp_enqueue_script(
			'mi-pos-utils-script',
			MI_POS_URL . 'assets/js/utils.js',
			array(),
			mi_pos_asset_version( 'assets/js/utils.js' ),
			true
		);

		// session.js maneja tanto el formulario de apertura de caja como el
		// botón de "Cerrar caja" — se carga siempre, sin importar el estado.
		// Depende del bundle de Bootstrap porque usa bootstrap.Modal para
		// la confirmación de cierre de caja (en vez de confirm() nativo).
		wp_enqueue_script(
			'mi-pos-session-script',
			MI_POS_URL . 'assets/js/session.js',
			array( 'mi-pos-utils-script', 'mi-pos-bootstrap' ),
			mi_pos_asset_version( 'assets/js/session.js' ),
			true
		);

		$session_is_open = class_exists( 'Mi_POS_Cash_Session' ) && Mi_POS_Cash_Session::is_open();

		// El resto de la pantalla del POS (búsqueda, carrito, pago) solo
		// tiene sentido si la caja está abierta — evita cargar JS que
		// intentaría buscar elementos del DOM que no existen todavía
		// (el formulario de apertura no tiene input de búsqueda, carrito, etc.).
		if ( $session_is_open ) {
			wp_enqueue_script(
				'mi-pos-payment-script',
				MI_POS_URL . 'assets/js/payment.js',
				array( 'mi-pos-utils-script', 'mi-pos-bootstrap' ),
				mi_pos_asset_version( 'assets/js/payment.js' ),
				true
			);

			wp_enqueue_script(
				'mi-pos-cart-script',
				MI_POS_URL . 'assets/js/cart.js',
				array( 'mi-pos-payment-script' ),
				mi_pos_asset_version( 'assets/js/cart.js' ),
				true
			);

			wp_enqueue_script(
				'mi-pos-script',
				MI_POS_URL . 'assets/js/pos.js',
				array( 'mi-pos-cart-script', 'mi-pos-bootstrap' ),
				mi_pos_asset_version( 'assets/js/pos.js' ),
				true
			);
		}

		/**
		 * Pasa datos de PHP a JS: la URL base de nuestra REST API y el nonce
		 * necesario para autenticar las peticiones fetch() como usuario logueado.
		 *
		 * En el JS, estos datos estarán disponibles como el objeto global
		 * `miPosData` (ej. miPosData.root, miPosData.nonce). Se adjunta a
		 * session.js porque ese es el único script garantizado de cargar en
		 * ambos estados (caja abierta o cerrada).
		 */
		wp_localize_script(
			'mi-pos-session-script',
			'miPosData',
			array(
				'root'          => esc_url_raw( rest_url( 'mi-pos/v1/' ) ),
				'nonce'         => wp_create_nonce( 'wp_rest' ),
				'adminPostUrl'  => admin_url( 'admin-post.php' ),
				'exportNonce'   => wp_create_nonce( 'mi_pos_export_session' ),
				// Decimales y separadores de la moneda: reutilizan el ajuste
				// nativo de WooCommerce (Ajustes → General → Opciones de
				// moneda), para que el POS y la tienda online siempre
				// se vean consistentes.
				'priceDecimals' => mi_pos_get_price_decimals(),
				'thousandSep'   => wc_get_price_thousand_separator(),
				'decimalSep'    => wc_get_price_decimal_separator(),
			)
		);
	}

	/**
	 * Pinta el contenedor HTML de la pantalla del POS.
	 *
	 * Solo incluye el template; toda la lógica visual/dinámica ocurre
	 * después, del lado del JavaScript.
	 */
	public function render_page() {
		// Verificación extra de permisos (buena práctica, aunque add_submenu_page ya la exige).
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'No tienes permiso para acceder a esta página.', 'mi-pos' ) );
		}

		$session_is_open = class_exists( 'Mi_POS_Cash_Session' ) && Mi_POS_Cash_Session::is_open();

		if ( $session_is_open ) {
			require MI_POS_PATH . 'templates/pos-screen.php';
		} else {
			require MI_POS_PATH . 'templates/pos-open-session.php';
		}
	}
}