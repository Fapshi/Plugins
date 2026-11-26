<?php

namespace Fapshi\WooCommerce\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Handles all HTTP communication with the Fapshi API.
 * The gateway class must never build a request by hand — delegate here.
 */
class FapshiClient {

	private string $apiUser;
	private string $apiKey;
	private string $baseUrl;

	// Timeout constants (seconds).
	private const TIMEOUT_PAYMENT = 30;
	private const TIMEOUT_STATUS  = 10;

	public function __construct( string $apiUser, string $apiKey, bool $sandbox ) {
		$this->apiUser = $apiUser;
		$this->apiKey  = $apiKey;
		$this->baseUrl = $sandbox
			? 'https://sandbox.fapshi.com'
			: 'https://live.fapshi.com';
	}

	/**
	 * POST /direct-pay
	 *
	 * @param array{amount:int, phone:string, externalId:string, name:string, email:string, message:string} $data
	 * @return array{transId:string}
	 * @throws FapshiException
	 */
	public function directPay( array $data ): array {
		return $this->request( 'POST', '/direct-pay', $data, self::TIMEOUT_PAYMENT );
	}

	/**
	 * POST /initiate-pay
	 *
	 * @param array{amount:int, redirectUrl:string, externalId:string, email:string, message:string} $data
	 * @return array{link:string, transId:string}
	 * @throws FapshiException
	 */
	public function initiatePay( array $data ): array {
		return $this->request( 'POST', '/initiate-pay', $data, self::TIMEOUT_PAYMENT );
	}

	/**
	 * GET /payment-status/{transId}
	 *
	 * @return array{status:string, externalId:string, amount:int, medium:string}
	 * @throws FapshiException
	 */
	public function paymentStatus( string $transId ): array {
		return $this->request( 'GET', '/payment-status/' . rawurlencode( $transId ) );
	}

	/**
	 * GET /balance — used only to test credentials.
	 *
	 * @return array<string, mixed>
	 * @throws FapshiException
	 */
	public function balance(): array {
		return $this->request( 'GET', '/balance' );
	}

	/**
	 * Execute an HTTP request and parse the JSON response.
	 * Turns non-2xx into FapshiException. Never logs the apikey.
	 * SSL certificates are always verified (WordPress default).
	 *
	 * @param string               $method  HTTP verb (GET or POST).
	 * @param string               $path    API path, e.g. '/direct-pay'.
	 * @param array<string, mixed> $body    Request body for POST requests.
	 * @param int                  $timeout Request timeout in seconds.
	 * @return array<string, mixed>
	 * @throws FapshiException On non-2xx response or network error.
	 */
	private function request( string $method, string $path, array $body = array(), int $timeout = self::TIMEOUT_STATUS ): array {
		$url = $this->baseUrl . $path;

		// Belt-and-suspenders: never transmit credentials over plain HTTP.
		if ( 0 !== strpos( $url, 'https://' ) ) {
			throw new FapshiException( 'Fapshi API endpoint must use HTTPS.', 0 );
		}

		$args = array(
			'headers' => $this->headers(),
			'timeout' => $timeout,
		);

		if ( 'POST' === strtoupper( $method ) ) {
			$args['body'] = wp_json_encode( $body );
			$response     = wp_remote_post( $url, $args );
		} else {
			$response = wp_remote_get( $url, $args );
		}

		if ( is_wp_error( $response ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception message, not HTML output.
			throw new FapshiException( $response->get_error_message(), 0 );
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$raw_body  = wp_remote_retrieve_body( $response );
		$parsed    = json_decode( $raw_body, true );

		if ( $http_code < 200 || $http_code >= 300 ) {
			$message = is_array( $parsed ) && isset( $parsed['message'] )
				? (string) $parsed['message']
				: 'HTTP ' . $http_code;
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception message, not HTML output.
			throw new FapshiException( $message, $http_code );
		}

		return is_array( $parsed ) ? $parsed : array();
	}

	private function headers(): array {
		return array(
			'apiuser'      => $this->apiUser,
			'apikey'       => $this->apiKey,
			'Content-Type' => 'application/json',
		);
	}
}
