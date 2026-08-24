<?php
/**
 * Advanced Fields module for BoldForm.
 *
 * Adds: Password, Rich Text Editor, Date Range, NPS Rating,
 *       Matrix/Grid, Lookup/Autocomplete, Geolocation.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles rendering, validation, and asset enqueuing for advanced Extended field types.
 */
class BoldForm_Ext_Advanced_Fields implements BoldForm_Ext_Module_Interface {

	/** @var BoldForm_Ext */
	private $ext;

	private const MODULE_URL  = BOLDFORM_EXT_MODULES . 'advanced-fields/assets/';
	private const MODULE_PATH = BOLDFORM_EXT_MODULES . 'advanced-fields/assets/';

	public function __construct( $ext ) {
		$this->ext = $ext;
	}

	public function is_enabled(): bool {
		return true;
	}

	public function register_hooks( BoldForm_Ext_Loader $loader ): void {
		// Frontend rendering.
		$loader->add_filter( 'boldform_field_control_html', $this, 'render_field', 10, 4 );

		// Custom validation.
		$loader->add_filter( 'boldform_validate_field', $this, 'validate_field', 10, 4 );

		// Sanitize submitted values BEFORE Core's generic sanitizer runs. Core's
		// default coerces array values to '' (matrix grid, geolocation) and strips
		// HTML (rich text), destroying these values before storage; the pre-sanitize
		// filter lets us own sanitization for those types and preserve their shape.
		$loader->add_filter( 'boldform_pre_sanitize_field_value', $this, 'pre_sanitize_value', 10, 3 );

		// Belt-and-braces re-sanitize of the assembled entry data (idempotent for the
		// values produced above; also covers scalar types Core already preserves).
		$loader->add_filter( 'boldform_entry_data', $this, 'sanitize_entry_data', 10, 1 );

		// Preserve Rich Text HTML when entries are imported via Core's bundle importer,
		// whose default text sanitizer would strip the markup (mirrors the submission
		// pre-sanitize above, but for the import path).
		$loader->add_filter( 'boldform_import_entry_value', $this, 'preserve_imported_value', 10, 3 );

		// Frontend assets — loaded only when the rendered form actually contains an
		// advanced field type, instead of on every page of the site.
		$loader->add_filter( 'boldform_form_output', $this, 'maybe_enqueue_frontend_assets', 5, 4 );
		$loader->add_action( 'boldform_preview_enqueue_assets', $this, 'enqueue_frontend_assets' );

		// Builder assets.
		$loader->add_action( 'boldform_builder_enqueue_assets', $this, 'enqueue_builder_assets' );
	}

	// =========================================================================
	// Frontend rendering
	// =========================================================================

	/**
	 * Renders advanced field HTML for the frontend.
	 *
	 * @param string $html       Existing HTML (empty unless another filter set it).
	 * @param string $type       Field type slug.
	 * @param string $field_name Input name attribute.
	 * @param array  $field      Full field config array.
	 * @return string
	 */
	public function render_field( string $html, string $type, string $field_name, array $field ): string {
		switch ( $type ) {
			case 'password_field':
				return $this->render_password( $field_name, $field );
			case 'rich_text':
				return $this->render_rich_text( $field_name, $field );
			case 'date_range':
				return $this->render_date_range( $field_name, $field );
			case 'nps':
				return $this->render_nps( $field_name, $field );
			case 'matrix':
				return $this->render_matrix( $field_name, $field );
			case 'lookup':
				return $this->render_lookup( $field_name, $field );
			case 'geolocation':
				return $this->render_geolocation( $field_name, $field );
		}
		return $html;
	}

	// ── Password ──────────────────────────────────────────────────────────────

