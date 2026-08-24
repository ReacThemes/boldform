<?php
/**
 * Entry Limit & Cooldown module for BoldForm.
 *
 * Adds two per-form submission controls, configured in a builder "Limits" tab:
 *
 *  1. Submission limit — cap the total number of entries a form will accept.
 *     Once reached, the form stops rendering (a message replaces it) and any
 *     submission is rejected.
 *  2. Submission cooldown / rate limit — allow a given visitor at most N
 *     submissions per rolling time window (per IP, or per logged-in user),
 *     enforced on submit.
 *
 * Extended-only, zero Core changes:
 *  - Settings persist through the `boldform_form_settings_extra` filter (which
 *    fires on both save and builder-read), so the builder tab round-trips
 *    without Core knowing the keys.
 *  - Core's `extract_settings_from_record()` whitelist does NOT carry these keys
 *    into the `$settings` passed to the gate hooks, so the gates re-read the
 *    form's `settings_json` directly (render: from `$form_record`; submit:
 *    re-fetched by id — mirrors the Webhooks module).
 *  - Counting + cooldown use Core's own entries table (`form_id`, `user_id`,
 *    `user_ip`, `created_at`), comparing time IN-DB with
 *    `TIMESTAMPDIFF(SECOND, MAX(created_at), NOW())` so the window is timezone-
 *    consistent regardless of the DB session timezone. Spam entries are excluded
 *    (matching Core's own duplicate-check semantics).
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Entry Limit & Cooldown module.
 */
class BoldForm_Ext_Entry_Limit implements BoldForm_Ext_Module_Interface {

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * Constructor.
	 *
	 * @param BoldForm_Ext $ext Extended singleton.
	 */
	public function __construct( $ext ) {
		$this->ext = $ext;
	}

	/**
	 * Whether the Entry Limit module is active (respects the Features toggle).
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return $this->ext->is_module_enabled( 'entry_limit' );
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ) {
		// Inject the "Limits" tab into the builder's Form Settings panel.
		$loader->add_action( 'admin_enqueue_scripts', $this, 'enqueue_builder_assets', 20 );
	}

	/**
	 * Registers the settings this module owns, regardless of license or toggle.
	 *
	 * Core rebuilds a form's settings blob as array_merge( $core, $extra ) on every
	 * save, so gating this filter would delete limit_enabled / limit_max /
	 * limit_reached_msg and all six cooldown_* keys on the next save of any form.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader instance.
	 * @return void
	 */
	public function register_persistent_hooks( BoldForm_Ext_Loader $loader ) {
		// Persist the Limits-tab keys into settings_json (fires on save AND builder-read).
		$loader->add_filter( 'boldform_form_settings_extra', $this, 'persist_settings', 10, 2 );
	}

	/**
	 * Registers the cap and cooldown enforcement, on the module toggle alone.
	 *
	 * Deliberately NOT gated by the license: a cap is a restriction, and dropping it
	 * silently makes a limited form unlimited. The admin set the limit deliberately;
	 * a lapsed or deactivated license is not a reason to start accepting submissions
	 * they asked to refuse.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader instance.
	 * @return void
	 */
	public function register_protective_hooks( BoldForm_Ext_Loader $loader ) {
		// Replace the form with a "limit reached" message once the cap is hit.
		$loader->add_filter( 'boldform_form_output', $this, 'gate_output', 5, 4 );

		// Reject a submission that exceeds the limit or falls inside the cooldown window.
		$loader->add_filter( 'boldform_gate_submission', $this, 'gate_submission', 5, 4 );
	}

	// =========================================================================
	// Settings persistence
	// =========================================================================

