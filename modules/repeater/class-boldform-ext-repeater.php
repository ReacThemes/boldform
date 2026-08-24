<?php
/**
 * Repeater field module for BoldForm.
 *
 * Registers the `repeater` field type which lets form users add multiple rows
 * of structured sub-field data (e.g. a list of travellers, itemised expenses).
 *
 * Each row renders a configurable set of sub-fields (text, email, number, tel,
 * textarea, select, date) whose submitted values are nested under the parent
 * field name using PHP array notation:
 *   FIELD_NAME[ROW_INDEX][SUB_FIELD_ID]
 *
 * Server-side sanitisation (via `boldform_submission_request`) enforces
 * min/max row counts and sanitises every value with `sanitize_text_field`.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Repeater field module.
 */
class BoldForm_Ext_Repeater implements BoldForm_Ext_Module_Interface {

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * Sub-field types supported inside a repeater row.
	 */
	const ALLOWED_SUB_TYPES = array( 'text', 'email', 'url', 'tel', 'number', 'date', 'time', 'textarea', 'select', 'radio', 'checkbox' );

	/**
	 * Sub-field types that carry their own list of options.
	 */
	const CHOICE_SUB_TYPES = array( 'select', 'radio', 'checkbox' );

	/**
	 * Maximum number of sub-fields allowed per repeater.
	 */
	const MAX_SUB_FIELDS = 8;

	/**
	 * Constructor.
	 *
	 * @param BoldForm_Ext $ext Extended singleton.
	 */
	public function __construct( $ext ) {
		$this->ext = $ext;
	}

	/**
	 * Whether the repeater module is active.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return $this->ext->is_module_enabled( 'repeater' );
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ) {
		$loader->add_action( 'boldform_builder_enqueue_assets', $this, 'enqueue_builder_assets' );
		// Front-end assets load only when the rendered form contains a repeater field.
		$loader->add_filter( 'boldform_form_output',            $this, 'maybe_enqueue_frontend_assets', 5, 4 );
		$loader->add_action( 'boldform_preview_enqueue_assets', $this, 'enqueue_frontend_assets' );

		// Server-side sanitisation of repeater submission data.
		$loader->add_filter( 'boldform_submission_request', $this, 'sanitize_submission', 20, 3 );
	}

	// =========================================================================
	// Builder assets
	// =========================================================================

	/**
	 * Enqueue builder-side JS + CSS for the repeater settings panel preview.
	 *
	 * @return void
	 */
	public function enqueue_builder_assets() {
		$base = BOLDFORM_EXT_URL . 'modules/repeater/assets/';
		$ver  = BOLDFORM_EXT_VERSION;

		wp_enqueue_style(
			'boldform-ext-repeater-builder',
			$base . 'repeater-builder.css',
			array(),
			$ver
		);

		wp_enqueue_script(
			'boldform-ext-repeater-builder',
			$base . 'repeater-builder.js',
			array( 'jquery', 'boldform-builder' ),
			$ver,
			true
		);
	}

	// =========================================================================
	// Frontend assets
	// =========================================================================

	/**
	 * Enqueue frontend JS + CSS for add/remove row interactivity.
	 *
	 * @return void
	 */
	public function enqueue_frontend_assets() {
		$base = BOLDFORM_EXT_URL . 'modules/repeater/assets/';
		$ver  = BOLDFORM_EXT_VERSION;

		wp_enqueue_style(
			'boldform-ext-repeater-frontend',
			$base . 'repeater-frontend.css',
			array(),
			$ver
		);

		wp_enqueue_script(
			'boldform-ext-repeater-frontend',
			$base . 'repeater-frontend.js',
			array( 'jquery', 'boldform-frontend' ),
			$ver,
			true
		);
	}

