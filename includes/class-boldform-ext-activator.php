<?php
/**
 * Plugin activation / deactivation.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles plugin activation.
 */
class BoldForm_Ext_Activator {

	/**
	 * Called on register_activation_hook and on version bump (plugins_loaded).
	 *
	 * Creates/updates Extended-specific DB tables.
	 *
	 * @return void
	 */
	public static function activate() {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();

		// ── Payment transactions table ─────────────────────────────────────────
		$transactions_table = $wpdb->prefix . 'boldform_payment_transactions';

		$sql_transactions = "CREATE TABLE {$transactions_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			entry_id bigint(20) unsigned NOT NULL DEFAULT 0,
			form_id bigint(20) unsigned NOT NULL DEFAULT 0,
			gateway varchar(20) NOT NULL DEFAULT '',
			amount decimal(10,2) NOT NULL DEFAULT 0.00,
			currency varchar(3) NOT NULL DEFAULT 'USD',
			status varchar(20) NOT NULL DEFAULT 'pending',
			transaction_id varchar(255) NULL DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY entry_id (entry_id),
			KEY form_id (form_id),
			KEY status (status)
		) {$charset_collate};";

		// ── Form views table (analytics) ──────────────────────────────────────
		$views_table = $wpdb->prefix . 'boldform_form_views';

		$sql_views = "CREATE TABLE {$views_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			form_id bigint(20) unsigned NOT NULL DEFAULT 0,
			view_date date NOT NULL,
			view_count int(10) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY form_date (form_id, view_date),
			KEY form_id (form_id)
		) {$charset_collate};";

		// ── Saved progress table (Save & Resume) ───────────────────────────────
		// One row per saved, in-progress form. `token_hash` stores a SHA-256 hash of
		// the resume token — the plaintext token only ever lives in the resume URL, so
		// a DB leak cannot be replayed into a working resume link. Additive, Extended-owned.
		$saved_progress_table = $wpdb->prefix . 'boldform_saved_progress';

		$sql_saved_progress = "CREATE TABLE {$saved_progress_table} (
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

		// ── Entry edit log (audit trail for admin edits) ───────────────────────
		// One row per admin edit of a stored submission (Entry Editing module).
		$edit_log_table = $wpdb->prefix . 'boldform_entry_edit_log';

		$sql_edit_log = "CREATE TABLE {$edit_log_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			entry_id bigint(20) unsigned NOT NULL DEFAULT 0,
			editor_id bigint(20) unsigned NOT NULL DEFAULT 0,
			changed_fields text NOT NULL,
			edited_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY entry_id (entry_id)
		) {$charset_collate};";

		// ── Entry notes table (private admin notes per submission) ─────────────
		// One row per note (Entry Notes module). Extended-owned; never alters Core's tables.
		$entry_notes_table = $wpdb->prefix . 'boldform_entry_notes';

		$sql_entry_notes = "CREATE TABLE {$entry_notes_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			entry_id bigint(20) unsigned NOT NULL DEFAULT 0,
			author_id bigint(20) unsigned NOT NULL DEFAULT 0,
			note text NOT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY entry_id (entry_id)
		) {$charset_collate};";

		// ── Add payment_status column to boldform_entries ──────────────────────
		$entries_table = $wpdb->prefix . 'boldform_entries';

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql_transactions );
		dbDelta( $sql_views );
		dbDelta( $sql_saved_progress );
		dbDelta( $sql_edit_log );
		dbDelta( $sql_entry_notes );

		// Only touch Core's entries table when it actually exists. Extended depends on
		// BoldForm, but a misconfigured site could activate Extended without it —
		// in that case we must not ALTER a table that isn't there.
		$entries_table_exists = (bool) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'SELECT COUNT(1) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s',
				DB_NAME,
				$entries_table
			)
		);

		if ( $entries_table_exists ) {
			// Add column only if it doesn't exist yet.
			$column_exists = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s',
					DB_NAME,
					$entries_table,
					'payment_status'
				)
			);

			if ( empty( $column_exists ) ) {
				$wpdb->query( "ALTER TABLE `{$entries_table}` ADD COLUMN `payment_status` varchar(20) NULL DEFAULT NULL" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
			}

			// ── Add approval_status column (Entry Approval Workflow) ──────────
			// NULL = approval not applicable; 'pending'|'approved'|'rejected'.
			$approval_column_exists = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s',
					DB_NAME,
					$entries_table,
					'approval_status'
				)
			);

			if ( empty( $approval_column_exists ) ) {
				$wpdb->query( "ALTER TABLE `{$entries_table}` ADD COLUMN `approval_status` varchar(20) NULL DEFAULT NULL" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
			}

			// ── Add approval_notified flag (Entry Approval send-once guarantee) ──
			// Tracks whether an entry's held notifications/integrations have already
			// fired, so approve/reject can be toggled freely without ever re-sending.
			$notified_column_exists = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s',
					DB_NAME,
					$entries_table,
					'approval_notified'
				)
			);

			if ( empty( $notified_column_exists ) ) {
				$wpdb->query( "ALTER TABLE `{$entries_table}` ADD COLUMN `approval_notified` tinyint(1) NOT NULL DEFAULT 0" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
				// Backfill: any entry already 'approved' under the earlier
				// terminal-approve logic has already sent its notifications.
				$wpdb->query( "UPDATE `{$entries_table}` SET `approval_notified` = 1 WHERE `approval_status` = 'approved'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
			}
		}

		// Defence-in-depth against payment replay: a unique index on
		// (gateway, transaction_id) makes a duplicate "paid" row impossible even
		// under a race. Best-effort — added only when absent and only if existing
		// data has no duplicates (the application also dedups before inserting).
		$index_exists = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'SELECT COUNT(1) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND INDEX_NAME = %s',
				DB_NAME,
				$transactions_table,
				'txn_gateway_unique'
			)
		);

		if ( ! $index_exists ) {
			$has_dupes = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
				"SELECT COUNT(1) FROM (
					SELECT gateway, transaction_id FROM `{$transactions_table}`
					WHERE transaction_id IS NOT NULL AND transaction_id <> ''
					GROUP BY gateway, transaction_id HAVING COUNT(*) > 1
				) d"
			);

			if ( 0 === $has_dupes ) {
				$suppress = $wpdb->suppress_errors( true );
				$wpdb->query( "ALTER TABLE `{$transactions_table}` ADD UNIQUE KEY `txn_gateway_unique` (`gateway`, `transaction_id`(191))" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->suppress_errors( $suppress );
			}
		}

		update_option( 'boldform_ext_db_version', BOLDFORM_EXT_VERSION );
	}

}
