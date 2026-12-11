<?php
// Evita el acceso directo al archivo.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$mi_pos_money_step = mi_pos_get_price_decimals() > 0 ? '0.01' : '1';
?>

<div class="wrap mi-pos-wrap">
	<div class="container-fluid px-0">
		<h1 class="h3 mb-3"><?php esc_html_e( 'Punto de Venta', 'mi-pos' ); ?></h1>

		<div class="card" style="max-width: 420px;">
			<div class="card-body">
				<h2 class="h5 card-title"><?php esc_html_e( 'Abrir caja', 'mi-pos' ); ?></h2>
				<p class="text-muted small">
					<?php esc_html_e( 'Antes de comenzar a vender, indica tu nombre y el monto inicial con el que abres la caja.', 'mi-pos' ); ?>
				</p>

				<div class="mb-3">
					<label for="mi-pos-open-cashier-name" class="form-label"><?php esc_html_e( 'Nombre del cajero', 'mi-pos' ); ?></label>
					<input type="text" id="mi-pos-open-cashier-name" class="form-control" placeholder="<?php esc_attr_e( 'Ej. Juan Pérez', 'mi-pos' ); ?>" />
				</div>

				<div class="mb-3">
					<label for="mi-pos-open-amount" class="form-label"><?php esc_html_e( 'Monto inicial de caja', 'mi-pos' ); ?></label>
					<input type="number" id="mi-pos-open-amount" class="form-control" min="0" step="<?php echo esc_attr( $mi_pos_money_step ); ?>" placeholder="<?php esc_attr_e( 'Ej. 20000', 'mi-pos' ); ?>" />
				</div>

				<div id="mi-pos-open-session-status" class="small mb-3" aria-live="polite"></div>

				<div class="d-grid">
					<button type="button" id="mi-pos-open-session-submit" class="btn btn-primary">
						<?php esc_html_e( 'Abrir caja y comenzar a vender', 'mi-pos' ); ?>
					</button>
				</div>
			</div>
		</div>
	</div>
</div>