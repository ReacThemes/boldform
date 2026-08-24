<?php
/**
 * Main BoldForm singleton.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core BoldForm bootstrap and module manager.
 */
final class BoldForm_Ext {

	/**
	 * Singleton instance.
	 *
	 * @var BoldForm_Ext|null
	 */
	private static $instance = null;

	/**
	 * BoldForm instance.
	 *
	 * @var BoldForm
	 */
	private $core;

	/**
	 * Hook loader.
	 *
	 * @var BoldForm_Ext_Loader
	 */
	private $loader;

	/**
	 * Merge-tag engine, shared by every feature that renders an author template.
	 *
	 * @var BoldForm_Ext_Merge_Tags
	 */
	private $merge_tags;

	/**
	 * Admin handler.
	 *
	 * @var BoldForm_Ext_Admin|null
	 */
	private $admin;

	/**
	 * Loaded modules.
	 *
	 * @var array<string, BoldForm_Ext_Module_Interface>
	 */
	private $modules = array();

	/**
	 * Cached module on/off state map (key => '0'|'1'). Null until first read.
	 *
	 * @var array<string, string>|null
	 */
	private $module_states = null;

	/**
	 * Returns the singleton instance.
	 *
	 * @return BoldForm_Ext
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Private constructor.
	 */
	private function __construct() {
		$this->loader     = new BoldForm_Ext_Loader();
		$this->merge_tags = new BoldForm_Ext_Merge_Tags();
	}

	/**
	 * Prevent cloning.
	 */
	private function __clone() {}

	/**
	 * Prevent unserialize.
	 *
	 * @throws Exception Always.
	 */
	public function __wakeup() {
		throw new Exception( 'Cannot unserialize singleton.' );
	}

	/**
	 * Boot Extended after Core is ready. Called via boldform_loaded action.
	 *
	 * @param BoldForm $core Core plugin instance.
	 * @return void
	 */
	public function boot( $core ) {
		$this->core = $core;


		require_once BOLDFORM_EXT_PATH . 'admin/class-boldform-ext-admin.php';
		$this->admin = new BoldForm_Ext_Admin( $this );

		$this->load_modules();
		$this->register_hooks();
		$this->loader->run();
	}

