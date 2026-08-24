<?php
/**
 * Entry Editing module.
 *
 * Lets an administrator correct or update the stored values of a form
 * submission from the entry-detail screen — e.g. fix a typo, change a selected
 * option, or add a checkbox after the entry was received.
 *
 * Full-fidelity editor: it re-renders each field with its NATIVE control, bound
 * to the entry's stored value — text/textarea inputs, native <select> dropdowns
 * (with the field's real options), radio buttons, checkbox groups, date/time
 * pickers, country dropdowns, and name/address sub-fields. The controls are
 * built from the form definition (fields_json) + the entry values, entirely in
 * Extended — Core's front-end renderer is never touched. Types that cannot be
 * meaningfully re-entered (file uploads, signatures, and complex captures such
 * as matrix/geolocation/repeater/image-choice/rich-text) stay read-only so an
 * edit can never corrupt them.
 *
 * Saving posts over admin-ajax (nonce + manage_options), re-sanitizes every
 * value with the same rules the submission pipeline uses, validates emails,
 * numbers and choice membership, and rewrites entry_data_json. The save loop
 * iterates the STORED data as the source of truth and only replaces editable
 * values; protected fields, metadata (label/type/path) and field order are
 * never touched, and no field is added or removed from the client payload.
 *
 * Audit trail: every change-bearing save is recorded in a dedicated,
 * self-contained edit-log table and shown as an "Edit History" card in the
 * sidebar — always present, independent of the Entry Notes module.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Full-fidelity inline editor for stored entry values.
 */
class BoldForm_Ext_Entry_Editing implements BoldForm_Ext_Module_Interface {

	/**
	 * Scalar field types edited as a single native input.
	 *
	 * @var string[]
	 */
	private const SCALAR_TYPES = array( 'text', 'email', 'url', 'tel', 'number', 'textarea', 'date', 'time' );

	/**
	 * Single-choice types edited as a native <select> or radio group.
	 *
	 * @var string[]
	 */
	private const CHOICE_SINGLE = array( 'select', 'radio', 'country' );

	/**
	 * Multi-choice types edited as a native checkbox group.
	 *
	 * @var string[]
	 */
	private const CHOICE_MULTI = array( 'multiselect', 'checkbox' );

	/**
	 * Composite types edited as labelled sub-inputs.
	 *
	 * @var string[]
	 */
	private const COMPOSITE_TYPES = array( 'name', 'address' );

	/**
	 * Most recent edits to show in the sidebar "Edit History" card.
	 *
	 * @var int
	 */
	private const HISTORY_LIMIT = 10;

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
		return $this->ext->is_module_enabled( 'entry_editing' );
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

