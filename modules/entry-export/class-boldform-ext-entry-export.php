<?php
/**
 * Entry Export feature module — Excel (.xlsx) and PDF export of form entries.
 *
 * BoldForm ships CSV export of entries. This Extended module adds two more
 * formats — a native Excel workbook (via the bundled OpenSpout streaming writer)
 * and a print-ready PDF table (via the bundled Dompdf engine) — surfaced right
 * beside Core's "Export CSV" controls on the Entries screen.
 *
 * The module never re-implements Core's entry-fetching or value-formatting: it
 * drives Core's own {@see BoldForm_Admin::stream_entries_export()} so every
 * format shares the exact same query, column set and formatted values. It adds
 * no database table, no cron and no front-end code — it is admin-only, and only
 * runs its export when an authenticated, nonce-checked export request arrives.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Excel + PDF entry export.
 */
class BoldForm_Ext_Entry_Export implements BoldForm_Ext_Module_Interface {

	/**
	 * Feature-toggle key (Settings → Features) and module identifier.
	 */
	const MODULE_KEY = 'entry_export';

	/**
	 * Nonce action shared by every Excel/PDF export request (header links + bulk POST).
	 */
	const NONCE_ACTION = 'boldform_ext_entry_export';

	/**
	 * Request parameter that names the export format ('xlsx' | 'pdf').
	 */
	const REQUEST_KEY = 'boldform_export_entries';

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * Constructor.
	 *
	 * @param BoldForm_Ext $ext Extended plugin instance.
	 */
	public function __construct( $ext ) {
		$this->ext = $ext;
	}

