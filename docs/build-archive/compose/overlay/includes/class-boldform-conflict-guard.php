<?php
/**
 * Guards against BoldForm running alongside the two-plugin build.
 *
 * @package BoldForm
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Detects the free plugin or its add-on and stands BoldForm down before it can fatal.
 *
 * BoldForm contains every class both of those plugins define. Two of them loaded in
 * one request is a redeclare fatal, which WordPress renders as a blank white page
 * with the admin locked out — the single worst failure mode this product can have,
 * and the most likely one, because the obvious way to buy BoldForm is to already be
 * running the free plugin.
 *
 * Load order makes the check reliable rather than lucky. WordPress loads active
 * plugins in sorted path order, and both old plugin paths sort
 * ahead of "boldform/…" (a hyphen precedes a slash), so by the time this file runs
 * their symbols already exist. The option is checked as well, for the case where
 * they are active but something has deferred their load.
 */
class BoldForm_Conflict_Guard {

	/**
	 * Plugin files that cannot coexist with this one.
	 *
	 * @var string[]
	 */
	const CONFLICTS = array(
		'boldform-lite/boldform-lite.php', // compose:allow-legacy-name
		'boldform-pro/boldform-pro.php',   // compose:allow-legacy-name
	);

	/**
	 * Whether a conflicting plugin is present in this request.
	 *
	 * @return bool
	 */
	public static function conflicted() {
		// Already loaded: the symbols are the proof, whatever the option says.
		if ( class_exists( 'BoldForm_Lite', false ) || class_exists( 'BoldForm_Pro', false ) ) { // compose:allow-legacy-name
			return true;
		}

		return array() !== self::active_conflicts();
	}

	/**
	 * The conflicting plugin files that are currently active.
	 *
	 * @return string[]
	 */
	public static function active_conflicts() {
		$active = (array) get_option( 'active_plugins', array() );

		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		return array_values( array_intersect( self::CONFLICTS, $active ) );
	}

	/**
	 * Stand down: deactivate this plugin and explain why.
	 *
	 * Deactivating self is deliberate. Merely refusing to boot would leave an
	 * apparently-active plugin doing nothing, which reads as "BoldForm is broken"
	 * rather than "these two cannot run together".
	 *
	 * @return void
	 */
	public static function engage() {
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );

		add_action(
			'admin_init',
			static function () {
				if ( ! function_exists( 'deactivate_plugins' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}

				deactivate_plugins( plugin_basename( BOLDFORM_FILE ) );

				// Suppress the "Plugin activated" notice that would otherwise sit
				// above ours and contradict it.
				unset( $_GET['activate'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
		);
	}

	/**
	 * Render the explanation.
	 *
	 * @return void
	 */
	public static function notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p><strong>%1$s</strong> — %2$s</p><p>%3$s</p></div>',
			esc_html__( 'BoldForm could not start', 'boldform' ),
			esc_html__( 'BoldForm already includes everything the free BoldForm plugin and its add-on provide, so they cannot run at the same time.', 'boldform' ),
			esc_html__( 'Deactivate the other BoldForm plugins, then activate BoldForm again. Your forms, entries and settings are kept — BoldForm reads the same database tables and carries your settings over automatically.', 'boldform' )
		);
	}
}
