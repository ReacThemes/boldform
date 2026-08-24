<?php
/**
 * Stripe payment gateway.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles Stripe Payment Intents integration (no Composer SDK — pure REST).
 *
 * Flow — the browser tokenises, the server charges:
 *  1. On form load the Payment Element mounts in deferred mode. No PaymentIntent
 *     is created, so a page view costs nothing and leaves nothing behind.
 *  2. On submit, JS calls stripe.createPaymentMethod() and writes the resulting
 *     pm_xxx into a hidden field. This moves no money.
 *  3. The form submits normally. Core validates it and saves the entry as pending.
 *  4. process_payment() creates and confirms the PaymentIntent server-side, for
 *     an amount calculated from the saved entry.
 *  5. If the bank demands 3-D Secure, the client secret goes back to the browser,
 *     which runs the challenge and reports the intent to the confirm endpoint;
 *     verify_intent() re-reads it from Stripe before the entry is marked paid.
 *
 * The ordering is the point. Nothing the browser does can take money, and nothing
 * that takes money happens before there is an entry to attach it to.
 */
class BoldForm_Ext_Gateway_Stripe implements BoldForm_Ext_Payment_Gateway_Interface {

	/** Stripe API base URL. */
	const API_BASE = 'https://api.stripe.com/v1';

