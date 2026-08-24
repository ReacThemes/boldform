<?php
/**
 * Conditional Email Routing module.
 *
 * Sends a form's admin notification to different people depending on what the
 * visitor answered — "Department = Sales" to one inbox, "Support" to another.
 *
 * ── How it works ─────────────────────────────────────────────────────────────
 *
 * Rules are evaluated in order against the saved entry and the FIRST match wins,
 * which is the behaviour every comparable form plugin uses and the one an admin
 * can reason about from the UI alone. A matching rule supplies the recipient
 * (and optionally Cc/Bcc); if no rule matches — or a matched rule resolves to
 * nothing usable — the notification falls back to the address Core already
 * worked out, so enabling this feature can never silently lose an email.
 *
 * Recipients may contain merge tags, so a rule can route back to the submitter
 * ({user_email}) or to an address collected in the form ({field:manager_email}).
 *
 * ── What it touches ──────────────────────────────────────────────────────────
 *
 *   • `boldform_admin_email_to`      (Core 1.1.5) — the recipient.
 *   • `boldform_admin_email_headers` (Core 1.1.4) — Cc / Bcc.
 *   • `boldform_form_settings_extra`      — per-form storage in settings_json.
 *
 * No database migration: every setting lives inside the form's existing
 * `settings_json`. Per-form opt-in: a form that has not enabled routing keeps
 * exactly the recipient and headers it had before, and — because the builder
 * stages er_* keys only once the routing panel has actually rendered — a form
 * that never opens the panel keeps its stored settings unchanged too.
 *
 * ── Why the recipient is re-validated twice ──────────────────────────────────
 *
 * Once here and once in Core. A resolved recipient is built from submitted data,
 * which is attacker-controlled: a value carrying a newline is an email-header
 * injection attempt. This module strips CR/LF and validates every address before
 * returning it, and Core re-checks whatever a filter hands back. Neither layer
 * assumes the other ran.
 *
 * @package BoldForm_Ext
 * @since   1.1.2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Conditional Email Routing.
 */
class BoldForm_Ext_Email_Routing implements BoldForm_Ext_Module_Interface {

	/**
	 * Module key in the Settings > Features toggle map.
	 */
	const MODULE_KEY = 'email_routing';

	/**
	 * Per-form setting keys.
	 */
	const KEY_ENABLED = 'er_enabled';
	const KEY_RULES   = 'er_rules';

	/**
	 * Hard caps.
	 *
	 * These bound what a stored form can ask this module to do. They are not UI
	 * limits — the builder allows fewer — they exist so a hand-crafted or corrupted
	 * `settings_json` cannot turn one submission into a mail blast or a slow
	 * evaluation loop.
	 */
	const MAX_RULES        = 20;
	const MAX_CONDITIONS   = 10;
	const MAX_VALUE_LENGTH = 500;

	/**
	 * Most addresses accepted from ONE resolved list.
	 *
	 * Applied per list, not per send, so a rule can reach at most three times this
	 * many people in total (To + Cc + Bcc).
	 */
	const MAX_RECIPIENTS = 10;

	/**
	 * Comparison operators, mirroring BoldForm's own conditional-logic
	 * evaluator (`BoldForm_Form_Handler::evaluate_condition()`).
	 *
	 * Deliberately identical: an admin who has used conditional logic on a field
	 * should not have to learn a second, subtly different set of comparisons.
	 *
	 * @var string[]
	 */
	private static $operators = array(
		'is',
		'is_not',
		'contains',
		'not_contains',
		'starts_with',
		'ends_with',
		'greater_than',
		'less_than',
		'empty',
		'not_empty',
	);

	/**
	 * Operators that ignore the comparison value entirely.
	 *
	 * @var string[]
	 */
	private static $valueless_operators = array( 'empty', 'not_empty' );

	/**
	 * Plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * Recipients resolved for the current send, keyed by form ID.
	 *
	 * The recipient filter and the headers filter both need the matched rule, and
	 * they fire separately within one `send_admin_email()` call. Caching the match
	 * means the rules are evaluated once per email rather than twice, and — more
	 * importantly — guarantees the Cc/Bcc that go out belong to the same rule that
	 * chose the To.
	 *
	 * @var array<int, array<string, mixed>|null>
	 */
	private $matched = array();

	/**
	 * Constructor.
	 *
	 * @param BoldForm_Ext $ext Plugin instance.
	 */
	public function __construct( $ext ) {
		$this->ext = $ext;
	}

