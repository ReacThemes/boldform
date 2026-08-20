<?php
/**
 * Carries settings over from the two-plugin build.
 *
 * @package BoldForm
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Re-keys stored options from the old namespaces onto BoldForm's.
 *
 * The seven database tables need nothing: they were already named boldform_* with no
 * lite/pro infix, so BoldForm reads every existing form and entry as-is. Options are
 * the whole migration surface — the identifier rename moved every key, and without
 * this a site that upgrades finds its SMTP credentials, licence, payment gateways
 * and feature toggles apparently wiped.
 *
 * Keys are discovered by scanning the options table rather than listed here. A fixed
 * list cannot express boldform_pro_module_{key} (one option per feature module) and
 * goes stale the moment either source adds an option; the scan applies exactly the
 * same prefix rules the build applies to the code, so the two cannot drift apart.
 */
class BoldForm_Standalone_Migrator {

	/**
	 * Option recording that the migration has run, so it runs once per site.
	 */
	const MARKER = 'boldform_migrated_from_split';

	/**
	 * Prefix rewrites, applied to option names. Longest first.
	 *
	 * These mirror build/bin/lib/rename.mjs exactly. Any change there needs the same
	 * change here, or upgraded sites silently lose the options the rename moved.
	 *
	 * @var array<string, string>
	 */
	const PREFIXES = array(
		'boldform_lite_' => 'boldform_',      // compose:allow-legacy-name
		'boldform_pro_'  => 'boldform_ext_',  // compose:allow-legacy-name
	);

	/**
	 * Run once per site, on activation.
	 *
	 * @return void
	 */
	public static function run() {
		if ( is_multisite() ) {
			// Network activation reaches every site; a per-site activation reaches one.
			// Either way each site keeps its own marker, so this is safe to repeat.
			$sites = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );

			foreach ( $sites as $site_id ) {
				switch_to_blog( $site_id );
				self::migrate_site();
				restore_current_blog();
			}

			return;
		}

		self::migrate_site();
	}

	/**
	 * Safety net for upgrades performed by overwriting the plugin directory.
	 *
	 * Uploading a new zip over an active plugin does not always fire the activation
	 * hook, so the migration would never run and the site would look wiped. One
	 * autoloaded option read per admin request is the price of not depending on it.
	 *
	 * @return void
	 */
	public static function maybe_run() {
		if ( get_option( self::MARKER ) ) {
			return;
		}

		self::migrate_site();
	}

	/**
	 * Re-key every old-namespace option on the current site.
	 *
	 * @return void
	 */
	private static function migrate_site() {
		global $wpdb;

		if ( get_option( self::MARKER ) ) {
			return;
		}

		$moved = 0;

		foreach ( self::PREFIXES as $old_prefix => $new_prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-shot migration; no cache exists for rows keyed by a prefix.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s",
					$wpdb->esc_like( $old_prefix ) . '%'
				)
			);

			foreach ( (array) $rows as $row ) {
				$new_name = $new_prefix . substr( $row->option_name, strlen( $old_prefix ) );

				// Never overwrite. If BoldForm already holds a value for this key the
				// site has been configured since upgrading, and that configuration
				// outranks whatever the old plugin left behind.
				if ( null !== get_option( $new_name, null ) ) {
					continue;
				}

				// Autoload is preserved per key, not defaulted. The settings option
				// deliberately does not autoload — it holds the SMTP password and the
				// captcha secret keys, and autoloading it would put them in the object
				// cache on every request, including front-end ones.
				add_option( $new_name, maybe_unserialize( $row->option_value ), '', $row->autoload );

				++$moved;
			}
		}

		/*
		 * Copy, then leave the originals alone.
		 *
		 * Deleting them would strand anyone who reverts to the two-plugin build after
		 * discovering a problem — the exact moment they can least afford to lose their
		 * licence key and gateway credentials. The old keys are inert once BoldForm is
		 * the only plugin running; they cost a few kilobytes and buy a way back.
		 */

		update_option( self::MARKER, time(), false );

		/**
		 * Fires after settings have been carried over from the two-plugin build.
		 *
		 * @param int $moved Number of option keys copied.
		 */
		do_action( 'boldform_migrated_from_split', $moved );
	}
}
