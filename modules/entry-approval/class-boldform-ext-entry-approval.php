<?php
/**
 * Entry Approval Workflow module for BoldForm.
 *
 * When approval is enabled for a form, a new submission is stored but held back:
 * the notification emails and the `boldform_entry_created` side effects
 * (webhooks, CRM integrations, Zapier) are DEFERRED until an administrator
 * approves the entry from the entry-detail screen. Rejecting an entry keeps it
 * on record but never fires those side effects.
 *
 * This reuses the exact deferral seam the payments module already relies on:
 *   - `boldform_defer_post_save_actions` returns true → Core saves the entry but
 *     skips `boldform_entry_created` + notifications.
 *   - on approval we re-fire `boldform_entry_created` and dispatch the emails via
 *     BoldForm::get_email_handler(), i.e. the precise work Core skipped.
 *
 * Storage (additive — no Core change): a nullable `approval_status` column on
 * `{prefix}boldform_entries`, added by BoldForm_Ext_Activator with the same
 * existence-checked ALTER used for `payment_status`. Values:
 *   - NULL       : approval not applicable (form has approval off).
 *   - 'pending'  : awaiting review — side effects held.
 *   - 'approved' : reviewed + released — side effects fired once.
 *   - 'rejected' : reviewed + declined — side effects never fired.
 *
 * Per-form setting (stored in settings_json via `boldform_form_settings_extra`):
 *   - approval_enabled : bool — require approval before notifications.
 *
 * Builder integration mirrors Form Locking / Scheduling: an "Approval" tab is
 * injected into the form-settings panel via the `boldform:form_settings_rendered`
 * / `boldform:before_save` JS events.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Holds submissions for admin approval before releasing their side effects.
 */
class BoldForm_Ext_Entry_Approval implements BoldForm_Ext_Module_Interface {

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * Whether the current submission is being held for approval.
	 *
	 * Set while the `boldform_defer_post_save_actions` filter runs so the later
	 * `boldform_submission_result` filter can stamp the saved row 'pending'
	 * without re-reading the form settings.
	 *
	 * @var bool
	 */
	private $held = false;

	/**
	 * Constructor.
	 *
	 * @param BoldForm_Ext $ext Extended instance.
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
		return $this->ext->is_module_enabled( 'entry_approval' );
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

		// Builder "Approval" tab.
		$loader->add_action( 'admin_enqueue_scripts', $this, 'enqueue_builder_assets', 20 );

		// Entries-list visibility (Core 1.1.4 seams): select the column, filter by
		// it, render a filter strip with counts, and badge each row.
		$loader->add_filter( 'boldform_entries_list_columns', $this, 'add_list_column' );
		$loader->add_filter( 'boldform_entries_where_clauses', $this, 'filter_where', 10, 2 );
		$loader->add_action( 'boldform_entries_filter_controls', $this, 'render_filter_dropdown' );
		$loader->add_filter( 'boldform_entry_status_badge_after', $this, 'render_row_badge', 10, 2 );
		$loader->add_action( 'admin_enqueue_scripts', $this, 'enqueue_list_assets', 20 );

		// Bulk approve / reject from the entries list (Core 1.1.4 bulk seams).
		$loader->add_action( 'boldform_entries_bulk_actions', $this, 'render_bulk_options' );
		$loader->add_action( 'boldform_bulk_entry_action', $this, 'handle_bulk_action', 10, 2 );
		$loader->add_action( 'admin_notices', $this, 'bulk_result_notice' );
	}

	/**
	 * Registers the settings this module owns, regardless of license or toggle.
	 *
	 * Core rebuilds a form's settings blob as array_merge( $core, $extra ) on every
	 * save, so gating this filter would delete approval_enabled on the next save of
	 * any form — silently turning a moderated form into an unmoderated one.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader instance.
	 * @return void
	 */
	public function register_persistent_hooks( BoldForm_Ext_Loader $loader ) {
		// Persist / expose the approval setting (save + builder-read share this filter).
		$loader->add_filter( 'boldform_form_settings_extra', $this, 'persist_settings', 10, 2 );
	}

	/**
	 * Registers the hold-for-review queue, on the module toggle alone.
	 *
	 * Deliberately NOT gated by the license. Approval is a restriction: gating it
	 * would publish and email every submission the admin asked to hold, immediately
	 * and with no notice. The Approve / Reject controls come along for the ride —
	 * holding entries the admin then has no way to release would be worse than not
	 * holding them at all.
	 *
	 * The builder tab, entries-list column and bulk actions stay in register_hooks():
	 * they are convenience, and nothing is stranded without them.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader instance.
	 * @return void
	 */
	public function register_protective_hooks( BoldForm_Ext_Loader $loader ) {
		// Decide whether to hold this submission's post-save side effects.
		$loader->add_filter( 'boldform_defer_post_save_actions', $this, 'maybe_defer', 10, 4 );

		// After the entry is saved, stamp it 'pending' when we deferred it.
		$loader->add_filter( 'boldform_submission_result', $this, 'stamp_pending', 20, 5 );

		// Entry-detail sidebar: status badge + Approve / Reject controls.
		$loader->add_action( 'boldform_entry_detail_sidebar', $this, 'render_panel' );
		$loader->add_action( 'boldform_entry_detail_enqueue_assets', $this, 'enqueue_assets' );

		// AJAX: approve / reject (admin-only, nonce-guarded in the handlers).
		$loader->add_action( 'wp_ajax_boldform_entry_approve', $this, 'ajax_approve' );
		$loader->add_action( 'wp_ajax_boldform_entry_reject', $this, 'ajax_reject' );
	}

