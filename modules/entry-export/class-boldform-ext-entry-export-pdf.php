<?php
/**
 * PDF entry exporter.
 *
 * Renders the shared entries dataset as an HTML table and converts it to a
 * print-ready, landscape A4 PDF using the bundled Dompdf engine.
 *
 * Unlike CSV/Excel (which stream row-by-row), a PDF must be laid out in one pass,
 * so the whole document is held in memory. To keep that bounded on very large
 * result sets the table is capped at {@see self::MAX_ROWS} rows and a truncation
 * note is printed — PDF is intended for reporting/sharing, with CSV or Excel the
 * right tool for a full data dump.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns the shared entries dataset into a downloadable PDF table.
 */
class BoldForm_Ext_Entry_Export_Pdf {

	/**
	 * Maximum entry rows rendered into a single PDF. Beyond this the table is
	 * truncated (with a visible note) to keep layout memory bounded.
	 */
	const MAX_ROWS = 2000;

	/**
	 * Streams the export. Sends the file and does not return meaningfully — the
	 * caller exits immediately afterwards.
	 *
	 * @param BoldForm_Admin  $core_admin Core admin controller (owns the exporter).
	 * @param array<string, mixed> $filters    Filter set from get_entries_export_filters().
	 * @return void
	 */
	public function stream( $core_admin, array $filters ) {
		$columns   = array();
		$body_rows = '';
		$count     = 0;
		$truncated = false;

		$core_admin->stream_entries_export(
			$filters,
			static function ( $cols ) use ( &$columns ) {
				$columns = $cols;
			},
			function ( $row ) use ( &$body_rows, &$count, &$truncated ) {
				if ( $count >= self::MAX_ROWS ) {
					$truncated = true;
					return;
				}
				$body_rows .= $this->render_row( $row );
				++$count;
			}
		);

		$html = $this->render_document( $columns, $body_rows, $count, $truncated );

		// Clean binary stream: drop buffered output/notices before emitting the PDF.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		$options = new \Dompdf\Options();
		$options->set( 'isRemoteEnabled', false );        // Never fetch remote assets from entry content.
		$options->set( 'isHtml5ParserEnabled', true );
		$options->set( 'defaultFont', 'DejaVu Sans' );    // Bundled Unicode font — renders any submitted language.

		$dompdf = new \Dompdf\Dompdf( $options );
		$dompdf->loadHtml( $html, 'UTF-8' );
		$dompdf->setPaper( 'A4', 'landscape' );
		$dompdf->render();
		$dompdf->stream( 'boldform-entries-' . gmdate( 'Y-m-d' ) . '.pdf', array( 'Attachment' => true ) );
	}

	/**
	 * Assembles the full HTML document fed to Dompdf.
	 *
	 * @param array<int, string> $columns   Field-label column headers.
	 * @param string             $body_rows Pre-rendered <tr> markup for the body.
	 * @param int                $count     Number of rows rendered.
	 * @param bool               $truncated Whether the row cap was hit.
	 * @return string
	 */
	private function render_document( array $columns, $body_rows, $count, $truncated ) {
		$head_cells = '<th>' . esc_html__( 'Entry ID', 'boldform' ) . '</th>'
			. '<th>' . esc_html__( 'Form ID', 'boldform' ) . '</th>'
			. '<th>' . esc_html__( 'Date', 'boldform' ) . '</th>';

		foreach ( $columns as $label ) {
			$head_cells .= '<th>' . esc_html( (string) $label ) . '</th>';
		}

		$title    = esc_html__( 'Form Entries', 'boldform' );
		$total_th = $head_cells; // header row reused if empty body.

		/* translators: %s: number of entries in the export. */
		$meta = esc_html( sprintf( _n( '%s entry', '%s entries', $count, 'boldform' ), number_format_i18n( $count ) ) );
		$meta .= ' &middot; ' . esc_html( gmdate( 'Y-m-d H:i' ) ) . ' UTC';

		$notice = '';
		if ( $truncated ) {
			$notice = '<p class="bf-note">' . esc_html(
				sprintf(
					/* translators: %s: maximum number of rows. */
					__( 'Only the most recent %s entries are shown in this PDF. Use CSV or Excel export for the full data set.', 'boldform' ),
					number_format_i18n( self::MAX_ROWS )
				)
			) . '</p>';
		}

		$empty_body = '' === $body_rows
			? '<tr><td class="bf-empty" colspan="' . ( count( $columns ) + 3 ) . '">' . esc_html__( 'No entries match the current filter.', 'boldform' ) . '</td></tr>'
			: $body_rows;

		return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
			. $this->css()
			. '</style></head><body>'
			. '<h1>' . $title . '</h1>'
			. '<p class="bf-meta">' . $meta . '</p>'
			. $notice
			. '<table><thead><tr>' . $total_th . '</tr></thead><tbody>' . $empty_body . '</tbody></table>'
			. '</body></html>';
	}

	/**
	 * Renders one HTML table row from a flat value array.
	 *
	 * @param array<int, mixed> $row Flat cell values: [ id, form_id, date, ...cols ].
	 * @return string
	 */
	private function render_row( array $row ) {
		$cells = '';

		foreach ( $row as $value ) {
			$cells .= '<td>' . esc_html( is_scalar( $value ) ? (string) $value : '' ) . '</td>';
		}

		return '<tr>' . $cells . '</tr>';
	}

	/**
	 * The print stylesheet. Compact, repeats the header on every page, wraps long
	 * values so wide forms stay on the page.
	 *
	 * @return string
	 */
	private function css() {
		return 'body{font-family:"DejaVu Sans",sans-serif;color:#1e1e1e;font-size:8px;}'
			. 'h1{font-size:16px;margin:0 0 2px;}'
			. '.bf-meta{color:#666;font-size:9px;margin:0 0 8px;}'
			. '.bf-note{color:#8a6d3b;background:#fcf8e3;border:1px solid #faebcc;padding:4px 6px;font-size:9px;margin:0 0 8px;}'
			. 'table{width:100%;border-collapse:collapse;table-layout:auto;}'
			. 'th,td{border:1px solid #d0d0d0;padding:3px 4px;text-align:left;vertical-align:top;word-wrap:break-word;overflow-wrap:break-word;}'
			. 'thead th{background:#f3f4f5;font-weight:bold;}'
			. 'tbody tr:nth-child(even){background:#fafafa;}'
			. '.bf-empty{text-align:center;color:#666;padding:12px;}';
	}
}