	private function render_password( string $field_name, array $field ): string {
		$placeholder  = esc_attr( $field['placeholder'] ?? '' );
		$required     = ! empty( $field['required'] ) ? ' required' : '';
		$confirm      = ! empty( $field['confirm_password'] );
		$id           = esc_attr( $field['id'] ?? '' );

		// The input's id is prefixed ("bf-…") because the toggle button targets it, so it
		// cannot match the wrapper's label[for]. Name it explicitly instead, or assistive
		// tech announces an unlabelled password box.
		$aria_label = '' !== (string) ( $field['label'] ?? '' )
			? (string) $field['label']
			: __( 'Password', 'boldform' );

		$html  = '<div class="bf-password-wrap">';
		$html .= '<div class="bf-password-field">';
		$html .= '<input type="password" name="' . esc_attr( $field_name ) . '" id="bf-' . $id . '"'
			. ' placeholder="' . $placeholder . '"'
			. ' aria-label="' . esc_attr( $aria_label ) . '"'
			. $required
			. ' class="boldform-form__input bf-password-input" autocomplete="new-password">';
		$html .= '<button type="button" class="bf-password-toggle" aria-label="' . esc_attr__( 'Show password', 'boldform' ) . '" data-target="bf-' . $id . '">'
			. '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>'
			. '</button>';
		$html .= '</div>';

		if ( $confirm ) {
			$html .= '<div class="bf-password-field" style="margin-top:8px">';
			$html .= '<input type="password" name="' . esc_attr( $field_name ) . '_confirm" id="bf-' . $id . '-confirm"'
				. ' placeholder="' . esc_attr__( 'Confirm password', 'boldform' ) . '"'
				. ' aria-label="' . esc_attr__( 'Confirm password', 'boldform' ) . '"'
				. $required
				. ' class="boldform-form__input bf-password-input bf-password-confirm"'
				. ' data-match="bf-' . $id . '" autocomplete="new-password">';
			$html .= '<button type="button" class="bf-password-toggle" aria-label="' . esc_attr__( 'Show password', 'boldform' ) . '" data-target="bf-' . $id . '-confirm">'
				. '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>'
				. '</button>';
			$html .= '</div>';
			$html .= '<p class="bf-password-match-msg" hidden></p>';
		}

		$html .= '</div>';
		return $html;
	}

	// ── Rich Text ─────────────────────────────────────────────────────────────

	private function render_rich_text( string $field_name, array $field ): string {
		// Load WordPress's editor (TinyMCE + the wp.editor JS API) so the textarea
		// below is upgraded to a full editor on the front end. Idempotent and works
		// outside the admin; called here so it only loads when the field is present.
		if ( function_exists( 'wp_enqueue_editor' ) ) {
			wp_enqueue_editor();
		}

		$height   = max( 100, (int) ( $field['rte_height'] ?? 200 ) );
		// TinyMCE/wp.editor needs a DOM-id-safe, unique target id for the textarea.
		$raw_id   = (string) ( $field['id'] ?? wp_rand( 1000, 9999 ) );
		$id       = 'bf-rte-' . preg_replace( '/[^A-Za-z0-9_-]/', '', $raw_id );
		$required = ! empty( $field['required'] ) ? ' data-required="1"' : '';
		// Accessible name for the editor (announced before TinyMCE enhances it, and
		// used for the fallback plain <textarea> if the editor API is unavailable).
		$aria_label = esc_attr( ! empty( $field['label'] ) ? (string) $field['label'] : __( 'Rich text editor', 'boldform' ) );

		// The <textarea> carries the field name, so it submits on its own (graceful
		// degradation) and TinyMCE writes its HTML back into it via triggerSave().
		// Submitted HTML is sanitized server-side with wp_kses_post().
		return '<div class="bf-rte-wrap" data-bf-rte="1" data-height="' . esc_attr( (string) $height ) . '">'
			. '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $field_name ) . '"'
			. ' class="bf-rte-textarea" rows="6" aria-label="' . $aria_label . '"'
			. ' style="min-height:' . $height . 'px"'
			. $required . '></textarea>'
			. '</div>';
	}

	// ── Date Range ────────────────────────────────────────────────────────────

