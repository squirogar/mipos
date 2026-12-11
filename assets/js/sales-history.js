/**
 * Mi POS — Historial de Ventas.
 *
 * Busca ventas pasadas del POS (cualquier sesión) por número de pedido,
 * producto/SKU o rango de fechas. Cada resultado se muestra colapsado
 * (fecha, número, total, pago) y se expande al hacer clic, mostrando el
 * detalle de productos — mismo formato que usa el reporte de cierre de
 * caja, para que se vea consistente en todo el POS.
 */

( function () {
	'use strict';

	const orderNumberInput = document.getElementById( 'mi-pos-history-order-number' );
	const productInput      = document.getElementById( 'mi-pos-history-product' );
	const dateFromInput     = document.getElementById( 'mi-pos-history-date-from' );
	const dateToInput       = document.getElementById( 'mi-pos-history-date-to' );
	const searchBtn         = document.getElementById( 'mi-pos-history-search-btn' );
	const clearBtn          = document.getElementById( 'mi-pos-history-clear-btn' );
	const statusEl          = document.getElementById( 'mi-pos-history-status' );
	const listEl             = document.getElementById( 'mi-pos-history-list' );
	const paginationEl      = document.getElementById( 'mi-pos-history-pagination' );

	let currentPage = 1;

	function init() {
		searchBtn.addEventListener( 'click', function () {
			currentPage = 1;
			search();
		} );

		clearBtn.addEventListener( 'click', function () {
			orderNumberInput.value = '';
			productInput.value = '';
			dateFromInput.value = '';
			dateToInput.value = '';
			currentPage = 1;
			search();
		} );

		[ orderNumberInput, productInput ].forEach( function ( input ) {
			input.addEventListener( 'keydown', function ( event ) {
				if ( 'Enter' === event.key ) {
					event.preventDefault();
					currentPage = 1;
					search();
				}
			} );
		} );

		// Carga inicial: las ventas más recientes, sin filtros.
		search();
	}

	function search() {
		statusEl.textContent = 'Buscando...';
		listEl.innerHTML = '';
		paginationEl.innerHTML = '';

		const params = new URLSearchParams();
		params.set( 'page', currentPage );

		if ( orderNumberInput.value.trim() ) {
			params.set( 'order_number', orderNumberInput.value.trim() );
		}
		if ( productInput.value.trim() ) {
			params.set( 'product', productInput.value.trim() );
		}
		if ( dateFromInput.value ) {
			params.set( 'date_from', dateFromInput.value );
		}
		if ( dateToInput.value ) {
			params.set( 'date_to', dateToInput.value );
		}

		fetch( miPosData.root + 'sales/search?' + params.toString(), {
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
					statusEl.textContent = result.data.message || 'No se pudo buscar el historial.';
					return;
				}

				renderResults( result.data );
			} )
			.catch( function ( error ) {
				console.error( 'Mi POS: error al buscar el historial de ventas.', error );
				statusEl.textContent = 'Error de conexión al buscar el historial.';
			} );
	}

	function renderResults( data ) {
		if ( ! data.sales || data.sales.length === 0 ) {
			statusEl.textContent = 'No se encontraron ventas con esos filtros.';
			return;
		}

		statusEl.textContent = data.total + ' venta(s) encontrada(s).';

		data.sales.forEach( function ( sale ) {
			listEl.appendChild( buildSaleRow( sale ) );
		} );

		renderPagination( data );
	}

	/**
	 * Construye una fila colapsada de venta, que se expande al hacer
	 * clic mostrando el detalle de productos.
	 */
	function buildSaleRow( sale ) {
		const wrapper = document.createElement( 'div' );
		wrapper.className = 'card mi-pos-history-sale';

		const hasRefund = sale.items.some( function ( item ) {
			return item.refunded_qty > 0;
		} );

		const paymentParts = [];
		if ( sale.payment.cash > 0 ) {
			paymentParts.push( 'Efectivo: ' + window.MiPOSUtils.formatPrice( sale.payment.cash ) );
		}
		if ( sale.payment.card > 0 ) {
			paymentParts.push( 'Tarjeta: ' + window.MiPOSUtils.formatPrice( sale.payment.card ) );
		}
		if ( sale.payment.transfer > 0 ) {
			paymentParts.push( 'Transferencia: ' + window.MiPOSUtils.formatPrice( sale.payment.transfer ) );
		}

		const header = document.createElement( 'button' );
		header.type = 'button';
		header.className = 'btn d-flex align-items-center gap-3 text-start w-100 mi-pos-history-sale-header';
		header.innerHTML =
			'<span class="text-muted" style="width:150px;">' + escapeHtml( sale.date ) + '</span>' +
			'<span class="fw-bold" style="width:170px;">Venta #' + escapeHtml( String( sale.order_number ) ) +
				( hasRefund ? ' <span class="badge text-bg-danger">⟲ Con devolución</span>' : '' ) + '</span>' +
			'<span class="text-muted flex-grow-1">' + escapeHtml( paymentParts.join( ' + ' ) || '—' ) + '</span>' +
			'<span class="fw-bold text-primary">' + window.MiPOSUtils.formatPrice( sale.total ) + '</span>' +
			'<span class="mi-pos-history-sale-arrow">▾</span>';

		const detail = document.createElement( 'div' );
		detail.className = 'card-body border-top mi-pos-history-sale-detail mi-pos-hidden';
		detail.appendChild( buildItemsTable( sale.items ) );

		header.addEventListener( 'click', function () {
			detail.classList.toggle( 'mi-pos-hidden' );
			header.classList.toggle( 'mi-pos-history-sale-header-open' );
		} );

		wrapper.appendChild( header );
		wrapper.appendChild( detail );

		return wrapper;
	}

	function buildItemsTable( items ) {
		const wrapper = document.createElement( 'div' );
		wrapper.className = 'table-responsive';

		const table = document.createElement( 'table' );
		table.className = 'table table-sm table-hover align-middle mb-0';
		table.innerHTML =
			'<thead><tr>' +
				'<th>SKU</th><th>Producto</th><th>Marca</th><th>Categoría</th>' +
				'<th>Unidades</th><th>Costo unit.</th><th>Precio vendido</th><th>Reembolsado</th>' +
			'</tr></thead><tbody></tbody>';

		const tbody = table.querySelector( 'tbody' );

		items.forEach( function ( item ) {
			const row = document.createElement( 'tr' );
			const isRefunded = item.refunded_qty > 0;

			if ( isRefunded ) {
				row.className = 'mi-pos-history-item-refunded';
			}

			const refundedLabel = isRefunded
				? ( item.refunded_qty === item.quantity ? 'Sí (todo)' : 'Parcial (' + item.refunded_qty + ' de ' + item.quantity + ')' )
				: '—';

			row.innerHTML =
				'<td>' + escapeHtml( item.sku || '—' ) + '</td>' +
				'<td>' + escapeHtml( item.name ) + '</td>' +
				'<td>' + escapeHtml( item.brand || '—' ) + '</td>' +
				'<td>' + escapeHtml( item.categories || '—' ) + '</td>' +
				'<td>' + item.quantity + '</td>' +
				'<td>' + window.MiPOSUtils.formatPrice( item.unit_cost ) + '</td>' +
				'<td>' + window.MiPOSUtils.formatPrice( item.unit_price ) + '</td>' +
				'<td>' + ( isRefunded ? '<span class="badge text-bg-danger">' + escapeHtml( refundedLabel ) + '</span>' : '—' ) + '</td>';
			tbody.appendChild( row );
		} );

		wrapper.appendChild( table );
		return wrapper;
	}

	function renderPagination( data ) {
		const totalPages = Math.max( 1, Math.ceil( data.total / data.per_page ) );

		if ( totalPages <= 1 ) {
			return;
		}

		const prevBtn = document.createElement( 'button' );
		prevBtn.type = 'button';
		prevBtn.className = 'btn btn-outline-secondary btn-sm';
		prevBtn.textContent = '← Anterior';
		prevBtn.disabled = currentPage <= 1;
		prevBtn.addEventListener( 'click', function () {
			currentPage--;
			search();
		} );

		const label = document.createElement( 'span' );
		label.className = 'text-muted small';
		label.textContent = 'Página ' + currentPage + ' de ' + totalPages;

		const nextBtn = document.createElement( 'button' );
		nextBtn.type = 'button';
		nextBtn.className = 'btn btn-outline-secondary btn-sm';
		nextBtn.textContent = 'Siguiente →';
		nextBtn.disabled = currentPage >= totalPages;
		nextBtn.addEventListener( 'click', function () {
			currentPage++;
			search();
		} );

		paginationEl.appendChild( prevBtn );
		paginationEl.appendChild( label );
		paginationEl.appendChild( nextBtn );
	}

	function escapeHtml( text ) {
		const div = document.createElement( 'div' );
		div.textContent = text;
		return div.innerHTML;
	}

	document.addEventListener( 'DOMContentLoaded', init );
} )();