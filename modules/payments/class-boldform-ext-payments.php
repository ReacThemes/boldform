<?php
/**
 * Payment integration module orchestrator.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates the payment gateways, field types, and form submission flow.
 *
 * Field type architecture:
 *  - product       : admin-defined options (label + price), user picks one (radio/select)
 *  - quantity      : user-entered number linked to a product field
 *  - custom_amount : user-entered amount (e.g. donation), admin sets min/max
 *  - order_summary : renders the breakdown table + gateway checkout UI
 */
class BoldForm_Ext_Payments implements BoldForm_Ext_Module_Interface {

	/**
	 * POST key carrying the customer's chosen gateway.
	 *
	 * Written by the payment UI and always re-validated server-side — the value
	 * is a claim from the browser, never an authorisation.
	 */
	const GATEWAY_REQUEST_KEY = 'boldform_payment_gateway';

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * Gateway registry — the authority on which gateways may take a payment.
	 *
	 * @var BoldForm_Ext_Payment_Gateway_Registry
	 */
	private $registry;

	/**
	 * Error message set when the submission must be rejected for a payment reason
	 * decided before the entry was saved (no gateway available, for instance).
	 *
	 * @var string
	 */
	private $payment_error = '';

	/**
	 * Whether this submission owes money, so the entry is saved as pending and its
	 * notifications and webhooks are held back until the charge goes through.
	 *
	 * True for every paid submission, not just redirect gateways: the charge always
	 * happens after the save now, so there is always a window where the entry
	 * exists and the payment does not.
	 *
	 * @var bool
	 */
	private $payment_deferred = false;

	/**
	 * What the browser needs to finish a payment the gateway interrupted — in
	 * practice a 3-D Secure challenge. Attached to the AJAX response by
	 * attach_payment_payload(). Null on every submission that completed outright,
	 * which is the overwhelming majority of them.
	 *
	 * @var array<string, mixed>|null
	 */
	private $pending_payment = null;

	/**
	 * Hidden fields the browser should carry into its next attempt, naming the
	 * entry a declined payment left behind so the retry updates that row instead
	 * of inserting another. Null when this submission has nothing to retry.
	 *
	 * @var array<string, mixed>|null
	 */
	private $retry_handle = null;

	/**
	 * Request flag a redirect gateway's adapter sets when it could not render its
	 * in-page control (e.g. the PayPal SDK was blocked), asking for the classic
	 * off-site approval redirect instead.
	 */
	const REDIRECT_FLOW_KEY = 'boldform_payment_redirect_flow';

	/**
	 * How many payment checkouts this request has already rendered.
	 *
	 * The same form can appear on a page more than once — one in the header, one
	 * in the content — and each placement renders its own checkout. Counting them
	 * is what lets every placement get DOM ids of its own instead of all of them
	 * answering to the first one's.
	 *
	 * @var int
	 */
	private $render_instance = 0;

	/**
	 * Entry reused by a retry, so process_payment_on_submission() knows which row
	 * to point the browser at when the insert was deliberately skipped. 0 when the
	 * submission created a new entry.
	 *
	 * @var int
	 */
	private $reused_entry_id = 0;

	/**
	 * Constructor — registers gateway implementations.
	 *
	 * @param BoldForm_Ext $ext Extended plugin instance.
	 */
	public function __construct( BoldForm_Ext $ext ) {
		$this->ext = $ext;

		// Only take the reference here. Reading the gateway list would boot the
		// registry — firing its registration action during module construction,
		// before add-ons have had a chance to hook it. The registry boots itself
		// lazily on first read instead.
		$this->registry = BoldForm_Ext_Payment_Gateway_Registry::instance();
	}