	/**
	 * Loads all Extended feature modules.
	 *
	 * @return void
	 */
	private function load_modules() {
		require_once BOLDFORM_EXT_PATH . 'modules/class-boldform-ext-module-interface.php';

		// Multi-page forms — always loaded; activation gated by is_module_enabled().
		require_once BOLDFORM_EXT_MODULES . 'multi-page/class-boldform-ext-multi-page.php';
		$this->modules['multi_page'] = new BoldForm_Ext_Multi_Page( $this );

		// Payment integration.
		require_once BOLDFORM_EXT_MODULES . 'payments/class-boldform-ext-payment-gateway-interface.php';
		require_once BOLDFORM_EXT_MODULES . 'payments/class-boldform-ext-payment-settings.php';
		require_once BOLDFORM_EXT_MODULES . 'payments/class-boldform-ext-payment-calculator.php';
		require_once BOLDFORM_EXT_MODULES . 'payments/gateways/class-boldform-ext-gateway-paypal.php';
		require_once BOLDFORM_EXT_MODULES . 'payments/gateways/class-boldform-ext-gateway-stripe.php';
		// After the gateways: the registry instantiates them when it boots.
		require_once BOLDFORM_EXT_MODULES . 'payments/class-boldform-ext-payment-gateway-registry.php';
		require_once BOLDFORM_EXT_MODULES . 'payments/class-boldform-ext-payments.php';
		$this->modules['payments'] = new BoldForm_Ext_Payments( $this );

		// Analytics — view tracking and conversion reporting.
		require_once BOLDFORM_EXT_MODULES . 'analytics/class-boldform-ext-analytics.php';
		$this->modules['analytics'] = new BoldForm_Ext_Analytics( $this );

		// Auto-populate — extended field pre-fill sources (user meta, post meta, query vars).
		require_once BOLDFORM_EXT_MODULES . 'auto-populate/class-boldform-ext-auto-populate.php';
		$this->modules['auto_populate'] = new BoldForm_Ext_Auto_Populate( $this );

		// Webhooks — send form submissions to external HTTP endpoints.
		require_once BOLDFORM_EXT_MODULES . 'webhooks/class-boldform-ext-webhooks.php';
		$this->modules['webhooks'] = new BoldForm_Ext_Webhooks( $this );

		// Entry Editing — admin-side inline editing of stored submission values.
		require_once BOLDFORM_EXT_MODULES . 'entry-editing/class-boldform-ext-entry-editing.php';
		$this->modules['entry_editing'] = new BoldForm_Ext_Entry_Editing( $this );

		// Entry Notes — private admin-only notes attached to a submission.
		require_once BOLDFORM_EXT_MODULES . 'entry-notes/class-boldform-ext-entry-notes.php';
		$this->modules['entry_notes'] = new BoldForm_Ext_Entry_Notes( $this );

		// Calculation fields — live-computed readonly fields using a formula.
		require_once BOLDFORM_EXT_MODULES . 'calculation/class-boldform-ext-calculation.php';
		$this->modules['calculation'] = new BoldForm_Ext_Calculation( $this );

		// Image Choice fields — visual grid of image-backed radio/checkbox options.
		// Class file is already loaded by boldform.php at file load time (for the
		// boldform_field_control_html filter).  Guard with class_exists so we never
		// double-include on an edge-case boot path.
		if ( ! class_exists( 'BoldForm_Ext_Image_Choice', false ) ) {
			require_once BOLDFORM_EXT_MODULES . 'image-choice/class-boldform-ext-image-choice.php';
		}
		$this->modules['image_choice'] = new BoldForm_Ext_Image_Choice( $this );

		// Repeater fields — dynamic add/remove row data entry.
		// Class file is already loaded by boldform.php at file load time.
		if ( ! class_exists( 'BoldForm_Ext_Repeater', false ) ) {
			require_once BOLDFORM_EXT_MODULES . 'repeater/class-boldform-ext-repeater.php';
		}
		$this->modules['repeater'] = new BoldForm_Ext_Repeater( $this );

		// Signature field — canvas-based signature pad.
		require_once BOLDFORM_EXT_MODULES . 'signature/class-boldform-ext-signature.php';
		$this->modules['signature'] = new BoldForm_Ext_Signature( $this );

		// Hidden field — server-side resolved invisible input.
		require_once BOLDFORM_EXT_MODULES . 'hidden-field/class-boldform-ext-hidden-field.php';
		$this->modules['hidden_field'] = new BoldForm_Ext_Hidden_Field( $this );

		// Extended integrations — ActiveCampaign, ConvertKit, HubSpot, Google Sheets, Slack.
		require_once BOLDFORM_EXT_MODULES . 'integrations/class-boldform-ext-integrations.php';
		$this->modules['integrations'] = new BoldForm_Ext_Integrations( $this );

		// Advanced field types — Password, Rich Text, Date Range, NPS, Matrix, Lookup, Geolocation.
		require_once BOLDFORM_EXT_MODULES . 'advanced-fields/class-boldform-ext-advanced-fields.php';
		$this->modules['advanced_fields'] = new BoldForm_Ext_Advanced_Fields( $this );

		// Color Picker — a native color-input field type storing a hex colour.
		require_once BOLDFORM_EXT_MODULES . 'color-picker/class-boldform-ext-color-picker.php';
		$this->modules['color_picker'] = new BoldForm_Ext_Color_Picker( $this );

		// Form Locking — password-protect a form before it renders / accepts submissions.
		require_once BOLDFORM_EXT_MODULES . 'form-locking/class-boldform-ext-form-locking.php';
		$this->modules['form_locking'] = new BoldForm_Ext_Form_Locking( $this );

		// Akismet spam filtering — checks submissions against the Akismet API.
		require_once BOLDFORM_EXT_MODULES . 'akismet/class-boldform-ext-akismet.php';
		$this->modules['akismet'] = new BoldForm_Ext_Akismet( $this );

		// Entry Limit & Cooldown — cap total submissions and throttle per-visitor.
		require_once BOLDFORM_EXT_MODULES . 'entry-limit/class-boldform-ext-entry-limit.php';
		$this->modules['entry_limit'] = new BoldForm_Ext_Entry_Limit( $this );

		// Draft Auto-Save — browser-side autosave/restore of in-progress answers.
		require_once BOLDFORM_EXT_MODULES . 'draft-autosave/class-boldform-ext-draft-autosave.php';
		$this->modules['draft_autosave'] = new BoldForm_Ext_Draft_Autosave( $this );

		// Save & Resume — visitors save progress and return via a private link.
		require_once BOLDFORM_EXT_MODULES . 'save-resume/class-boldform-ext-save-resume.php';
		$this->modules['save_resume'] = new BoldForm_Ext_Save_Resume( $this );

		// Custom Email Editor — per-form custom subject/body with merge tags.
		require_once BOLDFORM_EXT_MODULES . 'custom-email/class-boldform-ext-custom-email.php';
		$this->modules['custom_email'] = new BoldForm_Ext_Custom_Email( $this );

		// PDF Attachment — attach a PDF of the submission to the admin notification.
		require_once BOLDFORM_EXT_MODULES . 'pdf-attachment/class-boldform-ext-pdf-attachment.php';
		$this->modules['pdf_attachment'] = new BoldForm_Ext_PDF_Attachment( $this );

		// Conditional Email Routing — pick the notification recipient from the answers.
		require_once BOLDFORM_EXT_MODULES . 'email-routing/class-boldform-ext-email-routing.php';
		$this->modules['email_routing'] = new BoldForm_Ext_Email_Routing( $this );

		// Custom Thank-You — merge tags in the on-screen confirmation message.
		require_once BOLDFORM_EXT_MODULES . 'custom-confirmation/class-boldform-ext-custom-confirmation.php';
		$this->modules['custom_confirmation'] = new BoldForm_Ext_Custom_Confirmation( $this );

		// Entry Approval — hold submissions for admin review before notifying.
		require_once BOLDFORM_EXT_MODULES . 'entry-approval/class-boldform-ext-entry-approval.php';
		$this->modules['entry_approval'] = new BoldForm_Ext_Entry_Approval( $this );

		// Entry Import — attach entries from a BoldForm entries JSON export onto a chosen form.
		require_once BOLDFORM_EXT_MODULES . 'entry-import/class-boldform-ext-entry-import.php';
		$this->modules['entry_import'] = new BoldForm_Ext_Entry_Import( $this );

		// Entry export — Excel (.xlsx) + PDF export of entries, beside Core's CSV export.
		require_once BOLDFORM_EXT_MODULES . 'entry-export/class-boldform-ext-entry-export.php';
		$this->modules['entry_export'] = new BoldForm_Ext_Entry_Export( $this );
	}

