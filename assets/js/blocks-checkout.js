/**
 * Registers the Fapshi gateway in WooCommerce's block-based checkout.
 *
 * Settings come from FapshiBlocksSupport::get_payment_method_data():
 *   wc.wcSettings.getSetting( 'fapshi_data' ) = {
 *     title, description, paymentMode, supports,
 *     images: { momo, om },
 *     strings: { mtn, orange, phoneLabel, phonePlaceholder, phoneDesc, phoneError, redirectNotice }
 *   }
 *
 * In direct-pay mode the phone number is sent to the server as paymentMethodData.fapshi_phone,
 * which WooCommerce exposes to the gateway as $_POST['fapshi_phone'].
 */

( function () {
	'use strict';

	if ( ! window.wc || ! window.wc.wcBlocksRegistry || ! window.wc.wcSettings || ! window.wp || ! window.wp.element ) {
		return;
	}

	var registerPaymentMethod = window.wc.wcBlocksRegistry.registerPaymentMethod;
	var settings              = window.wc.wcSettings.getSetting( 'fapshi_data', {} );
	var decodeEntities        = ( window.wp.htmlEntities && window.wp.htmlEntities.decodeEntities ) || function ( s ) { return s; };

	var createElement = window.wp.element.createElement;
	var useState      = window.wp.element.useState;
	var useEffect     = window.wp.element.useEffect;

	var strings     = settings.strings || {};
	var images      = settings.images || {};
	var isDirectPay = ( settings.paymentMode === 'direct' );
	var title       = decodeEntities( settings.title || 'Mobile Money (MTN / Orange)' );
	var description = decodeEntities( settings.description || '' );

	/**
	 * Strips formatting and country code, returning 9 raw digits or null.
	 *
	 * @param {string} input
	 * @returns {string|null}
	 */
	function normalisePhone( input ) {
		var cleaned = String( input || '' ).replace( /[\s\-.()+]/g, '' );
		cleaned     = cleaned.replace( /^(00237|237)/, '' );
		// Accept 9-digit numbers starting with a known Cameroonian mobile prefix (64, 65, 67, 68, 69).
		return /^6[45789]\d{7}$/.test( cleaned ) ? cleaned : null;
	}

	/**
	 * Returns 'mtn', 'orange', or null based on the first 3 digits of a
	 * Cameroonian number (ranges as of 2025, Cameroonian telecoms authority).
	 *
	 * @param {string} input  Raw user input (not yet normalised).
	 * @returns {'mtn'|'orange'|null}
	 */
	function detectOperator( input ) {
		var cleaned = String( input || '' ).replace( /[\s\-.()+]/g, '' );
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

	/**
	 * Reads the gateway's extra result keys from the checkout response. WooCommerce passes
	 * them as an object, or as [ { key, value } ] pairs depending on the version.
	 *
	 * @returns {Object<string, string>}
	 */
	function paymentDetails( args ) {
		var raw = ( args && args.processingResponse && args.processingResponse.paymentDetails ) || {};
		if ( ! Array.isArray( raw ) ) {
			return raw;
		}
		var out = {};
		raw.forEach( function ( item ) {
			if ( item && item.key ) { out[ item.key ] = item.value; }
		} );
		return out;
	}

	function Label() {
		return createElement(
			'span',
			{ className: 'fapshi-blocks-label' },
			createElement( 'span', { className: 'fapshi-blocks-label__text' }, title ),
			createElement(
				'span',
				{ className: 'fapshi-method-icons' },
				createElement( 'img', { src: images.momo, alt: strings.mtn || 'MTN MoMo', width: 24, height: 24 } ),
				createElement( 'img', { src: images.om, alt: strings.orange || 'Orange Money', width: 24, height: 24 } )
			)
		);
	}

	function Description() {
		return description
			? createElement( 'p', { className: 'fapshi-blocks-description' }, description )
			: null;
	}

	function Content( props ) {
		var eventRegistration = props.eventRegistration || {};
		var emitResponse      = props.emitResponse || {};
		var billingPhone      = ( props.billing && props.billing.billingAddress && props.billing.billingAddress.phone ) || '';

		var phoneState = useState( billingPhone );
		var phone      = phoneState[ 0 ];
		var setPhone   = phoneState[ 1 ];

		useEffect( function () {
			if ( ! eventRegistration.onPaymentSetup ) {
				return undefined;
			}
			return eventRegistration.onPaymentSetup( function () {
				if ( ! isDirectPay ) {
					return { type: emitResponse.responseTypes.SUCCESS };
				}
				var normalised = normalisePhone( phone );
				if ( ! normalised ) {
					return {
						type:    emitResponse.responseTypes.ERROR,
						message: strings.phoneError || 'Enter a Cameroonian mobile number, e.g. 677 12 34 56.',
					};
				}
				return {
					type: emitResponse.responseTypes.SUCCESS,
					meta: { paymentMethodData: { fapshi_phone: normalised } },
				};
			} );
		}, [ eventRegistration.onPaymentSetup, emitResponse.responseTypes, phone ] );

		// Direct pay: once the order is placed, show the payment-pending overlay and poll
		// before WooCommerce redirects (same flow as Fapshi for Give). Returning an error
		// keeps the customer on the checkout so they can try again.
		useEffect( function () {
			if ( ! isDirectPay || ! eventRegistration.onCheckoutSuccess ) {
				return undefined;
			}
			return eventRegistration.onCheckoutSuccess( function ( args ) {
				var details = paymentDetails( args );
				if ( ! details.fapshi_order_id || ! window.fapshiOverlay ) {
					return true;
				}
				return window.fapshiOverlay.run( {
					orderId:  details.fapshi_order_id,
					key:      details.fapshi_key,
					operator: details.fapshi_operator || '',
				} ).then( function ( status ) {
					if ( 'complete' === status ) {
						return { type: emitResponse.responseTypes.SUCCESS };
					}
					return {
						type:           emitResponse.responseTypes.ERROR,
						message:        window.fapshiOverlay.failedMessage,
						messageContext: emitResponse.noticeContexts ? emitResponse.noticeContexts.PAYMENTS : undefined,
						retry:          true,
					};
				} );
			} );
		}, [ eventRegistration.onCheckoutSuccess, emitResponse.responseTypes, emitResponse.noticeContexts ] );

		if ( ! isDirectPay ) {
			return createElement(
				'div',
				null,
				createElement( Description ),
				createElement(
					'p',
					{ className: 'fapshi-redirect-notice' },
					strings.redirectNotice || "You will be redirected to Fapshi's secure page to complete your payment via Mobile Money."
				)
			);
		}

		var operator = detectOperator( phone );
		var logoSrc  = operator === 'mtn' ? images.momo : ( operator === 'orange' ? images.om : null );
		var logoAlt  = operator === 'mtn' ? ( strings.mtn || 'MTN MoMo' ) : ( strings.orange || 'Orange Money' );

		return createElement(
			'div',
			{ className: 'fapshi-phone-field' },
			createElement( Description ),
			createElement(
				'label',
				{ htmlFor: 'fapshi-phone' },
				strings.phoneLabel || 'Mobile Money Phone Number',
				createElement( 'span', { className: 'required', 'aria-hidden': 'true' }, ' *' )
			),
			createElement(
				'span',
				{ className: 'fapshi-phone-input-wrap' },
				createElement( 'input', {
					id:           'fapshi-phone',
					type:         'tel',
					value:        phone,
					onChange:     function ( e ) { setPhone( e.target.value ); },
					placeholder:  strings.phonePlaceholder || 'e.g. 677 12 34 56',
					autoComplete: 'tel',
					className:    'fapshi-phone-input' + ( logoSrc ? ' fapshi-has-logo' : '' ),
				} ),
				logoSrc
					? createElement( 'img', {
						key:           operator,
						src:           logoSrc,
						alt:           logoAlt,
						className:     'fapshi-operator-logo fapshi-operator-logo--visible',
						'aria-hidden': 'true',
					} )
					: null
			),
			createElement(
				'span',
				{ className: 'fapshi-phone-desc' },
				strings.phoneDesc || 'Enter the phone number registered with MTN Mobile Money or Orange Money.'
			)
		);
	}

	registerPaymentMethod( {
		name:           'fapshi',
		label:          createElement( Label ),
		ariaLabel:      title,
		content:        createElement( Content ),
		edit:           createElement( Content ),
		canMakePayment: function () { return true; },
		supports:       { features: settings.supports || [ 'products' ] },
	} );
}() );
