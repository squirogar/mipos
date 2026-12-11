<?php
// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$mi_pos_money_step = mi_pos_get_price_decimals() > 0 ? '0.01' : '1';
?>
<div class="wrap mi-pos-wrap">
	<div class="container-fluid px-0">
		<h1 class="h3 mb-3"><?php esc_html_e( 'Devoluciones', 'mi-pos' ); ?></h1>

		<div class="input-group mb-3" style="max-width: 500px;">
			<input
				type="text"
				id="mi-pos-refund-order-number"
				class="form-control form-control-lg"
				placeholder="<?php esc_attr_e( 'Número de pedido (ej. 1234)', 'mi-pos' ); ?>"
			/>
			<button type="button" id="mi-pos-refund-search-btn" class="btn btn-primary">
				<?php esc_html_e( 'Buscar', 'mi-pos' ); ?>
			</button>
		</div>

		<div id="mi-pos-refund-status" class="text-muted mb-3"></div>

		<div id="mi-pos-refund-order" class="card mi-pos-hidden">
			<div class="card-body">
				<p id="mi-pos-refund-order-meta" class="text-muted"></p>

				<div class="table-responsive mb-3">
					<table class="table table-sm align-middle">
						<thead>
							<tr>
								<th></th>
								<th><?php esc_html_e( 'Producto', 'mi-pos' ); ?></th>
								<th><?php esc_html_e( 'Comprado', 'mi-pos' ); ?></th>
								<th><?php esc_html_e( 'Ya devuelto', 'mi-pos' ); ?></th>
								<th><?php esc_html_e( 'A devolver', 'mi-pos' ); ?></th>
								<th><?php esc_html_e( 'Precio unit.', 'mi-pos' ); ?></th>
								<th><?php esc_html_e( 'Reponer stock', 'mi-pos' ); ?></th>
							</tr>
						</thead>
						<tbody id="mi-pos-refund-items"></tbody>
					</table>
				</div>

				<div id="mi-pos-refund-payment-section" class="mi-pos-hidden border-top pt-3">
					<h3 class="h5"><?php esc_html_e( '¿Cómo se le devuelve el dinero al cliente?', 'mi-pos' ); ?></h3>
					<p class="d-flex justify-content-between fs-5 fw-bold mb-3">
						<?php esc_html_e( 'Total a devolver:', 'mi-pos' ); ?>
						<strong id="mi-pos-refund-total">$0.00</strong>
					</p>

					<div class="d-flex align-items-center justify-content-between mb-2">
						<div class="form-check">
								<input class="form-check-input" type="checkbox" id="mi-pos-refund-cash-check" />
								<label class="form-check-label" for="mi-pos-refund-cash-check"><?php esc_html_e( 'Efectivo', 'mi-pos' ); ?></label>
						</div>
						<input type="number" id="mi-pos-refund-cash-amount" class="form-control w-50" min="0" step="<?php echo esc_attr( $mi_pos_money_step ); ?>" placeholder="Monto" disabled />
					</div>

					<div class="d-flex align-items-center justify-content-between mb-2">
						<div class="form-check">
							<input class="form-check-input" type="checkbox" id="mi-pos-refund-card-check" />
							<label class="form-check-label" for="mi-pos-refund-card-check"><?php esc_html_e( 'Tarjeta', 'mi-pos' ); ?></label>
						</div>
						<input type="number" id="mi-pos-refund-card-amount" class="form-control w-50" min="0" step="<?php echo esc_attr( $mi_pos_money_step ); ?>" placeholder="Monto" disabled />
					</div>

					<div class="d-flex align-items-center justify-content-between mb-3">
						<div class="form-check">
							<input class="form-check-input" type="checkbox" id="mi-pos-refund-transfer-check" />
							<label class="form-check-label" for="mi-pos-refund-transfer-check"><?php esc_html_e( 'Transferencia', 'mi-pos' ); ?></label>
						</div>
						<input type="number" id="mi-pos-refund-transfer-amount" class="form-control w-50" min="0" step="<?php echo esc_attr( $mi_pos_money_step ); ?>" placeholder="Monto" disabled />
					</div>

					<div class="mb-3">
						<label for="mi-pos-refund-reason" class="form-label"><?php esc_html_e( 'Motivo (opcional)', 'mi-pos' ); ?></label>
						<input type="text" id="mi-pos-refund-reason" class="form-control" placeholder="<?php esc_attr_e( 'Ej. Producto defectuoso', 'mi-pos' ); ?>" />
					</div>

					<div id="mi-pos-refund-payment-summary" class="alert alert-secondary py-2"></div>

					<button type="button" id="mi-pos-refund-submit" class="btn btn-primary" disabled>
						<?php esc_html_e( 'Confirmar devolución', 'mi-pos' ); ?>
					</button>
				</div>
			</div>
		</div>
	</div>
</div>