	/**
	 * Enqueues the front-end assets only when the rendered form contains a repeater
	 * field. Hooked to `boldform_form_output`; returns the HTML unchanged.
	 *
	 * @param string $html        Rendered form HTML.
	 * @param int    $form_id     Form ID.
	 * @param object $form_record Form DB row (has fields_json).
	 * @param array  $settings    Form settings.
	 * @return string
	 */
	public function maybe_enqueue_frontend_assets( $html, $form_id = 0, $form_record = null, $settings = array() ) {
		if ( ! is_object( $form_record ) || empty( $form_record->fields_json ) ) {
			return $html;
		}

		$decoded = json_decode( (string) $form_record->fields_json, true );

		if ( ! is_array( $decoded ) || empty( $decoded['rows'] ) ) {
			return $html;
		}

		foreach ( $decoded['rows'] as $row ) {
			foreach ( $row['columns'] ?? array() as $col ) {
				foreach ( $col['fields'] ?? array() as $field ) {
					if ( is_array( $field ) && 'repeater' === ( $field['type'] ?? '' ) ) {
						$this->enqueue_frontend_assets();
						return $html;
					}
				}
			}
		}

		return $html;
	}

	// =========================================================================
	// Server-side sanitisation
	// =========================================================================

	/**
	 * Sanitise repeater data in the submission request before validation and
	 * storage.
	 *
	 * For every `repeater` field found in `$fields`:
	 *   1. Read the nested array from `$request['boldform_{id}']`.
	 *   2. Enforce min/max row constraints (silently trim or pad with empty rows).
	 *   3. Sanitise every cell value with `sanitize_text_field`.
	 *   4. Store the cleaned array back as a serialized string so Core's generic
	 *      entry storage can save it as a single meta value.
	 *
	 * @param array<string, mixed>             $request Raw POST payload.
	 * @param int                              $form_id Form ID.
	 * @param array<int, array<string, mixed>> $fields  Flattened field definitions.
	 * @return array<string, mixed> Modified request.
	 */
	public function sanitize_submission( $request, $form_id, $fields ) {
		foreach ( $fields as $field ) {
			if ( 'repeater' !== ( $field['type'] ?? '' ) ) {
				continue;
			}

			$field_id = isset( $field['id'] ) ? sanitize_key( (string) $field['id'] ) : '';
			if ( '' === $field_id ) {
				continue;
			}

			$key      = 'boldform_' . $field_id;
			$min_rows = isset( $field['repeater_min_rows'] ) ? max( 1, min( 10, (int) $field['repeater_min_rows'] ) ) : 1;
			$max_rows = isset( $field['repeater_max_rows'] ) ? max( 1, min( 20, (int) $field['repeater_max_rows'] ) ) : 5;

			$raw_rows = isset( $request[ $key ] ) && is_array( $request[ $key ] ) ? $request[ $key ] : array();

			// Re-index to ensure sequential integer keys.
			$raw_rows = array_values( $raw_rows );

			// Enforce maximum row count.
			if ( count( $raw_rows ) > $max_rows ) {
				$raw_rows = array_slice( $raw_rows, 0, $max_rows );
			}

			// Enforce minimum row count — pad with empty rows if submission is short
			// (edge-case: JS-disabled browsers or manipulated payloads).
			while ( count( $raw_rows ) < $min_rows ) {
				$raw_rows[] = array();
			}

			// Sanitise every cell.
			$clean_rows = array();
			foreach ( $raw_rows as $row ) {
				if ( ! is_array( $row ) ) {
					$row = array();
				}
				$clean_row = array();
				foreach ( $row as $sub_id => $cell_value ) {
					$clean_sub_id = sanitize_key( (string) $sub_id );

					// Checkbox sub-fields submit an array of values; everything else is
					// a scalar. Preserve the array shape so multi-select cells round-trip.
					if ( is_array( $cell_value ) ) {
						$clean_row[ $clean_sub_id ] = array_values(
							array_filter(
								array_map(
									static function ( $v ) {
										return sanitize_text_field( (string) $v );
									},
									$cell_value
								),
								static function ( $v ) {
									return '' !== $v;
								}
							)
						);
					} else {
						$clean_row[ $clean_sub_id ] = sanitize_text_field( (string) $cell_value );
					}
				}
				$clean_rows[] = $clean_row;
			}

			// Store as serialized string — Core's generic entry handler saves it as-is.
			$request[ $key ] = maybe_serialize( $clean_rows );
		}

		return $request;
	}

