/**
 * Mi POS — pantalla de Reportes (semanal/mensual).
 *
 * Consulta /reports/period?count=7|30 y pinta tarjetas resumen, tablas de
 * top productos, marca, categoría y desempeño por cajero. Reutiliza el
 * mismo estilo visual que el reporte de cierre de caja.
 */

( function () {
	'use strict';

	const tabs        = document.querySelectorAll( '.mi-pos-report-tab' );
	const statusEl     = document.getElementById( 'mi-pos-period-status' );
	const exportLink   = document.getElementById( 'mi-pos-period-export' );

	function init() {
		tabs.forEach( function ( tab ) {
			tab.addEventListener( 'click', function () {
				tabs.forEach( function ( t ) {
					t.classList.remove( 'active' );
				} );
				tab.classList.add( 'active' );

				loadReport( parseInt( tab.getAttribute( 'data-count' ), 10 ) );
			} );
		} );

		// Carga inicial: la pestaña "7 días" ya viene activa por defecto.
		loadReport( 7 );
	}

	function loadReport( count ) {
		statusEl.textContent = 'Cargando...';

		fetch( miPosData.root + 'reports/period?count=' + count, {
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
				if ( ! result.ok ) {
					statusEl.textContent = result.data.message || 'No se pudo cargar el reporte.';
					return;
				}

				statusEl.textContent = '';
				renderReport( result.data, count );
			} )
			.catch( function ( error ) {
				console.error( 'Mi POS: error al cargar el reporte de período.', error );
				statusEl.textContent = 'Error de conexión al cargar el reporte.';
			} );
	}

	function renderReport( report, count ) {
		const periodLabel = 7 === count ? 'últimos 7 días' : 'últimos 30 días';

		document.getElementById( 'mi-pos-period-meta' ).textContent =
			'Basado en ' + report.session_count + ' sesión(es) de caja (' + periodLabel + '). ' +
			report.order_count + ' ventas.';

		document.getElementById( 'mi-pos-period-income' ).textContent = formatPrice( report.total_income );
		document.getElementById( 'mi-pos-period-profit' ).textContent = formatPrice( report.total_profit );
		document.getElementById( 'mi-pos-period-avg-ticket' ).textContent = formatPrice( report.average_ticket );
		document.getElementById( 'mi-pos-period-cash' ).textContent = formatPrice( report.total_cash );
		document.getElementById( 'mi-pos-period-card' ).textContent = formatPrice( report.total_card );
		document.getElementById( 'mi-pos-period-transfer' ).textContent = formatPrice( report.total_transfer );

		renderChange( 'mi-pos-period-income-change', report.income_change_pct );
		renderChange( 'mi-pos-period-profit-change', report.profit_change_pct );

		renderProductTable( 'mi-pos-period-top-qty', report.top_products_by_qty, 'quantity' );
		renderProductTable( 'mi-pos-period-top-revenue', report.top_products_by_revenue, 'revenue' );
		renderNameQtyTable( 'mi-pos-period-by-brand', report.by_brand );
		renderNameQtyTable( 'mi-pos-period-by-category', report.by_category );
		renderCashierTable( report.by_cashier );

		exportLink.href = miPosData.adminPostUrl +
			'?action=mi_pos_export_period' +
			'&count=' + encodeURIComponent( count ) +
			'&_wpnonce=' + encodeURIComponent( miPosData.exportNonce );
	}

	function renderChange( elementId, changePct ) {
		const el = document.getElementById( elementId );

		if ( null === changePct || undefined === changePct ) {
			el.textContent = '';
			return;
		}

		const sign = changePct >= 0 ? '+' : '';
		el.textContent = sign + changePct + '% vs. período anterior';
		el.classList.toggle( 'text-success', changePct >= 0 );
		el.classList.toggle( 'text-danger', changePct < 0 );
	}

	function renderProductTable( tbodyId, products, valueKey ) {
		const tbody = document.getElementById( tbodyId );
		tbody.innerHTML = '';

		if ( ! products || products.length === 0 ) {
			tbody.innerHTML = '<tr><td colspan="2">Sin datos.</td></tr>';
			return;
		}

		products.forEach( function ( product ) {
			const row = document.createElement( 'tr' );
			const value = 'revenue' === valueKey ? formatPrice( product.revenue ) : product.quantity;
			row.innerHTML = '<td>' + escapeHtml( product.name ) + '</td><td>' + value + '</td>';
			tbody.appendChild( row );
		} );
	}

	function renderNameQtyTable( tbodyId, rows ) {
		const tbody = document.getElementById( tbodyId );
		tbody.innerHTML = '';

		if ( ! rows || rows.length === 0 ) {
			tbody.innerHTML = '<tr><td colspan="2">Sin datos.</td></tr>';
			return;
		}

		rows.forEach( function ( row ) {
			const tr = document.createElement( 'tr' );
			tr.innerHTML = '<td>' + escapeHtml( row.name ) + '</td><td>' + row.quantity + '</td>';
			tbody.appendChild( tr );
		} );
	}

	function renderCashierTable( rows ) {
		const tbody = document.getElementById( 'mi-pos-period-by-cashier' );
		tbody.innerHTML = '';

		if ( ! rows || rows.length === 0 ) {
			tbody.innerHTML = '<tr><td colspan="4">Sin datos.</td></tr>';
			return;
		}

		rows.forEach( function ( row ) {
			const tr = document.createElement( 'tr' );
			tr.innerHTML =
				'<td>' + escapeHtml( row.cashier_name ) + '</td>' +
				'<td>' + row.session_count + '</td>' +
				'<td>' + row.order_count + '</td>' +
				'<td>' + formatPrice( row.total_income ) + '</td>';
			tbody.appendChild( tr );
		} );
	}

	function formatPrice( amount ) {
		return window.MiPOSUtils.formatPrice( amount );
	}

	function escapeHtml( text ) {
		const div = document.createElement( 'div' );
		div.textContent = text;
		return div.innerHTML;
	}

	document.addEventListener( 'DOMContentLoaded', init );
} )();