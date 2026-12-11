<?php
// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Los campos de dinero usan un "step" de 0.01 en países con centavos, o
// 1 en países que solo manejan números enteros (ej. Chile) — según el
// ajuste nativo de WooCommerce (Número de decimales).
$mi_pos_money_step = mi_pos_get_price_decimals() > 0 ? '0.01' : '1';
$mi_pos_session     = Mi_POS_Cash_Session::get_open_session();
?>
<div class="wrap mi-pos-wrap">
	<div class="container-fluid px-0">
		<h1 class="h3 mb-3"><?php esc_html_e( 'Punto de Venta', 'mi-pos' ); ?></h1>

		<div id="mi-pos-session-banner" class="alert alert-success d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
			<span>
				<?php
				printf(
					/* translators: 1: nombre del cajero, 2: hora de apertura */
					esc_html__( 'Caja abierta por %1$s desde las %2$s', 'mi-pos' ),
					esc_html( $mi_pos_session->cashier_name ),
					esc_html( date_i18n( 'H:i', strtotime( $mi_pos_session->opened_at ) ) )
				);
				?>
			</span>
			<div class="d-flex gap-2">
				<button type="button" id="mi-pos-open-movement-btn" class="btn btn-outline-secondary btn-sm">
					<?php esc_html_e( 'Movimiento de caja', 'mi-pos' ); ?>
				</button>
				<button type="button" id="mi-pos-close-session-btn" class="btn btn-outline-danger btn-sm">
					<?php esc_html_e( 'Cerrar caja', 'mi-pos' ); ?>
				</button>
			</div>
		</div>

		<!-- Reporte de cierre de caja. Oculto hasta que se cierre la caja. -->
		<div id="mi-pos-report-view" class="card mi-pos-hidden mb-4">
			<div class="card-body">
				<h2 class="h4 card-title"><?php esc_html_e( 'Reporte de cierre de caja', 'mi-pos' ); ?></h2>
				<h5 id="mi-pos-report-meta" class="text-muted card-text"></h5>

				<div class="row row-cols-2 row-cols-md-4 g-3 mb-4">
					<div class="col">
						<div class="card text-center h-100 bg-light">
							<div class="card-body py-3">
								<div><?php esc_html_e( 'Ingresos', 'mi-pos' ); ?></div>
								<div class="fs-3 fw-bold text-primary" id="mi-pos-report-income">$0.00</div>
							</div>
						</div>
					</div>
					<div class="col">
						<div class="card text-center h-100 bg-light">
							<div class="card-body py-3">
								<div><?php esc_html_e( 'Ganancia', 'mi-pos' ); ?></div>
								<div class="fs-3 fw-bold text-primary" id="mi-pos-report-profit">$0.00</div>
							</div>
						</div>
					</div>
					<div class="col">
						<div class="card text-center h-100 bg-light">
							<div class="card-body py-3">
								<div><?php esc_html_e( 'Efectivo', 'mi-pos' ); ?></div>
								<div class="fs-3 fw-bold text-primary" id="mi-pos-report-cash">$0.00</div>
							</div>
						</div>
					</div>
					<div class="col">
						<div class="card text-center h-100 bg-light">
							<div class="card-body py-3">
								<div><?php esc_html_e( 'Tarjeta', 'mi-pos' ); ?></div>
								<div class="fs-3 fw-bold text-primary" id="mi-pos-report-card">$0.00</div>
							</div>
						</div>
					</div>
					<div class="col">
						<div class="card text-center h-100 bg-light">
							<div class="card-body py-3">
								<div><?php esc_html_e( 'Transferencia', 'mi-pos' ); ?></div>
								<div class="fs-3 fw-bold text-primary" id="mi-pos-report-transfer">$0.00</div>
							</div>
						</div>
					</div>
					<div class="col">
						<div class="card text-center h-100 bg-light">
							<div class="card-body py-3">
								<div><?php esc_html_e( 'Reembolsos', 'mi-pos' ); ?></div>
								<div class="fs-3 fw-bold text-primary" id="mi-pos-report-refunded">$0.00</div>
							</div>
						</div>
					</div>
					<div class="col">
						<div class="card text-center h-100 border-success bg-success-subtle">
							<div class="card-body py-3">
								<div><?php esc_html_e( 'Efectivo esperado en caja', 'mi-pos' ); ?></div>
								<div class="fs-3 fw-bold text-success" id="mi-pos-report-expected-cash">$0.00</div>
							</div>
						</div>
					</div>
				</div>

				<h3 class="h5 mt-5"><?php esc_html_e( 'Movimientos de caja', 'mi-pos' ); ?></h3>
				<div class="table-responsive mb-4">
					<table class="table table-sm table-striped align-middle">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Hora', 'mi-pos' ); ?></th>
								<th><?php esc_html_e( 'Tipo', 'mi-pos' ); ?></th>
								<th><?php esc_html_e( 'Monto', 'mi-pos' ); ?></th>
								<th><?php esc_html_e( 'Motivo', 'mi-pos' ); ?></th>
							</tr>
						</thead>
						<tbody id="mi-pos-report-movements"></tbody>
					</table>
				</div>

				<h3 class="h5 mt-5"><?php esc_html_e( 'Productos vendidos', 'mi-pos' ); ?></h3>
				<p class="text-muted small">
					<?php esc_html_e( 'Los productos están agrupados por venta. El método de pago mostrado corresponde a la venta completa.', 'mi-pos' ); ?>
				</p>
				<div class="table-responsive mb-3">
					<table class="table table-sm table-hover align-middle">
						<thead>
							<tr>
								<th><?php esc_html_e( 'SKU', 'mi-pos' ); ?></th>
								<th><?php esc_html_e( 'Producto', 'mi-pos' ); ?></th>
								<th><?php esc_html_e( 'Marca', 'mi-pos' ); ?></th>
								<th><?php esc_html_e( 'Categoría', 'mi-pos' ); ?></th>
								<th><?php esc_html_e( 'Unidades', 'mi-pos' ); ?></th>
								<th><?php esc_html_e( 'Costo unit.', 'mi-pos' ); ?></th>
								<th><?php esc_html_e( 'Precio vendido', 'mi-pos' ); ?></th>
								<th><?php esc_html_e( 'Reembolsado', 'mi-pos' ); ?></th>
							</tr>
						</thead>
						<tbody id="mi-pos-report-products"></tbody>
					</table>
				</div>

				<div class="d-flex gap-2">
					<a id="mi-pos-report-export" href="#" class="btn btn-outline-secondary" target="_blank" rel="noopener">
						<?php esc_html_e( 'Descargar Excel', 'mi-pos' ); ?>
					</a>
					<button type="button" id="mi-pos-report-continue" class="btn btn-primary">
						<?php esc_html_e( 'Continuar (abrir nueva caja)', 'mi-pos' ); ?>
					</button>
				</div>
			</div>
		</div>

		<div id="mi-pos-main-content">
			<div class="row g-4">

				<!-- Columna izquierda: búsqueda/escaneo + resultados -->
				<div class="col-lg-8" id="mi-pos-app">

					<!-- Input único: recibe tanto texto escrito a mano como el "tecleo"
					     del lector de código de barras. autofocus + el JS que le
					     devuelve el foco tras cada acción mantienen al cajero sin
					     necesidad de tocar el mouse. -->
					<input
						type="text"
						id="mi-pos-search"
						class="form-control form-control-lg mb-2"
						placeholder="<?php esc_attr_e( 'Escanea un código o escribe el nombre/SKU del producto...', 'mi-pos' ); ?>"
						autocomplete="off"
						autofocus
					/>

					<div id="mi-pos-status" class="text-muted mb-2" aria-live="polite"></div>

					<!-- Grid de resultados (búsqueda manual, o SKU con múltiples coincidencias) -->
					<div id="mi-pos-grid" class="row row-cols-2 row-cols-md-3 row-cols-xl-4 g-3"></div>

				</div>

				<!-- Columna derecha: carrito de la venta en curso -->
				<div class="col-lg-4">
					<div class="card mi-pos-cart-card">
						<div class="card-header fw-bold"><?php esc_html_e( 'Carrito', 'mi-pos' ); ?></div>

						<div class="card-body p-0 mi-pos-cart-scroll">
							<ul id="mi-pos-cart-items" class="list-group list-group-flush">
								<li class="list-group-item text-muted" id="mi-pos-cart-empty-msg">
									<?php esc_html_e( 'El carrito está vacío.', 'mi-pos' ); ?>
								</li>
							</ul>
						</div>

						<div class="card-footer">
							<div id="mi-pos-cart-status" class="small mb-2" aria-live="polite"></div>

							<div class="d-flex justify-content-between fw-bold mb-1">
								<span><?php esc_html_e( 'Subtotal:', 'mi-pos' ); ?></span>
								<span id="mi-pos-cart-total">$0.00</span>
							</div>
							<p class="text-muted small mb-3">
								<?php esc_html_e( 'El impuesto se calcula al presionar "Finalizar venta".', 'mi-pos' ); ?>
							</p>

							<div class="d-grid gap-2">
								<button type="button" id="mi-pos-cart-clear" class="btn btn-outline-secondary" disabled>
									<?php esc_html_e( 'Vaciar carrito', 'mi-pos' ); ?>
								</button>
								<button type="button" id="mi-pos-cart-checkout" class="btn btn-primary" disabled>
									<?php esc_html_e( 'Finalizar venta', 'mi-pos' ); ?>
								</button>
							</div>

							<div id="mi-pos-checkout-status" class="small mt-2" aria-live="polite"></div>
						</div>
					</div>
				</div>

			</div>
		</div>

		<!-- Modal de confirmación de producto -->
		<div class="modal fade" id="mi-pos-confirm-modal" tabindex="-1" aria-hidden="true">
			<div class="modal-dialog modal-dialog-scrollable modal-dialog-centered">
				<div class="modal-content">
					<div class="modal-header">
						<h5 class="modal-title" id="mi-pos-confirm-name"></h5>
						<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
					</div>
					<div class="modal-body text-center">
						<img id="mi-pos-confirm-image" class="img-fluid rounded mb-3 mi-pos-confirm-image" src="" alt="" />
						<p class="mb-1 fs-5">SKU: <span id="mi-pos-confirm-sku"></span></p>
						<p class="fs-3 fw-bold text-primary mb-1" id="mi-pos-confirm-price"></p>
						<p class="fs-5 mb-2">Costo: <span id="mi-pos-confirm-cost"></span></p>
						<p class="fs-5 mb-3" id="mi-pos-confirm-stock"></p>

						<div class="row justify-content-center mb-3">
							<div class="col-6">
								<label for="mi-pos-confirm-qty" class="form-label fs-5"><?php esc_html_e( 'Cantidad', 'mi-pos' ); ?></label>
								<input type="number" id="mi-pos-confirm-qty" class="fs-5 form-control text-center" min="1" value="1" />
							</div>
						</div>

						<div class="form-check text-start mb-2">
							<input class="form-check-input" type="checkbox" id="mi-pos-confirm-price-toggle" />
							<label class="form-check-label" for="mi-pos-confirm-price-toggle">
								<?php esc_html_e( 'Modificar precio (ej. producto dañado)', 'mi-pos' ); ?>
							</label>
						</div>

						<div id="mi-pos-confirm-price-override" class="mi-pos-hidden text-start bg-warning-subtle border rounded p-3">
							<label for="mi-pos-confirm-new-price" class="form-label small"><?php esc_html_e( 'Nuevo precio:', 'mi-pos' ); ?></label>
							<input type="number" id="mi-pos-confirm-new-price" class="form-control mb-2" min="0.01" step="<?php echo esc_attr( $mi_pos_money_step ); ?>" />

							<label for="mi-pos-confirm-price-reason" class="form-label small"><?php esc_html_e( 'Motivo (obligatorio):', 'mi-pos' ); ?></label>
							<input type="text" id="mi-pos-confirm-price-reason" class="form-control" placeholder="<?php esc_attr_e( 'Ej. Producto dañado', 'mi-pos' ); ?>" />
						</div>
					</div>
					<div class="modal-footer">
						<button type="button" id="mi-pos-confirm-cancel" class="btn btn-outline-secondary" data-bs-dismiss="modal">
							<?php esc_html_e( 'Cancelar / Buscar otro', 'mi-pos' ); ?>
						</button>
						<button type="button" id="mi-pos-confirm-add" class="btn btn-primary">
							<?php esc_html_e( 'Agregar al carrito', 'mi-pos' ); ?>
						</button>
					</div>
				</div>
			</div>
		</div>

		<!-- Modal de selección de método(s) de pago. Se abre al presionar "Finalizar venta". -->
		<div class="modal fade" id="mi-pos-payment-modal" tabindex="-1" aria-hidden="true">
			<div class="modal-dialog modal-dialog-scrollable modal-dialog-centered">
				<div class="modal-content">
					<div class="modal-header">
						<h5 class="modal-title"><?php esc_html_e( 'Método de pago', 'mi-pos' ); ?></h5>
						<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
					</div>
					<div class="modal-body">
						<p class="d-flex justify-content-between text-muted mb-1">
							<?php esc_html_e( 'Subtotal:', 'mi-pos' ); ?>
							<span id="mi-pos-payment-subtotal">$0.00</span>
						</p>
						<p class="d-flex justify-content-between text-muted mb-1" id="mi-pos-payment-tax-row">
							<?php esc_html_e( 'Impuesto:', 'mi-pos' ); ?>
							<span id="mi-pos-payment-tax">$0.00</span>
						</p>
						<p class="d-flex justify-content-between fs-5 fw-bold mb-3">
							<?php esc_html_e( 'Total a pagar:', 'mi-pos' ); ?>
							<strong id="mi-pos-payment-total">$0.00</strong>
						</p>

						<div class="d-flex align-items-center justify-content-between mb-2">
							<div class="form-check">
								<input class="form-check-input" type="checkbox" id="mi-pos-payment-card-check" />
								<label class="form-check-label" for="mi-pos-payment-card-check"><?php esc_html_e( 'Tarjeta', 'mi-pos' ); ?></label>
							</div>
							<input type="number" id="mi-pos-payment-card-amount" class="form-control w-50" min="0" step="<?php echo esc_attr( $mi_pos_money_step ); ?>" placeholder="Monto" disabled />
						</div>

						<div class="d-flex align-items-center justify-content-between mb-2">
							<div class="form-check">
								<input class="form-check-input" type="checkbox" id="mi-pos-payment-transfer-check" />
								<label class="form-check-label" for="mi-pos-payment-transfer-check"><?php esc_html_e( 'Transferencia', 'mi-pos' ); ?></label>
							</div>
							<input type="number" id="mi-pos-payment-transfer-amount" class="form-control w-50" min="0" step="<?php echo esc_attr( $mi_pos_money_step ); ?>" placeholder="Monto" disabled />
						</div>

						<div class="d-flex align-items-center justify-content-between mb-3">
							<div class="form-check">
								<input class="form-check-input" type="checkbox" id="mi-pos-payment-cash-check" />
								<label class="form-check-label" for="mi-pos-payment-cash-check"><?php esc_html_e( 'Efectivo', 'mi-pos' ); ?></label>
							</div>
							<input type="number" id="mi-pos-payment-cash-received" class="form-control w-50" min="0" step="<?php echo esc_attr( $mi_pos_money_step ); ?>" placeholder="Monto recibido" disabled />
						</div>

						<div id="mi-pos-payment-summary" class="alert alert-secondary py-2 mb-0" aria-live="polite"></div>
					</div>
					<div class="modal-footer">
						<button type="button" id="mi-pos-payment-cancel" class="btn btn-outline-secondary" data-bs-dismiss="modal">
							<?php esc_html_e( 'Cancelar', 'mi-pos' ); ?>
						</button>
						<button type="button" id="mi-pos-payment-confirm" class="btn btn-primary" disabled>
							<?php esc_html_e( 'Confirmar pago y finalizar venta', 'mi-pos' ); ?>
						</button>
					</div>
				</div>
			</div>
		</div>

		<!-- Modal para registrar un retiro/ingreso manual de efectivo. -->
		<div class="modal fade" id="mi-pos-movement-modal" tabindex="-1" aria-hidden="true">
			<div class="modal-dialog modal-dialog-centered">
				<div class="modal-content">
					<div class="modal-header">
						<h5 class="modal-title"><?php esc_html_e( 'Movimiento de caja', 'mi-pos' ); ?></h5>
						<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
					</div>
					<div class="modal-body">
						<label for="mi-pos-movement-type" class="form-label"><?php esc_html_e( 'Tipo', 'mi-pos' ); ?></label>
						<select id="mi-pos-movement-type" class="form-select mb-3">
							<option value="out"><?php esc_html_e( 'Retiro (sale dinero de la caja)', 'mi-pos' ); ?></option>
							<option value="in"><?php esc_html_e( 'Ingreso (entra dinero a la caja)', 'mi-pos' ); ?></option>
						</select>

						<label for="mi-pos-movement-amount" class="form-label"><?php esc_html_e( 'Monto', 'mi-pos' ); ?></label>
						<input type="number" id="mi-pos-movement-amount" class="form-control mb-3" min="0.01" step="<?php echo esc_attr( $mi_pos_money_step ); ?>" />

						<label for="mi-pos-movement-reason" class="form-label"><?php esc_html_e( 'Motivo (obligatorio)', 'mi-pos' ); ?></label>
						<input type="text" id="mi-pos-movement-reason" class="form-control" placeholder="<?php esc_attr_e( 'Ej. Pago a proveedor', 'mi-pos' ); ?>" />

						<div id="mi-pos-movement-status" class="small mt-2" aria-live="polite"></div>
					</div>
					<div class="modal-footer">
						<button type="button" id="mi-pos-movement-cancel" class="btn btn-outline-secondary" data-bs-dismiss="modal">
							<?php esc_html_e( 'Cancelar', 'mi-pos' ); ?>
						</button>
						<button type="button" id="mi-pos-movement-submit" class="btn btn-primary">
							<?php esc_html_e( 'Registrar', 'mi-pos' ); ?>
						</button>
					</div>
				</div>
			</div>
		</div>

		<!-- Modal de confirmación para cerrar caja (reemplaza confirm() nativo). -->
		<div class="modal fade" id="mi-pos-close-confirm-modal" tabindex="-1" aria-hidden="true">
			<div class="modal-dialog modal-dialog-centered">
				<div class="modal-content">
					<div class="modal-header">
						<h5 class="modal-title"><?php esc_html_e( '¿Cerrar la caja?', 'mi-pos' ); ?></h5>
						<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
					</div>
					<div class="modal-body">
						<p class="mb-0"><?php esc_html_e( 'No podrás vender hasta abrir una nueva caja.', 'mi-pos' ); ?></p>
					</div>
					<div class="modal-footer">
						<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
							<?php esc_html_e( 'Cancelar', 'mi-pos' ); ?>
						</button>
						<button type="button" id="mi-pos-close-confirm-btn" class="btn btn-danger">
							<?php esc_html_e( 'Sí, cerrar caja', 'mi-pos' ); ?>
						</button>
					</div>
				</div>
			</div>
		</div>

	</div>

	<!-- Notificaciones no bloqueantes (reemplazan alert() nativo). -->
	<div class="toast-container position-fixed bottom-0 end-0 p-3" style="z-index: 1080;">
		<div id="mi-pos-toast" class="toast align-items-center text-bg-danger border-0" role="alert" aria-live="assertive" aria-atomic="true">
			<div class="d-flex">
				<div class="toast-body" id="mi-pos-toast-body"></div>
				<button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
			</div>
		</div>
	</div>
</div>