	/**
	 * Registers all hooks for enabled modules with a valid license.
	 *
	 * The license check is intentionally kept here — it routes through
	 * `gates_ext_content()`, a single autoloaded-option read rather than a remote
	 * call, so gating every module costs nothing extra per request and the policy
	 * lives in exactly one place.
	 *
	 * A module registers through up to three channels, in this order:
	 *
	 * 1. `register_persistent_hooks()` — UNCONDITIONAL. Not gated by the license and
	 *    not gated by the module's own toggle. Data defence only: the settings keys
	 *    the module round-trips through `boldform_form_settings_extra`.
	 * 2. `register_protective_hooks()` — gated by the module's own toggle, NOT by the
	 *    license. Restrictions that must never silently lift (see below).
	 * 3. `register_hooks()` — gated by both. Everything the customer is paying for:
	 *    rendering, builder tabs, admin screens, exports.
	 *
	 * Channels 1 and 2 are optional; a module that owns neither simply doesn't
	 * declare them.
	 *
	 * @return void
	 */
	private function register_hooks() {
		// Register directly with WP so hooks are live immediately.
		add_action( 'boldform_admin_menu',          array( $this->admin, 'register_pages' ) );
		add_filter( 'boldform_admin_topbar_items',  array( $this->admin, 'add_topbar_items' ), 10, 2 );

		// NB: the boldform_show_upgrade_cta = __return_false filter that hides Core's
		// upgrade CTAs is registered UNCONDITIONALLY in the main plugin file, so it
		// applies even while Extended is dormant (waiting on a Core update) — not here.

		// Register module hooks.
		foreach ( $this->modules as $module ) {
			// A switched-off module must still be able to defend the data it owns.
			// Core stores form settings as array_merge( $core, $extra ) and models no
			// Extended key in $core, so any module that persists its config through the
			// boldform_form_settings_extra filter has to keep round-tripping those
			// keys even while the feature is off — otherwise the next save of any
			// form silently drops them, and turning the module back on reveals the
			// loss only after the user's work is already gone. Optional by design:
			// modules that persist nothing simply don't declare it.
			//
			// EVERY module that registers boldform_form_settings_extra MUST do it from
			// here and never from register_hooks(). Gating that filter deletes the keys
			// it owns on the very next save of any form.
			if ( method_exists( $module, 'register_persistent_hooks' ) ) {
				$module->register_persistent_hooks( $this->loader );
			}

			if ( ! $module->is_enabled() ) {
				continue;
			}

			// Some modules exist to WITHHOLD behaviour rather than add it — a password
			// wall, an entry cap, a spam check, a hold-for-review queue. Gating those
			// does not lock the site down, it opens it up: a password-protected form
			// built from Core-only fields would render in full to anonymous visitors,
			// because the license gate's own check (form_has_ext_content()) is false
			// for it. A lock must never be able to become an unlock, so their
			// enforcement runs on the module toggle alone and ignores the license.
			//
			// This grants nothing: on a never-activated install none of these settings
			// can have been configured, so every one of these callbacks is a no-op. It
			// only matters on the entitled -> gated transition, i.e. after an explicit
			// Deactivate, where silently dropping a restriction the admin set up is the
			// worst thing this plugin could do.
			if ( method_exists( $module, 'register_protective_hooks' ) ) {
				$module->register_protective_hooks( $this->loader );
			}

			if ( ! $this->gates_ext_content() ) {
				$module->register_hooks( $this->loader );
			}
		}
	}