	/**
	 * The shared merge-tag engine.
	 *
	 * @return BoldForm_Ext_Merge_Tags
	 */
	private function tags() {
		return $this->ext->get_merge_tags();
	}

	/**
	 * Whether Core can route at all.
	 *
	 * Without `boldform_admin_email_to` there is no way to change the
	 * recipient, so the whole feature is inert.
	 *
	 * Asked of the CODE, not of BOLDFORM_VERSION. The version constant is
	 * bumped at release, so between releases it names the last version shipped
	 * rather than what is actually installed: a Core carrying this seam still
	 * reports 1.1.4, version_compare() answers "too old", and the whole feature
	 * silently never registers while every part of it is present and working.
	 * That is not hypothetical -- it is exactly how this module shipped, and the
	 * same trap PDF Attachment was moved off version sniffing to escape.
	 *
	 * Preference order:
	 *   1. BoldForm::supports() -- the capability registry, once Core has it.
	 *   2. valid_addresses(), which shipped in the same commit as the filter, so
	 *      its presence is a direct answer to "does this build have the seam".
	 *      method_exists() sees private methods, which is what this one is.
	 *
	 * @return bool
	 */
	private function core_supports_routing() {
		if ( method_exists( 'BoldForm', 'supports' ) ) {
			return (bool) BoldForm::supports( 'admin_email_recipient' );
		}

		return method_exists( 'BoldForm_Email_Handler', 'valid_addresses' );
	}

	/**
	 * Whether this feature module is enabled.
	 *
	 * Gated on the Core version as well as the admin's own toggle. Most Extended
	 * modules degrade gracefully when Core is older — their hooks simply never
	 * fire — but this one must not. Its whole promise is "this notification goes
	 * somewhere else", and quietly failing that would send mail to the default
	 * address while the builder shows rules saying otherwise. Reporting the
	 * feature as unavailable is the honest failure: the UI never appears, so no
	 * promise is made that cannot be kept.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return $this->ext->is_module_enabled( self::MODULE_KEY ) && $this->core_supports_routing();
	}

	/**
	 * Hooks that must run even while the module is switched off.
	 *
	 * Persistence belongs here, not in register_hooks(). Core rebuilds stored
	 * settings as array_merge( $core, $extra ) and $core models no er_* key, so if
	 * this filter were absent the next save of any form would silently discard the
	 * admin's routing rules. A disabled module has to be dormant, not destructive.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_persistent_hooks( BoldForm_Ext_Loader $loader ) {
		$loader->add_filter( 'boldform_form_settings_extra', $this, 'persist_settings', 10, 2 );
	}

	/**
	 * Hooks that only run while the module is enabled.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ) {
		$loader->add_action( 'admin_enqueue_scripts', $this, 'enqueue_builder_assets', 20 );

		// Priority 10 on both. The recipient filter runs first in Core's flow, so the
		// matched rule is already cached by the time the headers filter asks for it.
		$loader->add_filter( 'boldform_admin_email_to', $this, 'filter_recipient', 10, 4 );
		$loader->add_filter( 'boldform_admin_email_headers', $this, 'filter_headers', 10, 4 );
	}

	/* ---------------------------------------------------------------------
	 * Persistence
	 * ------------------------------------------------------------------- */

	/**
	 * Save and expose the routing settings.
	 *
	 * Core fires this one filter in both directions — with the POST payload when
	 * saving, and with the decoded stored settings when the builder loads. Both are
	 * treated identically: sanitize whatever arrives, and copy across only keys that
	 * are actually present. Sanitizing is idempotent, so re-running it over stored
	 * values costs nothing, and skipping absent keys means a payload carrying no er_*
	 * data can never blank a stored rule set.
	 *
	 * @param array<string, mixed> $extra Extra settings being assembled.
	 * @param array<string, mixed> $data  Save payload, or decoded stored settings.
	 * @return array<string, mixed>
	 */
	public function persist_settings( $extra, $data ) {
		$extra = is_array( $extra ) ? $extra : array();
		$data  = is_array( $data ) ? $data : array();

		if ( array_key_exists( self::KEY_ENABLED, $data ) ) {
			$extra[ self::KEY_ENABLED ] = ! empty( $data[ self::KEY_ENABLED ] );
		}

		if ( array_key_exists( self::KEY_RULES, $data ) ) {
			$extra[ self::KEY_RULES ] = $this->sanitize_rules( $data[ self::KEY_RULES ] );
		}

		return $extra;
	}

