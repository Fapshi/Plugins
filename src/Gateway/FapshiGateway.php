<?php

namespace Fapshi\WooCommerce\Gateway;

defined( 'ABSPATH' ) || exit;

use Fapshi\WooCommerce\Api\FapshiClient;
use Fapshi\WooCommerce\Api\FapshiException;
use Fapshi\WooCommerce\Support\Phone;
use WC_Order;
use WC_Payment_Gateway;

/**
 * FapshiGateway — registers "Mobile Money (MTN / Orange)" as a WooCommerce payment gateway.
 *
 * Settings keep the option keys used by 1.0.x (go_live, live_api_user, …) so existing
 * stores keep their credentials after upgrading.
 */
class FapshiGateway extends WC_Payment_Gateway {

	public const ID                         = 'fapshi';
	public const OPT_DIRECT_PAY_UNAVAILABLE = 'fapshi_wc_direct_pay_unavailable';
	public const LOG_SOURCE                 = 'fapshi-payments-for-woocommerce';
	public const DIRECT_PAY_GUIDE           = 'https://www.fapshi.com/en/help-and-support/how-to-activate-direct-pay-for-your-fapshi-api';

	// Order meta keys.
	public const META_OPERATOR_HINT = '_fapshi_operator_hint';
	public const META_MEDIUM        = '_fapshi_medium';
	public const META_PAYMENT_MODE  = '_fapshi_payment_mode';
	public const META_TRANS_IDS     = '_fapshi_trans_ids';

	/** Seconds between webhook-triggered reconciles of the same order. */
	private const WEBHOOK_LOCK_TTL = 5;

	/** Fapshi's minimum collection amount, in XAF. */
	public const MIN_AMOUNT = 100;

	private ?FapshiClient $client = null;