	private function render_date_range( string $field_name, array $field ): string {
		$placeholder = esc_attr( $field['placeholder'] ?? __( 'Select date range', 'boldform' ) );
		$required    = ! empty( $field['required'] ) ? ' required' : '';
		$sep         = esc_attr( $field['date_range_separator'] ?? ' to ' );
		$fmt         = esc_attr( $field['date_range_format'] ?? 'Y-m-d' );
		$min_days    = isset( $field['date_range_min_days'] ) && '' !== $field['date_range_min_days'] ? (int) $field['date_range_min_days'] : '';
		$max_days    = isset( $field['date_range_max_days'] ) && '' !== $field['date_range_max_days'] ? (int) $field['date_range_max_days'] : '';

		return '<div class="bf-daterange-wrap"'
			. ' data-separator="' . $sep . '"'
			. ' data-format="' . $fmt . '"'
			. ( '' !== $min_days ? ' data-min-days="' . $min_days . '"' : '' )
			. ( '' !== $max_days ? ' data-max-days="' . $max_days . '"' : '' )
			. '>'
			. '<input type="text" class="boldform-form__input bf-daterange-input" placeholder="' . $placeholder . '" aria-label="' . $placeholder . '"' . $required . ' readonly>'
			. '<input type="hidden" name="' . esc_attr( $field_name ) . '" class="bf-daterange-value">'
			. '<span class="bf-daterange-icon">'
			. '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>'
			. '</span>'
			. '<div class="bf-daterange-picker" hidden>'
			. '<div class="bf-daterange-months">'
			. '<div class="bf-drp-month" data-offset="0"></div>'
			. '<div class="bf-drp-month" data-offset="1"></div>'
			. '</div>'
			. '<div class="bf-daterange-footer">'
			. '<button type="button" class="bf-drp-clear">' . esc_html__( 'Clear', 'boldform' ) . '</button>'
			. '<button type="button" class="bf-drp-apply">' . esc_html__( 'Apply', 'boldform' ) . '</button>'
			. '</div>'
			. '</div>'
			. '</div>';
	}

	// ── NPS Rating ────────────────────────────────────────────────────────────

	private function render_nps( string $field_name, array $field ): string {
		$low_label  = esc_html( $field['nps_low_label']  ?? __( 'Not likely', 'boldform' ) );
		$high_label = esc_html( $field['nps_high_label'] ?? __( 'Extremely likely', 'boldform' ) );
		$required   = ! empty( $field['required'] ) ? ' data-required="1"' : '';

		// Custom zone colours (detractor 0-6 / passive 7-8 / promoter 9-10) are emitted
		// as --bf-nps-* CSS vars on the wrapper; the CSS derives both the rest tint and
		// the selected fill from them, falling back to the semantic red/amber/green.
		$zone_vars = '';
		foreach ( array(
			'nps_detractor_color' => '--bf-nps-d',
			'nps_passive_color'   => '--bf-nps-p',
			'nps_promoter_color'  => '--bf-nps-pr',
		) as $key => $var ) {
			$hex = isset( $field[ $key ] ) ? sanitize_hex_color( (string) $field[ $key ] ) : '';
			if ( $hex ) {
				$zone_vars .= $var . ':' . $hex . ';';
			}
		}
		$style = '' !== $zone_vars ? ' style="' . esc_attr( $zone_vars ) . '"' : '';

		$html  = '<div class="bf-nps-wrap"' . $required . $style . '>';
		$html .= '<div class="bf-nps-scale">';
		for ( $i = 0; $i <= 10; $i++ ) {
			// Permanent zone modifier → each button shows its zone colour at rest. The
			// JS toggles is-selected/is-<zone> on top for the selected (filled) state.
			$zone = $i <= 6 ? 'detractor' : ( $i <= 8 ? 'passive' : 'promoter' );
			$html .= '<label class="bf-nps-item">'
				. '<input type="radio" name="' . esc_attr( $field_name ) . '" value="' . $i . '">'
				. '<span class="bf-nps-btn bf-nps-btn--' . $zone . '">' . $i . '</span>'
				. '</label>';
		}
		$html .= '</div>';
		$html .= '<div class="bf-nps-labels">'
			. '<span class="bf-nps-low">' . $low_label . '</span>'
			. '<span class="bf-nps-high">' . $high_label . '</span>'
			. '</div>';
		$html .= '</div>';
		return $html;
	}