	/**
	 * Merge the Limits-tab keys into the saved settings JSON.
	 *
	 * Symmetric: the same read-from-`$data`/write-to-`$extra` pass serves the save
	 * path (raw builder payload) and the builder-read path (decoded settings_json),
	 * because none of these values are secret.
	 *
	 * @param array<string, mixed> $extra Existing extra keys.
	 * @param array<string, mixed> $data  Raw payload (save) or decoded settings (read).
	 * @return array<string, mixed>
	 */
	public function persist_settings( $extra, $data ) {
		$data = is_array( $data ) ? $data : array();

		$extra['limit_enabled']      = ! empty( $data['limit_enabled'] );
		$extra['limit_max']          = isset( $data['limit_max'] ) ? max( 0, absint( $data['limit_max'] ) ) : 0;
		$extra['limit_reached_msg']  = isset( $data['limit_reached_msg'] )
			? sanitize_textarea_field( (string) $data['limit_reached_msg'] )
			: '';

		$extra['cooldown_enabled']   = ! empty( $data['cooldown_enabled'] );
		$extra['cooldown_max']       = isset( $data['cooldown_max'] ) ? max( 1, absint( $data['cooldown_max'] ) ) : 1;
		$extra['cooldown_count']     = isset( $data['cooldown_count'] ) ? max( 1, absint( $data['cooldown_count'] ) ) : 1;
		$extra['cooldown_unit']      = ( isset( $data['cooldown_unit'] ) && in_array( $data['cooldown_unit'], array( 'minutes', 'hours', 'days' ), true ) )
			? $data['cooldown_unit']
			: 'hours';
		$extra['cooldown_by']        = ( isset( $data['cooldown_by'] ) && 'user' === $data['cooldown_by'] ) ? 'user' : 'ip';
		$extra['cooldown_msg']       = isset( $data['cooldown_msg'] )
			? sanitize_textarea_field( (string) $data['cooldown_msg'] )
			: '';

		return $extra;
	}

	/**
	 * Normalise the limit settings out of a decoded settings array, applying the
	 * same defaults the builder assumes.
	 *
	 * @param array<string, mixed> $decoded Decoded settings_json (or raw settings).
	 * @return array{limit_enabled:bool,limit_max:int,limit_reached_msg:string,cooldown_enabled:bool,cooldown_max:int,cooldown_count:int,cooldown_unit:string,cooldown_by:string,cooldown_msg:string}
	 */
	private function normalize( $decoded ) {
		$decoded = is_array( $decoded ) ? $decoded : array();

		$unit = ( isset( $decoded['cooldown_unit'] ) && in_array( $decoded['cooldown_unit'], array( 'minutes', 'hours', 'days' ), true ) )
			? $decoded['cooldown_unit']
			: 'hours';

		return array(
			'limit_enabled'     => ! empty( $decoded['limit_enabled'] ),
			'limit_max'         => isset( $decoded['limit_max'] ) ? max( 0, absint( $decoded['limit_max'] ) ) : 0,
			'limit_reached_msg' => isset( $decoded['limit_reached_msg'] ) ? (string) $decoded['limit_reached_msg'] : '',
			'cooldown_enabled'  => ! empty( $decoded['cooldown_enabled'] ),
			'cooldown_max'      => isset( $decoded['cooldown_max'] ) ? max( 1, absint( $decoded['cooldown_max'] ) ) : 1,
			'cooldown_count'    => isset( $decoded['cooldown_count'] ) ? max( 1, absint( $decoded['cooldown_count'] ) ) : 1,
			'cooldown_unit'     => $unit,
			'cooldown_by'       => ( isset( $decoded['cooldown_by'] ) && 'user' === $decoded['cooldown_by'] ) ? 'user' : 'ip',
			'cooldown_msg'      => isset( $decoded['cooldown_msg'] ) ? (string) $decoded['cooldown_msg'] : '',
		);
	}

	/**
	 * Re-read a form's limit settings straight from its settings_json row.
	 *
	 * Used on the submission path, where Core's `$settings` array does not carry
	 * these Extended keys. Mirrors the Webhooks module's re-fetch.
	 *
	 * @param int $form_id Form ID.
	 * @return array<string, mixed> Normalised limit settings.
	 */
	private function settings_for_form( $form_id ) {
		global $wpdb;

		$forms_table = boldform()->get_forms_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$json = $wpdb->get_var( $wpdb->prepare( "SELECT settings_json FROM `{$forms_table}` WHERE id = %d", $form_id ) );

		$decoded = $json ? json_decode( (string) $json, true ) : array();

		return $this->normalize( $decoded );
	}

