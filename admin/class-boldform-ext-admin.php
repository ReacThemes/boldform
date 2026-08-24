<?php
/**
 * Admin settings and menu management for BoldForm.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages Extended admin pages and settings.
 */
class BoldForm_Ext_Admin {

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * Hook suffix of the Extended settings page, returned by add_submenu_page().
	 *
	 * The parent menu title is "BoldForm", so WordPress derives the submenu
	 * hook from sanitize_title( 'BoldForm' ) = "boldform" (e.g.
	 * "boldform_page_boldform-advanced"), NOT from the parent slug. We store
	 * the real value rather than hardcode a guessed string.
	 *
	 * @var string
	 */
	private $settings_hook = '';

	/**
	 * Constructor.
	 *
	 * @param BoldForm_Ext $ext Extended plugin instance.
	 */
	public function __construct( BoldForm_Ext $ext ) {
		$this->ext = $ext;
	}

	/**
	 * Registers admin pages.
	 *
	 * Called via boldform_admin_menu action.
	 * Adds a "Extended Settings" submenu under BoldForm in the admin.
	 *
	 * @param BoldForm_Admin $core_admin Core admin instance (not used, for consistency).
	 * @return void
	 */
	public function register_pages( $core_admin ) {
		$this->settings_hook = add_submenu_page(
			'boldform',
			__( 'Advanced', 'boldform' ),
			__( 'Advanced', 'boldform' ),
			'manage_options',
			'boldform-advanced',
			array( $this, 'render_settings_page' )
		);

		// WordPress's own file_exists()-based fallback for which sidebar item to mark
		// "current" is unreliable on some server setups (see the Core plugin's
		// BoldForm_Admin::force_submenu_highlight() for the full explanation), so
		// set it explicitly here too.
		if ( $this->settings_hook ) {
			add_action(
				'load-' . $this->settings_hook,
				function () {
					$GLOBALS['submenu_file'] = 'boldform-advanced';
				}
			);
		}

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_init', array( $this, 'handle_settings_save' ) );

	}

	/**
	 * Adds Extended links to the admin topbar.
	 *
	 * Called via boldform_admin_topbar_items filter.
	 *
	 * @param array<int, array<string, string>> $items Array of topbar items.
	 * @param string                             $active_page Currently active page slug.
	 * @return array<int, array<string, string>>
	 */
	public function add_topbar_items( array $items, $active_page ) {
		$items[] = array(
			'slug'  => 'boldform-advanced',
			'label' => __( 'Advanced', 'boldform' ),
			'icon'  => 'dashicons-star-filled',
			'url'   => admin_url( 'admin.php?page=boldform-advanced' ),
		);
		return $items;
	}

	/**
	 * Enqueues admin assets on the Extended settings page.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		if ( $hook !== $this->settings_hook ) {
			return;
		}

		// This Extended page is part of the BoldForm menu, so it should show only BoldForm's
		// own notices — like every Core screen does. Reuse Core's foreign-notice purge
		// (deferred to in_admin_header so it runs after every plugin/theme, including
		// notices added as late as admin_head, and stripped server-side so there is no
		// flash of a notice that then jumps into the header). Guarded so an older Core
		// without the method simply keeps its default behaviour.
		$core = $this->ext->get_core();
		if ( $core && method_exists( $core, 'get_admin' ) ) {
			$core_admin = $core->get_admin();
			if ( $core_admin && method_exists( $core_admin, 'suppress_foreign_notices' ) ) {
				add_action( 'in_admin_header', array( $core_admin, 'suppress_foreign_notices' ), 1000 );
			}
		}

		// Reuse Core's settings stylesheet so the Extended page shares the exact same
		// design system (topbar, sidebar, cards, field rows, toggles). It is not
		// normally enqueued on Extended screens, so register it directly from Core.
		if ( defined( 'BOLDFORM_URL' ) ) {
			$core_version = defined( 'BOLDFORM_VERSION' ) ? BOLDFORM_VERSION : BOLDFORM_EXT_VERSION;
			wp_enqueue_style(
				'boldform-admin',
				BOLDFORM_URL . 'assets/css/settings.css',
				array( 'wp-admin', 'dashicons' ),
				$core_version
			);
		}

		$css_path = BOLDFORM_EXT_PATH . 'assets/css/admin-ext.css';
		$js_path  = BOLDFORM_EXT_PATH . 'assets/js/admin-ext.js';

		wp_enqueue_style(
			'boldform-ext-admin',
			BOLDFORM_EXT_URL . 'assets/css/admin-ext.css',
			array( 'wp-admin', 'dashicons', 'boldform-admin' ),
			file_exists( $css_path ) ? (string) filemtime( $css_path ) : BOLDFORM_EXT_VERSION
		);

		wp_enqueue_script(
			'boldform-ext-admin',
			BOLDFORM_EXT_URL . 'assets/js/admin-ext.js',
			array(),
			file_exists( $js_path ) ? (string) filemtime( $js_path ) : BOLDFORM_EXT_VERSION,
			true
		);

	}

	/**
	 * Handles Extended settings form submission.
	 *
	 * @return void
	 */
	public function handle_settings_save() {
		// Exit early if not a POST request.
		if ( 'POST' !== wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
			return;
		}

		// Check nonce.
		if ( ! isset( $_POST['boldform_ext_settings_nonce'] ) ) {
			return;
		}

		check_admin_referer( 'boldform_ext_save_settings', 'boldform_ext_settings_nonce' );

		// Check capability.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Save per-module toggles into the single autoloaded map. Driven by the same
		// canonical list the settings view renders, so UI and storage can't drift.
		//
		// Skipped entirely while gated. The toggles render disabled, so a normal save
		// posts nothing for them and the hidden-field fallback round-trips each
		// module's real saved state — but nothing stops someone re-enabling a checkbox
		// in devtools. Registration is still refused by BoldForm_Ext::register_hooks(),
		// so this only prevents a misleading "on" appearing in storage and in the UI.
		if ( ! $this->ext->gates_ext_content() ) {
			$states = array();
			foreach ( array_keys( $this->ext->get_feature_modules() ) as $module ) {
				$states[ $module ] = empty( $_POST[ 'boldform_ext_module_' . $module ] ) ? '0' : '1';
			}
			$this->ext->set_module_states( $states );
		}

		// Save the Akismet API key (autoloaded — read on every submission gate).
		update_option( 'boldform_ext_akismet_key', sanitize_text_field( wp_unslash( $_POST['boldform_ext_akismet_key'] ?? '' ) ), true );

		// Save the "remove all data on uninstall" opt-in (default off, not autoloaded).
		update_option( 'boldform_ext_uninstall_data', empty( $_POST['boldform_ext_uninstall_data'] ) ? '0' : '1', false );

		// Save global payment settings.
		BoldForm_Ext_Payment_Settings::save( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized inside save()

		// Return to the tab the user was on (URL-based tabs, like Core).
		$redirect = add_query_arg( 'boldform_ext_saved', '1', admin_url( 'admin.php?page=boldform-advanced' ) );
		$tab      = isset( $_POST['bfp_tab'] ) ? sanitize_key( wp_unslash( $_POST['bfp_tab'] ) ) : '';
		if ( in_array( $tab, array( 'features', 'payments', 'data' ), true ) ) {
			$redirect = add_query_arg( 'tab', $tab, $redirect );
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Renders the Extended settings page.
	 *
	 * @return void
	 */
	public function render_settings_page() {
		require BOLDFORM_EXT_PATH . 'admin/views/settings.php';
	}
}