	// ── Matrix ────────────────────────────────────────────────────────────────

	private function render_matrix( string $field_name, array $field ): string {
		$raw_rows = $field['matrix_rows']    ?? '[]';
		$raw_cols = $field['matrix_columns'] ?? '[]';
		$type     = 'checkbox' === ( $field['matrix_type'] ?? 'radio' ) ? 'checkbox' : 'radio';
		$rows     = json_decode( is_string( $raw_rows ) ? $raw_rows : wp_json_encode( $raw_rows ), true ) ?: array();
		$cols     = json_decode( is_string( $raw_cols ) ? $raw_cols : wp_json_encode( $raw_cols ), true ) ?: array();

		if ( empty( $rows ) ) {
			$rows = array( 'Row 1', 'Row 2', 'Row 3' );
		}
		if ( empty( $cols ) ) {
			$cols = array( 'Agree', 'Neutral', 'Disagree' );
		}

		// Header and row-label cells are <th> with an explicit scope so assistive tech can
		// derive each input's row/column context from the table structure, and every input
		// additionally carries an aria-label naming its cell ("Row — Column"). Without both,
		// a screen reader announces nine identical unlabelled radios with no way to tell
		// which statement or which answer any of them represents.
		$html  = '<div class="bf-matrix-wrap">';
		$html .= '<table class="bf-matrix-table">';
		$html .= '<thead><tr><td></td>';
		foreach ( $cols as $col ) {
			$html .= '<th scope="col">' . esc_html( $col ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';

		foreach ( $rows as $row_idx => $row ) {
			$html .= '<tr><th scope="row" class="bf-matrix-row-label">' . esc_html( $row ) . '</th>';
			foreach ( $cols as $col_idx => $col ) {
				$input_name = 'checkbox' === $type
					? esc_attr( $field_name ) . '[' . $row_idx . '][]'
					: esc_attr( $field_name ) . '[' . $row_idx . ']';
				$cell_label = sprintf(
					/* translators: 1: matrix row label, 2: matrix column label */
					__( '%1$s — %2$s', 'boldform' ),
					(string) $row,
					(string) $col
				);
				$html .= '<td class="bf-matrix-cell">'
					. '<input type="' . $type . '" name="' . $input_name . '" value="' . esc_attr( $col ) . '"'
					. ' aria-label="' . esc_attr( $cell_label ) . '">'
					. '</td>';
			}
			$html .= '</tr>';
		}

		$html .= '</tbody></table>';
		$html .= '</div>';
		return $html;
	}

	// ── Lookup / Autocomplete ─────────────────────────────────────────────────

	private function render_lookup( string $field_name, array $field ): string {
		$placeholder  = esc_attr( $field['placeholder'] ?? __( 'Type to search…', 'boldform' ) );
		$required     = ! empty( $field['required'] ) ? ' required' : '';
		$raw_items    = $field['lookup_items'] ?? '[]';
		$items        = json_decode( is_string( $raw_items ) ? $raw_items : '[]', true ) ?: array();
		$min_chars    = max( 1, (int) ( $field['lookup_min_chars']   ?? 2 ) );
		$max_results  = max( 3, (int) ( $field['lookup_max_results'] ?? 8 ) );
		$allow_custom = ! empty( $field['lookup_allow_custom'] );

		return '<div class="bf-lookup-wrap"'
			. ' data-items="' . esc_attr( wp_json_encode( $items ) ) . '"'
			. ' data-min-chars="' . $min_chars . '"'
			. ' data-max-results="' . $max_results . '"'
			. ' data-allow-custom="' . ( $allow_custom ? '1' : '0' ) . '"'
			. '>'
			. '<input type="text" class="boldform-form__input bf-lookup-input" placeholder="' . $placeholder . '" aria-label="' . $placeholder . '"' . $required . ' autocomplete="off">'
			. '<ul class="bf-lookup-list" hidden></ul>'
			. '<input type="hidden" name="' . esc_attr( $field_name ) . '" class="bf-lookup-value">'
			. '</div>';
	}

	// ── Geolocation ───────────────────────────────────────────────────────────

	private function render_geolocation( string $field_name, array $field ): string {
		$required    = ! empty( $field['required'] ) ? ' data-required="1"' : '';
		$show_map    = ! empty( $field['geo_show_map'] );
		$map_height  = max( 150, (int) ( $field['geo_map_height'] ?? 250 ) );
		$store_fmt   = in_array( $field['geo_store_format'] ?? 'both', array( 'latlng', 'address', 'both' ), true )
			? ( $field['geo_store_format'] ?? 'both' )
			: 'both';

		// "Store format" decides which hidden inputs are submitted (and therefore
		// stored): coordinates, the resolved address, or both. The map still works
		// in every mode — it uses the detected coordinates internally even when only
		// the address is persisted.
		$store_latlng = ( 'latlng' === $store_fmt || 'both' === $store_fmt );
		$store_addr   = ( 'address' === $store_fmt || 'both' === $store_fmt );

		$html  = '<div class="bf-geo-wrap" data-store="' . esc_attr( $store_fmt ) . '"' . $required . '>';
		$html .= '<div class="bf-geo-controls">';
		$html .= '<input type="text" class="boldform-form__input bf-geo-address" placeholder="' . esc_attr__( 'Click “Detect Location”…', 'boldform' ) . '" aria-label="' . esc_attr__( 'Detected location', 'boldform' ) . '" readonly>';
		$html .= '<button type="button" class="bf-geo-detect-btn">'
			. '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M12 1v4M12 19v4M4.22 4.22l2.83 2.83M16.95 16.95l2.83 2.83M1 12h4M19 12h4M4.22 19.78l2.83-2.83M16.95 7.05l2.83-2.83"/></svg>'
			. ' ' . esc_html__( 'Detect Location', 'boldform' )
			. '</button>';
		$html .= '</div>';

		if ( $show_map ) {
			$html .= '<div class="bf-geo-map" style="height:' . $map_height . 'px;margin-top:8px"></div>';
		}

		if ( $store_latlng ) {
			$html .= '<input type="hidden" name="' . esc_attr( $field_name ) . '[lat]" class="bf-geo-lat">';
			$html .= '<input type="hidden" name="' . esc_attr( $field_name ) . '[lng]" class="bf-geo-lng">';
		}
		if ( $store_addr ) {
			$html .= '<input type="hidden" name="' . esc_attr( $field_name ) . '[address]" class="bf-geo-addr-val">';
		}
		$html .= '<p class="bf-geo-status" hidden></p>';
		$html .= '</div>';
		return $html;
	}

	// =========================================================================
	// Validation
	// =========================================================================

	/**
	 * Custom validation for advanced field types.
	 *
	 * @param string $error   Existing error (pass through if set).
	 * @param mixed  $value   Submitted value.
	 * @param array  $field   Field config.
	 * @param array  $request Full request array.
	 * @return string Error message or empty string.
	 */
	public function validate_field( string $error, $value, array $field, array $request ): string {
		if ( '' !== $error ) {
			return $error;
		}

		$type = $field['type'] ?? '';

		if ( 'password_field' === $type && ! empty( $field['confirm_password'] ) ) {
			// Core renders the confirm input as name="boldform_<id>_confirm".
			$field_name = 'boldform_' . ( $field['id'] ?? '' );
			$confirm    = $request[ $field_name . '_confirm' ] ?? '';
			if ( (string) $value !== (string) $confirm ) {
				return __( 'Passwords do not match.', 'boldform' );
			}
		}

		if ( 'nps' === $type && '' !== $value ) {
			$int = (int) $value;
			if ( $int < 0 || $int > 10 ) {
				return __( 'Please select a valid score (0–10).', 'boldform' );
			}
		}

		if ( 'date_range' === $type && '' !== $value ) {
			$sep   = $field['date_range_separator'] ?? ' to ';
			$parts = explode( $sep, (string) $value, 2 );
			if ( 2 !== count( $parts ) || '' === trim( $parts[0] ) || '' === trim( $parts[1] ) ) {
				return __( 'Please select a valid date range.', 'boldform' );
			}
			$min_days = isset( $field['date_range_min_days'] ) && '' !== $field['date_range_min_days'] ? (int) $field['date_range_min_days'] : null;
			$max_days = isset( $field['date_range_max_days'] ) && '' !== $field['date_range_max_days'] ? (int) $field['date_range_max_days'] : null;
			if ( null !== $min_days || null !== $max_days ) {
				$start = strtotime( trim( $parts[0] ) );
				$end   = strtotime( trim( $parts[1] ) );
				if ( $start && $end ) {
					$days = (int) round( abs( $end - $start ) / 86400 );
					if ( null !== $min_days && $days < $min_days ) {
						/* translators: %d: minimum number of days */
						return sprintf( __( 'Date range must be at least %d day(s).', 'boldform' ), $min_days );
					}
					if ( null !== $max_days && $days > $max_days ) {
						/* translators: %d: maximum number of days */
						return sprintf( __( 'Date range cannot exceed %d day(s).', 'boldform' ), $max_days );
					}
				}
			}
		}

		if ( 'geolocation' === $type && ! empty( $field['required'] ) ) {
			if ( empty( $value['lat'] ) && empty( $value['address'] ) ) {
				return __( 'Please provide your location.', 'boldform' );
			}
		}

		return '';
	}

	// =========================================================================
	// Sanitization
	// =========================================================================

	/**
	 * Re-sanitizes Extended advanced-field values in the assembled entry data.
	 *
	 * Core has no per-field "sanitize value" filter; instead it fires
	 * `boldform_entry_data` with the fully assembled entry array just before save.
	 * Each entry carries its field `type` and `value`, so we apply the Extended per-type
	 * sanitization here for advanced field types only and pass everything else through.
	 *
	 * @param array<string, array<string, mixed>> $entry_data Normalized entry data, keyed by field id.
	 * @return array<string, array<string, mixed>>
	 */
	public function sanitize_entry_data( $entry_data ) {
		if ( ! is_array( $entry_data ) ) {
			return $entry_data;
		}

		$ext_types = array( 'password_field', 'rich_text', 'date_range', 'nps', 'matrix', 'lookup', 'geolocation' );

		foreach ( $entry_data as $field_id => $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['type'] ) || ! in_array( $entry['type'], $ext_types, true ) ) {
				continue;
			}
			$value                            = $entry['value'] ?? '';
			$entry_data[ $field_id ]['value'] = $this->sanitize_field( $value, (string) $entry['type'], $value );
		}

		return $entry_data;
	}