	/**
	 * Sanitize a rule set on the way into storage.
	 *
	 * Everything here arrives from an admin-submitted POST body. The capability and
	 * nonce checks upstream establish *who* may save; this establishes *what* may be
	 * stored, so a crafted payload cannot plant an unbounded rule set or smuggle
	 * markup into the builder that renders it back.
	 *
	 * @param mixed $raw Raw rules.
	 * @return array<int, array<string, mixed>>
	 */
	private function sanitize_rules( $raw ) {
		// The builder posts JSON, because a nested rule array does not survive a flat
		// settings payload intact. Stored settings come back already decoded.
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : array();
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$clean = array();

		foreach ( array_slice( $raw, 0, self::MAX_RULES ) as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}

			$to = $this->sanitize_recipient_template( $rule['to'] ?? '' );

			// A rule with nowhere to send is meaningless; dropping it here keeps the
			// evaluator from having to treat "matched but empty" as a special case.
			if ( '' === $to ) {
				continue;
			}

			$raw_conditions   = ( isset( $rule['conditions'] ) && is_array( $rule['conditions'] ) ) ? $rule['conditions'] : array();
			$clean_conditions = $this->sanitize_conditions( $raw_conditions );

			// A rule that was AUTHORED with conditions but lost every one of them is
			// misconfigured, not a catch-all — and the difference is severe, because
			// rule_matches() treats an empty condition list as "always match". Letting a
			// half-finished rule collapse into one would sweep EVERY submission into that
			// rule's inbox and starve the recipients below it.
			//
			// The half-finished case that actually happens — the field dropdown never
			// picked — is handled without discarding anything: sanitize_conditions()
			// KEEPS such a condition with an empty `field`, and rule_matches() treats any
			// rule containing one as inactive. That keeps the admin's typed addresses and
			// lets the builder go on warning after a reload, instead of the rule silently
			// vanishing at save time with no trace of why mail never routed.
			//
			// This guard remains for the residue: conditions dropped for being malformed
			// rather than incomplete (a non-array row in hand-edited or filtered data).
			// Dropping the rule is the fail-closed choice there — the notification falls
			// back to the address Core already resolved. A rule authored with no
			// conditions at all is untouched and still works as a deliberate catch-all.
			if ( ! empty( $raw_conditions ) && empty( $clean_conditions ) ) {
				continue;
			}

			$clean[] = array(
				'to'         => $to,
				'cc'         => $this->sanitize_recipient_template( $rule['cc'] ?? '' ),
				'bcc'        => $this->sanitize_recipient_template( $rule['bcc'] ?? '' ),
				'logic'      => ( isset( $rule['logic'] ) && 'OR' === $rule['logic'] ) ? 'OR' : 'AND',
				'conditions' => $clean_conditions,
			);
		}

