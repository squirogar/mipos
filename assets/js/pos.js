/**
 * Mi POS — lógica de búsqueda/escaneo, grid de resultados y confirmación.
 *
 * Flujo resumido:
 *  - Enter en el input        -> flujo de ESCANEO (match exacto por SKU)
 *  - Pausa al escribir (400ms) -> flujo MANUAL (búsqueda parcial + grid)
 *  - Click en un producto (del grid o de la confirmación exacta)
 *    -> siempre pasa por la tarjeta de confirmación antes de tocar el carrito
 */

( function () {
	'use strict';

	// --- Referencias a elementos del DOM (se cachean una sola vez) ---
	const searchInput   = document.getElementById( 'mi-pos-search' );
	const statusEl      = document.getElementById( 'mi-pos-status' );
	const gridEl        = document.getElementById( 'mi-pos-grid' );

	const confirmModal  = document.getElementById( 'mi-pos-confirm-modal' );
	const confirmImage  = document.getElementById( 'mi-pos-confirm-image' );
	const confirmName   = document.getElementById( 'mi-pos-confirm-name' );
	const confirmSku    = document.getElementById( 'mi-pos-confirm-sku' );
	const confirmPrice  = document.getElementById( 'mi-pos-confirm-price' );
	const confirmCost   = document.getElementById( 'mi-pos-confirm-cost' );
	const confirmStock  = document.getElementById( 'mi-pos-confirm-stock' );
	const confirmQty    = document.getElementById( 'mi-pos-confirm-qty' );
	const confirmAddBtn = document.getElementById( 'mi-pos-confirm-add' );
	const confirmCancelBtn = document.getElementById( 'mi-pos-confirm-cancel' );

	const priceToggle    = document.getElementById( 'mi-pos-confirm-price-toggle' );
	const priceOverrideBox = document.getElementById( 'mi-pos-confirm-price-override' );
	const newPriceInput  = document.getElementById( 'mi-pos-confirm-new-price' );
	const priceReasonInput = document.getElementById( 'mi-pos-confirm-price-reason' );

	// Instancia del modal de Bootstrap: maneja el scroll interno, el foco
	// y el cierre con Escape/clic afuera de forma nativa.
	const confirmModalInstance = new bootstrap.Modal( confirmModal );

	// Sin importar cómo se cierre el modal (nuestro botón "Cancelar", la
	// X, un clic afuera, o la tecla Escape), siempre se debe limpiar el
	// estado y devolver el foco al buscador.
	confirmModal.addEventListener( 'hidden.bs.modal', function () {
		productPendingConfirmation = null;
		resetSearchInput();
	} );

	// Guarda el producto actualmente mostrado en la tarjeta de confirmación.
	let productPendingConfirmation = null;

	// Timer usado para el debounce de la búsqueda manual.
	let debounceTimer = null;
	const DEBOUNCE_MS = 400;

	/**
	 * Punto de entrada: escucha el input de búsqueda/escaneo.
	 */
	function init() {
		searchInput.addEventListener( 'keydown', onSearchKeydown );
		searchInput.addEventListener( 'input', onSearchInput );

		confirmCancelBtn.addEventListener( 'click', closeConfirmModal );
		confirmAddBtn.addEventListener( 'click', onConfirmAdd );

		priceToggle.addEventListener( 'change', onPriceToggleChange );

		searchInput.focus();
	}

	/**
	 * Detecta la tecla Enter -> dispara el flujo de ESCANEO.
	 * (El lector de código de barras envía Enter automáticamente al terminar).
	 */
	function onSearchKeydown( event ) {
		if ( event.key !== 'Enter' ) {
			return;
		}

		event.preventDefault();

		// Cancela cualquier búsqueda manual pendiente por debounce, ya que
		// el Enter tiene prioridad (el usuario terminó de escanear/escribir).
		clearTimeout( debounceTimer );

		const query = searchInput.value.trim();

		if ( query.length < 2 ) {
			return;
		}

		handleScanFlow( query );
	}

	/**
	 * Detecta escritura manual (sin Enter) y espera una pausa antes de
	 * buscar, para no disparar una petición por cada letra.
	 */
	function onSearchInput() {
		clearTimeout( debounceTimer );

		const query = searchInput.value.trim();

		if ( query.length < 2 ) {
			clearStatus();
			clearGrid();
			return;
		}

		debounceTimer = setTimeout( function () {
			handleManualFlow( query );
		}, DEBOUNCE_MS );
	}

	/**
	 * Flujo de ESCANEO: espera match exacto por SKU.
	 *  - 1 resultado exacto  -> abre la tarjeta de confirmación directo.
	 *  - varios resultados   -> (caso raro) cae al grid, igual que el flujo manual.
	 *  - sin resultados      -> mensaje de error.
	 */
	function handleScanFlow( query ) {
		setStatus( 'Buscando...' );
		clearGrid();

		fetchProducts( query )
			.then( function ( data ) {
				if ( data.exact_match && data.products.length === 1 ) {
					clearStatus();
					openConfirmModal( data.products[ 0 ] );
					return;
				}

				if ( data.products.length === 0 ) {
					setStatus( 'Producto no encontrado. Intenta de nuevo.' );
					resetSearchInput();
					return;
				}

				// Match no exacto con varias coincidencias: mostrar grid.
				clearStatus();
				renderGrid( data.products );
			} )
			.catch( handleFetchError );
	}

	/**
	 * Flujo MANUAL: siempre muestra un grid con las coincidencias,
	 * para que el cajero elija visualmente.
	 */
	function handleManualFlow( query ) {
		setStatus( 'Buscando...' );

		fetchProducts( query )
			.then( function ( data ) {
				if ( data.products.length === 0 ) {
					setStatus( 'Sin coincidencias para "' + query + '".' );
					clearGrid();
					return;
				}

				clearStatus();
				renderGrid( data.products );
			} )
			.catch( handleFetchError );
	}

	/**
	 * Hace la petición a nuestro endpoint REST.
	 * Devuelve una Promise que resuelve con el JSON ya parseado.
	 */
	function fetchProducts( query ) {
		const url = miPosData.root + 'products/search?q=' + encodeURIComponent( query );

		return fetch( url, {
			method: 'GET',
			headers: {
				'X-WP-Nonce': miPosData.nonce,
			},
		} ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( 'HTTP ' + response.status );
			}
			return response.json();
		} );
	}

	function handleFetchError( error ) {
		console.error( 'Mi POS: error al buscar productos.', error );
		setStatus( 'Ocurrió un error al buscar. Intenta de nuevo.' );
	}

	/**
	 * Dibuja el grid de resultados. Cada tarjeta, al hacer click,
	 * abre la tarjeta de confirmación (nunca agrega directo al carrito).
	 */
	function renderGrid( products ) {
		gridEl.innerHTML = '';

		products.forEach( function ( product ) {
			const col = document.createElement( 'div' );
			col.className = 'col';

			const outOfStock = ! product.in_stock;

			const card = document.createElement( 'button' );
			card.type = 'button';
			card.className = 'card h-100 w-100 border-0 shadow-sm text-start mi-pos-grid-item';
			card.setAttribute( 'data-product-id', product.id );

			if ( outOfStock ) {
				card.classList.add( 'mi-pos-grid-item-out-of-stock' );
				card.disabled = true;
			}

			card.innerHTML =
				'<img src="' + escapeHtml( product.image_url || '' ) + '" class="card-img-top mi-pos-grid-item-img" alt="" />' +
				'<div class="card-body p-2">' +
					'<div class="small mi-pos-grid-item-name">' + escapeHtml( product.name ) + '</div>' +
					'<div class="fw-bold text-primary">' + formatPrice( product.price ) + '</div>' +
					( outOfStock ? '<span class="badge bg-danger mt-1">Sin stock</span>' : '' ) +
				'</div>';

			card.addEventListener( 'click', function () {
				openConfirmModal( product );
			} );

			col.appendChild( card );
			gridEl.appendChild( col );
		} );
	}

	function clearGrid() {
		gridEl.innerHTML = '';
	}

	/**
	 * Abre la tarjeta de confirmación con los datos del producto elegido.
	 * Nada se agrega al carrito hasta que el cajero confirme explícitamente.
	 */
	function openConfirmModal( product ) {
		productPendingConfirmation = product;

		confirmImage.src = product.image_url || '';
		confirmName.textContent = product.name;
		confirmSku.textContent = product.sku || '—';
		confirmPrice.textContent = formatPrice( product.price );
		confirmCost.textContent = product.cost > 0 ? formatPrice( product.cost ) : 'No definido';
		confirmQty.value = 1;

		// Reinicia el bloque de modificar precio en cada apertura.
		priceToggle.checked = false;
		priceOverrideBox.classList.add( 'mi-pos-hidden' );
		newPriceInput.value = parseFloat( product.price ).toFixed( miPosData.priceDecimals );
		priceReasonInput.value = '';

		if ( product.in_stock ) {
			confirmStock.textContent = 'Stock disponible: ' + ( product.stock_qty ?? '—' );
			confirmAddBtn.disabled = false;
		} else {
			confirmStock.textContent = 'Sin stock disponible';
			confirmAddBtn.disabled = true;
		}

		confirmModalInstance.show();
	}

	/**
	 * Muestra/oculta los campos de precio modificado + motivo.
	 */
	function onPriceToggleChange() {
		if ( priceToggle.checked ) {
			priceOverrideBox.classList.remove( 'mi-pos-hidden' );
			newPriceInput.focus();
		} else {
			priceOverrideBox.classList.add( 'mi-pos-hidden' );
		}
	}

	function closeConfirmModal() {
		confirmModalInstance.hide();
		// La limpieza de estado ocurre en el listener 'hidden.bs.modal',
		// así queda cubierta sin importar cómo se cerró el modal.
	}

	/**
	 * Acción del botón "Agregar al carrito".
	 * Delega el manejo del estado y la UI del carrito al módulo MiPOSCart.
	 * Si el cajero activó "Modificar precio", valida que haya un motivo
	 * antes de permitir continuar.
	 */
	function onConfirmAdd() {
		if ( ! productPendingConfirmation ) {
			return;
		}

		const quantity = parseInt( confirmQty.value, 10 ) || 1;

		let priceOverride = null;
		let reason = '';

		if ( priceToggle.checked ) {
			const newPrice = parseFloat( newPriceInput.value );

			if ( isNaN( newPrice ) || newPrice <= 0 ) {
				alert( 'Ingresa un precio válido (mayor a 0).' );
				newPriceInput.focus();
				return;
			}

			reason = priceReasonInput.value.trim();

			if ( reason === '' ) {
				alert( 'Debes indicar un motivo para modificar el precio.' );
				priceReasonInput.focus();
				return;
			}

			priceOverride = newPrice;
		}

		window.MiPOSCart.addItem( productPendingConfirmation, quantity, priceOverride, reason );

		closeConfirmModal();
	}

	function resetSearchInput() {
		searchInput.value = '';
		clearGrid();
		searchInput.focus();
	}

	function setStatus( message ) {
		statusEl.textContent = message;
	}

	function clearStatus() {
		statusEl.textContent = '';
	}

	function formatPrice( price ) {
		return window.MiPOSUtils.formatPrice( price );
	}

	/**
	 * Escapa HTML básico para evitar inyección al insertar nombres de
	 * producto (que vienen del usuario/admin de WooCommerce) vía innerHTML.
	 */
	function escapeHtml( text ) {
		const div = document.createElement( 'div' );
		div.textContent = text;
		return div.innerHTML;
	}

	document.addEventListener( 'DOMContentLoaded', init );
} )();