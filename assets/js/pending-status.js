/**
 * Polls the status endpoint every 4 s (up to the configured timeout) on the
 * WooCommerce order-received page, then updates the UI when the payment is
 * confirmed or has failed.
 *
 * window.fapshiPendingData is set by Plugin::enqueueConfirmationAssets() via wp_localize_script:
 *   { restUrl, orderId, key, mode, operator, maxMs, payUrl, images: { momo, om },
 *     strings: { pending, confirming, mtnUssd, orangeUssd, success, failed, retry, mtn, orange } }
 */

( function () {
	'use strict';

	var data = window.fapshiPendingData;
	if ( ! data ) return;

	var INTERVAL_MS = 4000;
	var MAX_MS      = data.maxMs || 180000;

	var elapsed    = 0;
	var intervalId = null;

	var box = document.createElement( 'div' );
	box.className = 'fapshi-pending-status';
	box.setAttribute( 'role', 'status' );
	box.setAttribute( 'aria-live', 'polite' );

	// Classic thank-you template first, then the block-theme order confirmation.
	var SELECTORS = '.woocommerce-order, .wc-block-order-confirmation-status, .woocommerce';

	function insertBox() {
		var anchor = document.querySelector( SELECTORS ) ||
			document.querySelector( 'main' ) ||
			document.body;
		anchor.insertBefore( box, anchor.firstChild );
	}

	function render( modifier, elements ) {
		box.className = 'fapshi-pending-status' + ( modifier ? ' fapshi-pending-status--' + modifier : '' );
		while ( box.firstChild ) { box.removeChild( box.firstChild ); }
		elements.forEach( function ( el ) { box.appendChild( el ); } );
	}

	function makeEl( tag, cls, text ) {
		var el = document.createElement( tag );
		if ( cls )  { el.className   = cls; }
		if ( text ) { el.textContent = text; }
		return el;
	}

	function showPending() {
		var spinner = makeEl( 'span', 'fapshi-pending-status__spinner' );
		spinner.setAttribute( 'aria-hidden', 'true' );

		var isDirect = data.mode === 'direct';
		var elements = [ spinner, makeEl( 'span', null, isDirect ? data.strings.pending : data.strings.confirming ) ];

		// Show network-specific USSD fallback instruction for direct pay.
		var op = data.operator || '';
		var ussdText = ! isDirect ? ''
			: op === 'mtn'    ? data.strings.mtnUssd
			: op === 'orange' ? data.strings.orangeUssd
			: '';
		if ( ussdText ) {
			elements.push( makeEl( 'span', 'fapshi-pending-status__hint', ussdText ) );
		}

		render( null, elements );
	}

	function showSuccess( operator ) {
		var elements = [];
		if ( operator && data.images ) {
			var img = makeEl( 'img', 'fapshi-success-logo' );
			img.src = operator === 'mtn' ? data.images.momo : data.images.om;
			img.alt = operator === 'mtn' ? data.strings.mtn : data.strings.orange;
			img.setAttribute( 'aria-hidden', 'true' );
			elements.push( img );
		}
		elements.push( makeEl( 'span', null, data.strings.success ) );
		render( 'success', elements );
	}

	function showFailed() {
		var elements = [ makeEl( 'span', null, data.strings.failed ) ];
		if ( data.payUrl ) {
			var link = makeEl( 'a', 'button fapshi-pending-status__retry', data.strings.retry );
			link.href = data.payUrl;
			elements.push( link );
		}
		render( 'failed', elements );
	}

	function stop() {
		if ( intervalId !== null ) {
			clearInterval( intervalId );
			intervalId = null;
		}
	}

	function buildUrl() {
		// Normalise base URL to always have a trailing slash.
		var base = data.restUrl.replace( /\/?$/, '/' );
		return base + 'status/' + data.orderId + '?key=' + encodeURIComponent( data.key );
	}

	function poll() {
		elapsed += INTERVAL_MS;

		if ( elapsed > MAX_MS ) {
			stop();
			showFailed();
			return;
		}

		window.fetch( buildUrl(), { method: 'GET', credentials: 'omit' } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( body ) {
				if ( 'complete' === body.status ) {
					stop();
					showSuccess( body.operator || '' );
				} else if ( 'failed' === body.status ) {
					stop();
					showFailed();
				}
				// Still pending — keep the current message.
			} )
			.catch( function () {
				// Network error — keep polling until timeout.
			} );
	}

	function start() {
		insertBox();
		showPending();
		intervalId = setInterval( poll, INTERVAL_MS );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