	// =========================================================================
	// Settings persistence
	// =========================================================================

	/**
	 * Merges the approval flag into the settings on save, and exposes it to the
	 * builder on read. Read and save both carry `approval_enabled`, so a single
	 * boolean copy serves both contexts.
	 *
	 * @param array<string, mixed> $extra Existing extra keys.
	 * @param array<string, mixed> $data  Save payload (builder) or stored settings (read).
	 * @return array<string, mixed>
	 */
	public function persist_settings( $extra, $data ) {
		$data = is_array( $data ) ? $data : array();

		$extra['approval_enabled'] = ! empty( $data['approval_enabled'] );

		return $extra;
	}

	/**
	 * Whether approval is enabled for a given form.
	 *
	 * Re-reads settings_json directly (like the payments/locking gates) because
	 * Core's resolved-settings whitelist does not carry the approval key.
	 *
	 * @param int $form_id Form ID.
	 * @return bool
	 */
	private function is_approval_enabled( $form_id ) {
		global $wpdb;

		$forms_table = esc_sql( boldform()->get_forms_table_name() );

		$settings_json = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT settings_json FROM `{$forms_table}` WHERE id = %d", (int) $form_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		if ( empty( $settings_json ) ) {
			return false;
		}

		$settings = json_decode( (string) $settings_json, true );

