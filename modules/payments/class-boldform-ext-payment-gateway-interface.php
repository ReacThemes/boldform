<?php
/**
 * Payment gateway interface.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every payment gateway must implement this contract.
 */
interface BoldForm_Ext_Payment_Gateway_Interface {

	/**
	 * Unique gateway identifier slug (e.g. 'paypal', 'stripe').
	 *
	 * @return string
	 */
	public function get_id(): string;

	/**
	 * Human-readable gateway label.
	 *
	 * @return string
	 */
	public function get_label(): string;

	/**
	 * One short line describing how the customer pays, shown under the label in
	 * the payment-method selector (e.g. "Pay securely with card").
	 *
	 * @return string
	 */
	public function get_description(): string;

	/**
	 * Dashicon class for the selector (e.g. 'dashicons-bank').
	 *
	 * A dashicon rather than a brand mark: shipping Stripe and PayPal logos means
	 * accepting their brand-asset terms, and a neutral glyph keeps a future
	 * gateway from needing artwork before it can register.
	 *
	 * @return string
	 */
	public function get_icon(): string;

	/**
	 * Whether paying with this gateway sends the customer off-site and completes
	 * on their return, rather than finishing in the page.
	 *
	 * This is what decides whether the entry is saved as pending and its
	 * notifications deferred until capture. It is a capability, not an identity:
	 * asking "does this gateway redirect" lets a future redirect gateway work
	 * without the submission flow learning its name.
	 *
	 * @return bool
	 */
	public function requires_redirect(): bool;

	/**
	 * Name of the hidden form field carrying this gateway's proof of payment —
	 * the intent ID, order ID or equivalent the browser posts back after the
	 * customer has paid or approved.
	 *
	 * Knowing this generically is what lets the submission flow ask "did this
	 * gateway complete?" without naming any gateway, and lets the payment
	 * controller inject the right field for whichever one the customer picked.
	 *
	 * @return string
	 */
	public function get_approval_token_key(): string;

	/**
	 * Enqueues the scripts this gateway needs on a page that offers it.
	 *
	 * Separate from register_assets(), which only declares them: registration is
	 * cheap and happens for every gateway, while enqueueing happens only for the
	 * gateways a particular form actually offers.
	 *
	 * @return void
	 */
	public function enqueue_assets(): void;

	/**
	 * The gateway's own slice of checkout markup — its card element, its buttons,
	 * whatever it needs mounted.
	 *
	 * The payment controller wraps this in a pane it shows and hides as the
	 * customer switches methods, so this should return only the gateway's own
	 * markup and no selector, heading or wrapper of its own.
	 *
	 * $instance_id, not $form_id, is what any `id` attribute must be built from.
	 * The same form can be placed on a page more than once — a header signup and
	 * the one in the content — and each placement renders this method again. Keyed
	 * on the form ID those copies would share DOM ids, which is invalid markup and
	 * sends every copy's element to whichever one happens to be first in the
	 * document. The instance ID is unique per placement.
	 *
	 * Mark the element the frontend has to find with a class as well: the adapters
	 * locate their mount point by class within their own pane, so they never
	 * depend on an id being unique in the first place.
	 *
	 * @param int    $form_id     Form ID.
	 * @param string $instance_id Unique per placement of this form on the page. Falls back to the form ID when empty.
	 * @return string
	 */
	public function render_checkout_html( int $form_id, string $instance_id = '' ): string;

	/**
	 * Whether the gateway has its API credentials configured.
	 *
	 * @param array<string, mixed> $global_settings Global payment settings from wp_options.
	 * @return bool
	 */
	public function is_configured( array $global_settings ): bool;

	/**
	 * Takes the payment during form submission.
	 *
	 * Called inside the boldform_submission_result filter AFTER the entry has been
	 * validated and saved, which is deliberate: this is where money moves, and it
	 * must never move before there is a record to attach it to. What the browser
	 * posted in $request is proof that a card was collected or a buyer approved —
	 * never proof of payment. $expected_amount is calculated from the saved entry
	 * and is the only amount that may be charged.
	 *
	 * Three shapes of return:
	 *  - Charged:   success true, transaction_id set.
	 *  - Refused:   success false, message explaining why. The caller marks the
	 *               entry failed.
	 *  - Deferred:  success false AND requires_action true, with client_secret —
	 *               the gateway needs the customer to complete a challenge (3-D
	 *               Secure) before the charge lands. No money has moved and the
	 *               entry stays pending; the caller passes client_secret to the
	 *               browser, which completes it and comes back through the
	 *               confirm endpoint. Kept distinct from a refusal so an
	 *               interrupted payment is never mistaken for a declined one.
	 *
	 * A redirect gateway may instead return redirect_url, sending the customer
	 * off-site to approve; its own return handler finalises the entry.
	 *
	 * @param int                                 $form_id        Form ID.
	 * @param int                                 $entry_id       Saved entry ID.
	 * @param array<string, array<string, mixed>> $entry_data     Validated entry data.
	 * @param array<string, mixed>                $payment_field  Payment field definition.
	 * @param array<string, mixed>                $form_settings  Per-form settings.
	 * @param array<string, mixed>                $global_settings Global payment settings.
	 * @param array<string, mixed>                $request        Raw POST payload.
	 * @param float                               $expected_amount Server-authoritative order total (major units). The amount to charge, and what any charge is reconciled against.
	 * @return array{ success: bool, transaction_id: string, message: string, requires_action?: bool, client_secret?: string, redirect_url?: string }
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
	): array;

	/**
	 * Register gateway-specific frontend assets (JS SDKs, CSS).
	 *
	 * Called on wp_enqueue_scripts and boldform_preview_enqueue_assets.
	 *
	 * @param array<string, mixed> $global_settings Global payment settings.
	 * @return void
	 */
	public function register_assets( array $global_settings ): void;

	/**
	 * Data to localize into the frontend payment JS handler.
	 *
	 * @param int                  $form_id        Form ID.
	 * @param array<string, mixed> $payment_field  Payment field definition.
	 * @param array<string, mixed> $form_settings  Per-form settings.
	 * @param array<string, mixed> $global_settings Global payment settings.
	 * @return array<string, mixed>
	 */
	public function get_frontend_data(
		int $form_id,
		array $payment_field,
		array $form_settings,
		array $global_settings
	): array;
}