	// =========================================================================
	// Gate logic
	// =========================================================================

	/**
	 * Replace the rendered form with a "limit reached" message once the total
	 * entry cap is hit. Cooldown is intentionally NOT gated here — it is visitor-
	 * specific and would break full-page caching; it is enforced on submit.
	 *
	 * @param string               $html        Rendered form HTML.
	 * @param int                  $form_id     Form ID.
	 * @param object               $form_record DB row (has settings_json).
	 * @param array<string, mixed> $settings    Core form settings (Extended keys absent).
	 * @return string
	 */
	public function gate_output( $html, $form_id, $form_record, $settings ) {
		// Always show the real form in editor / preview design contexts (block SSR,
		// Elementor editor), so a full form can still be laid out. Enforcement still
		// happens on the real front end and on submit — this bypass is render-only
		// and is deliberately NOT applied to gate_submission (an admin-ajax submit is
		// is_admin()===true, so bypassing there would disable the limit).
		if ( $this->is_editor_render() ) {
			return $html;
		}

		$decoded = ( is_object( $form_record ) && ! empty( $form_record->settings_json ) )
			? json_decode( (string) $form_record->settings_json, true )
			: array();
		$limit = $this->normalize( $decoded );

		if ( ! $limit['limit_enabled'] || $limit['limit_max'] <= 0 ) {
			return $html;
		}

		if ( $this->count_entries( (int) $form_id ) < $limit['limit_max'] ) {
			return $html;
		}

		$accent = ! empty( $settings['button_background_color'] )
			? (string) sanitize_hex_color( (string) $settings['button_background_color'] )
			: '';

		$message = '' !== $limit['limit_reached_msg']
			? $limit['limit_reached_msg']
			: __( 'This form is no longer accepting submissions.', 'boldform' );

		return $this->message_card( $message, $accent );
	}

	/**
	 * Reject a submission that exceeds the entry limit or falls inside the
	 * per-visitor cooldown window.
	 *
	 * @param array<string, mixed>|null $block    Prior gate result (honoured if a rejection).
	 * @param int                       $form_id  Form ID.
	 * @param array<string, mixed>      $settings Core form settings (Extended keys absent).
	 * @param array<string, mixed>      $request  Raw request.
	 * @return array<string, mixed>|null Rejection array, or null to proceed.
	 */
	public function gate_submission( $block, $form_id, $settings, $request ) {
		// Another gate already rejected — honour it.
		if ( is_array( $block ) && isset( $block['success'] ) && false === $block['success'] ) {
			return $block;
		}

		$form_id = (int) $form_id;
		$limit   = $this->settings_for_form( $form_id );

		// ── Total submission limit ──────────────────────────────────────────
		if ( $limit['limit_enabled'] && $limit['limit_max'] > 0 ) {
			if ( $this->count_entries( $form_id ) >= $limit['limit_max'] ) {
				$msg = '' !== $limit['limit_reached_msg']
					? wp_strip_all_tags( $limit['limit_reached_msg'] )
					: __( 'This form is no longer accepting submissions.', 'boldform' );
				return array( 'success' => false, 'message' => $msg );
			}
		}

		// ── Per-visitor cooldown / rate limit ───────────────────────────────
		if ( $limit['cooldown_enabled'] ) {
			$window    = $this->cooldown_seconds( $limit['cooldown_count'], $limit['cooldown_unit'] );
			$remaining = $this->cooldown_remaining( $form_id, $limit['cooldown_by'], $window, $limit['cooldown_max'] );

			if ( $remaining > 0 ) {
				$msg = '' !== $limit['cooldown_msg']
					? wp_strip_all_tags( $limit['cooldown_msg'] )
					: sprintf(
						/* translators: %s: human-readable time remaining, e.g. "5 minutes". */
						__( 'You have reached the submission limit for this form. Please try again in %s.', 'boldform' ),
						human_time_diff( time(), time() + $remaining )
					);
				return array( 'success' => false, 'message' => $msg );
			}
		}

		return null;
	}

