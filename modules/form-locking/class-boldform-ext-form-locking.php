<?php
/**
 * Form Locking module for BoldForm.
 *
 * Password-protects a form: when locking is enabled the form is replaced on the
 * front end by a password prompt, and it only renders (and accepts submissions)
 * for a visitor who has entered the correct password.
 *
 * Per-form settings (stored in the form's settings_json via the
 * `boldform_form_settings_extra` filter):
 *   - lock_enabled       : bool   — whether the form is locked.
 *   - lock_password_hash : string — bcrypt hash of the password (never plaintext).
 *   - lock_message       : string — optional custom prompt shown above the input.
 *
 * Unlock mechanism (modeled on WordPress's own post-password gate):
 *   The prompt POSTs the password; a `template_redirect` handler verifies it
 *   against the stored hash and, on success, sets a per-form unlock cookie whose
 *   value is an HMAC of the stored hash + the site's auth salt. That token is
 *   stateless (no server session), unforgeable without the salt, and
 *   auto-invalidates the moment the password changes. Both the render gate and
 *   the submission gate recompute and compare it, so the lock cannot be bypassed
 *   by disabling JavaScript or POSTing to the API directly.
 *
 * Builder integration mirrors the Scheduling module: a "Lock" tab is injected
 * into the form-settings panel via the `boldform:form_settings_rendered` /
 * `boldform:before_save` JS events. The password hash is never sent to the
 * browser — the builder only receives a `lock_has_password` flag.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles per-form password protection.
 */
class BoldForm_Ext_Form_Locking implements BoldForm_Ext_Module_Interface {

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
	public function is_enabled() {
		return $this->ext->is_module_enabled( 'form_locking' );
	}

	/**
	 * Registers all module hooks.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ) {
		if ( ! $this->is_enabled() ) {
			return;
		}

		// Builder "Lock" tab.
		$loader->add_action( 'admin_enqueue_scripts', $this, 'enqueue_builder_assets', 20 );
	}

	/**
	 * Registers the settings this module owns, regardless of license or toggle.
	 *
	 * Core rebuilds a form's settings blob as array_merge( $core, $extra ) on every
	 * save and models no Extended key in $core, so this filter has to keep round-tripping
	 * lock_enabled / lock_has_password / lock_message even while the feature is off.
	 * Registering it from register_hooks() would delete a form's stored password on
	 * the next save.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader instance.
	 * @return void
	 */
	public function register_persistent_hooks( BoldForm_Ext_Loader $loader ) {
		// Persist / expose the lock settings (save + builder-read share this filter).
		$loader->add_filter( 'boldform_form_settings_extra', $this, 'persist_settings', 10, 2 );
	}

	/**
	 * Registers the password wall itself, on the module toggle alone.
	 *
	 * Deliberately NOT gated by the license. A locked form built entirely from Core
	 * field types is invisible to the license gate — form_has_ext_content() is false
	 * for it — so gating these two callbacks would publish a password-protected form
	 * to anonymous visitors and accept their submissions. handle_unlock() comes along
	 * so a visitor who knows the password can still get in; without it the wall would
	 * be permanent.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader instance.
	 * @return void
	 */
	public function register_protective_hooks( BoldForm_Ext_Loader $loader ) {
		// Replace the form with a password prompt when locked and not unlocked.
		$loader->add_filter( 'boldform_form_output', $this, 'gate_output', 5, 4 );

		// Reject direct submissions to a locked form the visitor has not unlocked.
		$loader->add_filter( 'boldform_gate_submission', $this, 'gate_submission', 5, 4 );

		// Handle the unlock POST early, before any output (so the cookie can be set).
		$loader->add_action( 'template_redirect', $this, 'handle_unlock' );
	}

	// =========================================================================
	// Settings persistence
	// =========================================================================

