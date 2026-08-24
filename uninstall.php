<?php
/**
 * Uninstall BoldForm.
 *
 * WordPress invokes only the plugin root's uninstall.php, but BoldForm is composed
 * from two halves that each ship their own routine — and each half owns data the
 * other knows nothing about (the core owns forms, entries and integration
 * connections; the extended half owns the payment, analytics, save-and-resume and
 * entry-note tables, plus the columns it added to the entries table). Running only
 * one of them leaves orphaned tables behind on a plugin the user believed they had
 * removed cleanly, so this runs both, in dependency order.
 *
 * Both routines are independently opt-in: each checks its own "remove data on
 * uninstall" setting and does nothing without it.
 *
 * @package BoldForm
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$boldform_uninstall_dir = plugin_dir_path( __FILE__ );

// Extended first: it drops the columns it added to the core's entries table, which
// has to happen while that table still exists.
$boldform_uninstall_extended = $boldform_uninstall_dir . 'includes/uninstall-extended.php';
if ( is_readable( $boldform_uninstall_extended ) ) {
	require $boldform_uninstall_extended;
}

$boldform_uninstall_core = $boldform_uninstall_dir . 'includes/uninstall-core.php';
if ( is_readable( $boldform_uninstall_core ) ) {
	require $boldform_uninstall_core;
}

/*
 * Third: the residue of a migrated install.
 *
 * BoldForm_Migrator COPIES the free plugin's options rather than moving them, so a
 * site that came from the two-plugin build can be rolled back. Neither routine above
 * knows those old keys exist — each deletes only the names its own half writes — so
 * uninstalling left roughly a dozen options and a scheduled event behind on exactly
 * the sites that had the most data. That reads as "it did not clean up after itself",
 * which is the one impression an uninstall routine exists to avoid.
 *
 * Gated on the same opt-in as everything else: whichever half the user allowed to
 * remove data, the copies of that data go too. Opt out and the rollback path is
 * preserved intact, which is the whole reason the copies are there.
 */
$boldform_uninstall_residue = static function () {
	global $wpdb;

	$boldform_core_optin     = ! empty( get_option( 'boldform_settings', array() )['uninstall_data'] );
	$boldform_extended_optin = '1' === (string) get_option( 'boldform_ext_uninstall_data', '0' );

	if ( ! $boldform_core_optin && ! $boldform_extended_optin ) {
		return;
	}

	// Scheduled by the old add-on under its own hook name. Nothing answers it now,
	// so WordPress would keep firing an event with no listener forever.
	wp_clear_scheduled_hook( 'boldform_pro_save_resume_cleanup' ); // compose:allow-legacy-name
	wp_clear_scheduled_hook( 'boldform_lite_integration_dispatch' ); // compose:allow-legacy-name

	// Every option and transient either old plugin wrote, by prefix. The migrator's
	// own marker goes too: with the data gone there is nothing left to migrate.
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// Concatenated a line at a time rather than written as one heredoc so that
		// every line naming an old prefix can carry its own opt-in marker. The
		// assertions that scan for tier names read line by line, and a marker on the
		// closing line of a multi-line string does not cover the lines above it.
		"DELETE FROM `{$wpdb->options}`"
		. " WHERE option_name LIKE 'boldform\_lite\_%'" // compose:allow-legacy-name
		. " OR option_name LIKE 'boldform\_pro\_%'" // compose:allow-legacy-name
		. " OR option_name LIKE '\_transient\_boldform\_lite\_%'" // compose:allow-legacy-name
		. " OR option_name LIKE '\_transient\_timeout\_boldform\_lite\_%'" // compose:allow-legacy-name
		. " OR option_name LIKE '\_transient\_boldform\_pro\_%'" // compose:allow-legacy-name
		. " OR option_name LIKE '\_transient\_timeout\_boldform\_pro\_%'" // compose:allow-legacy-name
		. " OR option_name = 'boldform_migrated_from_split'"
	);
};

if ( is_multisite() ) {
	$boldform_residue_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $boldform_residue_sites as $boldform_residue_site ) {
		switch_to_blog( (int) $boldform_residue_site );
		$boldform_uninstall_residue();
		restore_current_blog();
	}
} else {
	$boldform_uninstall_residue();
}
