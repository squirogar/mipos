<?php
// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap mi-pos-wrap">
	<div class="container-fluid px-0">
		<h1 class="h3 mb-3"><?php esc_html_e( 'Historial de Ventas', 'mi-pos' ); ?></h1>

		<div class="card mb-3">
			<div class="card-body">
				<div class="row g-2 align-items-end">
					<div class="col-md-3">
						<label class="form-label small"><?php esc_html_e( 'Número de pedido', 'mi-pos' ); ?></label>
						<input type="text" id="mi-pos-history-order-number" class="form-control" />
					</div>
					<div class="col-md-3">
						<label class="form-label small"><?php esc_html_e( 'Producto o SKU', 'mi-pos' ); ?></label>
						<input type="text" id="mi-pos-history-product" class="form-control" />
					</div>
					<div class="col-md-2">
						<label class="form-label small"><?php esc_html_e( 'Desde', 'mi-pos' ); ?></label>
						<input type="date" id="mi-pos-history-date-from" class="form-control" />
					</div>
					<div class="col-md-2">
						<label class="form-label small"><?php esc_html_e( 'Hasta', 'mi-pos' ); ?></label>
						<input type="date" id="mi-pos-history-date-to" class="form-control" />
					</div>
					<div class="col-md-2 d-flex gap-2">
						<button type="button" id="mi-pos-history-search-btn" class="btn btn-primary flex-fill">
							<?php esc_html_e( 'Buscar', 'mi-pos' ); ?>
						</button>
						<button type="button" id="mi-pos-history-clear-btn" class="btn btn-outline-secondary">
							<?php esc_html_e( 'Limpiar', 'mi-pos' ); ?>
						</button>
					</div>
				</div>
			</div>
		</div>

		<div id="mi-pos-history-status" class="text-muted mb-3"></div>

		<div id="mi-pos-history-list" class="d-flex flex-column gap-2"></div>

		<div id="mi-pos-history-pagination" class="d-flex align-items-center gap-3 mt-3"></div>
	</div>
</div>