/**
 * MiPOSPayment — módulo del modal de selección de método(s) de pago.
 *
 * Se abre cuando el cajero presiona "Finalizar venta". Permite combinar
 * hasta 3 métodos (efectivo, tarjeta, transferencia) y calcula el vuelto
 * automáticamente cuando se usa efectivo:
 *
 *   1. Tarjeta y Transferencia: el cajero escribe el monto EXACTO cobrado
 *      por ese medio (no hay vuelto posible ahí).
 *   2. Efectivo: el cajero escribe cuánto dinero físico RECIBIÓ. El
 *      sistema calcula solo cuánto de eso corresponde a cubrir la venta
 *      (total - lo ya cubierto por tarjeta/transferencia) y el resto es
 *      vuelto.
 *
 * Expone `window.MiPOSPayment.open(total, onConfirm)`, donde `onConfirm`
 * recibe el arreglo de pagos ya armado para enviar al backend.
 */

window.MiPOSPayment = ( function () {
	'use strict';

	const modal       = document.getElementById( 'mi-pos-payment-modal' );
	const totalEl      = document.getElementById( 'mi-pos-payment-total' );
	const subtotalEl    = document.getElementById( 'mi-pos-payment-subtotal' );
	const taxEl         = document.getElementById( 'mi-pos-payment-tax' );
	const taxRowEl      = document.getElementById( 'mi-pos-payment-tax-row' );

	const cardCheck     = document.getElementById( 'mi-pos-payment-card-check' );
	const cardAmount    = document.getElementById( 'mi-pos-payment-card-amount' );
	const transferCheck = document.getElementById( 'mi-pos-payment-transfer-check' );
	const transferAmount = document.getElementById( 'mi-pos-payment-transfer-amount' );
	const cashCheck     = document.getElementById( 'mi-pos-payment-cash-check' );
	const cashReceived  = document.getElementById( 'mi-pos-payment-cash-received' );

	const summaryEl   = document.getElementById( 'mi-pos-payment-summary' );

	// Margen de tolerancia para comparar montos (absorbe diferencias de
	// redondeo, no errores reales). Se ajusta según los decimales de la
	// moneda: con centavos, un centavo de margen; sin decimales (ej.
	// pesos chilenos), hasta media unidad.
	const AMOUNT_EPSILON = ( miPosData.priceDecimals > 0 ) ? 0.01 : 0.5;
	const confirmBtn  = document.getElementById( 'mi-pos-payment-confirm' );
	const cancelBtn   = document.getElementById( 'mi-pos-payment-cancel' );

	let currentTotal      = 0;
	let onConfirmCallback = null;

	// Instancia del modal de Bootstrap.
	const modalInstance = new bootstrap.Modal( modal );

	/**
	 * Abre el modal para una venta con un desglose ya calculado.
	 *
	 * @param {Object}   calc       { subtotal, tax, total } (todos en la
	 *                              misma unidad monetaria, ya calculados
	 *                              del lado del servidor, con impuesto real).
	 * @param {Function} onConfirm  Se llama con el arreglo de pagos al confirmar.
	 */
	function open( calc, onConfirm ) {
		currentTotal      = parseFloat( calc.total ) || 0;
		onConfirmCallback = onConfirm;

		subtotalEl.textContent = formatPrice( parseFloat( calc.subtotal ) || 0 );

		const tax = parseFloat( calc.tax ) || 0;
		if ( tax > 0.001 ) {
			taxEl.textContent = formatPrice( tax );
			taxRowEl.classList.remove( 'mi-pos-hidden' );
		} else {
			taxRowEl.classList.add( 'mi-pos-hidden' );
		}

		totalEl.textContent = formatPrice( currentTotal );

		resetField( cardCheck, cardAmount );
		resetField( transferCheck, transferAmount );
		resetField( cashCheck, cashReceived );

		updateSummary();
		modalInstance.show();
	}

	function close() {
		modalInstance.hide();
	}

	function resetField( checkbox, input ) {
		checkbox.checked = false;
		input.value = '';
		input.disabled = true;
	}

	function toggleField( checkbox, input ) {
		input.disabled = ! checkbox.checked;
		if ( ! checkbox.checked ) {
			input.value = '';
		} else {
			input.focus();
		}
	}

	/**
	 * Calcula el estado actual del modal a partir de lo que el cajero
	 * lleva escrito, sin todavía validar si es correcto.
	 */
	function calculate() {
		const card     = cardCheck.checked ? ( parseFloat( cardAmount.value ) || 0 ) : 0;
		const transfer = transferCheck.checked ? ( parseFloat( transferAmount.value ) || 0 ) : 0;
		const received = cashCheck.checked ? ( parseFloat( cashReceived.value ) || 0 ) : 0;

		const nonCashCovered  = card + transfer;
		const roundingFactor = Math.pow( 10, miPosData.priceDecimals );
		const remainingForCash = Math.round( ( currentTotal - nonCashCovered ) * roundingFactor ) / roundingFactor;

		return {
			card: card,
			transfer: transfer,
			received: received,
			nonCashCovered: nonCashCovered,
			remainingForCash: remainingForCash,
		};
	}

	/**
	 * Vuelve a evaluar si el pago ingresado es válido, y actualiza el
	 * mensaje de resumen + si el botón de confirmar debe estar habilitado.
	 */
	function updateSummary() {
		const calc = calculate();

		// Caso 1: tarjeta/transferencia ya superan el total por sí solas.
		if ( calc.nonCashCovered > currentTotal + AMOUNT_EPSILON ) {
			showSummary( 'La tarjeta/transferencia superan el total. Ajusta los montos.', true );
			confirmBtn.disabled = true;
			return;
		}

		// Caso 2: todavía falta cubrir algo con efectivo.
		if ( calc.remainingForCash > AMOUNT_EPSILON ) {
			if ( ! cashCheck.checked ) {
				showSummary( 'Falta cubrir ' + formatPrice( calc.remainingForCash ) + '. Marca Efectivo o ajusta los montos.', true );
				confirmBtn.disabled = true;
				return;
			}

			if ( calc.received < calc.remainingForCash - AMOUNT_EPSILON ) {
				showSummary( 'El efectivo recibido no alcanza a cubrir ' + formatPrice( calc.remainingForCash ) + '.', true );
				confirmBtn.disabled = true;
				return;
			}

			const change = calc.received - calc.remainingForCash;
			showSummary( 'Efectivo cubre ' + formatPrice( calc.remainingForCash ) + '. Vuelto: ' + formatPrice( change ), false );
			confirmBtn.disabled = false;
			return;
		}

		// Caso 3: tarjeta/transferencia ya cubren el 100% del total.
		showSummary( 'Pago completo con los métodos seleccionados.', false );
		confirmBtn.disabled = false;
	}

	function showSummary( message, isError ) {
		summaryEl.textContent = message;
		summaryEl.classList.toggle( 'mi-pos-payment-summary-error', !! isError );
	}

	/**
	 * Arma el arreglo final de pagos (formato que espera el backend) y
	 * dispara el callback de confirmación.
	 */
	function onConfirm() {
		const calc = calculate();
		const payments = [];

		if ( calc.card > 0 ) {
			payments.push( { method: 'card', amount: calc.card } );
		}

		if ( calc.transfer > 0 ) {
			payments.push( { method: 'transfer', amount: calc.transfer } );
		}

		if ( calc.remainingForCash > AMOUNT_EPSILON ) {
			payments.push( {
				method: 'cash',
				amount: calc.remainingForCash,
				received: calc.received,
			} );
		}

		close();

		if ( onConfirmCallback ) {
			onConfirmCallback( payments );
		}
	}

	function formatPrice( amount ) {
		return window.MiPOSUtils.formatPrice( amount );
	}

	function init() {
		[ cardCheck, transferCheck, cashCheck ].forEach( function ( checkbox ) {
			checkbox.addEventListener( 'change', function () {
				toggleField( cardCheck, cardAmount );
				toggleField( transferCheck, transferAmount );
				toggleField( cashCheck, cashReceived );
				updateSummary();
			} );
		} );

		[ cardAmount, transferAmount, cashReceived ].forEach( function ( input ) {
			input.addEventListener( 'input', updateSummary );
		} );

		confirmBtn.addEventListener( 'click', onConfirm );
		cancelBtn.addEventListener( 'click', close );
	}

	document.addEventListener( 'DOMContentLoaded', init );

	return {
		open: open,
	};
} )();