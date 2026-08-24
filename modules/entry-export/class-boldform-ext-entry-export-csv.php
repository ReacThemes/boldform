<?php
/**
 * CSV entry exporter (Tools → Entries panel).
 *
 * BoldForm already streams CSV from the Entries screen; this exporter lets
 * the Extended "Export format" selector on Settings → Tools → Entries offer CSV too,
 * scoped to all forms or a single form. It drives Core's shared exporter so the
 * output matches the Entries-screen CSV exactly, and applies the same
 * spreadsheet-formula-injection guard.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Streams the shared entries dataset as a CSV download.
 */
class BoldForm_Ext_Entry_Export_Csv {

	/**
	 * Streams the export. Sends the file and does not return meaningfully — the
	 * caller exits immediately afterwards.
	 *
	 * @param BoldForm_Admin  $core_admin Core admin controller (owns the exporter).
	 * @param array<string, mixed> $filters    Filter set (e.g. array() = all, or form_id).
	 * @return void
	 */
	public function stream( $core_admin, array $filters ) {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		$filename = 'boldform-entries-' . gmdate( 'Y-m-d' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		$output = fopen( 'php://output', 'w' );
		$self   = $this;

		$core_admin->stream_entries_export(
			$filters,
			static function ( $columns ) use ( $output, $self ) {
				fputcsv( $output, array_map( array( $self, 'escape_cell' ), array_merge( array( 'Entry ID', 'Form ID', 'Date' ), $columns ) ) );
			},
			static function ( $row ) use ( $output, $self ) {
				fputcsv( $output, array_map( array( $self, 'escape_cell' ), $row ) );
			}
		);

		fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output stream, not a filesystem file.
	}

	/**
	 * Neutralizes CSV/spreadsheet formula injection in a single cell — the same
	 * policy Core applies to its Entries-screen CSV export.
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	public function escape_cell( $value ) {
		$value = is_scalar( $value ) ? (string) $value : '';

		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			$value = "'" . $value;
		}

		return $value;
	}
}
