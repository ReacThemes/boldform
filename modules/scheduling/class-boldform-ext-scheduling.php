<?php
/**
 * Form Scheduling module for BoldForm.
 *
 * Allows each form to define:
 *   - open_date  : ISO-8601 datetime — form starts accepting submissions at this moment.
 *   - close_date : ISO-8601 datetime — form stops accepting submissions at this moment.
 *   - closed_message : Text/HTML shown to visitors when the form is outside its window.
 *   - before_message : Text shown before the open date.
 *   - schedule_tz    : IANA timezone string (default: WordPress site timezone).
 *
 * Behaviour
 * ---------
 *  • Both dates are optional — you can set only one or both.
 *  • "Open date" restricts the form from rendering OR accepting submissions before that moment.
 *  • "Close date" restricts after that moment.
 *  • When a form is outside its window the shortcode / block / widget output is replaced by the
 *    appropriate message. A noscript-friendly HTML comment is also emitted for debugging.
 *  • Submissions that arrive outside the window (direct POST / AJAX race) are rejected with
 *    the appropriate message — this cannot be bypassed by disabling JS.
 *
 * Builder integration
 * -------------------
 *  Extended injects a "Scheduling" tab into the form settings panel via the
 *  `boldform:form_settings_rendered` JS event. Settings are persisted via the
 *  `boldform_form_settings_extra` filter; the builder JS reads existing values
 *  directly from the `formSettings` object Core hands to that event, so no
 *  server-side "restore" filter is needed.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles form scheduling logic.
 */
class BoldForm_Ext_Scheduling implements BoldForm_Ext_Module_Interface {

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * Constructor.
	 *
	 * @param BoldForm_Ext $ext Extended instance.
	 */
	public function __construct( $ext ) {
		$this->ext = $ext;
	}

	/**
	 * Whether this module is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return $this->ext->is_module_enabled( 'scheduling' );
	}

	/**
	 * Registers hooks via the loader.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ): void {
		// Registered at file-load time in boldform.php for priority consistency.
	}

	// =========================================================================
	// Public API — called from boldform.php at file-load time
	// =========================================================================

	/**
	 * Registers all scheduling hooks.
	 *
	 * Called once from boldform.php so hook priority order is explicit.
	 *
	 * @return void
	 */
	public static function boot(): void {
		// 1. Persist scheduling settings (save) — kept UNCONDITIONAL so a lapsed
		//    license never strips a customer's saved scheduling config from a form.
		add_filter( 'boldform_form_settings_extra', array( __CLASS__, 'persist_settings' ), 10, 2 );

		// 2/3. The open/close window itself — also UNCONDITIONAL, for the same reason
		//    the central loader has a register_protective_hooks() channel: a schedule
		//    is a restriction, and gating it would reopen a form the admin scheduled
		//    to close, accepting submissions after their own deadline. On a
		//    never-activated install no form carries a schedule, so these are no-ops;
		//    it only matters after an explicit Deactivate. See
		//    BoldForm_Ext::register_hooks() for the full rationale.
		add_filter( 'boldform_form_output', array( __CLASS__, 'gate_output' ), 5, 4 );
		add_filter( 'boldform_gate_submission', array( __CLASS__, 'gate_submission' ), 5, 4 );

		// Scheduling is a Extended feature registered outside the central module loader
		// (BoldForm_Ext::register_hooks()), so it needs its own license gate here.
		// Only the authoring side is gated: while gated the builder never offers the
		// Scheduling tab, so no NEW schedule can be configured. Routed through
		// gates_ext_content() so it follows the same single policy switch as every
		// other runtime gate.
		if ( ! function_exists( 'boldform_ext' ) || boldform_ext()->gates_ext_content() ) {
			return;
		}

		// 4. Builder JS — inject Scheduling tab. The tab reads existing values straight
		//    from the formSettings object Core passes to boldform:form_settings_rendered.
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_builder_assets' ), 20 );
	}

	// =========================================================================
	// Settings persistence
	// =========================================================================