	// =========================================================================
	// Static helpers (called from boldform.php global hooks)
	// =========================================================================

	/**
	 * Sanitise a raw `repeater_fields` value into a normalised array of
	 * sub-field configuration objects.
	 *
	 * @param mixed $raw Raw value from the field array (array or JSON string).
	 * @return array<int, array{id:string,type:string,label:string,placeholder:string,required:bool}>
	 */
	public static function sanitize_sub_fields( $raw ) {
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : array();
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		// Cap at maximum allowed sub-fields.
		$raw = array_slice( $raw, 0, self::MAX_SUB_FIELDS );

		$sub_fields = array();
		foreach ( $raw as $sub ) {
			if ( ! is_array( $sub ) ) {
				continue;
			}

			$type = isset( $sub['type'] ) ? sanitize_key( (string) $sub['type'] ) : 'text';
			if ( ! in_array( $type, self::ALLOWED_SUB_TYPES, true ) ) {
				$type = 'text';
			}

			// Choice sub-types (select/radio/checkbox) carry a list of options.
			// Stored as a plain list of strings (value === label), mirroring Core's
			// core choice fields. Only kept for choice types so non-choice fields
			// never persist stray option data.
			$options = array();
			if ( in_array( $type, self::CHOICE_SUB_TYPES, true ) && isset( $sub['options'] ) && is_array( $sub['options'] ) ) {
				foreach ( array_slice( $sub['options'], 0, 50 ) as $opt ) {
					$opt = sanitize_text_field( (string) $opt );
					if ( '' !== $opt ) {
						$options[] = $opt;
					}
				}
			}

			$sub_fields[] = array(
				'id'          => isset( $sub['id'] )          ? sanitize_key( (string) $sub['id'] )                  : '',
				'type'        => $type,
				'label'       => isset( $sub['label'] )       ? sanitize_text_field( (string) $sub['label'] )        : '',
				'placeholder' => isset( $sub['placeholder'] ) ? sanitize_text_field( (string) $sub['placeholder'] )  : '',
				'required'    => isset( $sub['required'] )    ? (bool) $sub['required']                               : false,
				'options'     => $options,
			);
		}

		return $sub_fields;
	}

	/**
	 * Default, human-readable label for a sub-field that has no label configured.
	 *
	 * Keep in sync with the builder canvas preview's repLabelMap (builder.js) so the
	 * editor and the front end show the same fallback label.
	 *
	 * @param string $type Sub-field type slug.
	 * @return string
	 */
	public static function default_sub_label( $type ) {
		$map = array(
			'text'     => __( 'Text', 'boldform' ),
			'email'    => __( 'Email', 'boldform' ),
			'url'      => __( 'URL', 'boldform' ),
			'tel'      => __( 'Phone', 'boldform' ),
			'number'   => __( 'Number', 'boldform' ),
			'date'     => __( 'Date', 'boldform' ),
			'time'     => __( 'Time', 'boldform' ),
			'textarea' => __( 'Message', 'boldform' ),
			'select'   => __( 'Select', 'boldform' ),
			'radio'    => __( 'Choose one', 'boldform' ),
			'checkbox' => __( 'Select all', 'boldform' ),
		);

		return isset( $map[ $type ] ) ? $map[ $type ] : __( 'Field', 'boldform' );
	}