		return is_array( $settings ) && ! empty( $settings['approval_enabled'] );
	}

	// =========================================================================
	// Submission-time hold
	// =========================================================================

	/**
	 * Defers the post-save side effects when the form requires approval.
	 *
	 * Composes with any prior deferral (e.g. payments): if something already
	 * deferred, keep it deferred; otherwise defer when approval is on and the
	 * entry was actually saved.
	 *
	 * @param bool                 $defer    Current defer flag.
	 * @param int                  $form_id  Form ID.
	 * @param int                  $entry_id Saved entry ID (0 if not saved).
	 * @param array<string, mixed> $settings Form settings.
	 * @return bool
	 */
	public function maybe_defer( $defer, $form_id, $entry_id, $settings ) {
		$this->held = false;

		if ( $defer ) {
			// Already deferred by another feature (e.g. payments) — do not also
			// claim this entry as approval-held; that owner will finalize it.
			return $defer;
		}

		if ( (int) $entry_id <= 0 ) {
			return $defer;
		}

		if ( ! $this->is_approval_enabled( (int) $form_id ) ) {
			return $defer;
		}

		$this->held = true;

		return true;
	}

	/**
	 * Stamps the just-saved entry 'pending' when this module held it.
	 *
	 * Runs on `boldform_submission_result`, which carries the entry ID and fires
	 * after the deferral decision. Only stamps a genuinely-saved, held entry.
	 *
	 * @param array<string, mixed> $result     Submission result.
	 * @param int                  $form_id    Form ID.
	 * @param array<string, mixed> $entry_data Entry data.
	 * @param array<string, mixed> $settings   Form settings.
	 * @param int                  $entry_id   Saved entry ID (0 if deferred/none).
	 * @return array<string, mixed>
	 */
	public function stamp_pending( $result, $form_id, $entry_data, $settings, $entry_id ) {
		if ( $this->held && (int) $entry_id > 0 && ! empty( $result['success'] ) ) {
			$this->set_status( (int) $entry_id, 'pending' );
		}

		$this->held = false;

		return $result;
	}

	// =========================================================================
	// Admin — entry-detail panel
	// =========================================================================

	/**
	 * Renders the Approval card in the entry-detail sidebar.
	 *
	 * Hooked to `boldform_entry_detail_sidebar`.
	 *
	 * @param object $entry The entry row object (SELECT *, so carries approval_status).
	 * @return void
	 */
	public function render_panel( $entry ): void {
		$entry_id = isset( $entry->id ) ? (int) $entry->id : 0;

		if ( $entry_id <= 0 || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Only forms with approval enabled get the card; an entry stamped with any
		// approval_status also qualifies (so historical entries stay reviewable
		// even if the setting is later turned off).
		$status    = isset( $entry->approval_status ) ? (string) $entry->approval_status : '';
		$form_id   = isset( $entry->form_id ) ? (int) $entry->form_id : 0;
		$is_pended = in_array( $status, array( 'pending', 'approved', 'rejected' ), true );

		if ( ! $is_pended && ! ( $form_id > 0 && $this->is_approval_enabled( $form_id ) ) ) {
			return;
		}

		$meta     = $this->status_meta( '' !== $status ? $status : 'pending' );
		$notified = isset( $entry->approval_notified ) && 1 === (int) $entry->approval_notified;

		// Approval is a reversible toggle (like publishing/unpublishing a post):
		// show the button for the state the entry is NOT currently in. Notifications
		// are guaranteed send-once by the approval_notified latch, so toggling never
		// re-sends. The card always has at least one available action.
		$is_approved = ( 'approved' === $status );
		$is_rejected = ( 'rejected' === $status );
		?>
		<div class="boldform-entry-approval-card" id="boldform-entry-approval" data-entry-id="<?php echo esc_attr( (string) $entry_id ); ?>">
			<h3>
				<span class="dashicons dashicons-yes-alt"></span>
				<?php esc_html_e( 'Approval', 'boldform' ); ?>
			</h3>

			<p class="boldform-entry-approval-status">
				<span class="boldform-approval-badge boldform-approval-badge--<?php echo esc_attr( $meta['key'] ); ?>" id="boldform-approval-badge">
					<?php echo esc_html( $meta['label'] ); ?>
				</span>
			</p>

			<p class="boldform-entry-approval-hint" id="boldform-approval-hint">
				<?php
				if ( 'approved' === $status ) {
					esc_html_e( 'Notifications and integrations were sent for this entry. You can still reject it (this does not recall what was already sent).', 'boldform' );
				} elseif ( 'rejected' === $status ) {
					if ( $notified ) {
						esc_html_e( 'This entry was declined. Its notifications had already been sent when it was approved.', 'boldform' );
					} else {
						esc_html_e( 'This entry was declined — no notifications were sent. You can still approve it to release them.', 'boldform' );
					}
				} else {
					esc_html_e( 'This entry is awaiting review. Approve it to send notifications and run integrations, or reject it to keep it on record without notifying anyone.', 'boldform' );
				}
				?>
			</p>

			<div class="boldform-entry-approval-actions" id="boldform-approval-actions">
				<button type="button" class="button button-primary" id="boldform-approval-approve"<?php echo $is_approved ? ' hidden' : ''; ?>>
					<svg class="bf-approval-ico" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"></polyline></svg>
					<span><?php esc_html_e( 'Approve', 'boldform' ); ?></span>
				</button>
				<button type="button" class="button" id="boldform-approval-reject"<?php echo $is_rejected ? ' hidden' : ''; ?>>
					<svg class="bf-approval-ico" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
					<span><?php esc_html_e( 'Reject', 'boldform' ); ?></span>
				</button>
			</div>
		</div>
		<?php
	}

	/**
	 * Returns display metadata (key, label) for an approval status.
	 *
	 * @param string $status Raw status.
	 * @return array{key:string,label:string}
	 */
	private function status_meta( $status ) {
		switch ( $status ) {
			case 'approved':
				return array(
					'key'   => 'approved',
					'label' => __( 'Approved', 'boldform' ),
				);
			case 'rejected':
				return array(
					'key'   => 'rejected',
					'label' => __( 'Rejected', 'boldform' ),
				);
			default:
				return array(
					'key'   => 'pending',
					'label' => __( 'Pending review', 'boldform' ),
				);
		}
	}

	/**
	 * Enqueues the panel CSS/JS on the entry-detail screen.
	 *
	 * Hooked to `boldform_entry_detail_enqueue_assets`.
	 *
	 * @param int $entry_id The entry being viewed.
	 * @return void
	 */
	public function enqueue_assets( $entry_id ): void {
		$css_path = BOLDFORM_EXT_PATH . 'modules/entry-approval/assets/entry-approval.css';
		$js_path  = BOLDFORM_EXT_PATH . 'modules/entry-approval/assets/entry-approval.js';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : BOLDFORM_EXT_VERSION;
		$js_ver   = file_exists( $js_path ) ? (string) filemtime( $js_path ) : BOLDFORM_EXT_VERSION;

		wp_enqueue_style(
			'boldform-ext-entry-approval',
			BOLDFORM_EXT_URL . 'modules/entry-approval/assets/entry-approval.css',
			array(),
			$css_ver
		);

		wp_enqueue_script(
			'boldform-ext-entry-approval',
			BOLDFORM_EXT_URL . 'modules/entry-approval/assets/entry-approval.js',
			array( 'jquery' ),
			$js_ver,
			true
		);

		wp_localize_script(
			'boldform-ext-entry-approval',
			'boldformExtEntryApproval',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'boldform_entry_approval' ),
				'entryId' => (int) $entry_id,
				'i18n'    => array(
					'confirmReject'       => __( 'Reject this entry?', 'boldform' ),
					'working'             => __( 'Working…', 'boldform' ),
					'approve'             => __( 'Approve', 'boldform' ),
					'reject'              => __( 'Reject', 'boldform' ),
					'approved'            => __( 'Approved', 'boldform' ),
					'rejected'            => __( 'Rejected', 'boldform' ),
					'approvedHint'        => __( 'Notifications and integrations were sent for this entry. You can still reject it (this does not recall what was already sent).', 'boldform' ),
					'rejectedHint'        => __( 'This entry was declined — no notifications were sent. You can still approve it to release them.', 'boldform' ),
					'rejectedHintNotified' => __( 'This entry was declined. Its notifications had already been sent when it was approved.', 'boldform' ),
					'genericError'        => __( 'Something went wrong. Please try again.', 'boldform' ),
				),
			)
		);
	}

	// =========================================================================
	// Entries-list visibility (row badge + filter strip + counts)
	// =========================================================================

	/**
	 * Adds approval_status to the columns selected for each entries-list row.
	 *
	 * Hooked to `boldform_entries_list_columns`.
	 *
	 * @param string[] $columns Extra columns.
	 * @return string[]
	 */
	public function add_list_column( $columns ) {
		$columns[] = 'approval_status';
		return $columns;
	}

	/**
	 * Scopes the entries list/count queries by the requested approval status.
	 *
	 * Hooked to `boldform_entries_where_clauses`. Reads the `approval` URL param
	 * (whitelisted) so the whole Entries screen — the list and its status-tab
	 * counts — reflects the active approval filter, exactly as the Form filter does.
	 *
	 * @param string[]             $clauses Prepared WHERE fragments.
	 * @param array<string, mixed> $filters Active filters.
	 * @return string[]
	 */
	public function filter_where( $clauses, $filters ) {
		$approval = $this->requested_approval();

		if ( '' !== $approval ) {
			global $wpdb;
			$clauses[] = $wpdb->prepare( 'approval_status = %s', $approval );
		}

		return $clauses;
	}

	/**
	 * Renders the "Approval" filter dropdown in the Entries filter toolbar.
	 *
	 * Hooked to `boldform_entries_filter_controls`. Reuses Core's `.boldform-dropdown`
	 * markup so it sits and behaves natively beside the Form and Date filters
	 * (Core's toggle JS already handles the trigger). Shown only when at least one
	 * entry in the current form/date scope carries an approval status, so sites
	 * that don't use approval never see it.
	 *
	 * @param array<string, mixed> $ctx Active screen filters.
	 * @return void
	 */
	public function render_filter_dropdown( $ctx ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$counts = $this->get_counts( $ctx );
		$total  = $counts['pending'] + $counts['approved'] + $counts['rejected'];

		if ( 0 === $total ) {
			return;
		}

		$active = $this->requested_approval();
		$base   = admin_url( 'admin.php?page=boldform-entries' );

		// Preserve the other active filters when switching approval view.
		$keep = array();
		if ( ! empty( $ctx['form_id'] ) ) {
			$keep['form_id'] = (int) $ctx['form_id'];
		}
		if ( ! empty( $ctx['status'] ) && 'all' !== $ctx['status'] ) {
			$keep['status'] = sanitize_key( (string) $ctx['status'] );
		}
		if ( ! empty( $ctx['date_range'] ) ) {
			$keep['date_range'] = sanitize_key( (string) $ctx['date_range'] );
		}
		if ( ! empty( $ctx['date_from'] ) ) {
			$keep['date_from'] = sanitize_text_field( (string) $ctx['date_from'] );
		}
		if ( ! empty( $ctx['date_to'] ) ) {
			$keep['date_to'] = sanitize_text_field( (string) $ctx['date_to'] );
		}

		$items = array(
			''         => array( __( 'All Approval', 'boldform' ), $total ),
			'pending'  => array( __( 'Pending', 'boldform' ), $counts['pending'] ),
			'approved' => array( __( 'Approved', 'boldform' ), $counts['approved'] ),
			'rejected' => array( __( 'Rejected', 'boldform' ), $counts['rejected'] ),
		);

		// Trigger label reflects the active choice; a pending bubble is not shown
		// here (kept minimal), the counts live inside the panel.
		$trigger_label = '' === $active
			? __( 'All Approval', 'boldform' )
			: $this->short_label( $active );
		?>
		<div class="boldform-dropdown bf-approval-dropdown" id="bf-approval-dropdown">
			<button type="button" class="boldform-dropdown__trigger">
				<span class="dashicons dashicons-yes-alt"></span>
				<span class="boldform-dropdown__label"><?php echo esc_html( $trigger_label ); ?></span>
				<?php if ( $counts['pending'] > 0 ) : ?>
					<span class="bf-approval-dropdown__bubble" title="<?php esc_attr_e( 'Pending review', 'boldform' ); ?>"><?php echo absint( $counts['pending'] ); ?></span>
				<?php endif; ?>
				<span class="boldform-dropdown__arrow"></span>
			</button>
			<div class="boldform-dropdown__panel">
				<?php
				foreach ( $items as $key => $data ) {
					list( $label, $count ) = $data;

					$url = '' === $key
						? add_query_arg( $keep, $base )
						: add_query_arg( array_merge( $keep, array( 'approval' => $key ) ), $base );

					$class = 'boldform-dropdown__item bf-approval-dropdown__item';
					if ( $active === $key ) {
						$class .= ' is-active';
					}

					printf(
						'<a href="%1$s" class="%2$s">%3$s <span class="bf-approval-dropdown__count">%4$d</span></a>',
						esc_url( $url ),
						esc_attr( $class ),
						esc_html( $label ),
						absint( $count )
					);
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Appends an approval badge after the base status badge in each list row.
	 *
	 * Hooked to `boldform_entry_status_badge_after`. Only entries that actually
	 * carry an approval status get a badge (a NULL column means the form never
	 * used approval).
	 *
	 * @param string $html  Existing extra HTML.
	 * @param object $entry Entry row object (carries approval_status via add_list_column).
	 * @return string
	 */
	public function render_row_badge( $html, $entry ) {
		$status = isset( $entry->approval_status ) ? (string) $entry->approval_status : '';

		if ( ! in_array( $status, array( 'pending', 'approved', 'rejected' ), true ) ) {
			return $html;
		}

		$label = $this->short_label( $status );

		$html .= ' <span class="bf-approval-pill bf-approval-pill--' . esc_attr( $status ) . '">' . esc_html( $label ) . '</span>';

		return $html;
	}

	/**
	 * Enqueues the entries-list badge/filter CSS on the Entries list screen only.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_list_assets( $hook ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen detection.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen detection.
		$is_detail = isset( $_GET['entry_id'] );

		if ( 'boldform-entries' !== $page || $is_detail ) {
			return;
		}

		$css_path = BOLDFORM_EXT_PATH . 'modules/entry-approval/assets/entry-approval-list.css';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : BOLDFORM_EXT_VERSION;

		wp_enqueue_style(
			'boldform-ext-entry-approval-list',
			BOLDFORM_EXT_URL . 'modules/entry-approval/assets/entry-approval-list.css',
			array(),
			$css_ver
		);
	}

	/**
	 * Adds the Approve / Reject options to the entries bulk-actions dropdown.
	 *
	 * Hooked to `boldform_entries_bulk_actions` (fires only in non-trash views).
	 *
	 * @param string $filter_status Current status view.
	 * @return void
	 */
	public function render_bulk_options( $filter_status ): void {
		echo '<option value="approve">' . esc_html__( 'Approve', 'boldform' ) . '</option>';
		echo '<option value="reject">' . esc_html__( 'Reject', 'boldform' ) . '</option>';
	}

	/**
	 * Performs a bulk Approve / Reject over the selected entries.
	 *
	 * Hooked to `boldform_bulk_entry_action` (nonce + capability already verified
	 * by Core's handler). Returns immediately for any action that isn't ours so
	 * Core proceeds with its built-in actions; otherwise it sends its own JSON
	 * response, which ends the request.
	 *
	 * Reversible toggle, send-once via the notified latch (mirrors the single-entry
	 * logic so bulk can never double-notify):
	 *   - Approve: acts on any entry not already 'approved' → approve_entry (sends
	 *     only if never notified). An entry with NO approval_status (approval not
	 *     enabled on its form) is left alone. Already-approved entries are skipped.
	 *   - Reject: acts on any entry not already 'rejected' that carries an approval
	 *     status → set 'rejected' (never sends). Already-rejected and non-approval
	 *     (NULL) entries are skipped.
	 *
	 * @param string $action Requested bulk action.
	 * @param int[]  $ids    Selected entry ids.
	 * @return void
	 */
	public function handle_bulk_action( $action, $ids ): void {
		if ( 'approve' !== $action && 'reject' !== $action ) {
			return; // Not ours — let Core handle it.
		}

		if ( ! current_user_can( 'manage_options' ) || empty( $ids ) || ! is_array( $ids ) ) {
			return;
		}

		$done    = 0;
		$skipped = 0;

		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id <= 0 ) {
				continue;
			}

			$status = $this->get_status( $id );

			// Entries whose form never used approval carry no status; leave them out
			// of both actions so a broad selection can't sweep in unrelated entries.
			if ( '' === $status ) {
				++$skipped;
				continue;
			}

			if ( 'approve' === $action ) {
				if ( 'approved' !== $status ) {
					$this->approve_entry( $id );
					++$done;
				} else {
					++$skipped;
				}
			} elseif ( 'rejected' !== $status ) {
				$this->set_status( $id, 'rejected' );
				++$done;
			} else {
				++$skipped;
			}
		}

		// Core's bulk JS reloads the page on success and shows no message, so a
		// silent "0 changed" (e.g. rejecting already-approved rows) looks broken.
		// Stash a result for a one-time admin notice that survives the reload.
		set_transient(
			'boldform_approval_bulk_' . get_current_user_id(),
			array(
				'action'  => $action,
				'done'    => $done,
				'skipped' => $skipped,
			),
			60
		);

		wp_send_json_success(
			array(
				'action'   => $action,
				'affected' => $done,
				'skipped'  => $skipped,
			)
		);
	}

	/**
	 * Shows a one-time notice with the result of the last bulk approve/reject.
	 *
	 * Hooked to `admin_notices`; reads and clears the transient set by
	 * handle_bulk_action so the user sees what happened after the list reloads.
	 *
	 * @return void
	 */
	public function bulk_result_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen detection.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'boldform-entries' !== $page ) {
			return;
		}

		$key    = 'boldform_approval_bulk_' . get_current_user_id();
		$result = get_transient( $key );
		if ( ! is_array( $result ) ) {
			return;
		}
		delete_transient( $key );

		$done    = isset( $result['done'] ) ? (int) $result['done'] : 0;
		$skipped = isset( $result['skipped'] ) ? (int) $result['skipped'] : 0;
		$action  = isset( $result['action'] ) ? (string) $result['action'] : '';

		$verb = ( 'approve' === $action ) ? __( 'approved', 'boldform' ) : __( 'rejected', 'boldform' );

		if ( $done > 0 ) {
			$class = 'notice-success';
			/* translators: 1: number of entries, 2: approved/rejected. */
			$msg = sprintf( _n( '%1$d entry %2$s.', '%1$d entries %2$s.', $done, 'boldform' ), $done, $verb );
		} else {
			$class = 'notice-warning';
			$msg   = ( 'approve' === $action )
				? __( 'No entries were approved.', 'boldform' )
				: __( 'No entries were rejected.', 'boldform' );
		}

		if ( $skipped > 0 ) {
			$reason = ( 'approve' === $action )
				? __( 'already approved, or not using approval', 'boldform' )
				: __( 'already rejected, or not using approval', 'boldform' );
			/* translators: 1: number skipped, 2: reason. */
			$msg .= ' ' . sprintf( __( '%1$d skipped (%2$s).', 'boldform' ), $skipped, $reason );
		}

		printf(
			'<div class="notice %1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $class ),
			esc_html( $msg )
		);
	}

	/**
	 * Returns per-status counts (pending/approved/rejected) within the current
	 * form + date scope, ignoring the base read-status so the totals stay stable
	 * as the admin moves between the Unread/Read/… tabs.
	 *
	 * @param array<string, mixed> $ctx Active screen filters.
	 * @return array{pending:int,approved:int,rejected:int}
	 */
	private function get_counts( $ctx ): array {
		global $wpdb;

		$table = esc_sql( boldform()->get_entries_table_name() );

		$where = array( 'trashed_at IS NULL', 'approval_status IS NOT NULL' );

		if ( ! empty( $ctx['form_id'] ) ) {
			$where[] = $wpdb->prepare( 'form_id = %d', (int) $ctx['form_id'] );
		}
		if ( ! empty( $ctx['date_from'] ) ) {
			$where[] = $wpdb->prepare( 'created_at >= %s', sanitize_text_field( (string) $ctx['date_from'] ) . ' 00:00:00' );
		}
		if ( ! empty( $ctx['date_to'] ) ) {
			$where[] = $wpdb->prepare( 'created_at <= %s', sanitize_text_field( (string) $ctx['date_to'] ) . ' 23:59:59' );
		}

		$where_sql = implode( ' AND ', $where );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			"SELECT approval_status, COUNT(*) AS c FROM `{$table}` WHERE {$where_sql} GROUP BY approval_status" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		$out = array( 'pending' => 0, 'approved' => 0, 'rejected' => 0 );
		foreach ( (array) $rows as $r ) {
			$key = isset( $r->approval_status ) ? (string) $r->approval_status : '';
			if ( isset( $out[ $key ] ) ) {
				$out[ $key ] = (int) $r->c;
			}
		}

		return $out;
	}

	/**
	 * Reads and whitelists the requested approval filter from the URL.
	 *
	 * @return string '' | 'pending' | 'approved' | 'rejected'.
	 */
	private function requested_approval(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin list filter.
		$val = isset( $_GET['approval'] ) ? sanitize_key( wp_unslash( $_GET['approval'] ) ) : '';

		return in_array( $val, array( 'pending', 'approved', 'rejected' ), true ) ? $val : '';
	}

	/**
	 * Short badge label for a status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	private function short_label( $status ): string {
		switch ( $status ) {
			case 'approved':
				return __( 'Approved', 'boldform' );
			case 'rejected':
				return __( 'Rejected', 'boldform' );
			default:
				return __( 'Pending', 'boldform' );
		}
	}

	// =========================================================================
	// AJAX
	// =========================================================================

	/**
	 * AJAX handler: approve an entry (release the deferred side effects).
	 *
	 * @return void
	 */
	public function ajax_approve(): void {
		$entry_id = $this->validate_ajax_request();

		// Already approved — nothing to do (approve_entry would no-op anyway; this
		// avoids a redundant write). Never re-sends.
		if ( 'approved' === $this->get_status( $entry_id ) ) {
			wp_send_json_success(
				array(
					'status'   => 'approved',
					'label'    => __( 'Approved', 'boldform' ),
					'notified' => true,
				)
			);
		}

		// Approve from pending OR rejected. Notifications fire only if they never
		// have for this entry (send-once), then it is marked notified.
		$this->approve_entry( $entry_id );

		wp_send_json_success(
			array(
				'status'   => 'approved',
				'label'    => __( 'Approved', 'boldform' ),
				'notified' => true,
			)
		);
	}

	/**
	 * AJAX handler: reject an entry. Allowed from any state — reject never sends
	 * anything, so it is always safe. If the entry was previously approved its
	 * notifications already fired (approval_notified stays 1); rejecting does not
	 * recall them, and a later re-approve will not re-send.
	 *
	 * @return void
	 */
	public function ajax_reject(): void {
		$entry_id = $this->validate_ajax_request();

		$this->set_status( $entry_id, 'rejected' );

		wp_send_json_success(
			array(
				'status'   => 'rejected',
				'label'    => __( 'Rejected', 'boldform' ),
				'notified' => $this->is_notified( $entry_id ),
			)
		);
	}

	/**
	 * Shared AJAX guard: verifies the nonce + capability + a real entry ID.
	 *
	 * Sends a JSON error and exits on any failure; otherwise returns the entry ID.
	 *
	 * @return int
	 */
	private function validate_ajax_request(): int {
		check_ajax_referer( 'boldform_entry_approval', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'boldform' ) ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above.
		$entry_id = isset( $_POST['entry_id'] ) ? absint( wp_unslash( $_POST['entry_id'] ) ) : 0;

		if ( $entry_id <= 0 || ! $this->entry_exists( $entry_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Entry not found.', 'boldform' ) ) );
		}

		return $entry_id;
	}

	// =========================================================================
	// Finalisation (release deferred side effects)
	// =========================================================================

	/**
	 * Approves an entry: sets the status and, only if its notifications have never
	 * fired, runs the deferred side effects once and marks it notified. This is the
	 * single source of the send-once guarantee — re-approving a previously-notified
	 * entry (e.g. approved → rejected → approved) sets the status but never re-sends.
	 * Shared by the single-entry and bulk approve paths.
	 *
	 * @param int $entry_id Entry ID.
	 * @return bool True if notifications fired on this call.
	 */
	private function approve_entry( int $entry_id ): bool {
		$this->set_status( $entry_id, 'approved' );

		if ( $this->is_notified( $entry_id ) ) {
			return false;
		}

		$this->finalize_entry( $entry_id );
		$this->mark_notified( $entry_id );

		return true;
	}

	/**
	 * Fires the held-back `boldform_entry_created` action (webhooks + CRM
	 * integrations) and sends the notification emails for an approved entry —
	 * exactly the work skipped at submission time. Runs in the admin approval
	 * request, so form + entry are reloaded from the database.
	 *
	 * @param int $entry_id Entry ID.
	 * @return void
	 */
	private function finalize_entry( int $entry_id ): void {
		global $wpdb;

		$forms_table   = esc_sql( boldform()->get_forms_table_name() );
		$entries_table = esc_sql( boldform()->get_entries_table_name() );

		$entry = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT form_id, entry_data_json FROM `{$entries_table}` WHERE id = %d", $entry_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		if ( ! $entry ) {
			return;
		}

		$form_id = (int) $entry->form_id;

		$form = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT * FROM `{$forms_table}` WHERE id = %d", $form_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		if ( ! $form ) {
			return;
		}

		$settings   = json_decode( (string) $form->settings_json, true );
		$entry_data = json_decode( (string) $entry->entry_data_json, true );

		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		if ( ! is_array( $entry_data ) ) {
			return;
		}

		/**
		 * Fires the deferred post-save side effects for a now-approved entry.
		 * Webhooks + CRM integrations listen here.
		 */
		do_action( 'boldform_entry_created', $entry_id, $form_id, $entry_data, $settings );

		// Send the standard notification emails for the approved entry.
		if ( function_exists( 'boldform' ) ) {
			$core = boldform();

			if ( is_object( $core ) && method_exists( $core, 'get_email_handler' ) ) {
				// Pass the entry ID. Omitting it made every notification released by
				// an approval look like an unsaved entry: {entry_id} rendered empty
				// in a custom email template, and a PDF attachment named after the
				// entry got the same filename for every approved submission.
				$core->get_email_handler()->send_notifications( $form, $settings, $entry_data, (int) $entry_id );
			}
		}
	}

	// =========================================================================
	// Data helpers
	// =========================================================================

	/**
	 * Reads the approval_status of an entry.
	 *
	 * @param int $entry_id Entry ID.
	 * @return string Status ('' when NULL / unset).
	 */
	private function get_status( int $entry_id ): string {
		global $wpdb;

		$entries_table = esc_sql( boldform()->get_entries_table_name() );

		$status = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT approval_status FROM `{$entries_table}` WHERE id = %d", $entry_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return null === $status ? '' : (string) $status;
	}

	/**
	 * Writes the approval_status of an entry.
	 *
	 * @param int    $entry_id Entry ID.
	 * @param string $status   One of pending|approved|rejected.
	 * @return void
	 */
	private function set_status( int $entry_id, string $status ): void {
		global $wpdb;

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			boldform()->get_entries_table_name(),
			array( 'approval_status' => sanitize_key( $status ) ),
			array( 'id' => $entry_id ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Whether an entry's held notifications/integrations have already fired.
	 *
	 * @param int $entry_id Entry ID.
	 * @return bool
	 */
	private function is_notified( int $entry_id ): bool {
		global $wpdb;

		$entries_table = esc_sql( boldform()->get_entries_table_name() );

		$notified = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT approval_notified FROM `{$entries_table}` WHERE id = %d", $entry_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return 1 === (int) $notified;
	}

	/**
	 * Marks an entry's notifications as having fired (the send-once latch).
	 *
	 * @param int $entry_id Entry ID.
	 * @return void
	 */
	private function mark_notified( int $entry_id ): void {
		global $wpdb;

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			boldform()->get_entries_table_name(),
			array( 'approval_notified' => 1 ),
			array( 'id' => $entry_id ),
			array( '%d' ),
			array( '%d' )
		);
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

	// =========================================================================
	// Builder assets
	// =========================================================================

	/**
	 * Injects the "Approval" tab into the form-settings builder panel.
	 *
	 * @return void
	 */
	public function enqueue_builder_assets() {
		if ( ! wp_script_is( 'boldform-builder', 'enqueued' ) ) {
			return;
		}

		$css_path = BOLDFORM_EXT_PATH . 'modules/entry-approval/assets/entry-approval-builder.css';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : BOLDFORM_EXT_VERSION;
		wp_enqueue_style(
			'boldform-ext-entry-approval-builder',
			BOLDFORM_EXT_URL . 'modules/entry-approval/assets/entry-approval-builder.css',
			array( 'boldform-builder' ),
			$css_ver
		);

		wp_add_inline_script( 'boldform-builder', $this->builder_js(), 'after' );
	}

	/**
	 * Returns the inline JS that wires up the Approval tab.
	 *
	 * @return string
	 */
	private function builder_js() {
		return <<<'JS'
/* BoldForm — Entry Approval Tab */
( function ( $ ) {
	'use strict';

	function collectApprovalSettings( $pane ) {
		return {
			approval_enabled: $pane.find( '#bf-approval-enable' ).is( ':checked' ),
		};
	}

	$( document ).on( 'boldform:form_settings_rendered', function ( e, formSettings ) {
		var fs      = formSettings || {};
		var enabled = !! fs.approval_enabled;

		var paneHtml =
			'<div class="bfs-stab-pane-head">' +
				'<h3>Entry Approval</h3>' +
				'<p>Hold each submission for review before its notifications and integrations run.</p>' +
			'</div>' +

			'<div class="bfs-email-block">' +
				'<div class="bfs-email-block__head">' +
					'<span class="bfs-email-block__title">Require approval</span>' +
					'<label class="boldform-switch">' +
						'<input type="checkbox" id="bf-approval-enable"' + ( enabled ? ' checked' : '' ) + '>' +
						'<span class="boldform-switch__slider"></span>' +
					'</label>' +
				'</div>' +
				'<div class="bfs-email-block__body" style="padding-bottom:12px">' +
					'<p style="margin:0;font-size:12px;line-height:1.6;color:#64748b">' +
						'New entries are saved as <strong>Pending review</strong>. Admin &amp; user notification emails, webhooks and CRM integrations are held until you <strong>Approve</strong> the entry from its detail screen. <strong>Reject</strong> keeps the entry on record without sending anything.' +
					'</p>' +
				'</div>' +
			'</div>';

		var $panel = $( '#boldform-form-settings-panel' );

		$panel.find( '.bfs-stab-nav-ext-slots' ).append(
			'<button type="button" class="bfs-stab-nav-item" data-stab="approval" data-stab-order="90">' +
				'<span class="bfs-stab-nav-icon"><span class="dashicons dashicons-yes-alt"></span></span>' +
				'<span class="bfs-stab-nav-text">' +
					'<span class="bfs-stab-nav-label">Approval</span>' +
					'<span class="bfs-stab-nav-desc">Review entries before notifying</span>' +
				'</span>' +
				'<span class="bfs-stab-nav-arrow">&#8250;</span>' +
			'</button>'
		);

		$panel.find( '.bfs-stab-content' ).append(
			'<div class="bfs-stab-pane" data-pane="approval">' + paneHtml + '</div>'
		);

		$panel.off( 'click.bf-approval-tab', '[data-stab="approval"]' )
			.on( 'click.bf-approval-tab', '[data-stab="approval"]', function () {
				$panel.find( '.bfs-stab-nav-item' ).removeClass( 'is-active' );
				$( this ).addClass( 'is-active' );
				$panel.find( '.bfs-stab-pane' ).removeClass( 'is-active' );
				$panel.find( '.bfs-stab-pane[data-pane="approval"]' ).addClass( 'is-active' );
			} );
	} );

	$( document ).on( 'boldform:before_save', function ( e, formSettings ) {
		var $pane = $( '#boldform-form-settings-panel .bfs-stab-pane[data-pane="approval"]' );
		if ( ! $pane.length ) {
			return;
		}
		$.extend( formSettings, collectApprovalSettings( $pane ) );
	} );

} ( jQuery ) );
JS;
	}
}