	/**
	 * Returns the gateway registry.
	 *
	 * @return BoldForm_Ext_Payment_Gateway_Registry
	 */
	public function get_registry(): BoldForm_Ext_Payment_Gateway_Registry {
		return $this->registry;
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_enabled(): bool {
		return $this->ext->is_module_enabled( 'payments' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ): void {
		// One-time settings migration from the single-gateway model. Admin-only and
		// idempotent — read-time normalization already guarantees correct behaviour,
		// so this just makes the stored option canonical.
		add_action( 'admin_init', array( 'BoldForm_Ext_Payment_Settings', 'maybe_migrate' ) );

		// Frontend asset registration.
		add_action( 'wp_enqueue_scripts', array( $this, 'register_frontend_assets' ) );
		add_action( 'boldform_preview_enqueue_assets', array( $this, 'register_frontend_assets' ) );

		// Render payment field controls via the standard field control filter.
		add_filter( 'boldform_field_control_html', array( $this, 'render_payment_field_control' ), 10, 4 );

		// Form output — enqueue assets and render order summary when needed.
		add_filter( 'boldform_form_output', array( $this, 'maybe_inject_payment_ui' ), 20, 4 );

		// Server-authoritative amount validation. Runs inside Core's field
		// validation loop, which aborts the whole submission before
		// boldform_should_save_entry — so an invalid amount never reaches a
		// gateway, an entry, an email or a webhook.
		add_filter( 'boldform_validate_field', array( $this, 'validate_amount_field' ), 10, 4 );

		// Submission flow.
		add_filter( 'boldform_should_save_entry', array( $this, 'check_payment_before_save' ), 10, 5 );
		add_filter( 'boldform_submission_result', array( $this, 'process_payment_on_submission' ), 10, 6 );

		// Carries a gateway's interruption (3-D Secure) out to the browser. Runs
		// after process_payment_on_submission, which is what fills it in, and does
		// nothing at all on a submission that paid outright.
		add_filter( 'boldform_submission_response', array( $this, 'attach_payment_payload' ), 10, 1 );

		// Names the entry a declined payment left behind, so the customer's next
		// attempt updates that row rather than stranding it.
		add_filter( 'boldform_submission_error_response', array( $this, 'attach_retry_handle' ), 10, 1 );

		// Defer post-save side effects (entry_created → webhooks + CRM, and emails)
		// until the charge goes through; they are released by
		// record_successful_payment().
		add_filter( 'boldform_defer_post_save_actions', array( $this, 'maybe_defer_post_save_actions' ), 10, 1 );

		// Payment landed: fire the held-back boldform_entry_created action and send
		// the notification emails.
		add_action( 'boldform_payment_completed', array( $this, 'finalize_deferred_entry' ), 10, 2 );

		// PayPal redirect return/cancel handlers (no-priv because user may not be logged in).
		add_action( 'wp_ajax_boldform_paypal_return', array( $this, 'handle_paypal_return' ) );
		add_action( 'wp_ajax_nopriv_boldform_paypal_return', array( $this, 'handle_paypal_return' ) );
		add_action( 'wp_ajax_boldform_paypal_cancel', array( $this, 'handle_paypal_cancel' ) );
		add_action( 'wp_ajax_nopriv_boldform_paypal_cancel', array( $this, 'handle_paypal_cancel' ) );

		// Creates the order the PayPal button asks the buyer to approve. Reserves an
		// amount; takes no money — capture happens during the submission.
		add_action( 'wp_ajax_boldform_paypal_create_order', array( $this, 'ajax_paypal_create_order' ) );
		add_action( 'wp_ajax_nopriv_boldform_paypal_create_order', array( $this, 'ajax_paypal_create_order' ) );

		// Finishes a payment the gateway interrupted for 3-D Secure. Not part of the
		// ordinary path: a submission that paid straight through never calls this.
		add_action( 'wp_ajax_boldform_confirm_payment', array( $this, 'ajax_confirm_payment' ) );
		add_action( 'wp_ajax_nopriv_boldform_confirm_payment', array( $this, 'ajax_confirm_payment' ) );

		// Entries list: surface the payment state. Saving the entry before taking
		// payment means an abandoned checkout now leaves a visible pending row —
		// which is the point, but only if the admin can actually see it.
		add_filter( 'boldform_entries_list_columns', array( $this, 'add_payment_list_column' ) );
		add_filter( 'boldform_entry_status_badge_after', array( $this, 'render_payment_badge' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_entries_list_assets' ) );
	}

	// ── Frontend Assets ────────────────────────────────────────────────────────

	/**
	 * Registers payment gateway frontend scripts (not enqueued yet).
	 *
	 * @return void
	 */
	public function register_frontend_assets(): void {
		$global = BoldForm_Ext_Payment_Settings::get();

		// Register (not enqueue) every gateway's assets. Registration is cheap and
		// emits nothing; the render path enqueues only what a form actually needs.
		foreach ( $this->registry->all() as $gateway ) {
			$gateway->register_assets( $global );
		}

		wp_register_style(
			'boldform-payments',
			BOLDFORM_EXT_URL . 'modules/payments/assets/payments.css',
			array( 'boldform-frontend' ),
			BOLDFORM_EXT_VERSION
		);

		// The controller owns the form's submit event and dispatches to whichever
		// gateway the customer selected. Registered before the gateway handlers so
		// they can declare it as a dependency and know it exists when they run.
		wp_register_script(
			'boldform-payment-controller',
			BOLDFORM_EXT_URL . 'modules/payments/assets/payment-controller.js',
			array( 'jquery' ),
			BOLDFORM_EXT_VERSION,
			true
		);

		wp_register_script(
			'boldform-payments-calc',
			BOLDFORM_EXT_URL . 'modules/payments/assets/payments-calc.js',
			array( 'jquery', 'boldform-frontend' ),
			BOLDFORM_EXT_VERSION,
			true
		);
	}

	// ── Payment Field Control Rendering ────────────────────────────────────────

	/**
	 * Renders payment field controls via the boldform_field_control_html filter.
	 *
	 * @param string               $html       Current control HTML (empty for payment types).
	 * @param string               $type       Field type.
	 * @param string               $field_name Input name attribute.
	 * @param array<string, mixed> $field      Full field definition.
	 * @return string
	 */
	public function render_payment_field_control( string $html, string $type, string $field_name, array $field ): string {
		$global          = BoldForm_Ext_Payment_Settings::get();
		$currency_symbol = BoldForm_Ext_Payment_Settings::get_currency_symbol( $global['currency'] ?? 'USD' );

		if ( 'product' === $type ) {
			return $this->render_product_field_control( $field, $field_name, $currency_symbol );
		}

		if ( 'quantity' === $type ) {
			return $this->render_quantity_field_control( $field, $field_name );
		}

		if ( 'custom_amount' === $type ) {
			return $this->render_custom_amount_field_control( $field, $field_name, $currency_symbol );
		}

		if ( 'order_summary' === $type ) {
			// Emit the placeholder that maybe_inject_payment_ui() (on boldform_form_output)
			// str_replaces with the real summary table + gateway UI. The string MUST match
			// the one built there exactly (class, then data-field-id, then data-field-type).
			$summary_id = isset( $field['id'] ) ? (string) $field['id'] : '';
			return '<div class="boldform-ext-field-placeholder" data-field-id="' . esc_attr( $summary_id ) . '" data-field-type="order_summary"></div>';
		}

		return $html;
	}

	/**
	 * Returns only the inner control HTML for a product field (no wrapper/label).
	 *
	 * @param array<string, mixed> $field           Field definition.
	 * @param string               $field_name      Input name attribute from Core.
	 * @param string               $currency_symbol Currency symbol.
	 * @return string
	 */
	private function render_product_field_control( array $field, string $field_name, string $currency_symbol ): string {
		$field_id = esc_attr( $field['id'] ?? '' );
		$style    = isset( $field['product_style'] ) && 'select' === $field['product_style'] ? 'select' : 'radio';
		$opts     = is_array( $field['product_options'] ?? null ) ? $field['product_options'] : array();
		$required = ! empty( $field['required'] ) ? ' required' : '';
		$html     = '';

		if ( 'select' === $style ) {
			// Reuse Core's custom-select widget so the product dropdown matches
			// Core's Dropdown/Country fields. Value = plain option label (what the
			// payment calculator matches on); display = "Label — $price".
			$select_options = array();
			foreach ( $opts as $opt ) {
				$opt_label = (string) ( $opt['label'] ?? '' );
				$opt_price = number_format( (float) ( $opt['price'] ?? 0 ), 2 );
				$select_options[] = array(
					'value' => $opt_label,
					'label' => $opt_label . ' — ' . $currency_symbol . $opt_price,
				);
			}
			$first_value = isset( $opts[0]['label'] ) ? (string) $opts[0]['label'] : '';

			if ( class_exists( 'BoldForm_Shortcode' ) ) {
				$html .= BoldForm_Shortcode::render_custom_select(
					array(
						'id'         => $field_name,
						'name'       => $field_name,
						'options'    => $select_options,
						'selected'   => $first_value, // Preserve "first option pre-selected" behaviour.
						'required'   => ! empty( $field['required'] ),
						'aria_label' => isset( $field['label'] ) ? (string) $field['label'] : '',
					)
				);
			} else {
				// Fallback (Core missing — Extended can't run anyway): plain native select.
				$html .= '<select name="' . esc_attr( $field_name ) . '" id="' . esc_attr( $field_name ) . '" class="boldform-form__input boldformduct-select"' . $required . '>';
				foreach ( $opts as $idx => $opt ) {
					$opt_label = esc_html( $opt['label'] ?? '' );
					$opt_price = number_format( (float) ( $opt['price'] ?? 0 ), 2 );
					$selected  = 0 === $idx ? ' selected' : '';
					$html     .= '<option value="' . $opt_label . '"' . $selected . '>' . $opt_label . ' — ' . esc_html( $currency_symbol ) . $opt_price . '</option>';
				}
				$html .= '</select>';
			}
		} else {
			$html .= '<div class="boldform-form__choices">';
			foreach ( $opts as $idx => $opt ) {
				$opt_label = $opt['label'] ?? '';
				$opt_price = number_format( (float) ( $opt['price'] ?? 0 ), 2 );
				$input_id  = 'field_' . $field_id . '_' . $idx;
				$checked   = 0 === $idx ? ' checked' : '';
				$html     .= '<label class="boldform-form__choice" for="' . esc_attr( $input_id ) . '">';
				$html     .= '<input type="radio" id="' . esc_attr( $input_id ) . '" name="' . esc_attr( $field_name ) . '" value="' . esc_attr( $opt_label ) . '"' . $checked . $required . '>';
				// Mirror Core's choice shell so the custom radio control is drawn
				// (Core hides the native input and styles .__choice-control).
				$html     .= '<span class="boldform-form__choice-control" aria-hidden="true"></span>';
				$html     .= '<span class="boldform-form__choice-label">' . esc_html( $opt_label ) . ' <span class="bfp-product-price">— ' . esc_html( $currency_symbol . $opt_price ) . '</span></span>';
				$html     .= '</label>';
			}
			$html .= '</div>';
		}

		return $html;
	}

	/**
	 * Returns only the inner control HTML for a quantity field (no wrapper/label).
	 *
	 * @param array<string, mixed> $field      Field definition.
	 * @param string               $field_name Input name attribute from Core.
	 * @return string
	 */
	private function render_quantity_field_control( array $field, string $field_name ): string {
		$field_id = esc_attr( $field['id'] ?? '' );
		$min      = isset( $field['qty_min'] ) && '' !== $field['qty_min'] ? max( 0, (int) $field['qty_min'] ) : 1;
		$max      = isset( $field['qty_max'] ) && '' !== $field['qty_max'] ? (int) $field['qty_max'] : '';
		$def      = isset( $field['qty_default'] ) && '' !== $field['qty_default'] ? (int) $field['qty_default'] : $min;
		$required = ! empty( $field['required'] ) ? ' required' : '';

		return sprintf(
			'<input type="number" id="%1$s" name="%1$s" value="%3$d" min="%4$d"%5$s class="boldform-form__input boldform-qty-input"%6$s>',
			esc_attr( $field_name ),
			$field_id,
			$def,
			$min,
			$max !== '' ? ' max="' . (int) $max . '"' : '',
			$required
		);
	}

	/**
	 * Returns only the inner control HTML for a custom_amount field (no wrapper/label).
	 *
	 * This is the sole renderer for the field — the front end, the order summary
	 * and the standalone checkout path all go through it.
	 *
	 * Three deliberate behaviours:
	 *  - The input renders EMPTY unless the admin set a default. A donation box
	 *    pre-filled with "0.00" makes every visitor clear it before they can type.
	 *  - min/max attributes are emitted only when the "Set Amount Limits" switch
	 *    is on, so an unlimited pay-what-you-want field carries no stray bounds.
	 *  - The limits are also stated in a visible hint. The browser's constraint
	 *    tooltip is not an explanation, and server-side validation returns the
	 *    same numbers, so the visitor is told the rule before they hit it.
	 *
	 * @param array<string, mixed> $field           Field definition.
	 * @param string               $field_name      Input name attribute from Core.
	 * @param string               $currency_symbol Currency symbol.
	 * @return string
	 */
	private function render_custom_amount_field_control( array $field, string $field_name, string $currency_symbol ): string {
		$min = BoldForm_Ext_Payment_Calculator::get_amount_min( $field );
		$max = BoldForm_Ext_Payment_Calculator::get_amount_max( $field );

		// Only a deliberate, positive default pre-fills the box; the seeded 0.00 of
		// older builds is treated as "no default".
		$default = '';
		if ( isset( $field['amount_default'] ) && '' !== $field['amount_default'] && (float) $field['amount_default'] > 0 ) {
			$default = number_format( (float) $field['amount_default'], 2, '.', '' );
		}

		$placeholder = isset( $field['placeholder'] ) && '' !== $field['placeholder']
			? (string) $field['placeholder']
			: __( 'Enter amount', 'boldform' );

		$attrs  = '';
		$attrs .= null !== $min ? ' min="' . esc_attr( number_format( $min, 2, '.', '' ) ) . '"' : ' min="0"';
		$attrs .= null !== $max ? ' max="' . esc_attr( number_format( $max, 2, '.', '' ) ) . '"' : '';
		$attrs .= ! empty( $field['required'] ) ? ' required' : '';

		$html = sprintf(
			'<div class="boldform-amount-wrap"><span class="boldform-amount-symbol">%1$s</span><input type="number" id="%2$s" name="%2$s" value="%3$s" placeholder="%4$s" step="0.01" inputmode="decimal" class="boldform-form__input boldform-amount-input"%5$s></div>',
			esc_html( $currency_symbol ),
			esc_attr( $field_name ),
			esc_attr( $default ),
			esc_attr( $placeholder ),
			$attrs
		);

		$hint = $this->build_amount_limits_hint( $min, $max );

		if ( '' !== $hint ) {
			$html .= '<span class="boldform-form__hint boldform-amount-hint">' . esc_html( $hint ) . '</span>';
		}

		return $html;
	}

	/**
	 * Builds the "Minimum X · Maximum Y" hint shown under an amount input.
	 *
	 * Returns an empty string when no limits apply, so a free-amount field shows
	 * no helper text at all.
	 *
	 * @param float|null $min Effective minimum, or null.
	 * @param float|null $max Effective maximum, or null.
	 * @return string
	 */
	private function build_amount_limits_hint( ?float $min, ?float $max ): string {
		if ( null !== $min && null !== $max ) {
			return sprintf(
				/* translators: 1: minimum amount, 2: maximum amount */
				__( 'Minimum %1$s · Maximum %2$s', 'boldform' ),
				BoldForm_Ext_Payment_Calculator::format_amount( $min ),
				BoldForm_Ext_Payment_Calculator::format_amount( $max )
			);
		}

		if ( null !== $min ) {
			/* translators: %s: minimum amount */
			return sprintf( __( 'Minimum %s', 'boldform' ), BoldForm_Ext_Payment_Calculator::format_amount( $min ) );
		}

		if ( null !== $max ) {
			/* translators: %s: maximum amount */
			return sprintf( __( 'Maximum %s', 'boldform' ), BoldForm_Ext_Payment_Calculator::format_amount( $max ) );
		}

		return '';
	}

	// ── Form Output ────────────────────────────────────────────────────────────

	/**
	 * Enqueues payment assets and injects the checkout UI.
	 *
	 * Flow:
	 *  1. Check if form has any payment fields — if not, return unchanged.
	 *  2. Enqueue & localize the calc script.
	 *  3. If an Order Summary field exists, replace its placeholder with the
	 *     breakdown table plus the gateway checkout block.
	 *  4. If it does NOT, but the form can still produce a charge (a Payment Item
	 *     or a Custom Amount), inject the gateway checkout block on its own just
	 *     above the submit button.
	 *
	 * Step 4 is what makes Custom Amount a standalone payment field. Checkout used
	 * to be welded to the Order Summary placeholder, so a form that could charge
	 * but had no summary rendered no card element and no PayPal button — while the
	 * submit path still demanded a completed payment. That form was structurally
	 * unsubmittable, and no visitor action could fix it.
	 *
	 * @param string               $html        Rendered form HTML.
	 * @param int                  $form_id     Form ID.
	 * @param object               $form_record Form DB row.
	 * @param array<string, mixed> $settings    Form settings.
	 * @return string
	 */
	public function maybe_inject_payment_ui( string $html, int $form_id, object $form_record, array $settings ): string {
		$decoded = json_decode( (string) $form_record->fields_json, true );
		$fields  = $this->flatten_fields( $decoded );

		if ( ! BoldForm_Ext_Payment_Calculator::has_payment_fields( $fields ) ) {
			return $html;
		}

		// Unique per placement of this form on the page. The first keeps the bare
		// form ID so existing markup, CSS and selectors are untouched; a second
		// placement becomes "325-2". Without this every copy would emit the same
		// DOM ids and each copy's card element would mount into the first one.
		++$this->render_instance;
		$instance_id = $this->render_instance > 1
			? $form_id . '-' . $this->render_instance
			: (string) $form_id;

		$global          = BoldForm_Ext_Payment_Settings::get();
		$currency_symbol = BoldForm_Ext_Payment_Settings::get_currency_symbol( $global['currency'] ?? 'USD' );
		$currency        = strtoupper( $global['currency'] ?? 'USD' );

		// Payment field controls are now rendered via the boldform_field_control_html
		// filter in render_payment_field_control().

		// ── Step 1: Enqueue & localize calc script ────────────────────────────
		$calc_fields = array_values( array_filter( $fields, function ( $f ) {
			return in_array( $f['type'] ?? '', array( 'product', 'quantity', 'custom_amount' ), true );
		} ) );

		wp_enqueue_style( 'boldform-payments' );
		wp_enqueue_script( 'boldform-payments-calc' );
		$calc_config = array(
			'fields'            => $calc_fields,
			'currency'          => $currency,
			'currencySymbol'    => $currency_symbol,
			'decimalSeparator'  => '.',
			'thousandSeparator' => ',',
		);
		wp_localize_script( 'boldform-payments-calc', 'boldformPaymentsCalc', $calc_config );

		// Block themes (FSE, e.g. Twenty Twenty-Five) render the form during the
		// template pass, where a render-time wp_localize_script() can fail to emit
		// its data before the footer script — leaving the calc engine without config
		// (the order summary then renders but never updates live). Ship the config in
		// the body as a data attribute, which the calc script reads only when the
		// localized global is absent, so localize stays the primary path and this is
		// a pure fallback. A data attribute rather than an inline <script> keeps the
		// payload out of executable script context entirely.
		$config_json   = (string) wp_json_encode( $calc_config );
		$config_markup = '<div class="boldform-payments-config" data-boldform-payments-calc="' . esc_attr( $config_json ) . '" hidden></div>';

		// The default total is the first-option prices × default quantities. A
		// Custom Amount contributes nothing here — it starts empty by design.
		$default_amount = BoldForm_Ext_Payment_Calculator::calculate( $fields, array() );
		$has_chargeable = BoldForm_Ext_Payment_Calculator::has_chargeable_fields( $fields );

		// ── Step 3: Order Summary present — table + checkout in its place ──────
		$order_summary_field = BoldForm_Ext_Payment_Calculator::find_order_summary_field( $fields );

		if ( null !== $order_summary_field ) {
			$summary_field_id    = $order_summary_field['id'] ?? '';
			$summary_placeholder = '<div class="boldform-ext-field-placeholder" data-field-id="' . esc_attr( $summary_field_id ) . '" data-field-type="order_summary"></div>';

			if ( '' === $summary_field_id || false === strpos( $html, $summary_placeholder ) ) {
				return $html;
			}

			$line_items = $this->build_order_line_items( $fields, $currency_symbol );
			$gateway_ui = $this->build_gateway_ui( $form_id, $instance_id, $order_summary_field, $fields, $settings, $global, $default_amount );

			// Checkout sits ABOVE the summary table: the customer picks how to pay,
			// then reads what they are paying for, immediately before the button.
			// It is also the same block, in the same place, as the standalone path —
			// so Order Summary is presentation only and never a prerequisite for
			// being able to pay.
			$summary_html = $config_markup
				. $this->wrap_checkout( $form_id, $instance_id, $gateway_ui )
				. $this->render_order_summary( $form_id, $order_summary_field, $line_items, $default_amount, $currency_symbol );

			return str_replace( $summary_placeholder, $summary_html, $html );
		}

		// ── Step 4: No Order Summary — checkout goes above the submit button ───
		// This is the path a donation form takes: a single Custom Amount field and
		// a submit button. Without it the form could never present a card element,
		// yet the submit path would still demand a completed payment.
		if ( ! $has_chargeable ) {
			// Nothing here can produce a charge (e.g. a lone Quantity field), so the
			// form is a normal free submission. Never spin up a gateway.
			return $html;
		}

		$gateway_ui = $this->build_gateway_ui( $form_id, $instance_id, array(), $fields, $settings, $global, $default_amount );

		if ( '' === $gateway_ui ) {
			return $html;
		}

		return $this->inject_before_submit( $html, $config_markup . $this->wrap_checkout( $form_id, $instance_id, $gateway_ui ) );
	}

	/**
	 * Wraps the checkout block in the element the payment controller binds to.
	 *
	 * One wrapper for both injection paths, so a form with an Order Summary and a
	 * form without one present the controller with identical structure. The
	 * form ID on the wrapper is what keeps two payment forms on one page from
	 * reading each other's gateways, selection or error box.
	 *
	 * @param int    $form_id    Form ID.
	 * @param string $gateway_ui Selector + gateway panes, or a notice.
	 * @return string
	 */
	private function wrap_checkout( int $form_id, string $instance_id, string $gateway_ui ): string {
		return sprintf(
			'<div class="bfp-checkout" data-bfp-checkout data-form-id="%1$d" data-bfp-instance="%4$s">'
				. '%3$s'
				. '<div class="bfp-gateway-ui">%2$s</div>'
				. '<div class="bfp-payment-error" id="boldform-payment-error-%4$s" data-bfp-payment-error style="display:none"></div>'
			. '</div>',
			$form_id,
			$gateway_ui,
			// Present only after a payment failed on a page-reload submission:
			// names the entry that attempt left behind so this retry updates it
			// instead of stranding it. The AJAX path gets the same two fields from
			// the rejection payload instead.
			$this->render_retry_fields( $form_id ),
			esc_attr( $instance_id )
		);
	}

	/**
	 * Builds the gateway checkout block — the Stripe card element or the PayPal
	 * buttons, plus the inline config both handlers read.
	 *
	 * Single source for both injection paths (inside an Order Summary, and
	 * standalone above the submit button) so the two can never drift apart.
	 *
	 * @param int                              $form_id        Form ID.
	 * @param array<string, mixed>             $anchor_field   Order Summary field, or an empty array when standalone.
	 * @param array<int, array<string, mixed>> $fields         Flat field list.
	 * @param array<string, mixed>             $settings       Form settings.
	 * @param array<string, mixed>             $global         Global payment settings.
	 * @param float                            $default_amount Initial calculated total.
	 * @return string Gateway HTML, or a notice, or '' when nothing should render.
	 */
	private function build_gateway_ui(
		int $form_id,
		string $instance_id,
		array $anchor_field,
		array $fields,
		array $settings,
		array $global,
		float $default_amount
	): string {
		// A gateway is only resolved when the form can actually produce a charge;
		// a structurally zero-total form never touches one.
		if ( ! BoldForm_Ext_Payment_Calculator::has_chargeable_fields( $fields ) ) {
			// The form has an Order Summary but no field that can produce a charge
			// (Payment Item or Custom Amount), so the total is always $0. That is a
			// free submission — the standard behaviour in WooCommerce, EDD and Fluent
			// Forms. Show an admin-only reminder so a genuine misconfiguration is easy
			// to spot; visitors just see the summary and submit normally.
			return $this->render_no_chargeable_field_notice();
		}

		$available = $this->get_available_gateways();

		if ( empty( $available ) ) {
			// The form collects payment but nothing can charge — no method switched
			// on, or the ones that are have no credentials. Render a clear notice
			// instead of a blank payment area.
			return $this->render_payment_unavailable_notice( null );
		}

		// Build every available gateway's config and markup. Which one is active is
		// the customer's choice at runtime, so the page carries them all and the
		// controller shows one pane at a time.
		$configs = array();
		$panes   = '';

		foreach ( $available as $gateway_id => $gateway ) {
			$data = $gateway->get_frontend_data( $form_id, $anchor_field, $settings, $global );

			$data['amount']         = $default_amount;
			$data['tokenField']     = $gateway->get_approval_token_key();
			$data['requiresRedirect'] = $gateway->requires_redirect();

			$configs[ $gateway_id ] = $data;

			$gateway->enqueue_assets();

			$panes .= sprintf(
				'<div class="bfp-gateway-pane" data-bfp-gateway-pane="%1$s" hidden>%2$s</div>',
				esc_attr( $gateway_id ),
				$gateway->render_checkout_html( $form_id, $instance_id )
			);
		}

		wp_enqueue_script( 'boldform-payment-controller' );

		// Selector only when there is a choice to make. One available gateway is
		// used automatically and the customer is never asked to pick it.
		$selector = count( $available ) > 1 ? $this->render_gateway_selector( $form_id, $available ) : '';

		return $this->payment_config_markup( $form_id, $configs, array_keys( $available ) ) . $selector . $panes;
	}

	/**
	 * Renders the payment-method selector.
	 *
	 * Deliberately not a form field: nothing about it is stored on the entry and
	 * the admin never adds it in the builder. It is chrome belonging to the payment
	 * system, which is why its radios carry no `name` the entry pipeline would pick
	 * up — the controller writes the chosen gateway into a hidden input instead.
	 *
	 * Built from the registry, so a gateway added later appears here with its own
	 * label, description and icon and no change to this method.
	 *
	 * @param int                                                   $form_id   Form ID.
	 * @param array<string, BoldForm_Ext_Payment_Gateway_Interface> $available Available gateways, in selector order.
	 * @return string
	 */
	private function render_gateway_selector( int $form_id, array $available ): string {
		$first = array_key_first( $available );
		$rows  = '';

		foreach ( $available as $gateway_id => $gateway ) {
			$input_id = 'bfp-gateway-' . $form_id . '-' . $gateway_id;

			$rows .= sprintf(
				'<label class="bfp-gateway-option%1$s" for="%2$s" data-bfp-gateway-option="%3$s">'
					. '<input type="radio" id="%2$s" name="%8$s" data-bfp-gateway-radio="%3$s" value="%3$s"%4$s>'
					. '<span class="bfp-gateway-option__control" aria-hidden="true"></span>'
					. '<span class="bfp-gateway-option__body">'
						. '<span class="bfp-gateway-option__label"><span class="dashicons %5$s" aria-hidden="true"></span>%6$s</span>'
						. '<span class="bfp-gateway-option__desc">%7$s</span>'
					. '</span>'
				. '</label>',
				$gateway_id === $first ? ' is-selected' : '',
				esc_attr( $input_id ),
				esc_attr( $gateway_id ),
				$gateway_id === $first ? ' checked' : '',
				esc_attr( $gateway->get_icon() ),
				esc_html( $gateway->get_label() ),
				esc_html( $gateway->get_description() ),
				// A shared name is what makes these one radio group: exclusive
				// selection, and arrow-key navigation between them. Without it each
				// radio is its own group of one — the previously selected radio is
				// never unchecked, so clicking back to it fires no change event and
				// the selector jams after the first switch. Keyed by form ID so two
				// payment forms on one page keep separate groups.
				esc_attr( 'bfp-gateway-' . $form_id )
			);
		}

		return sprintf(
			'<div class="bfp-gateway-selector" role="radiogroup" aria-label="%1$s" data-bfp-gateway-selector>'
				. '<span class="bfp-gateway-selector__title">%1$s</span>'
				. '<div class="bfp-gateway-options">%2$s</div>'
			. '</div>',
			esc_html__( 'Payment Method', 'boldform' ),
			$rows
		);
	}

	/**
	 * Emits the payment config inline, ahead of the footer controller script.
	 *
	 * Keyed by form ID, not just by gateway. Two payment forms on one page each
	 * need their own gateway configs, selection and nonces, and a flat
	 * `window.boldformPayments.stripe` would have let the second form overwrite
	 * the first — the same collision the old single `boldformPayment` global
	 * caused between two gateways.
	 *
	 * Carried on a data attribute rather than via wp_localize_script() because
	 * block themes render the form during the template pass, where a render-time
	 * localize can fail to output before the footer script — leaving the controller
	 * with no config and no error. A data attribute is inert markup: it travels
	 * with the checkout block wherever it is embedded, with no dependency on asset
	 * enqueue order and nothing executable in the document. Public data only:
	 * publishable keys and nonces, never a secret key.
	 *
	 * @param int                                $form_id  Form ID.
	 * @param array<string, array<string, mixed>> $configs Gateway configs keyed by gateway ID.
	 * @param array<int, string>                 $order    Gateway IDs in selector order.
	 * @return string
	 */
	private function payment_config_markup( int $form_id, array $configs, array $order ): string {
		$payload = (string) wp_json_encode(
			array(
				'formId'   => $form_id,
				'gateways' => $configs,
				'order'    => array_values( $order ),
				'selected' => $order[0] ?? '',
				// Shared by every gateway. These used to live only in PayPal's
				// config, which was fine while PayPal was the only thing that
				// validated — the controller now does it for all of them, and a
				// missing-field message must not read "Payment failed".
				'strings'  => array(
					'requiredText'      => __( 'This field is required.', 'boldform' ),
					'emailText'         => __( 'Please enter a valid email address.', 'boldform' ),
					'invalidText'       => __( 'Please complete the required fields before paying.', 'boldform' ),
					'payWithButtonText' => __( 'Please use the payment button above to pay.', 'boldform' ),
					'errorText'         => __( 'Payment could not be completed. Please try again.', 'boldform' ),
				),
			)
		);

		return '<div class="boldform-payments-config" data-boldform-payments-form="' . (int) $form_id . '"'
			. ' data-boldform-payments="' . esc_attr( $payload ) . '" hidden></div>';
	}

	/**
	 * Injects the standalone checkout block immediately before the submit button.
	 *
	 * Anchors, in order of preference:
	 *  1. The foot message element — always rendered, and already sits between the
	 *     fields wrapper and the actions div (Core 1.1.7+).
	 *  2. The actions div — present unless the form places a `submit` field inside
	 *     a row, in which case Core renders no outer actions wrapper.
	 *  3. Append to the end of the fields wrapper.
	 *
	 * Falling through all three returns the HTML unchanged rather than guessing,
	 * so a markup change upstream degrades to "no checkout" instead of checkout
	 * spliced into the wrong place.
	 *
	 * @param string $html     Rendered form HTML.
	 * @param string $checkout Checkout block to insert.
	 * @return string
	 */
	private function inject_before_submit( string $html, string $checkout ): string {
		$anchors = array(
			'<div class="boldform-form__message boldform-form__message--foot"',
			'<div class="boldform-form__actions',
		);

		foreach ( $anchors as $anchor ) {
			$pos = strpos( $html, $anchor );

			if ( false !== $pos ) {
				return substr( $html, 0, $pos ) . $checkout . substr( $html, $pos );
			}
		}

		// Last resort: close out the fields wrapper with the checkout appended.
		$fields_close = strrpos( $html, '</div>' );

		if ( false !== $fields_close ) {
			return substr( $html, 0, $fields_close ) . $checkout . substr( $html, $fields_close );
		}

		return $html;
	}

	// ── Order Summary Renderer ─────────────────────────────────────────────────

	/**
	 * Builds the line items array for the order summary table.
	 *
	 * Each product becomes a row; its linked quantity field ID is stored so
	 * the JS calc engine can update the qty cell live.
	 *
	 * @param array<int, array<string, mixed>> $fields          All form fields (flat).
	 * @param string                           $currency_symbol Currency symbol.
	 * @return array<int, array<string, mixed>>
	 */
	private function build_order_line_items( array $fields, string $currency_symbol ): array {
		// Index quantity fields by the product they are linked to.
		$qty_by_product = array();
		foreach ( $fields as $f ) {
			if ( ( $f['type'] ?? '' ) === 'quantity' && ! empty( $f['linked_product'] ) ) {
				$qty_by_product[ $f['linked_product'] ] = $f;
			}
		}

		$items = array();

		foreach ( $fields as $field ) {
			$type = $field['type'] ?? '';

			if ( 'product' === $type ) {
				$opts       = is_array( $field['product_options'] ?? null ) ? $field['product_options'] : array();
				$first      = $opts[0] ?? array();
				$price      = round( (float) ( $first['price'] ?? 0 ), 2 );
				$base_label = $field['label'] ?? __( 'Product', 'boldform' );
				$opt_label  = $first['label'] ?? '';
				$qty_field  = $qty_by_product[ $field['id'] ?? '' ] ?? null;
				$qty        = $qty_field ? (int) ( $qty_field['qty_default'] ?? 1 ) : 1;
				$items[]    = array(
					'id'           => $field['id'] ?? '',
					'type'         => 'product',
					'base_label'   => $base_label,
					'label'        => $base_label . ( $opt_label ? ' — ' . $opt_label : '' ),
					'price'        => $price,
					'qty'          => $qty,
					'total'        => $price * $qty,
					'qty_field_id' => $qty_field ? ( $qty_field['id'] ?? '' ) : '',
				);
			} elseif ( 'custom_amount' === $type ) {
				// Row starts hidden; JS shows it once the user types a non-zero value.
				$base_label = $field['label'] ?? __( 'Custom Amount', 'boldform' );
				$items[]    = array(
					'id'           => $field['id'] ?? '',
					'type'         => 'custom_amount',
					'base_label'   => $base_label,
					'label'        => $base_label,
					'price'        => 0.0,
					'qty'          => 1,
					'total'        => 0.0,
					'qty_field_id' => '',
					'hidden'       => true,
				);
			}
		}

		return $items;
	}

	/**
	 * Builds the notice shown when a payment form has no usable gateway.
	 *
	 * Administrators get an actionable message with a link to the payment settings;
	 * visitors get a neutral "unavailable" line. This replaces the previously blank
	 * payment area so the situation is understandable rather than a mystery.
	 *
	 * @param BoldForm_Ext_Payment_Gateway_Interface|null $gateway The resolved gateway
	 *        (null when none is active; non-null but unconfigured when keys are missing).
	 * @return string
	 */
	private function render_payment_unavailable_notice( ?BoldForm_Ext_Payment_Gateway_Interface $gateway ): string {
		$is_admin     = current_user_can( 'manage_options' );
		$settings_url = admin_url( 'admin.php?page=boldform-advanced' );

		// No payment method is switched on at all. This used to mean "payments are
		// intentionally off, the form still submits free", so visitors were shown
		// nothing. Under multi-gateway a chargeable form with no gateway is
		// REJECTED at submit instead — so staying silent here would let someone
		// fill the whole form before discovering they cannot pay. Tell them up
		// front; admins additionally get the fix.
		if ( null === $gateway ) {
			if ( ! $is_admin ) {
				return sprintf(
					'<div class="bfp-payment-notice bfp-payment-notice--visitor"><p>%s</p></div>',
					esc_html__( 'Online payment is temporarily unavailable. Please contact the site owner to complete your order.', 'boldform' )
				);
			}

			return sprintf(
				'<div class="bfp-payment-notice bfp-payment-notice--admin"><p>%1$s</p><p><a href="%2$s">%3$s</a></p><p class="bfp-payment-notice__meta">%4$s</p></div>',
				esc_html__( 'This form collects payment, but no payment method is switched on — so it cannot be submitted. Enable a payment method to start collecting.', 'boldform' ),
				esc_url( $settings_url ),
				esc_html__( 'Open Payment Settings', 'boldform' ),
				esc_html__( 'Only site administrators can see this notice.', 'boldform' )
			);
		}

		// A gateway is selected but missing its API keys: it cannot charge, so a
		// submission with a payment due is rejected. Admins see how to fix it;
		// visitors see a neutral "unavailable" message.
		if ( $is_admin ) {
			return sprintf(
				'<div class="bfp-payment-notice bfp-payment-notice--admin"><p>%1$s</p><p><a href="%2$s">%3$s</a></p><p class="bfp-payment-notice__meta">%4$s</p></div>',
				esc_html( sprintf(
					/* translators: %s: payment gateway name (e.g. Stripe or PayPal). */
					__( 'This form collects payment, but %s is missing its API keys. Add them under BoldForm → Advanced → Payments.', 'boldform' ),
					$gateway->get_label()
				) ),
				esc_url( $settings_url ),
				esc_html__( 'Open Payment Settings', 'boldform' ),
				esc_html__( 'Only site administrators can see this notice.', 'boldform' )
			);
		}

		return sprintf(
			'<div class="bfp-payment-notice bfp-payment-notice--visitor"><p>%s</p></div>',
			esc_html__( 'Online payment is temporarily unavailable. Please contact the site owner to complete your order.', 'boldform' )
		);
	}

	/**
	 * Builds the notice shown when an Order Summary field is present but the form
	 * has no chargeable field (Payment Item or Custom Amount), so its total is
	 * always $0. No gateway is rendered and the form submits as a normal (free)
	 * entry; this admin-only reminder makes a likely misconfiguration obvious.
	 * Visitors see nothing extra — just the $0.00 summary.
	 *
	 * @return string
	 */
	private function render_no_chargeable_field_notice(): string {
		if ( ! current_user_can( 'manage_options' ) ) {
			return '';
		}

		return sprintf(
			'<div class="bfp-payment-notice bfp-payment-notice--admin"><p>%1$s</p><p class="bfp-payment-notice__meta">%2$s</p></div>',
			esc_html__( 'This Order Summary has no payment fields to total, so the order is $0 and no payment is collected. Add a Payment Item or Custom Amount field to charge for this form.', 'boldform' ),
			esc_html__( 'Only site administrators can see this notice.', 'boldform' )
		);
	}

	/**
	 * Renders the full order summary block: table + gateway UI.
	 *
	 * @param int                              $form_id         Form ID.
	 * @param array<string, mixed>             $field           order_summary field definition.
	 * @param array<int, array<string, mixed>> $line_items      Line items from build_order_line_items().
	 * @param float                            $default_amount  Initial calculated total.
	 * @param string                           $currency_symbol Currency symbol.
	 * @return string
	 */
	private function render_order_summary( int $form_id, array $field, array $line_items, float $default_amount, string $currency_symbol ): string {
		// Table rows.
		$rows_html = '';
		foreach ( $line_items as $item ) {
			$hidden     = ! empty( $item['hidden'] ) ? ' style="display:none"' : '';
			$rows_html .= sprintf(
				'<tr class="bfp-order-row" data-item-id="%s" data-item-type="%s" data-base-label="%s" data-qty-field="%s"%s>
					<td class="bfp-col-item">%s</td>
					<td class="bfp-col-price">%s</td>
					<td class="bfp-col-qty">%s</td>
					<td class="bfp-col-total"><span class="bfp-line-total">%s</span></td>
				</tr>',
				esc_attr( $item['id'] ),
				esc_attr( $item['type'] ),
				esc_attr( $item['base_label'] ),
				esc_attr( $item['qty_field_id'] ),
				$hidden,
				esc_html( $item['label'] ),
				esc_html( $currency_symbol . number_format( $item['price'], 2 ) ),
				esc_html( (string) $item['qty'] ),
				esc_html( $currency_symbol . number_format( $item['total'], 2 ) )
			);
		}

		$table_html = sprintf(
			'<div class="bfp-table-wrap">
				<table class="bfp-order-table">
					<thead>
						<tr>
							<th class="bfp-col-item">%s</th>
							<th class="bfp-col-price">%s</th>
							<th class="bfp-col-qty">%s</th>
							<th class="bfp-col-total">%s</th>
						</tr>
					</thead>
					<tbody>%s</tbody>
					<tfoot>
						<tr class="bfp-total-row">
							<td colspan="3" class="bfp-total-label">%s</td>
							<td class="bfp-total-value"><strong><span class="bfp-grand-total">%s</span></strong></td>
						</tr>
					</tfoot>
				</table>
			</div>',
			esc_html__( 'Item', 'boldform' ),
			esc_html__( 'Price', 'boldform' ),
			esc_html__( 'Qty', 'boldform' ),
			esc_html__( 'Total', 'boldform' ),
			$rows_html,
			esc_html__( 'Order Total', 'boldform' ),
			esc_html( $currency_symbol . number_format( $default_amount, 2 ) )
		);

		// Presentation only. The checkout block used to be nested in here, which
		// is what made Order Summary look like a prerequisite for taking payment;
		// it now renders above this, from the same wrapper the standalone path
		// uses. No self-wrapper/label either: this block is injected INTO Core's
		// field wrapper, which already renders the field label. Keep the
		// .bfp-order-summary hook (payments-calc.js requires it) + data-form-id.
		return sprintf(
			'<div class="bfp-order-summary" data-form-id="%d">%s</div>',
			$form_id,
			$table_html
		);
	}

	// ── Submission Flow ────────────────────────────────────────────────────────

	/**
	 * Validates a custom_amount field during Core's field validation pass.
	 *
	 * Returning a non-empty string marks the field invalid, which aborts the
	 * submission with an inline error and no entry — the correct outcome for a
	 * bad payment amount. The rules live in the calculator so this, the Stripe
	 * intent endpoint and the PayPal order endpoint cannot drift apart.
	 *
	 * @param string               $error   Existing error ('' when still valid).
	 * @param mixed                $value   Sanitized field value.
	 * @param array<string, mixed> $field   Field definition.
	 * @param array<string, mixed> $request Full submission payload.
	 * @return string
	 */
	public function validate_amount_field( $error, $value, $field, $request ) {
		unset( $request );

		if ( '' !== (string) $error ) {
			return $error;
		}

		if ( ( $field['type'] ?? '' ) !== 'custom_amount' ) {
			return $error;
		}

		return BoldForm_Ext_Payment_Calculator::validate_custom_amount( (array) $field, $value );
	}

	/**
	 * Decides whether the entry may be saved, verifying payment FIRST.
	 *
	 * For immediate gateways (Stripe) the card has already been charged client-side
	 * before this POST, so we verify the intent now: if it fails, the entry is NOT
	 * saved (and, because Core guards the entry-created action and notifications on
	 * the same flag, no webhooks fire and no emails are sent). For redirect gateways
	 * (PayPal) the payment happens after submission, so the entry IS saved but is
	 * flagged pending; notifications/webhooks are deferred until capture.
	 *
	 * @param bool                                $should_save Whether to save.
	 * @param int                                 $form_id     Form ID.
	 * @param array<string, array<string, mixed>> $entry_data  Entry data.
	 * @param array<string, mixed>                $settings    Form settings.
	 * @param array<string, mixed>                $request     Raw POST payload.
	 * @return bool
	 */
	public function check_payment_before_save( bool $should_save, int $form_id, array $entry_data, array $settings, array $request ): bool {
		// Reset per-request state (filters can run more than once per process).
		$this->payment_error    = '';
		$this->payment_deferred = false;
		$this->reused_entry_id  = 0;

		$fields = $this->get_all_fields_from_form_id( $form_id );

		if ( ! BoldForm_Ext_Payment_Calculator::has_payment_fields( $fields ) ) {
			return $should_save;
		}

		$flat_entry        = $this->flatten_entry_data( $entry_data );
		$calculated_amount = BoldForm_Ext_Payment_Calculator::calculate( $fields, $flat_entry );

		// Nothing to charge (zero or free total): save as a normal entry with no
		// payment, whatever the gateway state. A $0 order never touches a gateway —
		// the standard "free order" behaviour (WooCommerce, EDD, Fluent Forms). This
		// also covers an Order Summary placed with no chargeable field, so such a
		// form is never blocked and no gateway verification is attempted on $0.
		//
		// Checked BEFORE resolving a gateway: whether money is owed decides whether
		// a missing gateway is a problem at all.
		if ( $calculated_amount <= 0 ) {
			return $should_save;
		}

		// Money is owed from here down, so a gateway is mandatory.
		$gateway = $this->resolve_gateway( $request, $settings );

		if ( null === $gateway ) {
			// Two ways to land here, and they are not the same failure. If the
			// request named a gateway, the browser asked for one that is switched
			// off, unconfigured or unknown — refuse it outright rather than quietly
			// charging through a different one. Otherwise no gateway is available at
			// all, which is a site misconfiguration.
			//
			// Either way the submission is rejected. A payment form must never fall
			// through to a free entry because no gateway could be found — that would
			// hand over whatever the form is selling, unpaid.
			$named = isset( $request[ self::GATEWAY_REQUEST_KEY ] ) && '' !== (string) $request[ self::GATEWAY_REQUEST_KEY ];

			$this->payment_error = $named
				? __( 'That payment method is not available. Please choose another and try again.', 'boldform' )
				: __( 'Online payment is currently unavailable, so this form can\'t be submitted right now. Please try again later, or contact the site owner.', 'boldform' );

			return false;
		}

		// ── Entry first, payment second ────────────────────────────────────────
		//
		// The entry is always saved before anything is charged. What the browser
		// posted is proof that a card was collected or a buyer approved — never
		// proof that money moved, because nothing the browser can do moves money.
		// The charge happens in process_payment_on_submission(), once this entry
		// exists, for an amount calculated here rather than sent from the page.
		//
		// This ordering is the whole point. Charging first and saving second means
		// any interruption between the two — a dropped connection, a closed tab —
		// takes the customer's money and leaves no record of it anywhere in
		// WordPress. Saving first inverts the failure: an interrupted submission
		// leaves a pending entry you can see and act on, and no money moves. It is
		// the pattern WooCommerce, GiveWP and Fluent Forms all use.
		//
		// boldform_defer_post_save_actions holds back the emails, webhooks and CRM
		// calls in the meantime, so nothing announces an order that has not paid.
		$this->payment_deferred = true;

		// Retry: the browser is re-submitting against an entry it already created
		// and could not pay for. Update that row rather than leaving a second
		// abandoned one behind — otherwise every declined card is another pending
		// entry in the list.
		$reused = $this->reuse_pending_entry( $request, $form_id, $entry_data );

		if ( $reused > 0 ) {
			$this->reused_entry_id = $reused;
			return false; // The entry exists; block the duplicate insert.
		}

		return $should_save;
	}

	/**
	 * Defers post-save side effects (webhooks, CRM integrations, emails) until the
	 * payment has actually gone through.
	 *
	 * @param bool $defer Current defer flag.
	 * @return bool
	 */
	public function maybe_defer_post_save_actions( bool $defer ): bool {
		return $this->payment_deferred ? true : $defer;
	}

	/**
	 * Records a successful charge and releases everything that was held back.
	 *
	 * The single place an entry becomes paid, whichever route the payment took —
	 * charged inline during the submission, completed after a 3-D Secure
	 * challenge, or captured on return from an off-site approval.
	 *
	 * @param int                  $entry_id       Entry ID.
	 * @param int                  $form_id        Form ID.
	 * @param string               $gateway_id     Gateway that took the payment.
	 * @param string               $transaction_id Gateway transaction ID.
	 * @param float                $amount         Amount charged, major units.
	 * @param array<string, mixed> $global         Global payment settings.
	 * @return void
	 */
	private function record_successful_payment( int $entry_id, int $form_id, string $gateway_id, string $transaction_id, float $amount, array $global ): void {
		$this->save_transaction(
			array(
				'entry_id'       => $entry_id,
				'form_id'        => $form_id,
				'gateway'        => $gateway_id,
				'amount'         => $amount,
				'currency'       => $global['currency'],
				'status'         => 'paid',
				'transaction_id' => $transaction_id,
			)
		);

		$this->update_entry_payment_status( $entry_id, 'paid' );

		// This order is finished, so the handle pointing at it must stop being
		// offered for reuse. reuse_pending_entry() would refuse a paid entry
		// anyway; clearing it keeps the next order from carrying a dead reference.
		$this->clear_retry_cookie( $form_id );

		/**
		 * The entry is paid and final. Runs the post-save side effects held back at
		 * submission time — boldform_entry_created (webhooks, CRM) and the
		 * notification emails — via finalize_deferred_entry().
		 *
		 * @param int $entry_id Entry ID.
		 * @param int $form_id  Form ID.
		 */
		do_action( 'boldform_payment_completed', $entry_id, $form_id );
	}

	/**
	 * Drops a parked retry handle.
	 *
	 * @param int $form_id Form ID.
	 * @return void
	 */
	private function clear_retry_cookie( int $form_id ): void {
		$name = $this->retry_cookie_name( $form_id );

		if ( empty( $_COOKIE[ $name ] ) ) {
			return;
		}

		unset( $_COOKIE[ $name ] );

		if ( headers_sent() ) {
			return;
		}

		setcookie(
			$name,
			'',
			array(
				'expires'  => time() - HOUR_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * Takes the payment, now that the entry exists.
	 *
	 * This is where money moves, and it is the only place it does during a
	 * submission. By the time this runs Core has validated everything and saved the
	 * entry, so the amount is calculated from stored data and the charge has a
	 * record to attach itself to before it is attempted.
	 *
	 * Three outcomes: charged (the entry is marked paid and the held-back
	 * notifications go out), interrupted by the gateway (3-D Secure — the browser
	 * is handed what it needs to finish, and the entry stays pending), or refused
	 * (the entry is marked failed and the submission is rejected so the customer
	 * can correct and retry against the same row).
	 *
	 * @param array<string, mixed>                $result     Current submission result.
	 * @param int                                 $form_id    Form ID.
	 * @param array<string, array<string, mixed>> $entry_data Entry data.
	 * @param array<string, mixed>                $settings   Form settings.
	 * @param int                                 $entry_id   Saved entry ID.
	 * @param array<string, mixed>                $request    Raw POST payload.
	 * @return array<string, mixed>
	 */
	public function process_payment_on_submission( array $result, int $form_id, array $entry_data, array $settings, int $entry_id, array $request ): array {
		// Refused before the save — no gateway could take the money, so there is no
		// entry and nothing to charge.
		if ( '' !== $this->payment_error ) {
			$message             = $this->payment_error;
			$this->payment_error = '';
			return array(
				'success'      => false,
				'message'      => $message,
				'errors'       => array(),
				'redirect_url' => '',
			);
		}

		if ( ! $result['success'] ) {
			return $result;
		}

		$fields = $this->get_all_fields_from_form_id( $form_id );

		if ( ! BoldForm_Ext_Payment_Calculator::has_payment_fields( $fields ) ) {
			return $result;
		}

		$global = BoldForm_Ext_Payment_Settings::get();

		// Nothing was owed (a $0 order), so no gateway was involved and there is
		// nothing to charge.
		if ( ! $this->payment_deferred ) {
			return $result;
		}

		// Resolved from the request so the customer's choice is honoured here too —
		// the same gateway the pre-save check accepted must be the one charged.
		$gateway = $this->resolve_gateway( $request, $settings );

		if ( null === $gateway ) {
			return $result;
		}

		// A retry updated an existing row instead of inserting one, so Core reports
		// entry_id 0. Point everything below at the row that actually exists.
		if ( $this->reused_entry_id > 0 ) {
			$entry_id              = $this->reused_entry_id;
			$this->reused_entry_id = 0;
		}

		// No entry to pay against. Only reachable if something else refused the save
		// while money was owed — in which case handing the browser a payment payload
		// pointing at entry 0 would send it off to pay for nothing. Refuse instead.
		if ( $entry_id <= 0 ) {
			return array(
				'success'      => false,
				'message'      => __( 'Your submission could not be saved, so no payment was taken. Please try again.', 'boldform' ),
				'errors'       => array(),
				'redirect_url' => '',
			);
		}

		// The entry exists and is unpaid. Say so on the row before going anywhere
		// near the gateway, so an interrupted charge leaves something visible.
		$this->update_entry_payment_status( $entry_id, 'pending' );

		$flat_entry        = $this->flatten_entry_data( $entry_data );
		$calculated_amount = BoldForm_Ext_Payment_Calculator::calculate( $fields, $flat_entry );
		$order_summary     = BoldForm_Ext_Payment_Calculator::find_order_summary_field( $fields );

		$payment_result = $gateway->process_payment(
			$form_id,
			$entry_id,
			$flat_entry,
			$order_summary ?? array(),
			$settings,
			$global,
			$request,
			$calculated_amount
		);

		// ── The gateway interrupted ────────────────────────────────────────────
		// 3-D Secure: the bank wants the cardholder to authenticate before the
		// charge completes. No money has moved and the entry stays pending, so an
		// abandoned challenge costs nothing. The browser runs it and reports back
		// to ajax_confirm_payment(), bound to this entry by its submission key —
		// a per-entry random hash Core already stores, so nothing new is needed to
		// tie the follow-up to the right row.
		if ( ! empty( $payment_result['requires_action'] ) ) {
			$this->pending_payment = array(
				'action'       => 'authenticate',
				'entryId'      => $entry_id,
				'key'          => $this->get_entry_submission_key( $entry_id ),
				'gateway'      => $gateway->get_id(),
				'clientSecret' => (string) ( $payment_result['client_secret'] ?? '' ),
			);

			// No confirmation yet: the browser holds Core's thank-you until the
			// challenge resolves, then calls window.boldformCompleteSubmission().
			return array(
				'success'      => true,
				'message'      => '',
				'errors'       => array(),
				'redirect_url' => '',
			);
		}

		// ── Declined ───────────────────────────────────────────────────────────
		// Left as failed rather than deleted: it is the record of a real attempt.
		// The browser is handed the entry and its key so the retry updates this
		// same row — without that, every declined card strands another orphan in
		// the entries list.
		if ( ! $payment_result['success'] ) {
			$this->update_entry_payment_status( $entry_id, 'failed' );

			$retry_key = $this->get_entry_submission_key( $entry_id );

			$this->retry_handle = array(
				'boldform_pending_entry' => $entry_id,
				'boldform_pending_key'   => $retry_key,
			);

			// A form submitted without AJAX reloads the page, so the browser never
			// hears the rejection and cannot carry the handle above into the retry.
			// Park it server-side instead and put it back on the form when the page
			// renders again.
			if ( ! wp_doing_ajax() ) {
				$this->store_retry_cookie( $form_id, $entry_id, $retry_key );
			}

			return array(
				'success'      => false,
				'message'      => $payment_result['message'] ?: __( 'Payment could not be completed. Please try again.', 'boldform' ),
				'errors'       => array(),
				'redirect_url' => '',
			);
		}

		// ── Off-site approval ──────────────────────────────────────────────────
		// The gateway wants the customer on its own site to approve — the classic
		// PayPal redirect, taken when the in-page button could not render.
		//
		// Checked on the RESULT, not on the request flag that asked for it. A
		// redirect URL means an order was opened for approval, which is emphatically
		// not a completed payment: no money has moved, and only the gateway's return
		// handler may mark this entry paid. Deciding from the request instead let a
		// submission that merely omitted its approval token fall through to the
		// charged branch below and be marked paid for free.
		if ( ! empty( $payment_result['redirect_url'] ) ) {
			return array(
				'success'      => true,
				'message'      => '',
				'errors'       => array(),
				'redirect_url' => $payment_result['redirect_url'],
			);
		}

		// ── Charged ────────────────────────────────────────────────────────────
		// Single-use: refuse a transaction ID already recorded, so a replayed token
		// cannot pay for a second entry.
		$transaction_id = (string) $payment_result['transaction_id'];

		// A gateway that reports success with nothing to record has not taken a
		// payment, whatever it thinks. Refuse rather than mark an entry paid
		// against an empty transaction.
		if ( '' === $transaction_id ) {
			$this->update_entry_payment_status( $entry_id, 'failed' );

			return array(
				'success'      => false,
				'message'      => __( 'Payment could not be confirmed. Please try again.', 'boldform' ),
				'errors'       => array(),
				'redirect_url' => '',
			);
		}

		if ( $this->transaction_exists( $gateway->get_id(), $transaction_id ) ) {
			$this->update_entry_payment_status( $entry_id, 'failed' );

			return array(
				'success'      => false,
				'message'      => __( 'This payment has already been processed.', 'boldform' ),
				'errors'       => array(),
				'redirect_url' => '',
			);
		}

		$this->record_successful_payment( $entry_id, $form_id, $gateway->get_id(), $transaction_id, $calculated_amount, $global );

		// Paid, saved and announced. Core's own confirmation stands — a payment
		// form now ends exactly like a free one.
		return $result;
	}

	/**
	 * Attaches an outstanding gateway challenge to the AJAX success payload.
	 *
	 * Core's response is deliberately a fixed shape (message + redirectUrl); this
	 * filter is the sanctioned way to add to it. Nothing is attached unless the
	 * gateway interrupted this submission for 3-D Secure — a payment that went
	 * straight through leaves the response exactly as Core built it.
	 *
	 * @param array<string, mixed> $payload Response payload.
	 * @return array<string, mixed>
	 */
	public function attach_payment_payload( array $payload ): array {
		if ( null === $this->pending_payment ) {
			return $payload;
		}

		$payload['payment']    = $this->pending_payment;
		$this->pending_payment = null;

		return $payload;
	}

	/**
	 * Name of the cookie carrying a form's retry handle across a page reload.
	 *
	 * @param int $form_id Form ID.
	 * @return string
	 */
	private function retry_cookie_name( int $form_id ): string {
		return 'boldform_retry_' . $form_id;
	}

	/**
	 * Parks the retry handle for a form submitted without AJAX.
	 *
	 * The AJAX path hands the browser the entry and its key in the rejection
	 * payload, and the browser writes them back onto the form. A page-reload
	 * submission has no such moment: the response is a redirect, and the form is
	 * rendered fresh by a later request that knows nothing about the attempt. So
	 * the handle is stored where that later request can find it.
	 *
	 * A cookie rather than a transient because the next request has to be
	 * identifiable as the same visitor, and there is nothing else that identifies
	 * them — the entry belongs to whoever created it, which is exactly what a
	 * cookie expresses. HttpOnly: only PHP ever reads this, so script has no
	 * business seeing the key, which makes it a tighter home for the secret than
	 * the hidden input the AJAX path uses.
	 *
	 * Runs before the redirect is issued, so headers have not been sent.
	 *
	 * @param int    $form_id  Form ID.
	 * @param int    $entry_id Entry the failed attempt left behind.
	 * @param string $key      That entry's submission key.
	 * @return void
	 */
	private function store_retry_cookie( int $form_id, int $entry_id, string $key ): void {
		if ( headers_sent() || $entry_id <= 0 || '' === $key ) {
			return;
		}

		setcookie(
			$this->retry_cookie_name( $form_id ),
			$entry_id . ':' . $key,
			array(
				// Long enough to correct a card, short enough that an abandoned
				// attempt stops being offered for reuse.
				'expires'  => time() + ( 30 * MINUTE_IN_SECONDS ),
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * The retry handle parked by a previous page-reload attempt, as form fields.
	 *
	 * Shape-checked but not trusted: these are re-verified on submission by
	 * reuse_pending_entry(), which requires the entry to belong to this form, to
	 * still be unpaid, and its submission key to match. A forged or stale cookie
	 * therefore buys nothing — the worst it can do is be ignored.
	 *
	 * @param int $form_id Form ID.
	 * @return array<string, string> Field name → value, empty when there is none.
	 */
	private function read_retry_cookie( int $form_id ): array {
		$name = $this->retry_cookie_name( $form_id );

		if ( empty( $_COOKIE[ $name ] ) ) {
			return array();
		}

		$raw = sanitize_text_field( wp_unslash( (string) $_COOKIE[ $name ] ) );

		// A real entry ID and a hex submission key, nothing else. Entry 0 is not a
		// row, so it is refused here rather than being carried to the database only
		// to be rejected there.
		if ( ! preg_match( '/^([1-9]\d*):([a-f0-9]{32,128})$/i', $raw, $m ) ) {
			return array();
		}

		return array(
			'boldform_pending_entry' => $m[1],
			'boldform_pending_key'   => $m[2],
		);
	}

	/**
	 * Renders the parked retry handle as hidden inputs.
	 *
	 * @param int $form_id Form ID.
	 * @return string
	 */
	private function render_retry_fields( int $form_id ): string {
		$html = '';

		foreach ( $this->read_retry_cookie( $form_id ) as $name => $value ) {
			$html .= sprintf(
				'<input type="hidden" name="%1$s" value="%2$s">',
				esc_attr( $name ),
				esc_attr( $value )
			);
		}

		return $html;
	}

	/**
	 * Attaches the retry handle to a rejected submission.
	 *
	 * Only a payment failure leaves one. A submission rejected for any other
	 * reason never created an entry, so there is nothing to retry against and the
	 * error payload is passed through untouched.
	 *
	 * @param array<string, mixed> $payload Response payload.
	 * @return array<string, mixed>
	 */
	public function attach_retry_handle( array $payload ): array {
		if ( null === $this->retry_handle ) {
			return $payload;
		}

		$payload['appendFields'] = $this->retry_handle;
		$this->retry_handle      = null;

		return $payload;
	}

	/**
	 * The per-entry random key Core writes on insert, used to bind the finalize
	 * call to the entry it belongs to.
	 *
	 * @param int $entry_id Entry ID.
	 * @return string Submission key, or '' when the entry is gone.
	 */
	private function get_entry_submission_key( int $entry_id ): string {
		global $wpdb;

		$table = boldform()->get_entries_table_name();

		return (string) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( "SELECT submission_key FROM {$table} WHERE id = %d", $entry_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Reuses the entry a previous, unpaid attempt already created.
	 *
	 * Without this, every failed card attempt leaves another abandoned pending
	 * entry: the customer corrects something, submits again, and a fresh row is
	 * inserted while the old one lingers forever.
	 *
	 * Ownership is proved the same way as everywhere else in this flow — the
	 * entry's own submission key, which only the browser that created it was ever
	 * given. The form must match too, and the row must still be unpaid: an entry
	 * that is already `paid` is never touched, so this cannot be used to rewrite a
	 * completed order.
	 *
	 * @param array<string, mixed>                $request    Raw request payload.
	 * @param int                                 $form_id    Form ID.
	 * @param array<string, array<string, mixed>> $entry_data Freshly validated entry data.
	 * @return int Reused entry ID, or 0 when there is nothing to reuse.
	 */
	private function reuse_pending_entry( array $request, int $form_id, array $entry_data ): int {
		global $wpdb;

		$entry_id = isset( $request['boldform_pending_entry'] ) ? absint( $request['boldform_pending_entry'] ) : 0;
		$key      = isset( $request['boldform_pending_key'] ) ? sanitize_text_field( (string) $request['boldform_pending_key'] ) : '';

		if ( $entry_id <= 0 || '' === $key ) {
			return 0;
		}

		$table = boldform()->get_entries_table_name();

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT id, form_id, submission_key, payment_status FROM `{$table}` WHERE id = %d", $entry_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		if ( ! $row || (int) $row['form_id'] !== $form_id ) {
			return 0;
		}

		if ( ! hash_equals( (string) $row['submission_key'], $key ) ) {
			return 0;
		}

		// Only an attempt that never completed. `paid` is excluded deliberately.
		if ( ! in_array( (string) $row['payment_status'], array( 'pending', 'failed' ), true ) ) {
			return 0;
		}

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$table,
			array(
				'entry_data_json' => (string) wp_json_encode( $entry_data ),
				'payment_status'  => 'pending',
			),
			array( 'id' => $entry_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		return $entry_id;
	}

	/**
	 * Loads the payment-pill stylesheet, on the Entries list screen only.
	 *
	 * @return void
	 */
	public function enqueue_entries_list_assets(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen detection.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen detection.
		$is_detail = isset( $_GET['entry_id'] );

		if ( 'boldform-entries' !== $page || $is_detail ) {
			return;
		}

		$css_path = BOLDFORM_EXT_PATH . 'modules/payments/assets/payments-list.css';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : BOLDFORM_EXT_VERSION;

		wp_enqueue_style(
			'boldform-ext-payments-list',
			BOLDFORM_EXT_URL . 'modules/payments/assets/payments-list.css',
			array(),
			$css_ver
		);
	}

	/**
	 * Adds payment_status to the columns selected for each entries-list row.
	 *
	 * @param string[] $columns Extra columns.
	 * @return string[]
	 */
	public function add_payment_list_column( $columns ): array {
		$columns[] = 'payment_status';

		return (array) $columns;
	}

	/**
	 * Appends a payment badge after the base status badge in each list row.
	 *
	 * Only entries that carry a payment status get one — a NULL column means the
	 * form never took payment, and those rows stay exactly as they were.
	 *
	 * @param string $html  Existing extra HTML.
	 * @param object $entry Entry row (carries payment_status via add_payment_list_column).
	 * @return string
	 */
	public function render_payment_badge( $html, $entry ): string {
		$status = isset( $entry->payment_status ) ? (string) $entry->payment_status : '';

		$labels = array(
			'paid'    => __( 'Paid', 'boldform' ),
			'pending' => __( 'Awaiting payment', 'boldform' ),
			'failed'  => __( 'Payment failed', 'boldform' ),
		);

		if ( ! isset( $labels[ $status ] ) ) {
			return (string) $html;
		}

		return $html . ' <span class="bfp-pay-pill bfp-pay-pill--' . esc_attr( $status ) . '">' . esc_html( $labels[ $status ] ) . '</span>';
	}

	/**
	 * Loads an entry that is awaiting payment, proving the caller owns it.
	 *
	 * The submission key is the proof. It is a per-entry random hash the browser
	 * only ever receives in the response to its own submission, so a caller can
	 * only act on an entry it just created. Requiring `pending` on top of that
	 * means the same call cannot be replayed against an entry that is already
	 * paid, failed, or was never awaiting payment at all.
	 *
	 * @param int    $entry_id Entry ID.
	 * @param string $key      Submission key posted by the browser.
	 * @return array<string, mixed>|null Row plus decoded entry_data, or null.
	 */
	private function get_pending_entry( int $entry_id, string $key ): ?array {
		global $wpdb;

		if ( $entry_id <= 0 || '' === $key ) {
			return null;
		}

		$table = boldform()->get_entries_table_name();

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT id, form_id, submission_key, payment_status, entry_data_json FROM `{$table}` WHERE id = %d", $entry_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		// hash_equals, not ==: this is a secret being compared against attacker-
		// supplied input.
		if ( ! $row || ! hash_equals( (string) $row['submission_key'], $key ) ) {
			return null;
		}

		if ( 'pending' !== (string) $row['payment_status'] ) {
			return null;
		}

		$entry_data = json_decode( (string) $row['entry_data_json'], true );

		$row['entry_data'] = is_array( $entry_data ) ? $entry_data : array();

		return $row;
	}

	/**
	 * A form's decoded settings.
	 *
	 * @param int $form_id Form ID.
	 * @return array<string, mixed>
	 */
	private function get_form_settings( int $form_id ): array {
		global $wpdb;

		$table = boldform()->get_forms_table_name();

		$json = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT settings_json FROM `{$table}` WHERE id = %d", $form_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		$settings = json_decode( (string) $json, true );

		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Completes a payment the gateway interrupted mid-submission.
	 *
	 * Reached only after a 3-D Secure challenge. The submission itself is long
	 * done — validated, entry saved, amount settled — and all that remains is to
	 * check with the gateway that the cardholder passed, then release the entry
	 * and the notifications held behind it.
	 *
	 * Nothing here trusts the browser with anything that matters: the amount is
	 * recalculated from the SAVED entry, and whether the payment succeeded is
	 * re-read from the gateway rather than taken from the report.
	 *
	 * Succeeds exactly once per entry: get_pending_entry() requires `pending`
	 * status, and the transaction replay guard catches a token reused across
	 * entries.
	 *
	 * @return void
	 */
	public function ajax_confirm_payment(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below, once the entry tells us which form's nonce applies.
		$entry_id   = isset( $_POST['entry_id'] ) ? absint( $_POST['entry_id'] ) : 0;
		$key        = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$nonce      = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$gateway_id = isset( $_POST['gateway'] ) ? sanitize_key( wp_unslash( $_POST['gateway'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$entry = $this->get_pending_entry( $entry_id, $key );

		if ( null === $entry ) {
			wp_send_json_error( array( 'message' => __( 'This submission is no longer awaiting payment.', 'boldform' ) ), 400 );
		}

		$form_id = (int) $entry['form_id'];

		if ( ! wp_verify_nonce( $nonce, 'boldform_payment_' . $form_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'boldform' ) ), 403 );
		}

		$global  = BoldForm_Ext_Payment_Settings::get();
		$gateway = $this->require_available_gateway( $gateway_id, $global );

		$fields     = $this->get_all_fields_from_form_id( $form_id );
		$flat_entry = $this->flatten_entry_data( $entry['entry_data'] );
		$amount     = BoldForm_Ext_Payment_Calculator::calculate( $fields, $flat_entry );

		if ( $amount <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Order total must be greater than zero.', 'boldform' ) ), 400 );
		}

		$settings      = $this->get_form_settings( $form_id );
		$order_summary = BoldForm_Ext_Payment_Calculator::find_order_summary_field( $fields );

		// The gateway reads its own token out of this and sanitizes it; the amount
		// it must match is the one calculated above, not anything in here.
		$request = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified above; each gateway sanitizes the fields it reads.

		$result = $gateway->process_payment(
			$form_id,
			$entry_id,
			$flat_entry,
			$order_summary ?? array(),
			$settings,
			$global,
			$request,
			$amount
		);

		if ( ! $result['success'] ) {
			// Left as failed, not deleted: the entry is a record of a real attempt,
			// and the customer may retry against it.
			$this->update_entry_payment_status( $entry_id, 'failed' );
			wp_send_json_error( array( 'message' => $result['message'] ?: __( 'Payment could not be verified.', 'boldform' ) ), 400 );
		}

		$transaction_id = (string) $result['transaction_id'];

		if ( $this->transaction_exists( $gateway->get_id(), $transaction_id ) ) {
			wp_send_json_error( array( 'message' => __( 'This payment has already been processed.', 'boldform' ) ), 400 );
		}

		$this->record_successful_payment( $entry_id, $form_id, $gateway->get_id(), $transaction_id, $amount, $global );

		// Shaped like Core's own success payload so the browser can hand it
		// straight to window.boldformCompleteSubmission().
		$redirect_url = ! empty( $settings['enable_redirect'] ) && ! empty( $settings['redirect_url'] )
			? $settings['redirect_url']
			: '';

		wp_send_json_success(
			array(
				'message'     => wp_kses_post( (string) ( $settings['thank_you_message'] ?? '' ) ),
				'redirectUrl' => esc_url_raw( (string) $redirect_url ),
			)
		);
	}

	/**
	 * Releases everything held back while an entry was unpaid: fires the
	 * boldform_entry_created action (driving webhooks and CRM integrations) and
	 * sends the notification emails.
	 *
	 * May run in the submission request itself, in the 3-D Secure follow-up, or in
	 * a PayPal return — so the entry data and form settings are always reloaded
	 * from the database rather than assumed to be in scope.
	 *
	 * @param int $entry_id Entry ID.
	 * @param int $form_id  Form ID.
	 * @return void
	 */
	public function finalize_deferred_entry( int $entry_id, int $form_id ): void {
		global $wpdb;

		$forms_table   = boldform()->get_forms_table_name();
		$entries_table = boldform()->get_entries_table_name();

		$form  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$forms_table}` WHERE id = %d", $form_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$entry = $wpdb->get_row( $wpdb->prepare( "SELECT entry_data_json FROM `{$entries_table}` WHERE id = %d", $entry_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $form || ! $entry ) {
			return;
		}

		$settings   = json_decode( (string) $form->settings_json, true );
		$entry_data = json_decode( (string) $entry->entry_data_json, true );

		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		if ( ! is_array( $entry_data ) ) {
			return;
		}

		// Run the post-save side effects that were deferred while the payment was
		// outstanding: webhooks and CRM integrations listen to this action.
		do_action( 'boldform_entry_created', $entry_id, $form_id, $entry_data, $settings );

		// Send the standard notification emails for the now-paid entry.
		if ( function_exists( 'boldform' ) ) {
			$core = boldform();

			if ( is_object( $core ) && method_exists( $core, 'get_email_handler' ) ) {
				$core->get_email_handler()->send_notifications( $form, $settings, $entry_data );
			}
		}
	}

	/**
	 * Flattens Core's entry_data ([ field_id => [ label, type, value ] ]) into the
	 * scalar [ field_id => value ] shape the calculator expects.
	 *
	 * @param array<string, mixed> $entry_data Entry data.
	 * @return array<string, mixed>
	 */
	private function flatten_entry_data( array $entry_data ): array {
		$flat = array();

		foreach ( $entry_data as $fid => $record ) {
			$flat[ $fid ] = ( is_array( $record ) && array_key_exists( 'value', $record ) ) ? $record['value'] : $record;
		}

		return $flat;
	}

	/**
	 * Whether a paid transaction already exists for a gateway transaction ID.
	 *
	 * @param string $gateway        Gateway ID.
	 * @param string $transaction_id Gateway transaction/intent/order ID.
	 * @return bool
	 */
	private function transaction_exists( string $gateway, string $transaction_id ): bool {
		if ( '' === $transaction_id ) {
			return false;
		}

		global $wpdb;

		$table = $wpdb->prefix . 'boldform_payment_transactions';

		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT id FROM `{$table}` WHERE gateway = %s AND transaction_id = %s AND status = 'paid' LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$gateway,
				$transaction_id
			)
		);

		return ! empty( $found );
	}

	// ── PayPal Return / Cancel Handlers ───────────────────────────────────────

	/**
	 * Proxy: routes PayPal return redirect to the gateway handler.
	 *
	 * Deliberately NOT gated on availability. This lands a buyer who has already
	 * approved a payment; refusing because the admin switched PayPal off in the
	 * meantime would strand a real order mid-flight, taking the money without
	 * recording the entry. The handler does its own nonce and pending-record
	 * checks, which are the protections that matter here.
	 *
	 * @return void
	 */
	public function handle_paypal_return(): void {
		$gateway = $this->registry->get( 'paypal' );

		if ( $gateway instanceof BoldForm_Ext_Gateway_PayPal ) {
			$gateway->handle_return();
		}
	}

	/**
	 * Proxy: routes PayPal cancel redirect to the gateway handler.
	 *
	 * @return void
	 */
	public function handle_paypal_cancel(): void {
		$gateway = $this->registry->get( 'paypal' );

		if ( $gateway instanceof BoldForm_Ext_Gateway_PayPal ) {
			$gateway->handle_cancel();
		}
	}

	/**
	 * Creates a PayPal order for the Smart Buttons flow and returns its ID.
	 *
	 * Called from the buttons handler's createOrder callback. The amount is
	 * recomputed server-side from the posted field values (never trusted from the
	 * client), so the order total is authoritative. The order is then approved in
	 * the in-context popup and captured on form re-submit (after validation).
	 *
	 * @return void
	 */
	public function ajax_paypal_create_order(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below.
		$form_id = isset( $_POST['form_id'] ) ? absint( $_POST['form_id'] ) : 0;
		$nonce   = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';

		if ( ! $form_id || ! wp_verify_nonce( $nonce, 'boldform_payment_' . $form_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'boldform' ) ), 403 );
		}

		$fields = $this->get_all_fields_from_form_id( $form_id );

		if ( empty( $fields ) || ! BoldForm_Ext_Payment_Calculator::has_payment_fields( $fields ) ) {
			wp_send_json_error( array( 'message' => __( 'Payment field not found.', 'boldform' ) ), 400 );
		}

		$global = BoldForm_Ext_Payment_Settings::get();

		// Availability gate: registered, switched on, and configured. Previously
		// this checked credentials only, so an order could still be created for a
		// gateway the admin had switched off.
		$gateway = $this->require_available_gateway( 'paypal', $global );

		// Entry-bound: the submission has already been validated and saved as
		// pending, so price the order from the SAVED entry. The browser names the
		// entry and proves it owns it; it cannot influence the amount.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
		$bound_entry_id = isset( $_POST['entry_id'] ) ? absint( $_POST['entry_id'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
		$bound_key   = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		$bound_entry = $bound_entry_id ? $this->get_pending_entry( $bound_entry_id, $bound_key ) : null;

		if ( $bound_entry_id && null === $bound_entry ) {
			wp_send_json_error( array( 'message' => __( 'This submission is no longer awaiting payment.', 'boldform' ) ), 400 );
		}

		$entry_data = null !== $bound_entry
			? $this->flatten_entry_data( $bound_entry['entry_data'] )
			: $this->extract_entry_data_from_post();

		// Validate before creating the order, so the buyer is never shown a PayPal
		// approval popup for an amount the submission would go on to reject. On the
		// entry-bound path this has already passed at submission time; it is cheap
		// and keeps the unbound path (and any future caller) honest.
		$amount_error = BoldForm_Ext_Payment_Calculator::validate_amount_fields( $fields, $entry_data );

		if ( '' !== $amount_error ) {
			wp_send_json_error( array( 'message' => $amount_error ), 400 );
		}

		$amount = BoldForm_Ext_Payment_Calculator::calculate( $fields, $entry_data );

		if ( $amount <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Order total must be greater than zero.', 'boldform' ) ), 400 );
		}

		$currency = strtoupper( $global['currency'] ?? 'USD' );
		$desc     = __( 'Form Payment', 'boldform' );

		$order_summary = BoldForm_Ext_Payment_Calculator::find_order_summary_field( $fields );
		if ( $order_summary && ! empty( $order_summary['label'] ) ) {
			$desc = $order_summary['label'];
		}

		// $for_sdk = true → bare order (no redirect experience_context) for the JS SDK.
		$order = $gateway->create_order( $amount, $currency, $desc, $global, '', '', true );

		if ( is_wp_error( $order ) ) {
			wp_send_json_error( array( 'message' => $order->get_error_message() ), 500 );
		}

		wp_send_json_success( array( 'orderId' => $order['id'] ?? '' ) );
	}

	// ── Utilities ─────────────────────────────────────────────────────────────

	/**
	 * Decides which gateway handles this request.
	 *
	 * Order of preference:
	 *  1. The gateway the customer chose, if the request names one — but only
	 *     after checking it against the registry. A submitted ID is a claim, not
	 *     an instruction: naming a gateway that is switched off, or that has no
	 *     credentials, resolves to nothing rather than to that gateway.
	 *  2. The legacy per-form setting, for forms saved before multi-gateway — and
	 *     only if that gateway is still available. No new per-form configuration
	 *     is exposed; this exists purely so those forms keep working.
	 *  3. The first available gateway in registration order.
	 *
	 * Returns null when nothing can charge, which callers treat as "no payment
	 * possible" rather than "no payment needed".
	 *
	 * @param array<string, mixed> $request       Raw request payload.
	 * @param array<string, mixed> $form_settings Per-form settings.
	 * @return BoldForm_Ext_Payment_Gateway_Interface|null
	 */
	private function resolve_gateway( array $request, array $form_settings ): ?BoldForm_Ext_Payment_Gateway_Interface {
		$global = BoldForm_Ext_Payment_Settings::get();

		$requested = isset( $request[ self::GATEWAY_REQUEST_KEY ] )
			? sanitize_key( (string) $request[ self::GATEWAY_REQUEST_KEY ] )
			: '';

		if ( '' !== $requested ) {
			// Never fall through to a different gateway when the customer named
			// one: charging through anything other than what they chose is worse
			// than refusing. An unavailable choice is an error, not a hint.
			return $this->registry->is_available( $requested, $global )
				? $this->registry->get( $requested )
				: null;
		}

		$legacy = isset( $form_settings['payment_gateway'] ) ? sanitize_key( (string) $form_settings['payment_gateway'] ) : '';

		if ( '' !== $legacy && $this->registry->is_available( $legacy, $global ) ) {
			return $this->registry->get( $legacy );
		}

		return $this->registry->get_default( $global );
	}

	/**
	 * Gateways that may take a payment right now, in selector order.
	 *
	 * @return array<string, BoldForm_Ext_Payment_Gateway_Interface>
	 */
	private function get_available_gateways(): array {
		return $this->registry->available();
	}

	/**
	 * Returns a gateway only if it may take a payment right now, otherwise ends
	 * the AJAX request with an error.
	 *
	 * Every endpoint that can create or advance a payment calls this, so a gateway
	 * that is unregistered, switched off or missing credentials cannot be reached
	 * by any route — the browser, a crafted AJAX call, or anything else. The
	 * render path is not a security boundary and was never meant to be one.
	 *
	 * @param string               $gateway_id Gateway ID.
	 * @param array<string, mixed> $global     Global payment settings.
	 * @return BoldForm_Ext_Payment_Gateway_Interface
	 */
	private function require_available_gateway( string $gateway_id, array $global ): BoldForm_Ext_Payment_Gateway_Interface {
		if ( ! $this->registry->is_available( $gateway_id, $global ) ) {
			// Deliberately one message for all three failures: whether a gateway is
			// merely switched off or has no keys is not the caller's business.
			wp_send_json_error( array( 'message' => __( 'That payment method is not available.', 'boldform' ) ), 400 );
		}

		$gateway = $this->registry->get( $gateway_id );

		// is_available() already proved this is non-null; the guard is here so the
		// return type holds even if the registry is mutated between the two calls.
		if ( null === $gateway ) {
			wp_send_json_error( array( 'message' => __( 'That payment method is not available.', 'boldform' ) ), 400 );
		}

		return $gateway;
	}

	/**
	 * Extracts and sanitizes entry data from $_POST['field_values'].
	 *
	 * Strips the "boldform_" field-name prefix so keys match the bare field IDs
	 * used by the calculator (Core renders every control as name="boldform_<id>").
	 *
	 * @return array<string, mixed>
	 */
	private function extract_entry_data_from_post(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- caller verifies nonce.
		$submitted  = isset( $_POST['field_values'] ) ? (array) $_POST['field_values'] : array();
		$entry_data = array();

		foreach ( $submitted as $name => $val ) {
			$key = sanitize_key( (string) $name );
			$key = 0 === strpos( $key, 'boldform_' ) ? substr( $key, 9 ) : $key;
			$entry_data[ $key ] = is_array( $val )
				? array_map( 'sanitize_text_field', $val )
				: sanitize_text_field( (string) $val );
		}

		return $entry_data;
	}

	/**
	 * Loads all fields for a given form ID from the DB.
	 *
	 * @param int $form_id Form ID.
	 * @return array<int, array<string, mixed>>
	 */
	private function get_all_fields_from_form_id( int $form_id ): array {
		global $wpdb;
		$table = esc_sql( boldform()->get_forms_table_name() );
		$form  = $wpdb->get_row( $wpdb->prepare( "SELECT fields_json FROM `{$table}` WHERE id = %d AND status = 'publish'", $form_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $form ) {
			return array();
		}

		return $this->flatten_fields( json_decode( (string) $form->fields_json, true ) );
	}

	/**
	 * Flattens a row/column structure into a flat field list.
	 *
	 * @param mixed $decoded Decoded fields_json.
	 * @return array<int, array<string, mixed>>
	 */
	private function flatten_fields( $decoded ): array {
		if ( ! is_array( $decoded ) || empty( $decoded['rows'] ) ) {
			return array();
		}

		$fields = array();

		foreach ( $decoded['rows'] as $row ) {
			if ( empty( $row['columns'] ) ) {
				continue;
			}
			foreach ( $row['columns'] as $col ) {
				if ( ! empty( $col['fields'] ) ) {
					$fields = array_merge( $fields, $col['fields'] );
				}
			}
		}

		return $fields;
	}

	/**
	 * Saves a payment transaction record to the DB.
	 *
	 * @param array<string, mixed> $data Transaction data.
	 * @return int Inserted transaction ID, or 0 on failure.
	 */
	public function save_transaction( array $data ): int {
		global $wpdb;

		$table = $wpdb->prefix . 'boldform_payment_transactions';

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$table,
			array(
				'entry_id'       => isset( $data['entry_id'] ) ? (int) $data['entry_id'] : 0,
				'form_id'        => isset( $data['form_id'] ) ? (int) $data['form_id'] : 0,
				'gateway'        => isset( $data['gateway'] ) ? sanitize_key( (string) $data['gateway'] ) : '',
				'amount'         => isset( $data['amount'] ) ? (float) $data['amount'] : 0,
				'currency'       => isset( $data['currency'] ) ? strtoupper( sanitize_text_field( (string) $data['currency'] ) ) : 'USD',
				'status'         => isset( $data['status'] ) ? sanitize_key( (string) $data['status'] ) : 'pending',
				'transaction_id' => isset( $data['transaction_id'] ) ? sanitize_text_field( (string) $data['transaction_id'] ) : '',
			),
			array( '%d', '%d', '%s', '%f', '%s', '%s', '%s' )
		);

		return false !== $inserted ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Updates the payment_status column on an entry row.
	 *
	 * @param int    $entry_id Entry ID.
	 * @param string $status   Payment status (paid, failed, pending, refunded).
	 * @return void
	 */
	public function update_entry_payment_status( int $entry_id, string $status ): void {
		global $wpdb;

		$table = boldform()->get_entries_table_name();

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$table,
			array( 'payment_status' => sanitize_key( $status ) ),
			array( 'id' => $entry_id ),
			array( '%s' ),
			array( '%d' )
		);
	}
}
