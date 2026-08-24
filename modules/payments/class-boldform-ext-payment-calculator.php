<?php
/**
 * Server-side payment total calculator.
 *
 * Never trusts client-submitted amounts. Derives the authoritative total
 * from saved field definitions + submitted selections.
 *
 * Field types:
 *  - product       : admin-defined options (label + price), user picks one
 *  - quantity      : user-entered number (admin min/max/default)
 *  - custom_amount : user-entered amount (admin min/max)
 *  - order_summary : anchor for gateway UI, no price contribution of its own
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BoldForm_Ext_Payment_Calculator {

	/**
	 * Calculates the authoritative grand total.
	 *
	 * Algorithm:
	 *  For each product field:
	 *    price = selected option price (from saved product_options)
	 *    qty   = value of any quantity field linked to this product (default 1)
	 *    subtotal += price * qty
	 *  grand_total = subtotal + sum of all custom_amount fields
	 *
	 * @param array<int, array<string, mixed>>    $fields     Flat field list.
	 * @param array<string, mixed>                $entry_data Submitted values keyed by field ID (no "field_" prefix).
	 * @return float
	 */
	public static function calculate( array $fields, array $entry_data ): float {
		return self::compute_total( $fields, $entry_data );
	}

	/**
	 * Converts a major-unit amount to the smallest currency unit (e.g. cents),
	 * honouring zero-decimal currencies. Single source of truth shared by the
	 * Stripe intent-create path and the capture-time amount reconciliation, so
	 * the two can never disagree.
	 *
	 * @param float  $amount   Amount in major units (e.g. 49.99).
	 * @param string $currency ISO 4217 currency code.
	 * @return int Amount in minor units.
	 */
	public static function to_minor_units( float $amount, string $currency ): int {
		return self::is_zero_decimal_currency( $currency ) ? (int) round( $amount ) : (int) round( $amount * 100 );
	}

	/**
	 * Whether a currency has no minor units (integer-only amounts, e.g. JPY, KRW).
	 * Gateways must format such amounts with no decimal places.
	 *
	 * @param string $currency ISO 4217 currency code.
	 * @return bool
	 */
	public static function is_zero_decimal_currency( string $currency ): bool {
		return in_array(
			strtoupper( $currency ),
			array( 'JPY', 'KRW', 'VND', 'IDR', 'CLP', 'PYG', 'UGX', 'XOF', 'GNF', 'RWF' ),
			true
		);
	}

	/**
	 * Internal authoritative total computation.
	 *
	 * @param array<int, array<string, mixed>> $fields     Flat field list.
	 * @param array<string, mixed>             $entry_data Submitted values keyed by field ID.
	 * @return float
	 */
	private static function compute_total( array $fields, array $entry_data ): float {
		// Index fields by id.
		$indexed = array();
		foreach ( $fields as $f ) {
			if ( isset( $f['id'] ) ) {
				$indexed[ $f['id'] ] = $f;
			}
		}

		// Build quantity map: product_field_id → resolved qty.
		$qty_map = array();
		foreach ( $fields as $f ) {
			if ( ( $f['type'] ?? '' ) === 'quantity' ) {
				$linked = $f['linked_product'] ?? '';
				if ( $linked ) {
					$qty_map[ $linked ] = self::resolve_quantity( $f, $entry_data );
				}
			}
		}

		$total = 0.0;

		// Sum product line items.
		foreach ( $fields as $f ) {
			if ( ( $f['type'] ?? '' ) !== 'product' ) {
				continue;
			}
			$price = self::resolve_product_price( $f, $entry_data );
			$qty   = $qty_map[ $f['id'] ] ?? 1;
			$total += $price * $qty;
		}

		// Sum custom_amount fields.
		foreach ( $fields as $f ) {
			if ( ( $f['type'] ?? '' ) !== 'custom_amount' ) {
				continue;
			}
			$total += self::resolve_custom_amount( $f, $entry_data );
		}

		return round( $total, 2 );
	}

	/**
	 * Resolves the selected product price from entry data.
	 *
	 * Matches the submitted radio/select value (option label) against the
	 * saved product_options array to get the authoritative price.
	 *
	 * @param array<string, mixed> $field      Product field definition.
	 * @param array<string, mixed> $entry_data Submitted entry keyed by field ID.
	 * @return float
	 */
	public static function resolve_product_price( array $field, array $entry_data ): float {
		$field_id = $field['id'] ?? '';
		$opts     = $field['product_options'] ?? array();

		if ( empty( $opts ) ) {
			return 0.0;
		}

		$submitted = isset( $entry_data[ $field_id ] ) ? (string) $entry_data[ $field_id ] : '';

		// Match by option label (value submitted by radio/select).
		foreach ( $opts as $opt ) {
			if ( ( $opt['label'] ?? '' ) === $submitted ) {
				return round( (float) ( $opt['price'] ?? 0 ), 2 );
			}
		}

		// Default to first option.
		return round( (float) ( $opts[0]['price'] ?? 0 ), 2 );
	}

	/**
	 * Resolves the submitted quantity, clamped to field min/max.
	 *
	 * @param array<string, mixed> $field      Quantity field definition.
	 * @param array<string, mixed> $entry_data Submitted entry keyed by field ID.
	 * @return int
	 */
	public static function resolve_quantity( array $field, array $entry_data ): int {
		$field_id = $field['id'] ?? '';
		$default  = isset( $field['qty_default'] ) && '' !== $field['qty_default'] ? (int) $field['qty_default'] : 1;
		$min      = isset( $field['qty_min'] )     && '' !== $field['qty_min']     ? (int) $field['qty_min']     : 1;
		$max      = isset( $field['qty_max'] )     && '' !== $field['qty_max']     ? (int) $field['qty_max']     : PHP_INT_MAX;

		$submitted = isset( $entry_data[ $field_id ] ) ? (int) $entry_data[ $field_id ] : $default;

		return max( $min, min( $max, $submitted ) );
	}

	/**
	 * Resolves the custom_amount field value exactly as the visitor entered it.
	 *
	 * Deliberately does NOT clamp to the admin min/max. This is a payment amount:
	 * substituting a different figure would charge the buyer money they never
	 * agreed to (entering 5 under a $10 minimum used to silently charge $10).
	 * Out-of-range values are rejected by validate_custom_amount() before any
	 * charge is created; this method only reports what was entered.
	 *
	 * An empty, non-numeric or negative entry contributes nothing to the total —
	 * validation, not arithmetic, is what refuses the submission.
	 *
	 * @param array<string, mixed> $field      Custom amount field definition.
	 * @param array<string, mixed> $entry_data Submitted entry keyed by field ID.
	 * @return float
	 */
	public static function resolve_custom_amount( array $field, array $entry_data ): float {
		$field_id = $field['id'] ?? '';

		// A field absent from the payload (e.g. the partial data the Stripe intent
		// endpoint sees on first load) falls back to the configured default, which
		// is normally empty and therefore contributes nothing.
		$raw = array_key_exists( $field_id, $entry_data )
			? $entry_data[ $field_id ]
			: ( $field['amount_default'] ?? '' );

		if ( is_array( $raw ) || ! is_numeric( trim( (string) $raw ) ) ) {
			return 0.0;
		}

		$amount = round( (float) $raw, 2 );

		return $amount > 0 ? $amount : 0.0;
	}

	/**
	 * Whether a custom_amount field has admin-configured minimum/maximum limits.
	 *
	 * Limits are opt-in via the "Set Amount Limits" switch, so amount_min and
	 * amount_max are inert until it is on. A field saved before the switch
	 * existed is treated as having limits when it carries a meaningful minimum or
	 * a maximum, so upgrading never silently drops a configured range.
	 *
	 * @param array<string, mixed> $field Custom amount field definition.
	 * @return bool
	 */
	public static function has_amount_limits( array $field ): bool {
		if ( array_key_exists( 'amount_limits', $field ) ) {
			return ! empty( $field['amount_limits'] );
		}

		// Legacy field (saved before the switch existed): infer from the stored
		// values. amount_min was seeded at 0.00 on every field, so only a positive
		// minimum counts as a deliberate limit.
		$legacy_min = isset( $field['amount_min'] ) && '' !== $field['amount_min'] ? (float) $field['amount_min'] : 0.0;
		$legacy_max = isset( $field['amount_max'] ) && '' !== $field['amount_max'] ? (float) $field['amount_max'] : 0.0;

		return $legacy_min > 0 || $legacy_max > 0;
	}

	/**
	 * Returns the effective minimum for a custom_amount field, or null when none
	 * applies (limits switched off, or no minimum set).
	 *
	 * @param array<string, mixed> $field Custom amount field definition.
	 * @return float|null
	 */
	public static function get_amount_min( array $field ): ?float {
		if ( ! self::has_amount_limits( $field ) || ! isset( $field['amount_min'] ) || '' === $field['amount_min'] ) {
			return null;
		}

		$min = round( (float) $field['amount_min'], 2 );

		return $min > 0 ? $min : null;
	}

	/**
	 * Returns the effective maximum for a custom_amount field, or null when none
	 * applies (limits switched off, or no maximum set).
	 *
	 * @param array<string, mixed> $field Custom amount field definition.
	 * @return float|null
	 */
	public static function get_amount_max( array $field ): ?float {
		if ( ! self::has_amount_limits( $field ) || ! isset( $field['amount_max'] ) || '' === $field['amount_max'] ) {
			return null;
		}

		$max = round( (float) $field['amount_max'], 2 );

		return $max > 0 ? $max : null;
	}

	/**
	 * Validates one custom_amount value. This is the single authoritative rule
	 * set — the submission validator, the Stripe intent endpoint and the PayPal
	 * order endpoint all call it, so a payment can never be created for an amount
	 * the submission would go on to reject.
	 *
	 * An empty value is deferred to the field's own "required" setting, which Core
	 * enforces before this runs. That keeps an optional "or enter your own amount"
	 * field working alongside a Payment Item, while a standalone donation field
	 * (required by default) cannot be left blank.
	 *
	 * @param array<string, mixed> $field Custom amount field definition.
	 * @param mixed                $value Submitted value.
	 * @return string Empty string when valid, otherwise the error message.
	 */
	public static function validate_custom_amount( array $field, $value ): string {
		$label = isset( $field['label'] ) && '' !== $field['label']
			? (string) $field['label']
			: __( 'Amount', 'boldform' );

		if ( is_array( $value ) ) {
			/* translators: %s: field label */
			return sprintf( __( '%s must be a valid amount.', 'boldform' ), $label );
		}

		$raw = trim( (string) $value );

		// Emptiness is the required flag's business, not ours.
		if ( '' === $raw ) {
			return '';
		}

		if ( ! is_numeric( $raw ) ) {
			/* translators: %s: field label */
			return sprintf( __( '%s must be a valid amount.', 'boldform' ), $label );
		}

		$amount = round( (float) $raw, 2 );

		// Zero and negative are never a payment: a field left at 0 must not slip
		// through as a silent free submission.
		if ( $amount <= 0 ) {
			/* translators: %s: field label */
			return sprintf( __( '%s must be greater than zero.', 'boldform' ), $label );
		}

		$min = self::get_amount_min( $field );
		$max = self::get_amount_max( $field );

		if ( null !== $min && $amount < $min ) {
			/* translators: %s: formatted minimum amount, e.g. $10.00 */
			return sprintf( __( 'Amount must be at least %s.', 'boldform' ), self::format_amount( $min ) );
		}

		if ( null !== $max && $amount > $max ) {
			/* translators: %s: formatted maximum amount, e.g. $500.00 */
			return sprintf( __( 'Amount must not exceed %s.', 'boldform' ), self::format_amount( $max ) );
		}

		return '';
	}

	/**
	 * Validates every custom_amount field in a form against submitted values.
	 *
	 * Used by the pre-charge gateway endpoints, which must refuse to create a
	 * payment for an amount the submission validator would reject — otherwise
	 * Stripe would take the money before the server ever saw the entry.
	 *
	 * @param array<int, array<string, mixed>> $fields     Flat field list.
	 * @param array<string, mixed>             $entry_data Submitted values keyed by field ID.
	 * @return string Empty string when every amount is valid, otherwise the first error.
	 */
	public static function validate_amount_fields( array $fields, array $entry_data ): string {
		foreach ( $fields as $field ) {
			if ( ( $field['type'] ?? '' ) !== 'custom_amount' ) {
				continue;
			}

			$error = self::validate_custom_amount( $field, $entry_data[ $field['id'] ?? '' ] ?? '' );

			if ( '' !== $error ) {
				return $error;
			}
		}

		return '';
	}

	/**
	 * Formats an amount with the configured currency symbol, for validation
	 * messages and front-end hints. Never hard-codes a symbol or currency.
	 *
	 * @param float $amount Amount in major units.
	 * @return string
	 */
	public static function format_amount( float $amount ): string {
		$global   = BoldForm_Ext_Payment_Settings::get();
		$currency = isset( $global['currency'] ) ? (string) $global['currency'] : 'USD';
		$symbol   = BoldForm_Ext_Payment_Settings::get_currency_symbol( $currency );
		$decimals = self::is_zero_decimal_currency( $currency ) ? 0 : 2;

		return $symbol . number_format( $amount, $decimals );
	}

	/**
	 * Returns true if any payment-related field exists in the flat field list.
	 *
	 * @param array<int, array<string, mixed>> $fields
	 * @return bool
	 */
	public static function has_payment_fields( array $fields ): bool {
		foreach ( $fields as $f ) {
			if ( in_array( $f['type'] ?? '', array( 'product', 'quantity', 'custom_amount', 'order_summary' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Returns true if the form has at least one field that can actually produce a
	 * charge — a product or a custom amount. Quantity only multiplies a product,
	 * and order_summary is a display anchor, so neither can charge on its own.
	 *
	 * Used to decide whether to render any gateway/checkout UI at all: a form that
	 * can only ever total $0 (e.g. an Order Summary placed with no payment field)
	 * is a free submission and must never spin up a payment gateway or attempt a
	 * $0 charge — the standard "free order" behaviour in WooCommerce, Easy Digital
	 * Downloads, and Fluent Forms.
	 *
	 * @param array<int, array<string, mixed>> $fields
	 * @return bool
	 */
	public static function has_chargeable_fields( array $fields ): bool {
		foreach ( $fields as $f ) {
			if ( in_array( $f['type'] ?? '', array( 'product', 'custom_amount' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Returns the order_summary field if one exists, else null.
	 *
	 * @param array<int, array<string, mixed>> $fields
	 * @return array<string, mixed>|null
	 */
	public static function find_order_summary_field( array $fields ): ?array {
		foreach ( $fields as $f ) {
			if ( ( $f['type'] ?? '' ) === 'order_summary' ) {
				return $f;
			}
		}
		return null;
	}
}
