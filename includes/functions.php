<?php
/**
 * functions.php
 *
 * Funciones auxiliares reutilizables en distintas partes del plugin.
 */

// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cantidad de decimales que debe usar el POS al mostrar/redondear dinero.
 *
 * Reutiliza el ajuste NATIVO de WooCommerce (WooCommerce → Ajustes →
 * General → Opciones de moneda → "Número de decimales"), en vez de crear
 * un ajuste propio: así el POS y la tienda online siempre están de
 * acuerdo sobre cómo se representa el dinero, sin riesgo de que queden
 * dos configuraciones contradictorias. En países como Chile, se pone en
 * 0 (sin centavos); en países que sí usan centavos, se deja en 2.
 *
 * @return int
 */
function mi_pos_get_price_decimals() {
	return function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
}

/**
 * Redondea un monto de dinero a la cantidad de decimales configurada.
 * Atajo usado en todo el plugin en vez de escribir
 * round( $x, mi_pos_get_price_decimals() ) repetidamente.
 *
 * @param float $amount
 * @return float
 */
function mi_pos_round_price( $amount ) {
	return round( (float) $amount, mi_pos_get_price_decimals() );
}

/**
 * Tolerancia a usar al comparar dos montos de dinero (ej. "¿el pago
 * cuadra con el total?"), pensada para absorber pequeñas diferencias de
 * redondeo entre cálculos hechos por separado (no para ocultar errores
 * reales). Se ajusta según la cantidad de decimales: con centavos, medio
 * centavo de margen por línea; sin decimales, hasta 1 unidad completa de
 * margen (ya que ahí el "centavo" más chico posible ya es la unidad
 * entera).
 *
 * @return float
 */
function mi_pos_price_tolerance() {
	return mi_pos_get_price_decimals() > 0 ? 0.02 : 1.0;
}

/**
 * Devuelve un número de versión para un archivo de assets (JS/CSS),
 * basado en su fecha de modificación real en el servidor — en vez de la
 * constante fija MI_POS_VERSION.
 *
 * Esto es importante: si usáramos siempre el mismo número de versión, el
 * navegador (o cualquier caché intermedio) podría seguir sirviendo una
 * versión vieja de un archivo después de actualizarlo, sin que el
 * usuario note ningún error — solo vería que "los cambios no se
 * aplicaron". Al usar filemtime(), la URL del archivo cambia
 * automáticamente cada vez que se modifica, forzando al navegador a
 * pedir la versión nueva.
 *
 * @param string $relative_path Ruta relativa a la carpeta del plugin, ej. 'assets/js/session.js'.
 * @return string
 */
function mi_pos_asset_version( $relative_path ) {
	$full_path = MI_POS_PATH . ltrim( $relative_path, '/' );

	return file_exists( $full_path ) ? (string) filemtime( $full_path ) : MI_POS_VERSION;
}

/**
 * Encola Bootstrap (CSS + el bundle de JS, que ya incluye Popper para
 * los modales/tooltips) en la pantalla actual del admin. Se sirve desde
 * el propio plugin (assets/vendor/bootstrap/), no desde un CDN externo,
 * para no depender de una llamada de red externa cada vez que alguien
 * abre el POS.
 *
 * Cada pantalla del plugin llama a esto dentro de su propio
 * enqueue_assets(), antes de encolar pos.css/sus propios scripts — así
 * nuestros estilos/scripts pueden apoyarse en las clases y el JS de
 * Bootstrap.
 */
function mi_pos_enqueue_bootstrap() {
	wp_enqueue_style(
		'mi-pos-bootstrap',
		MI_POS_URL . 'assets/vendor/bootstrap/css/bootstrap.min.css',
		array(),
		mi_pos_asset_version( 'assets/vendor/bootstrap/css/bootstrap.min.css' )
	);

	wp_enqueue_script(
		'mi-pos-bootstrap',
		MI_POS_URL . 'assets/vendor/bootstrap/js/bootstrap.bundle.min.js',
		array(),
		mi_pos_asset_version( 'assets/vendor/bootstrap/js/bootstrap.bundle.min.js' ),
		true
	);
}

/**
 * Da forma a una orden de WooCommerce como "una venta" en el formato que
 * usa el POS para mostrarla — tanto en el reporte de cierre de caja como
 * en el historial de ventas, para que ambos se vean exactamente igual.
 *
 * Incluye el desglose de pago (efectivo/tarjeta/transferencia) y el
 * detalle de cada producto (SKU, nombre, marca, categoría, unidades,
 * costo unitario, precio de venta unitario con impuesto incluido).
 *
 * @param WC_Order $order
 * @return array
 */
function mi_pos_format_sale_for_display( WC_Order $order ) {
	$brand_taxonomy = class_exists( 'Mi_POS_Settings' ) ? Mi_POS_Settings::get_brand_taxonomy() : '';

	$order_cash     = (float) $order->get_meta( '_mi_pos_payment_cash_amount' );
	$order_card     = (float) $order->get_meta( '_mi_pos_payment_card_amount' );
	$order_transfer = (float) $order->get_meta( '_mi_pos_payment_transfer_amount' );

	$items = array();

	foreach ( $order->get_items() as $item_id => $item ) {
		$product  = $item->get_product();
		$quantity = $item->get_quantity();

		// Cuánto de esta línea ya se devolvió — mismo dato que usa la
		// pantalla de Devoluciones, para que el cajero vea en el
		// historial si un producto ya no está realmente en manos del
		// cliente (y no se confunda pensando que la venta sigue en pie).
		$refunded_qty = abs( (int) $order->get_qty_refunded_for_item( $item_id ) );

		// Costo total de la línea (ya multiplicado por la cantidad),
		// dividido para obtener el costo por unidad a mostrar.
		$line_cost = method_exists( $item, 'get_cogs_value' ) ? (float) $item->get_cogs_value() : 0.0;
		$unit_cost = $quantity > 0 ? $line_cost / $quantity : 0.0;

		// Precio al que se vendió (con impuesto incluido, tal como lo vio
		// el cliente), por unidad.
		$line_total_incl_tax = (float) $item->get_total() + (float) $item->get_total_tax();
		$unit_price_sold     = $quantity > 0 ? $line_total_incl_tax / $quantity : 0.0;

		$items[] = array(
			'sku'          => $product ? $product->get_sku() : '',
			'name'         => $item->get_name(),
			'brand'        => $brand_taxonomy && $product
				? implode( ', ', wp_get_post_terms( $item->get_product_id(), $brand_taxonomy, array( 'fields' => 'names' ) ) )
				: '',
			'categories'   => $product
				? implode( ', ', wp_get_post_terms( $item->get_product_id(), 'product_cat', array( 'fields' => 'names' ) ) )
				: '',
			'quantity'     => $quantity,
			'refunded_qty' => $refunded_qty,
			'unit_cost'    => mi_pos_round_price( $unit_cost ),
			'unit_price'   => mi_pos_round_price( $unit_price_sold ),
		);
	}

	return array(
		'order_id'     => $order->get_id(),
		'order_number' => $order->get_order_number(),
		'date'         => $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d H:i' ) : '',
		'total'        => mi_pos_round_price( (float) $order->get_total() ),
		'payment'      => array(
			'cash'     => mi_pos_round_price( $order_cash ),
			'card'     => mi_pos_round_price( $order_card ),
			'transfer' => mi_pos_round_price( $order_transfer ),
		),
		'items'        => $items,
	);
}