		return $clean;
	}

	/**
	 * Sanitize one rule's conditions.
	 *
	 * @param mixed $raw Raw conditions.
	 * @return array<int, array<string, string>>
	 */
	private function sanitize_conditions( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$clean = array();

		foreach ( array_slice( $raw, 0, self::MAX_CONDITIONS ) as $condition ) {
			if ( ! is_array( $condition ) ) {
				continue;
			}

			// An empty field reference is KEPT, not dropped. It means the admin added a
			// condition row and never picked a field — a half-finished rule, which
			// rule_matches() refuses to fire. Dropping it here instead would either
			// collapse the rule into a catch-all or (with the guard above) delete the
			// whole rule along with the addresses the admin typed into it, leaving no
			// trace of why their routing never took effect.
			$field = isset( $condition['field'] ) && is_scalar( $condition['field'] )
				? sanitize_text_field( (string) $condition['field'] )
				: '';

			$operator = isset( $condition['operator'] ) && is_scalar( $condition['operator'] )
				? sanitize_text_field( (string) $condition['operator'] )
				: 'is';

			// An unrecognised operator is preserved rather than corrected, so that
			// evaluate_condition() can fail it closed. Two safer-looking options are
			// both wrong: normalising to 'is' would silently turn an unknown
			// comparison into equality and could route mail somewhere the admin never
			// asked for, and dropping the condition would make the rule match MORE
			// often — a rule that loses all its conditions becomes a catch-all.
			// Keeping it means the condition simply never holds.
			$operator = $this->truncate( $operator, 50 );

			$value = isset( $condition['value'] ) && is_scalar( $condition['value'] )
				? sanitize_text_field( (string) $condition['value'] )
				: '';

			$clean[] = array(
				'field'    => $field,
				'operator' => $operator,
				// Bounded so a stored value cannot make every comparison walk a huge
				// string. Truncation is safe: an over-long comparison value would not
				// have matched a real field value anyway.
				'value'    => $this->truncate( $value, self::MAX_VALUE_LENGTH ),
			);
		}

		return $clean;
	}

	/**
	 * Sanitize a recipient template — one or more addresses, possibly merge tags.
	 *
	 * Kept as free text rather than run through sanitize_email(), because at save
	 * time a value like "{field:manager_email}" is not yet an address. Validation
	 * happens after the tags are resolved, at send time. What this does guarantee is
	 * that no CR/LF survives into storage, so a stored template can never become a
	 * header-injection vector even if a later code path forgets to check.
	 *
	 * @param mixed $raw Raw value.
	 * @return string
	 */
	private function sanitize_recipient_template( $raw ) {
		if ( ! is_scalar( $raw ) ) {
			return '';
		}

		// sanitize_text_field() already strips newlines; the explicit replace states
		// the security intent and survives someone swapping the sanitizer later.
		$value = str_replace( array( "\r", "\n" ), '', (string) $raw );

		return $this->truncate( sanitize_text_field( $value ), self::MAX_VALUE_LENGTH );
	}

	/**
	 * Multibyte-safe truncation.
	 *
	 * @param string $value  Value.
	 * @param int    $length Maximum length.
	 * @return string
	 */
	private function truncate( $value, $length ) {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, $length );
		}

		return substr( $value, 0, $length );
	}

	/* ---------------------------------------------------------------------
	 * Reading settings
	 * ------------------------------------------------------------------- */

	/**
	 * Read this form's routing settings.
	 *
	 * @param object $form_record Form row.
	 * @return array{enabled:bool,rules:array<int, array<string, mixed>>}
	 */
	private function get_settings( $form_record ) {
		$decoded = $this->tags()->decode_settings( $form_record );

		$rules = isset( $decoded[ self::KEY_RULES ] ) ? $decoded[ self::KEY_RULES ] : array();

		// Stored rules go through the same sanitizer as incoming ones. Storage is not
		// a trust boundary: settings_json can be edited directly in the database, and
		// a form exported from one site and imported into another arrives as data.
		return array(
			'enabled' => ! empty( $decoded[ self::KEY_ENABLED ] ),
			'rules'   => $this->sanitize_rules( $rules ),
		);
	}

	/* ---------------------------------------------------------------------
	 * Evaluation
	 * ------------------------------------------------------------------- */

	/**
	 * Find the first rule whose conditions are satisfied.
	 *
	 * @param object               $form_record Form row.
	 * @param array<string, mixed> $entry_data  Saved entry rows.
	 * @return array<string, mixed>|null Matching rule, or null.
	 */
	private function find_matching_rule( $form_record, array $entry_data ) {
		$settings = $this->get_settings( $form_record );

		if ( ! $settings['enabled'] || empty( $settings['rules'] ) ) {
			return null;
		}

		foreach ( $settings['rules'] as $rule ) {
			if ( $this->rule_matches( $rule, $form_record, $entry_data ) ) {
				return $rule;
			}
		}

		return null;
	}

	/**
	 * Whether one rule's conditions hold for this entry.
	 *
	 * A rule with no conditions is treated as a catch-all — it always matches. That
	 * makes "send everything else here" expressible as a final rule, and mirrors how
	 * the builder presents it.
	 *
	 * @param array<string, mixed> $rule        Rule.
	 * @param object               $form_record Form row.
	 * @param array<string, mixed> $entry_data  Saved entry rows.
	 * @return bool
	 */
	private function rule_matches( array $rule, $form_record, array $entry_data ) {
		$conditions = isset( $rule['conditions'] ) && is_array( $rule['conditions'] ) ? $rule['conditions'] : array();

		if ( empty( $conditions ) ) {
			return true;
		}

		// A condition whose field was never picked, or whose field no longer exists,
		// makes the whole rule inactive.
		//
		// Fail closed, and closed for the RULE rather than the condition: skipping just
		// the condition would leave an AND rule matching on its remaining terms, and an
		// all-blank rule matching everything. Neither is what a half-finished rule means.
		// This must also run before evaluate_condition(), which would otherwise compare
		// an unresolvable reference (resolving to '') against an empty value and report
		// a spurious match for the default `is` operator.
		//
		// The existence check matters most for the NEGATIVE operators. A deleted field
		// resolves to '', and '' is not 'Sales', so "department is not Sales" would
		// start matching every submission — quietly turning one rule into a catch-all
		// that swallows the mail every later rule was meant to receive. `not_contains`
		// and `empty` fail the same way. A stale rule must do nothing, not everything.
		foreach ( $conditions as $condition ) {
			if ( ! is_array( $condition ) || '' === (string) ( $condition['field'] ?? '' ) ) {
				return false;
			}

			if ( ! $this->tags()->field_reference_exists( $condition['field'], $form_record, $entry_data ) ) {
				return false;
			}
		}

		$is_or = isset( $rule['logic'] ) && 'OR' === $rule['logic'];

		foreach ( $conditions as $condition ) {
			$result = $this->evaluate_condition( $condition, $form_record, $entry_data );

			// Short-circuit: OR needs one true, AND dies on the first false.
			if ( $is_or && $result ) {
				return true;
			}

			if ( ! $is_or && ! $result ) {
				return false;
			}
		}

		// Fell through: for AND everything passed, for OR nothing did.
		return ! $is_or;
	}

	/**
	 * Evaluate one condition against the entry.
	 *
	 * Operator semantics are copied from Core's `evaluate_condition()` so routing
	 * behaves exactly like field conditional logic. The one deliberate difference is
	 * the input: Core compares against the raw `$request`, while this runs after the
	 * entry is saved and compares against `$entry_data`.
	 *
	 * @param array<string, mixed> $condition   Condition.
	 * @param object               $form_record Form row.
	 * @param array<string, mixed> $entry_data  Saved entry rows.
	 * @return bool
	 */
	private function evaluate_condition( $condition, $form_record, array $entry_data ) {
		if ( ! is_array( $condition ) ) {
			return false;
		}

		$operator = isset( $condition['operator'] ) ? (string) $condition['operator'] : 'is';
		$expected = isset( $condition['value'] ) ? (string) $condition['value'] : '';
		$actual   = $this->field_value( $condition['field'] ?? '', $form_record, $entry_data );

		switch ( $operator ) {
			case 'is':
				return $actual === $expected;
			case 'is_not':
				return $actual !== $expected;
			case 'contains':
				return '' !== $expected && false !== stripos( $actual, $expected );
			case 'not_contains':
				return '' === $expected || false === stripos( $actual, $expected );
			case 'starts_with':
				return '' !== $expected && 0 === stripos( $actual, $expected );
			case 'ends_with':
				return '' !== $expected
					&& strlen( $actual ) >= strlen( $expected )
					&& 0 === substr_compare( strtolower( $actual ), strtolower( $expected ), -strlen( $expected ) );
			case 'greater_than':
				return is_numeric( $actual ) && is_numeric( $expected ) && (float) $actual > (float) $expected;
			case 'less_than':
				return is_numeric( $actual ) && is_numeric( $expected ) && (float) $actual < (float) $expected;
			case 'empty':
				return '' === $actual;
			case 'not_empty':
				return '' !== $actual;
			default:
				// An unknown operator must never match: a rule nobody can read should
				// not quietly redirect mail.
				return false;
		}
	}

	/**
	 * Resolve a field reference to its submitted value, as a comparable string.
	 *
	 * Accepts the same references the merge-tag picker offers — a stable field name,
	 * a raw field ID, or a label — so the condition builder and the tag picker agree
	 * on what "a field" means.
	 *
	 * @param string               $reference   Field name, ID or label.
	 * @param object               $form_record Form row.
	 * @param array<string, mixed> $entry_data  Saved entry rows.
	 * @return string
	 */
	private function field_value( $reference, $form_record, array $entry_data ) {
		$reference = trim( (string) $reference );

		if ( '' === $reference ) {
			return '';
		}

		// Reuse the merge-tag engine's resolution so a reference means the same thing
		// in a condition as it does in a template. Plain text, never HTML: this value
		// is compared, not displayed.
		$resolved = $this->tags()->resolve_field_reference( $reference, $form_record, $entry_data );

		return trim( (string) $resolved );
	}

	/* ---------------------------------------------------------------------
	 * Filters
	 * ------------------------------------------------------------------- */

	/**
	 * Route the admin notification.
	 *
	 * @param string               $to          Recipient Core resolved.
	 * @param object               $form_record Form row.
	 * @param array<string, mixed> $entry_data  Saved entry rows.
	 * @param int                  $entry_id    Saved entry ID.
	 * @return string
	 */
	public function filter_recipient( $to, $form_record, $entry_data, $entry_id = 0 ) {
		$entry_data = (array) $entry_data;
		$form_id    = isset( $form_record->id ) ? (int) $form_record->id : 0;

		// Routing is an enhancement; it must never cost the submission. This runs
		// inside apply_filters() on the public path, and an escaping throwable would
		// unwind past send_notifications() and abort the request AFTER the entry was
		// saved -- the visitor sees a failure for a submission that was recorded, and
		// no notification goes anywhere. Nothing in this module's own code is known to
		// throw, but the resolution chain runs third-party merge-tag filters, which
		// are not ours to vouch for.
		try {
			$rule = $this->find_matching_rule( $form_record, $entry_data );

			// Cache for the headers filter, which fires later in the same send and must
			// use the SAME rule — otherwise a Cc could belong to a different branch than
			// the To. Cached even when null, so "no rule matched" is remembered too.
			$this->matched[ $form_id ] = $rule;

			if ( null === $rule ) {
				return $to;
			}

			$resolved = $this->resolve_recipients( $rule['to'], $form_record, $entry_data, (int) $entry_id );

			// A matched rule that resolves to nothing usable — a merge tag pointing at an
			// unfilled field, say — must not black-hole the notification. Hand back Core's
			// address so the mail still goes somewhere a human reads.
			if ( empty( $resolved ) ) {
				return $to;
			}

			return implode( ', ', $resolved );
		} catch ( \Throwable $e ) {
			// Forget any half-formed decision so the headers filter does not act on it.
			$this->matched[ $form_id ] = null;

			return $to;
		}
	}

	/**
	 * Add the matched rule's Cc / Bcc headers.
	 *
	 * @param array<int, string>   $headers     wp_mail headers.
	 * @param object               $form_record Form row.
	 * @param array<string, mixed> $entry_data  Saved entry rows.
	 * @param int                  $entry_id    Saved entry ID.
	 * @return array<int, string>
	 */
	public function filter_headers( $headers, $form_record, $entry_data, $entry_id = 0 ) {
		$headers    = (array) $headers;
		$entry_data = (array) $entry_data;
		$form_id    = isset( $form_record->id ) ? (int) $form_record->id : 0;

		// Same reasoning as filter_recipient(): a throw here would abort a submission
		// that has already been saved. Returning the headers untouched costs a Cc, not
		// the notification.
		try {
			// Normally populated by the recipient filter moments earlier. Recomputed only
			// if that never ran, so this filter is still correct in isolation.
			$rule = array_key_exists( $form_id, $this->matched )
				? $this->matched[ $form_id ]
				: $this->find_matching_rule( $form_record, $entry_data );

			if ( null === $rule ) {
				return $headers;
			}

			$header_map = array(
				'cc'  => 'Cc',
				'bcc' => 'Bcc',
			);

			foreach ( $header_map as $key => $header ) {
				if ( empty( $rule[ $key ] ) ) {
					continue;
				}

				$addresses = $this->resolve_recipients( $rule[ $key ], $form_record, $entry_data, (int) $entry_id );

				if ( ! empty( $addresses ) ) {
					$headers[] = $header . ': ' . implode( ', ', $addresses );
				}
			}

			return $headers;
		} catch ( \Throwable $e ) {
			return $headers;
		}
	}

	/**
	 * Turn a recipient template into a list of validated addresses.
	 *
	 * This is the security-critical step. The template is admin-authored, but its
	 * merge tags resolve to visitor-submitted data, so the output is attacker
	 * influenced. Every address is stripped of CR/LF, sanitized and validated
	 * individually, and the list is capped and de-duplicated.
	 *
	 * @param string               $template    Recipient template.
	 * @param object               $form_record Form row.
	 * @param array<string, mixed> $entry_data  Saved entry rows.
	 * @param int                  $entry_id    Saved entry ID.
	 * @return array<int, string> Valid addresses, possibly empty.
	 */
	private function resolve_recipients( $template, $form_record, array $entry_data, $entry_id ) {
		$template = (string) $template;

		if ( '' === trim( $template ) ) {
			return array();
		}

		$addresses = array();

		// Split the TEMPLATE on commas, then render each slot — not the other way
		// round. Rendering first and splitting after lets one slot become many: with
		// a recipient of {field:manager_email}, a visitor who types
		// "a@x.test, b@x.test, c@x.test" into that field turns the single address the
		// admin scoped to it into a list, and every one of them is individually
		// well-formed so no downstream validation objects. The admin's own literal
		// "sales@x.com, boss@x.com" still works, because that comma is in the
		// template where they put it.
		foreach ( explode( ',', $template ) as $slot ) {
			$slot = trim( $slot );

			if ( '' === $slot ) {
				continue;
			}

			$candidate = trim(
				(string) $this->tags()->render(
					$slot,
					array(
						'form_record' => $form_record,
						'entry_data'  => $entry_data,
						'entry_id'    => $entry_id,
						// Plain text: an HTML-escaped address is not an address.
						'html'        => false,
						'user_email'  => $this->tags()->detect_submitter_email( $entry_data ),
						'source'      => 'email',
					)
				)
			);

			// One slot, one address. A comma surviving into the rendered value came
			// from submitted data, not from the admin.
			if ( false !== strpos( $candidate, ',' ) ) {
				continue;
			}

			// Reject anything carrying CR/LF outright. In practice the merge-tag
			// engine has already stripped these (render_value() runs the value through
			// sanitize_text_field()), so this rarely fires on the tag path — but this
			// method is also reachable with literal admin text, and the check costs
			// nothing.
			if ( preg_match( '/[\r\n]/', $candidate ) ) {
				continue;
			}

			// The real defence: the candidate must survive sanitize_email() UNCHANGED.
			//
			// Merely sanitizing and re-validating is not enough, because sanitize_email()
			// REPAIRS rather than rejects. A submitted value of
			// "attacker@evil.com\nBcc: victim@target.com" arrives here (newline already
			// stripped) as "attacker@evil.comBcc: victim@target.com"; sanitizing drops
			// the space and colon and yields "attacker@evil.comBccvictimtarget.com",
			// which is_email() happily accepts — a valid address the admin never
			// configured, that mail would then really be delivered to.
			//
			// A genuine address contains no spaces, colons or other characters
			// sanitize_email() strips, so "unchanged" cleanly separates a real address
			// from a mangled one.
			$sanitized = sanitize_email( $candidate );

			if ( '' === $sanitized || $sanitized !== $candidate || ! is_email( $sanitized ) ) {
				continue;
			}

			// De-duplicate as we go rather than afterwards, so ten copies of one
			// address cost one slot instead of exhausting the whole budget.
			if ( in_array( $sanitized, $addresses, true ) ) {
				continue;
			}

			$addresses[] = $sanitized;

			if ( count( $addresses ) >= self::MAX_RECIPIENTS ) {
				break;
			}
		}

		return $addresses;
	}

	/* ---------------------------------------------------------------------
	 * Builder assets
	 * ------------------------------------------------------------------- */

	/**
	 * Enqueue the builder UI.
	 *
	 * @return void
	 */
	public function enqueue_builder_assets() {
		if ( ! wp_script_is( 'boldform-builder', 'enqueued' ) ) {
			return;
		}

		// The field-name index + shared tag picker.
		$this->tags()->enqueue_builder_assets();

		$css_path = BOLDFORM_EXT_PATH . 'modules/email-routing/assets/email-routing-builder.css';
		$js_path  = BOLDFORM_EXT_PATH . 'modules/email-routing/assets/email-routing-builder.js';

		wp_enqueue_style(
			'boldform-ext-email-routing',
			BOLDFORM_EXT_URL . 'modules/email-routing/assets/email-routing-builder.css',
			array( 'boldform-builder', 'boldform-ext-merge-tags' ),
			file_exists( $css_path ) ? (string) filemtime( $css_path ) : BOLDFORM_EXT_VERSION
		);

		wp_enqueue_script(
			'boldform-ext-email-routing',
			BOLDFORM_EXT_URL . 'modules/email-routing/assets/email-routing-builder.js',
			array( 'jquery', 'boldform-builder', 'boldform-ext-merge-tags' ),
			file_exists( $js_path ) ? (string) filemtime( $js_path ) : BOLDFORM_EXT_VERSION,
			true
		);

		wp_localize_script( 'boldform-ext-email-routing', 'boldformEmailRouting', $this->builder_data() );
	}

	/**
	 * Data handed to the builder script.
	 *
	 * @return array<string, mixed>
	 */
	private function builder_data() {
		return array(
			'maxRules'       => self::MAX_RULES,
			'maxConditions'  => self::MAX_CONDITIONS,
			'operators'      => $this->operator_labels(),
			'valueless'      => self::$valueless_operators,
			// The address Core falls back to when the admin notification is set to
			// "Site admin email", or when a custom address is set but unusable
			// (email-handler.php seeds $to from this option before the custom
			// address may override it). Named in the UI so "nothing matched" never
			// resolves somewhere the admin was not shown. Safe to expose: only
			// manage_options can reach the builder, and it is on the Settings screen.
			'siteAdminEmail' => sanitize_email( (string) get_option( 'admin_email' ) ),
			'i18n'           => array(
				'heading'      => __( 'Route this notification', 'boldform' ),
				// "the recipient above" rather than "the address above": when the
				// Site admin email card is selected there is no address field on
				// screen, so a reference to one points at nothing.
				'enable'       => __( 'Send to different people based on the answers (overrides the recipient above)', 'boldform' ),
				/* translators: %s: the site admin email address. */
				'introSite'    => __( 'Rules are checked in order and the first match wins. If nothing matches, your site admin email (%s) is used.', 'boldform' ),
				'introCustom'  => __( 'Rules are checked in order and the first match wins. If nothing matches, the admin email address above is used.', 'boldform' ),
				/* translators: %s: the site admin email address. */
				'introBlank'   => __( 'The admin email address above is empty, so anything matching no rule goes to your site admin email (%s) instead. Fill it in, or switch to “Site admin email” so the fallback is deliberate.', 'boldform' ),
				/* translators: %s: the site admin email address. */
				'introInvalid' => __( 'The admin email address above is not a valid address, so anything matching no rule goes to your site admin email (%s) instead.', 'boldform' ),
				'addRule'      => __( 'Add rule', 'boldform' ),
				'removeRule'   => __( 'Remove rule', 'boldform' ),
				/* translators: %d: rule number, e.g. "Rule 2". */
				'ruleLabel'    => __( 'Rule %d', 'boldform' ),
				'sendTo'       => __( 'Send to', 'boldform' ),
				// The merge tag is deliberately OUTSIDE the translatable string: a
				// translator who localises "{field:manager_email}" would produce a tag
				// that resolves to nothing at send time.
				'sendToPh'     => __( 'sales@example.com', 'boldform' ) . ', {field:manager_email}',
				'ccLabel'      => __( 'Cc', 'boldform' ),
				'bccLabel'     => __( 'Bcc', 'boldform' ),
				'whenAll'      => __( 'when all of these match', 'boldform' ),
				'whenAny'      => __( 'when any of these match', 'boldform' ),
				'addCondition' => __( 'Add condition', 'boldform' ),
				'removeCond'   => __( 'Remove condition', 'boldform' ),
				'selectField'  => __( 'Select a field', 'boldform' ),
				'valuePh'      => __( 'Value', 'boldform' ),
				'always'       => __( 'This rule has no conditions, so it always matches. Put it last as a catch-all.', 'boldform' ),
				'noFields'     => __( 'Add some fields to the form first.', 'boldform' ),
				'noRules'      => __( 'No rules yet. Add one to start routing.', 'boldform' ),
				// Two things this must say, learned from a real report:
				// (1) "not be used", not "not be saved" — the rule and its addresses are
				//     now kept, so the admin can come back and finish it.
				// (2) How to reach the OTHER valid outcome. A new rule is seeded with a
				//     blank condition row, so "I didn't add any conditions" actually leaves
				//     an unfinished one behind and the rule stays inert — the opposite of
				//     what the admin expects. The catch-all state can only be reached by
				//     actively REMOVING the rows, which is not discoverable on its own.
				'pickField'    => __( 'Pick a field for every condition, or remove the condition rows with × to send every submission to this rule. As it is, the rule is incomplete and will never be used — submissions fall through to the recipient above.', 'boldform' ),
				'toRequired'   => __( 'A rule needs at least one address. Rules without one are not saved.', 'boldform' ),
				// Shown under a condition on a checkbox field. The engine compares
				// against every ticked option joined together, so an exact "is" can
				// never match once more than one is chosen; the builder switches such
				// a condition to "contains", and this says why.
				'multiField'   => __( 'This field can have several answers selected. Routing matches when your value is one of them.', 'boldform' ),
			),
		);
	}

	/**
	 * Human labels for the operators, in builder order.
	 *
	 * @return array<string, string>
	 */
	private function operator_labels() {
		return array(
			'is'           => __( 'is', 'boldform' ),
			'is_not'       => __( 'is not', 'boldform' ),
			'contains'     => __( 'contains', 'boldform' ),
			'not_contains' => __( 'does not contain', 'boldform' ),
			'starts_with'  => __( 'starts with', 'boldform' ),
			'ends_with'    => __( 'ends with', 'boldform' ),
			'greater_than' => __( 'is greater than', 'boldform' ),
			'less_than'    => __( 'is less than', 'boldform' ),
			'empty'        => __( 'is empty', 'boldform' ),
			'not_empty'    => __( 'is not empty', 'boldform' ),
		);
	}
}
