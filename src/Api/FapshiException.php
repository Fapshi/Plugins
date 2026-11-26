<?php

namespace Fapshi\WooCommerce\Api;

defined( 'ABSPATH' ) || exit;

use RuntimeException;

/**
 * Thrown when the Fapshi API returns a non-2xx response.
 */
class FapshiException extends RuntimeException {

	/** @var int HTTP status code returned by Fapshi */
	private int $httpCode;

	public function __construct( string $message, int $httpCode ) {
		parent::__construct( $message );
		$this->httpCode = $httpCode;
	}

	public function getHttpCode(): int {
		return $this->httpCode;
	}
}