	public function __construct() {
		$this->id                 = self::ID;
		$this->has_fields         = true;
		$this->method_title       = __( 'Fapshi (MTN MoMo & Orange Money)', 'fapshi-payments-for-woocommerce' );
		$this->method_description = __( 'Accept MTN Mobile Money and Orange Money payments in Cameroon with Fapshi.', 'fapshi-payments-for-woocommerce' );
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->enabled     = $this->get_option( 'enabled' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'          => array(
				'title'   => __( 'Enable/Disable', 'fapshi-payments-for-woocommerce' ),
				'label'   => __( 'Enable Fapshi payments', 'fapshi-payments-for-woocommerce' ),
				'type'    => 'checkbox',
				'default' => 'no',
			),
			'title'            => array(
				'title'       => __( 'Title', 'fapshi-payments-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'The payment method name customers see at checkout.', 'fapshi-payments-for-woocommerce' ),
				'default'     => __( 'Mobile Money (MTN / Orange)', 'fapshi-payments-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'      => array(
				'title'       => __( 'Description', 'fapshi-payments-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'The text customers see under the payment method at checkout.', 'fapshi-payments-for-woocommerce' ),
				'default'     => __( 'Pay with MTN Mobile Money or Orange Money.', 'fapshi-payments-for-woocommerce' ),
				'desc_tip'    => true,
				'css'         => 'max-width:400px;',
			),
			'payment_mode'     => array(
				'title'       => __( 'Payment Mode', 'fapshi-payments-for-woocommerce' ),
				'type'        => 'select',
				'class'       => 'wc-enhanced-select',
				'default'     => 'initiate',
				'options'     => array(
					'initiate' => __( 'Initiate Pay — redirect the customer to Fapshi\'s hosted page (default)', 'fapshi-payments-for-woocommerce' ),
					'direct'   => __( 'Direct Pay — push a USSD prompt to the customer\'s phone', 'fapshi-payments-for-woocommerce' ),
				),
				'description' => sprintf(
					/* translators: %s: URL of the Direct Pay activation guide */
					__( 'Direct Pay is disabled by default on live Fapshi accounts. <a href="%s" target="_blank" rel="noopener noreferrer">Activate it</a> before choosing Direct Pay in live mode, or the plugin will fall back to Initiate Pay.', 'fapshi-payments-for-woocommerce' ),
					esc_url( self::DIRECT_PAY_GUIDE )
				),
			),
			'go_live'          => array(
				'title'       => __( 'Mode', 'fapshi-payments-for-woocommerce' ),
				'label'       => __( 'Enable live mode', 'fapshi-payments-for-woocommerce' ),
				'type'        => 'checkbox',
				'description' => __( 'Leave unchecked to process payments through the Fapshi sandbox with your sandbox credentials.', 'fapshi-payments-for-woocommerce' ),
				'default'     => 'no',
			),
			'live_api_user'    => array(
				'title' => __( 'Live API User', 'fapshi-payments-for-woocommerce' ),
				'type'  => 'text',
			),
			'live_api_key'     => array(
				'title' => __( 'Live API Key', 'fapshi-payments-for-woocommerce' ),
				'type'  => 'fapshi_password',
			),
			'test_api_user'    => array(
				'title' => __( 'Sandbox API User', 'fapshi-payments-for-woocommerce' ),
				'type'  => 'text',
			),
			'test_api_key'     => array(
				'title' => __( 'Sandbox API Key', 'fapshi-payments-for-woocommerce' ),
				'type'  => 'fapshi_password',
			),
			'pending_timeout'  => array(
				'title'             => __( 'Payment Polling Timeout (minutes)', 'fapshi-payments-for-woocommerce' ),
				'type'              => 'number',
				'default'           => 3,
				'description'       => __( 'How long the order confirmation page waits for the customer to confirm (1–3 minutes). The Fapshi webhook and the background check will still update the order if confirmation arrives later.', 'fapshi-payments-for-woocommerce' ),
				'css'               => 'width:80px;',
				'custom_attributes' => array(
					'min' => 1,
					'max' => 3,
				),
			),
			'webhook'          => array(
				'title'             => __( 'Webhook URL', 'fapshi-payments-for-woocommerce' ),
				'type'              => 'fapshi_webhook_url',
				'sanitize_callback' => '__return_empty_string',
			),
			'webhook_secret'   => array(
				'title'       => __( 'Webhook Secret', 'fapshi-payments-for-woocommerce' ),
				'type'        => 'fapshi_password',
				'description' => __( 'Optional. If you set a webhook secret on your Fapshi dashboard, enter the same value here. Requests without the matching x-wh-secret header are rejected.', 'fapshi-payments-for-woocommerce' ),
			),
			'test_connection'  => array(
				'title'             => __( 'Test Connection', 'fapshi-payments-for-woocommerce' ),
				'type'              => 'fapshi_test_connection',
				'sanitize_callback' => '__return_empty_string',
			),
			'retry_direct_pay' => array(
				'title'             => __( 'Retry Direct Pay', 'fapshi-payments-for-woocommerce' ),
				'type'              => 'fapshi_retry_direct_pay',
				'sanitize_callback' => '__return_empty_string',
			),
		);
	}

	/** Prints the branded hero card above the standard settings table. */
	public function admin_options() {
		$logo_url = FAPSHI_WC_URL . 'assets/images/logo.svg';
		?>
		<div class="fapshi-hero">
			<div class="fapshi-hero__content">
				<h2 class="fapshi-hero__title"><?php esc_html_e( 'Accept Payments via Mobile Money', 'fapshi-payments-for-woocommerce' ); ?></h2>
				<p class="fapshi-hero__desc"><?php esc_html_e( 'Let customers in Cameroon pay with MTN MoMo or Orange Money. With Direct Pay they stay on your store, receive a USSD prompt and approve with their PIN.', 'fapshi-payments-for-woocommerce' ); ?></p>
				<ul class="fapshi-hero__features">
					<li><?php esc_html_e( 'Payments in XAF (CFA Franc)', 'fapshi-payments-for-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'MTN MoMo & Orange Money', 'fapshi-payments-for-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'Direct pay or initiate pay', 'fapshi-payments-for-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'Classic and block checkout', 'fapshi-payments-for-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'Webhook & cron reconciliation', 'fapshi-payments-for-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'Sandbox & live modes', 'fapshi-payments-for-woocommerce' ); ?></li>
				</ul>
			</div>
			<div class="fapshi-hero__logo">
				<img src="<?php echo esc_url( $logo_url ); ?>" alt="Fapshi" width="140" height="53" />
			</div>
		</div>
		<?php
		parent::admin_options();
	}

	/**
	 * Renders a password row that never echoes the saved value back into the page.
	 * validate_fapshi_password_field() keeps the saved value when the input is left blank.
	 *
	 * @param string               $key  Field key.
	 * @param array<string, mixed> $data Field definition.
	 */
	public function generate_fapshi_password_html( $key, $data ) {
		// get_description_html() reads desc_tip, which WooCommerce only defaults for its own field types.
		$data        = wp_parse_args(
			$data,
			array(
				'title'       => '',
				'description' => '',
				'desc_tip'    => false,
			)
		);
		$field_key   = $this->get_field_key( $key );
		$has_saved   = '' !== (string) $this->get_option( $key, '' );
		$placeholder = $has_saved ? __( 'Saved — enter a new value to change', 'fapshi-payments-for-woocommerce' ) : '';
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field_key ); ?>"><?php echo wp_kses_post( $data['title'] ); ?></label>
			</th>
			<td class="forminp">
				<input type="password"
					class="input-text regular-input"
					name="<?php echo esc_attr( $field_key ); ?>"
					id="<?php echo esc_attr( $field_key ); ?>"
					value=""
					placeholder="<?php echo esc_attr( $placeholder ); ?>"
					autocomplete="new-password"
				/>
				<?php echo $this->get_description_html( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by WooCommerce. ?>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	/**
	 * Keeps the saved secret when the field is submitted empty.
	 *
	 * @param string      $key   Field key.
	 * @param string|null $value Submitted value.
	 */
	public function validate_fapshi_password_field( $key, $value ) {
		$value = is_null( $value ) ? '' : trim( sanitize_text_field( wp_unslash( $value ) ) );
		return '' === $value ? (string) $this->get_option( $key, '' ) : $value;
	}

	/**
	 * Renders the read-only webhook URL row with a copy button.
	 *
	 * @param string               $key  Field key.
	 * @param array<string, mixed> $data Field definition.
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- required by WC_Settings_API.
	public function generate_fapshi_webhook_url_html( $key, $data ) {
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="fapshi-webhook-url"><?php echo wp_kses_post( $data['title'] ); ?></label>
			</th>
			<td class="forminp">
				<input type="text" id="fapshi-webhook-url" class="regular-input" value="<?php echo esc_attr( self::webhookUrl() ); ?>" readonly style="background:#f6f7f7;" />
				<button type="button" class="button button-secondary" id="fapshi-copy-webhook" style="margin-left:6px;">
					<?php esc_html_e( 'Copy', 'fapshi-payments-for-woocommerce' ); ?>
				</button>
				<p class="description"><?php esc_html_e( 'Paste this URL into your Fapshi dashboard as the webhook endpoint of your service.', 'fapshi-payments-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	/**
	 * Renders the Test Connection button row.
	 *
	 * @param string               $key  Field key.
	 * @param array<string, mixed> $data Field definition.
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- required by WC_Settings_API.
	public function generate_fapshi_test_connection_html( $key, $data ) {
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><label><?php echo wp_kses_post( $data['title'] ); ?></label></th>
			<td class="forminp">
				<button type="button" class="button button-secondary" id="fapshi-test-connection" data-nonce="<?php echo esc_attr( wp_create_nonce( 'fapshi_wc_test_connection' ) ); ?>">
					<?php esc_html_e( 'Test Connection', 'fapshi-payments-for-woocommerce' ); ?>
				</button>
				<span id="fapshi-test-result" style="margin-left:10px;vertical-align:middle;"></span>
				<p class="description"><?php esc_html_e( 'Checks the credentials for the mode selected above (live or sandbox). Unsaved changes are included.', 'fapshi-payments-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	/**
	 * Renders the Retry Direct Pay row — only when direct pay was detected as unavailable.
	 *
	 * @param string               $key  Field key.
	 * @param array<string, mixed> $data Field definition.
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- required by WC_Settings_API.
	public function generate_fapshi_retry_direct_pay_html( $key, $data ) {
		if ( ! self::isDirectPayUnavailable() ) {
			return '';
		}
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><label><?php echo wp_kses_post( $data['title'] ); ?></label></th>
			<td class="forminp">
				<button type="button" class="button button-secondary" id="fapshi-retry-direct-pay" data-nonce="<?php echo esc_attr( wp_create_nonce( 'fapshi_wc_retry_direct_pay' ) ); ?>">
					<?php esc_html_e( 'Retry Direct Pay', 'fapshi-payments-for-woocommerce' ); ?>
				</button>
				<span id="fapshi-retry-result" style="margin-left:10px;vertical-align:middle;"></span>
				<p class="description"><?php esc_html_e( 'Click after Fapshi has activated Direct Pay on your live account. Until then, payments use Initiate Pay.', 'fapshi-payments-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	// -------------------------------------------------------------------------
	// Typed getters
	// -------------------------------------------------------------------------

	public function isTestMode(): bool {
		return 'yes' !== $this->get_option( 'go_live', 'no' );
	}

	public function getApiUser(): string {
		return (string) $this->get_option( $this->isTestMode() ? 'test_api_user' : 'live_api_user', '' );
	}

	public function getApiKey(): string {
		return (string) $this->get_option( $this->isTestMode() ? 'test_api_key' : 'live_api_key', '' );
	}

	public function hasCredentials(): bool {
		return '' !== $this->getApiUser() && '' !== $this->getApiKey();
	}

	public function getPaymentMode(): string {
		return 'direct' === $this->get_option( 'payment_mode', 'initiate' ) ? 'direct' : 'initiate';
	}

	/** The mode actually used at checkout: direct falls back to initiate while direct pay is unavailable. */
	public function getEffectivePaymentMode(): string {
		if ( 'direct' === $this->getPaymentMode() && ! ( self::isDirectPayUnavailable() && ! $this->isTestMode() ) ) {
			return 'direct';
		}
		return 'initiate';
	}

	public function getPendingTimeout(): int {
		return min( 3, max( 1, (int) $this->get_option( 'pending_timeout', 3 ) ) );
	}

	public function getWebhookSecret(): string {
		return (string) $this->get_option( 'webhook_secret', '' );
	}

	public static function isDirectPayUnavailable(): bool {
		return (bool) get_option( self::OPT_DIRECT_PAY_UNAVAILABLE, false );
	}

	/** Same URL as 1.0.x, so webhooks already configured on the Fapshi dashboard keep working. */
	public static function webhookUrl(): string {
		return WC()->api_request_url( 'wc_fapshi_gateway' );
	}

	public static function isCurrencySupported(): bool {
		return 'XAF' === get_woocommerce_currency();
	}

	/** Lazily constructs the FapshiClient using the active credentials. */
	public function client(): FapshiClient {
		if ( null === $this->client ) {
			$this->client = new FapshiClient( $this->getApiUser(), $this->getApiKey(), $this->isTestMode() );
		}
		return $this->client;
	}

	// -------------------------------------------------------------------------
	// Checkout
	// -------------------------------------------------------------------------

	/** Only offered when the store currency is XAF and credentials exist for the current mode. */
	public function is_available() {
		return parent::is_available() && self::isCurrencySupported() && $this->hasCredentials();
	}

	public function get_icon() {
		$icon_html = sprintf(
			'<span class="fapshi-method-icons"><img src="%1$s" alt="%2$s" width="24" height="24" /><img src="%3$s" alt="%4$s" width="24" height="24" /></span>',
			esc_url( FAPSHI_WC_URL . 'assets/images/momo.png' ),
			esc_attr__( 'MTN MoMo', 'fapshi-payments-for-woocommerce' ),
			esc_url( FAPSHI_WC_URL . 'assets/images/om.png' ),
			esc_attr__( 'Orange Money', 'fapshi-payments-for-woocommerce' )
		);

		return apply_filters( 'woocommerce_gateway_icon', $icon_html, $this->id );
	}

	/**
	 * Classic checkout fields.
	 * Initiate pay: one-line redirect notice. Direct pay: phone number input.
	 */
	public function payment_fields() {
		if ( $this->description ) {
			echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );
		}

		if ( 'initiate' === $this->getEffectivePaymentMode() ) {
			echo '<p class="fapshi-redirect-notice">' . esc_html__( 'You will be redirected to Fapshi\'s secure page to complete your payment via Mobile Money.', 'fapshi-payments-for-woocommerce' ) . '</p>';
			return;
		}

		$default = WC()->customer ? (string) WC()->customer->get_billing_phone() : '';
		?>
		<fieldset id="wc-fapshi-form" class="fapshi-phone-field">
			<p class="form-row form-row-wide">
				<label for="fapshi-phone"><?php esc_html_e( 'Mobile Money Phone Number', 'fapshi-payments-for-woocommerce' ); ?> <span class="required" aria-hidden="true">*</span></label>
				<span class="fapshi-phone-input-wrap">
					<input type="tel"
						id="fapshi-phone"
						name="fapshi_phone"
						class="input-text"
						value="<?php echo esc_attr( $default ); ?>"
						placeholder="<?php esc_attr_e( 'e.g. 677 12 34 56', 'fapshi-payments-for-woocommerce' ); ?>"
						autocomplete="tel"
					/>
					<img class="fapshi-operator-logo" alt="" aria-hidden="true" />
				</span>
				<span class="fapshi-phone-desc"><?php esc_html_e( 'Enter the phone number registered with MTN Mobile Money or Orange Money.', 'fapshi-payments-for-woocommerce' ); ?></span>
			</p>
		</fieldset>
		<?php
	}

	/** Validates the phone number in direct-pay mode (classic and block checkout). */
	public function validate_fields() {
		if ( 'direct' !== $this->getEffectivePaymentMode() ) {
			return true;
		}
		if ( null === Phone::normalise( $this->getPostedPhone() ) ) {
			wc_add_notice( __( 'Enter a Cameroonian mobile number, e.g. 677 12 34 56.', 'fapshi-payments-for-woocommerce' ), 'error' );
			return false;
		}
		return true;
	}

	/**
	 * Entry point called by WooCommerce when the order is placed.
	 * The order stays pending until Fapshi confirms the payment.
	 *
	 * @param int $order_id Order ID.
	 * @return array{result:string, redirect?:string}
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return $this->failure( __( 'Order not found. Please try again.', 'fapshi-payments-for-woocommerce' ) );
		}

		if ( ! self::isCurrencySupported() ) {
			return $this->failure( __( 'Fapshi only accepts payments in XAF (CFA Franc).', 'fapshi-payments-for-woocommerce' ) );
		}

		if ( self::orderAmount( $order ) < self::MIN_AMOUNT ) {
			return $this->failure(
				sprintf(
					/* translators: %d: minimum amount in XAF */
					__( 'The minimum amount for Mobile Money payments is %d XAF.', 'fapshi-payments-for-woocommerce' ),
					self::MIN_AMOUNT
				)
			);
		}

		// A retry from the "Pay for order" page: put the order back to pending while we wait.
		if ( $order->has_status( 'failed' ) ) {
			$order->update_status( 'pending', __( 'Customer retried the payment.', 'fapshi-payments-for-woocommerce' ) );
		}

		if ( 'direct' === $this->getEffectivePaymentMode() ) {
			$result = $this->startDirectPay( $order );
			if ( null !== $result ) {
				return $result;
			}
			// null means direct pay is not activated on live — continue with initiate pay.
		}

		return $this->startInitiatePay( $order );
	}