	/**
	 * Render a single sub-field input element.
	 *
	 * @param array<string, mixed> $sub_field Sub-field config.
	 * @param string               $input_name Full input name including row-index notation.
	 * @return string HTML string.
	 */
	private static function render_sub_field( $sub_field, $input_name ) {
		$type        = $sub_field['type'];
		$placeholder = $sub_field['placeholder'];
		$required    = $sub_field['required'] ? ' required' : '';
		$label       = $sub_field['label'];
		$classes     = 'bf-repeater__sub-input';
		$options     = isset( $sub_field['options'] ) && is_array( $sub_field['options'] ) ? $sub_field['options'] : array();

		$html  = '<div class="bf-repeater__sub-field bf-repeater__sub-field--' . esc_attr( $type ) . '">';

		// Always render a label; fall back to a type-based default so a sub-field is
		// never unlabeled (matches the builder canvas preview).
		$display_label = '' !== $label ? $label : self::default_sub_label( $type );
		$html .= '<label class="bf-repeater__sub-label">' . esc_html( $display_label );
		if ( $sub_field['required'] ) {
			$html .= ' <span class="bf-repeater__sub-required">*</span>';
		}
		$html .= '</label>';

		// Text-style controls fall back to the (default) label as their placeholder so a
		// sub-field with no placeholder still reads clearly (matches the canvas preview).
		$ph_text = '' !== $placeholder ? $placeholder : $display_label;

		// The visible <label> above cannot use for= — sub-field inputs are repeated per
		// row and carry no unique id — so each control is named explicitly instead. The
		// radio/checkbox branch nests its inputs inside their own <label> and is already
		// associated, so it needs nothing here.
		$aria_attr = ' aria-label="' . esc_attr( $display_label ) . '"';

		switch ( $type ) {
			case 'textarea':
				$html .= '<textarea'
					. ' name="' . esc_attr( $input_name ) . '"'
					. ' class="' . esc_attr( $classes ) . '"'
					. ' placeholder="' . esc_attr( $ph_text ) . '"'
					. $aria_attr
					. $required
					. ' rows="2"'
					. '></textarea>';
				break;

			case 'select':
				$html .= '<select'
					. ' name="' . esc_attr( $input_name ) . '"'
					. ' class="' . esc_attr( $classes ) . '"'
					. $aria_attr
					. $required
					. '>';
				$html .= '<option value="">' . esc_html( '' !== $placeholder ? $placeholder : __( '— Select —', 'boldform' ) ) . '</option>';
				foreach ( $options as $opt ) {
					$opt   = (string) $opt;
					$html .= '<option value="' . esc_attr( $opt ) . '">' . esc_html( $opt ) . '</option>';
				}
				$html .= '</select>';
				break;

			case 'radio':
			case 'checkbox':
				// Render an option group. Checkbox uses array notation so multiple
				// values per cell survive submission; radio stays single-valued.
				// `required` is applied to radios only (all share one name, so the
				// browser enforces "pick one"); applying it to checkboxes would wrongly
				// demand every box be ticked.
				$is_checkbox = ( 'checkbox' === $type );
				$group_name  = $is_checkbox ? $input_name . '[]' : $input_name;
				$input_type  = $is_checkbox ? 'checkbox' : 'radio';
				$html       .= '<div class="bf-repeater__choices">';
				foreach ( $options as $opt ) {
					$opt   = (string) $opt;
					$html .= '<label class="bf-repeater__choice">';
					$html .= '<input type="' . esc_attr( $input_type ) . '"'
						. ' name="' . esc_attr( $group_name ) . '"'
						. ' value="' . esc_attr( $opt ) . '"'
						. ( $is_checkbox ? '' : $required )
						. '>';
					$html .= '<span class="bf-repeater__choice-label">' . esc_html( $opt ) . '</span>';
					$html .= '</label>';
				}
				$html .= '</div>';
				break;

			default:
				// text | email | url | tel | number | date | time.
				$html .= '<input'
					. ' type="' . esc_attr( $type ) . '"'
					. ' name="' . esc_attr( $input_name ) . '"'
					. ' class="' . esc_attr( $classes ) . '"'
					. ' placeholder="' . esc_attr( $ph_text ) . '"'
					. $aria_attr
					. $required
					. '>';
				break;
		}

		$html .= '</div>'; // .bf-repeater__sub-field

		return $html;
	}

