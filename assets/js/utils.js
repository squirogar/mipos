/**
 * MiPOSUtils — utilidades compartidas entre todos los módulos del POS.
 *
 * Centraliza el formateo de dinero para no repetir la lógica en cada
 * archivo (cart.js, pos.js, payment.js, session.js, reports.js). Usa el
 * separador de miles y decimal configurados en WooCommerce (Ajustes →
 * General → Opciones de moneda), en vez de asumir el formato de EE.UU.
 * (1,234.56) — así se ve bien tanto en países que usan "1.234,56" como
 * en los que usan "1,234.56" o números enteros sin separador decimal.
 */

window.MiPOSUtils = ( function () {
	'use strict';

	/**
	 * Formatea un monto de dinero con símbolo, separador de miles y
	 * decimales según la configuración de la tienda.
	 *
	 * @param {number|string} amount
	 * @return {string}
	 */
	function formatPrice( amount ) {
		const number = parseFloat( amount );
		return '$' + formatNumber( isNaN( number ) ? 0 : number );
	}

	/**
	 * Replica number_format() de PHP en el navegador: inserta el
	 * separador de miles cada 3 dígitos y usa el separador decimal
	 * configurado, en vez del punto/coma fijo de EE.UU.
	 *
	 * @param {number} number
	 * @return {string}
	 */
	function formatNumber( number ) {
		const decimals    = ( miPosData && miPosData.priceDecimals !== undefined ) ? miPosData.priceDecimals : 2;
		const decimalSep  = ( miPosData && miPosData.decimalSep ) ? miPosData.decimalSep : '.';
		const thousandSep = ( miPosData && miPosData.thousandSep ) ? miPosData.thousandSep : ',';

		const isNegative = number < 0;
		const fixed      = Math.abs( number ).toFixed( decimals );
		const parts      = fixed.split( '.' );

		// Inserta el separador de miles cada 3 dígitos, de derecha a izquierda.
		const integerPart = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, thousandSep );
		const decimalPart = parts[ 1 ]; // undefined si decimals === 0

		return ( isNegative ? '-' : '' ) + integerPart + ( decimalPart ? decimalSep + decimalPart : '' );
	}

	/**
	 * Muestra una notificación breve y no bloqueante (toast de Bootstrap)
	 * en vez de un alert() nativo — que se ve como una advertencia del
	 * sistema operativo y le genera desconfianza al cajero de estar
	 * haciendo algo mal.
	 *
	 * Requiere que la pantalla tenga el contenedor #mi-pos-toast (se
	 * agrega una sola vez por template). Si no existe, se degrada a un
	 * mensaje en consola en vez de romper — nunca debe tumbar el flujo.
	 *
	 * @param {string}  message
	 * @param {boolean} isError
	 */
	function showToast( message, isError ) {
		const toastEl = document.getElementById( 'mi-pos-toast' );

		if ( ! toastEl || 'undefined' === typeof bootstrap ) {
			console.warn( 'Mi POS:', message );
			return;
		}

		const bodyEl = document.getElementById( 'mi-pos-toast-body' );
		bodyEl.textContent = message;

		toastEl.classList.remove( 'text-bg-danger', 'text-bg-success' );
		toastEl.classList.add( isError ? 'text-bg-danger' : 'text-bg-success' );

		bootstrap.Toast.getOrCreateInstance( toastEl ).show();
	}

	return {
		formatPrice: formatPrice,
		formatNumber: formatNumber,
		showToast: showToast,
	};
} )();