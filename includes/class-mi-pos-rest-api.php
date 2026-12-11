<?php
/**
 * Mi_POS_REST_API
 *
 * Registra el/los endpoint(s) REST propios del plugin bajo el namespace
 * "mi-pos/v1", y contiene la lógica para buscar productos de WooCommerce
 * que el JavaScript del POS consume mediante fetch().
 */

// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mi_POS_REST_API {

	/**
	 * Namespace de nuestras rutas REST.
	 * Resultado final de las URLs: /wp-json/mi-pos/v1/...
	 */
	const NAMESPACE_ = 'mi-pos/v1';

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registra todas las rutas REST del plugin.
	 */
	public function register_routes() {
		register_rest_route(
			self::NAMESPACE_,
			'/products/search',
			array(
				'methods'             => WP_REST_Server::READABLE, // GET
				'callback'            => array( $this, 'search_products' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'q' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => function ( $value ) {
							// Evita búsquedas vacías o de un solo caracter (ruido innecesario).
							return is_string( $value ) && strlen( trim( $value ) ) >= 2;
						},
					),
				),
			)
		);
	}

	/**
	 * Verifica que quien hace la petición tenga permiso de usar el POS.
	 *
	 * Usamos la capability nativa de WooCommerce 'manage_woocommerce'.
	 * Esto también exige que la petición venga autenticada (cookie de sesión
	 * + nonce válido), por lo que un usuario no logueado nunca pasa este check.
	 */
	public function check_permission() {
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Callback principal: busca productos por SKU exacto primero,
	 * y si no hay coincidencia, por nombre/SKU parcial.
	 *
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response
	 */
	public function search_products( WP_REST_Request $request ) {
		$query = trim( $request->get_param( 'q' ) );

		// --- Paso 1: intento de match EXACTO por SKU (flujo de escaneo) ---
		$product_id = wc_get_product_id_by_sku( $query );

		if ( $product_id ) {
			$product = wc_get_product( $product_id );

			// Por seguridad: nos aseguramos de que el producto exista y esté publicado.
			if ( $product && 'publish' === $product->get_status() ) {
				return rest_ensure_response(
					array(
						'exact_match' => true,
						'products'    => array( $this->format_product( $product ) ),
					)
				);
			}
		}

		// --- Paso 2: no hubo match exacto -> búsqueda parcial (flujo manual) ---
		$products = wc_get_products(
			array(
				'status'  => 'publish',
				'limit'   => 20,      // tope razonable para no traer resultados excesivos
				'orderby' => 'title',
				'order'   => 'ASC',
				's'       => $query,  // busca coincidencia parcial en el título del producto
			)
		);

		return rest_ensure_response(
			array(
				'exact_match' => false,
				'products'    => array_map( array( $this, 'format_product' ), $products ),
			)
		);
	}

	/**
	 * Da forma al producto para la respuesta JSON, devolviendo solo los
	 * campos que el frontend del POS necesita (no el objeto completo de WC,
	 * que es mucho más pesado de lo necesario).
	 *
	 * @param WC_Product $product
	 * @return array
	 */
	private function format_product( WC_Product $product ) {
		return array(
			'id'         => $product->get_id(),
			'name'       => $product->get_name(),
			'sku'        => $product->get_sku(),
			'price'      => $product->get_price(),
			'cost'       => $this->get_product_cost( $product ),
			'stock_qty'  => $product->get_stock_quantity(),
			'in_stock'   => $product->is_in_stock(),
			'image_url'  => wp_get_attachment_image_url( $product->get_image_id(), 'thumbnail' ),
		);
	}

	/**
	 * Costo (Cost of Goods Sold) del producto, nativo de WooCommerce
	 * 10.3+. Si la tienda no tiene esa versión o la función está
	 * deshabilitada, simplemente devuelve 0.
	 *
	 * Salvaguarda para productos variables: según la documentación de
	 * WooCommerce, una variación sin costo propio debería heredar
	 * automáticamente el del producto padre — pero como esta función es
	 * bastante nueva, no confiamos ciegamente en que esa herencia
	 * funcione en todas las versiones. Si el costo de la variación sale
	 * en 0, buscamos directamente el costo del padre como respaldo.
	 *
	 * @param WC_Product $product
	 * @return float
	 */
	private function get_product_cost( WC_Product $product ) {
		if ( ! method_exists( $product, 'get_cogs_effective_value' ) ) {
			return 0.0;
		}

		$cost = (float) $product->get_cogs_effective_value();

		if ( $cost <= 0 && $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );

			if ( $parent && method_exists( $parent, 'get_cogs_effective_value' ) ) {
				$cost = (float) $parent->get_cogs_effective_value();
			}
		}

		return $cost;
	}
}