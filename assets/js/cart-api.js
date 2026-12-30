/**
 * Cart API — all Store API network calls.
 *
 * Nothing outside this module calls fetch() for cart operations.
 * Handles nonce management, 403 retry, and error normalization.
 */

import config from '@kaupang/lean-cart/config';

const { storeApiBase, storeApiQuery = '' } = config;
// Every address of the Store API: what the page adds to them all goes last (the language, on a translated page).
const address = ( endpoint ) => storeApiBase + endpoint + ( storeApiQuery && ( ( storeApiBase + endpoint ).includes( '?' ) ? '&' : '?' ) + storeApiQuery );
let nonce = config.nonce;

// A request that never answers would hold the store's write queue; abort it so
// the store re-fetches the real cart and moves on.
export const REQUEST_TIMEOUT_MS = 20000;

/**
 * A signal that aborts after `ms`. Every time limit in the cart's network path
 * goes through here (tools/check-cart-queue.mjs scales them down).
 */
export function timeoutSignal( ms = REQUEST_TIMEOUT_MS ) {
	if ( AbortSignal.timeout ) {
		return AbortSignal.timeout( ms );
	}
	const controller = new AbortController();
	setTimeout( () => controller.abort( new DOMException( 'Timed out', 'TimeoutError' ) ), ms );
	return controller.signal;
}

export function wait( ms ) {
	return new Promise( r => timeoutSignal( ms ).addEventListener( 'abort', r, { once: true } ) );
}

/**
 * Update the stored nonce from a response's Nonce header.
 * The Store API returns a fresh nonce on every cart route response.
 */
function updateNonce( response ) {
	const fresh = response.headers.get( 'Nonce' ) || response.headers.get( 'X-WC-Store-API-Nonce' );
	if ( fresh ) {
		nonce = fresh;
	}
}

/**
 * Normalize any error into a consistent shape.
 */
function normalizeError( data, response ) {
	if ( data && data.code ) {
		return { code: data.code, message: data.message || '', data: data.data || null };
	}
	return {
		code: 'api_error',
		message: response?.statusText || 'Unknown error',
		data: null,
	};
}

/**
 * A failed or timed-out transport. A timeout carries no message, so the UI
 * shows its own update-error text.
 */
function networkError( err ) {
	if ( err?.name === 'TimeoutError' || err?.name === 'AbortError' ) {
		return { code: 'request_timeout', message: '', data: null };
	}
	return { code: 'network_error', message: err?.message || 'Network request failed', data: null };
}

/**
 * Core request method.
 *
 * @param {string} endpoint  - Relative to storeApiBase (e.g., 'cart').
 * @param {object} options   - { method, body }.
 * @param {boolean} isRetry  - Internal flag to prevent infinite retry loops.
 * @returns {Promise<object>} Parsed JSON response.
 */
async function request( endpoint, { method = 'GET', body = null } = {}, isRetry = false ) {
	const url = address( endpoint );
	const headers = { 'Nonce': nonce };
	const signal = timeoutSignal();

	if ( body ) {
		headers['Content-Type'] = 'application/json';
	}

	let response;
	try {
		response = await fetch( url, {
			method,
			headers,
			credentials: 'include',
			cache: 'no-store',
			body: body ? JSON.stringify( body ) : null,
			signal,
		} );
	} catch ( err ) {
		throw networkError( err );
	}

	updateNonce( response );

	// On 403, attempt one nonce refresh via a GET to cart, then retry.
	if ( response.status === 403 && ! isRetry ) {
		try {
			const refresh = await fetch( address( 'cart' ), {
				method: 'GET',
				headers: { 'Nonce': nonce },
				credentials: 'include',
				cache: 'no-store',
				signal,
			} );
			updateNonce( refresh );
		} catch {
			// Nonce refresh failed — fall through to throw below.
		}
		return request( endpoint, { method, body }, true );
	}

	let data;
	try {
		data = await response.json();
	} catch ( err ) {
		throw networkError( err );
	}

	if ( ! response.ok ) {
		throw normalizeError( data, response );
	}

	return data;
}

// ── Public API ──────────────────────────────────────────────────

export function getCart() {
	return request( 'cart' );
}

export function addItem( payload ) {
	const { id, quantity = 1, variation = [], ...rest } = payload;
	return request( 'cart/add-item', {
		method: 'POST',
		body: { id, quantity, variation, ...rest },
	} );
}

export function updateItem( { key, quantity } ) {
	return request( 'cart/update-item', {
		method: 'POST',
		body: { key, quantity },
	} );
}

export function removeItem( { key } ) {
	return request( 'cart/remove-item', {
		method: 'POST',
		body: { key },
	} );
}

export function applyCoupon( { code } ) {
	return request( 'cart/apply-coupon', {
		method: 'POST',
		body: { code },
	} );
}

export function removeCoupon( { code } ) {
	return request( 'cart/remove-coupon', {
		method: 'POST',
		body: { code },
	} );
}

/**
 * A Store API extension's update callback (POST cart/extensions): what a
 * plugin registered with woocommerce_store_api_register_update_callback().
 * Answers the cart, recalculated.
 */
export function updateExtension( { namespace, data } ) {
	return request( 'cart/extensions', {
		method: 'POST',
		body: { namespace, data },
	} );
}