	/**
	 * Initiate-pay branch: redirects the customer to Fapshi's hosted payment page.
	 *
	 * @return array{result:string, redirect?:string}
	 */
	private function startInitiatePay( WC_Order $order ): array {
		$data = array(
			'amount'      => self::orderAmount( $order ),
			'redirectUrl' => $this->get_return_url( $order ),
			'externalId'  => (string) $order->get_id(),
			'message'     => $this->buildMessage( $order ),
		);
		if ( $order->get_billing_email() ) {
			$data['email'] = $order->get_billing_email();
		}

		try {
			$result = $this->client()->initiatePay( $data );
		} catch ( FapshiException $e ) {
			$this->logError( 'Fapshi initiate-pay failed', $order, $e );
			return $this->failure( __( 'We were unable to start the payment. Please try again or contact support.', 'fapshi-payments-for-woocommerce' ) );
		}

		$trans_id = isset( $result['transId'] ) ? (string) $result['transId'] : '';
		$link     = isset( $result['link'] ) ? esc_url_raw( (string) $result['link'] ) : '';

		if ( '' === $trans_id || '' === $link ) {
			$this->logError( 'Fapshi initiate-pay returned no link or transId', $order );
			return $this->failure( __( 'We were unable to start the payment. Please try again or contact support.', 'fapshi-payments-for-woocommerce' ) );
		}

		$this->setTransactionId( $order, $trans_id );
		$order->update_meta_data( self::META_PAYMENT_MODE, 'initiate' );
		$order->add_order_note(
			sprintf(
				/* translators: %s: Fapshi transaction ID */
				__( 'Fapshi initiate-pay request sent. Awaiting payment. Transaction ID: %s', 'fapshi-payments-for-woocommerce' ),
				$trans_id
			)
		);
		$order->save();

		return array(
			'result'   => 'success',
			'redirect' => $link,
		);
	}

