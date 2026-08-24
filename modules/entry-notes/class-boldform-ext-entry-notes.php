<?php
/**
 * Entry Notes module.
 *
 * Adds private, admin-only notes to any form submission so a team can track
 * follow-ups and internal context. Notes are never shown to the visitor and
 * never leave the site (excluded from CSV/JSON export and email).
 *
 * Storage: a dedicated Extended table `{prefix}boldform_entry_notes`, one row per
 * note (id, entry_id, author_id, note, created_at). The table is created by
 * BoldForm_Ext_Activator on activation / version bump — never by altering
 * Core's entries table.
 *
 * UI: a "Notes" card is injected into the Core entry-detail sidebar via the
 * `boldform_entry_detail_sidebar` action; its CSS/JS load via
 * `boldform_entry_detail_enqueue_assets`. Add/delete happen over admin-ajax,
 * each guarded by a nonce + the `manage_options` capability.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Private admin notes for form entries.
 */
class BoldForm_Ext_Entry_Notes implements BoldForm_Ext_Module_Interface {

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
	 * Returns the fully-qualified entry-notes table name.
	 *
	 * @return string
	 */
	public static function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . 'boldform_entry_notes';
	}

	/**
	 * Whether this module is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return $this->ext->is_module_enabled( 'entry_notes' );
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

		// Render the Notes card in the Core entry-detail sidebar.
		$loader->add_action( 'boldform_entry_detail_sidebar', $this, 'render_notes_panel' );

		// Enqueue the panel's CSS/JS when Core enqueues the entry-detail assets.
		$loader->add_action( 'boldform_entry_detail_enqueue_assets', $this, 'enqueue_assets' );

		// AJAX: add / delete a note (admin-only, nonce-guarded in the handlers).
		$loader->add_action( 'wp_ajax_boldform_entry_note_add', $this, 'ajax_add_note' );
		$loader->add_action( 'wp_ajax_boldform_entry_note_delete', $this, 'ajax_delete_note' );
	}

	// ── Rendering ───────────────────────────────────────────────────────────────

	/**
	 * Renders the Notes sidebar card on the entry-detail screen.
	 *
	 * Hooked to `boldform_entry_detail_sidebar`.
	 *
	 * @param object $entry The entry row object.
	 * @return void
	 */
	public function render_notes_panel( $entry ): void {
		$entry_id = isset( $entry->id ) ? (int) $entry->id : 0;

		if ( $entry_id <= 0 || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$notes = $this->get_notes( $entry_id );
		?>
		<div class="boldform-entry-notes-card" id="boldform-entry-notes" data-entry-id="<?php echo esc_attr( (string) $entry_id ); ?>">
			<h3>
				<span class="dashicons dashicons-edit"></span>
				<?php esc_html_e( 'Notes', 'boldform' ); ?>
			</h3>

			<div class="boldform-entry-notes-list" id="boldform-entry-notes-list">
				<?php if ( empty( $notes ) ) : ?>
					<p class="boldform-entry-notes-empty" id="boldform-entry-notes-empty"><?php esc_html_e( 'No notes yet.', 'boldform' ); ?></p>
				<?php else : ?>
					<?php
					foreach ( $notes as $note ) {
						echo $this->render_note_item( $note ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in render_note_item().
					}
					?>
				<?php endif; ?>
			</div>

			<div class="boldform-entry-notes-add">
				<textarea id="boldform-entry-note-input" class="boldform-entry-note-input" rows="3" placeholder="<?php esc_attr_e( 'Add a private note…', 'boldform' ); ?>"></textarea>
				<button type="button" class="button button-primary" id="boldform-entry-note-add-btn"><?php esc_html_e( 'Add Note', 'boldform' ); ?></button>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders a single note row as escaped HTML.
	 *
	 * Shared by the server-side render and the add-note AJAX response so the two
	 * can never drift. Every dynamic part is individually escaped, so the return
	 * value is safe to echo directly.
	 *
	 * @param object $note Note row (id, author_id, note, created_at).
	 * @return string
	 */
	private function render_note_item( $note ): string {
		$note_id   = isset( $note->id ) ? (int) $note->id : 0;
		$author_id = isset( $note->author_id ) ? (int) $note->author_id : 0;
		$author    = $author_id > 0 ? get_the_author_meta( 'display_name', $author_id ) : '';
		$author    = '' !== $author ? $author : __( 'Unknown', 'boldform' );
		$body      = isset( $note->note ) ? (string) $note->note : '';

		// Stored as GMT; show the site-local absolute time as a tooltip and a
		// human "x ago" as the visible label.
		$created_gmt = isset( $note->created_at ) ? (string) $note->created_at : '';
		$ts          = '' !== $created_gmt ? (int) get_gmt_from_date( $created_gmt, 'U' ) : 0;
		$abs_label   = $ts > 0 ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : '';
		$rel_label   = $ts > 0
			/* translators: %s: human-readable time difference, e.g. "5 mins". */
			? sprintf( __( '%s ago', 'boldform' ), human_time_diff( $ts, time() ) )
			: '';

		ob_start();
		?>
		<div class="boldform-entry-note" data-note-id="<?php echo esc_attr( (string) $note_id ); ?>">
			<div class="boldform-entry-note__head">
				<span class="boldform-entry-note__author"><?php echo esc_html( $author ); ?></span>
				<span class="boldform-entry-note__time" title="<?php echo esc_attr( $abs_label ); ?>"><?php echo esc_html( $rel_label ); ?></span>
				<button type="button" class="boldform-entry-note__delete" title="<?php esc_attr_e( 'Delete note', 'boldform' ); ?>" aria-label="<?php esc_attr_e( 'Delete note', 'boldform' ); ?>">
					<span class="dashicons dashicons-no-alt"></span>
				</button>
			</div>
			<div class="boldform-entry-note__body"><?php echo nl2br( esc_html( $body ) ); ?></div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	// ── Assets ──────────────────────────────────────────────────────────────────

	/**
	 * Enqueues the Notes panel CSS/JS on the entry-detail screen.
	 *
	 * Hooked to `boldform_entry_detail_enqueue_assets`.
	 *
	 * @param int $entry_id The entry being viewed.
	 * @return void
	 */
	public function enqueue_assets( $entry_id ): void {
		$css_path = BOLDFORM_EXT_PATH . 'modules/entry-notes/assets/entry-notes.css';
		$js_path  = BOLDFORM_EXT_PATH . 'modules/entry-notes/assets/entry-notes.js';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : BOLDFORM_EXT_VERSION;
		$js_ver   = file_exists( $js_path ) ? (string) filemtime( $js_path ) : BOLDFORM_EXT_VERSION;

		wp_enqueue_style(
			'boldform-ext-entry-notes',
			BOLDFORM_EXT_URL . 'modules/entry-notes/assets/entry-notes.css',
			array(),
			$css_ver
		);

		wp_enqueue_script(
			'boldform-ext-entry-notes',
			BOLDFORM_EXT_URL . 'modules/entry-notes/assets/entry-notes.js',
			array( 'jquery' ),
			$js_ver,
			true
		);

		wp_localize_script(
			'boldform-ext-entry-notes',
			'boldformExtEntryNotes',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'boldform_entry_note' ),
				'entryId' => (int) $entry_id,
				'i18n'    => array(
					'empty'        => __( 'No notes yet.', 'boldform' ),
					'confirmDel'   => __( 'Delete this note?', 'boldform' ),
					'adding'       => __( 'Adding…', 'boldform' ),
					'addNote'      => __( 'Add Note', 'boldform' ),
					'genericError' => __( 'Something went wrong. Please try again.', 'boldform' ),
				),
			)
		);
	}

	// ── AJAX ────────────────────────────────────────────────────────────────────

	/**
	 * AJAX handler: add a note to an entry.
	 *
	 * @return void
	 */
	public function ajax_add_note(): void {
		check_ajax_referer( 'boldform_entry_note', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'boldform' ) ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked above.
		$entry_id = isset( $_POST['entry_id'] ) ? absint( wp_unslash( $_POST['entry_id'] ) ) : 0;
		$raw_note = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		// phpcs:enable

		if ( $entry_id <= 0 || ! $this->entry_exists( $entry_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Entry not found.', 'boldform' ) ) );
		}

		$raw_note = trim( $raw_note );
		if ( '' === $raw_note ) {
			wp_send_json_error( array( 'message' => __( 'The note is empty.', 'boldform' ) ) );
		}

		global $wpdb;

		$now      = current_time( 'mysql', true );
		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			self::table_name(),
			array(
				'entry_id'   => $entry_id,
				'author_id'  => get_current_user_id(),
				'note'       => $raw_note,
				'created_at' => $now,
			),
			array( '%d', '%d', '%s', '%s' )
		);

		if ( ! $inserted ) {
			wp_send_json_error( array( 'message' => __( 'Could not save the note.', 'boldform' ) ) );
		}

		$note = (object) array(
			'id'         => (int) $wpdb->insert_id,
			'author_id'  => get_current_user_id(),
			'note'       => $raw_note,
			'created_at' => $now,
		);

		wp_send_json_success( array( 'html' => $this->render_note_item( $note ) ) );
	}

	/**
	 * AJAX handler: delete a note.
	 *
	 * @return void
	 */
	public function ajax_delete_note(): void {
		check_ajax_referer( 'boldform_entry_note', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'boldform' ) ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked above.
		$note_id = isset( $_POST['note_id'] ) ? absint( wp_unslash( $_POST['note_id'] ) ) : 0;
		// phpcs:enable

		if ( $note_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid note.', 'boldform' ) ) );
		}

		global $wpdb;

		$deleted = $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			self::table_name(),
			array( 'id' => $note_id ),
			array( '%d' )
		);

		if ( ! $deleted ) {
			wp_send_json_error( array( 'message' => __( 'Could not delete the note.', 'boldform' ) ) );
		}

		wp_send_json_success();
	}

	// ── Data ────────────────────────────────────────────────────────────────────

	/**
	 * Returns all notes for an entry, newest first.
	 *
	 * @param int $entry_id Entry ID.
	 * @return array<int, object> Note rows.
	 */
	private function get_notes( $entry_id ): array {
		global $wpdb;

		$table = esc_sql( self::table_name() );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT id, author_id, note, created_at FROM `{$table}` WHERE entry_id = %d ORDER BY created_at DESC, id DESC", $entry_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Whether an entry with the given ID exists in Core's entries table.
	 *
	 * @param int $entry_id Entry ID.
	 * @return bool
	 */
	private function entry_exists( $entry_id ): bool {
		global $wpdb;

		$entries_table = esc_sql( boldform()->get_entries_table_name() );

		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT id FROM `{$entries_table}` WHERE id = %d", $entry_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return ! empty( $found );
	}
}
