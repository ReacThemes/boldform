<?php
/**
 * Entry Import module.
 *
 * Adds an "Import Entries" card to the Settings → Tools → Entries tab, beside
 * Core's "Export Entries" card, so the tab mirrors the Forms tab's export +
 * import pair. An administrator uploads a BoldForm entries JSON export
 * (produced by that same tab's export), chooses which existing form the
 * entries should be attached to, and imports them — the cross-site migration
 * case Core's forms-bundle importer does not cover (Core attaches entries only
 * to forms imported in the same file, so an entries-only file would orphan
 * every row against a source form id that does not exist on this site).
 *
 * Safety: the import reuses the exact sanitization Core applies on its own
 * import path — every stored value is decoded and re-sanitized by type, the
 * status is validated against the known enum, and the created_at datetime is
 * validated before it reaches a NOT NULL column. Values are stored as-is
 * (keyed by their original field id); each value already carries its own
 * label + type, so the entry-detail view renders correctly even when the
 * target form's field ids differ. Imported rows never fire
 * `boldform_entry_created`, so importing historical entries never triggers
 * notification emails or integrations — matching Core's importer.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Entries-only importer card on the Tools → Entries tab.
 */
class BoldForm_Ext_Entry_Import implements BoldForm_Ext_Module_Interface {

	/**
	 * Entry statuses that may be stored on an imported row.
	 *
	 * @var string[]
	 */
	private const ALLOWED_STATUSES = array( 'unread', 'read', 'spam', 'starred' );

	/**
	 * Maximum accepted upload size, in bytes. An export of entries is far
	 * smaller; the cap simply bounds the parse.
	 *
	 * @var int
	 */
	private const MAX_UPLOAD_BYTES = 5242880; // 5 MB.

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
	 * Whether this module is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return $this->ext->is_module_enabled( 'entry_import' );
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