	/**
	 * Preserves Rich Text HTML on Core's entry import path.
	 *
	 * Core's importer strips all tags by default; Rich Text legitimately stores
	 * HTML, so re-sanitize it with wp_kses_post() — the same rule the field uses
	 * on submission. The import filter fires only on scalar leaf values, so
	 * array-shaped types (matrix/geolocation) never reach here and are left to
	 * Core's default handling.
	 *
	 * @param string $sanitized Core's default (tag-stripped) value.
	 * @param mixed  $raw        The raw value from the import file.
	 * @param string $type       The field type key.
	 * @return string
	 */
	public function preserve_imported_value( $sanitized, $raw, $type ) {
		if ( 'rich_text' === $type && is_scalar( $raw ) ) {
			return wp_kses_post( (string) $raw );
		}

		return $sanitized;
	}

	/**
	 * Pre-sanitize short-circuit: owns sanitization for the advanced types whose
	 * value shape Core's generic sanitizer would damage (matrix/geolocation arrays
	 * coerced to '', rich-text HTML tag-stripped). Defers everything else to Core.
	 *
	 * @param mixed  $pre  Null to defer to Core.
	 * @param string $type Field type slug.
	 * @param mixed  $raw  Raw submitted value.
	 * @return mixed Sanitized value, or $pre to defer.
	 */
	public function pre_sanitize_value( $pre, string $type, $raw ) {
		if ( ! in_array( $type, array( 'matrix', 'geolocation', 'rich_text' ), true ) ) {
			return $pre;
		}
		return $this->sanitize_field( null, $type, $raw );
	}

