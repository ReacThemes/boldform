<?php
/**
 * Save & Resume module for BoldForm.
 *
 * Lets a visitor save a half-finished form and return to it later through a
 * private resume link (optionally emailed to them), significantly reducing
 * drop-off on long forms.
 *
 * How it works
 * ------------
 *  • Per form (Form Settings → Save & Resume): enable the feature, set the
 *    button label, the link lifetime (days), and whether to email the link.
 *  • On the front end a "Save and continue later" button is injected next to
 *    the submit button. Clicking it serialises the form and POSTs it to the
 *    `boldform_ext_save_progress` AJAX endpoint, which stores the values in the
 *    Extended-owned `boldform_saved_progress` table under a random token and returns
 *    a resume URL (current page + `?bf_resume=<token>`).
 *  • Visiting that URL re-renders the form; the module looks the token up, and
 *    if it is valid and unexpired for this form, hands the saved values to the
 *    front-end script which prefills every field.
 *  • A daily cron event purges expired rows.
 *
 * Security
 * --------
 *  • The table stores only a SHA-256 *hash* of the token — the plaintext token
 *    lives solely in the resume URL, so a DB leak cannot be replayed.
 *  • Saving is nonce-protected and rate-limited per IP.
 *  • Sensitive field types (password, captcha, file) are never persisted.
 *  • The resume token is the sole credential for a magic link — it grants access
 *    only to the visitor's own in-progress values, and expires.
 *
 * Builder integration
 * -------------------
 *  Injects a "Save & Resume" pane into the form settings panel via the
 *  `boldform:form_settings_rendered` JS event; values persist through the
 *  `boldform_form_settings_extra` filter (same contract the scheduling module
 *  uses), so no server-side restore filter is needed.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles the Save & Resume feature.
 */
class BoldForm_Ext_Save_Resume implements BoldForm_Ext_Module_Interface {

	/**
	 * Feature-module key (Settings → Features toggle + is_module_enabled()).
	 */
	const MODULE_KEY = 'save_resume';

	/**
	 * AJAX action for saving progress.
	 */
	const SAVE_ACTION = 'boldform_ext_save_progress';

	/**
	 * Query var carrying the resume token on the form page.
	 */
	const QUERY_VAR = 'bf_resume';

	/**
	 * Daily cleanup cron hook.
	 */
	const CLEANUP_HOOK = 'boldform_ext_save_resume_cleanup';

	/**
	 * Option holding the module's schema version (self-heal install).
	 */
	const DB_OPTION = 'boldform_ext_save_resume_db';

	/**
	 * Current schema version — bump to trigger a self-heal dbDelta.
	 */
	const DB_VERSION = '1';

	/**
	 * Default link lifetime, in days.
	 */
	const DEFAULT_EXPIRY_DAYS = 30;