	/**
	 * Merges lock keys into the settings on save, and exposes display-safe values
	 * to the builder on read.
	 *
	 * The two contexts are distinguished by the `lock_password` key: it is only
	 * present in the builder's save payload (the plaintext input), never in the
	 * stored settings the builder reads back.
	 *
	 * @param array<string, mixed> $extra Existing extra keys.
	 * @param array<string, mixed> $data  Save payload (builder) or stored settings (read).
	 * @return array<string, mixed>
	 */
	public function persist_settings( $extra, $data ) {
		$data = is_array( $data ) ? $data : array();

		// ── Builder read context: never expose the hash, just a "has password" flag.
		if ( ! array_key_exists( 'lock_password', $data ) ) {
			$extra['lock_enabled']      = ! empty( $data['lock_enabled'] );
			$extra['lock_message']      = isset( $data['lock_message'] ) ? (string) $data['lock_message'] : '';
			$extra['lock_has_password'] = ! empty( $data['lock_password_hash'] );
			return $extra;
		}

		// ── Save context: hash the incoming password, or keep the existing one.
		$extra['lock_enabled'] = ! empty( $data['lock_enabled'] );
		$extra['lock_message'] = isset( $data['lock_message'] ) ? sanitize_text_field( (string) $data['lock_message'] ) : '';

		$new_password = (string) $data['lock_password'];

		if ( '' !== $new_password ) {
			$extra['lock_password_hash'] = wp_hash_password( $new_password );
		} else {
			// "Leave blank to keep" — preserve the previously stored hash.
			$existing = $this->stored_hash_for_current_save();
			if ( '' !== $existing ) {
				$extra['lock_password_hash'] = $existing;
			}
		}

		return $extra;
	}

	/**
	 * Reads the currently-stored password hash for the form being saved.
	 *
	 * The `boldform_form_settings_extra` save filter does not receive the form id,
	 * so it is read from the (already nonce-verified) save request.
	 *
	 * @return string Existing hash, or '' if none.
	 */
	private function stored_hash_for_current_save() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Runs inside BoldForm_Ajax_Save::save_form(), which verifies the nonce before this filter fires.
		$form_id = isset( $_POST['form_id'] ) ? absint( wp_unslash( $_POST['form_id'] ) ) : 0;

		if ( ! $form_id ) {
			return '';
		}

