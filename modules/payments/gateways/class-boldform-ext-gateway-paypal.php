<?php
/**
 * PayPal payment gateway — redirect flow.
 *
 * Flow:
 *  1. On form submit → server creates a PayPal order and returns the
 *     PayPal checkout URL as redirectUrl in the AJAX response.
 *  2. frontend.js follows redirectUrl → user lands on PayPal hosted checkout.
 *  3. After approval, PayPal redirects to the return URL (wp-admin/admin-ajax.php?action=boldform_paypal_return).
 *  4. Return handler verifies the order, captures it, marks the entry paid,
 *     then redirects the browser to the thank-you / confirmation page.
 *  5. On cancel, PayPal redirects to the cancel URL (same handler, ?boldform_paypal_cancel=1).
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles PayPal Orders API v2 redirect integration.
 */
class BoldForm_Ext_Gateway_PayPal implements BoldForm_Ext_Payment_Gateway_Interface {

	/** PayPal live API base. */
	const API_LIVE = 'https://api-m.paypal.com';

	/** PayPal sandbox API base. */
	const API_SANDBOX = 'https://api-m.sandbox.paypal.com';

	/**
	 * {@inheritdoc}
	 */
	public function get_id(): string {
		return 'paypal';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label(): string {
		return __( 'PayPal', 'boldform' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_description(): string {
		return __( 'Pay with your PayPal account', 'boldform' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_icon(): string {
		return 'dashicons-money-alt';
	}

	/**
	 * {@inheritdoc}
	 *
	 * True because of the fallback, not the happy path. Smart Buttons approve
	 * in-context and ride back on the re-submit like an immediate gateway, but
	 * when the SDK cannot load the classic flow sends the buyer to PayPal and
	 * completes on their return — so the entry must be saved pending and its
	 * notifications deferred until capture.
	 */
	public function requires_redirect(): bool {
		return true;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_approval_token_key(): string {
		return 'boldform_paypal_order_id';
	}

	/**
	 * {@inheritdoc}
	 */
	public function enqueue_assets(): void {
		wp_enqueue_script( 'boldform-paypal-sdk' );
		wp_enqueue_script( 'boldform-paypal-buttons' );
	}

	/**
	 * {@inheritdoc}
	 *
	 * The buttons container plus the redirect fallback notice. If the SDK cannot
	 * load, the container stays empty and the notice remains, so clicking the
	 * form's own submit runs the classic redirect flow instead — the reason this
	 * gateway reports requires_redirect() as true.
	 */
	public function render_checkout_html( int $form_id, string $instance_id = '' ): string {
		$instance_id = '' !== $instance_id ? $instance_id : (string) $form_id;

		return '<div id="boldform-paypal-buttons-' . esc_attr( $instance_id ) . '" class="bfp-paypal-buttons"></div>'
			. '<div class="bfp-paypal-notice" data-bfp-paypal-fallback><p>'
			. esc_html__( 'After you submit, you\'ll be securely redirected to PayPal to complete your payment.', 'boldform' )
			. '</p></div>';
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_configured( array $global_settings ): bool {
		$mode = $this->get_mode( $global_settings );

		if ( 'live' === $mode ) {
			return ! empty( $global_settings['paypal_client_id_live'] ) && ! empty( $global_settings['paypal_secret_live'] );
		}

		return ! empty( $global_settings['paypal_client_id_test'] ) && ! empty( $global_settings['paypal_secret_test'] );
	}

	/**
	 * Creates a PayPal order and returns the checkout URL as redirectUrl.
	 *
	 * Called from process_payment_on_submission in class-boldform-ext-payments.php
	 * BEFORE the AJAX response is sent. The redirectUrl is passed back through
	 * the submission result array so frontend.js can redirect the browser.
	 *
	 * @param int                                 $form_id         Form ID.
	 * @param int                                 $entry_id        Saved entry ID.
	 * @param array<string, mixed>                $entry_data      Submitted entry data.
	 * @param array<string, mixed>                $payment_field   order_summary field definition.
	 * @param array<string, mixed>                $form_settings   Per-form settings.
	 * @param array<string, mixed>                $global_settings Global payment settings.
	 * @param array<string, mixed>                $request         Raw POST payload.
	 * @return array{success: bool, transaction_id: string, message: string, redirect_url?: string}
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
		// Smart Buttons path: the buyer already approved an order in the in-context
		// popup and the order ID rode back on the form re-submit. Capture it now —
		// this runs AFTER BoldForm's server-side validation (inside the immediate
		// gateway path), so an invalid submission never results in a charge.
		$approved_order_id = isset( $request['boldform_paypal_order_id'] )
			? sanitize_text_field( wp_unslash( $request['boldform_paypal_order_id'] ) )
			: '';

		if ( '' !== $approved_order_id ) {
			return $this->capture_approved_order( $approved_order_id, $global_settings, $expected_amount );
		}

		// Calculate the authoritative amount. PayPal's order is created server-side
		// from this total (so it cannot be tampered like Stripe's intent); the
		// $expected_amount is accepted for interface parity / fallback.
		$fields = $this->get_fields_from_form_id( $form_id );
		$amount = BoldForm_Ext_Payment_Calculator::calculate( $fields, $entry_data );
		if ( $amount <= 0 && $expected_amount > 0 ) {
			$amount = $expected_amount;
		}

		if ( $amount <= 0 ) {
			return array(
				'success'        => false,
				'transaction_id' => '',
				'message'        => __( 'Order total must be greater than zero.', 'boldform' ),
			);
		}

		$currency    = strtoupper( $global_settings['currency'] ?? 'USD' );
		$description = $payment_field['label'] ?? __( 'Form Payment', 'boldform' );

		// Build return / cancel URLs.
		$return_url = add_query_arg( array(
			'action'               => 'boldform_paypal_return',
			'boldform_form_id'     => $form_id,
			'boldform_entry_id'    => $entry_id,
			'boldform_paypal_nonce' => wp_create_nonce( 'boldform_paypal_return_' . $entry_id ),
		), admin_url( 'admin-ajax.php' ) );

		$cancel_url = add_query_arg( array(
			'action'               => 'boldform_paypal_cancel',
			'boldform_form_id'     => $form_id,
			'boldform_entry_id'    => $entry_id,
			'boldform_paypal_nonce' => wp_create_nonce( 'boldform_paypal_cancel_' . $entry_id ),
		), admin_url( 'admin-ajax.php' ) );

		// Create the PayPal order.
		$order = $this->create_order( $amount, $currency, $description, $global_settings, $return_url, $cancel_url );

		if ( is_wp_error( $order ) ) {
			return array(
				'success'        => false,
				'transaction_id' => '',
				'message'        => $order->get_error_message(),
			);
		}

		// Find the buyer-approval link. PayPal labels it 'approve' for the classic
		// application_context flow, but 'payer-action' when the order is created with
		// payment_source.paypal.experience_context (as here) — accept either so the
		// redirect does not silently fail depending on which rel PayPal returns.
		$approve_url = '';
		foreach ( $order['links'] ?? array() as $link ) {
			$rel = $link['rel'] ?? '';
			if ( 'approve' === $rel || 'payer-action' === $rel ) {
				$approve_url = $link['href'] ?? '';
				break;
			}
		}

		if ( empty( $approve_url ) ) {
			return array(
				'success'        => false,
				'transaction_id' => '',
				'message'        => __( 'Could not get PayPal approval URL. Please try again.', 'boldform' ),
			);
		}

		// Store the order ID against the entry so the return handler can capture it.
		update_option( 'boldform_paypal_pending_' . $entry_id, array(
			'order_id'  => $order['id'] ?? '',
			'form_id'   => $form_id,
			'entry_id'  => $entry_id,
			'amount'    => $amount,
			'currency'  => $currency,
			'expires'   => time() + 3600,
		), false );

		return array(
			'success'        => true,
			'transaction_id' => $order['id'] ?? '',
			'message'        => '',
			'redirect_url'   => $approve_url,
		);
	}

	/**
	 * Registers the PayPal JS SDK + Smart Buttons handler.
	 *
	 * The SDK's client-id determines its environment (a sandbox/test client-id
	 * loads the sandbox automatically), so no separate mode flag is needed. When
	 * PayPal isn't configured the scripts aren't registered and the render path
	 * falls back to the classic redirect flow.
	 *
	 * {@inheritdoc}
	 */
	public function register_assets( array $global_settings ): void {
		if ( ! $this->is_configured( $global_settings ) ) {
			return;
		}

		$sdk_url = add_query_arg(
			array(
				'client-id'  => $this->get_client_id( $global_settings ),
				'currency'   => strtoupper( $global_settings['currency'] ?? 'USD' ),
				'intent'     => 'capture',
				'components' => 'buttons',
			),
			'https://www.paypal.com/sdk/js'
		);

		wp_register_script(
			'boldform-paypal-sdk',
			$sdk_url,
			array(),
			null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- external, versioned by client-id/currency query args
			true
		);

		wp_register_script(
			'boldform-paypal-buttons',
			BOLDFORM_EXT_URL . 'modules/payments/assets/paypal-buttons.js',
			array( 'jquery', 'boldform-paypal-sdk', 'boldform-payment-controller' ),
			BOLDFORM_EXT_VERSION,
			true
		);
	}

	/**
	 * Data localized into the Smart Buttons handler.
	 *
	 * {@inheritdoc}
	 */
	public function get_frontend_data(
		int $form_id,
		array $payment_field,
		array $form_settings,
		array $global_settings
	): array {
		return array(
			'gateway'     => 'paypal',
			'formId'      => $form_id,
			'currency'    => strtoupper( $global_settings['currency'] ?? 'USD' ),
			'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
			'nonce'       => wp_create_nonce( 'boldform_payment_' . $form_id ),
			'createAction' => 'boldform_paypal_create_order',
			'orderField'  => 'boldform_paypal_order_id',
			'errorText'   => __( 'Payment failed. Please try again.', 'boldform' ),
			'invalidText' => __( 'Please complete the required fields before paying.', 'boldform' ),
			'requiredText' => __( 'This field is required.', 'boldform' ),
			'emailText'   => __( 'Please enter a valid email address.', 'boldform' ),
			'payWithButtonText' => __( 'Please use the PayPal button above to pay.', 'boldform' ),
		);
	}

	/**
	 * Handles the PayPal return redirect after user approval.
	 *
	 * Verifies nonce, captures the order, marks entry paid, redirects to
	 * the form's success page (or a generic confirmation page).
	 *
	 * @return void
	 */
	public function handle_return(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$entry_id = isset( $_GET['boldform_entry_id'] ) ? absint( $_GET['boldform_entry_id'] ) : 0;
		$form_id  = isset( $_GET['boldform_form_id'] ) ? absint( $_GET['boldform_form_id'] ) : 0;
		$nonce    = isset( $_GET['boldform_paypal_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['boldform_paypal_nonce'] ) ) : '';
		$token    = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : ''; // PayPal appends ?token=ORDER_ID.
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! $entry_id || ! wp_verify_nonce( $nonce, 'boldform_paypal_return_' . $entry_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'boldform' ) );
		}

		$pending = get_option( 'boldform_paypal_pending_' . $entry_id );

		if ( ! $pending || ( $pending['expires'] ?? 0 ) < time() ) {
			wp_die( esc_html__( 'Payment session expired. Please try again.', 'boldform' ) );
		}

		// Use the token (= order ID) from PayPal if available, fallback to stored order ID.
		$order_id = $token ?: ( $pending['order_id'] ?? '' );

		if ( empty( $order_id ) ) {
			wp_die( esc_html__( 'PayPal order ID not found.', 'boldform' ) );
		}

		$global = BoldForm_Ext_Payment_Settings::get();

		// Capture the order.
		$capture = $this->capture_order( $order_id, $global );

		if ( is_wp_error( $capture ) ) {
			wp_die( esc_html( $capture->get_error_message() ) );
		}

		$status = isset( $capture['status'] ) ? strtoupper( (string) $capture['status'] ) : '';

		if ( 'COMPLETED' !== $status ) {
			wp_die( esc_html(
				sprintf(
					/* translators: %s: PayPal status */
					__( 'Payment not completed (status: %s). Please contact support.', 'boldform' ),
					$status
				)
			) );
		}

		// Defence-in-depth: confirm the captured amount matches the order total we
		// created. (PayPal already enforces the value we set, but never assume.)
		$captured_value = isset( $capture['purchase_units'][0]['payments']['captures'][0]['amount']['value'] )
			? (string) $capture['purchase_units'][0]['payments']['captures'][0]['amount']['value']
			: '';
		$expected_value = number_format( (float) ( $pending['amount'] ?? 0 ), 2, '.', '' );

		if ( '' !== $captured_value && number_format( (float) $captured_value, 2, '.', '' ) !== $expected_value ) {
			wp_die( esc_html__( 'Captured payment amount did not match the order total. Please contact support.', 'boldform' ) );
		}

		// Mark the entry as paid and record the transaction directly.
		$this->record_transaction( $entry_id, $form_id, $order_id, $pending['amount'], $pending['currency'] );

		// Clean up pending record. Doing this BEFORE firing completion listeners
		// also closes the replay window (the nonce + pending option are single-use).
		delete_option( 'boldform_paypal_pending_' . $entry_id );

		/**
		 * Fires after a redirect-gateway payment is captured and the entry is
		 * marked paid. Extended modules use this to dispatch the webhooks and send the
		 * notification emails that were deferred while the payment was pending.
		 *
		 * @param int $entry_id Entry ID.
		 * @param int $form_id  Form ID.
		 */
		do_action( 'boldform_payment_completed', $entry_id, $form_id );

		// Determine where to redirect after payment.
		$redirect = $this->get_success_redirect( $form_id );
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handles the PayPal cancel redirect.
	 *
	 * @return void
	 */
	public function handle_cancel(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$form_id  = isset( $_GET['boldform_form_id'] ) ? absint( $_GET['boldform_form_id'] ) : 0;
		$entry_id = isset( $_GET['boldform_entry_id'] ) ? absint( $_GET['boldform_entry_id'] ) : 0;
		$nonce    = isset( $_GET['boldform_paypal_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['boldform_paypal_nonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		/*
		 * The action is registered for logged-out visitors, because the buyer
		 * coming back from PayPal usually is one. Unguarded, that made the entry
		 * id the only input needed to delete a pending record: walking sequential
		 * ids would clear every payment in flight, and each of those buyers would
		 * then be told the session had expired — a check that runs BEFORE capture,
		 * so the sale is simply lost. The nonce is bound to the entry, so one
		 * minted for the attacker's own submission unlocks nothing else.
		 *
		 * A failed check does not wp_die() the way the return handler does. That
		 * one guards money and must stop; this one only tidies up, and a buyer who
		 * lingered past the nonce lifetime should still land back on the site
		 * rather than on an error page. So it declines to delete and moves on —
		 * the record carries its own expiry and lapses by itself.
		 */
		$verified = $entry_id && wp_verify_nonce( $nonce, 'boldform_paypal_cancel_' . $entry_id );

		if ( $verified ) {
			delete_option( 'boldform_paypal_pending_' . $entry_id );
		}

		// Redirect back to the page the form was on, if we can find it. An
		// unverified caller does not get to pick the destination.
		$redirect = $verified ? $this->get_form_page_url( $form_id ) : '';
		wp_safe_redirect( $redirect ?: home_url( '/' ) );
		exit;
	}

	/**
	 * Creates a PayPal order via the Orders API v2.
	 *
	 * @param float                $amount          Amount in display units (e.g. 49.99).
	 * @param string               $currency        ISO 4217 currency code.
	 * @param string               $description     Item description.
	 * @param array<string, mixed> $global_settings Global payment settings.
	 * @param string               $return_url      URL PayPal redirects to after approval.
	 * @param string               $cancel_url      URL PayPal redirects to on cancel.
	 * @param bool                 $for_sdk         When true, build a bare order for the JS SDK
	 *                                              Smart Buttons (no redirect experience_context);
	 *                                              the SDK handles approval in an in-context popup.
	 * @return array<string, mixed>|WP_Error
	 */
	public function create_order( float $amount, string $currency, string $description, array $global_settings, string $return_url = '', string $cancel_url = '', bool $for_sdk = false ) {
		$body = array(
			'intent'         => 'CAPTURE',
			'purchase_units' => array(
				array(
					'amount'      => array(
						'currency_code' => strtoupper( $currency ),
						// Zero-decimal currencies (JPY, KRW, …) must be sent with no
						// decimal places, or PayPal rejects the order as malformed.
						'value'         => BoldForm_Ext_Payment_Calculator::is_zero_decimal_currency( $currency )
							? (string) (int) round( $amount )
							: number_format( $amount, 2, '.', '' ),
					),
					'description' => $description,
				),
			),
		);

		// Smart Buttons (JS SDK) create the approval flow client-side, so the order
		// must NOT carry a payment_source.paypal.experience_context — that forces the
		// hosted redirect (payer-action) flow and breaks the in-context popup. Only the
		// classic redirect fallback needs the return/cancel URLs.
		if ( ! $for_sdk ) {
			$experience_context = array(
				'payment_method_preference' => 'IMMEDIATE_PAYMENT_REQUIRED',
				'locale'                    => 'en-US',
				'landing_page'              => 'LOGIN',
				'user_action'               => 'PAY_NOW',
				'return_url'                => $return_url,
				'cancel_url'                => $cancel_url,
			);

			// PayPal requires brand_name to be 1-127 characters and rejects the whole
			// order with a bare "Request is not well-formed" when it is empty — which
			// is exactly what a site with a blank Site Title sends. Fall back to the
			// host, and omit the key entirely rather than ever send "".
			$brand_name = trim( (string) get_bloginfo( 'name' ) );

			if ( '' === $brand_name ) {
				$brand_name = (string) wp_parse_url( home_url(), PHP_URL_HOST );
			}

			if ( '' !== $brand_name ) {
				$experience_context['brand_name'] = mb_substr( $brand_name, 0, 127 );
			}

			$body['payment_source'] = array(
				'paypal' => array(
					'experience_context' => $experience_context,
				),
			);
		}

		return $this->api_request( 'POST', '/v2/checkout/orders', $body, $global_settings );
	}

	/**
	 * Captures a previously approved PayPal order.
	 *
	 * @param string               $order_id        PayPal order ID.
	 * @param array<string, mixed> $global_settings Global payment settings.
	 * @return array<string, mixed>|WP_Error
	 */
	public function capture_order( string $order_id, array $global_settings ) {
		return $this->api_request(
			'POST',
			'/v2/checkout/orders/' . rawurlencode( $order_id ) . '/capture',
			array(),
			$global_settings
		);
	}

	/**
	 * Captures an approved Smart Buttons order and returns an immediate-gateway
	 * result (mirrors Stripe's process_payment return shape).
	 *
	 * Verifies the capture COMPLETED and that the captured amount matches the
	 * server-authoritative expected total, so a mismatch is surfaced rather than
	 * silently accepted.
	 *
	 * @param string               $order_id        Approved PayPal order ID.
	 * @param array<string, mixed> $global_settings Global payment settings.
	 * @param float                $expected_amount Server-authoritative order total (major units).
	 * @return array{success: bool, transaction_id: string, message: string}
	 */
	private function capture_approved_order( string $order_id, array $global_settings, float $expected_amount ): array {
		// Reconcile the approved order's amount BEFORE capturing, so money never
		// moves for a total we would then reject (e.g. the cart changed between
		// approval and submit). Capture is a one-way money movement; PayPal then
		// guarantees the captured amount equals the order amount, so verifying the
		// order value here fully covers amount tampering without a capture-then-void.
		$order = $this->get_order( $order_id, $global_settings );

		if ( is_wp_error( $order ) ) {
			return array(
				'success'        => false,
				'transaction_id' => '',
				'message'        => $order->get_error_message(),
			);
		}

		$order_value = (float) ( $order['purchase_units'][0]['amount']['value'] ?? 0 );

		if ( $expected_amount > 0 && abs( $order_value - $expected_amount ) > 0.01 ) {
			// Do NOT capture — leave the order unclaimed (it expires), so no charge.
			return array(
				'success'        => false,
				'transaction_id' => '',
				'message'        => __( 'The payment amount did not match the order total, so you were not charged. Please try again.', 'boldform' ),
			);
		}

		// Amount agrees — capture now.
		$capture = $this->capture_order( $order_id, $global_settings );

		if ( is_wp_error( $capture ) ) {
			return array(
				'success'        => false,
				'transaction_id' => '',
				'message'        => $capture->get_error_message(),
			);
		}

		// Drill into the first capture record: purchase_units[0].payments.captures[0].
		$capture_record = $capture['purchase_units'][0]['payments']['captures'][0] ?? array();
		$capture_id     = (string) ( $capture_record['id'] ?? '' );
		$capture_status = (string) ( $capture_record['status'] ?? ( $capture['status'] ?? '' ) );

		if ( 'COMPLETED' !== strtoupper( $capture_status ) || '' === $capture_id ) {
			return array(
				'success'        => false,
				'transaction_id' => '',
				'message'        => __( 'PayPal did not confirm the payment. Please try again.', 'boldform' ),
			);
		}

		return array(
			'success'        => true,
			'transaction_id' => $capture_id,
			'message'        => '',
		);
	}

	/**
	 * Retrieves a PayPal order — used to verify the approved amount before capture.
	 *
	 * @param string               $order_id        PayPal order ID.
	 * @param array<string, mixed> $global_settings Global payment settings.
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_order( string $order_id, array $global_settings ) {
		return $this->api_request(
			'GET',
			'/v2/checkout/orders/' . rawurlencode( $order_id ),
			array(),
			$global_settings
		);
	}

	// ── Utilities ─────────────────────────────────────────────────────────────

	/**
	 * Determines where to redirect after a successful payment.
	 *
	 * Honours a form-level redirect URL if one is set; otherwise returns the buyer
	 * to the page the form is embedded on (tagged with ?boldform_payment=success so
	 * the front end can acknowledge the payment) rather than the site home, so the
	 * buyer lands back in context. Falls back to home only if that page cannot be
	 * located.
	 *
	 * @param int $form_id Form ID.
	 * @return string
	 */
	private function get_success_redirect( int $form_id ): string {
		global $wpdb;
		$table    = esc_sql( boldform()->get_forms_table_name() );
		$settings = $wpdb->get_var( $wpdb->prepare( "SELECT settings_json FROM `{$table}` WHERE id = %d", $form_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( $settings ) {
			$s = json_decode( (string) $settings, true );
			if ( ! empty( $s['redirect_url'] ) ) {
				return esc_url_raw( $s['redirect_url'] );
			}
		}

		$page = $this->get_form_page_url( $form_id );

		if ( '' !== $page ) {
			return add_query_arg( 'boldform_payment', 'success', $page );
		}

		return home_url( '/' );
	}

	/**
	 * Tries to find the URL of the page/post the form is embedded on.
	 *
	 * @param int $form_id Form ID.
	 * @return string Permalink of the embedding page, or '' if it cannot be found
	 *                (callers decide the fallback).
	 */
	private function get_form_page_url( int $form_id ): string {
		if ( ! $form_id ) {
			return '';
		}

		global $wpdb;
		$results = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND (post_content LIKE %s OR post_content LIKE %s)",
				'%[boldform id="' . $form_id . '"]%',
				'%[boldform id=' . $form_id . ']%'
			)
		);

		if ( ! empty( $results ) ) {
			return (string) get_permalink( $results[0]->ID );
		}

		return '';
	}

	/**
	 * Loads all fields for a form ID.
	 *
	 * @param int $form_id Form ID.
	 * @return array<int, array<string, mixed>>
	 */
	private function get_fields_from_form_id( int $form_id ): array {
		global $wpdb;
		$table = esc_sql( boldform()->get_forms_table_name() );
		$form  = $wpdb->get_row( $wpdb->prepare( "SELECT fields_json FROM `{$table}` WHERE id = %d AND status = 'publish'", $form_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $form ) {
			return array();
		}

		$decoded = json_decode( (string) $form->fields_json, true );
		if ( ! is_array( $decoded ) || empty( $decoded['rows'] ) ) {
			return array();
		}

		$fields = array();
		foreach ( $decoded['rows'] as $row ) {
			foreach ( $row['columns'] ?? array() as $col ) {
				foreach ( $col['fields'] ?? array() as $f ) {
					$fields[] = $f;
				}
			}
		}

		return $fields;
	}

	/**
	 * Records a payment transaction and marks the entry as paid.
	 *
	 * @param int    $entry_id       Entry ID.
	 * @param int    $form_id        Form ID.
	 * @param string $transaction_id Gateway transaction/order ID.
	 * @param float  $amount         Captured amount.
	 * @param string $currency       ISO 4217 currency code.
	 * @return void
	 */
	private function record_transaction( int $entry_id, int $form_id, string $transaction_id, float $amount, string $currency ): void {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->prefix . 'boldform_payment_transactions',
			array(
				'entry_id'       => $entry_id,
				'form_id'        => $form_id,
				'gateway'        => 'paypal',
				'amount'         => $amount,
				'currency'       => strtoupper( $currency ),
				'status'         => 'paid',
				'transaction_id' => $transaction_id,
			),
			array( '%d', '%d', '%s', '%f', '%s', '%s', '%s' )
		);

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			boldform()->get_entries_table_name(),
			array( 'payment_status' => 'paid' ),
			array( 'id' => $entry_id ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Returns the PayPal Client ID for the active mode.
	 *
	 * @param array<string, mixed> $global_settings Global payment settings.
	 * @return string
	 */
	public function get_client_id( array $global_settings ): string {
		if ( 'live' === $this->get_mode( $global_settings ) ) {
			return $global_settings['paypal_client_id_live'] ?? '';
		}

		return $global_settings['paypal_client_id_test'] ?? '';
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
	 * Returns the API base URL for the active mode.
	 *
	 * @param array<string, mixed> $global_settings Global payment settings.
	 * @return string
	 */
	private function get_api_base( array $global_settings ): string {
		return 'live' === $this->get_mode( $global_settings ) ? self::API_LIVE : self::API_SANDBOX;
	}

	/**
	 * Obtains a PayPal OAuth access token.
	 *
	 * @param array<string, mixed> $global_settings Global payment settings.
	 * @return string|WP_Error
	 */
	private function get_access_token( array $global_settings ) {
		$mode = $this->get_mode( $global_settings );

		if ( 'live' === $mode ) {
			$client_id = $global_settings['paypal_client_id_live'] ?? '';
			$secret    = $global_settings['paypal_secret_live'] ?? '';
		} else {
			$client_id = $global_settings['paypal_client_id_test'] ?? '';
			$secret    = $global_settings['paypal_secret_test'] ?? '';
		}

		if ( empty( $client_id ) || empty( $secret ) ) {
			return new WP_Error( 'paypal_no_credentials', __( 'PayPal credentials not configured.', 'boldform' ) );
		}

		$cache_key = 'boldform_paypal_token_' . md5( $client_id );
		$cached    = get_transient( $cache_key );

		if ( false !== $cached ) {
			return $cached;
		}

		$response = wp_remote_post(
			$this->get_api_base( $global_settings ) . '/v1/oauth2/token',
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( $client_id . ':' . $secret ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					'Content-Type'  => 'application/x-www-form-urlencoded',
				),
				'body'    => 'grant_type=client_credentials',
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( empty( $body['access_token'] ) ) {
			return new WP_Error( 'paypal_auth_failed', __( 'PayPal authentication failed.', 'boldform' ) );
		}

		$expires_in = isset( $body['expires_in'] ) ? (int) $body['expires_in'] - 60 : 3540;
		set_transient( $cache_key, $body['access_token'], $expires_in );

		return $body['access_token'];
	}

	/**
	 * Makes an authenticated request to the PayPal API.
	 *
	 * @param string               $method          HTTP method (GET, POST).
	 * @param string               $endpoint        API endpoint path.
	 * @param array<string, mixed> $body            Request body (for POST).
	 * @param array<string, mixed> $global_settings Global payment settings.
	 * @return array<string, mixed>|WP_Error
	 */
	private function api_request( string $method, string $endpoint, array $body, array $global_settings ) {
		$token = $this->get_access_token( $global_settings );

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$args = array(
			'timeout' => 20,
			'method'  => $method,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			),
		);

		if ( ! empty( $body ) ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( $this->get_api_base( $global_settings ) . $endpoint, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code  = (int) wp_remote_retrieve_response_code( $response );
		$decoded_body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $status_code < 200 || $status_code >= 300 ) {
			$error_message = isset( $decoded_body['message'] ) ? (string) $decoded_body['message'] : __( 'PayPal API error.', 'boldform' );

			// PayPal's top-level message is generic to the point of uselessness
			// ("Request is not well-formed, syntactically incorrect, or violates
			// schema"); the actionable part is in details[], which names the offending
			// field and the rule it broke. Discarding it left a 400 undiagnosable, so
			// append the first detail to the message.
			if ( isset( $decoded_body['details'][0] ) && is_array( $decoded_body['details'][0] ) ) {
				$detail = $decoded_body['details'][0];
				$field  = isset( $detail['field'] ) ? trim( (string) $detail['field'], '/' ) : '';
				$issue  = isset( $detail['description'] ) ? (string) $detail['description'] : (string) ( $detail['issue'] ?? '' );

				if ( '' !== $issue ) {
					$error_message .= $field
						/* translators: 1: API field path, 2: PayPal's description of the problem */
						? ' ' . sprintf( __( '(%1$s: %2$s)', 'boldform' ), $field, $issue )
						: ' (' . $issue . ')';
				}
			}

			return new WP_Error( 'paypal_api_error', $error_message, array( 'status' => $status_code ) );
		}

		return is_array( $decoded_body ) ? $decoded_body : array();
	}
}