	/**
	 * Direct-pay branch: sends a USSD push to the customer's phone and sends them to the
	 * order confirmation page, which polls until the payment resolves.
	 *
	 * Returns null on a 403 in live mode (direct pay not activated): the caller falls back
	 * to initiate pay, and a flag keeps later orders on initiate pay until the merchant retries.
	 *
	 * @return array{result:string, redirect?:string}|null
	 */
	private function startDirectPay( WC_Order $order ): ?array {
		$phone = Phone::normalise( $this->getPostedPhone() );
		if ( null === $phone ) {
			return $this->failure( __( 'Enter a Cameroonian mobile number, e.g. 677 12 34 56.', 'fapshi-payments-for-woocommerce' ) );
		}

		$data = array(
			'amount'     => self::orderAmount( $order ),
			'phone'      => $phone,
			'externalId' => (string) $order->get_id(),
			'message'    => $this->buildMessage( $order ),
		);
		$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		if ( '' !== $name ) {
			$data['name'] = $name;
		}
		if ( $order->get_billing_email() ) {
			$data['email'] = $order->get_billing_email();
		}

		try {
			$result = $this->client()->directPay( $data );
		} catch ( FapshiException $e ) {
			if ( 403 === $e->getHttpCode() && ! $this->isTestMode() ) {
				update_option( self::OPT_DIRECT_PAY_UNAVAILABLE, '1' );
				$order->add_order_note( __( 'Fapshi: Direct Pay is not activated on the live account. Falling back to Initiate Pay.', 'fapshi-payments-for-woocommerce' ) );
				return null;
			}

			$this->logError( 'Fapshi direct-pay failed', $order, $e );
			$order->add_order_note(
				sprintf(
					/* translators: %s: Fapshi error message */
					__( 'Fapshi direct-pay failed: %s', 'fapshi-payments-for-woocommerce' ),
					sanitize_text_field( $e->getMessage() )
				)
			);
			return $this->failure( __( 'We were unable to start the payment. Please check your phone number and try again.', 'fapshi-payments-for-woocommerce' ) );
		}

		$trans_id = isset( $result['transId'] ) ? (string) $result['transId'] : '';
		if ( '' === $trans_id ) {
			$this->logError( 'Fapshi direct-pay returned no transId', $order );
			return $this->failure( __( 'We were unable to start the payment. Please try again or contact support.', 'fapshi-payments-for-woocommerce' ) );
		}

		$this->setTransactionId( $order, $trans_id );
		$order->update_meta_data( self::META_PAYMENT_MODE, 'direct' );
		// Stored so the confirmation page can show network-specific USSD instructions.
		$operator = Phone::detectOperator( $phone );
		if ( null !== $operator ) {
			$order->update_meta_data( self::META_OPERATOR_HINT, $operator );
		}
		$order->add_order_note(
			sprintf(
				/* translators: %s: Fapshi transaction ID */
				__( 'Fapshi direct-pay request sent. Awaiting confirmation on the customer\'s phone. Transaction ID: %s', 'fapshi-payments-for-woocommerce' ),
				$trans_id
			)
		);
		$order->save();

		// The extra keys let the checkout show the payment-pending overlay and poll the
		// status endpoint before redirecting (classic: AJAX response, blocks: paymentDetails).
		// Without JavaScript the customer lands on the order-received page, which polls too.
		return array(
			'result'          => 'success',
			'redirect'        => $this->get_return_url( $order ),
			'fapshi_order_id' => (string) $order->get_id(),
			'fapshi_key'      => $order->get_order_key(),
			'fapshi_operator' => (string) $operator,
		);
	}