		$loader->add_action( 'boldform_entry_detail_after_data', $this, 'render_editor', 10, 2 );
		$loader->add_action( 'boldform_entry_detail_sidebar', $this, 'render_history' );
		$loader->add_action( 'boldform_entry_detail_enqueue_assets', $this, 'enqueue_assets' );
		$loader->add_action( 'wp_ajax_boldform_entry_update', $this, 'ajax_update' );
	}

	/**
	 * Returns the edit-log table name.
	 *
	 * @return string
	 */
	public static function edit_log_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'boldform_entry_edit_log';
	}

	// ── Field definitions & options ──────────────────────────────────────────────

	/**
	 * Loads a form's field definitions, flattened to a field_id => definition map.
	 *
	 * @param int $form_id Form ID.
	 * @return array<string, array<string, mixed>>
	 */
	private function load_form_fields( int $form_id ): array {
		global $wpdb;

		if ( $form_id <= 0 ) {
			return array();
		}

		$forms_table = esc_sql( boldform()->get_forms_table_name() );

		$json = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT fields_json FROM `{$forms_table}` WHERE id = %d", $form_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		$decoded = json_decode( (string) $json, true );
		$map     = array();

		if ( is_array( $decoded ) && ! empty( $decoded['rows'] ) && is_array( $decoded['rows'] ) ) {
			foreach ( $decoded['rows'] as $row ) {
				if ( empty( $row['columns'] ) || ! is_array( $row['columns'] ) ) {
					continue;
				}
				foreach ( $row['columns'] as $column ) {
					if ( empty( $column['fields'] ) || ! is_array( $column['fields'] ) ) {
						continue;
					}
					foreach ( $column['fields'] as $field ) {
						if ( is_array( $field ) && ! empty( $field['id'] ) ) {
							$map[ sanitize_key( (string) $field['id'] ) ] = $field;
						}
					}
				}
			}
		}

		return $map;
	}

	/**
	 * Resolves the option list ({value,label}[]) for a choice field.
	 *
	 * @param string               $type Field type.
	 * @param array<string, mixed> $def  Field definition from the form.
	 * @return array<int, array{value: string, label: string}>
	 */
	private function resolve_options( string $type, array $def ): array {
		if ( 'country' === $type ) {
			$out = array();
			foreach ( BoldForm_Shortcode::get_country_list() as $code => $name ) {
				$out[] = array( 'value' => (string) $code, 'label' => (string) $name );
			}
			return $out;
		}

		if ( in_array( $type, array( 'select', 'radio', 'multiselect', 'checkbox' ), true ) ) {
			return $this->normalize_field_options( $def['options'] ?? array() );
		}

		return array();
	}

	/**
	 * Normalizes a raw options array to a list of {value,label} pairs.
	 * Accepts plain strings (value = label) or {value,label} maps.
	 *
	 * @param mixed $options Raw options.
	 * @return array<int, array{value: string, label: string}>
	 */
	private function normalize_field_options( $options ): array {
		$out = array();

		if ( ! is_array( $options ) ) {
			return $out;
		}

		foreach ( $options as $option ) {
			if ( is_array( $option ) ) {
				$value = isset( $option['value'] ) ? trim( (string) $option['value'] ) : '';
				$label = isset( $option['label'] ) ? trim( (string) $option['label'] ) : $value;
			} else {
				$value = trim( (string) $option );
				$label = $value;
			}

			if ( '' === $value ) {
				continue;
			}

			$out[] = array( 'value' => $value, 'label' => '' !== $label ? $label : $value );
		}

		return $out;
	}

	/**
	 * Appends the stored value(s) as option(s) if they are no longer in the form's
	 * option list (e.g. an option was removed after submission), so an untouched
	 * value is preserved rather than silently blanked on save.
	 *
	 * @param array<int, array{value: string, label: string}> $options Resolved options.
	 * @param mixed                                            $value   Stored value.
	 * @param string                                           $type    Field type.
	 * @return array<int, array{value: string, label: string}>
	 */
	private function augment_options( array $options, $value, string $type ): array {
		$existing = array_column( $options, 'value' );
		$current  = in_array( $type, self::CHOICE_MULTI, true )
			? array_map( 'strval', (array) $value )
			: ( is_scalar( $value ) ? array( (string) $value ) : array() );

		foreach ( $current as $cv ) {
			if ( '' !== $cv && ! in_array( $cv, $existing, true ) ) {
				$options[]  = array( 'value' => $cv, 'label' => $cv );
				$existing[] = $cv;
			}
		}

		return $options;
	}

	/**
	 * Classifies how a field can be edited given its type, value and options.
	 *
	 * @param string                                           $type    Field type.
	 * @param mixed                                            $value   Stored value.
	 * @param array<int, array{value: string, label: string}> $options Resolved form options.
	 * @return string 'scalar' | 'single' | 'multi' | 'composite' | '' (not editable).
	 */
	private function editable_kind( string $type, $value, array $options ): string {
		if ( in_array( $type, self::SCALAR_TYPES, true ) ) {
			return ( is_scalar( $value ) || '' === $value || null === $value ) ? 'scalar' : '';
		}

		if ( in_array( $type, self::CHOICE_SINGLE, true ) ) {
			return ( ! empty( $options ) && ( is_scalar( $value ) || '' === $value || null === $value ) ) ? 'single' : '';
		}

		if ( in_array( $type, self::CHOICE_MULTI, true ) ) {
			return ( ! empty( $options ) && ( is_array( $value ) || is_scalar( $value ) || '' === $value ) ) ? 'multi' : '';
		}

		if ( in_array( $type, self::COMPOSITE_TYPES, true ) ) {
			return is_array( $value ) ? 'composite' : '';
		}

		return '';
	}

	// ── Rendering ───────────────────────────────────────────────────────────────

	/**
	 * Renders the inline editor after the read-only submitted-data list.
	 *
	 * Hooked to `boldform_entry_detail_after_data`.
	 *
	 * @param object                              $entry   Entry row object.
	 * @param array<string, array<string, mixed>> $decoded Decoded entry_data_json map.
	 * @return void
	 */
	public function render_editor( $entry, $decoded ): void {
		$entry_id = isset( $entry->id ) ? (int) $entry->id : 0;

		if ( $entry_id <= 0 || ! current_user_can( 'manage_options' ) || ! is_array( $decoded ) || empty( $decoded ) ) {
			return;
		}

		$defs         = $this->load_form_fields( isset( $entry->form_id ) ? (int) $entry->form_id : 0 );
		$has_editable = false;

		// First pass: is anything editable? (avoids an Edit button that does nothing).
		foreach ( $decoded as $field_id => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$type    = (string) ( $field['type'] ?? '' );
			$options = $this->resolve_options( $type, $defs[ (string) $field_id ] ?? array() );
			if ( '' !== $this->editable_kind( $type, $field['value'] ?? '', $options ) ) {
				$has_editable = true;
				break;
			}
		}

		if ( ! $has_editable ) {
			return;
		}
		?>
		<div class="boldform-entry-edit" id="boldform-entry-edit" data-entry-id="<?php echo esc_attr( (string) $entry_id ); ?>">
			<div class="boldform-entry-edit__bar" id="boldform-entry-edit-bar">
				<button type="button" class="button" id="boldform-entry-edit-toggle">
					<span class="dashicons dashicons-edit"></span>
					<?php esc_html_e( 'Edit Entry', 'boldform' ); ?>
				</button>
			</div>

			<form class="boldform-entry-edit__form" id="boldform-entry-edit-form" hidden>
				<?php foreach ( $decoded as $field_id => $field ) : ?>
					<?php
					if ( ! is_array( $field ) ) {
						continue;
					}
					$fid     = (string) $field_id;
					$type    = (string) ( $field['type'] ?? '' );
					$label   = isset( $field['label'] ) && '' !== $field['label'] ? (string) $field['label'] : __( 'Field', 'boldform' );
					$value   = $field['value'] ?? '';
					$options = $this->resolve_options( $type, $defs[ $fid ] ?? array() );
					$kind    = $this->editable_kind( $type, $value, $options );
					if ( '' !== $kind ) {
						$options = $this->augment_options( $options, $value, $type );
					}
					?>
					<div class="boldform-entry-edit__row">
						<label class="boldform-entry-edit__label"><?php echo esc_html( $label ); ?></label>
						<div class="boldform-entry-edit__control">
							<?php if ( '' !== $kind ) : ?>
								<input type="hidden" name="edited_fields[]" value="<?php echo esc_attr( $fid ); ?>">
								<?php
								echo $this->control_html( $fid, $type, $value, $options, $kind ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built entirely from esc_* parts in control_html().
								?>
							<?php else : ?>
								<span class="boldform-entry-edit__readonly">
									<?php echo esc_html( BoldForm::format_field_value( $value, $type ) ); ?>
									<em class="boldform-entry-edit__hint"><?php esc_html_e( '(not editable)', 'boldform' ); ?></em>
								</span>
							<?php endif; ?>
						</div>
					</div>
				<?php endforeach; ?>

				<div class="boldform-entry-edit__actions">
					<button type="submit" class="button button-primary" id="boldform-entry-edit-save"><?php esc_html_e( 'Save Changes', 'boldform' ); ?></button>
					<button type="button" class="button" id="boldform-entry-edit-cancel"><?php esc_html_e( 'Cancel', 'boldform' ); ?></button>
				</div>
			</form>
		</div>
		<?php
	}

	/**
	 * Builds the native control HTML for one field, bound to its value.
	 *
	 * Every dynamic part is escaped here, so the return value is safe to echo.
	 *
	 * @param string                                           $fid     Field id.
	 * @param string                                           $type    Field type.
	 * @param mixed                                            $value   Stored value.
	 * @param array<int, array{value: string, label: string}> $options Options (augmented).
	 * @param string                                           $kind    Editable kind.
	 * @return string
	 */
	private function control_html( string $fid, string $type, $value, array $options, string $kind ): string {
		$name = 'values[' . $fid . ']';

		if ( 'composite' === $kind ) {
			$html = '<div class="boldform-entry-edit__composite">';
			foreach ( (array) $value as $sub_key => $sub_val ) {
				if ( ! is_scalar( $sub_val ) && '' !== $sub_val && null !== $sub_val ) {
					continue;
				}
				$html .= '<input type="text" class="boldform-entry-edit__input" name="'
					. esc_attr( $name . '[' . $sub_key . ']' ) . '" value="' . esc_attr( (string) $sub_val )
					. '" placeholder="' . esc_attr( ucwords( str_replace( array( '_', '-' ), ' ', (string) $sub_key ) ) ) . '">';
			}
			return $html . '</div>';
		}

		if ( 'multi' === $kind ) {
			$selected = array_map( 'strval', (array) $value );
			$html     = '<div class="boldform-entry-edit__choices">';
			foreach ( $options as $opt ) {
				$checked = in_array( $opt['value'], $selected, true ) ? ' checked' : '';
				$html   .= '<label class="boldform-entry-edit__choice"><input type="checkbox" name="'
					. esc_attr( $name . '[]' ) . '" value="' . esc_attr( $opt['value'] ) . '"' . $checked . '> '
					. esc_html( $opt['label'] ) . '</label>';
			}
			return $html . '</div>';
		}

		if ( 'single' === $kind ) {
			if ( 'radio' === $type ) {
				$html = '<div class="boldform-entry-edit__choices">';
				foreach ( $options as $opt ) {
					$checked = ( (string) $value === $opt['value'] ) ? ' checked' : '';
					$html   .= '<label class="boldform-entry-edit__choice"><input type="radio" name="'
						. esc_attr( $name ) . '" value="' . esc_attr( $opt['value'] ) . '"' . $checked . '> '
						. esc_html( $opt['label'] ) . '</label>';
				}
				return $html . '</div>';
			}

			$html = '<select class="boldform-entry-edit__input" name="' . esc_attr( $name ) . '">';
			$html .= '<option value="">' . esc_html__( '— Select —', 'boldform' ) . '</option>';
			foreach ( $options as $opt ) {
				$sel   = ( (string) $value === $opt['value'] ) ? ' selected' : '';
				$html .= '<option value="' . esc_attr( $opt['value'] ) . '"' . $sel . '>' . esc_html( $opt['label'] ) . '</option>';
			}
			return $html . '</select>';
		}

		// Scalar.
		if ( 'textarea' === $type ) {
			return '<textarea class="boldform-entry-edit__input" name="' . esc_attr( $name ) . '" rows="3">' . esc_textarea( (string) $value ) . '</textarea>';
		}

		return '<input type="' . esc_attr( $this->input_type( $type ) ) . '" class="boldform-entry-edit__input" name="'
			. esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '">';
	}

	/**
	 * Maps a field type to an HTML input type.
	 *
	 * @param string $type Field type.
	 * @return string
	 */
	private function input_type( string $type ): string {
		$map = array(
			'email'  => 'email',
			'url'    => 'url',
			'tel'    => 'tel',
			'number' => 'number',
			'date'   => 'date',
			'time'   => 'time',
		);

		return $map[ $type ] ?? 'text';
	}

	// ── Assets ──────────────────────────────────────────────────────────────────

	/**
	 * Enqueues the editor CSS/JS on the entry-detail screen.
	 *
	 * Hooked to `boldform_entry_detail_enqueue_assets`.
	 *
	 * @param int $entry_id The entry being viewed.
	 * @return void
	 */
	public function enqueue_assets( $entry_id ): void {
		$css_path = BOLDFORM_EXT_PATH . 'modules/entry-editing/assets/entry-editing.css';
		$js_path  = BOLDFORM_EXT_PATH . 'modules/entry-editing/assets/entry-editing.js';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : BOLDFORM_EXT_VERSION;
		$js_ver   = file_exists( $js_path ) ? (string) filemtime( $js_path ) : BOLDFORM_EXT_VERSION;

		wp_enqueue_style(
			'boldform-ext-entry-editing',
			BOLDFORM_EXT_URL . 'modules/entry-editing/assets/entry-editing.css',
			array(),
			$css_ver
		);

		wp_enqueue_script(
			'boldform-ext-entry-editing',
			BOLDFORM_EXT_URL . 'modules/entry-editing/assets/entry-editing.js',
			array( 'jquery' ),
			$js_ver,
			true
		);

		wp_localize_script(
			'boldform-ext-entry-editing',
			'boldformExtEntryEditing',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'boldform_entry_edit' ),
				'entryId' => (int) $entry_id,
				'i18n'    => array(
					'saving'       => __( 'Saving…', 'boldform' ),
					'save'         => __( 'Save Changes', 'boldform' ),
					'genericError' => __( 'Something went wrong. Please try again.', 'boldform' ),
				),
			)
		);
	}

	// ── AJAX ────────────────────────────────────────────────────────────────────

	/**
	 * AJAX handler: persist edited entry values.
	 *
	 * @return void
	 */
	public function ajax_update(): void {
		check_ajax_referer( 'boldform_entry_edit', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'boldform' ) ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked above.
		$entry_id = isset( $_POST['entry_id'] ) ? absint( wp_unslash( $_POST['entry_id'] ) ) : 0;
		$posted   = isset( $_POST['values'] ) && is_array( $_POST['values'] ) ? wp_unslash( $_POST['values'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value is sanitized by type in sanitize_and_validate().
		$edited   = isset( $_POST['edited_fields'] ) && is_array( $_POST['edited_fields'] ) ? array_flip( array_map( 'sanitize_key', array_map( 'strval', wp_unslash( $_POST['edited_fields'] ) ) ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each id is sanitize_key()'d.
		// phpcs:enable

		if ( $entry_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid entry.', 'boldform' ) ) );
		}

		global $wpdb;

		$entries_table = esc_sql( boldform()->get_entries_table_name() );

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT id, form_id, entry_data_json FROM `{$entries_table}` WHERE id = %d", $entry_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'Entry not found.', 'boldform' ) ) );
		}

		$existing = json_decode( (string) $row->entry_data_json, true );
		if ( ! is_array( $existing ) ) {
			wp_send_json_error( array( 'message' => __( 'This entry has no editable data.', 'boldform' ) ) );
		}

		$defs    = $this->load_form_fields( (int) $row->form_id );
		$working = $existing;
		$changed = array();
		$errors  = array();

		foreach ( $existing as $field_id => $field ) {
			if ( ! is_array( $field ) || ! isset( $edited[ (string) $field_id ] ) ) {
				continue; // Field wasn't part of the edit form — leave untouched.
			}

			$type    = (string) ( $field['type'] ?? '' );
			$old     = $field['value'] ?? '';
			$options = $this->resolve_options( $type, $defs[ (string) $field_id ] ?? array() );
			$kind    = $this->editable_kind( $type, $old, $options );

			if ( '' === $kind ) {
				continue; // Not an editable type/shape — never touch it.
			}

			$options = $this->augment_options( $options, $old, $type );
			$label   = isset( $field['label'] ) && '' !== $field['label'] ? (string) $field['label'] : __( 'a field', 'boldform' );

			list( $new, $error ) = $this->sanitize_and_validate( $kind, $type, $posted[ (string) $field_id ] ?? null, $old, $options, $label );

			if ( '' !== $error ) {
				$errors[] = $error;
				continue;
			}

			$working[ $field_id ]['value'] = $new;

			if ( wp_json_encode( $old ) !== wp_json_encode( $new ) ) {
				$changed[] = sanitize_text_field( $label );
			}
		}

		if ( ! empty( $errors ) ) {
			wp_send_json_error( array( 'message' => implode( ' ', $errors ) ) );
		}

		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$entries_table,
			array( 'entry_data_json' => wp_json_encode( $working ) ),
			array( 'id' => $entry_id ),
			array( '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			wp_send_json_error( array( 'message' => __( 'Could not save the changes.', 'boldform' ) ) );
		}

		if ( ! empty( $changed ) ) {
			$this->record_edit( $entry_id, $changed );
		}

		wp_send_json_success();
	}

	/**
	 * Sanitizes and validates one submitted value by kind/type, preserving the
	 * stored shape. Returns [ sanitized_value, error_message ] — a non-empty error
	 * means the whole save is rejected (nothing is written).
	 *
	 * @param string                                           $kind    Editable kind.
	 * @param string                                           $type    Field type.
	 * @param mixed                                            $raw     Submitted (unslashed) value, or null when cleared.
	 * @param mixed                                            $old     Existing stored value.
	 * @param array<int, array{value: string, label: string}> $options Augmented options.
	 * @param string                                           $label   Field label (for error text).
	 * @return array{0: mixed, 1: string}
	 */
	private function sanitize_and_validate( string $kind, string $type, $raw, $old, array $options, string $label ): array {
		$valid_values = array_column( $options, 'value' );

		if ( 'composite' === $kind ) {
			if ( ! is_array( $old ) ) {
				return array( $old, '' );
			}
			$out = $old;
			foreach ( $old as $sub_key => $sub_val ) {
				if ( is_scalar( $sub_val ) || '' === $sub_val || null === $sub_val ) {
					$out[ $sub_key ] = ( is_array( $raw ) && isset( $raw[ $sub_key ] ) ) ? sanitize_text_field( (string) $raw[ $sub_key ] ) : (string) $sub_val;
				}
			}
			return array( $out, '' );
		}

		if ( 'multi' === $kind ) {
			$list = is_array( $raw ) ? $raw : ( ( is_scalar( $raw ) && '' !== $raw ) ? array( $raw ) : array() );
			$out  = array();
			foreach ( $list as $item ) {
				$item = sanitize_text_field( (string) $item );
				// Keep only values that are real options (drops anything injected).
				if ( '' !== $item && in_array( $item, $valid_values, true ) ) {
					$out[] = $item;
				}
			}
			return array( array_values( array_unique( $out ) ), '' );
		}

		if ( 'single' === $kind ) {
			$val = sanitize_text_field( is_scalar( $raw ) ? (string) $raw : '' );
			if ( '' !== $val && ! in_array( $val, $valid_values, true ) ) {
				/* translators: %s: field label. */
				return array( $old, sprintf( __( '%s has an invalid selection.', 'boldform' ), $label ) );
			}
			return array( $val, '' );
		}

		// Scalar.
		$val = sanitize_text_field( is_scalar( $raw ) ? (string) $raw : '' );

		switch ( $type ) {
			case 'email':
				// Validate the RAW input: a malformed email sanitizes to '' (e.g. no @),
				// which must be reported — not silently saved as a blank value.
				$raw_email = is_scalar( $raw ) ? trim( (string) $raw ) : '';
				$val       = sanitize_email( $raw_email );
				if ( '' !== $raw_email && ( '' === $val || ! is_email( $val ) ) ) {
					/* translators: %s: field label. */
					return array( $old, sprintf( __( '%s must be a valid email address.', 'boldform' ), $label ) );
				}
				return array( $val, '' );
			case 'url':
				return array( esc_url_raw( is_scalar( $raw ) ? (string) $raw : '' ), '' );
			case 'textarea':
				return array( sanitize_textarea_field( is_scalar( $raw ) ? (string) $raw : '' ), '' );
			case 'tel':
				return array( preg_replace( '/[^\d\s\+\-\(\)\.]/', '', is_scalar( $raw ) ? (string) $raw : '' ), '' );
			case 'number':
				$n = trim( is_scalar( $raw ) ? (string) $raw : '' );
				if ( '' !== $n && ! is_numeric( $n ) ) {
					/* translators: %s: field label. */
					return array( $old, sprintf( __( '%s must be a number.', 'boldform' ), $label ) );
				}
				return array( $n, '' );
			default:
				return array( $val, '' );
		}
	}

	/**
	 * Appends a row to the self-contained edit log.
	 *
	 * @param int      $entry_id Entry ID.
	 * @param string[] $changed  Labels of fields whose value changed.
	 * @return void
	 */
	private function record_edit( int $entry_id, array $changed ): void {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			self::edit_log_table(),
			array(
				'entry_id'       => $entry_id,
				'editor_id'      => get_current_user_id(),
				'changed_fields' => implode( ', ', $changed ),
				'edited_at'      => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s' )
		);
	}

	// ── Edit History (self-contained audit display) ──────────────────────────────

	/**
	 * Renders the "Edit History" card in the entry-detail sidebar.
	 *
	 * Hooked to `boldform_entry_detail_sidebar`. Always available whenever this
	 * module is active — no dependency on the Entry Notes module.
	 *
	 * @param object $entry Entry row object.
	 * @return void
	 */
	public function render_history( $entry ): void {
		$entry_id = isset( $entry->id ) ? (int) $entry->id : 0;

		if ( $entry_id <= 0 || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$rows = $this->get_edit_log( $entry_id );

		if ( empty( $rows ) ) {
			return; // Nothing edited yet — no card.
		}
		?>
		<div class="boldform-entry-edit-history">
			<h3>
				<span class="dashicons dashicons-backup"></span>
				<?php esc_html_e( 'Edit History', 'boldform' ); ?>
			</h3>
			<ul class="boldform-entry-edit-history__list">
				<?php foreach ( $rows as $row ) : ?>
					<?php
					$editor_id = (int) $row->editor_id;
					$editor    = $editor_id > 0 ? get_the_author_meta( 'display_name', $editor_id ) : '';
					$editor    = '' !== $editor ? $editor : __( 'Unknown', 'boldform' );
					$ts        = '' !== (string) $row->edited_at ? (int) get_gmt_from_date( (string) $row->edited_at, 'U' ) : 0;
					$abs       = $ts > 0 ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : '';
					$rel       = $ts > 0
						/* translators: %s: human-readable time difference, e.g. "5 mins". */
						? sprintf( __( '%s ago', 'boldform' ), human_time_diff( $ts, time() ) )
						: '';
					?>
					<li class="boldform-entry-edit-history__item">
						<div class="boldform-entry-edit-history__meta">
							<span class="boldform-entry-edit-history__editor"><?php echo esc_html( $editor ); ?></span>
							<span class="boldform-entry-edit-history__time" title="<?php echo esc_attr( $abs ); ?>"><?php echo esc_html( $rel ); ?></span>
						</div>
						<?php if ( '' !== (string) $row->changed_fields ) : ?>
							<div class="boldform-entry-edit-history__fields">
								<?php
								/* translators: %s: comma-separated list of changed field labels. */
								printf( esc_html__( 'Changed: %s', 'boldform' ), esc_html( (string) $row->changed_fields ) );
								?>
							</div>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * Returns recent edit-log rows for an entry, newest first.
	 *
	 * @param int $entry_id Entry ID.
	 * @return array<int, object>
	 */
	private function get_edit_log( int $entry_id ): array {
		global $wpdb;

		$table = esc_sql( self::edit_log_table() );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT editor_id, changed_fields, edited_at FROM `{$table}` WHERE entry_id = %d ORDER BY id DESC LIMIT %d", $entry_id, self::HISTORY_LIMIT ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return is_array( $rows ) ? $rows : array();
	}
}