	/**
	 * Sanitizes submitted values for advanced field types.
	 *
	 * @param mixed  $value Sanitized value from Core (pass through for unknown types).
	 * @param string $type  Field type.
	 * @param mixed  $raw   Raw posted value.
	 * @return mixed
	 */
	public function sanitize_field( $value, string $type, $raw ) {
		switch ( $type ) {
			case 'password_field':
				return is_string( $raw ) ? $raw : ''; // store hashed in real app; plaintext here for demo.

			case 'rich_text':
				return wp_kses_post( (string) $raw );

			case 'date_range':
				return sanitize_text_field( (string) $raw );

			case 'nps':
				return ( '' === $raw ) ? '' : (string) max( 0, min( 10, (int) $raw ) );

			case 'matrix':
				if ( ! is_array( $raw ) ) return array();
				$out = array();
				foreach ( $raw as $row_key => $row_val ) {
					if ( is_array( $row_val ) ) {
						$out[ sanitize_key( $row_key ) ] = array_map( 'sanitize_text_field', $row_val );
					} else {
						$out[ sanitize_key( $row_key ) ] = sanitize_text_field( (string) $row_val );
					}
				}
				return $out;

			case 'lookup':
				return sanitize_text_field( (string) $raw );

			case 'geolocation':
				if ( ! is_array( $raw ) ) return array();
				// Keep empty coordinates empty — never coerce '' to (float) 0.0, or an
				// un-detected location would be stored/shown as "0, 0".
				return array(
					'lat'     => ( isset( $raw['lat'] ) && '' !== $raw['lat'] ) ? (float) $raw['lat']         : '',
					'lng'     => ( isset( $raw['lng'] ) && '' !== $raw['lng'] ) ? (float) $raw['lng']         : '',
					'address' => isset( $raw['address'] ) ? sanitize_text_field( (string) $raw['address'] ) : '',
				);
		}
		return $value;
	}

