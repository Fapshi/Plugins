/**
 * Payment-pending overlay for direct pay — shared by the classic checkout (checkout.js)
 * and the block checkout (blocks-checkout.js).
 *
 * After the order is placed and the USSD push is sent:
 *   1. Shows a full-page overlay asking the customer to approve on their phone.
 *   2. Polls /status until the payment resolves.
 *   3. Success → 2 s confirmation state (operator logo) → resolves 'complete'.
 *   4. Failure / timeout → failure message with a Return button → resolves 'failed'
 *      when the customer dismisses it, so the checkout can be submitted again.
 *
 * window.fapshiOverlayData is set by Plugin::registerOverlayScript() via wp_localize_script:
 *   { restBase, maxMs, images: { momo, om },
 *     strings: { pending, mtnUssd, orangeUssd, success, failed, retry, mtn, orange } }
 *
 * Usage: window.fapshiOverlay.run( { orderId, key, operator } ).then( function ( status ) { … } );
 */

( function () {
	'use strict';

	var data    = window.fapshiOverlayData || {};
	var strings = data.strings || {};

	var INTERVAL_MS = 4000;
	var MAX_MS      = data.maxMs || 180000;

	var _overlay      = null;
	var _overlayState = null;

	// ---- Element helpers ----

	function makeEl( tag, cls, text ) {
		var el = document.createElement( tag );
		if ( cls )  { el.className   = cls; }
		if ( text ) { el.textContent  = text; }
		return el;
	}

	function ussdHint( operator ) {
		return operator === 'mtn'    ? strings.mtnUssd
		     : operator === 'orange' ? strings.orangeUssd
		     : '';
	}

	// ---- Overlay states ----

	function setOverlayState( modifier, children ) {
		_overlay.className = 'fapshi-payment-overlay' +
			( modifier ? ' fapshi-payment-overlay--' + modifier : '' );
		while ( _overlay.firstChild ) { _overlay.removeChild( _overlay.firstChild ); }
		var card = makeEl( 'div', 'fapshi-payment-overlay__card' );
		children.forEach( function ( c ) { card.appendChild( c ); } );
		_overlay.appendChild( card );
	}

	function showPending( operator ) {
		if ( _overlayState === 'pending' ) {
			// Already showing — avoid recreating the spinner (which resets its animation).
			return;
		}
		_overlayState = 'pending';
		var spinner = makeEl( 'span', 'fapshi-payment-overlay__spinner' );
		spinner.setAttribute( 'aria-hidden', 'true' );
		var children = [ spinner, makeEl( 'p', 'fapshi-payment-overlay__text', strings.pending ) ];
		var hint = ussdHint( operator );
		if ( hint ) {
			children.push( makeEl( 'p', 'fapshi-payment-overlay__hint', hint ) );
		}
		setOverlayState( '', children );
	}

	function showSuccess( operator ) {
		_overlayState = 'success';
		var children = [];
		if ( operator && data.images ) {
			var src = operator === 'mtn' ? data.images.momo : data.images.om;
			if ( src ) {
				var img = makeEl( 'img', 'fapshi-payment-overlay__logo' );
				img.src = src;
				img.alt = ( operator === 'mtn' ? strings.mtn : strings.orange ) || '';
				img.setAttribute( 'aria-hidden', 'true' );
				children.push( img );
			}
		}
		children.push( makeEl( 'p', 'fapshi-payment-overlay__text', strings.success ) );
		setOverlayState( 'success', children );
	}

	function showFailed( onReturn ) {
		_overlayState = 'failed';
		var btn = makeEl( 'button', 'fapshi-payment-overlay__retry', strings.retry );
		btn.type = 'button';
		btn.addEventListener( 'click', function () {
			removeOverlay();
			onReturn();
		} );
		setOverlayState( 'failed', [
			makeEl( 'p', 'fapshi-payment-overlay__text', strings.failed ),
			btn,
		] );
		btn.focus();
	}

	function removeOverlay() {
		if ( _overlay && _overlay.parentNode ) {
			_overlay.parentNode.removeChild( _overlay );
		}
		_overlay      = null;
		_overlayState = null;
	}

	// ---- Status polling ----

	function pollStatus( details, elapsed, onComplete, onFail ) {
		if ( elapsed > MAX_MS ) { onFail(); return; }

		var base = String( data.restBase || '' ).replace( /\/?$/, '/' );
		var url  = base + 'status/' + encodeURIComponent( details.orderId ) + '?key=' + encodeURIComponent( details.key );

		window.fetch( url, { method: 'GET', credentials: 'omit', cache: 'no-store' } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( body ) {
				if ( 'complete' === body.status ) {
					onComplete( body.operator || details.operator || '' );
				} else if ( 'failed' === body.status ) {
					onFail();
				} else {
					setTimeout( function () {
						pollStatus( details, elapsed + INTERVAL_MS, onComplete, onFail );
					}, INTERVAL_MS );
				}
			} )
			.catch( function () {
				setTimeout( function () {
					pollStatus( details, elapsed + INTERVAL_MS, onComplete, onFail );
				}, INTERVAL_MS );
			} );
	}

	/**
	 * @param {{orderId:string, key:string, operator:string}} details
	 * @returns {Promise<'complete'|'failed'>}
	 */
	function run( details ) {
		return new Promise( function ( resolve ) {
			removeOverlay();
			_overlay = makeEl( 'div', 'fapshi-payment-overlay' );
			_overlay.setAttribute( 'role', 'status' );
			_overlay.setAttribute( 'aria-live', 'polite' );
			document.body.appendChild( _overlay );
			showPending( details.operator || '' );

			pollStatus(
				details,
				0,
				function onComplete( operator ) {
					showSuccess( operator );
					setTimeout( function () { resolve( 'complete' ); }, 2000 );
				},
				function onFail() {
					showFailed( function () { resolve( 'failed' ); } );
				}
			);
		} );
	}

	window.fapshiOverlay = { run: run, failedMessage: strings.failed || '' };
}() );
