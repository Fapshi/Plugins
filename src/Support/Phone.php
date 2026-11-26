<?php

namespace Fapshi\WooCommerce\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Normalises and validates Cameroonian mobile numbers.
 */
class Phone {

	/**
	 * Strip formatting, remove the +237/237/00237 country prefix, and validate.
	 *
	 * @param string $input Raw input from the customer.
	 * @return string|null 9-digit local number, or null if invalid.
	 */
	public static function normalise( string $input ): ?string {
		// Strip spaces, dashes, dots, parentheses.
		$cleaned = preg_replace( '/[\s\-.()\+]/', '', $input );

		// Strip leading country code variants.
		$cleaned = preg_replace( '/^(00237|237)/', '', $cleaned );

		// Must be 9 digits starting with a known Cameroonian mobile prefix (64, 65, 67, 68, 69).
		if ( ! preg_match( '/^6[45789]\d{7}$/', $cleaned ) ) {
			return null;
		}

		return $cleaned;
	}

	/**
	 * Detects the Cameroonian mobile network from a normalised 9-digit phone number.
	 * Ranges sourced from the Cameroonian telecoms authority (2025).
	 *
	 * @return string|null 'mtn', 'orange', or null when unknown.
	 */
	public static function detectOperator( string $phone ): ?string {
		$prefix = (int) substr( $phone, 0, 3 );
		if ( ( $prefix >= 650 && $prefix <= 654 ) ||
			( $prefix >= 670 && $prefix <= 679 ) ||
			( $prefix >= 680 && $prefix <= 684 ) ) {
			return 'mtn';
		}
		if ( ( $prefix >= 640 && $prefix <= 649 ) ||
			( $prefix >= 655 && $prefix <= 659 ) ||
			( $prefix >= 685 && $prefix <= 699 ) ) {
			return 'orange';
		}
		return null;
	}
}