		$loader->add_action( 'boldform_tools_entries_after', $this, 'render_import_card' );
		$loader->add_action( 'admin_init', $this, 'handle_import_post' );
	}

	/**
	 * Renders the "Import Entries" card into the Tools → Entries tab.
	 *
	 * @param array<int, array<string, mixed>> $forms Non-trashed forms as { id, title }, from Core.
	 * @return void
	 */
	public function render_import_card( $forms ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$forms = is_array( $forms ) ? $forms : array();
		$this->render_result_notice();
		?>
		<div class="boldform-card boldform-card--spaced">
			<h3><?php esc_html_e( 'Import Entries', 'boldform' ); ?></h3>
			<p class="boldform-tab-description">
				<?php esc_html_e( 'Upload a BoldForm entries export (.json) and choose which form to attach the entries to.', 'boldform' ); ?>
			</p>

			<?php if ( empty( $forms ) ) : ?>
				<p class="boldform-tab-description">
					<?php esc_html_e( 'Create a form first — entries need a form to be imported into.', 'boldform' ); ?>
				</p>
			<?php else : ?>
				<form method="post" enctype="multipart/form-data">
					<?php wp_nonce_field( 'boldform_entry_import', 'boldform_entry_import_nonce' ); ?>

					<div class="boldform-field-row">
						<div class="boldform-field-label"><label for="boldform-entry-import-file"><?php esc_html_e( 'JSON File', 'boldform' ); ?></label></div>
						<div class="boldform-field-control">
							<input type="file" id="boldform-entry-import-file" name="boldform_entry_import_file" accept=".json" required>
						</div>
					</div>

					<div class="boldform-field-row">
						<div class="boldform-field-label"><label for="boldform-entry-import-form"><?php esc_html_e( 'Import into form', 'boldform' ); ?></label></div>
						<div class="boldform-field-control">
							<select id="boldform-entry-import-form" name="boldform_entry_import_form_id" required style="max-width:100%;">
								<option value=""><?php esc_html_e( '-- Select --', 'boldform' ); ?></option>
								<?php foreach ( $forms as $form ) : ?>
									<?php
									$fid    = isset( $form['id'] ) ? (int) $form['id'] : 0;
									$ftitle = isset( $form['title'] ) ? trim( (string) $form['title'] ) : '';
									if ( ! $fid ) {
										continue;
									}
									?>
									<option value="<?php echo esc_attr( (string) $fid ); ?>">
										<?php
										/* translators: %d: form ID number */
										echo esc_html( '' !== $ftitle ? $ftitle : sprintf( __( 'Form #%d', 'boldform' ), $fid ) );
										?>
									</option>
								<?php endforeach; ?>
							</select>
						</div>
					</div>

					<div class="boldform-field-row">
						<div class="boldform-field-label"><?php esc_html_e( 'Duplicates', 'boldform' ); ?></div>
						<div class="boldform-field-control">
							<label>
								<input type="checkbox" name="boldform_entry_import_dedupe" value="1" checked>
								<?php esc_html_e( 'Skip entries that already exist (match by submission key)', 'boldform' ); ?>
							</label>
						</div>
					</div>

					<div class="boldform-submit-area">
						<button type="submit" name="boldform_entry_import" class="button button-primary"><?php esc_html_e( 'Upload & Import', 'boldform' ); ?></button>
					</div>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Handles the Import Entries form submission.
	 *
	 * Validates the upload and the chosen target form, imports the entries, and
	 * redirects back to the Tools → Entries tab with a one-time result notice.
	 *
	 * @return void
	 */
	public function handle_import_post() {
		if ( ! isset( $_POST['boldform_entry_import'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! isset( $_POST['boldform_entry_import_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['boldform_entry_import_nonce'] ) ), 'boldform_entry_import' ) ) {
			return;
		}

		$form_id = isset( $_POST['boldform_entry_import_form_id'] ) ? absint( wp_unslash( $_POST['boldform_entry_import_form_id'] ) ) : 0;
		$dedupe  = ! empty( $_POST['boldform_entry_import_dedupe'] );

		if ( ! $form_id || ! $this->form_exists( $form_id ) ) {
			$this->redirect_back( array( 'boldform_entries_import_error' => 'form' ) );
		}

		$entries = $this->read_entries_from_upload();

		if ( is_wp_error( $entries ) ) {
			$this->redirect_back( array( 'boldform_entries_import_error' => $entries->get_error_code() ) );
		}

		$result = $this->import_entries( $entries, $form_id, $dedupe );

		$this->redirect_back(
			array(
				'boldform_entries_imported' => (int) $result['imported'],
				'boldform_entries_skipped'  => (int) $result['skipped'],
				'boldform_entries_failed'   => (int) $result['failed'],
			)
		);
	}

	/**
	 * Renders the result notice inline at the top of the card, from the query
	 * args set on the post-import redirect. Rendering here (rather than via
	 * admin_notices) guarantees it shows, since the card always renders on this
	 * tab — mirroring how Core surfaces its own Tools import result.
	 *
	 * @return void
	 */
	private function render_result_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display of a redirect result, no state change.
		if ( isset( $_GET['boldform_entries_import_error'] ) ) {
			$code     = sanitize_key( wp_unslash( $_GET['boldform_entries_import_error'] ) );
			$messages = array(
				'form'          => __( 'Please choose a valid form to import into.', 'boldform' ),
				'no_file'       => __( 'No import file was received.', 'boldform' ),
				'upload_failed' => __( 'Unable to read the import file.', 'boldform' ),
				'bad_size'      => __( 'The import file is empty or too large.', 'boldform' ),
				'empty'         => __( 'Unable to read the import file.', 'boldform' ),
				'invalid'       => __( 'This is not a valid BoldForm entries export file.', 'boldform' ),
				'no_entries'    => __( 'This file contains no entries to import.', 'boldform' ),
			);
			$message  = isset( $messages[ $code ] ) ? $messages[ $code ] : __( 'The import could not be completed.', 'boldform' );
			// Core ships only a success card variant; style the error banner inline
			// so the module needs no CSS enqueue on Core's Tools page.
			printf(
				'<div class="boldform-card" style="background:#fef2f2;border-color:#f5c2c7;margin-top:20px;"><p style="margin:0;color:#9a3412;">%s</p></div>',
				esc_html( $message )
			);
			return;
		}

		if ( isset( $_GET['boldform_entries_imported'] ) ) {
			$imported = absint( wp_unslash( $_GET['boldform_entries_imported'] ) );
			$skipped  = isset( $_GET['boldform_entries_skipped'] ) ? absint( wp_unslash( $_GET['boldform_entries_skipped'] ) ) : 0;
			$failed   = isset( $_GET['boldform_entries_failed'] ) ? absint( wp_unslash( $_GET['boldform_entries_failed'] ) ) : 0;
			// Reuse Core's green success-card style (settings.css .boldform-card--success)
			// so this matches the "N forms imported" banner on the Forms tab.
			printf(
				'<div class="boldform-card boldform-card--success"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: imported count, 2: skipped count, 3: failed count. */
						__( 'Entry import complete — imported %1$d, skipped %2$d, failed %3$d.', 'boldform' ),
						$imported,
						$skipped,
						$failed
					)
				)
			);
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Imports a list of exported entries onto a single form.
	 *
	 * Transport-agnostic core of the import: every row is attached to
	 * $form_id, its stored values re-sanitized, its status and created_at
	 * validated, and (optionally) skipped when its submission key already
	 * exists. Never fires `boldform_entry_created`. Callers are responsible for
	 * capability/nonce checks and for validating that $form_id exists.
	 *
	 * @param array<int, mixed> $entries List of exported entry rows.
	 * @param int               $form_id Target form id (already validated by the caller).
	 * @param bool              $dedupe  Whether to skip rows whose submission key exists.
	 * @return array{imported:int,skipped:int,failed:int} Per-outcome counts.
	 */
	public function import_entries( $entries, $form_id, $dedupe ) {
		global $wpdb;

		$entries_table = boldform()->get_entries_table_name();
		$form_id       = (int) $form_id;
		$imported      = 0;
		$skipped       = 0;
		$failed        = 0;

		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				++$failed;
				continue;
			}

			$submission_key = isset( $entry['submission_key'] ) ? sanitize_text_field( (string) $entry['submission_key'] ) : '';

			if ( $dedupe && '' !== $submission_key && $this->submission_key_exists( $submission_key ) ) {
				++$skipped;
				continue;
			}

			// Give keyless rows a fresh key so every stored entry is addressable.
			if ( '' === $submission_key ) {
				$submission_key = wp_hash( uniqid( 'boldform_', true ) );
			}

			$status = isset( $entry['status'] ) ? sanitize_key( (string) $entry['status'] ) : 'unread';
			$status = in_array( $status, self::ALLOWED_STATUSES, true ) ? $status : 'unread';

			$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$entries_table,
				array(
					'form_id'         => $form_id,
					// NOT wp_unslash()'d: the value comes from a json_decode()'d uploaded
					// file, which WordPress never slashes. Unslashing here would strip the
					// legitimate \" escapes inside serialized/nested-JSON field values
					// (repeater, geolocation, matrix…) and break the whole blob's decode,
					// dropping every field in the entry.
					'entry_data_json' => $this->sanitize_entry_data_json( isset( $entry['entry_data_json'] ) ? (string) $entry['entry_data_json'] : '' ),
					'submission_key'  => $submission_key,
					'user_id'         => isset( $entry['user_id'] ) ? absint( $entry['user_id'] ) : 0,
					'user_ip'         => isset( $entry['user_ip'] ) ? sanitize_text_field( (string) $entry['user_ip'] ) : '',
					'user_agent'      => isset( $entry['user_agent'] ) ? sanitize_textarea_field( (string) $entry['user_agent'] ) : '',
					'status'          => $status,
					'created_at'      => $this->sanitize_import_datetime( isset( $entry['created_at'] ) ? (string) $entry['created_at'] : '' ),
				),
				array( '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
			);

			if ( false === $inserted ) {
				++$failed;
			} else {
				++$imported;
			}
		}

		// The unread-entries badge is cached; drop it so the new rows are counted.
		if ( $imported > 0 ) {
			delete_transient( 'boldform_unread_count' );
		}

		return array(
			'imported' => $imported,
			'skipped'  => $skipped,
			'failed'   => $failed,
		);
	}

	/**
	 * Reads, validates and returns the entries array from the uploaded file.
	 *
	 * @return array<int, mixed>|WP_Error Entries list, or an error describing why the file was rejected.
	 */
	private function read_entries_from_upload() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce is verified by handle_import_post() before this runs.
		if ( empty( $_FILES['boldform_entry_import_file']['tmp_name'] ) ) {
			return new WP_Error( 'no_file', __( 'No import file was received.', 'boldform' ) );
		}

		$upload_error = isset( $_FILES['boldform_entry_import_file']['error'] ) ? (int) $_FILES['boldform_entry_import_file']['error'] : UPLOAD_ERR_NO_FILE;
		$upload_size  = isset( $_FILES['boldform_entry_import_file']['size'] ) ? (int) $_FILES['boldform_entry_import_file']['size'] : 0;
		$tmp          = sanitize_text_field( wp_unslash( $_FILES['boldform_entry_import_file']['tmp_name'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( UPLOAD_ERR_OK !== $upload_error || ! is_uploaded_file( $tmp ) ) {
			return new WP_Error( 'upload_failed', __( 'Unable to read the import file.', 'boldform' ) );
		}

		if ( $upload_size <= 0 || $upload_size > self::MAX_UPLOAD_BYTES ) {
			return new WP_Error( 'bad_size', __( 'The import file is empty or too large.', 'boldform' ) );
		}

		$json = file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( ! $json ) {
			return new WP_Error( 'empty', __( 'Unable to read the import file.', 'boldform' ) );
		}

		$data = json_decode( $json, true );

		if ( ! is_array( $data ) || empty( $data['plugin'] ) || 'boldform' !== $data['plugin'] ) {
			return new WP_Error( 'invalid', __( 'This is not a valid BoldForm entries export file.', 'boldform' ) );
		}

		if ( empty( $data['entries'] ) || ! is_array( $data['entries'] ) ) {
			return new WP_Error( 'no_entries', __( 'This file contains no entries to import.', 'boldform' ) );
		}

		return $data['entries'];
	}

	/**
	 * Whether a non-trashed form with the given id exists.
	 *
	 * @param int $form_id Form id.
	 * @return bool
	 */
	private function form_exists( $form_id ) {
		global $wpdb;

		$forms_table = boldform()->get_forms_table_name();

		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT id FROM `{$forms_table}` WHERE id = %d AND status != 'trash'", $form_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from trusted getter; value is prepared.
		);

		return null !== $found;
	}

	/**
	 * Whether an entry with the given submission key already exists.
	 *
	 * @param string $submission_key Submission key.
	 * @return bool
	 */
	private function submission_key_exists( $submission_key ) {
		global $wpdb;

		$entries_table = boldform()->get_entries_table_name();

		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT id FROM `{$entries_table}` WHERE submission_key = %s LIMIT 1", $submission_key ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from trusted getter; value is prepared.
		);

		return null !== $found;
	}

	/**
	 * Re-sanitizes an imported entry's data JSON instead of storing it verbatim.
	 *
	 * Ported from Core's importer so the Extended path applies identical rules:
	 * decode the blob and sanitize each field's label, type and value
	 * (recursively for structured values), then re-encode.
	 *
	 * @param string $raw Raw (unslashed) entry_data_json from the import file.
	 * @return string Sanitized JSON, or '{}' when the input is not decodable.
	 */
	private function sanitize_entry_data_json( $raw ) {
		$decoded = json_decode( (string) $raw, true );

		if ( ! is_array( $decoded ) ) {
			return '{}';
		}

		$clean = array();

		foreach ( $decoded as $field_id => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$type = isset( $item['type'] ) ? sanitize_key( (string) $item['type'] ) : '';

			$entry = array(
				'label' => isset( $item['label'] ) ? sanitize_text_field( (string) $item['label'] ) : '',
				'type'  => $type,
				'value' => isset( $item['value'] ) ? $this->sanitize_entry_value( $item['value'], $type ) : '',
			);

			if ( isset( $item['path'] ) ) {
				$entry['path'] = sanitize_text_field( (string) $item['path'] );
			}

			$clean[ sanitize_key( (string) $field_id ) ] = $entry;
		}

		return wp_json_encode( $clean );
	}

	/**
	 * Recursively sanitizes a single entry value (scalar, list, or assoc map).
	 *
	 * @param mixed  $value Raw value.
	 * @param string $type  The field type, so HTML-bearing types keep safe markup.
	 * @return string|int|float|bool|array<int|string, mixed>
	 */
	private function sanitize_entry_value( $value, $type = '' ) {
		if ( is_array( $value ) ) {
			$out = array();

			foreach ( $value as $key => $sub ) {
				$out_key         = is_int( $key ) ? $key : sanitize_key( (string) $key );
				$out[ $out_key ] = $this->sanitize_entry_value( $sub, $type );
			}

			return $out;
		}

		// Preserve numeric and boolean scalars exactly. Casting them to string
		// (as sanitize_text_field requires) would change their JSON type and,
		// for floats, silently truncate precision — e.g. a geolocation
		// latitude 23.785967398820155 would become "23.78596739882". Numbers
		// and booleans cannot carry injection, so they are safe to keep as-is.
		if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) ) {
			return $value;
		}

		if ( ! is_scalar( $value ) ) {
			return '';
		}

		// Rich Text stores sanitized HTML; strip-all-tags would destroy it.
		// wp_kses_post keeps the same safe markup the field saved originally.
		if ( 'rich_text' === $type ) {
			return wp_kses_post( (string) $value );
		}

		return sanitize_text_field( (string) $value );
	}

	/**
	 * Validates an imported MySQL datetime, falling back to "now" when malformed.
	 *
	 * Prevents a bad value from being written into a NOT NULL datetime column
	 * (strict SQL mode would reject it and silently drop the entry).
	 *
	 * @param string $value Raw datetime string.
	 * @return string Valid 'Y-m-d H:i:s' datetime.
	 */
	private function sanitize_import_datetime( $value ) {
		$value = sanitize_text_field( (string) $value );
		$dt    = '' !== $value ? DateTime::createFromFormat( 'Y-m-d H:i:s', $value ) : false;

		if ( $dt instanceof DateTime && $dt->format( 'Y-m-d H:i:s' ) === $value ) {
			return $value;
		}

		return current_time( 'mysql', true );
	}

	/**
	 * Redirects back to the Tools → Entries tab with the given result args and stops.
	 *
	 * @param array<string, int|string> $args Query args describing the result, read back
	 *        by {@see render_result_notice()} to show the inline notice.
	 * @return void
	 */
	private function redirect_back( $args = array() ) {
		$url = add_query_arg(
			array(
				'page'      => 'boldform-settings',
				'tab'       => 'tools',
				'tools_tab' => 'entries',
			),
			admin_url( 'admin.php' )
		);

		if ( ! empty( $args ) ) {
			$url = add_query_arg( $args, $url );
		}

		wp_safe_redirect( $url );
		exit;
	}
}
