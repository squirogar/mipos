/**
 * Mi POS — pantalla de Devoluciones.
 *
 * Busca un pedido por número, permite elegir qué se devuelve (y si repone
 * stock), arma el desglose de cómo se le devuelve el dinero al cliente,
 * y envía todo a POST /refund.
 */

( function () {
	'use strict';

	const orderInput = document.getElementById( 'mi-pos-refund-order-number' );
	const searchBtn   = document.getElementById( 'mi-pos-refund-search-btn' );
	const statusEl    = document.getElementById( 'mi-pos-refund-status' );
	const orderView   = document.getElementById( 'mi-pos-refund-order' );
	const orderMetaEl = document.getElementById( 'mi-pos-refund-order-meta' );
	const itemsTbody  = document.getElementById( 'mi-pos-refund-items' );

	const paymentSection = document.getElementById( 'mi-pos-refund-payment-section' );
	const totalEl         = document.getElementById( 'mi-pos-refund-total' );
	const cashCheck       = document.getElementById( 'mi-pos-refund-cash-check' );
	const cashAmount      = document.getElementById( 'mi-pos-refund-cash-amount' );
	const cardCheck       = document.getElementById( 'mi-pos-refund-card-check' );
	const cardAmount      = document.getElementById( 'mi-pos-refund-card-amount' );
	const transferCheck   = document.getElementById( 'mi-pos-refund-transfer-check' );
	const transferAmount  = document.getElementById( 'mi-pos-refund-transfer-amount' );
	const reasonInput     = document.getElementById( 'mi-pos-refund-reason' );
	const summaryEl       = document.getElementById( 'mi-pos-refund-payment-summary' );
	const submitBtn       = document.getElementById( 'mi-pos-refund-submit' );

	let currentOrderId = null;

	// Margen de tolerancia al comparar montos, igual criterio que en el
	// resto del POS: con centavos, un centavo; sin decimales, media unidad.
	const AMOUNT_EPSILON = ( miPosData.priceDecimals > 0 ) ? 0.01 : 0.5;

	function init() {
		searchBtn.addEventListener( 'click', searchOrder );

		orderInput.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				searchOrder();
			}
		} );

		[ cashCheck, cardCheck, transferCheck ].forEach( function ( checkbox ) {
			checkbox.addEventListener( 'change', function () {
				toggleField( cashCheck, cashAmount );
				toggleField( cardCheck, cardAmount );
				toggleField( transferCheck, transferAmount );
				updatePaymentSummary();
			} );
		} );

		[ cashAmount, cardAmount, transferAmount ].forEach( function ( input ) {
			input.addEventListener( 'input', updatePaymentSummary );
		} );

		submitBtn.addEventListener( 'click', submitRefund );

		orderInput.focus();
	}

	function toggleField( checkbox, input ) {
		input.disabled = ! checkbox.checked;
		if ( ! checkbox.checked ) {
			input.value = '';
		}
	}

	function searchOrder() {
		const number = orderInput.value.trim();

		if ( '' === number ) {
			setStatus( 'Ingresa un número de pedido.', true );
			return;
		}

		searchBtn.disabled = true;
		orderView.classList.add( 'mi-pos-hidden' );
		setStatus( 'Buscando...', false );

		fetch( miPosData.root + 'orders/search?number=' + encodeURIComponent( number ), {
			method: 'GET',
			headers: {
				'X-WP-Nonce': miPosData.nonce,
			},
		} )
			.then( function ( response ) {
				return response.json().then( function ( data ) {
					return { ok: response.ok, data: data };
				} );
			} )
			.then( function ( result ) {
				searchBtn.disabled = false;

				if ( ! result.ok ) {
					setStatus( result.data.message || 'No se pudo encontrar el pedido.', true );
					return;
				}

				setStatus( '', false );
				renderOrder( result.data );
			} )
			.catch( function ( error ) {
				console.error( 'Mi POS: error al buscar el pedido.', error );
				searchBtn.disabled = false;
				setStatus( 'Error de conexión al buscar el pedido.', true );
			} );
	}

	function renderOrder( order ) {
		currentOrderId = order.order_id;

		orderMetaEl.textContent =
			'Pedido #' + order.order_number + ' — ' + order.date_created +
			' — Total: ' + window.MiPOSUtils.formatPrice( order.total ) +
			' — Pagado con: ' + ( order.payment_method_title || '—' );

		itemsTbody.innerHTML = '';

		order.items.forEach( function ( item ) {
			const row = document.createElement( 'tr' );
			row.dataset.itemId = item.item_id;
			row.dataset.productId = item.product_id;
			row.dataset.unitPrice = item.unit_price;

			row.innerHTML =
				'<td><input type="checkbox" class="form-check-input mi-pos-refund-item-check" /></td>' +
				'<td>' + escapeHtml( item.name ) + ( item.sku ? ' <br><small class="text-muted">SKU: ' + escapeHtml( item.sku ) + '</small>' : '' ) + '</td>' +
				'<td>' + item.quantity + '</td>' +
				'<td>' + item.refunded_qty + '</td>' +
				'<td><input type="number" class="form-control form-control-sm mi-pos-refund-item-qty" min="1" max="' + item.refundable_qty + '" value="' + item.refundable_qty + '" style="width:80px" disabled /></td>' +
				'<td>' + window.MiPOSUtils.formatPrice( item.unit_price ) + '</td>' +
				'<td>' +
					( item.manages_stock
						? '<input type="checkbox" class="form-check-input mi-pos-refund-item-restock" checked disabled />'
						: '<span class="text-muted" title="Este producto no administra stock">—</span>' ) +
				'</td>';

			const checkbox   = row.querySelector( '.mi-pos-refund-item-check' );
			const qtyInput   = row.querySelector( '.mi-pos-refund-item-qty' );
			const restockBox = row.querySelector( '.mi-pos-refund-item-restock' );

			checkbox.addEventListener( 'change', function () {
				qtyInput.disabled = ! checkbox.checked;
				if ( restockBox ) {
					restockBox.disabled = ! checkbox.checked;
				}
				updatePaymentSummary();
			} );

			qtyInput.addEventListener( 'input', updatePaymentSummary );

			itemsTbody.appendChild( row );
		} );

		// Reinicia la sección de pago cada vez que se busca un pedido nuevo.
		[ cashCheck, cardCheck, transferCheck ].forEach( function ( cb ) {
			cb.checked = false;
		} );
		[ cashAmount, cardAmount, transferAmount ].forEach( function ( input ) {
			input.value = '';
			input.disabled = true;
		} );
		reasonInput.value = '';

		paymentSection.classList.remove( 'mi-pos-hidden' );
		orderView.classList.remove( 'mi-pos-hidden' );
		updatePaymentSummary();
	}

	/**
	 * Suma el total seleccionado a devolver (según los ítems marcados) y
	 * valida que el desglose de pago cuadre exactamente con ese total.
	 */
	function updatePaymentSummary() {
		const selectedTotal = getSelectedRefundTotal();
		totalEl.textContent = window.MiPOSUtils.formatPrice( selectedTotal );

		const cash     = cashCheck.checked ? ( parseFloat( cashAmount.value ) || 0 ) : 0;
		const card     = cardCheck.checked ? ( parseFloat( cardAmount.value ) || 0 ) : 0;
		const transfer = transferCheck.checked ? ( parseFloat( transferAmount.value ) || 0 ) : 0;
		const paidTotal = cash + card + transfer;

		if ( selectedTotal <= 0 ) {
			summaryEl.textContent = 'Selecciona al menos un producto para devolver.';
			summaryEl.classList.remove( 'mi-pos-payment-summary-error' );
			submitBtn.disabled = true;
			return;
		}

		if ( Math.abs( paidTotal - selectedTotal ) > AMOUNT_EPSILON ) {
			summaryEl.textContent = 'El desglose de pago (' + window.MiPOSUtils.formatPrice( paidTotal ) +
				') debe coincidir con el total a devolver.';
			summaryEl.classList.add( 'mi-pos-payment-summary-error' );
			submitBtn.disabled = true;
			return;
		}

		summaryEl.textContent = 'Listo para confirmar.';
		summaryEl.classList.remove( 'mi-pos-payment-summary-error' );
		submitBtn.disabled = false;
	}

	function getSelectedRefundTotal() {
		let total = 0;

		itemsTbody.querySelectorAll( 'tr' ).forEach( function ( row ) {
			const checkbox = row.querySelector( '.mi-pos-refund-item-check' );
			if ( ! checkbox.checked ) {
				return;
			}
			const qty = parseInt( row.querySelector( '.mi-pos-refund-item-qty' ).value, 10 ) || 0;
			const unitPrice = parseFloat( row.dataset.unitPrice ) || 0;
			total += qty * unitPrice;
		} );

		return total;
	}

	function submitRefund() {
		const items = [];

		itemsTbody.querySelectorAll( 'tr' ).forEach( function ( row ) {
			const checkbox = row.querySelector( '.mi-pos-refund-item-check' );
			if ( ! checkbox.checked ) {
				return;
			}

			const restockBox = row.querySelector( '.mi-pos-refund-item-restock' );

			items.push( {
				item_id: parseInt( row.dataset.itemId, 10 ),
				quantity: parseInt( row.querySelector( '.mi-pos-refund-item-qty' ).value, 10 ) || 0,
				restock: restockBox ? restockBox.checked : false,
			} );
		} );

		const payments = [];
		if ( cashCheck.checked ) {
			payments.push( { method: 'cash', amount: parseFloat( cashAmount.value ) || 0 } );
		}
		if ( cardCheck.checked ) {
			payments.push( { method: 'card', amount: parseFloat( cardAmount.value ) || 0 } );
		}
		if ( transferCheck.checked ) {
			payments.push( { method: 'transfer', amount: parseFloat( transferAmount.value ) || 0 } );
		}

		submitBtn.disabled = true;
		summaryEl.textContent = 'Procesando devolución...';
		summaryEl.classList.remove( 'mi-pos-payment-summary-error' );

		fetch( miPosData.root + 'refund', {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': miPosData.nonce,
			},
			body: JSON.stringify( {
				order_id: currentOrderId,
				items: items,
				payments: payments,
				reason: reasonInput.value.trim(),
			} ),
		} )
			.then( function ( response ) {
				return response.json().then( function ( data ) {
					return { ok: response.ok, data: data };
				} );
			} )
			.then( function ( result ) {
				if ( ! result.ok ) {
					summaryEl.textContent = result.data.message || 'No se pudo procesar la devolución.';
					summaryEl.classList.add( 'mi-pos-payment-summary-error' );
					submitBtn.disabled = false;
					return;
				}

				setStatus( 'Devolución de ' + window.MiPOSUtils.formatPrice( result.data.amount ) + ' procesada correctamente.', false );
				orderView.classList.add( 'mi-pos-hidden' );
				orderInput.value = '';
				orderInput.focus();
			} )
			.catch( function ( error ) {
				console.error( 'Mi POS: error al procesar la devolución.', error );
				summaryEl.textContent = 'Error de conexión al procesar la devolución.';
				summaryEl.classList.add( 'mi-pos-payment-summary-error' );
				submitBtn.disabled = false;
			} );
	}

	function setStatus( message, isError ) {
		statusEl.textContent = message;
		statusEl.classList.toggle( 'mi-pos-payment-summary-error', !! isError );
	}

	function escapeHtml( text ) {
		const div = document.createElement( 'div' );
		div.textContent = text;
		return div.innerHTML;
	}

	document.addEventListener( 'DOMContentLoaded', init );
} )();