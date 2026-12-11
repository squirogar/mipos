<?php
// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap mi-pos-wrap">
	<div class="container-fluid px-0">
		<h1 class="h3 mb-3"><?php esc_html_e( 'Reportes', 'mi-pos' ); ?></h1>

		<ul class="nav nav-pills">
			<li class="nav-item p-2">
				<button type="button" class="nav-link mi-pos-report-tab active" data-count="7">
					<?php esc_html_e( 'Últimos 7 días', 'mi-pos' ); ?>
				</button>
			</li>
			<li class="nav-item p-2">
				<button type="button" class="nav-link mi-pos-report-tab" data-count="30">
					<?php esc_html_e( 'Últimos 30 días', 'mi-pos' ); ?>
				</button>
			</li>
		</ul>

		<div id="mi-pos-period-status" class="text-muted mb-3"></div>

		<div id="mi-pos-period-report" class="card">
			<div class="card-body">

				<h5 id="mi-pos-period-meta" class="text-muted"></h5>

				<div class="row row-cols-2 row-cols-md-3 row-cols-xl-6 g-3 mb-4">
					<div class="col">
						<div class="card text-center h-100 bg-light">
							<div class="card-body py-3">
								<div class="text-muted"><?php esc_html_e( 'Ingresos', 'mi-pos' ); ?></div>
								<div class="fs-4 fw-bold text-primary" id="mi-pos-period-income">$0.00</div>
								<div id="mi-pos-period-income-change"></div>
							</div>
						</div>
					</div>
					<div class="col">
						<div class="card text-center h-100 bg-light">
							<div class="card-body py-3">
								<div class="text-muted"><?php esc_html_e( 'Ganancia', 'mi-pos' ); ?></div>
								<div class="fs-4 fw-bold text-primary" id="mi-pos-period-profit">$0.00</div>
								<div id="mi-pos-period-profit-change"></div>
							</div>
						</div>
					</div>
					<div class="col">
						<div class="card text-center h-100 bg-light">
							<div class="card-body py-3">
								<div class="text-muted"><?php esc_html_e( 'Ticket promedio', 'mi-pos' ); ?></div>
								<div class="fs-4 fw-bold text-primary" id="mi-pos-period-avg-ticket">$0.00</div>
							</div>
						</div>
					</div>
					<div class="col">
						<div class="card text-center h-100 bg-light">
							<div class="card-body py-3">
								<div class="text-muted"><?php esc_html_e( 'Efectivo', 'mi-pos' ); ?></div>
								<div class="fs-4 fw-bold text-primary" id="mi-pos-period-cash">$0.00</div>
							</div>
						</div>
					</div>
					<div class="col">
						<div class="card text-center h-100 bg-light">
							<div class="card-body py-3">
								<div class="text-muted"><?php esc_html_e( 'Tarjeta', 'mi-pos' ); ?></div>
								<div class="fs-4 fw-bold text-primary" id="mi-pos-period-card">$0.00</div>
							</div>
						</div>
					</div>
					<div class="col">
						<div class="card text-center h-100 bg-light">
							<div class="card-body py-3">
								<div class="text-muted"><?php esc_html_e( 'Transferencia', 'mi-pos' ); ?></div>
								<div class="fs-4 fw-bold text-primary" id="mi-pos-period-transfer">$0.00</div>
							</div>
						</div>
					</div>
				</div>

				<div class="row g-4 mb-4 mt-5">
					<div class="col-md-6 col-xl-3">
						<h3 class="h6"><?php esc_html_e( 'Top productos (unidades)', 'mi-pos' ); ?></h3>
						<div class="table-responsive">
							<table class="table table-sm table-striped">
								<thead>
									<tr>
										<th><?php esc_html_e( 'Producto', 'mi-pos' ); ?></th>
										<th><?php esc_html_e( 'Unidades', 'mi-pos' ); ?></th>
									</tr>
								</thead>
								<tbody id="mi-pos-period-top-qty"></tbody>
							</table>
						</div>
					</div>

					<div class="col-md-6 col-xl-3">
						<h3 class="h6"><?php esc_html_e( 'Top productos (ingreso)', 'mi-pos' ); ?></h3>
						<div class="table-responsive">
							<table class="table table-sm table-striped">
								<thead>
									<tr>
										<th><?php esc_html_e( 'Producto', 'mi-pos' ); ?></th>
										<th><?php esc_html_e( 'Ingreso', 'mi-pos' ); ?></th>
									</tr>
								</thead>
								<tbody id="mi-pos-period-top-revenue"></tbody>
							</table>
						</div>
					</div>

					<div class="col-md-6 col-xl-3">
						<h3 class="h6"><?php esc_html_e( 'Por marca', 'mi-pos' ); ?></h3>
						<div class="table-responsive">
							<table class="table table-sm table-striped">
								<thead>
									<tr>
										<th><?php esc_html_e( 'Marca', 'mi-pos' ); ?></th>
										<th><?php esc_html_e( 'Unidades', 'mi-pos' ); ?></th>
									</tr>
								</thead>
								<tbody id="mi-pos-period-by-brand"></tbody>
							</table>
						</div>
					</div>

					<div class="col-md-6 col-xl-3">
						<h3 class="h6"><?php esc_html_e( 'Por categoría', 'mi-pos' ); ?></h3>
						<div class="table-responsive">
							<table class="table table-sm table-striped">
								<thead>
									<tr>
										<th><?php esc_html_e( 'Categoría', 'mi-pos' ); ?></th>
										<th><?php esc_html_e( 'Unidades', 'mi-pos' ); ?></th>
									</tr>
								</thead>
								<tbody id="mi-pos-period-by-category"></tbody>
							</table>
						</div>
					</div>
				</div>

				<h3 class="h6 mt-5"><?php esc_html_e( 'Por cajero', 'mi-pos' ); ?></h3>
				<div class="table-responsive mb-3">
					<table class="table table-sm table-striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Cajero', 'mi-pos' ); ?></th>
								<th><?php esc_html_e( 'Sesiones', 'mi-pos' ); ?></th>
								<th><?php esc_html_e( 'Ventas', 'mi-pos' ); ?></th>
								<th><?php esc_html_e( 'Ingresos', 'mi-pos' ); ?></th>
							</tr>
						</thead>
						<tbody id="mi-pos-period-by-cashier"></tbody>
					</table>
				</div>

				<a id="mi-pos-period-export" href="#" class="btn btn-outline-secondary" target="_blank" rel="noopener">
					<?php esc_html_e( 'Descargar Excel', 'mi-pos' ); ?>
				</a>
			</div>
		</div>
	</div>
</div>