<?php
/**
 * Uninstall BoldForm.
 *
 * Removes plugin settings + operational cruft on every uninstall, and — only when
 * the admin opted in (Settings → Data → "On Uninstall") — drops the Extended tables and
 * the payment_status / approval_status columns it added to Core's entries table.
 * Multisite-aware.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

/**
 * Removes BoldForm data for the current site.
 *
 * @return void
 */
$boldform_ext_uninstall_site = static function () use ( $wpdb ) {
	$remove_data = '1' === (string) get_option( 'boldform_ext_uninstall_data', '0' );

	// ── Always: clear scheduled events owned by Extended ──────────────────────────
	wp_clear_scheduled_hook( 'boldform_webhook_dispatch' );
	wp_clear_scheduled_hook( 'boldform_webhook_dispatch_retry' );
	wp_clear_scheduled_hook( 'boldform_ext_save_resume_cleanup' );

	// ── Always: delete config options ────────────────────────────────────────
	delete_option( 'boldform_ext_db_version' );
	delete_option( 'boldform_ext_payment_settings' );
	delete_option( 'boldform_ext_modules' ); // Consolidated module on/off map.
	delete_option( 'boldform_ext_save_resume_db' ); // Save & Resume schema flag.

	// ── Always: delete per-module toggle options + operational cruft ─────────
	// (PayPal pending orders, webhook delivery logs) and any leftover transients.
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		"DELETE FROM `{$wpdb->options}` WHERE option_name LIKE 'boldform_ext_module_%'
			OR option_name LIKE 'boldform_paypal_pending_%'
			OR option_name LIKE 'boldform_wh_log_%'
			OR option_name LIKE 'edd_sl_%'
			OR option_name LIKE 'edd_api_request_%'
			OR option_name LIKE '\\_transient\\_boldform_paypal_token\\_%'
			OR option_name LIKE '\\_transient\\_timeout\\_boldform_paypal_token\\_%'"
	);

	// The uninstall opt-in flag itself is removed last so the check above is valid.
	delete_option( 'boldform_ext_uninstall_data' );

	if ( ! $remove_data ) {
		return; // Preserve payment records, analytics, and the entries column.
	}

	// ── Opt-in only: drop Extended tables + the column added to Core's entries ─────
	$transactions   = esc_sql( $wpdb->prefix . 'boldform_payment_transactions' );
	$views          = esc_sql( $wpdb->prefix . 'boldform_form_views' );
	$saved_progress = esc_sql( $wpdb->prefix . 'boldform_saved_progress' );
	$edit_log       = esc_sql( $wpdb->prefix . 'boldform_entry_edit_log' );
	$entry_notes    = esc_sql( $wpdb->prefix . 'boldform_entry_notes' );
	$entries        = esc_sql( $wpdb->prefix . 'boldform_entries' );

	$wpdb->query( "DROP TABLE IF EXISTS `{$transactions}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( "DROP TABLE IF EXISTS `{$views}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( "DROP TABLE IF EXISTS `{$saved_progress}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( "DROP TABLE IF EXISTS `{$edit_log}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( "DROP TABLE IF EXISTS `{$entry_notes}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

	// Drop the payment_status column only if Core's entries table + column exist.
	$column_exists = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->prepare(
			'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s',
			DB_NAME,
			$wpdb->prefix . 'boldform_entries',
			'payment_status'
		)
	);

	if ( ! empty( $column_exists ) ) {
		$suppress = $wpdb->suppress_errors( true );
		$wpdb->query( "ALTER TABLE `{$entries}` DROP COLUMN `payment_status`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->suppress_errors( $suppress );
	}

	// Drop the approval_status column only if Core's entries table + column exist.
	$approval_column_exists = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->prepare(
			'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s',
			DB_NAME,
			$wpdb->prefix . 'boldform_entries',
			'approval_status'
		)
	);

	if ( ! empty( $approval_column_exists ) ) {
		$suppress = $wpdb->suppress_errors( true );
		$wpdb->query( "ALTER TABLE `{$entries}` DROP COLUMN `approval_status`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->suppress_errors( $suppress );
	}

	// Drop the approval_notified column only if Core's entries table + column exist.
	$notified_column_exists = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->prepare(
			'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s',
			DB_NAME,
			$wpdb->prefix . 'boldform_entries',
			'approval_notified'
		)
	);

	if ( ! empty( $notified_column_exists ) ) {
		$suppress = $wpdb->suppress_errors( true );
		$wpdb->query( "ALTER TABLE `{$entries}` DROP COLUMN `approval_notified`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->suppress_errors( $suppress );
	}
};

if ( is_multisite() ) {
	$boldform_ext_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $boldform_ext_site_ids as $boldform_ext_site_id ) {
		switch_to_blog( (int) $boldform_ext_site_id );
		$boldform_ext_uninstall_site();
		restore_current_blog();
	}
} else {
	$boldform_ext_uninstall_site();
}
