<?php
/**
 * Global payment settings manager.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and normalizes global payment settings stored in wp_options.
 */
class BoldForm_Ext_Payment_Settings {

	/** Option key for global payment settings. */
	const OPTION_KEY = 'boldform_ext_payment_settings';

	/**
	 * Returns normalized global payment settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$saved = get_option( self::OPTION_KEY, array() );
		$saved = is_array( $saved ) ? $saved : array();

		$valid_gateways = self::get_known_gateway_ids();
		return array(
			'payment_mode'          => isset( $saved['payment_mode'] ) && 'live' === $saved['payment_mode'] ? 'live' : 'test',
			// Legacy single-gateway value. No longer authoritative — kept so the
			// per-form fallback that predates multi-gateway keeps resolving, and so
			// the migration below has a source to read on sites that never re-saved.
			'payment_gateway'       => isset( $saved['payment_gateway'] ) && in_array( $saved['payment_gateway'], $valid_gateways, true ) ? $saved['payment_gateway'] : '',
			// Authoritative: which gateways the admin has switched on. Normalized on
			// every read, so a site that has not yet run the persisted migration
			// still resolves correctly.
			'enabled_gateways'      => self::normalize_enabled_gateways( $saved ),
			'currency'              => isset( $saved['currency'] ) ? strtoupper( sanitize_text_field( (string) $saved['currency'] ) ) : 'USD',
			// PayPal.
			'paypal_client_id_live' => isset( $saved['paypal_client_id_live'] ) ? sanitize_text_field( (string) $saved['paypal_client_id_live'] ) : '',
			'paypal_secret_live'    => isset( $saved['paypal_secret_live'] ) ? sanitize_text_field( (string) $saved['paypal_secret_live'] ) : '',
			'paypal_client_id_test' => isset( $saved['paypal_client_id_test'] ) ? sanitize_text_field( (string) $saved['paypal_client_id_test'] ) : '',
			'paypal_secret_test'    => isset( $saved['paypal_secret_test'] ) ? sanitize_text_field( (string) $saved['paypal_secret_test'] ) : '',
			// Stripe.
			'stripe_pk_live'        => isset( $saved['stripe_pk_live'] ) ? sanitize_text_field( (string) $saved['stripe_pk_live'] ) : '',
			'stripe_sk_live'        => isset( $saved['stripe_sk_live'] ) ? sanitize_text_field( (string) $saved['stripe_sk_live'] ) : '',
			'stripe_pk_test'        => isset( $saved['stripe_pk_test'] ) ? sanitize_text_field( (string) $saved['stripe_pk_test'] ) : '',
			'stripe_sk_test'        => isset( $saved['stripe_sk_test'] ) ? sanitize_text_field( (string) $saved['stripe_sk_test'] ) : '',
		);
	}

	/**
	 * Saves global payment settings from a POST request.
	 * Call only after capability and nonce checks.
	 *
	 * @param array<string, mixed> $post Raw POST data.
	 * @return void
	 */
	public static function save( array $post ): void {
		$valid_gateways = self::get_known_gateway_ids();

		// Each gateway posts its own checkbox, so several can be on at once. An
		// unchecked box posts nothing, which is why absence means off.
		$enabled = array();
		foreach ( $valid_gateways as $gateway_id ) {
			if ( ! empty( $post[ 'gateway_enabled_' . $gateway_id ] ) ) {
				$enabled[] = $gateway_id;
			}
		}

		$data = array(
			'payment_mode'          => isset( $post['payment_mode'] ) && 'live' === $post['payment_mode'] ? 'live' : 'test',
			// Kept in sync for the legacy per-form fallback: it can only name one
			// gateway, so it points at the first enabled one. Nothing new reads it.
			'payment_gateway'       => $enabled[0] ?? '',
			'enabled_gateways'      => $enabled,
			'currency'              => isset( $post['currency'] ) ? strtoupper( sanitize_text_field( (string) $post['currency'] ) ) : 'USD',
			'paypal_client_id_live' => sanitize_text_field( (string) ( $post['paypal_client_id_live'] ?? '' ) ),
			'paypal_secret_live'    => sanitize_text_field( (string) ( $post['paypal_secret_live'] ?? '' ) ),
			'paypal_client_id_test' => sanitize_text_field( (string) ( $post['paypal_client_id_test'] ?? '' ) ),
			'paypal_secret_test'    => sanitize_text_field( (string) ( $post['paypal_secret_test'] ?? '' ) ),
			'stripe_pk_live'        => sanitize_text_field( (string) ( $post['stripe_pk_live'] ?? '' ) ),
			'stripe_sk_live'        => sanitize_text_field( (string) ( $post['stripe_sk_live'] ?? '' ) ),
			'stripe_pk_test'        => sanitize_text_field( (string) ( $post['stripe_pk_test'] ?? '' ) ),
			'stripe_sk_test'        => sanitize_text_field( (string) ( $post['stripe_sk_test'] ?? '' ) ),
		);

		// Not autoloaded: these gateway settings (incl. secret keys) are only read on
		// the admin settings page, on payment-form render, and during submission — not
		// on every front-end request.
		update_option( self::OPTION_KEY, $data, false );
	}

	/**
	 * Gateway IDs this install knows about.
	 *
	 * Sourced from the registry when it is loaded, so a gateway added later is
	 * accepted by the settings layer without editing this class. Falls back to the
	 * built-in pair for the early-boot calls that happen before modules load.
	 *
	 * @return array<int, string>
	 */
	public static function get_known_gateway_ids(): array {
		if ( class_exists( 'BoldForm_Ext_Payment_Gateway_Registry' ) ) {
			$ids = BoldForm_Ext_Payment_Gateway_Registry::instance()->get_ids();

			if ( ! empty( $ids ) ) {
				return $ids;
			}
		}

		return array( 'stripe', 'paypal' );
	}

