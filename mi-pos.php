<?php
/**
 * Plugin Name:       Mi POS
 * Description:        Punto de venta (POS) simple integrado con WooCommerce.
 * Version:            1.1.0
 * Requires at least:  6.0
 * Requires PHP:       7.4
 * Author:             SQR
 * Text Domain:        mi-pos
 *
 * Requires Plugins:   woocommerce
 */

// Evita el acceso directo al archivo (seguridad básica de cualquier plugin de WP).
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Constantes del plugin.
 *
 * Se usan en todo el plugin para construir rutas de archivos y URLs de
 * assets sin tener que repetir/hardcodear la ruta cada vez.
 */
define( 'MI_POS_VERSION', '0.1.0' );
define( 'MI_POS_PATH', plugin_dir_path( __FILE__ ) );   // Ruta absoluta en el servidor, ej: /var/www/html/wp-content/plugins/mi-pos/
define( 'MI_POS_URL', plugin_dir_url( __FILE__ ) );      // URL pública, ej: https://tutienda.com/wp-content/plugins/mi-pos/

/**
 * Verifica que WooCommerce esté activo antes de cargar cualquier lógica del plugin.
 *
 * Esto es importante porque nuestro plugin depende directamente de funciones
 * de WooCommerce (wc_get_product, wc_get_products, etc.). Si WooCommerce no
 * está activo, esas funciones no existen y el sitio se rompería con errores
 * fatales. En vez de eso, mostramos un aviso claro en el admin y no cargamos
 * nada más.
 */
function mi_pos_check_dependencies() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'mi_pos_woocommerce_missing_notice' );
		return false;
	}

	return true;
}

/**
 * Aviso mostrado en el admin si WooCommerce no está activo.
 */
function mi_pos_woocommerce_missing_notice() {
	?>
	<div class="notice notice-error">
		<p>
			<?php esc_html_e( 'Mi POS requiere que WooCommerce esté instalado y activo para funcionar.', 'mi-pos' ); ?>
		</p>
	</div>
	<?php
}

/**
 * Carga los archivos del plugin (includes/).
 *
 * Se usa file_exists() como protección mientras el plugin está en
 * construcción por etapas: si algún archivo todavía no existe, el plugin
 * no se rompe con un fatal error, simplemente omite esa pieza.
 */
function mi_pos_load_includes() {
	$includes = array(
		'includes/functions.php',
		'includes/class-mi-pos-cash-session.php',
		'includes/class-mi-pos-settings.php',
		'includes/class-mi-pos-reports.php',
		'includes/class-mi-pos-reports-page.php',
		'includes/class-mi-pos-refunds.php',
		'includes/class-mi-pos-refunds-page.php',
		'includes/class-mi-pos-sales-history.php',
		'includes/class-mi-pos-sales-history-page.php',
		'includes/class-mi-pos-export.php',
		'includes/class-mi-pos-rest-api.php',
		'includes/class-mi-pos-admin-page.php',
		'includes/class-mi-pos-checkout.php',
		'includes/class-mi-pos-telegram-notifier.php',
	);

	$missing = array();

	foreach ( $includes as $file ) {
		$full_path = MI_POS_PATH . $file;

		if ( file_exists( $full_path ) ) {
			require_once $full_path;
		} else {
			$missing[] = $file;
		}
	}

	if ( ! empty( $missing ) ) {
		add_action(
			'admin_notices',
			function () use ( $missing ) {
				echo '<div class="notice notice-error"><p><strong>Mi POS:</strong> ';
				echo esc_html__( 'faltan estos archivos en la carpeta del plugin, por lo que algunas funciones no van a estar disponibles hasta que los subas:', 'mi-pos' );
				echo '</p><ul style="margin-left:20px;list-style:disc;">';
				foreach ( $missing as $file ) {
					echo '<li><code>' . esc_html( $file ) . '</code></li>';
				}
				echo '</ul></div>';
			}
		);
	}
}

/**
 * Punto de entrada del plugin.
 *
 * Se engancha a 'plugins_loaded' en vez de ejecutarse directamente al leer
 * este archivo, porque en ese momento ya podemos estar seguros de que todos
 * los demás plugins (incluido WooCommerce) ya fueron cargados por WordPress.
 */
function mi_pos_init() {
	if ( ! mi_pos_check_dependencies() ) {
		return;
	}

	mi_pos_load_includes();

	if ( class_exists( 'Mi_POS_REST_API' ) ) {
		new Mi_POS_REST_API();
	}
	
	if ( class_exists( 'Mi_POS_Admin_Page' ) ) {
		new Mi_POS_Admin_Page();
	}

	if ( class_exists( 'Mi_POS_Settings' ) ) {
		new Mi_POS_Settings();
	}

	if ( class_exists( 'Mi_POS_Cash_Session' ) ) {
		new Mi_POS_Cash_Session();
	}

	if ( class_exists( 'Mi_POS_Export' ) ) {
		new Mi_POS_Export();
	}

	if ( class_exists( 'Mi_POS_Reports' ) ) {
		new Mi_POS_Reports();
	}

	if ( class_exists( 'Mi_POS_Reports_Page' ) ) {
		new Mi_POS_Reports_Page();
	}

	if ( class_exists( 'Mi_POS_Refunds' ) ) {
		new Mi_POS_Refunds();
	}

	if ( class_exists( 'Mi_POS_Refunds_Page' ) ) {
		new Mi_POS_Refunds_Page();
	}

	if ( class_exists( 'Mi_POS_Sales_History' ) ) {
		new Mi_POS_Sales_History();
	}

	if ( class_exists( 'Mi_POS_Sales_History_Page' ) ) {
		new Mi_POS_Sales_History_Page();
	}


	if ( class_exists( 'Mi_POS_Checkout' ) ) {
		new Mi_POS_Checkout();
	}

	if ( class_exists( 'Mi_POS_Telegram_Notifier' ) ) {
		new Mi_POS_Telegram_Notifier();
	}
}
add_action( 'plugins_loaded', 'mi_pos_init' );

/**
 * Hook de activación: crea la tabla de sesiones de caja.
 *
 * Se registra aquí (no dentro de mi_pos_init, que corre en 'plugins_loaded')
 * porque register_activation_hook debe llamarse en el archivo principal del
 * plugin, fuera de cualquier otro hook, para que WordPress lo reconozca
 * correctamente al activar el plugin.
 */
function mi_pos_activate() {
	// La clase puede no estar cargada aún en este punto del ciclo de vida,
	// así que la incluimos directamente si hace falta.
	if ( ! class_exists( 'Mi_POS_Cash_Session' ) ) {
		require_once MI_POS_PATH . 'includes/class-mi-pos-cash-session.php';
	}

	Mi_POS_Cash_Session::create_table();
	Mi_POS_Cash_Session::create_movements_table();
}
register_activation_hook( __FILE__, 'mi_pos_activate' );