	// =========================================================================
	// Data helpers
	// =========================================================================

	/**
	 * Count a form's stored entries, excluding spam (matching Core's dedup rule).
	 *
	 * @param int $form_id Form ID.
	 * @return int
	 */
	private function count_entries( $form_id ) {
		global $wpdb;

		$entries_table = boldform()->get_entries_table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$entries_table}` WHERE form_id = %d AND status != %s", $form_id, 'spam' ) );
	}

	/**
	 * Seconds remaining before the current visitor may submit again, or 0 if they
	 * are free to submit now.
	 *
	 * Allows up to `$max` submissions per `$window`. Implemented as a rolling
	 * window: look at the visitor's Nth-most-recent entry (N = `$max`); if it
	 * still falls inside the window, the visitor has used all N slots and is
	 * blocked until that entry ages out. For the common `$max` = 1 this reduces to
	 * "one submission per window." Elapsed time is measured IN-DB so it is
	 * timezone-consistent with the stored `created_at`.
	 *
	 * @param int    $form_id Form ID.
	 * @param string $by      'ip' or 'user'.
	 * @param int    $window  Window length in seconds.
	 * @param int    $max     Submissions allowed per window (>= 1).
	 * @return int Seconds remaining (0 = free to submit).
	 */
	private function cooldown_remaining( $form_id, $by, $window, $max ) {
		global $wpdb;

		if ( $window <= 0 ) {
			return 0;
		}

		$entries_table = boldform()->get_entries_table_name();
		$user_id       = get_current_user_id();
		// The Nth-most-recent entry sits at zero-based OFFSET N-1.
		$offset        = max( 1, (int) $max ) - 1;

		if ( 'user' === $by && $user_id > 0 ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$elapsed = $wpdb->get_var( $wpdb->prepare( "SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) FROM `{$entries_table}` WHERE form_id = %d AND user_id = %d AND status != %s ORDER BY created_at DESC LIMIT 1 OFFSET %d", $form_id, $user_id, 'spam', $offset ) );
		} else {
			$ip = $this->current_ip();
			if ( '' === $ip ) {
				return 0; // Can't identify the visitor — don't block.
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$elapsed = $wpdb->get_var( $wpdb->prepare( "SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) FROM `{$entries_table}` WHERE form_id = %d AND user_ip = %s AND status != %s ORDER BY created_at DESC LIMIT 1 OFFSET %d", $form_id, $ip, 'spam', $offset ) );
		}

		// Fewer than $max prior entries → the OFFSET row doesn't exist → NULL → free.
		if ( null === $elapsed ) {
			return 0;
		}

		$remaining = $window - (int) $elapsed;

		return $remaining > 0 ? $remaining : 0;
	}

	/**
	 * Convert a count + unit into seconds.
	 *
	 * @param int    $count Number of units.
	 * @param string $unit  'minutes' | 'hours' | 'days'.
	 * @return int
	 */
	private function cooldown_seconds( $count, $unit ) {
		$count   = max( 1, (int) $count );
		$per_unit = array(
			'minutes' => MINUTE_IN_SECONDS,
			'hours'   => HOUR_IN_SECONDS,
			'days'    => DAY_IN_SECONDS,
		);

		return $count * ( isset( $per_unit[ $unit ] ) ? $per_unit[ $unit ] : HOUR_IN_SECONDS );
	}

	/**
	 * Whether the form is being rendered in an editor / preview design context
	 * (wp-admin, a REST render such as block ServerSideRender, or the Elementor
	 * editor preview) rather than a real front-end view.
	 *
	 * @return bool
	 */
	private function is_editor_render() {
		if ( is_admin() ) {
			return true;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return ! empty( $_GET['elementor-preview'] );
	}

	/**
	 * The current request's IP, sanitised identically to how Core stores it.
	 *
	 * @return string Valid IP, or '' if unavailable/invalid.
	 */
	private function current_ip() {
		$raw = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) ) : '';

		return filter_var( $raw, FILTER_VALIDATE_IP ) ? $raw : '';
	}

	// =========================================================================
	// Message card
	// =========================================================================

	/**
	 * Build the "limit reached" card that replaces the form.
	 *
	 * The card's stylesheet is enqueued rather than emitted into the markup.
	 * Whether a form is over its limit is only known once this runs, so the
	 * enqueue happens at render time; WordPress prints stylesheets enqueued that
	 * late in the footer (see WP_Styles::do_footer_items).
	 *
	 * @param string $message Message text (plain; may contain simple line breaks).
	 * @param string $accent  Optional accent hex from the form's theme.
	 * @return string
	 */
	private function message_card( $message, $accent = '' ) {
		static $css_done = false;

		if ( ! $css_done ) {
			$css_done = true;

			$path = BOLDFORM_EXT_PATH . 'modules/entry-limit/assets/entry-limit-card.css';
			$ver  = file_exists( $path ) ? (string) filemtime( $path ) : BOLDFORM_EXT_VERSION;

			wp_enqueue_style(
				'boldform-ext-entry-limit-card',
				BOLDFORM_EXT_URL . 'modules/entry-limit/assets/entry-limit-card.css',
				array(),
				$ver
			);
		}

		// Tint the icon with the theme accent. sanitize_hex_color() may return a
		// 3-digit (#rgb) or 6-digit (#rrggbb) value; only 6-digit can safely take an
		// 8-digit "1a" alpha suffix, so fall back to the plain accent otherwise.
		$accent_style = '';
		if ( '' !== $accent ) {
			$bg           = ( 7 === strlen( $accent ) ) ? $accent . '1a' : $accent;
			$accent_style = ' style="background:' . esc_attr( $bg ) . ';color:' . esc_attr( $accent ) . '"';
		}

		$icon = '<span class="bf-limit-card__icon"' . $accent_style . '>'
			. '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
			. '<path d="M18 6 6 18M6 6l12 12"/></svg></span>';

		return '<div class="bf-limit-card">'
			. $icon
			. '<p class="bf-limit-card__msg">' . nl2br( esc_html( $message ) ) . '</p>'
			. '</div>';
	}

	// =========================================================================
	// Builder assets
	// =========================================================================

	/**
	 * Inject the "Limits" tab into Core's Form Settings builder panel.
	 *
	 * @return void
	 */
	public function enqueue_builder_assets() {
		if ( ! wp_script_is( 'boldform-builder', 'enqueued' ) ) {
			return;
		}

		$css_path = BOLDFORM_EXT_PATH . 'modules/entry-limit/assets/entry-limit-builder.css';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : BOLDFORM_EXT_VERSION;

		wp_enqueue_style(
			'boldform-ext-entry-limit',
			BOLDFORM_EXT_URL . 'modules/entry-limit/assets/entry-limit-builder.css',
			array( 'boldform-builder' ),
			$css_ver
		);

		wp_add_inline_script( 'boldform-builder', $this->builder_js(), 'after' );
	}

	/**
	 * The inline JS that renders and wires the "Limits" tab.
	 *
	 * @return string
	 */
	private function builder_js() {
		return <<<'JS'
/* BoldForm — Entry Limit & Cooldown Tab */
( function ( $ ) {
	'use strict';

	function escHtml( s ) {
		return $( '<div>' ).text( String( s || '' ) ).html();
	}

	function unitOptions( selected ) {
		var units = { minutes: 'Minutes', hours: 'Hours', days: 'Days' };
		var html = '';
		Object.keys( units ).forEach( function ( u ) {
			html += '<option value="' + u + '"' + ( u === selected ? ' selected' : '' ) + '>' + units[ u ] + '</option>';
		} );
		return html;
	}

	function byOptions( selected ) {
		var opts = { ip: 'IP address', user: 'Logged-in user' };
		var html = '';
		Object.keys( opts ).forEach( function ( k ) {
			html += '<option value="' + k + '"' + ( k === selected ? ' selected' : '' ) + '>' + opts[ k ] + '</option>';
		} );
		return html;
	}

	function collect( $pane ) {
		return {
			limit_enabled:     $pane.find( '#bf-lim-enable' ).is( ':checked' ),
			limit_max:         parseInt( $pane.find( '#bf-lim-max' ).val(), 10 ) || 0,
			limit_reached_msg: $pane.find( '#bf-lim-msg' ).val() || '',
			cooldown_enabled:  $pane.find( '#bf-cd-enable' ).is( ':checked' ),
			cooldown_max:      parseInt( $pane.find( '#bf-cd-max' ).val(), 10 ) || 1,
			cooldown_count:    parseInt( $pane.find( '#bf-cd-count' ).val(), 10 ) || 1,
			cooldown_unit:     $pane.find( '#bf-cd-unit' ).val() || 'hours',
			cooldown_by:       $pane.find( '#bf-cd-by' ).val() || 'ip',
			cooldown_msg:      $pane.find( '#bf-cd-msg' ).val() || ''
		};
	}

	$( document ).on( 'boldform:form_settings_rendered', function ( e, formSettings ) {
		var fs = formSettings || {};

		var limOn = !! fs.limit_enabled;
		var cdOn  = !! fs.cooldown_enabled;
		var limMax = ( typeof fs.limit_max !== 'undefined' && fs.limit_max ) ? fs.limit_max : '';
		var cdMax = ( typeof fs.cooldown_max !== 'undefined' && fs.cooldown_max ) ? fs.cooldown_max : 1;
		var cdCount = ( typeof fs.cooldown_count !== 'undefined' && fs.cooldown_count ) ? fs.cooldown_count : 1;

		var paneHtml =
			'<div class="bfs-stab-pane-head">' +
				'<h3>Limits &amp; Cooldown</h3>' +
				'<p>Cap how many times this form can be submitted, and how often a visitor may submit.</p>' +
			'</div>' +

			/* ── Submission limit ── */
			'<div class="bfs-email-block">' +
				'<div class="bfs-email-block__head">' +
					'<span class="bfs-email-block__title">Total submission limit</span>' +
					'<label class="boldform-switch">' +
						'<input type="checkbox" id="bf-lim-enable"' + ( limOn ? ' checked' : '' ) + '>' +
						'<span class="boldform-switch__slider"></span>' +
					'</label>' +
				'</div>' +
				'<div class="bfs-email-block__body" id="bf-lim-body" style="padding-bottom:12px"' + ( limOn ? '' : ' hidden' ) + '>' +
					'<div class="boldform-setting-group" style="margin-bottom:0">' +
						'<label for="bf-lim-max">Maximum entries</label>' +
						'<input type="number" id="bf-lim-max" min="1" step="1" value="' + escHtml( limMax ) + '" placeholder="e.g. 100" style="width:100%">' +
						'<p style="margin:4px 0 0;font-size:11px;color:#94a3b8">The form stops accepting submissions once this many entries are received.</p>' +
					'</div>' +
					'<div class="boldform-setting-group" style="margin-top:10px;margin-bottom:0">' +
						'<label for="bf-lim-msg">Message when full <span style="font-weight:400;color:#94a3b8">(optional)</span></label>' +
						'<textarea id="bf-lim-msg" rows="2" placeholder="This form is no longer accepting submissions." style="width:100%">' + escHtml( fs.limit_reached_msg || '' ) + '</textarea>' +
					'</div>' +
				'</div>' +
			'</div>' +

			/* ── Cooldown ── */
			'<div class="bfs-email-block">' +
				'<div class="bfs-email-block__head">' +
					'<span class="bfs-email-block__title">Submission cooldown</span>' +
					'<label class="boldform-switch">' +
						'<input type="checkbox" id="bf-cd-enable"' + ( cdOn ? ' checked' : '' ) + '>' +
						'<span class="boldform-switch__slider"></span>' +
					'</label>' +
				'</div>' +
				'<div class="bfs-email-block__body" id="bf-cd-body" style="padding-bottom:12px"' + ( cdOn ? '' : ' hidden' ) + '>' +
					'<div class="boldform-setting-group" style="margin-bottom:0">' +
						'<label>Rate limit</label>' +
						'<div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">' +
							'<input type="number" id="bf-cd-max" min="1" step="1" value="' + escHtml( cdMax ) + '" style="width:70px">' +
							'<span style="font-size:12px;color:#64748b">submission(s) every</span>' +
							'<input type="number" id="bf-cd-count" min="1" step="1" value="' + escHtml( cdCount ) + '" style="width:70px">' +
							'<select id="bf-cd-unit" style="flex:1;min-width:110px">' + unitOptions( fs.cooldown_unit || 'hours' ) + '</select>' +
						'</div>' +
						'<p style="margin:4px 0 0;font-size:11px;color:#94a3b8">A visitor may submit at most this many times within the period.</p>' +
					'</div>' +
					'<div class="boldform-setting-group" style="margin-top:10px;margin-bottom:0">' +
						'<label for="bf-cd-by">Identify a visitor by</label>' +
						'<select id="bf-cd-by" style="width:100%">' + byOptions( fs.cooldown_by || 'ip' ) + '</select>' +
						'<p style="margin:4px 0 0;font-size:11px;color:#94a3b8">"Logged-in user" falls back to IP address for guests.</p>' +
					'</div>' +
					'<div class="boldform-setting-group" style="margin-top:10px;margin-bottom:0">' +
						'<label for="bf-cd-msg">Cooldown message <span style="font-weight:400;color:#94a3b8">(optional)</span></label>' +
						'<textarea id="bf-cd-msg" rows="2" placeholder="You have already submitted this form. Please try again later." style="width:100%">' + escHtml( fs.cooldown_msg || '' ) + '</textarea>' +
					'</div>' +
				'</div>' +
			'</div>';

		var $panel = $( '#boldform-form-settings-panel' );

		$panel.find( '.bfs-stab-nav-ext-slots' ).append(
			'<button type="button" class="bfs-stab-nav-item" data-stab="entrylimit" data-stab-order="40">' +
				'<span class="bfs-stab-nav-icon"><span class="dashicons dashicons-dashboard"></span></span>' +
				'<span class="bfs-stab-nav-text">' +
					'<span class="bfs-stab-nav-label">Limits</span>' +
					'<span class="bfs-stab-nav-desc">Entry cap &amp; cooldown</span>' +
				'</span>' +
				'<span class="bfs-stab-nav-arrow">&#8250;</span>' +
			'</button>'
		);

		$panel.find( '.bfs-stab-content' ).append(
			'<div class="bfs-stab-pane" data-pane="entrylimit">' + paneHtml + '</div>'
		);

		$panel.off( 'click.bf-lim-tab', '[data-stab="entrylimit"]' )
			.on( 'click.bf-lim-tab', '[data-stab="entrylimit"]', function () {
				$panel.find( '.bfs-stab-nav-item' ).removeClass( 'is-active' );
				$( this ).addClass( 'is-active' );
				$panel.find( '.bfs-stab-pane' ).removeClass( 'is-active' );
				$panel.find( '.bfs-stab-pane[data-pane="entrylimit"]' ).addClass( 'is-active' );
			} );

		$panel.off( 'change.bf-lim', '#bf-lim-enable' )
			.on( 'change.bf-lim', '#bf-lim-enable', function () {
				var on = $( this ).is( ':checked' );
				var $body = $panel.find( '#bf-lim-body' );
				if ( on ) { $body.removeAttr( 'hidden' ); } else { $body.attr( 'hidden', true ); }
			} );

		$panel.off( 'change.bf-cd', '#bf-cd-enable' )
			.on( 'change.bf-cd', '#bf-cd-enable', function () {
				var on = $( this ).is( ':checked' );
				var $body = $panel.find( '#bf-cd-body' );
				if ( on ) { $body.removeAttr( 'hidden' ); } else { $body.attr( 'hidden', true ); }
			} );
	} );

	$( document ).on( 'boldform:before_save', function ( e, formSettings ) {
		var $pane = $( '#boldform-form-settings-panel .bfs-stab-pane[data-pane="entrylimit"]' );
		if ( ! $pane.length ) { return; }
		$.extend( formSettings, collect( $pane ) );
	} );

} ( jQuery ) );
JS;
	}
}
