/**
 * Mi POS — sesión de caja.
 *
 * Dos responsabilidades, según qué pantalla esté visible:
 *  - Si existe el formulario de apertura (#mi-pos-open-session-submit),
 *    lo conecta para abrir la caja.
 *  - Si existe el botón de cierre (#mi-pos-close-session-btn), lo conecta
 *    para cerrarla.
 *
 * En ambos casos, tras una operación exitosa simplemente se recarga la
 * página: el backend (render_page() en class-mi-pos-admin-page.php) decide
 * qué mostrar según el nuevo estado de la caja, así que no hace falta
 * manejar el cambio de pantalla a mano en JS.
 */

( function () {
	'use strict';

	function initOpenForm() {
		const submitBtn    = document.getElementById( 'mi-pos-open-session-submit' );
		const cashierInput = document.getElementById( 'mi-pos-open-cashier-name' );
		const amountInput  = document.getElementById( 'mi-pos-open-amount' );
		const statusEl     = document.getElementById( 'mi-pos-open-session-status' );

		if ( ! submitBtn ) {
			return; // Esta pantalla no tiene el formulario de apertura.
		}

		submitBtn.addEventListener( 'click', function () {
			const cashierName = cashierInput.value.trim();
			const amount      = parseFloat( amountInput.value );

			if ( '' === cashierName ) {
				setStatus( statusEl, 'Ingresa el nombre del cajero.', true );
				cashierInput.focus();
				return;
			}

			if ( isNaN( amount ) || amount < 0 ) {
				setStatus( statusEl, 'Ingresa un monto inicial válido.', true );
				amountInput.focus();
				return;
			}

			submitBtn.disabled = true;
			setStatus( statusEl, 'Abriendo caja...', false );

			fetch( miPosData.root + 'cash-session/open', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': miPosData.nonce,
				},
				body: JSON.stringify( {
					cashier_name: cashierName,
					opening_amount: amount,
				} ),
			} )
				.then( function ( response ) {
					return response.json().then( function ( data ) {
						return { ok: response.ok, data: data };
					} );
				} )
				.then( function ( result ) {
					if ( ! result.ok ) {
						setStatus( statusEl, result.data.message || 'No se pudo abrir la caja.', true );
						submitBtn.disabled = false;
						return;
					}

					window.location.reload();
				} )
				.catch( function ( error ) {
					console.error( 'Mi POS: error al abrir la caja.', error );
					setStatus( statusEl, 'Error de conexión. Intenta de nuevo.', true );
					submitBtn.disabled = false;
				} );
		} );
	}

	function initCloseButton() {
		const closeBtn = document.getElementById( 'mi-pos-close-session-btn' );

		if ( ! closeBtn ) {
			return; // Esta pantalla no tiene caja abierta.
		}

		const confirmModalEl = document.getElementById( 'mi-pos-close-confirm-modal' );
		const confirmModal   = new bootstrap.Modal( confirmModalEl );
		const confirmBtn     = document.getElementById( 'mi-pos-close-confirm-btn' );

		// El botón "Cerrar caja" solo abre el modal de confirmación — la
		// llamada real ocurre al presionar "Sí, cerrar caja" adentro.
		closeBtn.addEventListener( 'click', function () {
			confirmModal.show();
		} );

		confirmBtn.addEventListener( 'click', function () {
			confirmBtn.disabled = true;

			fetch( miPosData.root + 'cash-session/close', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': miPosData.nonce,
				},
			} )
				.then( function ( response ) {
					return response.json().then( function ( data ) {
						return { ok: response.ok, data: data };
					} );
				} )
				.then( function ( result ) {
					confirmBtn.disabled = false;
					confirmModal.hide();

					if ( ! result.ok ) {
						window.MiPOSUtils.showToast( result.data.message || 'No se pudo cerrar la caja.', true );
						return;
					}

					showReport( result.data );
				} )
				.catch( function ( error ) {
					console.error( 'Mi POS: error al cerrar la caja.', error );
					confirmBtn.disabled = false;
					confirmModal.hide();
					window.MiPOSUtils.showToast( 'Error de conexión. Intenta de nuevo.', true );
				} );
		} );

		const continueBtn = document.getElementById( 'mi-pos-report-continue' );
		if ( continueBtn ) {
			continueBtn.addEventListener( 'click', function () {
				window.location.reload();
			} );
		}
	}

	/**
	 * Oculta la pantalla normal del POS y muestra el reporte de cierre con
	 * los datos que devolvió el backend.
	 */
	function showReport( report ) {
		const mainContent = document.getElementById( 'mi-pos-main-content' );
		const reportView   = document.getElementById( 'mi-pos-report-view' );
		const banner       = document.getElementById( 'mi-pos-session-banner' );

		if ( mainContent ) {
			mainContent.classList.add( 'mi-pos-hidden' );
		}

		if ( banner ) {
			banner.classList.add( 'mi-pos-hidden' );
		}

		document.getElementById( 'mi-pos-report-meta' ).textContent =
			'Cajero: ' + report.cashier_name +
			' | Abierta: ' + formatDateTime( report.opened_at ) +
			' | Cerrada: ' + formatDateTime( report.closed_at ) +
			' | Ventas: ' + report.order_count +
			' | Monto inicial: ' + formatPrice( report.opening_amount ) +
			( report.total_refunded > 0 ? ' | Reembolsado: ' + formatPrice( report.total_refunded ) : '' );

		document.getElementById( 'mi-pos-report-income' ).textContent = formatPrice( report.total_income );
		document.getElementById( 'mi-pos-report-profit' ).textContent = formatPrice( report.total_profit );
		document.getElementById( 'mi-pos-report-cash' ).textContent = formatPrice( report.total_cash );
		document.getElementById( 'mi-pos-report-card' ).textContent = formatPrice( report.total_card );
		document.getElementById( 'mi-pos-report-transfer' ).textContent = formatPrice( report.total_transfer );
		document.getElementById( 'mi-pos-report-refunded' ).textContent = formatPrice( report.total_refunded );
		document.getElementById( 'mi-pos-report-expected-cash' ).textContent = formatPrice( report.expected_final_cash );

		const movementsTbody = document.getElementById( 'mi-pos-report-movements' );
		movementsTbody.innerHTML = '';

		if ( ! report.cash_movements || report.cash_movements.length === 0 ) {
			movementsTbody.innerHTML = '<tr><td colspan="4">Sin movimientos manuales en esta sesión.</td></tr>';
		} else {
			report.cash_movements.forEach( function ( movement ) {
				const row = document.createElement( 'tr' );
				const time = movement.created_at ? movement.created_at.split( ' ' )[ 1 ] || movement.created_at : '';
				const typeLabel = 'in' === movement.type ? 'Ingreso' : 'Retiro';
				row.innerHTML =
					'<td>' + escapeHtml( time ) + '</td>' +
					'<td>' + typeLabel + '</td>' +
					'<td>' + formatPrice( movement.amount ) + '</td>' +
					'<td>' + escapeHtml( movement.reason ) + '</td>';
				movementsTbody.appendChild( row );
			} );
		}

		const tbody = document.getElementById( 'mi-pos-report-products' );
		tbody.innerHTML = '';

		if ( ! report.sales || report.sales.length === 0 ) {
			const row = document.createElement( 'tr' );
			row.innerHTML = '<td colspan="8">No se vendieron productos en esta sesión.</td>';
			tbody.appendChild( row );
		} else {
			report.sales.forEach( function ( sale ) {
				tbody.appendChild( buildSaleHeaderRow( sale ) );

				sale.items.forEach( function ( product ) {
					const row = document.createElement( 'tr' );
					row.className = 'mi-pos-report-product-row';

					const isRefunded = product.refunded_qty > 0;
					if ( isRefunded ) {
						row.className += ' mi-pos-history-item-refunded';
					}

					const refundedLabel = isRefunded
						? ( product.refunded_qty === product.quantity ? 'Sí (todo)' : 'Parcial (' + product.refunded_qty + ' de ' + product.quantity + ')' )
						: '—';

					row.innerHTML =
						'<td>' + escapeHtml( product.sku || '—' ) + '</td>' +
						'<td>' + escapeHtml( product.name ) + '</td>' +
						'<td>' + escapeHtml( product.brand || '—' ) + '</td>' +
						'<td>' + escapeHtml( product.categories || '—' ) + '</td>' +
						'<td>' + product.quantity + '</td>' +
						'<td>' + formatPrice( product.unit_cost ) + '</td>' +
						'<td>' + formatPrice( product.unit_price ) + '</td>' +
						'<td>' + ( isRefunded ? '<span class="badge text-bg-danger">' + escapeHtml( refundedLabel ) + '</span>' : '—' ) + '</td>';
					tbody.appendChild( row );
				} );
			} );
		}

		if ( reportView ) {
			reportView.classList.remove( 'mi-pos-hidden' );
		}

		const exportLink = document.getElementById( 'mi-pos-report-export' );
		if ( exportLink ) {
			exportLink.href = miPosData.adminPostUrl +
				'?action=mi_pos_export_session' +
				'&session_id=' + encodeURIComponent( report.session_id ) +
				'&_wpnonce=' + encodeURIComponent( miPosData.exportNonce );
		}
	}

	/**
	 * Construye la fila de encabezado de un grupo de venta: número de
	 * orden + desglose de pago, formateados aquí en JS (nunca se recibe
	 * HTML pre-formateado del backend, solo números).
	 */
	function buildSaleHeaderRow( sale ) {
		const row = document.createElement( 'tr' );
		row.className = 'mi-pos-report-sale-header';

		const paymentParts = [];
		if ( sale.payment.cash > 0 ) {
			paymentParts.push( 'Efectivo: ' + formatPrice( sale.payment.cash ) );
		}
		if ( sale.payment.card > 0 ) {
			paymentParts.push( 'Tarjeta: ' + formatPrice( sale.payment.card ) );
		}
		if ( sale.payment.transfer > 0 ) {
			paymentParts.push( 'Transferencia: ' + formatPrice( sale.payment.transfer ) );
		}

		const cell = document.createElement( 'td' );
		cell.colSpan = 7;
		cell.textContent = 'Venta #' + sale.order_number + ' — ' + paymentParts.join( ' + ' );
		row.appendChild( cell );

		return row;
	}

	function formatPrice( amount ) {
		return window.MiPOSUtils.formatPrice( amount );
	}

	/**
	 * Convierte una fecha/hora tipo MySQL ("2026-08-10 14:30:00") a un
	 * formato legible ("10-08-2026 14:30"). Si no hay valor (ej. una
	 * sesión que no se cerró), devuelve un guion.
	 */
	function formatDateTime( mysqlDateTime ) {
		if ( ! mysqlDateTime ) {
			return '—';
		}

		const parts = mysqlDateTime.split( ' ' );
		const datePart = parts[ 0 ];
		const timePart = parts[ 1 ] ? parts[ 1 ].substring( 0, 5 ) : '';

		const dateSegments = datePart.split( '-' );
		if ( 3 !== dateSegments.length ) {
			return mysqlDateTime;
		}

		const reformattedDate = dateSegments[ 2 ] + '-' + dateSegments[ 1 ] + '-' + dateSegments[ 0 ];

		return reformattedDate + ( timePart ? ' ' + timePart : '' );
	}

	function escapeHtml( text ) {
		const div = document.createElement( 'div' );
		div.textContent = text;
		return div.innerHTML;
	}

	function setStatus( el, message, isError ) {
		el.textContent = message;
		el.classList.toggle( 'mi-pos-open-session-status-error', !! isError );
	}

	/**
	 * Conecta el botón "Movimiento de caja" y su modal (retiro/ingreso).
	 */
	function initMovementModal() {
		const openBtn    = document.getElementById( 'mi-pos-open-movement-btn' );
		const modalEl    = document.getElementById( 'mi-pos-movement-modal' );
		const typeSelect = document.getElementById( 'mi-pos-movement-type' );
		const amountInput = document.getElementById( 'mi-pos-movement-amount' );
		const reasonInput = document.getElementById( 'mi-pos-movement-reason' );
		const statusEl    = document.getElementById( 'mi-pos-movement-status' );
		const submitBtn   = document.getElementById( 'mi-pos-movement-submit' );

		if ( ! openBtn ) {
			return; // No hay caja abierta en esta pantalla.
		}

		const modalInstance = new bootstrap.Modal( modalEl );

		openBtn.addEventListener( 'click', function () {
			typeSelect.value = 'out';
			amountInput.value = '';
			reasonInput.value = '';
			statusEl.textContent = '';
			modalInstance.show();
		} );

		submitBtn.addEventListener( 'click', function () {
			const type   = typeSelect.value;
			const amount = parseFloat( amountInput.value );
			const reason = reasonInput.value.trim();

			if ( isNaN( amount ) || amount <= 0 ) {
				setStatus( statusEl, 'Ingresa un monto válido.', true );
				amountInput.focus();
				return;
			}

			if ( '' === reason ) {
				setStatus( statusEl, 'Debes indicar un motivo.', true );
				reasonInput.focus();
				return;
			}

			submitBtn.disabled = true;
			setStatus( statusEl, 'Registrando...', false );

			fetch( miPosData.root + 'cash-session/movement', {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': miPosData.nonce,
				},
				body: JSON.stringify( { type: type, amount: amount, reason: reason } ),
			} )
				.then( function ( response ) {
					return response.json().then( function ( data ) {
						return { ok: response.ok, data: data };
					} );
				} )
				.then( function ( result ) {
					submitBtn.disabled = false;

					if ( ! result.ok ) {
						setStatus( statusEl, result.data.message || 'No se pudo registrar el movimiento.', true );
						return;
					}

					modalInstance.hide();
					window.MiPOSUtils.showToast( 'Movimiento registrado correctamente.', false );
				} )
				.catch( function ( error ) {
					console.error( 'Mi POS: error al registrar el movimiento.', error );
					setStatus( statusEl, 'Error de conexión. Intenta de nuevo.', true );
					submitBtn.disabled = false;
				} );
		} );
	}

	function init() {
		initOpenForm();
		initCloseButton();
		initMovementModal();
	}

	document.addEventListener( 'DOMContentLoaded', init );
} )();