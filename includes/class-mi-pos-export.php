<?php
/**
 * Mi_POS_Export
 *
 * Genera y sirve la descarga del reporte de una sesión de caja en
 * formato .xlsx. Usa el mecanismo nativo de WordPress admin-post.php
 * (en vez de forzar esto a través de la REST API), porque es una
 * descarga de archivo binario disparada por un click — no una petición
 * que necesite devolver JSON.
 */

// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mi_POS_Export {

	public function __construct() {
		add_action( 'admin_post_mi_pos_export_session', array( $this, 'handle_export' ) );
		add_action( 'admin_post_mi_pos_export_period', array( $this, 'handle_export_period' ) );
	}

	public function handle_export() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'No tienes permiso para realizar esta acción.', 'mi-pos' ) );
		}

		check_admin_referer( 'mi_pos_export_session' );

		$session_id = isset( $_GET['session_id'] ) ? absint( $_GET['session_id'] ) : 0;

		if ( ! $session_id ) {
			wp_die( esc_html__( 'Falta el ID de la sesión a exportar.', 'mi-pos' ) );
		}

		if ( ! class_exists( 'ZipArchive' ) ) {
			wp_die( esc_html__( 'Tu servidor no tiene la extensión ZipArchive de PHP habilitada, necesaria para generar archivos Excel.', 'mi-pos' ) );
		}

		$cash_session = new Mi_POS_Cash_Session();
		$report       = $cash_session->get_report_for_export( $session_id );

		if ( ! $report ) {
			wp_die( esc_html__( 'No se encontró la sesión indicada.', 'mi-pos' ) );
		}

		require_once MI_POS_PATH . 'includes/class-mi-pos-xlsx-writer.php';

		$writer = new Mi_POS_XLSX_Writer();
		$this->build_rows( $writer, $report );

		$filename = 'reporte-caja-' . $report['session_id'] . '.xlsx';
		$writer->output( $filename );
	}

	/**
	 * Maneja la exportación del reporte de período (semanal/mensual).
	 */
	public function handle_export_period() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'No tienes permiso para realizar esta acción.', 'mi-pos' ) );
		}

		check_admin_referer( 'mi_pos_export_period' );

		$count = isset( $_GET['count'] ) ? absint( $_GET['count'] ) : 0;

		if ( ! in_array( $count, array( 7, 30 ), true ) ) {
			wp_die( esc_html__( 'Período inválido.', 'mi-pos' ) );
		}

		if ( ! class_exists( 'ZipArchive' ) ) {
			wp_die( esc_html__( 'Tu servidor no tiene la extensión ZipArchive de PHP habilitada, necesaria para generar archivos Excel.', 'mi-pos' ) );
		}

		if ( ! class_exists( 'Mi_POS_Reports' ) ) {
			require_once MI_POS_PATH . 'includes/class-mi-pos-reports.php';
		}

		$reports = new Mi_POS_Reports();
		$report  = $reports->build_period_report( $count );

		require_once MI_POS_PATH . 'includes/class-mi-pos-xlsx-writer.php';

		$writer = new Mi_POS_XLSX_Writer();
		$this->build_period_rows( $writer, $report, $count );

		$filename = 'reporte-' . $count . 'dias.xlsx';
		$writer->output( $filename );
	}

	/**
	 * Arma las filas del Excel del reporte de período.
	 *
	 * @param Mi_POS_XLSX_Writer $writer
	 * @param array              $report
	 * @param int                $count
	 */
	private function build_period_rows( Mi_POS_XLSX_Writer $writer, array $report, $count ) {
		$writer->add_row( array( 'Reporte de los últimos ' . $count . ' días' ) );
		$writer->add_row( array( 'Sesiones incluidas', $report['session_count'] ) );
		$writer->add_row( array( 'Ventas', $report['order_count'] ) );
		$writer->add_row( array() );

		$writer->add_row( array( 'Ingresos', $report['total_income'] ) );
		$writer->add_row( array( 'Ganancia', $report['total_profit'] ) );
		$writer->add_row( array( 'Ticket promedio', $report['average_ticket'] ) );
		$writer->add_row( array( 'Total efectivo', $report['total_cash'] ) );
		$writer->add_row( array( 'Total tarjeta', $report['total_card'] ) );
		$writer->add_row( array( 'Total transferencia', $report['total_transfer'] ) );
		$writer->add_row( array() );

		$writer->add_row( array( 'Top productos por unidades' ) );
		$writer->add_row( array( 'Producto', 'Unidades' ) );
		foreach ( $report['top_products_by_qty'] as $product ) {
			$writer->add_row( array( $product['name'], $product['quantity'] ) );
		}
		$writer->add_row( array() );

		$writer->add_row( array( 'Top productos por ingreso' ) );
		$writer->add_row( array( 'Producto', 'Ingreso' ) );
		foreach ( $report['top_products_by_revenue'] as $product ) {
			$writer->add_row( array( $product['name'], mi_pos_round_price( $product['revenue'] ) ) );
		}
		$writer->add_row( array() );

		$writer->add_row( array( 'Unidades por marca' ) );
		$writer->add_row( array( 'Marca', 'Unidades' ) );
		foreach ( $report['by_brand'] as $row ) {
			$writer->add_row( array( $row['name'], $row['quantity'] ) );
		}
		$writer->add_row( array() );

		$writer->add_row( array( 'Unidades por categoría' ) );
		$writer->add_row( array( 'Categoría', 'Unidades' ) );
		foreach ( $report['by_category'] as $row ) {
			$writer->add_row( array( $row['name'], $row['quantity'] ) );
		}
		$writer->add_row( array() );

		$writer->add_row( array( 'Desempeño por cajero' ) );
		$writer->add_row( array( 'Cajero', 'Sesiones', 'Ventas', 'Ingresos' ) );
		foreach ( $report['by_cashier'] as $row ) {
			$writer->add_row( array( $row['cashier_name'], $row['session_count'], $row['order_count'], $row['total_income'] ) );
		}
	}

	/**
	 * Arma las filas del Excel a partir del reporte ya calculado:
	 * datos generales de la sesión, totales, y el detalle de ventas
	 * agrupado (cada línea de producto junto al número de venta y su
	 * desglose de pago).
	 *
	 * @param Mi_POS_XLSX_Writer $writer
	 * @param array              $report
	 */
	private function build_rows( Mi_POS_XLSX_Writer $writer, array $report ) {
		$writer->add_row( array( 'Reporte de cierre de caja #' . $report['session_id'] ) );
		$writer->add_row( array( 'Cajero', $report['cashier_name'] ) );
		$writer->add_row( array( 'Apertura', $report['opened_at'] ) );
		$writer->add_row( array( 'Cierre', $report['closed_at'] ) );
		$writer->add_row( array( 'Monto inicial de caja', $report['opening_amount'] ) );
		$writer->add_row( array() );

		$writer->add_row( array( 'Ingresos', $report['total_income'] ) );
		$writer->add_row( array( 'Reembolsos', $report['total_refunded'] ) );
		$writer->add_row( array( 'Ingreso neto', $report['net_income'] ) );
		$writer->add_row( array( 'Ganancia', $report['total_profit'] ) );
		$writer->add_row( array( 'Total efectivo (ventas)', $report['total_cash'] ) );
		$writer->add_row( array( 'Total tarjeta', $report['total_card'] ) );
		$writer->add_row( array( 'Total transferencia', $report['total_transfer'] ) );
		$writer->add_row( array( 'Reembolsos en efectivo', $report['total_refund_cash'] ) );
		$writer->add_row( array( 'Reembolsos en tarjeta', $report['total_refund_card'] ) );
		$writer->add_row( array( 'Reembolsos por transferencia', $report['total_refund_transfer'] ) );
		$writer->add_row( array( 'Ingresos manuales a caja', $report['total_cash_in'] ) );
		$writer->add_row( array( 'Retiros manuales de caja', $report['total_cash_out'] ) );
		$writer->add_row( array( 'Efectivo esperado en caja', $report['expected_final_cash'] ) );
		$writer->add_row( array() );

		$writer->add_row( array( 'Movimientos de caja' ) );
		$writer->add_row( array( 'Hora', 'Tipo', 'Monto', 'Motivo' ) );
		foreach ( $report['cash_movements'] as $movement ) {
			$writer->add_row(
				array(
					$movement['created_at'],
					'in' === $movement['type'] ? 'Ingreso' : 'Retiro',
					$movement['amount'],
					$movement['reason'],
				)
			);
		}
		$writer->add_row( array() );

		$writer->add_row(
			array(
				'Venta #',
				'SKU',
				'Producto',
				'Marca',
				'Categoría',
				'Unidades',
				'Unidades reembolsadas',
				'Costo unit.',
				'Precio vendido',
				'Pago efectivo',
				'Pago tarjeta',
				'Pago transferencia',
			)
		);

		foreach ( $report['sales'] as $sale ) {
			foreach ( $sale['items'] as $item ) {
				$writer->add_row(
					array(
						$sale['order_number'],
						$item['sku'],
						$item['name'],
						$item['brand'],
						$item['categories'],
						$item['quantity'],
						$item['refunded_qty'],
						$item['unit_cost'],
						$item['unit_price'],
						$sale['payment']['cash'],
						$sale['payment']['card'],
						$sale['payment']['transfer'],
					)
				);
			}
		}
	}
}