	/**
	 * Returns the Core plugin instance.
	 *
	 * @return BoldForm
	 */
	public function get_core() {
		return $this->core;
	}

	/**
	 * Whether request-time premium content must be withheld.
	 *
	 * Always false. BoldForm is sold outright and ships no licence system (D-17), so
	 * there is no state in which a visitor should be shown less than the site owner
	 * paid for.
	 *
	 * Ten call sites read this, and register_hooks() reads it once at boot to decide
	 * whether the feature modules register at all -- which is why the add-on's
	 * licence-keyed answer emptied the builder palette on every unactivated install
	 * before this was flattened.
	 *
	 * @return bool
	 */
	public function gates_ext_content() {
		return false;
	}

	/**
	 * Whether a form contains any field type that BoldForm provides.
	 *
	 * The type list comes from `boldform_allowed_field_types` seeded with an empty
	 * array, which returns exactly Extended's own registrations (Core builds its core list
	 * as a local variable and only then applies the filter). That list is registered
	 * unconditionally — deliberately permissive so re-saving a form never strips a
	 * placed field — so it stays complete and correct regardless of license state, and
	 * a newly added Extended field type is picked up here automatically.
	 *
	 * @param object|null $form_record Raw form row carrying a `fields_json` property.
	 * @return bool
	 */
	public function form_has_ext_content( $form_record ) {
		if ( ! is_object( $form_record ) || empty( $form_record->fields_json ) ) {
			return false;
		}

		$ext_types = array_flip( (array) apply_filters( 'boldform_allowed_field_types', array() ) );
		if ( ! $ext_types ) {
			return false;
		}

		$decoded = json_decode( (string) $form_record->fields_json, true );
		if ( ! is_array( $decoded ) ) {
			return false;
		}

		// Core stores either the nested rows→columns→fields structure or, for
		// programmatically created forms, a flat { "fields": [...] } shape.
		$rows = isset( $decoded['rows'] ) && is_array( $decoded['rows'] )
			? $decoded['rows']
			: array( array( 'columns' => array( array( 'fields' => isset( $decoded['fields'] ) ? $decoded['fields'] : array() ) ) ) );

		foreach ( $rows as $row ) {
			foreach ( (array) ( isset( $row['columns'] ) ? $row['columns'] : array() ) as $column ) {
				foreach ( (array) ( isset( $column['fields'] ) ? $column['fields'] : array() ) as $field ) {
					if ( isset( $field['type'] ) && isset( $ext_types[ $field['type'] ] ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Returns the shared merge-tag engine.
	 *
	 * One instance per request, so its per-form and per-entry caches are shared by
	 * every module that renders a template for the same submission.
	 *
	 * @return BoldForm_Ext_Merge_Tags
	 */
	public function get_merge_tags() {
		return $this->merge_tags;
	}

	/**
	 * Whether a named feature module is enabled.
	 *
	 * Reads from the single autoloaded option `boldform_ext_modules` (a key => '0'|'1'
	 * map), so the per-request module gating costs one autoloaded read instead of one
	 * DB query per module. Modules absent from the map default to enabled — this keeps
	 * always-on field-type providers active and new feature modules on until toggled.
	 *
	 * @param string $name Module name (e.g., 'multi_page', 'payments').
	 * @return bool
	 */
	public function is_module_enabled( $name ) {
		if ( null === $this->module_states ) {
			$this->module_states = $this->load_module_states();
		}

		return ! isset( $this->module_states[ $name ] ) || '1' === (string) $this->module_states[ $name ];
	}

	/**
	 * Loads the module on/off map, migrating the legacy per-module options once.
	 *
	 * @return array<string, string>
	 */
	private function load_module_states() {
		$states = get_option( 'boldform_ext_modules', null );

		if ( is_array( $states ) ) {
			return $states;
		}

		global $wpdb;

		/*
		 * One-time migration: fold any legacy `boldform_ext_module_{key}` options into
		 * the single autoloaded map, preserving each saved choice, then remove them.
		 *
		 * Discovered by querying the options table rather than by iterating
		 * get_feature_modules(). That method builds translated UI labels, and this
		 * runs during plugins_loaded -- before init -- so reaching it here triggers
		 * WordPress's _load_textdomain_just_in_time notice on every fresh install,
		 * where the map option does not exist yet. Querying also cannot drift from
		 * the option names it is looking for.
		 */
		$states = array();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-shot migration keyed by option-name prefix; no cache exists for that.
		$legacy_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( 'boldform_ext_module_' ) . '%'
			)
		);

		foreach ( (array) $legacy_rows as $row ) {
			$key            = substr( $row->option_name, strlen( 'boldform_ext_module_' ) );
			$states[ $key ] = '1' === (string) $row->option_value ? '1' : '0';
			delete_option( $row->option_name );
		}

		update_option( 'boldform_ext_modules', $states, true );

		return $states;
	}

	/**
	 * Persists the module on/off map (called by the settings save handler).
	 *
	 * @param array<string, string> $states Module key => '0'|'1'.
	 * @return void
	 */
	public function set_module_states( array $states ) {
		$this->module_states = $states;
		update_option( 'boldform_ext_modules', $states, true );
	}

	/**
	 * Returns the user-toggleable FEATURE modules with their UI labels.
	 *
	 * This is the single source of truth for the Settings → Features toggles: the
	 * settings view renders one checkbox per entry and the save handler persists the
	 * same keys, so the UI and the saved options can never drift apart.
	 *
	 * Field-type provider modules (advanced_fields, image_choice, repeater, signature,
	 * hidden_field, calculation) are intentionally NOT listed — disabling them would
	 * break any form already using those field types, so they are always active.
	 *
	 * @return array<string, array{label: string, description: string}>
	 */
	public function get_feature_modules() {
				// Ordered by the lifecycle of a form, not by the order features were built,
		// so the Settings > Features screen reads as coherent groups:
		// Build the form -> Protect it -> Visitor experience -> Delivery ->
		// Entry management -> Reporting. Keys are unchanged, so saved toggle
		// states and the save handler (which reads by key) are unaffected by order.
		return array(
			// --- Build the form ---
			'multi_page'    => array(
				'label'       => __( 'Multi-Page Forms', 'boldform' ),
				'description' => __( 'Enable step-based forms with page breaks', 'boldform' ),
			),
			'payments'      => array(
				'label'       => __( 'Payment Integration', 'boldform' ),
				'description' => __( 'Enable PayPal and Stripe payment collection on forms', 'boldform' ),
			),
			'color_picker'  => array(
				'label'       => __( 'Color Picker Field', 'boldform' ),
				'description' => __( 'Add a colour-picker field (swatch, hue map, hex input) that stores a hex colour', 'boldform' ),
			),

			// --- Protect the form (access & anti-spam) ---
			'form_locking'  => array(
				'label'       => __( 'Form Locking', 'boldform' ),
				'description' => __( 'Password-protect a form before it can be viewed or submitted', 'boldform' ),
			),
			'akismet'       => array(
				'label'       => __( 'Akismet Spam Protection', 'boldform' ),
				'description' => __( 'Check submissions against Akismet and block spam (needs an Akismet API key)', 'boldform' ),
			),
			'entry_limit'   => array(
				'label'       => __( 'Entry Limit & Cooldown', 'boldform' ),
				'description' => __( 'Cap total submissions per form and throttle repeat submissions per visitor', 'boldform' ),
			),

			// --- Visitor experience ---
			'auto_populate' => array(
				'label'       => __( 'Auto-Populate', 'boldform' ),
				'description' => __( 'Pre-fill fields from the URL, the logged-in user, or the current post', 'boldform' ),
			),
			'draft_autosave' => array(
				'label'       => __( 'Draft Auto-Save', 'boldform' ),
				'description' => __( 'Let visitors resume an in-progress form from their own browser', 'boldform' ),
			),
			'save_resume'   => array(
				'label'       => __( 'Save & Resume', 'boldform' ),
				'description' => __( 'Let visitors save their progress and continue later via a private link', 'boldform' ),
			),

			// --- Delivery (after a successful submission) ---
			'custom_email'  => array(
				'label'       => __( 'Custom Email Editor', 'boldform' ),
				'description' => __( 'Design a custom subject and HTML body using merge tags', 'boldform' ),
			),
			'pdf_attachment' => array(
				'label'       => __( 'PDF Attachment', 'boldform' ),
				'description' => __( 'Attach a PDF of each submission to the form\'s admin notification', 'boldform' ),
			),
			'email_routing' => array(
				'label'       => __( 'Conditional Email Routing', 'boldform' ),
				'description' => __( 'Route notifications to different people based on the answers', 'boldform' ),
			),
			'custom_confirmation' => array(
				'label'       => __( 'Custom Thank-You', 'boldform' ),
				'description' => __( 'Personalise the on-screen confirmation with the visitor\'s own answers, using merge tags', 'boldform' ),
			),
			'webhooks'      => array(
				'label'       => __( 'Webhooks', 'boldform' ),
				'description' => __( 'Send submissions to external URLs after a successful entry', 'boldform' ),
			),
			'integrations'  => array(
				'label'       => __( 'Integrations', 'boldform' ),
				'description' => __( 'Send submissions to connected CRMs and marketing tools', 'boldform' ),
			),

			// --- Entry management (admin) ---
			'entry_approval' => array(
				'label'       => __( 'Entry Approval Workflow', 'boldform' ),
				'description' => __( 'Hold submissions for admin review before notifications and integrations run', 'boldform' ),
			),
			'entry_editing' => array(
				'label'       => __( 'Entry Editing', 'boldform' ),
				'description' => __( 'Edit the stored values of a submission from the entry screen', 'boldform' ),
			),
			'entry_notes'   => array(
				'label'       => __( 'Entry Notes', 'boldform' ),
				'description' => __( 'Add private, admin-only notes to any form submission', 'boldform' ),
			),
			'entry_import'  => array(
				'label'       => __( 'Entry Import', 'boldform' ),
				'description' => __( 'Import entries from a BoldForm entries export onto a chosen form', 'boldform' ),
			),
			'entry_export'  => array(
				'label'       => __( 'Excel & PDF Export', 'boldform' ),
				'description' => __( 'Export entries as Excel or PDF, alongside the built-in CSV export', 'boldform' ),
			),

			// --- Reporting ---
			'analytics'     => array(
				'label'       => __( 'Analytics', 'boldform' ),
				'description' => __( 'Track form views and conversion reports', 'boldform' ),
			),
		);
	}
}
