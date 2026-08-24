<?php
/**
 * Draft Auto-Save module for BoldForm.
 *
 * Automatically saves a visitor's in-progress answers to their own browser as
 * they fill out a form, so a reload, an accidental back button, or a closed tab
 * does not lose their work. When they return to the same form in the same
 * browser, the draft is restored automatically.
 *
 * How it works
 * ------------
 *  • Per form (Form Settings → Draft Auto-Save): a single on/off toggle.
 *  • On the front end, when enabled, a small script debounces the form's input
 *    and stores the current values in `localStorage` under a per-form key.
 *  • On the next visit the same script reads that key and prefills every field,
 *    then shows a subtle "we restored your draft — discard?" notice.
 *  • The draft is cleared automatically on a successful submit (via Core's
 *    `boldform_form_reset` event) or when the visitor clicks "Discard draft".
 *
 * Why this is deliberately lightweight
 * ------------------------------------
 *  Unlike Save & Resume (server-stored, cross-device, magic link), Draft
 *  Auto-Save is purely client-side: the values never leave the visitor's own
 *  browser. There is therefore NO database table, NO AJAX endpoint, NO token,
 *  NO cron, and NO server-side storage — the module's entire server footprint
 *  is a per-form setting flag plus enqueuing two static assets. That keeps it
 *  free of any privacy/security surface and safe for every existing install.
 *
 * Sensitive fields
 * ----------------
 *  Password, captcha, and file field values are never written to the draft.
 *  The server resolves those field input names from the form's `fields_json`
 *  and hands them to the script, which skips them when serialising.
 *
 * Builder integration
 * -------------------
 *  Injects a "Draft Auto-Save" pane into the form settings panel via the
 *  `boldform:form_settings_rendered` JS event; the toggle persists through the
 *  `boldform_form_settings_extra` filter (same contract Scheduling and Save &
 *  Resume use), so no server-side restore filter is needed.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles the Draft Auto-Save feature.
 */
class BoldForm_Ext_Draft_Autosave implements BoldForm_Ext_Module_Interface {

	/**
	 * Feature-module key (Settings → Features toggle + is_module_enabled()).
	 */
	const MODULE_KEY = 'draft_autosave';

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
		// Builder settings pane.
		$loader->add_action( 'admin_enqueue_scripts', $this, 'enqueue_builder_assets', 20 );