	/**
	 * Render a single repeater row.
	 *
	 * @param array<int, array<string, mixed>> $sub_fields  Sanitised sub-field configs.
	 * @param int                              $row_index   Zero-based row index.
	 * @param string                           $field_name  Base field name (e.g. "boldform_bf_xxx").
	 * @param string                           $remove_label Label for the remove button.
	 * @return string HTML string.
	 */
	private static function render_row( $sub_fields, $row_index, $field_name, $remove_label ) {
		$html = '<div class="bf-repeater__row">';

		foreach ( $sub_fields as $sub ) {
			$sub_id     = $sub['id'];
			$input_name = $field_name . '[' . $row_index . '][' . $sub_id . ']';
			$html      .= self::render_sub_field( $sub, $input_name );
		}

		$html .= '<button type="button" class="bf-repeater__remove">' . esc_html( $remove_label ) . '</button>';
		$html .= '</div>'; // .bf-repeater__row

		return $html;
	}

	/**
	 * Render the complete repeater field control HTML.
	 *
	 * Called from the `boldform_field_control_html` filter registered in
	 * boldform.php.
	 *
	 * @param string               $field_name Input name attribute (e.g. "boldform_bf_xxx").
	 * @param array<string, mixed> $field      Full field definition.
	 * @return string Escaped HTML string.
	 */
	public static function render_control( $field_name, $field ) {
		// --- Configuration -------------------------------------------------------
		$raw_sub_fields = isset( $field['repeater_fields'] ) ? $field['repeater_fields'] : array();
		$sub_fields     = self::sanitize_sub_fields( $raw_sub_fields );

		// NOTE: do NOT bail out or inject default sub-fields when $sub_fields is
		// empty. A repeater MUST always render its full shell — the rows wrapper
		// (the JS clone template) AND the "Add Row" button — even with no sub-fields
		// configured (a row simply renders no inputs). New repeaters ship with
		// starter sub-fields from the builder; if the designer deletes them all, the
		// empty state is respected (no fake columns) but the Add Row button stays.

		$min_rows     = isset( $field['repeater_min_rows'] ) ? max( 1, min( 10, (int) $field['repeater_min_rows'] ) ) : 1;
		$max_rows     = isset( $field['repeater_max_rows'] ) ? max( 1, min( 20, (int) $field['repeater_max_rows'] ) ) : 5;
		// Number of sub-field columns per row (1–4). Drives the CSS grid via a custom
		// property so the form designer controls how wide each sub-field renders.
		$columns      = isset( $field['repeater_columns'] ) ? max( 1, min( 4, (int) $field['repeater_columns'] ) ) : 2;
		$add_label    = isset( $field['repeater_add_label'] )    && '' !== $field['repeater_add_label']    ? (string) $field['repeater_add_label']    : __( 'Add Row', 'boldform' );
		$remove_label = isset( $field['repeater_remove_label'] ) && '' !== $field['repeater_remove_label'] ? (string) $field['repeater_remove_label'] : __( 'Remove', 'boldform' );

		// --- Config JSON for the JS engine ---------------------------------------
		$config_json = wp_json_encode(
			array(
				'min'         => $min_rows,
				'max'         => $max_rows,
				'addLabel'    => $add_label,
				'removeLabel' => $remove_label,
			)
		);

		if ( ! $config_json ) {
			$config_json = '{}';
		}

		// --- Build HTML ----------------------------------------------------------
		$html  = '<div class="bf-repeater"';
		$html .= ' data-bf-repeater="' . esc_attr( $config_json ) . '"';
		$html .= ' data-name="' . esc_attr( $field_name ) . '"';
		$html .= ' style="--bf-rep-cols:' . (int) $columns . '">';

		$html .= '<div class="bf-repeater__rows">';

		// Pre-render the minimum number of rows.
		for ( $i = 0; $i < $min_rows; $i++ ) {
			$html .= self::render_row( $sub_fields, $i, $field_name, $remove_label );
		}

		$html .= '</div>'; // .bf-repeater__rows

		$html .= '<button type="button" class="bf-repeater__add">';
		$html .= '+ ' . esc_html( $add_label );
		$html .= '</button>';

		$html .= '</div>'; // .bf-repeater

		return $html;
	}
}
