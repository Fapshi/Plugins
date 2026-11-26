/**
 * Classic checkout / "Pay for order" page: shows the MTN MoMo or Orange Money logo
 * next to the Fapshi phone field as the customer types.
 *
 * WooCommerce re-renders the payment section over AJAX, so events are delegated
 * to the document.
 *
 * window.fapshiCheckoutData is set by Plugin::enqueueCheckoutAssets() via wp_localize_script:
 *   { images: { momo, om }, strings: { mtn, orange } }
 */

( function () {
	'use strict';

	var data    = window.fapshiCheckoutData || {};
	var images  = data.images || {};
	var strings = data.strings || {};

	/**
	 * Returns 'mtn', 'orange', or null based on the first 3 digits of a
	 * Cameroonian number.
	 *
	 * Ranges (as of 2025, source: Cameroonian telecoms authority):
	 *   MTN:    650–654, 670–679, 680–684
	 *   Orange: 640–649, 655–659, 685–689, 690–699
	 *
	 * @param {string} input  Raw user input (not yet normalised).
	 * @returns {'mtn'|'orange'|null}
	 */
	function detectOperator( input ) {
		var cleaned = String( input ).replace( /[\s\-.()+]/g, '' );
		cleaned     = cleaned.replace( /^(00237|237)/, '' );

		if ( cleaned.length < 3 || ! /^6[45789]/.test( cleaned ) ) {
			return null;
		}

		var prefix = parseInt( cleaned.substring( 0, 3 ), 10 );

		if ( ( prefix >= 650 && prefix <= 654 ) ||
		     ( prefix >= 670 && prefix <= 679 ) ||
		     ( prefix >= 680 && prefix <= 684 ) ) {
			return 'mtn';
		}

		if ( ( prefix >= 640 && prefix <= 649 ) ||
		     ( prefix >= 655 && prefix <= 659 ) ||
		     ( prefix >= 685 && prefix <= 699 ) ) {
			return 'orange';
		}

		return null;
	}

	function update( input ) {
		var wrap = input.closest( '.fapshi-phone-input-wrap' );
		var logo = wrap ? wrap.querySelector( '.fapshi-operator-logo' ) : null;
		if ( ! logo ) { return; }

		var operator = detectOperator( input.value );
		if ( ! operator ) {
			logo.classList.remove( 'fapshi-operator-logo--visible' );
			input.classList.remove( 'fapshi-has-logo' );
			return;
		}

		logo.src = operator === 'mtn' ? images.momo : images.om;
		logo.alt = operator === 'mtn' ? ( strings.mtn || 'MTN MoMo' ) : ( strings.orange || 'Orange Money' );
		logo.classList.add( 'fapshi-operator-logo--visible' );
		input.classList.add( 'fapshi-has-logo' );
	}

	document.addEventListener( 'input', function ( e ) {
		if ( e.target && e.target.id === 'fapshi-phone' ) {
			update( e.target );
		}
	} );

	// Prefilled billing phone: show the logo once the payment section is (re-)rendered.
	function refresh() {
		var input = document.getElementById( 'fapshi-phone' );
		if ( input ) { update( input ); }
	}

	document.addEventListener( 'DOMContentLoaded', refresh );

	if ( ! window.jQuery ) {
		return;
	}
	var $ = window.jQuery;

	$( document.body ).on( 'updated_checkout payment_method_selected', refresh );

	/**
	 * Direct pay: WooCommerce's checkout.js fires checkout_place_order_success after the
	 * order is placed. Returning false stops its redirect so the payment-pending overlay
	 * can poll first (same flow as Fapshi for Give).
	 *   Success → go to the order-received page.
	 *   Failure → unblock the form and show the error so the customer can try again;
	 *             WooCommerce reuses the same order on the next submit.
	 */
	$( 'form.checkout' ).on( 'checkout_place_order_success', function ( e, result ) {
		if ( ! result || ! result.fapshi_order_id || ! window.fapshiOverlay ) {
			return true;
		}

		var $form = $( this );

		window.fapshiOverlay.run( {
			orderId:  result.fapshi_order_id,
			key:      result.fapshi_key,
			operator: result.fapshi_operator || '',
		} ).then( function ( status ) {
			if ( 'complete' === status ) {
				window.location.href = result.redirect;
				return;
			}

			$form.removeClass( 'processing' ).unblock();
			$( '.woocommerce-NoticeGroup-checkout, .woocommerce-error, .woocommerce-message' ).remove();

			var $li = $( '<li>' ).text( window.fapshiOverlay.failedMessage );
			var $notice = $( '<div class="woocommerce-NoticeGroup woocommerce-NoticeGroup-checkout">' )
				.append( $( '<ul class="woocommerce-error" role="alert">' ).append( $li ) );
			$form.prepend( $notice );
			$( 'html, body' ).animate( { scrollTop: $form.offset().top - 100 }, 600 );
			$( document.body ).trigger( 'update_checkout' );
		} );

		return false;
	} );
}() );