	/**
	 * Resolves which gateways are switched on, from either the current
	 * multi-gateway key or the legacy single-gateway one.
	 *
	 * Read-time normalization is what makes the migration safe: a site that has
	 * not yet run (or could not run) the persisted migration still resolves to
	 * exactly the gateway it had before, so behaviour never depends on whether a
	 * database write happened.
	 *
	 * @param array<string, mixed> $saved Raw stored settings.
	 * @return array<int, string>
	 */
	private static function normalize_enabled_gateways( array $saved ): array {
		$known = self::get_known_gateway_ids();

		if ( isset( $saved['enabled_gateways'] ) && is_array( $saved['enabled_gateways'] ) ) {
			// Re-filter against the known list: a gateway whose add-on was removed
			// must not linger as enabled.
			return array_values( array_intersect( $known, array_map( 'strval', $saved['enabled_gateways'] ) ) );
		}

		// Legacy install: one gateway, or none. Never enable both — an existing
		// site must keep collecting payments exactly the way it did yesterday.
		$legacy = isset( $saved['payment_gateway'] ) ? (string) $saved['payment_gateway'] : '';

		return in_array( $legacy, $known, true ) ? array( $legacy ) : array();
	}

	/**
	 * Persists the legacy single-gateway setting as the multi-gateway list, once.
	 *
	 * Idempotent by construction: it writes only when the new key is absent, and
	 * what it writes is exactly what normalize_enabled_gateways() already returns,
	 * so running it twice — or never — produces identical behaviour.
	 *
	 * @return void
	 */
	public static function maybe_migrate(): void {
		$saved = get_option( self::OPTION_KEY, array() );

		// No settings at all: nothing to migrate. Writing here would create an
		// option row for a site that has never configured payments.
		if ( ! is_array( $saved ) || empty( $saved ) ) {
			return;
		}

		if ( isset( $saved['enabled_gateways'] ) && is_array( $saved['enabled_gateways'] ) ) {
			return;
		}

		$saved['enabled_gateways'] = self::normalize_enabled_gateways( $saved );

		update_option( self::OPTION_KEY, $saved, false );
	}

	/**
	 * Whether a gateway is switched on in the global settings.
	 *
	 * Enabled is not the same as usable — see the registry's available() for the
	 * enabled-AND-configured test that payment code should gate on.
	 *
	 * @param string                    $gateway_id      Gateway ID.
	 * @param array<string, mixed>|null $global_settings Settings, or null to load them.
	 * @return bool
	 */
	public static function is_gateway_enabled( string $gateway_id, ?array $global_settings = null ): bool {
		$global = null === $global_settings ? self::get() : $global_settings;
		$list   = isset( $global['enabled_gateways'] ) && is_array( $global['enabled_gateways'] ) ? $global['enabled_gateways'] : array();

		return in_array( $gateway_id, $list, true );
	}

	/**
	 * Returns the currency symbol for a given currency code.
	 *
	 * @param string $code ISO currency code.
	 * @return string
	 */
	public static function get_currency_symbol( string $code = '' ): string {
		if ( '' === $code ) {
			$settings = self::get();
			$code     = $settings['currency'];
		}

		$symbols = array(
			'USD' => '$',
			'EUR' => '€',
			'GBP' => '£',
			'AUD' => 'A$',
			'CAD' => 'C$',
			'CHF' => 'CHF',
			'JPY' => '¥',
			'INR' => '₹',
			'SGD' => 'S$',
			'NZD' => 'NZ$',
			'HKD' => 'HK$',
			'SEK' => 'kr',
			'NOK' => 'kr',
			'DKK' => 'kr',
			'MXN' => 'MX$',
			'BRL' => 'R$',
			'ZAR' => 'R',
			'AED' => 'د.إ',
			'SAR' => '﷼',
			'MYR' => 'RM',
			'THB' => '฿',
			'IDR' => 'Rp',
			'PHP' => '₱',
			'PLN' => 'zł',
			'CZK' => 'Kč',
		);

		return $symbols[ strtoupper( $code ) ] ?? $code;
	}

	/**
	 * Returns the list of supported currencies with labels.
	 *
	 * @return array<string, string>
	 */
	public static function get_currencies(): array {
		return array(
			'USD' => 'USD — US Dollar',
			'EUR' => 'EUR — Euro',
			'GBP' => 'GBP — British Pound',
			'AUD' => 'AUD — Australian Dollar',
			'CAD' => 'CAD — Canadian Dollar',
			'CHF' => 'CHF — Swiss Franc',
			'JPY' => 'JPY — Japanese Yen',
			'INR' => 'INR — Indian Rupee',
			'SGD' => 'SGD — Singapore Dollar',
			'NZD' => 'NZD — New Zealand Dollar',
			'HKD' => 'HKD — Hong Kong Dollar',
			'SEK' => 'SEK — Swedish Krona',
			'NOK' => 'NOK — Norwegian Krone',
			'DKK' => 'DKK — Danish Krone',
			'MXN' => 'MXN — Mexican Peso',
			'BRL' => 'BRL — Brazilian Real',
			'ZAR' => 'ZAR — South African Rand',
			'AED' => 'AED — UAE Dirham',
			'SAR' => 'SAR — Saudi Riyal',
			'MYR' => 'MYR — Malaysian Ringgit',
			'THB' => 'THB — Thai Baht',
			'IDR' => 'IDR — Indonesian Rupiah',
			'PHP' => 'PHP — Philippine Peso',
			'PLN' => 'PLN — Polish Zloty',
			'CZK' => 'CZK — Czech Koruna',
		);
	}
}
