/**
 * MiPOSCart — módulo del carrito de la venta en curso.
 *
 * Mantiene el estado 100% en memoria del navegador (Opción A que
 * definimos): ninguna petición al servidor ocurre al agregar/quitar/
 * modificar cantidades. Solo al finalizar la venta (paso siguiente) se
 * enviará el carrito completo al backend para crear la orden real.
 *
 * Expone un objeto global `window.MiPOSCart` para que otros scripts
 * (pos.js) puedan agregar productos sin conocer los detalles internos.
 */

window.MiPOSCart = ( function () {
	'use strict';

	// --- Estado interno del carrito ---
	// Array de objetos: { id, name, sku, price, image_url, stock_qty, quantity }
	let items = [];

	// --- Referencias al DOM (cacheadas una sola vez) ---
	const itemsContainer = document.getElementById( 'mi-pos-cart-items' );
	const emptyMsg       = document.getElementById( 'mi-pos-cart-empty-msg' );
	const totalEl        = document.getElementById( 'mi-pos-cart-total' );
	const clearBtn       = document.getElementById( 'mi-pos-cart-clear' );
	const checkoutBtn    = document.getElementById( 'mi-pos-cart-checkout' );
	const checkoutStatusEl = document.getElementById( 'mi-pos-checkout-status' );

	// Contador simple para generar IDs únicos de línea (distinto del ID de
	// producto, ya que un mismo producto puede tener dos líneas separadas
	// si una va a precio normal y otra con precio modificado).
	let nextLineId = 1;

	/**
	 * Agrega un producto al carrito.
	 *
	 * Si el producto ya estaba en el carrito CON EL MISMO PRECIO EFECTIVO,
	 * suma la cantidad en la misma fila. Si el precio difiere (ej. la
	 * primera unidad se vendió a precio normal y esta va con descuento por
	 * daño), se crea una fila aparte — no tendría sentido mezclar dos
	 * precios distintos en una sola línea.
	 *
	 * @param {Object} product       El producto tal como lo devuelve la REST API.
	 * @param {number} quantity      Cantidad a agregar (ya validada por pos.js).
	 * @param {number|null} priceOverride Precio modificado por el cajero, o null si no aplica.
	 * @param {string} reason        Motivo del cambio de precio (obligatorio si priceOverride no es null).
	 */
	function addItem( product, quantity, priceOverride, reason ) {
		const catalogPrice = parseFloat( product.price ) || 0;
		const effectivePrice = ( priceOverride !== null && priceOverride !== undefined )
			? priceOverride
			: catalogPrice;

		const existing = items.find( function ( item ) {
			return item.id === product.id && item.price === effectivePrice;
		} );

		if ( existing ) {
			existing.quantity += quantity;
		} else {
			items.push( {
				line_id: nextLineId++,
				id: product.id,
				name: product.name,
				sku: product.sku,
				catalog_price: catalogPrice,
				price: effectivePrice,
				price_overridden: effectivePrice !== catalogPrice,
				reason: reason || '',
				image_url: product.image_url,
				stock_qty: product.stock_qty,
				quantity: quantity,
			} );
		}

		render();
	}

	/**
	 * Cambia la cantidad de un ítem existente. Si la cantidad resultante
	 * es 0 o menor, el ítem se elimina del carrito.
	 */
	function updateQuantity( lineId, newQuantity ) {
		const item = items.find( function ( item ) {
			return item.line_id === lineId;
		} );

		if ( ! item ) {
			return;
		}

		if ( newQuantity <= 0 ) {
			removeItem( lineId );
			return;
		}

		item.quantity = newQuantity;
		render();
	}

	function removeItem( lineId ) {
		items = items.filter( function ( item ) {
			return item.line_id !== lineId;
		} );
		render();
	}

	function clear() {
		items = [];
		render();
	}

	function getItems() {
		return items;
	}

	function getTotal() {
		return items.reduce( function ( sum, item ) {
			return sum + item.price * item.quantity;
		}, 0 );
	}

	/**
	 * Construye el arreglo de ítems en el formato que espera el backend
	 * (tanto para /calculate-total como para /checkout).
	 */
	function buildItemsPayload() {
		return items.map( function ( item ) {
			const line = {
				product_id: item.id,
				quantity: item.quantity,
			};

			if ( item.price_overridden ) {
				line.price = item.price;
				line.reason = item.reason;
			}

			return line;
		} );
	}

	/**
	 * Vuelve a dibujar el panel completo del carrito a partir del estado
	 * actual. Se llama después de cualquier cambio (agregar, quitar, editar
	 * cantidad, vaciar).
	 */
	function render() {
		itemsContainer.innerHTML = '';

		if ( items.length === 0 ) {
			itemsContainer.appendChild( emptyMsg );
			clearBtn.disabled = true;
			checkoutBtn.disabled = true;
			totalEl.textContent = formatPrice( 0 );
			return;
		}

		items.forEach( function ( item ) {
			itemsContainer.appendChild( buildItemRow( item ) );
		} );

		clearBtn.disabled = false;
		checkoutBtn.disabled = false;
		totalEl.textContent = formatPrice( getTotal() );
	}

	/**
	 * Construye la fila del DOM para un ítem del carrito, con controles
	 * de cantidad (-/+) y botón de eliminar.
	 */
	function buildItemRow( item ) {
		const row = document.createElement( 'li' );
		row.className = 'list-group-item d-flex align-items-center gap-2 mi-pos-cart-item';

		const subtotal = item.price * item.quantity;

		const priceHtml = item.price_overridden
			? '<span class="text-decoration-line-through text-muted small">' + formatPrice( item.catalog_price ) + '</span> ' +
			  '<span class="text-warning-emphasis small fw-bold">' + formatPrice( item.price ) + ' c/u</span>'
			: '<span class="text-muted small">' + formatPrice( item.price ) + ' c/u</span>';

		row.innerHTML =
			'<img src="' + escapeHtml( item.image_url || '' ) + '" class="mi-pos-cart-item-img rounded" alt="" />' +
			'<div class="flex-grow-1 mi-pos-cart-item-info">' +
				'<div class="small fw-bold mi-pos-cart-item-name">' + escapeHtml( item.name ) + '</div>' +
				priceHtml +
				( item.price_overridden ? '<div class="text-warning-emphasis small fst-italic">' + escapeHtml( item.reason ) + '</div>' : '' ) +
			'</div>' +
			'<div class="btn-group btn-group-sm" role="group">' +
				'<button type="button" class="btn btn-outline-secondary" data-action="decrease">−</button>' +
				'<button type="button" class="btn btn-outline-secondary disabled">' + item.quantity + '</button>' +
				'<button type="button" class="btn btn-outline-secondary" data-action="increase">+</button>' +
			'</div>' +
			'<span class="fw-bold mi-pos-cart-item-subtotal">' + formatPrice( subtotal ) + '</span>' +
			'<button type="button" class="btn-close mi-pos-cart-item-remove" title="Quitar" aria-label="Quitar"></button>';

		// Botones de cantidad.
		row.querySelector( '[data-action="decrease"]' ).addEventListener( 'click', function () {
			updateQuantity( item.line_id, item.quantity - 1 );
		} );

		row.querySelector( '[data-action="increase"]' ).addEventListener( 'click', function () {
			updateQuantity( item.line_id, item.quantity + 1 );
		} );

		// Botón de eliminar.
		row.querySelector( '.mi-pos-cart-item-remove' ).addEventListener( 'click', function () {
			removeItem( item.line_id );
		} );

		return row;
	}

	/**
	 * Envía el carrito completo + el desglose de pagos al endpoint de
	 * checkout para crear la orden real en WooCommerce.
	 *
	 * Importante: si el servidor responde con error (ej. stock
	 * insuficiente, o el pago no cuadra con el total), el carrito NO se
	 * vacía — se deja intacto para que el cajero pueda ajustar y reintentar.
	 *
	 * @param {Array} payments Arreglo armado por MiPOSPayment, ej.:
	 *   [{ method: 'card', amount: 20000 }, { method: 'cash', amount: 30000, received: 50000 }]
	 */
	function checkout( payments ) {
		if ( items.length === 0 ) {
			return;
		}

		checkoutBtn.disabled = true;
		clearBtn.disabled = true;
		setCheckoutStatus( 'Procesando venta...', false );

		const payload = {
			items: buildItemsPayload(),
			payments: payments,
		};

		fetch( miPosData.root + 'checkout', {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': miPosData.nonce,
			},
			body: JSON.stringify( payload ),
		} )
			.then( function ( response ) {
				return response.json().then( function ( data ) {
					return { ok: response.ok, data: data };
				} );
			} )
			.then( function ( result ) {
				if ( ! result.ok ) {
					handleCheckoutError( result.data );
					return;
				}

				let message = 'Venta #' + result.data.order_number + ' completada. Total: ' + formatPrice( parseFloat( result.data.total ) );

				const change = parseFloat( result.data.change );
				if ( ! isNaN( change ) && change > 0.01 ) {
					message += ' | Vuelto: ' + formatPrice( change );
				}

				setCheckoutStatus( message, false );
				clear();
			} )
			.catch( function ( error ) {
				console.error( 'Mi POS: error de conexión al finalizar la venta.', error );
				setCheckoutStatus( 'Error de conexión al finalizar la venta. Intenta de nuevo.', true );
				render(); // re-habilita los botones ya que el carrito sigue con productos
			} );
	}

	/**
	 * Muestra el error específico devuelto por el backend. Si es un error
	 * de stock insuficiente, lista cada producto afectado con el detalle
	 * de cuánto se pidió vs. cuánto hay disponible.
	 */
	function handleCheckoutError( errorData ) {
		if ( errorData.code === 'mi_pos_insufficient_stock' && errorData.data && errorData.data.items ) {
			const lines = errorData.data.items.map( function ( item ) {
				return item.name + ' (pediste ' + item.requested + ', disponible ' + item.available + ')';
			} );
			setCheckoutStatus( 'Stock insuficiente: ' + lines.join( '; ' ), true );
		} else {
			setCheckoutStatus( errorData.message || 'No se pudo finalizar la venta.', true );
		}

		render(); // el carrito sigue teniendo productos, re-habilitar botones
	}

	function setCheckoutStatus( message, isError ) {
		checkoutStatusEl.textContent = message;
		checkoutStatusEl.classList.toggle( 'mi-pos-checkout-status-error', !! isError );
	}

	function formatPrice( amount ) {
		return window.MiPOSUtils.formatPrice( amount );
	}

	function escapeHtml( text ) {
		const div = document.createElement( 'div' );
		div.textContent = text;
		return div.innerHTML;
	}

	/**
	 * Consulta al backend el total REAL de la venta (subtotal + impuesto,
	 * calculado con las tasas de impuesto de WooCommerce) antes de abrir
	 * el modal de pago. Esto evita cobrar de menos en tiendas con
	 * impuestos habilitados, donde el total mostrado mientras se arma el
	 * carrito no incluye impuesto todavía.
	 */
	function openPaymentModal() {
		if ( items.length === 0 ) {
			return;
		}

		checkoutBtn.disabled = true;
		setCheckoutStatus( 'Calculando total...', false );

		fetch( miPosData.root + 'calculate-total', {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': miPosData.nonce,
			},
			body: JSON.stringify( { items: buildItemsPayload() } ),
		} )
			.then( function ( response ) {
				return response.json().then( function ( data ) {
					return { ok: response.ok, data: data };
				} );
			} )
			.then( function ( result ) {
				if ( ! result.ok ) {
					setCheckoutStatus( result.data.message || 'No se pudo calcular el total.', true );
					render();
					return;
				}

				setCheckoutStatus( '', false );
				checkoutBtn.disabled = false;

				window.MiPOSPayment.open( result.data, function ( payments ) {
					checkout( payments );
				} );
			} )
			.catch( function ( error ) {
				console.error( 'Mi POS: error al calcular el total.', error );
				setCheckoutStatus( 'Error de conexión al calcular el total. Intenta de nuevo.', true );
				render();
			} );
	}

	function init() {
		clearBtn.addEventListener( 'click', function () {
			clear();
		} );

		checkoutBtn.addEventListener( 'click', openPaymentModal );
	}

	document.addEventListener( 'DOMContentLoaded', init );

	// --- API pública del módulo ---
	return {
		addItem: addItem,
		removeItem: removeItem,
		updateQuantity: updateQuantity,
		clear: clear,
		getItems: getItems,
		getTotal: getTotal,
	};
} )();