	/**
	 * {@inheritdoc}
	 */
	public function get_id(): string {
		return 'stripe';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label(): string {
		return __( 'Stripe', 'boldform' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_description(): string {
		return __( 'Pay securely with card', 'boldform' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_icon(): string {
		return 'dashicons-bank';
	}

	/**
	 * {@inheritdoc}
	 *
	 * The card is collected in the page and charged server-side during the
	 * submission, so the customer never leaves.
	 */
	public function requires_redirect(): bool {
		return false;
	}

	/**
	 * {@inheritdoc}
	 *
	 * The PaymentMethod ID, not an intent ID: what the browser posts is proof that
	 * a card was collected, not proof that it was charged. Charging is this
	 * gateway's job, and happens after the submission has been validated and saved.
	 */
	public function get_approval_token_key(): string {
		return 'boldform_stripe_pm_id';
	}

	/**
	 * {@inheritdoc}
	 */
	public function enqueue_assets(): void {
		wp_enqueue_script( 'boldform-stripe-js' );
		wp_enqueue_script( 'boldform-stripe-handler' );
	}

	/**
	 * {@inheritdoc}
	 *
	 * Just the mount point. The Payment Element is created lazily by the adapter
	 * when Stripe is the selected method, so nothing is fetched from Stripe for a
	 * customer who ends up paying another way.
	 */
	public function render_checkout_html( int $form_id, string $instance_id = '' ): string {
		$instance_id = '' !== $instance_id ? $instance_id : (string) $form_id;

		return '<div id="boldform-stripe-elements-' . esc_attr( $instance_id ) . '" class="bfp-stripe-elements"></div>';
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_configured( array $global_settings ): bool {
		$mode = $this->get_mode( $global_settings );

		if ( 'live' === $mode ) {
			return ! empty( $global_settings['stripe_pk_live'] ) && ! empty( $global_settings['stripe_sk_live'] );
		}

		return ! empty( $global_settings['stripe_pk_test'] ) && ! empty( $global_settings['stripe_sk_test'] );
	}

	/**
	 * {@inheritdoc}
	 *
	 * Charges the card the browser tokenised, server-side.
	 *
	 * The browser's only job is to turn card details into a PaymentMethod ID — an
	 * operation that moves no money. Everything that does move money happens here,
	 * after the entry has been validated and saved, priced from that saved entry.
	 * A customer who closes the tab mid-submission therefore cannot be charged, and
	 * a charge that succeeds always has an entry behind it.
	 *
	 * Two ways in:
	 *  - boldform_stripe_pm_id — the normal path. Create and confirm the intent.
	 *  - boldform_stripe_intent_id — the customer completed a 3-D Secure challenge
	 *    for an intent this method created a moment ago. Verify it; never re-charge.
	 */
	public function process_payment(
		int $form_id,
		int $entry_id,
		array $entry_data,
		array $payment_field,
		array $form_settings,
		array $global_settings,
		array $request,
		float $expected_amount = 0.0
	): array {
		$intent_id = isset( $request['boldform_stripe_intent_id'] )
			? sanitize_text_field( wp_unslash( $request['boldform_stripe_intent_id'] ) )
			: '';

		if ( '' !== $intent_id ) {
			return $this->verify_intent( $intent_id, $form_id, $global_settings, $expected_amount );
		}

		$payment_method_id = isset( $request['boldform_stripe_pm_id'] )
			? sanitize_text_field( wp_unslash( $request['boldform_stripe_pm_id'] ) )
			: '';

		if ( '' === $payment_method_id ) {
			return array(
				'success'        => false,
				'transaction_id' => '',
				'message'        => __( 'Card details are missing. Please re-enter your card and try again.', 'boldform' ),
			);
		}

		if ( $expected_amount <= 0 ) {
			return array(
				'success'        => false,
				'transaction_id' => '',
				'message'        => __( 'Order total must be greater than zero.', 'boldform' ),
			);
		}

		$currency = strtolower( (string) ( $global_settings['currency'] ?? 'USD' ) );

		$description = __( 'Form Payment', 'boldform' );
		if ( ! empty( $payment_field['label'] ) ) {
			$description = (string) $payment_field['label'];
		}

		$intent = $this->create_charge(
			$payment_method_id,
			BoldForm_Ext_Payment_Calculator::to_minor_units( $expected_amount, $currency ),
			$currency,
			$description,
			$global_settings,
			array(
				'bf_form_id'  => $form_id,
				'bf_entry_id' => $entry_id,
			)
		);

		if ( is_wp_error( $intent ) ) {
			return array(
				'success'        => false,
				'transaction_id' => '',
				'message'        => $intent->get_error_message(),
			);
		}

		$status    = isset( $intent['status'] ) ? (string) $intent['status'] : '';
		$new_id    = isset( $intent['id'] ) ? (string) $intent['id'] : '';

		if ( 'succeeded' === $status ) {
			return array(
				'success'        => true,
				'transaction_id' => $new_id,
				'message'        => '',
			);
		}

		// 3-D Secure. The bank wants the cardholder to prove who they are before
		// the charge completes. No money has moved; the browser runs the challenge
		// and comes back through the intent-ID branch above. Reported separately
		// from a failure so the caller does not mark the entry failed for it.
		if ( 'requires_action' === $status ) {
			return array(
				'success'         => false,
				'requires_action' => true,
				'client_secret'   => (string) ( $intent['client_secret'] ?? '' ),
				'transaction_id'  => $new_id,
				'message'         => '',
			);
		}

		return array(
			'success'        => false,
			'transaction_id' => $new_id,
			/* translators: %s: Stripe intent status */
			'message'        => sprintf( __( 'Stripe payment not completed (status: %s).', 'boldform' ), $status ),
		);
	}

	/**
	 * Confirms that an intent this gateway created has actually been paid.
	 *
	 * Reached only after a 3-D Secure challenge: the browser reports which intent
	 * it completed, and this re-reads it from Stripe rather than believing the
	 * report. Every check the charge path gets implicitly — right form, right
	 * amount, really succeeded — is applied here explicitly.
	 *
	 * @param string               $intent_id       Stripe PaymentIntent ID.
	 * @param int                  $form_id         Form the payment belongs to.
	 * @param array<string, mixed> $global_settings Global payment settings.
	 * @param float                $expected_amount Server-authoritative total, major units.
	 * @return array{ success: bool, transaction_id: string, message: string }
	 */
	private function verify_intent( string $intent_id, int $form_id, array $global_settings, float $expected_amount ): array {
		$intent = $this->retrieve_intent( $intent_id, $global_settings );

		if ( is_wp_error( $intent ) ) {
			return array(
				'success'        => false,
				'transaction_id' => $intent_id,
				'message'        => $intent->get_error_message(),
			);
		}

		$status = isset( $intent['status'] ) ? (string) $intent['status'] : '';

		if ( 'succeeded' !== $status ) {
			return array(
				'success'        => false,
				'transaction_id' => $intent_id,
				/* translators: %s: Stripe intent status */
				'message'        => sprintf( __( 'Stripe payment not completed (status: %s).', 'boldform' ), $status ),
			);
		}

		// Bind the intent to this form. create_charge() stamps metadata[bf_form_id]
		// on every intent it makes; one that is missing the binding, or belongs to a
		// different form, must be rejected so a paid intent cannot be replayed
		// against another (e.g. cheaper) form.
		$intent_form_id = isset( $intent['metadata']['bf_form_id'] ) ? (int) $intent['metadata']['bf_form_id'] : 0;

		if ( $intent_form_id !== $form_id ) {
			return array(
				'success'        => false,
				'transaction_id' => $intent_id,
				'message'        => __( 'This payment could not be matched to the submitted form. Please try again.', 'boldform' ),
			);
		}

		// A payment is required: reject zero/negative totals outright so a $0 order
		// can never be marked paid (the amount reconciliation below would otherwise
		// be skipped for a zero expected total).
		if ( $expected_amount <= 0 ) {
			return array(
				'success'        => false,
				'transaction_id' => $intent_id,
				'message'        => __( 'Order total must be greater than zero.', 'boldform' ),
			);
		}

		// Reconcile the actually-charged amount against the server-authoritative
		// total. Belt and braces: this gateway set the amount itself when it created
		// the intent, so a mismatch here means the intent is not the one we made.
		$currency       = isset( $global_settings['currency'] ) ? (string) $global_settings['currency'] : 'USD';
		$expected_units = BoldForm_Ext_Payment_Calculator::to_minor_units( $expected_amount, $currency );
		$charged_units  = isset( $intent['amount'] ) ? (int) $intent['amount'] : 0;

		if ( $charged_units !== $expected_units ) {
			return array(
				'success'        => false,
				'transaction_id' => $intent_id,
				'message'        => __( 'Payment amount does not match the order total. Please contact support.', 'boldform' ),
			);
		}

		return array(
			'success'        => true,
			'transaction_id' => $intent_id,
			'message'        => '',
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function register_assets( array $global_settings ): void {
		wp_register_script(
			'boldform-stripe-js',
			'https://js.stripe.com/v3/',
			array(),
			null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- external, versioned by Stripe
			true
		);

		wp_register_script(
			'boldform-stripe-handler',
			BOLDFORM_EXT_URL . 'modules/payments/assets/stripe-handler.js',
			array( 'jquery', 'boldform-stripe-js', 'boldform-payment-controller' ),
			BOLDFORM_EXT_VERSION,
			true
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_frontend_data(
		int $form_id,
		array $payment_field,
		array $form_settings,
		array $global_settings
	): array {
		$currency = isset( $global_settings['currency'] ) ? strtolower( (string) $global_settings['currency'] ) : 'usd';

		return array(
			'gateway'        => 'stripe',
			'formId'         => $form_id,
			'publishableKey' => $this->get_publishable_key( $global_settings ),
			// The Payment Element mounts in deferred mode, which needs an amount up
			// front purely to decide which methods to offer and what the wallet
			// sheets display. It is not what gets charged — the server prices the
			// order from the saved entry — and the calculator keeps it in step as
			// the customer changes their selections.
			'amount'         => isset( $payment_field['amount'] ) ? number_format( (float) $payment_field['amount'], 2, '.', '' ) : '0.00',
			'currency'       => $currency,
			'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
			'nonce'          => wp_create_nonce( 'boldform_payment_' . $form_id ),
			// Only ever used to finish a 3-D Secure challenge. There is no
			// create-intent call any more: the element mounts without one.
			'confirmAction'  => 'boldform_confirm_payment',
			'tokenField'     => $this->get_approval_token_key(),
			'errorText'      => __( 'Payment failed. Please try again.', 'boldform' ),
			'blockedText'    => __( 'Could not load the secure card field. Please disable any ad or script blockers, then reload the page.', 'boldform' ),
		);
	}

	/**
	 * Creates a PaymentIntent and charges it in the same request.
	 *
	 * The only method in this plugin that moves money. Everything the browser did
	 * beforehand — mounting the element, tokenising the card — is reversible and
	 * free; this is not, which is why it runs server-side, after validation, from
	 * an amount the browser never supplied.
	 *
	 * @param string                $payment_method_id Stripe PaymentMethod ID (pm_xxx) from the browser.
	 * @param int                   $amount_cents      Amount in the smallest currency unit.
	 * @param string                $currency          ISO 4217 currency code (lowercase).
	 * @param string                $description       Description for the payment.
	 * @param array<string, mixed>  $global_settings   Global payment settings.
	 * @param array<string, scalar> $metadata          Metadata stored on the intent (bf_form_id / bf_entry_id) so the charge is traceable and cannot be replayed against another form.
	 * @return array<string, mixed>|WP_Error
	 */
	public function create_charge( string $payment_method_id, int $amount_cents, string $currency, string $description, array $global_settings, array $metadata = array() ) {
		$body = array(
			'amount'         => $amount_cents,
			'currency'       => strtolower( $currency ),
			'description'    => $description,
			'payment_method' => $payment_method_id,
			// Create and charge in one call. The card was tokenised in the browser,
			// which moved no money; this is the only request that does.
			'confirm'        => 'true',
			// The customer is on the page waiting, and the entry is only finished
			// when this returns. A payment method that would navigate away to a bank
			// or wallet cannot complete inside that window, so refuse them here
			// rather than stranding a submission on a redirect nobody handles.
			'automatic_payment_methods' => array(
				'enabled'         => 'true',
				'allow_redirects' => 'never',
			),
		);

		foreach ( $metadata as $meta_key => $meta_value ) {
			$body[ 'metadata[' . $meta_key . ']' ] = (string) $meta_value;
		}

		return $this->api_request( 'POST', '/payment_intents', $body, $global_settings );
	}

	/**
	 * Retrieves a PaymentIntent by ID.
	 *
	 * @param string               $intent_id       Stripe PaymentIntent ID (pi_xxx).
	 * @param array<string, mixed> $global_settings Global payment settings.
	 * @return array<string, mixed>|WP_Error
	 */
	public function retrieve_intent( string $intent_id, array $global_settings ) {
		return $this->api_request( 'GET', '/payment_intents/' . rawurlencode( $intent_id ), array(), $global_settings );
	}

	/**
	 * Returns the publishable key for the active mode.
	 *
	 * @param array<string, mixed> $global_settings Global payment settings.
	 * @return string
	 */
	public function get_publishable_key( array $global_settings ): string {
		if ( 'live' === $this->get_mode( $global_settings ) ) {
			return isset( $global_settings['stripe_pk_live'] ) ? (string) $global_settings['stripe_pk_live'] : '';
		}

		return isset( $global_settings['stripe_pk_test'] ) ? (string) $global_settings['stripe_pk_test'] : '';
	}

	/**
	 * Returns the active mode ('live' or 'test').
	 *
	 * @param array<string, mixed> $global_settings Global payment settings.
	 * @return string
	 */
	private function get_mode( array $global_settings ): string {
		return isset( $global_settings['payment_mode'] ) && 'live' === $global_settings['payment_mode'] ? 'live' : 'test';
	}

	/**
	 * Returns the secret key for the active mode.
	 *
	 * @param array<string, mixed> $global_settings Global payment settings.
	 * @return string
	 */
	private function get_secret_key( array $global_settings ): string {
		if ( 'live' === $this->get_mode( $global_settings ) ) {
			return isset( $global_settings['stripe_sk_live'] ) ? (string) $global_settings['stripe_sk_live'] : '';
		}

		return isset( $global_settings['stripe_sk_test'] ) ? (string) $global_settings['stripe_sk_test'] : '';
	}

	/**
	 * Makes an authenticated request to the Stripe API.
	 *
	 * @param string               $method          HTTP method (GET, POST).
	 * @param string               $endpoint        Endpoint path (e.g. '/payment_intents').
	 * @param array<string, mixed> $body            Request body.
	 * @param array<string, mixed> $global_settings Global payment settings.
	 * @return array<string, mixed>|WP_Error
	 */
	private function api_request( string $method, string $endpoint, array $body, array $global_settings ) {
		$secret_key = $this->get_secret_key( $global_settings );

		if ( empty( $secret_key ) ) {
			return new WP_Error( 'stripe_no_key', __( 'Stripe secret key not configured.', 'boldform' ) );
		}

		$args = array(
			'timeout' => 20,
			'method'  => $method,
			'headers' => array(
				'Authorization' => 'Bearer ' . $secret_key,
				'Content-Type'  => 'application/x-www-form-urlencoded',
			),
		);

		if ( ! empty( $body ) ) {
			// Stripe API uses form-encoded bodies, not JSON.
			$args['body'] = $this->build_form_body( $body );
		}

		$response = wp_remote_request( self::API_BASE . $endpoint, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code  = (int) wp_remote_retrieve_response_code( $response );
		$decoded_body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $status_code < 200 || $status_code >= 300 ) {
			$error_message = isset( $decoded_body['error']['message'] )
				? (string) $decoded_body['error']['message']
				: __( 'Stripe API error.', 'boldform' );

			return new WP_Error( 'stripe_api_error', $error_message, array( 'status' => $status_code ) );
		}

		return is_array( $decoded_body ) ? $decoded_body : array();
	}

	/**
	 * Recursively builds a form-encoded body string from an array.
	 *
	 * Stripe uses form encoding, e.g. automatic_payment_methods[enabled]=true.
	 *
	 * @param array<string, mixed> $data   Data to encode.
	 * @param string               $prefix Prefix for nested keys.
	 * @return string
	 */
	private function build_form_body( array $data, string $prefix = '' ): string {
		$parts = array();

		foreach ( $data as $key => $value ) {
			$full_key = $prefix ? $prefix . '[' . $key . ']' : (string) $key;

			if ( is_array( $value ) ) {
				$parts[] = $this->build_form_body( $value, $full_key );
			} else {
				// Stripe's form-encoded API expects the literal strings "true"/"false"
				// for booleans; a bare (string) cast yields "1"/"" which Stripe rejects
				// with "Invalid boolean" (e.g. automatic_payment_methods[enabled]).
				if ( is_bool( $value ) ) {
					$value = $value ? 'true' : 'false';
				}
				$parts[] = rawurlencode( $full_key ) . '=' . rawurlencode( (string) $value );
			}
		}

		return implode( '&', $parts );
	}
}
