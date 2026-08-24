<?php
/**
 * Excel (.xlsx) entry exporter.
 *
 * Streams a native XLSX workbook to the browser using the bundled OpenSpout
 * writer. Rows are appended as they arrive from Core's shared exporter, so peak
 * memory stays flat regardless of how many entries match.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns the shared entries dataset into a downloadable .xlsx file.
 */
class BoldForm_Ext_Entry_Export_Xlsx {

	/**
	 * Streams the export. Sends the file and does not return meaningfully — the
	 * caller exits immediately afterwards.
	 *
	 * Every cell is written as an explicit string so the workbook reproduces the
	 * CSV export's text exactly: leading zeros (phone numbers, postcodes) are kept,
	 * and a submitted value that begins with =, +, -, or @ is stored as literal
	 * text rather than being interpreted as a formula.
	 *
	 * @param BoldForm_Admin  $core_admin Core admin controller (owns the exporter).
	 * @param array<string, mixed> $filters    Filter set from get_entries_export_filters().
	 * @return void
	 */
	public function stream( $core_admin, array $filters ) {
		// Guarantee a clean binary stream: drop any buffered output/notices that would
		// otherwise corrupt the zip container.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		$filename = 'boldform-entries-' . gmdate( 'Y-m-d' ) . '.xlsx';

		$writer = \OpenSpout\Writer\Common\Creator\WriterEntityFactory::createXLSXWriter();
		$writer->openToBrowser( $filename );

		$self = $this;

		$core_admin->stream_entries_export(
			$filters,
			static function ( $columns ) use ( $writer, $self ) {
				$header = array_merge( array( 'Entry ID', 'Form ID', 'Date' ), $columns );
				$writer->addRow( $self->make_row( $header ) );
			},
			static function ( $row ) use ( $writer, $self ) {
				$writer->addRow( $self->make_row( $row ) );
			}
		);

		$writer->close();
	}

	/**
	 * Builds an OpenSpout row of explicitly string-typed cells.
	 *
	 * OpenSpout's Cell stores the value verbatim and only detects a type; forcing
	 * TYPE_STRING keeps the exact text (no numeric coercion) and prevents any cell
	 * from being treated as a formula.
	 *
	 * @param array<int, mixed> $values Cell values.
	 * @return \OpenSpout\Common\Entity\Row
	 */
	public function make_row( array $values ) {
		$cells = array();

		foreach ( $values as $value ) {
			$cell = new \OpenSpout\Common\Entity\Cell( is_scalar( $value ) ? (string) $value : '' );
			$cell->setType( \OpenSpout\Common\Entity\Cell::TYPE_STRING );
			$cells[] = $cell;
		}

		return new \OpenSpout\Common\Entity\Row( $cells, null );
	}
}