	// =========================================================================
	// Assets
	// =========================================================================

	public function enqueue_frontend_assets( bool $with_map = false ): void {
		$base_url = plugin_dir_url( __FILE__ ) . 'assets/';
		$deps     = array( 'jquery' );

		// Leaflet is bundled locally (Extended only) and loaded ONLY when a geolocation
		// field with the map enabled is present, so it never weighs down other forms.
		if ( $with_map ) {
			wp_enqueue_style(
				'boldform-ext-leaflet',
				$base_url . 'vendor/leaflet/leaflet.css',
				array(),
				'1.9.4'
			);
			wp_enqueue_script(
				'boldform-ext-leaflet',
				$base_url . 'vendor/leaflet/leaflet.js',
				array(),
				'1.9.4',
				true
			);
			$deps[] = 'boldform-ext-leaflet';
		}

		wp_enqueue_style(
			'boldform-ext-advanced-fields',
			$base_url . 'advanced-fields.css',
			array(),
			BOLDFORM_EXT_VERSION
		);
		wp_enqueue_script(
			'boldform-ext-advanced-fields',
			$base_url . 'advanced-fields-frontend.js',
			$deps,
			BOLDFORM_EXT_VERSION,
			true
		);

		// The geolocation field is the one advanced field that talks back to the
		// visitor in words — detecting, failed, unsupported. Those strings used to
		// be written into the script, which put them outside the translation
		// catalogue entirely on a form a visitor sees. They travel with the handle
		// now; the JS keeps English fallbacks so a stripped-out config still reads.
		wp_localize_script(
			'boldform-ext-advanced-fields',
			'boldformExtAdvancedFields',
			array(
				'i18n' => array(
					'geoDetecting'    => __( 'Detecting location…', 'boldform' ),
					'geoDetected'     => __( 'Location detected', 'boldform' ),
					'geoNoAddress'    => __( 'Location detected (address lookup failed)', 'boldform' ),
					'geoUnsupported'  => __( 'Geolocation is not supported by your browser.', 'boldform' ),
					/* translators: %s: the browser's own explanation of why location could not be read. */
					'geoFailed'       => __( 'Could not detect location: %s', 'boldform' ),
					/* translators: %d: the minimum number of days the date range must span. */
					'rangeMin'        => __( 'Please select at least %d day(s).', 'boldform' ),
					/* translators: %d: the maximum number of days the date range may span. */
					'rangeMax'        => __( 'Date range cannot exceed %d day(s).', 'boldform' ),
				),
			)
		);
	}