	/**
	 * Whether the Entry Export module is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return $this->ext->is_module_enabled( self::MODULE_KEY );
	}

	/**
	 * Registers all module hooks.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ) {
		if ( ! $this->is_enabled() ) {
			return;
		}

		// Handle an Entries-screen export request early, before any admin output, so the
		// file can be streamed cleanly. Same lifecycle Core uses for its CSV export.
		$loader->add_action( 'admin_init', $this, 'maybe_export' );

		// Handle the Settings → Tools → Entries export in the chosen format. Runs at
		// priority 5 — before Core's own JSON export handler (default 10) — so a chosen
		// CSV/Excel/PDF format wins; the JSON option falls through to Core untouched.
		$loader->add_action( 'admin_init', $this, 'maybe_tools_export', 5 );

		// Render the Excel/PDF buttons beside Core's CSV controls (seams added in Core 1.1.2).
		$loader->add_action( 'boldform_entries_export_actions', $this, 'render_header_buttons', 10, 1 );
		$loader->add_action( 'boldform_entries_bulk_export_actions', $this, 'render_bulk_buttons' );

		// Add the CSV/Excel/PDF format selector (and matching copy) to the Tools panel.
		$loader->add_filter( 'boldform_tools_entries_export_description', $this, 'tools_export_description' );
		$loader->add_action( 'boldform_tools_entries_export_fields', $this, 'render_tools_format_field' );

		// Core's own free export teasers need no unhooking here: they self-suppress via
		// the boldform_show_upgrade_cta filter, which this add-on turns off globally
		// (see the main plugin file). These real controls render on the same actions;
		// the teaser callbacks bail on that filter, so only these show.

		// The bulk buttons need a little JS to collect the checked rows and POST them.
		$loader->add_action( 'admin_enqueue_scripts', $this, 'enqueue_assets', 20, 1 );
	}

	// ── Export dispatch ─────────────────────────────────────────────────────────

	/**
	 * Streams an Excel or PDF export when a valid export request is present.
	 *
	 * Fires on admin_init. Bails silently unless our request key names a supported
	 * format, then enforces the capability + nonce before producing any output.
	 * Delegates all data assembly to Core's shared exporter so the Excel/PDF output
	 * always matches what CSV would produce for the same filters.
	 *
	 * @return void
	 */
	public function maybe_export() {
		if ( empty( $_REQUEST[ self::REQUEST_KEY ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- format is validated then the nonce is checked below before any action.
			return;
		}

		$format = sanitize_key( wp_unslash( $_REQUEST[ self::REQUEST_KEY ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( 'xlsx' !== $format && 'pdf' !== $format ) {
			return;
		}

		// Only entry-managing admins may export, and only with a valid nonce.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		check_admin_referer( self::NONCE_ACTION );

		$core_admin = $this->get_core_admin();

		// Defend against a Core older than 1.1.2 that lacks the shared exporter seam:
		// fail with a clear message instead of a fatal.
		if ( ! $core_admin || ! method_exists( $core_admin, 'stream_entries_export' ) || ! method_exists( $core_admin, 'get_entries_export_filters' ) ) {
			wp_die(
				esc_html__( 'Excel and PDF export require a newer version of BoldForm. Please update the free BoldForm plugin.', 'boldform' ),
				esc_html__( 'Export unavailable', 'boldform' ),
				array( 'response' => 500 )
			);
		}

		if ( ! $this->load_libraries() ) {
			wp_die(
				esc_html__( 'The export libraries bundled with BoldForm could not be loaded. Please reinstall the plugin.', 'boldform' ),
				esc_html__( 'Export unavailable', 'boldform' ),
				array( 'response' => 500 )
			);
		}

		// The nonce is verified above; the filter set mirrors Core's own CSV export
		// (selected ids take precedence, else the screen's form/status/date filters).
		$filters = $core_admin->get_entries_export_filters();

		if ( 'xlsx' === $format ) {
			require_once __DIR__ . '/class-boldform-ext-entry-export-xlsx.php';
			$exporter = new BoldForm_Ext_Entry_Export_Xlsx();
		} else {
			require_once __DIR__ . '/class-boldform-ext-entry-export-pdf.php';
			$exporter = new BoldForm_Ext_Entry_Export_Pdf();
		}

		$exporter->stream( $core_admin, $filters );
		exit;
	}

	// ── Admin UI ────────────────────────────────────────────────────────────────

	/**
	 * Renders the header "Export Excel" / "Export PDF" links, scoped to the current
	 * screen filters exactly like Core's "Export CSV" link.
	 *
	 * @param array<string, mixed> $filter_context Screen filters passed by the Core seam.
	 * @return void
	 */
	public function render_header_buttons( $filter_context ) {
		$filter_context = is_array( $filter_context ) ? $filter_context : array();
		$status         = isset( $filter_context['status'] ) ? (string) $filter_context['status'] : '';

		// Mirror Core's CSV link: carry the same filter args so the export matches the view.
		$args = array_filter(
			array(
				'form_id'    => isset( $filter_context['form_id'] ) ? absint( $filter_context['form_id'] ) : 0,
				'status'     => ( '' !== $status && 'all' !== $status ) ? $status : '',
				'date_range' => isset( $filter_context['date_range'] ) ? (string) $filter_context['date_range'] : '',
				'date_from'  => isset( $filter_context['date_from'] ) ? (string) $filter_context['date_from'] : '',
				'date_to'    => isset( $filter_context['date_to'] ) ? (string) $filter_context['date_to'] : '',
			)
		);

		foreach ( $this->formats() as $format => $meta ) {
			$url = wp_nonce_url(
				add_query_arg(
					array_merge( $args, array( self::REQUEST_KEY => $format ) ),
					admin_url( 'admin.php?page=boldform-entries' )
				),
				self::NONCE_ACTION
			);
			printf(
				'<a href="%1$s" class="boldform-btn-add"><span class="dashicons %2$s"></span>%3$s</a>',
				esc_url( $url ),
				esc_attr( $meta['icon'] ),
				esc_html( $meta['label'] )
			);
		}
	}

	/**
	 * Renders the bulk-bar "Export Selected" Excel/PDF buttons. They start hidden and
	 * are revealed by our script the moment a row is selected (see enqueue_assets()).
	 *
	 * @return void
	 */
	public function render_bulk_buttons() {
		// Render as items inside Core's "Export Selected" dropdown. Visibility is owned by
		// that dropdown (shown only while rows are selected), so no `hidden` attribute or
		// show/hide script is needed here — this module only wires the click-to-export.
		foreach ( $this->formats() as $format => $meta ) {
			printf(
				'<button type="button" class="boldform-dropdown__item boldform-ext-entry-export-bulk" data-boldform-export-format="%1$s"><span class="dashicons %2$s"></span>%3$s</button>',
				esc_attr( $format ),
				esc_attr( $meta['icon'] ),
				esc_html( $meta['label'] )
			);
		}
	}

	// ── Settings → Tools → Entries panel ─────────────────────────────────────────

	/**
	 * Replaces the Tools → Entries panel description to reflect the added formats.
	 *
	 * @param string $description Default (Core) description.
	 * @return string
	 */
	public function tools_export_description( $description ) {
		return __( 'Download form submission entries in your chosen format — JSON, CSV, Excel, or PDF.', 'boldform' );
	}

	/**
	 * Renders the "Export format" selector at the top of the Tools → Entries form.
	 *
	 * JSON is the default and is handled by Core (this module only takes over when a
	 * CSV/Excel/PDF format is chosen), so the panel keeps its original behaviour when
	 * left untouched.
	 *
	 * @return void
	 */
	public function render_tools_format_field() {
		$formats = array(
			'json' => __( 'JSON', 'boldform' ),
			'csv'  => __( 'CSV (spreadsheet)', 'boldform' ),
			'xlsx' => __( 'Excel (.xlsx)', 'boldform' ),
			'pdf'  => __( 'PDF', 'boldform' ),
		);
		?>
		<div class="boldform-field-row">
			<div class="boldform-field-label"><label for="boldform-export-format"><?php esc_html_e( 'Export format', 'boldform' ); ?></label></div>
			<div class="boldform-field-control">
				<select id="boldform-export-format" name="boldform_export_format" style="max-width:100%;">
					<?php foreach ( $formats as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
		</div>
		<?php
	}

	/**
	 * Streams the Tools → Entries export in the chosen CSV/Excel/PDF format.
	 *
	 * Fires on admin_init at priority 5, before Core's JSON export handler. Bails
	 * (letting Core handle JSON) unless this is the Tools export form submit AND a
	 * spreadsheet/PDF format was chosen, then enforces the same capability + nonce
	 * Core requires before producing output. Scope mirrors the panel: all forms, or
	 * a single selected form.
	 *
	 * @return void
	 */
	public function maybe_tools_export() {
		// Only the Tools → Entries "Download Export File" submit, and only when our
		// format selector asked for a non-JSON format. Anything else falls through to
		// Core's JSON exporter (priority 10).
		if ( empty( $_POST['boldform_export'] ) || empty( $_POST['boldform_export_format'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- format is validated then the nonce is checked below before any action.
			return;
		}

		$format = sanitize_key( wp_unslash( $_POST['boldform_export_format'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( 'csv' !== $format && 'xlsx' !== $format && 'pdf' !== $format ) {
			return; // JSON (or anything unknown) → let Core's handler run.
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Reuse the Tools form's own nonce (same form Core renders).
		check_admin_referer( 'boldform_export', 'boldform_export_nonce' );

		$core_admin = $this->get_core_admin();

		if ( ! $core_admin || ! method_exists( $core_admin, 'stream_entries_export' ) ) {
			return; // Core too old for the shared exporter — let its JSON path handle it.
		}

		// Scope: "single" + a chosen form → that form only; otherwise all entries.
		$scope   = isset( $_POST['boldform_entries_scope'] ) ? sanitize_key( wp_unslash( $_POST['boldform_entries_scope'] ) ) : 'all';
		$form_id = isset( $_POST['boldform_export_form_id'] ) ? absint( wp_unslash( $_POST['boldform_export_form_id'] ) ) : 0;
		$filters = ( 'single' === $scope && $form_id > 0 ) ? array( 'form_id' => $form_id ) : array();

		if ( ( 'xlsx' === $format || 'pdf' === $format ) && ! $this->load_libraries() ) {
			wp_die(
				esc_html__( 'The export libraries bundled with BoldForm could not be loaded. Please reinstall the plugin.', 'boldform' ),
				esc_html__( 'Export unavailable', 'boldform' ),
				array( 'response' => 500 )
			);
		}

		if ( 'csv' === $format ) {
			require_once __DIR__ . '/class-boldform-ext-entry-export-csv.php';
			$exporter = new BoldForm_Ext_Entry_Export_Csv();
		} elseif ( 'xlsx' === $format ) {
			require_once __DIR__ . '/class-boldform-ext-entry-export-xlsx.php';
			$exporter = new BoldForm_Ext_Entry_Export_Xlsx();
		} else {
			require_once __DIR__ . '/class-boldform-ext-entry-export-pdf.php';
			$exporter = new BoldForm_Ext_Entry_Export_Pdf();
		}

		$exporter->stream( $core_admin, $filters );
		exit;
	}

	// ── Assets ───────────────────────────────────────────────────────────────────

	/**
	 * Enqueues the bulk-export helper script on the Entries screen only.
	 *
	 * The script is self-contained: it reads the checked entry ids (Core's
	 * `.boldform-entry-checkbox`), toggles our bulk buttons in step with the
	 * selection, and POSTs the ids to our nonce-protected export endpoint. It never
	 * touches Core's own CSV bulk handler.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		// The Entries screen is a Core submenu page: `boldform_page_boldform-entries`.
		// Match on the page slug so we do not depend on the exact hook prefix.
		if ( false === strpos( (string) $hook_suffix, 'boldform-entries' ) ) {
			return;
		}

		$handle = 'boldform-ext-entry-export';
		$src    = BOLDFORM_EXT_URL . 'modules/entry-export/assets/entry-export.js';
		$path   = BOLDFORM_EXT_PATH . 'modules/entry-export/assets/entry-export.js';
		$ver    = is_readable( $path ) ? (string) filemtime( $path ) : BOLDFORM_EXT_VERSION;

		wp_enqueue_script( $handle, $src, array( 'jquery' ), $ver, true );
		wp_localize_script(
			$handle,
			'boldformExtEntryExport',
			array(
				'url'   => admin_url( 'admin.php?page=boldform-entries' ),
				'nonce' => wp_create_nonce( self::NONCE_ACTION ),
				'key'   => self::REQUEST_KEY,
			)
		);
	}

	// ── Internals ────────────────────────────────────────────────────────────────

	/**
	 * The supported export formats and their button presentation.
	 *
	 * @return array<string, array{label: string, icon: string}>
	 */
	private function formats() {
		return array(
			'xlsx' => array(
				'label' => __( 'Export Excel', 'boldform' ),
				'icon'  => 'dashicons-media-spreadsheet',
			),
			'pdf'  => array(
				'label' => __( 'Export PDF', 'boldform' ),
				'icon'  => 'dashicons-media-document',
			),
		);
	}

	/**
	 * Returns Core's admin controller (which owns the shared exporter), or null.
	 *
	 * @return BoldForm_Admin|null
	 */
	private function get_core_admin() {
		$core = $this->ext->get_core();

		if ( $core && method_exists( $core, 'get_admin' ) ) {
			return $core->get_admin();
		}

		return null;
	}

	/**
	 * Loads the bundled OpenSpout + Dompdf libraries, guarding against a double
	 * declaration if another plugin already ships them.
	 *
	 * We only require our own Composer autoloader when the two entry-point classes
	 * are not already present. Because Composer autoloading is lazy, this cannot
	 * redeclare a class another plugin has loaded — whichever autoloader is asked
	 * first defines it, and our class_exists guard skips loading entirely when the
	 * classes already exist.
	 *
	 * @return bool True when both libraries are available.
	 */
	private function load_libraries() {
		if ( class_exists( '\OpenSpout\Writer\Common\Creator\WriterEntityFactory' ) && class_exists( '\Dompdf\Dompdf' ) ) {
			return true;
		}

		$autoload = BOLDFORM_EXT_PATH . 'vendor/autoload.php';

		if ( is_readable( $autoload ) ) {
			require_once $autoload;
		}

		return class_exists( '\OpenSpout\Writer\Common\Creator\WriterEntityFactory' ) && class_exists( '\Dompdf\Dompdf' );
	}
}