		$lock = $this->get_lock_settings( $form_id );
		return $lock['lock_password_hash'];
	}

	// =========================================================================
	// Lock settings readers
	// =========================================================================

	/**
	 * Reads the lock settings for a form by id (decodes settings_json directly).
	 *
	 * Used at submit/unlock time, where Core's resolved settings array does not
	 * carry the non-whitelisted lock keys.
	 *
	 * @param int $form_id Form id.
	 * @return array{lock_enabled:bool,lock_password_hash:string,lock_message:string}
	 */
	private function get_lock_settings( $form_id ) {
		global $wpdb;

		$forms_table = boldform()->get_forms_table_name();

		$json = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT settings_json FROM `{$forms_table}` WHERE id = %d", (int) $form_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from trusted getter; value is prepared.
		);

		return $this->normalize_lock( is_string( $json ) ? json_decode( $json, true ) : null );
	}

	/**
	 * Reads the lock settings from a form record's raw settings_json.
	 *
	 * Used at render time, where the form record is already in hand (no query).
	 *
	 * @param object $form_record Form DB row.
	 * @return array{lock_enabled:bool,lock_password_hash:string,lock_message:string}
	 */
	private function lock_from_record( $form_record ) {
		$json = ( is_object( $form_record ) && isset( $form_record->settings_json ) ) ? (string) $form_record->settings_json : '';
		return $this->normalize_lock( '' !== $json ? json_decode( $json, true ) : null );
	}

	/**
	 * Normalizes a decoded settings array into the lock triple.
	 *
	 * @param mixed $decoded Decoded settings.
	 * @return array{lock_enabled:bool,lock_password_hash:string,lock_message:string}
	 */
	private function normalize_lock( $decoded ) {
		$decoded = is_array( $decoded ) ? $decoded : array();

		return array(
			'lock_enabled'       => ! empty( $decoded['lock_enabled'] ),
			'lock_password_hash' => isset( $decoded['lock_password_hash'] ) ? (string) $decoded['lock_password_hash'] : '',
			'lock_message'       => isset( $decoded['lock_message'] ) ? (string) $decoded['lock_message'] : '',
		);
	}

	/**
	 * Whether a form is effectively locked (enabled AND has a password).
	 *
	 * @param array{lock_enabled:bool,lock_password_hash:string,lock_message:string} $lock Lock settings.
	 * @return bool
	 */
	private function is_locked( array $lock ) {
		return $lock['lock_enabled'] && '' !== $lock['lock_password_hash'];
	}

	// =========================================================================
	// Unlock token / cookie
	// =========================================================================

	/**
	 * Per-form unlock cookie name.
	 *
	 * @param int $form_id Form id.
	 * @return string
	 */
	private function cookie_name( $form_id ) {
		return 'boldform_unlock_' . (int) $form_id;
	}

	/**
	 * Computes the stateless unlock token for a form.
	 *
	 * Derived from the form id + the stored password hash + the site auth salt, so
	 * it cannot be forged and changes automatically when the password changes.
	 *
	 * @param int    $form_id Form id.
	 * @param string $hash    Stored password hash.
	 * @return string
	 */
	private function unlock_token( $form_id, $hash ) {
		return hash_hmac( 'sha256', 'boldform_lock|' . (int) $form_id . '|' . $hash, wp_salt( 'auth' ) );
	}

	/**
	 * Whether the current visitor has already unlocked this form.
	 *
	 * @param int    $form_id Form id.
	 * @param string $hash    Stored password hash.
	 * @return bool
	 */
	private function is_unlocked( $form_id, $hash ) {
		$name = $this->cookie_name( $form_id );

		if ( empty( $_COOKIE[ $name ] ) ) {
			return false;
		}

		$provided = sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) );
		return hash_equals( $this->unlock_token( $form_id, $hash ), $provided );
	}

	/**
	 * Processes the unlock form POST: verifies the password and sets the cookie.
	 *
	 * No nonce is used: the password itself is the secret, and unlocking with a
	 * known password is not a harmful action (CSRF-wise). Skipping the nonce also
	 * keeps the gate working on cached pages — matching WordPress core's own
	 * post-password flow.
	 *
	 * @return void
	 */
	public function handle_unlock() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Authenticated by the password; see method docblock.
		if ( empty( $_POST['boldform_unlock_submit'] ) ) {
			return;
		}

		$form_id = isset( $_POST['boldform_unlock_form_id'] ) ? absint( wp_unslash( $_POST['boldform_unlock_form_id'] ) ) : 0;

		if ( ! $form_id ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A password must not be altered by sanitization; it is only compared to a hash via wp_check_password() and is never stored or output.
		$password = isset( $_POST['boldform_unlock_password'] ) ? (string) wp_unslash( $_POST['boldform_unlock_password'] ) : '';

		// Return the visitor to the page the form is on. Prefer the URL captured in
		// the gate (reliable), then the referer, then the site home as a last resort.
		// wp_safe_redirect() below rejects any off-host value.
		$redirect = isset( $_POST['boldform_unlock_redirect'] ) ? esc_url_raw( wp_unslash( $_POST['boldform_unlock_redirect'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' === $redirect ) {
			$redirect = wp_get_referer();
		}
		if ( ! $redirect ) {
			$redirect = home_url( '/' );
		}

		$lock = $this->get_lock_settings( $form_id );

		if ( ! $this->is_locked( $lock ) ) {
			wp_safe_redirect( $redirect );
			exit;
		}

		if ( wp_check_password( $password, $lock['lock_password_hash'] ) ) {
			setcookie(
				$this->cookie_name( $form_id ),
				$this->unlock_token( $form_id, $lock['lock_password_hash'] ),
				0, // Session cookie — cleared when the browser closes.
				COOKIEPATH ? COOKIEPATH : '/',
				COOKIE_DOMAIN,
				is_ssl(),
				true
			);
			$redirect = remove_query_arg( 'boldform_lock_error', $redirect );
		} else {
			$redirect = add_query_arg( 'boldform_lock_error', $form_id, $redirect );
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	// =========================================================================
	// Front-end gate
	// =========================================================================

	/**
	 * Replaces the form output with a password prompt when the form is locked and
	 * the visitor has not unlocked it.
	 *
	 * Hooked to `boldform_form_output` at priority 5.
	 *
	 * @param string               $html        Rendered form HTML.
	 * @param int                  $form_id     Form id.
	 * @param object               $form_record Form DB row.
	 * @param array<string, mixed> $settings    Resolved form settings.
	 * @return string
	 */
	public function gate_output( $html, $form_id, $form_record, $settings ) {
		$lock = $this->lock_from_record( $form_record );

		if ( ! $this->is_locked( $lock ) ) {
			return $html;
		}

		// Show the real form (not the gate) inside editor / preview renders, so the
		// admin can design it — the block editor's ServerSideRender, the Elementor
		// widget preview, and the Elementor preview iframe. This never affects a
		// normal front-end page view (is_admin() is false there), and the submission
		// gate still enforces the lock regardless.
		if ( $this->is_editor_render() ) {
			return $html;
		}

		if ( $this->is_unlocked( (int) $form_id, $lock['lock_password_hash'] ) ) {
			return $html;
		}

		$accent = '';
		if ( is_array( $settings ) && ! empty( $settings['button_background_color'] ) ) {
			$accent = (string) sanitize_hex_color( (string) $settings['button_background_color'] );
		}

		return $this->render_gate( (int) $form_id, $lock, $accent );
	}

	/**
	 * Whether the form is being rendered inside an editor / preview context, where
	 * the real form should be shown instead of the gate so it can be designed.
	 *
	 * Covers the block editor's ServerSideRender (REST), the Elementor widget
	 * preview (admin-ajax → is_admin), and the Elementor preview iframe. A normal
	 * front-end page view is none of these — even for a logged-in admin — so the
	 * gate still applies there.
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

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only context detection, no state change.
		if ( ! empty( $_GET['elementor-preview'] ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Rejects a submission to a locked form the visitor has not unlocked.
	 *
	 * Hooked to `boldform_gate_submission` at priority 5. Honors any prior gate so
	 * it composes with other gating features (e.g. Scheduling).
	 *
	 * @param array<string, mixed>|null $block    Previous gate result.
	 * @param int                       $form_id  Form id.
	 * @param array<string, mixed>      $settings Resolved settings (lock keys not present).
	 * @param array<string, mixed>      $request  Raw request.
	 * @return array<string, mixed>|null
	 */
	public function gate_submission( $block, $form_id, $settings, $request ) {
		if ( is_array( $block ) && isset( $block['success'] ) && false === $block['success'] ) {
			return $block;
		}

		$lock = $this->get_lock_settings( (int) $form_id );

		if ( ! $this->is_locked( $lock ) ) {
			return $block;
		}

		if ( $this->is_unlocked( (int) $form_id, $lock['lock_password_hash'] ) ) {
			return $block;
		}

		return array(
			'success' => false,
			'message' => __( 'This form is password protected. Please enter the password to continue.', 'boldform' ),
		);
	}

	/**
	 * Builds the password-prompt card that replaces the form.
	 *
	 * @param int                                                                   $form_id Form id.
	 * @param array{lock_enabled:bool,lock_password_hash:string,lock_message:string} $lock    Lock settings.
	 * @param string                                                                $accent  Optional hex accent color.
	 * @return string
	 */
	private function render_gate( $form_id, array $lock, $accent ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display of a redirect error flag.
		$has_error = isset( $_GET['boldform_lock_error'] ) && (int) $_GET['boldform_lock_error'] === $form_id;

		$message = '' !== trim( $lock['lock_message'] )
			? $lock['lock_message']
			: __( 'This form is password protected. Enter the password to continue.', 'boldform' );

		$icon = '<svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>';

		$accent_attr = '' !== $accent ? ' style="--bf-lock-accent:' . esc_attr( $accent ) . '"' : '';

		$error_html = $has_error
			? '<p class="bf-lock-error" role="alert">' . esc_html__( 'Incorrect password. Please try again.', 'boldform' ) . '</p>'
			: '';

		// Capture the current page URL so the unlock POST can return the visitor
		// here (the Referer header is not always sent). wp_safe_redirect rejects
		// any off-host value on the way back.
		$redirect_field = '';
		$queried_id     = get_queried_object_id();
		if ( $queried_id ) {
			$permalink = get_permalink( $queried_id );
			if ( is_string( $permalink ) && '' !== $permalink ) {
				$redirect_field = '<input type="hidden" name="boldform_unlock_redirect" value="' . esc_url( $permalink ) . '">';
			}
		}

		self::enqueue_gate_css();

		$html  = '<div class="bf-lock-wrap">';
		$html .= '<div class="bf-lock-card"' . $accent_attr . '>';
		$html .= '<div class="bf-lock-card__icon">' . $icon . '</div>';
		$html .= '<div class="bf-lock-notice">' . wp_kses_post( $message ) . '</div>';
		$html .= $error_html;
		$html .= '<form method="post" class="bf-lock-form">';
		$html .= '<input type="password" name="boldform_unlock_password" class="bf-lock-input" placeholder="' . esc_attr__( 'Enter password', 'boldform' ) . '" autocomplete="off" required>';
		$html .= '<input type="hidden" name="boldform_unlock_form_id" value="' . esc_attr( (string) $form_id ) . '">';
		$html .= $redirect_field;
		$html .= '<button type="submit" name="boldform_unlock_submit" value="1" class="bf-lock-btn">' . esc_html__( 'Unlock', 'boldform' ) . '</button>';
		$html .= '</form>';
		$html .= '</div></div>';

		return $html;
	}

	/**
	 * Enqueues the gate card stylesheet.
	 *
	 * Enqueued at render time rather than on wp_enqueue_scripts, because whether a
	 * form is locked is only known once the gate runs. WordPress prints stylesheets
	 * enqueued this late in the footer (see WP_Styles::do_footer_items), so the card
	 * is styled in every embed context without emitting CSS into the markup.
	 *
	 * @return void
	 */
	private static function enqueue_gate_css() {
		$path = BOLDFORM_EXT_PATH . 'modules/form-locking/assets/form-locking-gate.css';
		$ver  = file_exists( $path ) ? (string) filemtime( $path ) : BOLDFORM_EXT_VERSION;

		wp_enqueue_style(
			'boldform-ext-form-locking-gate',
			BOLDFORM_EXT_URL . 'modules/form-locking/assets/form-locking-gate.css',
			array(),
			$ver
		);
	}

	// =========================================================================
	// Builder assets
	// =========================================================================

	/**
	 * Injects the "Lock" tab into the form-settings builder panel.
	 *
	 * @return void
	 */
	public function enqueue_builder_assets() {
		if ( ! wp_script_is( 'boldform-builder', 'enqueued' ) ) {
			return;
		}

		// The pane reuses Core's .bfs-email-block structure, which ships no CSS;
		// this stylesheet gives it the card + header layout (scoped to the pane).
		$css_path = BOLDFORM_EXT_PATH . 'modules/form-locking/assets/form-locking-builder.css';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : BOLDFORM_EXT_VERSION;
		wp_enqueue_style(
			'boldform-ext-form-locking',
			BOLDFORM_EXT_URL . 'modules/form-locking/assets/form-locking-builder.css',
			array( 'boldform-builder' ),
			$css_ver
		);

		wp_add_inline_script( 'boldform-builder', $this->builder_js(), 'after' );
	}

	/**
	 * Returns the inline JS that wires up the Lock tab.
	 *
	 * @return string
	 */
	private function builder_js() {
		return <<<'JS'
/* BoldForm — Form Locking Tab */
( function ( $ ) {
	'use strict';

	function escHtml( s ) {
		return $( '<div>' ).text( String( s == null ? '' : s ) ).html();
	}

	function collectLockSettings( $pane ) {
		return {
			lock_enabled:  $pane.find( '#bf-lock-enable' ).is( ':checked' ),
			lock_password: $pane.find( '#bf-lock-password' ).val() || '',
			lock_message:  $pane.find( '#bf-lock-message' ).val() || '',
		};
	}

	$( document ).on( 'boldform:form_settings_rendered', function ( e, formSettings ) {
		var fs          = formSettings || {};
		var enabled     = !! fs.lock_enabled;
		var hasPassword = !! fs.lock_has_password;

		var pwPlaceholder = hasPassword
			? 'Password set — leave blank to keep it'
			: 'Enter a password';

		var paneHtml =
			'<div class="bfs-stab-pane-head">' +
				'<h3>Form Lock</h3>' +
				'<p>Require a password before this form can be viewed or submitted.</p>' +
			'</div>' +

			'<div class="bfs-email-block">' +
				'<div class="bfs-email-block__head">' +
					'<span class="bfs-email-block__title">Password protection</span>' +
					'<label class="boldform-switch">' +
						'<input type="checkbox" id="bf-lock-enable"' + ( enabled ? ' checked' : '' ) + '>' +
						'<span class="boldform-switch__slider"></span>' +
					'</label>' +
				'</div>' +
				'<div class="bfs-email-block__body" id="bf-lock-body" style="padding-bottom:12px"' + ( enabled ? '' : ' hidden' ) + '>' +
					'<div class="boldform-setting-group" style="margin-bottom:0">' +
						'<label for="bf-lock-password">Password</label>' +
						'<input type="password" id="bf-lock-password" autocomplete="new-password" placeholder="' + escHtml( pwPlaceholder ) + '" style="width:100%">' +
						'<p style="margin:4px 0 0;font-size:11px;color:#94a3b8">' + ( hasPassword ? 'A password is already set. Leave blank to keep it, or type a new one to change it.' : 'Visitors must enter this password to see the form.' ) + '</p>' +
					'</div>' +
					'<div class="boldform-setting-group" style="margin-top:10px;margin-bottom:0">' +
						'<label for="bf-lock-message">Prompt message <span style="font-weight:400;color:#94a3b8">(optional)</span></label>' +
						'<textarea id="bf-lock-message" rows="2" placeholder="This form is password protected. Enter the password to continue." style="width:100%">' + escHtml( fs.lock_message || '' ) + '</textarea>' +
					'</div>' +
				'</div>' +
			'</div>';

		var $panel = $( '#boldform-form-settings-panel' );

		$panel.find( '.bfs-stab-nav-ext-slots' ).append(
			'<button type="button" class="bfs-stab-nav-item" data-stab="formlock" data-stab-order="20">' +
				'<span class="bfs-stab-nav-icon"><span class="dashicons dashicons-lock"></span></span>' +
				'<span class="bfs-stab-nav-text">' +
					'<span class="bfs-stab-nav-label">Form Lock</span>' +
					'<span class="bfs-stab-nav-desc">Password-protect this form</span>' +
				'</span>' +
				'<span class="bfs-stab-nav-arrow">&#8250;</span>' +
			'</button>'
		);

		$panel.find( '.bfs-stab-content' ).append(
			'<div class="bfs-stab-pane" data-pane="formlock">' + paneHtml + '</div>'
		);

		$panel.off( 'click.bf-lock-tab', '[data-stab="formlock"]' )
			.on( 'click.bf-lock-tab', '[data-stab="formlock"]', function () {
				$panel.find( '.bfs-stab-nav-item' ).removeClass( 'is-active' );
				$( this ).addClass( 'is-active' );
				$panel.find( '.bfs-stab-pane' ).removeClass( 'is-active' );
				$panel.find( '.bfs-stab-pane[data-pane="formlock"]' ).addClass( 'is-active' );
			} );

		$panel.off( 'change.bf-lock-enable', '#bf-lock-enable' )
			.on( 'change.bf-lock-enable', '#bf-lock-enable', function () {
				var on = $( this ).is( ':checked' );
				var $body = $panel.find( '#bf-lock-body' );
				if ( on ) {
					$body.removeAttr( 'hidden' );
				} else {
					$body.attr( 'hidden', true );
				}
			} );
	} );

	$( document ).on( 'boldform:before_save', function ( e, formSettings ) {
		var $pane = $( '#boldform-form-settings-panel .bfs-stab-pane[data-pane="formlock"]' );
		if ( ! $pane.length ) {
			return;
		}
		$.extend( formSettings, collectLockSettings( $pane ) );
	} );

} ( jQuery ) );
JS;
	}
}