	/**
	 * Enqueues the front-end assets only when the rendered form contains an advanced
	 * field type. Hooked to `boldform_form_output`; returns the HTML unchanged.
	 *
	 * @param string $html        Rendered form HTML.
	 * @param int    $form_id     Form ID.
	 * @param object $form_record Form DB row (has fields_json).
	 * @param array  $settings    Form settings.
	 * @return string
	 */
	public function maybe_enqueue_frontend_assets( $html, $form_id = 0, $form_record = null, $settings = array() ) {
		if ( $this->form_has_types( $form_record, array( 'password_field', 'rich_text', 'date_range', 'nps', 'matrix', 'lookup', 'geolocation' ) ) ) {
			$this->enqueue_frontend_assets( $this->form_has_geolocation_map( $form_record ) );
		}

		return $html;
	}

	/**
	 * Whether the form contains a geolocation field with the map preview enabled.
	 *
	 * @param object|null $form_record Form DB row with a fields_json property.
	 * @return bool
	 */
	private function form_has_geolocation_map( $form_record ): bool {
		if ( ! is_object( $form_record ) || empty( $form_record->fields_json ) ) {
			return false;
		}

		$decoded = json_decode( (string) $form_record->fields_json, true );

		if ( ! is_array( $decoded ) || empty( $decoded['rows'] ) ) {
			return false;
		}

		foreach ( $decoded['rows'] as $row ) {
			foreach ( $row['columns'] ?? array() as $col ) {
				foreach ( $col['fields'] ?? array() as $field ) {
					if ( is_array( $field )
						&& 'geolocation' === ( $field['type'] ?? '' )
						&& ! empty( $field['geo_show_map'] )
					) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Whether a form's stored layout contains any of the given field types.
	 *
	 * @param object|null         $form_record Form DB row with a fields_json property.
	 * @param array<int, string>  $types       Field type slugs to look for.
	 * @return bool
	 */
	private function form_has_types( $form_record, array $types ): bool {
		if ( ! is_object( $form_record ) || empty( $form_record->fields_json ) ) {
			return false;
		}

		$decoded = json_decode( (string) $form_record->fields_json, true );

		if ( ! is_array( $decoded ) || empty( $decoded['rows'] ) ) {
			return false;
		}

		foreach ( $decoded['rows'] as $row ) {
			foreach ( $row['columns'] ?? array() as $col ) {
				foreach ( $col['fields'] ?? array() as $field ) {
					if ( is_array( $field ) && in_array( $field['type'] ?? '', $types, true ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	public function enqueue_builder_assets(): void {
		$base_url = plugin_dir_url( __FILE__ ) . 'assets/';
		// Only the builder CSS is needed: Core's builder.js renders and wires every
		// advanced-field preview/settings panel itself, so there is no Extended builder JS.
		wp_enqueue_style(
			'boldform-ext-advanced-fields',
			$base_url . 'advanced-fields.css',
			array(),
			BOLDFORM_EXT_VERSION
		);
	}
}