	// -------------------------------------------------------------------------
	// Webhook
	// -------------------------------------------------------------------------

	/**
	 * Handles incoming Fapshi webhook notifications (?wc-api=wc_fapshi_gateway).
	 * Webhook body is untrusted — status is re-fetched from Fapshi via reconcile().
	 * The endpoint is public (the secret is optional), so the Fapshi API is only called
	 * for a transId this order was issued, and at most once per WEBHOOK_LOCK_TTL per order.
	 * Fapshi does not retry webhooks, so always respond 200 once the request is accepted.
	 */
	public function handleWebhook(): void {
		$secret = $this->getWebhookSecret();
		if ( '' !== $secret ) {
			$received = isset( $_SERVER['HTTP_X_WH_SECRET'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WH_SECRET'] ) ) : '';
			if ( ! hash_equals( $secret, $received ) ) {
				wp_send_json( array( 'error' => 'Invalid webhook secret' ), 401 );
			}
		}

		$data = json_decode( $this->getRawBody(), true );
		if ( ! is_array( $data ) ) {
			wp_send_json( array( 'error' => 'Invalid JSON body' ), 400 );
		}

		$trans_id    = isset( $data['transId'] ) ? sanitize_text_field( (string) $data['transId'] ) : '';
		$external_id = isset( $data['externalId'] ) ? absint( $data['externalId'] ) : 0;

		if ( '' !== $trans_id && $external_id > 0 ) {
			$order = wc_get_order( $external_id );
			if ( $order instanceof WC_Order
				&& self::ID === $order->get_payment_method()
				&& ! $order->is_paid()
				&& $this->isIssuedTransaction( $order, $trans_id )
				&& $this->acquireWebhookLock( $order )
			) {
				$this->reconcile( $order, $trans_id );
			}
		}

		wp_send_json( array(), 200 );
	}

	/**
	 * True if $trans_id was issued for this order by initiate-pay or direct-pay.
	 * Orders without a stored transaction ID (placed with 1.0.x) never match: 1.0.x marked
	 * them processing before payment, so the webhook already skips them as paid.
	 */
	private function isIssuedTransaction( WC_Order $order, string $trans_id ): bool {
		foreach ( $this->getIssuedTransactionIds( $order ) as $known ) {
			if ( hash_equals( $known, $trans_id ) ) {
				return true;
			}
		}
		return false;
	}

	/** @return string[] Every transaction ID issued for the order, including the current one. */
	private function getIssuedTransactionIds( WC_Order $order ): array {
		$ids     = (array) $order->get_meta( self::META_TRANS_IDS );
		$current = (string) $order->get_transaction_id();
		if ( '' !== $current ) {
			$ids[] = $current;
		}
		return array_values( array_unique( array_filter( array_map( 'strval', $ids ) ) ) );
	}

	/** Sets the order's current transaction ID and remembers it so a later webhook for it is accepted. */
	private function setTransactionId( WC_Order $order, string $trans_id ): void {
		$ids   = $this->getIssuedTransactionIds( $order );
		$ids[] = $trans_id;
		$order->update_meta_data( self::META_TRANS_IDS, array_values( array_unique( $ids ) ) );
		$order->set_transaction_id( $trans_id );
	}

	/** Rate-limits webhook-triggered reconciles per order. Returns false while locked. */
	private function acquireWebhookLock( WC_Order $order ): bool {
		$lock_key = 'fapshi_wc_webhook_lock_' . $order->get_id();
		if ( false !== get_transient( $lock_key ) ) {
			return false;
		}
		set_transient( $lock_key, 1, self::WEBHOOK_LOCK_TTL );
		return true;
	}

	// -------------------------------------------------------------------------
	// Status reconciliation (shared by return page, polling, webhook and cron)
	// -------------------------------------------------------------------------

	/**
	 * Fetches the current status of a transaction from Fapshi and updates the order.
	 * Idempotent: returns immediately if the order is already paid.
	 *
	 * @param WC_Order $order    The order.
	 * @param string   $trans_id Transaction to check. Defaults to the order's current transaction ID.
	 *                           A different (older) ID can still complete the order if it succeeded,
	 *                           but never fails it.
	 */
	public function reconcile( WC_Order $order, string $trans_id = '' ): void {
		if ( $order->is_paid() ) {
			return;
		}

		$current = (string) $order->get_transaction_id();
		if ( '' === $trans_id ) {
			$trans_id = $current;
		}
		if ( '' === $trans_id ) {
			return;
		}

		try {
			$result = $this->client()->paymentStatus( $trans_id );
		} catch ( FapshiException $e ) {
			$this->logError( 'Fapshi payment-status fetch failed', $order, $e, array( 'trans_id' => $trans_id ) );
			return;
		}

		// Guard: externalId and amount must match to prevent acting on a misrouted response.
		$returned_ext_id = (string) ( $result['externalId'] ?? '' );
		$returned_amount = (int) ( $result['amount'] ?? 0 );
		$expected_amount = self::orderAmount( $order );

		if ( $returned_ext_id !== (string) $order->get_id() ) {
			$this->logError( 'Fapshi externalId mismatch on reconcile', $order, null, array( 'returned_id' => $returned_ext_id ) );
			$order->add_order_note( __( 'Fapshi: order ID mismatch — order status not updated.', 'fapshi-payments-for-woocommerce' ) );
			return;
		}

		if ( $returned_amount !== $expected_amount ) {
			$this->logError(
				'Fapshi amount mismatch on reconcile',
				$order,
				null,
				array(
					'returned_amount' => $returned_amount,
					'expected_amount' => $expected_amount,
				)
			);
			$order->add_order_note( __( 'Fapshi: amount mismatch — order status not updated.', 'fapshi-payments-for-woocommerce' ) );
			return;
		}

		$fapshi_status = (string) ( $result['status'] ?? '' );
		$medium        = sanitize_text_field( (string) ( $result['medium'] ?? '' ) );

		switch ( $fapshi_status ) {
			case 'SUCCESSFUL':
				$order->update_meta_data( self::META_MEDIUM, $medium );
				$order->add_order_note(
					sprintf(
						/* translators: %1$s: operator, %2$s: Fapshi transaction ID */
						__( 'Payment confirmed via Fapshi. Operator: %1$s. Transaction: %2$s', 'fapshi-payments-for-woocommerce' ),
						$medium,
						$trans_id
					)
				);
				// Sets processing/completed, reduces stock and saves the order.
				$order->payment_complete( $trans_id );
				break;

			case 'FAILED':
			case 'EXPIRED':
				// Never fail an order because an older attempt expired while a newer one is pending.
				if ( $trans_id !== $current || ! $order->has_status( 'pending' ) ) {
					break;
				}
				$order->update_status(
					'failed',
					sprintf(
						/* translators: %1$s: Fapshi status (failed/expired), %2$s: transaction ID */
						__( 'Payment %1$s via Fapshi. Transaction: %2$s', 'fapshi-payments-for-woocommerce' ),
						strtolower( $fapshi_status ),
						$trans_id
					)
				);
				break;

			// CREATED or PENDING — no state change.
		}
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/** Fapshi takes whole XAF amounts. */
	public static function orderAmount( WC_Order $order ): int {
		return (int) round( (float) $order->get_total() );
	}

	private function getPostedPhone(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before calling the gateway.
		return isset( $_POST['fapshi_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['fapshi_phone'] ) ) : '';
	}

	/** Short payment reason shown to the customer on Fapshi. */
	private function buildMessage( WC_Order $order ): string {
		$message = sprintf(
			/* translators: 1: order number, 2: site name */
			__( 'Order #%1$s — %2$s', 'fapshi-payments-for-woocommerce' ),
			$order->get_order_number(),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
		);
		return mb_substr( $message, 0, 100 );
	}

	/** @return array{result:string} */
	private function failure( string $message ): array {
		wc_add_notice( $message, 'error' );
		return array( 'result' => 'failure' );
	}

	/**
	 * Returns the raw HTTP request body.
	 * Extracted as a protected method so tests can substitute a fixed payload.
	 */
	protected function getRawBody(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return (string) file_get_contents( 'php://input' );
	}

	/**
	 * Writes to WooCommerce → Status → Logs (source: fapshi-payments-for-woocommerce).
	 *
	 * @param array<string, mixed> $context
	 */
	private function logError( string $message, WC_Order $order, ?FapshiException $e = null, array $context = array() ): void {
		$context = array_merge(
			array(
				'source'   => self::LOG_SOURCE,
				'order_id' => $order->get_id(),
			),
			$e ? array(
				'http_code' => $e->getHttpCode(),
				'message'   => $e->getMessage(),
			) : array(),
			$context
		);
		wc_get_logger()->error( $message, $context );
	}
}
