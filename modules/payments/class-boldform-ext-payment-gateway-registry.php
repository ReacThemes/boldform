<?php
/**
 * Payment gateway registry.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Holds every known payment gateway and answers which of them may take money
 * right now.
 *
 * The registry exists so the payment flow never has to name a gateway. Code asks
 * "which gateways are available", "is this ID available", "what is the default" —
 * and a gateway added later answers those questions the same way Stripe and
 * PayPal do, without the payment controller changing.
 *
 * Three states, deliberately distinct:
 *  - registered : the gateway's class is loaded and knows how to charge.
 *  - enabled    : the admin switched it on. Several may be on at once.
 *  - available  : enabled AND holding valid credentials — the only state in
 *                 which a payment may be created.
 */
class BoldForm_Ext_Payment_Gateway_Registry {

	/**
	 * Singleton instance.
	 *
	 * @var BoldForm_Ext_Payment_Gateway_Registry|null
	 */
	private static $instance = null;

	/**
	 * Registered gateways, keyed by ID, in registration order.
	 *
	 * Order is meaningful: it decides which gateway is selected by default when
	 * several are available, and the order the selector will list them in.
	 *
	 * @var array<string, BoldForm_Ext_Payment_Gateway_Interface>
	 */
	private $gateways = array();

	/**
	 * Whether the registration filter has run.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Returns the shared registry.
	 *
	 * @return BoldForm_Ext_Payment_Gateway_Registry
	 */
	public static function instance(): BoldForm_Ext_Payment_Gateway_Registry {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Registers the built-in gateways and opens registration to add-ons.
	 *
	 * Safe to call more than once; the filter runs only on the first call.
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;

		$this->register( new BoldForm_Ext_Gateway_Stripe() );
		$this->register( new BoldForm_Ext_Gateway_PayPal() );

		/**
		 * Register additional payment gateways.
		 *
		 * Add-ons call $registry->register( $gateway ) with an object implementing
		 * BoldForm_Ext_Payment_Gateway_Interface. Registration order is the order
		 * the customer-facing selector lists them in, and the first available
		 * gateway is the default selection.
		 *
		 * @param BoldForm_Ext_Payment_Gateway_Registry $registry The registry.
		 */
		do_action( 'boldform_ext_register_payment_gateways', $this );
	}

	/**
	 * Adds a gateway. A duplicate ID replaces the earlier registration but keeps
	 * its position, so an add-on can override a built-in without reordering the
	 * selector.
	 *
	 * @param BoldForm_Ext_Payment_Gateway_Interface $gateway Gateway instance.
	 * @return void
	 */
	public function register( BoldForm_Ext_Payment_Gateway_Interface $gateway ): void {
		$id = $gateway->get_id();

		if ( '' === $id ) {
			return;
		}

		$this->gateways[ $id ] = $gateway;
	}

	/**
	 * Returns a registered gateway by ID, or null.
	 *
	 * Being registered says nothing about whether it may charge — check
	 * is_available() before creating a payment.
	 *
	 * @param string $id Gateway ID.
	 * @return BoldForm_Ext_Payment_Gateway_Interface|null
	 */
	public function get( string $id ): ?BoldForm_Ext_Payment_Gateway_Interface {
		$this->boot();

		return $this->gateways[ $id ] ?? null;
	}

	/**
	 * Every registered gateway, keyed by ID, in registration order.
	 *
	 * @return array<string, BoldForm_Ext_Payment_Gateway_Interface>
	 */
	public function all(): array {
		$this->boot();

		return $this->gateways;
	}

	/**
	 * Registered gateway IDs, in registration order.
	 *
	 * @return array<int, string>
	 */
	public function get_ids(): array {
		return array_keys( $this->all() );
	}

	/**
	 * Gateways the admin has switched on, whether or not their keys are present.
	 *
	 * Use this to tell an admin "PayPal is on but has no credentials"; use
	 * available() for anything that leads to a charge.
	 *
	 * @param array<string, mixed>|null $global_settings Settings, or null to load them.
	 * @return array<string, BoldForm_Ext_Payment_Gateway_Interface>
	 */
	public function enabled( ?array $global_settings = null ): array {
		$global = null === $global_settings ? BoldForm_Ext_Payment_Settings::get() : $global_settings;

		return array_filter(
			$this->all(),
			static function ( $gateway ) use ( $global ) {
				return BoldForm_Ext_Payment_Settings::is_gateway_enabled( $gateway->get_id(), $global );
			}
		);
	}

	/**
	 * Gateways that may actually take a payment: switched on AND configured.
	 *
	 * This is the single test every payment path gates on — render, the AJAX
	 * endpoints, and submission alike — so a gateway can never be reached by one
	 * route after being switched off in another.
	 *
	 * @param array<string, mixed>|null $global_settings Settings, or null to load them.
	 * @return array<string, BoldForm_Ext_Payment_Gateway_Interface>
	 */
	public function available( ?array $global_settings = null ): array {
		$global = null === $global_settings ? BoldForm_Ext_Payment_Settings::get() : $global_settings;

		return array_filter(
			$this->enabled( $global ),
			static function ( $gateway ) use ( $global ) {
				return $gateway->is_configured( $global );
			}
		);
	}

	/**
	 * Whether a gateway ID is registered, enabled and configured.
	 *
	 * @param string                    $id              Gateway ID.
	 * @param array<string, mixed>|null $global_settings Settings, or null to load them.
	 * @return bool
	 */
	public function is_available( string $id, ?array $global_settings = null ): bool {
		return array_key_exists( $id, $this->available( $global_settings ) );
	}

	/**
	 * The gateway to use when the customer has not chosen one — the first
	 * available in registration order.
	 *
	 * @param array<string, mixed>|null $global_settings Settings, or null to load them.
	 * @return BoldForm_Ext_Payment_Gateway_Interface|null
	 */
	public function get_default( ?array $global_settings = null ): ?BoldForm_Ext_Payment_Gateway_Interface {
		$available = $this->available( $global_settings );

		return empty( $available ) ? null : reset( $available );
	}
}