		// Front end: enqueue the autosave script for eligible forms.
		$loader->add_filter( 'boldform_form_output', $this, 'maybe_setup_frontend', 20, 4 );
	}

	/**
	 * Registers the settings this module owns, regardless of license or toggle.
	 *
	 * Core rebuilds a form's settings blob as array_merge( $core, $extra ) on every
	 * save, so gating this filter would delete draft_autosave_enabled on the next
	 * save of any form.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader instance.
	 * @return void
	 */
	public function register_persistent_hooks( BoldForm_Ext_Loader $loader ): void {
		// Persist the per-form toggle on save.
		$loader->add_filter( 'boldform_form_settings_extra', $this, 'persist_settings', 10, 2 );
	}

	// =========================================================================
	// Settings persistence
	// =========================================================================

	/**
	 * Merges the Draft Auto-Save toggle into the saved settings JSON.
	 *
	 * @param array<string, mixed> $extra            Existing extra keys.
	 * @param array<string, mixed> $settings_payload Raw payload from the builder.
	 * @return array<string, mixed>
	 */
	public function persist_settings( array $extra, array $settings_payload ): array {
		$extra['draft_autosave_enabled'] = ! empty( $settings_payload['draft_autosave_enabled'] );

		return $extra;
	}

	// =========================================================================
	// Front end
	// =========================================================================

	/**
	 * Enqueues assets + localises per-form config for forms with the feature on.
	 *
	 * Hooked to `boldform_form_output`; returns the HTML unchanged — the notice
	 * is injected client-side and the values are read/written entirely in the
	 * browser.
	 *
	 * The toggle is read from the raw `settings_json` on the form record, NOT the
	 * normalised `$settings` array — Core's front-end settings normaliser is a
	 * hardcoded allowlist that does not carry this module's key, so reading the
	 * record keeps the feature self-contained (no Core change).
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

		if ( ! is_array( $decoded ) || empty( $decoded['draft_autosave_enabled'] ) ) {
			return $html;
		}

		$this->enqueue_frontend_assets();

		$config = array(
			// Namespaced per site + form so drafts never collide across a network
			// or between forms sharing an origin.
			'storageKey' => 'boldform_draft_' . get_current_blog_id() . '_' . $form_id,
			'sensitive'  => $this->sensitive_field_names( $form_record ),
			'i18n'       => array(
				'restored' => __( 'We restored your unsaved draft.', 'boldform' ),
				'discard'  => __( 'Discard draft', 'boldform' ),
			),
		);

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

		$base    = BOLDFORM_EXT_URL . 'modules/draft-autosave/assets/';
		$dir     = BOLDFORM_EXT_PATH . 'modules/draft-autosave/assets/';
		$js_ver  = file_exists( $dir . 'draft-autosave-frontend.js' ) ? (string) filemtime( $dir . 'draft-autosave-frontend.js' ) : BOLDFORM_EXT_VERSION;
		$css_ver = file_exists( $dir . 'draft-autosave-frontend.css' ) ? (string) filemtime( $dir . 'draft-autosave-frontend.css' ) : BOLDFORM_EXT_VERSION;

		wp_enqueue_style( 'boldform-ext-draft-autosave', $base . 'draft-autosave-frontend.css', array(), $css_ver );
		// Depend on Core's frontend handle so this script PRINTS after it and our
		// jQuery-ready callback registers AFTER Core's — the prefill must run after
		// Core initialises its field widgets (slider label, custom select) so
		// restoring values re-syncs their visuals. The dependency is declared
		// unconditionally: WordPress resolves it at print time (a rendered form has
		// always enqueued `boldform-frontend`), even though that handle is not
		// yet registered at this early enqueue point.
		wp_enqueue_script( 'boldform-ext-draft-autosave', $base . 'draft-autosave-frontend.js', array( 'jquery', 'boldform-frontend' ), $js_ver, true );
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
		$js = 'window.boldformDraftAutosave=window.boldformDraftAutosave||{forms:{}};'
			. 'window.boldformDraftAutosave.forms[' . $form_id . ']=' . wp_json_encode( $config ) . ';';

		wp_add_inline_script( 'boldform-ext-draft-autosave', $js );
	}

	/**
	 * Returns the input names (`boldform_{id}`) of fields whose values must never be stored.
	 *
	 * @param object $form_record Form DB row (has ->fields_json).
	 * @return string[]
	 */
	private function sensitive_field_names( $form_record ): array {
		if ( ! is_object( $form_record ) || empty( $form_record->fields_json ) ) {
			return array();
		}

		$decoded = json_decode( (string) $form_record->fields_json, true );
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

	// =========================================================================
	// Builder pane
	// =========================================================================

	/**
	 * Enqueues the Draft Auto-Save settings pane into the form builder.
	 *
	 * @return void
	 */
	public function enqueue_builder_assets(): void {
		if ( ! wp_script_is( 'boldform-builder', 'enqueued' ) ) {
			return;
		}

		$css_path = BOLDFORM_EXT_PATH . 'modules/draft-autosave/assets/draft-autosave-builder.css';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : BOLDFORM_EXT_VERSION;
		wp_enqueue_style(
			'boldform-ext-draft-autosave-builder',
			BOLDFORM_EXT_URL . 'modules/draft-autosave/assets/draft-autosave-builder.css',
			array( 'boldform-builder' ),
			$css_ver
		);

		$js_path = BOLDFORM_EXT_PATH . 'modules/draft-autosave/assets/draft-autosave-builder.js';
		$js_ver  = file_exists( $js_path ) ? (string) filemtime( $js_path ) : BOLDFORM_EXT_VERSION;
		wp_enqueue_script(
			'boldform-ext-draft-autosave-builder',
			BOLDFORM_EXT_URL . 'modules/draft-autosave/assets/draft-autosave-builder.js',
			array( 'jquery', 'boldform-builder' ),
			$js_ver,
			true
		);

		wp_localize_script(
			'boldform-ext-draft-autosave-builder',
			'boldformExtDraftAutosaveBuilder',
			array(
				'i18n' => array(
					'title'       => __( 'Draft Auto-Save', 'boldform' ),
					'intro'       => __( 'Automatically save what a visitor has typed to their own browser, and restore it if they come back.', 'boldform' ),
					'enableLabel' => __( 'Enable Draft Auto-Save', 'boldform' ),
					'note'        => __( 'Progress is stored only in the visitor\'s browser (nothing is sent to the server). Password, captcha, and file fields are never saved, and the draft is cleared automatically once the form is submitted.', 'boldform' ),
					'navLabel'    => __( 'Draft Auto-Save', 'boldform' ),
					'navDesc'     => __( 'Restore unsaved progress', 'boldform' ),
				),
			)
		);
	}

}