	/**
	 * Merges scheduling keys into the saved settings JSON.
	 *
	 * @param array<string, mixed> $extra           Existing extra keys.
	 * @param array<string, mixed> $settings_payload Raw payload from builder.
	 * @return array<string, mixed>
	 */
	public static function persist_settings( array $extra, array $settings_payload ): array {
		$open_date  = isset( $settings_payload['schedule_open_date'] )
			? sanitize_text_field( (string) $settings_payload['schedule_open_date'] )
			: '';
		$close_date = isset( $settings_payload['schedule_close_date'] )
			? sanitize_text_field( (string) $settings_payload['schedule_close_date'] )
			: '';
		$tz         = isset( $settings_payload['schedule_tz'] )
			? sanitize_text_field( (string) $settings_payload['schedule_tz'] )
			: '';

		// Validate datetime format (YYYY-MM-DDTHH:MM) — discard garbage.
		if ( '' !== $open_date && ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $open_date ) ) {
			$open_date = '';
		}
		if ( '' !== $close_date && ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $close_date ) ) {
			$close_date = '';
		}

		// Validate IANA timezone.
		if ( '' !== $tz ) {
			try {
				new DateTimeZone( $tz );
			} catch ( Exception $e ) {
				$tz = '';
			}
		}

		$extra['schedule_open_date']     = $open_date;
		$extra['schedule_close_date']    = $close_date;
		$extra['schedule_tz']            = $tz;
		$extra['schedule_closed_msg']    = isset( $settings_payload['schedule_closed_msg'] )
			? wp_kses_post( (string) $settings_payload['schedule_closed_msg'] )
			: '';
		$extra['schedule_before_msg']    = isset( $settings_payload['schedule_before_msg'] )
			? wp_kses_post( (string) $settings_payload['schedule_before_msg'] )
			: '';
		$extra['schedule_show_countdown'] = ! empty( $settings_payload['schedule_show_countdown'] );

		return $extra;
	}

	// =========================================================================
	// Gate logic
	// =========================================================================

	/**
	 * Resolves whether the form is currently inside its scheduling window.
	 *
	 * @param array<string, mixed> $settings Form settings.
	 * @return array{ open: bool, before: bool, after: bool, open_ts: int|null, close_ts: int|null }
	 */
	public static function resolve_window( array $settings ): array {
		$open_date  = $settings['schedule_open_date']  ?? '';
		$close_date = $settings['schedule_close_date'] ?? '';

		// No scheduling configured — always open.
		if ( '' === $open_date && '' === $close_date ) {
			return array( 'open' => true, 'before' => false, 'after' => false, 'open_ts' => null, 'close_ts' => null );
		}

		// Determine timezone.
		$tz_string = isset( $settings['schedule_tz'] ) && '' !== $settings['schedule_tz']
			? $settings['schedule_tz']
			: wp_timezone_string();

		try {
			$tz = new DateTimeZone( $tz_string );
		} catch ( Exception $e ) {
			$tz = wp_timezone();
		}

		$now = new DateTimeImmutable( 'now', $tz );

		$open_ts  = null;
		$close_ts = null;

		if ( '' !== $open_date ) {
			try {
				$open_ts = ( new DateTimeImmutable( $open_date, $tz ) )->getTimestamp();
			} catch ( Exception $e ) {
				$open_ts = null;
			}
		}

		if ( '' !== $close_date ) {
			try {
				$close_ts = ( new DateTimeImmutable( $close_date, $tz ) )->getTimestamp();
			} catch ( Exception $e ) {
				$close_ts = null;
			}
		}

		$now_ts = $now->getTimestamp();
		$before = null !== $open_ts  && $now_ts < $open_ts;
		$after  = null !== $close_ts && $now_ts >= $close_ts;
		$is_open = ! $before && ! $after;

		return array(
			'open'     => $is_open,
			'before'   => $before,
			'after'    => $after,
			'open_ts'  => $open_ts,
			'close_ts' => $close_ts,
		);
	}

	/**
	 * Builds the segmented countdown HTML block (Days / Hours / Minutes / Seconds).
	 *
	 * @param int    $target_ts  Unix timestamp the countdown targets.
	 * @param string $label      Eyebrow label ("Opens in").
	 * @return string
	 */
	private static function build_countdown( int $target_ts, string $label ): string {
		$uid = 'bf-scd-' . wp_rand( 1000, 9999 );

		$units = array(
			'days'    => __( 'Days', 'boldform' ),
			'hours'   => __( 'Hours', 'boldform' ),
			'minutes' => __( 'Minutes', 'boldform' ),
			'seconds' => __( 'Seconds', 'boldform' ),
		);

		$boxes = '';
		$i     = 0;
		foreach ( $units as $unit => $caption ) {
			if ( $i > 0 ) {
				$boxes .= '<span class="bf-scd-sep" aria-hidden="true">:</span>';
			}
			$boxes .= sprintf(
				'<div class="bf-scd-unit"><span class="bf-scd-num" data-unit="%1$s">00</span><span class="bf-scd-cap">%2$s</span></div>',
				esc_attr( $unit ),
				esc_html( $caption )
			);
			++$i;
		}

		// Seconds remaining computed SERVER-SIDE so the countdown is anchored to the
		// site's clock, not the visitor's. The JS ticks down from this value using a
		// local elapsed-time delta — immune to a wrong/skewed client clock (the old
		// `data-target` vs `Date.now()` approach showed 00:00:00:00 on any machine
		// whose clock ran ahead of the server, or on a cached page).
		$remaining = max( 0, $target_ts - time() );

		return sprintf(
			'<div class="bf-schedule-countdown" id="%1$s" data-remaining="%2$d" role="timer" aria-label="%3$s">' .
				'<span class="bf-scd-eyebrow">%4$s</span>' .
				'<div class="bf-scd-units">%5$s</div>' .
			'</div>',
			esc_attr( $uid ),
			esc_attr( (string) $remaining ),
			esc_attr( $label ),
			esc_html( $label ),
			$boxes // Already escaped piecewise above.
		);
	}

	/**
	 * Builds the before/closed scheduling card.
	 *
	 * @param string   $message    Custom message (may contain HTML).
	 * @param string   $fallback   Default message string.
	 * @param bool     $countdown  Whether to show a countdown timer.
	 * @param int|null $target_ts  Countdown target timestamp.
	 * @param string   $cd_label   Countdown eyebrow label.
	 * @param int|null $reload_ts  Auto-reload moment (form opens), or null.
	 * @param string   $state      'before' | 'after' — drives icon + accent.
	 * @return string HTML.
	 */
	private static function build_message_html(
		string $message,
		string $fallback,
		bool $countdown,
		?int $target_ts,
		string $cd_label,
		?int $reload_ts = null,
		string $state = 'before',
		string $accent = ''
	): string {
		$text = '' !== trim( $message ) ? $message : $fallback;

		// Inline SVG icon — clock for "before", padlock for "after".
		if ( 'after' === $state ) {
			$icon = '<svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>';
		} else {
			$icon = '<svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>';
		}

		// No static heading — only the message from form settings (or its translatable
		// fallback) is shown beneath the icon.
		$inner  = '<div class="bf-schedule-card__icon">' . $icon . '</div>';
		$inner .= '<div class="bf-schedule-notice">' . wp_kses_post( $text ) . '</div>';

		if ( $countdown && null !== $target_ts && $target_ts > time() ) {
			$inner .= self::build_countdown( $target_ts, $cd_label );
		}

		// Match the form's design-theme accent (its button background colour, which every
		// theme + custom picker bakes into button_background_color). Applied inline so the
		// card's top bar and icon follow the form's colour — for BOTH states. When a form
		// has no theme accent the "after/closed" card falls back to its semantic red (the
		// `.bf-schedule-card--after` CSS rule), the "before" card to the form default blue.
		$accent_attr = '' !== $accent ? ' style="--bf-scd-accent:' . esc_attr( $accent ) . '"' : '';

		$card = '<div class="bf-schedule-card bf-schedule-card--' . esc_attr( $state ) . '"' . $accent_attr . '>' . $inner . '</div>';

		// Server-computed seconds until the form opens, so the auto-reload fires off the
		// site clock (not the visitor's) — same rationale as the countdown remaining.
		$reload_attr = null !== $reload_ts ? ' data-reload-in="' . esc_attr( (string) max( 0, $reload_ts - time() ) ) . '"' : '';

		self::enqueue_countdown_assets();

		return '<div class="bf-schedule-wrap"' . $reload_attr . '>' . $card . '</div>';
	}

	/**
	 * Enqueues countdown CSS + JS once per page via WordPress enqueue API.
	 *
	 * @return void
	 */
	private static function enqueue_countdown_assets(): void {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;

		wp_add_inline_style(
			'boldform-frontend',
			'.bf-schedule-wrap{margin:16px 0}
.bf-schedule-card{--bf-scd-accent:var(--bf-button-bg,#2f80ed);position:relative;overflow:hidden;text-align:center;padding:36px 28px;border:1px solid #e5e9f0;border-radius:16px;background:#fff;box-shadow:0 1px 2px rgba(16,24,40,.04),0 8px 28px -12px rgba(16,24,40,.12)}
.bf-schedule-card::before{content:"";position:absolute;inset:0 0 auto 0;height:4px;background:var(--bf-scd-accent)}
.bf-schedule-card--after{--bf-scd-accent:#dc2626}
.bf-schedule-card__icon{display:inline-flex;align-items:center;justify-content:center;width:56px;height:56px;margin:0 auto 16px;border-radius:50%;color:var(--bf-scd-accent);background:#eef2ff;background:color-mix(in srgb,var(--bf-scd-accent) 12%,#fff)}
.bf-schedule-card--after .bf-schedule-card__icon{background:#fef2f2;background:color-mix(in srgb,var(--bf-scd-accent) 12%,#fff)}
.bf-schedule-notice{max-width:460px;margin:0 auto;color:#1f2937;font-size:17px;font-weight:600;line-height:1.5}
.bf-schedule-countdown{margin-top:24px}
.bf-scd-eyebrow{display:block;font-size:11px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:#9aa3b2;margin-bottom:12px}
.bf-scd-units{display:flex;align-items:flex-start;justify-content:center;gap:10px}
.bf-scd-unit{display:flex;flex-direction:column;align-items:center;gap:8px;min-width:64px}
.bf-scd-num{display:flex;align-items:center;justify-content:center;width:100%;padding:12px 6px;font-size:30px;font-weight:800;line-height:1;font-variant-numeric:tabular-nums;color:#111827;background:#f6f8fb;border:1px solid #e5e9f0;border-radius:12px;box-shadow:inset 0 -2px 0 rgba(16,24,40,.04)}
.bf-scd-cap{font-size:11px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:#9aa3b2}
.bf-scd-sep{align-self:flex-start;padding-top:10px;font-size:26px;font-weight:700;line-height:1;color:#d1d7e0}
@media (max-width:420px){.bf-schedule-card{padding:28px 16px}.bf-scd-units{gap:6px}.bf-scd-unit{min-width:0;flex:1}.bf-scd-num{font-size:22px;padding:10px 4px}.bf-scd-sep{display:none}}'
		);

		self::enqueue_countdown_script();
	}

	/**
	 * Enqueues just the countdown/auto-reload behaviour (no card CSS).
	 *
	 * Split from enqueue_countdown_assets() so an *open* form — which only needs
	 * the auto-reload timer, never the gate card — does not also pull in the
	 * card stylesheet it will never use.
	 *
	 * The behaviour ships as an ordinary footer asset rather than as inline JS.
	 * It reads everything it needs from server-rendered data attributes
	 * (data-remaining, data-reload-in), so it carries no configuration and needs
	 * no companion inline script — which sidesteps the reason the old
	 * implementation went inline: wp_add_inline_script() on an already-printed
	 * handle is silently dropped when this filter runs under a block (FSE) theme.
	 * A script enqueued here still prints, because wp_footer always runs after
	 * the template has rendered its content in both classic and block themes.
	 *
	 * @return void
	 */
	private static function enqueue_countdown_script(): void {
		$js_path = BOLDFORM_EXT_PATH . 'modules/scheduling/assets/scheduling-countdown.js';
		$js_ver  = file_exists( $js_path ) ? (string) filemtime( $js_path ) : BOLDFORM_EXT_VERSION;
		wp_enqueue_script(
			'boldform-ext-scheduling-countdown',
			BOLDFORM_EXT_URL . 'modules/scheduling/assets/scheduling-countdown.js',
			array(),
			$js_ver,
			true
		);
	}

	/**
	 * Gates form HTML output — replaces with message when outside scheduling window.
	 *
	 * Hooked to `boldform_form_output` at priority 5 (before other Extended filters).
	 *
	 * @param string               $html        Rendered form HTML.
	 * @param int                  $form_id     Form ID.
	 * @param object               $form_record DB row.
	 * @param array<string, mixed> $settings    Form settings.
	 * @return string
	 */
	public static function gate_output( string $html, int $form_id, $form_record, array $settings ): string {
		$window = self::resolve_window( $settings );

		if ( $window['open'] ) {
			// If there's a close date in the future, schedule a reload so the form
			// disappears exactly when it closes — no manual refresh needed. The delay
			// rides on a hidden marker element read by the countdown asset, rather
			// than on inline JS (disallowed by Envato's plugin requirements, and
			// dropped outright on an already-printed handle under block themes).
			// Seconds, server-computed, so the reload follows the site clock.
			if ( null !== $window['close_ts'] && $window['close_ts'] > time() ) {
				self::enqueue_countdown_script();

				$html .= '<div class="bf-schedule-reload" data-reload-in="'
					. esc_attr( (string) max( 0, $window['close_ts'] - time() ) )
					. '" hidden></div>';
			}
			return $html;
		}

		$show_cd = ! empty( $settings['schedule_show_countdown'] );

		// The form's design-theme accent — every theme + the custom picker bakes its
		// colour into button_background_color, so this is the form's primary colour.
		$accent = '';
		if ( ! empty( $settings['button_background_color'] ) ) {
			$accent = (string) sanitize_hex_color( (string) $settings['button_background_color'] );
		}

		if ( $window['before'] ) {
			$msg = $settings['schedule_before_msg'] ?? '';
			return self::build_message_html(
				$msg,
				__( 'This form is not open yet. Please check back later.', 'boldform' ),
				$show_cd,
				$window['open_ts'],
				__( 'Opens in', 'boldform' ),
				$window['open_ts'],   // auto-reload when form opens
				'before',
				$accent
			);
		}

		// After close — no auto-reload (form stays closed).
		$msg = $settings['schedule_closed_msg'] ?? '';
		return self::build_message_html(
			$msg,
			__( 'This form is now closed and no longer accepting submissions.', 'boldform' ),
			false,
			null,
			'',
			null,
			'after',
			$accent
		);
	}

	/**
	 * Gates form submissions — rejects when outside scheduling window.
	 *
	 * Hooked to `boldform_gate_submission` (filter) at priority 5.
	 * Returns an error array to short-circuit the submission, or null to proceed.
	 *
	 * @param array<string, mixed>|null    $block    Previous gate result (pass through if already set).
	 * @param int                          $form_id  Form ID.
	 * @param array<string, mixed>         $settings Form settings.
	 * @param array<string, mixed>         $request  Raw request.
	 * @return array<string, mixed>|null
	 */
	public static function gate_submission( $block, int $form_id, array $settings, array $request ) {
		// Another gate already rejected — honour it.
		if ( is_array( $block ) && isset( $block['success'] ) && false === $block['success'] ) {
			return $block;
		}

		$window = self::resolve_window( $settings );

		if ( $window['open'] ) {
			return null;
		}

		if ( $window['before'] ) {
			$msg = ! empty( $settings['schedule_before_msg'] )
				? wp_strip_all_tags( $settings['schedule_before_msg'] )
				: __( 'This form is not open yet. Please check back later.', 'boldform' );
			return array( 'success' => false, 'message' => $msg );
		}

		$msg = ! empty( $settings['schedule_closed_msg'] )
			? wp_strip_all_tags( $settings['schedule_closed_msg'] )
			: __( 'This form is now closed and no longer accepting submissions.', 'boldform' );
		return array( 'success' => false, 'message' => $msg );
	}

	// =========================================================================
	// Builder assets
	// =========================================================================

	/**
	 * Injects the scheduling tab into the form settings builder panel.
	 *
	 * @return void
	 */
	public static function enqueue_builder_assets(): void {
		if ( ! wp_script_is( 'boldform-builder', 'enqueued' ) ) {
			return;
		}

		// The pane is injected into Core's builder; ship its own stylesheet for the
		// .bfs-email-block structure (Core has no styles for it). Cache-bust by
		// file mtime so edits show without a hard refresh.
		$css_path = BOLDFORM_EXT_PATH . 'modules/scheduling/assets/scheduling-builder.css';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : BOLDFORM_EXT_VERSION;
		wp_enqueue_style(
			'boldform-ext-scheduling',
			BOLDFORM_EXT_URL . 'modules/scheduling/assets/scheduling-builder.css',
			array( 'boldform-builder' ),
			$css_ver
		);

		// Retrieve the site timezone for use as default in the JS.
		$site_tz = wp_timezone_string();

		// Build a compact list of common IANA timezones for the dropdown.
		// We use wp_timezone_choice() server-side then pass the raw list.
		$tz_list = self::get_timezone_list();

		$js_path = BOLDFORM_EXT_PATH . 'modules/scheduling/assets/scheduling-builder.js';
		$js_ver  = file_exists( $js_path ) ? (string) filemtime( $js_path ) : BOLDFORM_EXT_VERSION;
		wp_enqueue_script(
			'boldform-ext-scheduling-builder',
			BOLDFORM_EXT_URL . 'modules/scheduling/assets/scheduling-builder.js',
			array( 'jquery', 'boldform-builder' ),
			$js_ver,
			true
		);

		wp_localize_script(
			'boldform-ext-scheduling-builder',
			'boldformExtSchedulingBuilder',
			array(
				'siteTimezone' => $site_tz,
				'timezones'    => $tz_list,
				'i18n'         => array(
					'title'                => __( 'Scheduling', 'boldform' ),
					'intro'                => __( 'Automatically open and close this form at specific dates and times.', 'boldform' ),
					'timezone'             => __( 'Timezone', 'boldform' ),
					'timezoneNote'         => __( 'All dates below are interpreted in this timezone.', 'boldform' ),
					'openTitle'            => __( 'Open Date & Time', 'boldform' ),
					'openLabel'            => __( 'Form opens at', 'boldform' ),
					'beforeMsgLabel'       => __( 'Message before opening', 'boldform' ),
					'beforeMsgPlaceholder' => __( 'This form is not open yet. Please check back later.', 'boldform' ),
					'countdownLabel'       => __( 'Show countdown timer', 'boldform' ),
					'closeTitle'           => __( 'Close Date & Time', 'boldform' ),
					'closeLabel'           => __( 'Form closes at', 'boldform' ),
					'closedMsgLabel'       => __( 'Message after closing', 'boldform' ),
					'closedMsgPlaceholder' => __( 'This form is now closed and no longer accepting submissions.', 'boldform' ),
					'optional'             => __( '(optional)', 'boldform' ),
					'navLabel'             => __( 'Scheduling', 'boldform' ),
					'navDesc'              => __( 'Auto open / close by date', 'boldform' ),
				),
			)
		);
	}

	/**
	 * Returns a curated list of IANA timezone => label pairs.
	 *
	 * @return array<string, string>
	 */
	private static function get_timezone_list(): array {
		$zones = array(
			'Pacific/Honolulu'     => 'Hawaii (UTC-10)',
			'America/Anchorage'    => 'Alaska (UTC-9)',
			'America/Los_Angeles'  => 'Pacific Time (UTC-8)',
			'America/Denver'       => 'Mountain Time (UTC-7)',
			'America/Chicago'      => 'Central Time (UTC-6)',
			'America/New_York'     => 'Eastern Time (UTC-5)',
			'America/Sao_Paulo'    => 'São Paulo (UTC-3)',
			'America/Argentina/Buenos_Aires' => 'Buenos Aires (UTC-3)',
			'Atlantic/Reykjavik'   => 'Reykjavik / UTC (UTC+0)',
			'Europe/London'        => 'London (UTC+0/+1)',
			'Europe/Paris'         => 'Paris / Berlin (UTC+1/+2)',
			'Europe/Helsinki'      => 'Helsinki / Tallinn (UTC+2/+3)',
			'Europe/Moscow'        => 'Moscow (UTC+3)',
			'Asia/Dubai'           => 'Dubai (UTC+4)',
			'Asia/Karachi'         => 'Karachi (UTC+5)',
			'Asia/Kolkata'         => 'Mumbai / New Delhi (UTC+5:30)',
			'Asia/Dhaka'           => 'Dhaka (UTC+6)',
			'Asia/Bangkok'         => 'Bangkok / Jakarta (UTC+7)',
			'Asia/Singapore'       => 'Singapore / Kuala Lumpur (UTC+8)',
			'Asia/Tokyo'           => 'Tokyo (UTC+9)',
			'Australia/Sydney'     => 'Sydney (UTC+10/+11)',
			'Pacific/Auckland'     => 'Auckland (UTC+12/+13)',
			'UTC'                  => 'UTC',
		);

		// Prepend the site timezone if it's not already in the list.
		$site_tz = wp_timezone_string();
		if ( $site_tz && ! isset( $zones[ $site_tz ] ) ) {
			$zones = array(
				$site_tz => sprintf(
					/* translators: %s: the site's own IANA timezone name, e.g. Europe/Berlin. */
					__( '%s (site default)', 'boldform' ),
					$site_tz
				),
			) + $zones;
		}

		return $zones;
	}

}