	/**
	 * Hard cap on the stored payload size, in bytes.
	 */
	const MAX_PAYLOAD_BYTES = 200000;

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * Whether front-end assets have been enqueued this request.
	 *
	 * @var bool
	 */
	private $assets_done = false;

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
		return $this->ext->is_module_enabled( self::MODULE_KEY );
	}

	/**
	 * Registers hooks via the loader (only called when the module is enabled).
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ): void {
		// Builder pane.
		$loader->add_action( 'admin_enqueue_scripts', $this, 'enqueue_builder_assets', 20 );

		// Front end: prepare the save button + resume prefill for eligible forms.
		$loader->add_filter( 'boldform_form_output', $this, 'maybe_setup_frontend', 20, 4 );

		// AJAX save (public — logged-in and guests).
		$loader->add_action( 'wp_ajax_' . self::SAVE_ACTION, $this, 'ajax_save_progress' );
		$loader->add_action( 'wp_ajax_nopriv_' . self::SAVE_ACTION, $this, 'ajax_save_progress' );
	}

	/**
	 * Registers settings persistence and expiry cleanup, regardless of license or toggle.
	 *
	 * Two separate reasons this can't sit in register_hooks():
	 *
	 * 1. Core rebuilds a form's settings blob as array_merge( $core, $extra ) on every
	 *    save, so gating the filter would delete all four save_resume_* keys on the
	 *    next save of any form.
	 * 2. The saved-progress table holds partially-completed submissions — names, email
	 *    addresses, answers — under a promise that they are deleted after the form's
	 *    expiry window. That promise outlives the license. Gating the cleanup would
	 *    leave the daily cron event scheduled with no listener, so rows past
	 *    `expires_at` would be retained forever: unbounded table growth, and a data
	 *    retention commitment quietly broken. The table install is self-healing and
	 *    guarded by an option compare, so it is safe to run from here too.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader instance.
	 * @return void
	 */
	public function register_persistent_hooks( BoldForm_Ext_Loader $loader ): void {
		// Persist per-form settings on save.
		$loader->add_filter( 'boldform_form_settings_extra', $this, 'persist_settings', 10, 2 );

		// Ensure the table exists (self-heal for installs that upgraded without
		// a full reactivation). Cheap: an option compare guards the dbDelta.
		$this->maybe_install_table();

		// Daily cleanup of expired rows.
		$loader->add_action( self::CLEANUP_HOOK, $this, 'cleanup_expired' );
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
		}
	}

	// =========================================================================
	// Schema
	// =========================================================================

	/**
	 * Returns the fully-qualified saved-progress table name.
	 *
	 * @return string
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'boldform_saved_progress';
	}

	/**
	 * Creates the saved-progress table if this install has not built it yet.
	 *
	 * Idempotent and guarded by an option so the dbDelta runs at most once per
	 * schema version. The canonical schema also lives in the activator (fresh
	 * installs); this is the belt-and-braces path for existing installs.
	 *
	 * @return void
	 */
	private function maybe_install_table(): void {
		if ( (string) get_option( self::DB_OPTION, '' ) === self::DB_VERSION ) {
			return;
		}

		global $wpdb;
		$table           = $this->table();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			form_id bigint(20) unsigned NOT NULL DEFAULT 0,
			token_hash char(64) NOT NULL DEFAULT '',
			data_json longtext NOT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			expires_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash),
			KEY form_id (form_id),
			KEY expires_at (expires_at)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( self::DB_OPTION, self::DB_VERSION, false );
	}

	// =========================================================================
	// Settings persistence
	// =========================================================================

	/**
	 * Merges Save & Resume keys into the saved settings JSON.
	 *
	 * @param array<string, mixed> $extra            Existing extra keys.
	 * @param array<string, mixed> $settings_payload Raw payload from the builder.
	 * @return array<string, mixed>
	 */
	public function persist_settings( array $extra, array $settings_payload ): array {
		$extra['save_resume_enabled'] = ! empty( $settings_payload['save_resume_enabled'] );

		$button_text = isset( $settings_payload['save_resume_button_text'] )
			? sanitize_text_field( (string) $settings_payload['save_resume_button_text'] )
			: '';
		$extra['save_resume_button_text'] = $button_text;

		$days = isset( $settings_payload['save_resume_expiry_days'] )
			? absint( $settings_payload['save_resume_expiry_days'] )
			: self::DEFAULT_EXPIRY_DAYS;
		$extra['save_resume_expiry_days'] = max( 1, min( 365, $days ) );

		$extra['save_resume_email'] = ! empty( $settings_payload['save_resume_email'] );

		return $extra;
	}

	/**
	 * Reads the resolved Save & Resume settings for a form from its settings row.
	 *
	 * @param int $form_id Form ID.
	 * @return array{enabled: bool, button_text: string, expiry_days: int, email: bool}|null
	 */
	private function get_form_config( int $form_id ): ?array {
		$settings = $this->load_form_settings( $form_id );
		if ( null === $settings ) {
			return null;
		}

		return array(
			'enabled'     => ! empty( $settings['save_resume_enabled'] ),
			'button_text' => isset( $settings['save_resume_button_text'] ) && '' !== $settings['save_resume_button_text']
				? (string) $settings['save_resume_button_text']
				: __( 'Save and continue later', 'boldform' ),
			'expiry_days' => isset( $settings['save_resume_expiry_days'] )
				? max( 1, min( 365, (int) $settings['save_resume_expiry_days'] ) )
				: self::DEFAULT_EXPIRY_DAYS,
			'email'       => ! empty( $settings['save_resume_email'] ),
		);
	}

	/**
	 * Loads and decodes a form's settings_json from Core's forms table.
	 *
	 * @param int $form_id Form ID.
	 * @return array<string, mixed>|null
	 */
	private function load_form_settings( int $form_id ): ?array {
		$row = $this->load_form_row( $form_id );
		if ( null === $row || empty( $row->settings_json ) ) {
			return null;
		}

		$decoded = json_decode( (string) $row->settings_json, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Loads a form row (fields_json + settings_json) from Core's forms table.
	 *
	 * @param int $form_id Form ID.
	 * @return object|null
	 */
	private function load_form_row( int $form_id ) {
		if ( $form_id <= 0 || ! function_exists( 'boldform' ) ) {
			return null;
		}

		global $wpdb;
		$table = boldform()->get_forms_table_name();

		return $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT fields_json, settings_json FROM `{$table}` WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$form_id
			)
		);
	}

	// =========================================================================
	// Front end — setup (button + resume prefill)
	// =========================================================================

	/**
	 * Enqueues assets + localises per-form config for forms with the feature on.
	 *
	 * Hooked to `boldform_form_output`. Returns the HTML unchanged — the button
	 * is injected client-side after `.boldform-form__submit`.
	 *
	 * The Save & Resume keys are read from the raw `settings_json` on the form
	 * record, NOT the normalised `$settings` array — Core's front-end settings
	 * normaliser is a hardcoded allowlist that does not carry this module's keys,
	 * so reading the record keeps the feature self-contained (no Core change).
	 *
	 * @param string               $html        Rendered form HTML.
	 * @param int                  $form_id     Form ID.
	 * @param object               $form_record DB row (has ->fields_json, ->settings_json).
	 * @param array<string, mixed> $settings    Normalised form settings (unused here).
	 * @return string
	 */
	public function maybe_setup_frontend( string $html, int $form_id, $form_record, array $settings ): string {
		$decoded = ( is_object( $form_record ) && ! empty( $form_record->settings_json ) )
			? json_decode( (string) $form_record->settings_json, true )
			: null;

		if ( ! is_array( $decoded ) || empty( $decoded['save_resume_enabled'] ) ) {
			return $html;
		}

		$this->enqueue_frontend_assets();

		$button_text = isset( $decoded['save_resume_button_text'] ) && '' !== $decoded['save_resume_button_text']
			? (string) $decoded['save_resume_button_text']
			: __( 'Save and continue later', 'boldform' );

		$config = array(
			'buttonText' => $button_text,
			'nonce'      => wp_create_nonce( 'boldform_ext_save_' . $form_id ),
			'i18n'       => array(
				'saving'     => __( 'Saving…', 'boldform' ),
				'savedTitle' => __( 'Your progress is saved', 'boldform' ),
				'savedBody'  => __( 'Use this private link to continue where you left off:', 'boldform' ),
				'emailed'    => __( 'We also emailed the link to you.', 'boldform' ),
				'copy'       => __( 'Copy link', 'boldform' ),
				'copied'     => __( 'Copied!', 'boldform' ),
				'error'      => __( 'Sorry, your progress could not be saved. Please try again.', 'boldform' ),
				'resumed'    => __( 'Welcome back — we restored your saved progress.', 'boldform' ),
			),
		);

		// If this page carries a resume token for THIS form, attach the saved data.
		$resume = $this->maybe_get_resume_data( $form_id );
		if ( null !== $resume ) {
			$config['resumeData'] = $resume;
		}

		$this->push_form_config( $form_id, $config );

		return $html;
	}

	/**
	 * Registers + enqueues the front-end script/style once per request.
	 *
	 * @return void
	 */
	private function enqueue_frontend_assets(): void {
		if ( $this->assets_done ) {
			return;
		}
		$this->assets_done = true;

		$base    = BOLDFORM_EXT_URL . 'modules/save-resume/assets/';
		$dir     = BOLDFORM_EXT_PATH . 'modules/save-resume/assets/';
		$js_ver  = file_exists( $dir . 'save-resume-frontend.js' ) ? (string) filemtime( $dir . 'save-resume-frontend.js' ) : BOLDFORM_EXT_VERSION;
		$css_ver = file_exists( $dir . 'save-resume-frontend.css' ) ? (string) filemtime( $dir . 'save-resume-frontend.css' ) : BOLDFORM_EXT_VERSION;

		wp_enqueue_style( 'boldform-ext-save-resume', $base . 'save-resume-frontend.css', array(), $css_ver );
		// Depend on Core's frontend handle so this script PRINTS after it and our
		// jQuery-ready callback registers AFTER Core's — the prefill must run after
		// Core initialises its field widgets (slider label, custom select) so
		// setting values re-syncs their visuals. The dependency is declared
		// unconditionally: WordPress resolves it at print time (when a rendered
		// form has always enqueued `boldform-frontend`), even though that
		// handle is not yet registered at this early enqueue point.
		wp_enqueue_script( 'boldform-ext-save-resume', $base . 'save-resume-frontend.js', array( 'jquery', 'boldform-frontend' ), $js_ver, true );

		wp_localize_script(
			'boldform-ext-save-resume',
			'boldformSaveResumeBase',
			array( 'ajaxUrl' => admin_url( 'admin-ajax.php' ) )
		);
	}

	/**
	 * Pushes a single form's config onto the shared front-end object.
	 *
	 * Uses an inline script on the module's own handle (not Core's shared
	 * frontend handle, whose inline-after data is dropped under block themes).
	 *
	 * @param int                  $form_id Form ID.
	 * @param array<string, mixed> $config  Per-form config.
	 * @return void
	 */
	private function push_form_config( int $form_id, array $config ): void {
		$js = 'window.boldformSaveResume=window.boldformSaveResume||{forms:{}};'
			. 'window.boldformSaveResume.forms[' . $form_id . ']=' . wp_json_encode( $config ) . ';';

		wp_add_inline_script( 'boldform-ext-save-resume', $js );
	}

	/**
	 * Returns saved field values if the current request is a valid resume for the form.
	 *
	 * The token in the URL is the sole credential (a magic link), so no nonce is
	 * required; validity + expiry + form match are enforced against the stored hash.
	 *
	 * @param int $form_id Form ID being rendered.
	 * @return array<string, mixed>|null Field name => value(s), or null.
	 */
	private function maybe_get_resume_data( int $form_id ): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- token IS the credential.
		if ( empty( $_GET[ self::QUERY_VAR ] ) ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token = sanitize_text_field( wp_unslash( (string) $_GET[ self::QUERY_VAR ] ) );
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			return null;
		}

		global $wpdb;
		$table = $this->table();
		$hash  = hash( 'sha256', $token );

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT form_id, data_json, expires_at FROM `{$table}` WHERE token_hash = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$hash
			)
		);

		if ( null === $row || (int) $row->form_id !== $form_id ) {
			return null;
		}

		// Expired? (compare in UTC; expires_at is stored as GMT.)
		if ( strtotime( (string) $row->expires_at . ' UTC' ) < time() ) {
			return null;
		}

		$data = json_decode( (string) $row->data_json, true );
		return is_array( $data ) ? $data : null;
	}

	// =========================================================================
	// AJAX — save progress
	// =========================================================================

	/**
	 * Stores the current form values and returns a resume link.
	 *
	 * @return void
	 */
	public function ajax_save_progress(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked explicitly below.
		$form_id = isset( $_POST['boldform_form_id'] ) ? absint( $_POST['boldform_form_id'] ) : 0;
		$nonce   = isset( $_POST['save_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['save_nonce'] ) ) : '';

		if ( ! $form_id || ! wp_verify_nonce( $nonce, 'boldform_ext_save_' . $form_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'boldform' ) ), 403 );
		}

		$config = $this->get_form_config( $form_id );
		if ( null === $config || ! $config['enabled'] ) {
			wp_send_json_error( array( 'message' => __( 'Saving is not enabled for this form.', 'boldform' ) ), 403 );
		}

		if ( $this->is_rate_limited() ) {
			wp_send_json_error( array( 'message' => __( 'Too many save attempts. Please wait a moment and try again.', 'boldform' ) ), 429 );
		}

		// Collect the field values, skipping control + sensitive keys.
		$data = $this->collect_values( $form_id );
		if ( empty( $data ) ) {
			wp_send_json_error( array( 'message' => __( 'There is nothing to save yet.', 'boldform' ) ), 400 );
		}

		$json = wp_json_encode( $data );
		if ( false === $json || strlen( $json ) > self::MAX_PAYLOAD_BYTES ) {
			wp_send_json_error( array( 'message' => __( 'This form is too large to save.', 'boldform' ) ), 413 );
		}

		// Generate the token; store only its hash.
		$token = bin2hex( random_bytes( 32 ) );
		$hash  = hash( 'sha256', $token );

		$expires_at = gmdate( 'Y-m-d H:i:s', time() + ( $config['expiry_days'] * DAY_IN_SECONDS ) );

		global $wpdb;
		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$this->table(),
			array(
				'form_id'    => $form_id,
				'token_hash' => $hash,
				'data_json'  => $json,
				'expires_at' => $expires_at,
			),
			array( '%d', '%s', '%s', '%s' )
		);

		if ( ! $inserted ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, your progress could not be saved. Please try again.', 'boldform' ) ), 500 );
		}

		$resume_url = $this->build_resume_url( $token );

		// Optionally email the link to the visitor.
		$emailed = false;
		if ( $config['email'] ) {
			$emailed = $this->maybe_email_link( $data, $resume_url, $config['expiry_days'] );
		}

		$this->mark_rate_limit();

		wp_send_json_success(
			array(
				'resumeUrl'   => $resume_url,
				'emailed'     => $emailed,
				'expiresDays' => $config['expiry_days'],
			)
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Collects submittable field values from the POST, dropping control + sensitive keys.
	 *
	 * @param int $form_id Form ID (used to resolve sensitive field types).
	 * @return array<string, mixed> Field name => sanitised value(s).
	 */
	private function collect_values( int $form_id ): array {
		$skip_exact = array( 'action', 'boldform_action', 'boldform_form_id', 'boldform_nonce', 'save_nonce', 'bf_page_url' );
		$sensitive  = $this->sensitive_field_names( $form_id );

		$data = array();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- read-only collection; nonce verified in caller.
		foreach ( $_POST as $key => $value ) {
			$key = (string) $key;

			// Only our own field inputs.
			if ( 0 !== strpos( $key, 'boldform_' ) ) {
				continue;
			}
			if ( in_array( $key, $skip_exact, true ) ) {
				continue;
			}
			// Honeypot (boldform_hp_*) and sensitive fields are never stored.
			if ( 0 === strpos( $key, 'boldform_hp_' ) || in_array( $key, $sensitive, true ) ) {
				continue;
			}

			$clean = $this->sanitize_value( wp_unslash( $value ) );

			// Drop empty scalars / empty arrays to keep the payload lean.
			if ( '' === $clean || array() === $clean ) {
				continue;
			}

			$data[ sanitize_text_field( $key ) ] = $clean;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return $data;
	}

	/**
	 * Recursively sanitises a submitted value (scalar or array).
	 *
	 * @param mixed $value Raw value.
	 * @return mixed Sanitised value.
	 */
	private function sanitize_value( $value ) {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				$out[ sanitize_text_field( (string) $k ) ] = $this->sanitize_value( $v );
			}
			return $out;
		}

		return sanitize_textarea_field( (string) $value );
	}

	/**
	 * Returns the input names (`boldform_{id}`) of fields whose values must never be stored.
	 *
	 * @param int $form_id Form ID.
	 * @return string[]
	 */
	private function sensitive_field_names( int $form_id ): array {
		$row = $this->load_form_row( $form_id );
		if ( null === $row || empty( $row->fields_json ) ) {
			return array();
		}

		$decoded = json_decode( (string) $row->fields_json, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}

		$sensitive_types = array( 'password_field', 'password', 'captcha', 'file' );
		$names           = array();

		// Support both nested rows→columns→fields and flat {fields:[]} structures.
		$fields = array();
		if ( ! empty( $decoded['rows'] ) && is_array( $decoded['rows'] ) ) {
			foreach ( $decoded['rows'] as $r ) {
				foreach ( $r['columns'] ?? array() as $col ) {
					foreach ( $col['fields'] ?? array() as $f ) {
						$fields[] = $f;
					}
				}
			}
		} elseif ( ! empty( $decoded['fields'] ) && is_array( $decoded['fields'] ) ) {
			$fields = $decoded['fields'];
		}

		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$type = $field['type'] ?? '';
			$id   = $field['id'] ?? '';
			if ( '' !== $id && in_array( $type, $sensitive_types, true ) ) {
				$names[] = 'boldform_' . sanitize_html_class( (string) $id );
			}
		}

		return $names;
	}

	/**
	 * Builds the resume URL from the page the save was triggered on.
	 *
	 * The page URL is taken from the request but validated to the site's own
	 * host, so it can never become an off-site link.
	 *
	 * @param string $token Plaintext resume token.
	 * @return string
	 */
	private function build_resume_url( string $token ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- validated + host-checked below.
		$raw = isset( $_POST['bf_page_url'] ) ? esc_url_raw( wp_unslash( (string) $_POST['bf_page_url'] ) ) : '';

		$home_host = wp_parse_url( home_url(), PHP_URL_HOST );
		$page_host = $raw ? wp_parse_url( $raw, PHP_URL_HOST ) : '';

		if ( ! $raw || $page_host !== $home_host ) {
			$raw = home_url( '/' );
		}

		// Drop any pre-existing resume token before adding the fresh one.
		$raw = remove_query_arg( self::QUERY_VAR, $raw );

		return add_query_arg( self::QUERY_VAR, $token, $raw );
	}

	/**
	 * Emails the resume link to the first valid email value in the saved data.
	 *
	 * @param array<string, mixed> $data       Saved field values.
	 * @param string               $resume_url Resume URL.
	 * @param int                  $days       Link lifetime in days.
	 * @return bool Whether an email was sent.
	 */
	private function maybe_email_link( array $data, string $resume_url, int $days ): bool {
		$email = '';
		foreach ( $data as $value ) {
			if ( is_string( $value ) && is_email( $value ) ) {
				$email = $value;
				break;
			}
		}

		if ( '' === $email ) {
			return false;
		}

		$subject = sprintf(
			/* translators: %s: site name. */
			__( 'Continue your form on %s', 'boldform' ),
			wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES )
		);

		$body = sprintf(
			/* translators: 1: resume link, 2: number of days. */
			__( "You saved your progress on a form. Use the link below to pick up where you left off:\n\n%1\$s\n\nThis link will expire in %2\$d days.", 'boldform' ),
			$resume_url,
			$days
		);

		return (bool) wp_mail( $email, $subject, $body );
	}

	// =========================================================================
	// Rate limiting
	// =========================================================================

	/**
	 * Returns the current visitor's rate-limit transient key.
	 *
	 * @return string
	 */
	private function rate_key(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0';
		return 'bf_sr_rl_' . md5( $ip );
	}

	/**
	 * Whether the visitor has exceeded the save rate limit (10 / 10 minutes).
	 *
	 * @return bool
	 */
	private function is_rate_limited(): bool {
		return (int) get_transient( $this->rate_key() ) >= 10;
	}

	/**
	 * Records one save against the rate limit window.
	 *
	 * @return void
	 */
	private function mark_rate_limit(): void {
		$key   = $this->rate_key();
		$count = (int) get_transient( $key );
		set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );
	}

	// =========================================================================
	// Cron cleanup
	// =========================================================================

	/**
	 * Deletes expired saved-progress rows.
	 *
	 * @return void
	 */
	public function cleanup_expired(): void {
		global $wpdb;
		$table = $this->table();
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"DELETE FROM `{$table}` WHERE expires_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s' )
			)
		);
	}

	// =========================================================================
	// Builder pane
	// =========================================================================

	/**
	 * Enqueues the Save & Resume settings pane into the form builder.
	 *
	 * @return void
	 */
	public function enqueue_builder_assets(): void {
		if ( ! wp_script_is( 'boldform-builder', 'enqueued' ) ) {
			return;
		}

		$css_path = BOLDFORM_EXT_PATH . 'modules/save-resume/assets/save-resume-builder.css';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : BOLDFORM_EXT_VERSION;
		wp_enqueue_style(
			'boldform-ext-save-resume-builder',
			BOLDFORM_EXT_URL . 'modules/save-resume/assets/save-resume-builder.css',
			array( 'boldform-builder' ),
			$css_ver
		);

		$js_path = BOLDFORM_EXT_PATH . 'modules/save-resume/assets/save-resume-builder.js';
		$js_ver  = file_exists( $js_path ) ? (string) filemtime( $js_path ) : BOLDFORM_EXT_VERSION;
		wp_enqueue_script(
			'boldform-ext-save-resume-builder',
			BOLDFORM_EXT_URL . 'modules/save-resume/assets/save-resume-builder.js',
			array( 'jquery', 'boldform-builder' ),
			$js_ver,
			true
		);

		wp_localize_script(
			'boldform-ext-save-resume-builder',
			'boldformExtSaveResumeBuilder',
			array(
				'defaultButtonText' => __( 'Save and continue later', 'boldform' ),
				'i18n'              => array(
					'title'       => __( 'Save & Resume', 'boldform' ),
					'intro'       => __( 'Let visitors save their progress and return later through a private link.', 'boldform' ),
					'enableLabel' => __( 'Enable Save & Resume', 'boldform' ),
					'buttonLabel' => __( 'Button label', 'boldform' ),
					'expiryLabel' => __( 'Link expires after (days)', 'boldform' ),
					'emailLabel'  => __( 'Email the resume link (when the form has an email field)', 'boldform' ),
					'navLabel'    => __( 'Save & Resume', 'boldform' ),
					'navDesc'     => __( 'Save progress & continue later', 'boldform' ),
				),
			)
		);
	}

}
