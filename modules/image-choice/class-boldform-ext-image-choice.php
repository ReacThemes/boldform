<?php
/**
 * Image Choice field module for BoldForm.
 *
 * Registers the `image_choice` field type which presents a visual grid of
 * image-backed options.  Supports radio (single-select) and checkbox
 * (multi-select) interaction modes, a configurable column count (2–6), and an
 * optional text label beneath each image tile.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Image Choice field module.
 */
class BoldForm_Ext_Image_Choice implements BoldForm_Ext_Module_Interface {

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * Allowed column counts.
	 */
	const ALLOWED_COLUMNS = array( 2, 3, 4, 5, 6 );

	/**
	 * Allowed choice types.
	 */
	const ALLOWED_TYPES = array( 'radio', 'checkbox' );

	/**
	 * Constructor.
	 *
	 * @param BoldForm_Ext $ext Extended singleton.
	 */
	public function __construct( $ext ) {
		$this->ext = $ext;
	}

	/**
	 * Whether the image-choice module is active.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return $this->ext->is_module_enabled( 'image_choice' );
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ) {
		$loader->add_action( 'boldform_builder_enqueue_assets', $this, 'enqueue_builder_assets' );
		$loader->add_action( 'wp_enqueue_scripts',              $this, 'maybe_enqueue_frontend_assets' );
		$loader->add_filter( 'boldform_form_output',            $this, 'enqueue_for_rendered_form', 5, 4 );
		$loader->add_action( 'boldform_preview_enqueue_assets', $this, 'enqueue_frontend_assets' );

		// Preserve the selected value(s). Checkbox mode submits an array; Core's
		// generic sanitizer would coerce it to '' (losing the selection), so we
		// own sanitization here and keep an indexed array of option values.
		$loader->add_filter( 'boldform_pre_sanitize_field_value', $this, 'pre_sanitize_value', 10, 3 );
	}

	/**
	 * Sanitizes a submitted image-choice value before Core's generic sanitizer.
	 *
	 * @param mixed  $pre  Null to defer to Core.
	 * @param string $type Field type slug.
	 * @param mixed  $raw  Raw submitted value (string for radio, array for checkbox).
	 * @return mixed Sanitized value, or $pre to defer.
	 */
	public function pre_sanitize_value( $pre, $type, $raw ) {
		if ( 'image_choice' !== $type ) {
			return $pre;
		}

		if ( is_array( $raw ) ) {
			return array_values(
				array_filter(
					array_map(
						static function ( $v ) {
							return sanitize_text_field( (string) $v );
						},
						$raw
					),
					static function ( $v ) {
						return '' !== $v;
					}
				)
			);
		}

		return sanitize_text_field( (string) $raw );
	}

	// =========================================================================
	// Builder assets
	// =========================================================================

	/**
	 * Enqueue builder-side CSS for the image-choice canvas preview.
	 *
	 * No builder JS is required — builder.js handles the settings panel for all
	 * Extended field types generically.
	 *
	 * @return void
	 */
	public function enqueue_builder_assets() {
		$base = BOLDFORM_EXT_URL . 'modules/image-choice/assets/';
		$ver  = BOLDFORM_EXT_VERSION;

		wp_enqueue_style(
			'boldform-ext-image-choice-builder',
			$base . 'image-choice-builder.css',
			array(),
			$ver
		);
	}

	// =========================================================================
	// Frontend assets
	// =========================================================================

	/**
	 * Enqueues on `wp_enqueue_scripts`, but only if this page is expected to show
	 * a form.
	 *
	 * These two files used to load on every page of the site, form or not. The
	 * early check answers the question from the post WordPress already queried, so
	 * on a real form page the stylesheet still lands in the document head; where it
	 * cannot tell, `enqueue_for_rendered_form()` catches the form as it renders.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public function maybe_enqueue_frontend_assets() {
		if ( function_exists( 'boldform_ext_page_may_have_form' ) && ! boldform_ext_page_may_have_form() ) {
			return;
		}

		$this->enqueue_frontend_assets();
	}

	/**
	 * Enqueues while a form containing an image-choice field is being rendered.
	 *
	 * Hooked to `boldform_form_output`; returns the HTML untouched. This is the
	 * fallback for a form printed by a theme template, which the early check above
	 * cannot see. Assets enqueued here print in the footer.
	 *
	 * @since 1.1.6
	 *
	 * @param string      $html        Rendered form HTML.
	 * @param int         $form_id     Form ID.
	 * @param object|null $form_record Form DB row.
	 * @param array       $settings    Form settings.
	 * @return string
	 */
	public function enqueue_for_rendered_form( $html, $form_id = 0, $form_record = null, $settings = array() ) {
		if ( false !== strpos( (string) $html, 'bf-image-choice' ) ) {
			$this->enqueue_frontend_assets();
		}

		return $html;
	}

	/**
	 * Enqueue frontend CSS + JS for image-choice interactivity.
	 *
	 * @return void
	 */
	public function enqueue_frontend_assets() {
		$base = BOLDFORM_EXT_URL . 'modules/image-choice/assets/';
		$ver  = BOLDFORM_EXT_VERSION;

		wp_enqueue_style(
			'boldform-ext-image-choice-frontend',
			$base . 'image-choice-frontend.css',
			array(),
			$ver
		);

		wp_enqueue_script(
			'boldform-ext-image-choice-frontend',
			$base . 'image-choice-frontend.js',
			array( 'jquery', 'boldform-frontend' ),
			$ver,
			true
		);
	}

	// =========================================================================
	// Static helpers (called from boldform.php global hooks)
	// =========================================================================

	/**
	 * Sanitise and return a normalised array of image-choice options from raw
	 * field data.
	 *
	 * Each element of $raw_opts must be an associative array with the keys
	 * `label`, `value`, and `image_url`.
	 *
	 * @param mixed $raw_opts Raw value from the field array.
	 * @return array<int, array{label:string,value:string,image_url:string}>
	 */
	public static function sanitize_options( $raw_opts ) {
		if ( ! is_array( $raw_opts ) ) {
			if ( is_string( $raw_opts ) ) {
				$decoded  = json_decode( $raw_opts, true );
				$raw_opts = is_array( $decoded ) ? $decoded : array();
			} else {
				$raw_opts = array();
			}
		}

		$opts = array();
		foreach ( $raw_opts as $opt ) {
			if ( ! is_array( $opt ) ) {
				continue;
			}
			$opts[] = array(
				'label'     => isset( $opt['label'] )     ? sanitize_text_field( (string) $opt['label'] )    : '',
				'value'     => isset( $opt['value'] )     ? sanitize_text_field( (string) $opt['value'] )    : '',
				'image_url' => isset( $opt['image_url'] ) ? esc_url_raw( (string) $opt['image_url'] )        : '',
			);
		}

		return $opts;
	}

	/**
	 * Render the image-choice field control HTML.
	 *
	 * Called from the `boldform_field_control_html` filter registered in
	 * boldform.php.
	 *
	 * @param string               $field_name Input name attribute (already prefixed, e.g. "boldform_bf_xxx").
	 * @param array<string, mixed> $field      Full field definition.
	 * @return string  Escaped HTML string.
	 */
	public static function render_control( $field_name, $field ) {
		// --- Configuration -------------------------------------------------------
		$raw_opts = isset( $field['image_choice_options'] ) ? $field['image_choice_options'] : array();

		if ( is_string( $raw_opts ) ) {
			$decoded  = json_decode( $raw_opts, true );
			$raw_opts = is_array( $decoded ) ? $decoded : array();
		}

		$options    = self::sanitize_options( $raw_opts );

		// Fall back to starter options when none are configured, so the field never renders an
		// empty container. Mirrors the builder's normalizeField + canvas defaults, keeping the
		// front end consistent with the builder for forms saved with no options.
		if ( empty( $options ) ) {
			$options = array(
				array( 'label' => __( 'Option 1', 'boldform' ), 'value' => __( 'Option 1', 'boldform' ), 'image_url' => '' ),
				array( 'label' => __( 'Option 2', 'boldform' ), 'value' => __( 'Option 2', 'boldform' ), 'image_url' => '' ),
				array( 'label' => __( 'Option 3', 'boldform' ), 'value' => __( 'Option 3', 'boldform' ), 'image_url' => '' ),
			);
		}

		$type       = ( isset( $field['image_choice_type'] ) && 'checkbox' === $field['image_choice_type'] ) ? 'checkbox' : 'radio';
		$columns    = isset( $field['image_choice_columns'] ) ? (int) $field['image_choice_columns'] : 3;
		$columns    = in_array( $columns, self::ALLOWED_COLUMNS, true ) ? $columns : 3;
		$img_height = isset( $field['image_choice_img_height'] ) ? max( 60, min( 600, (int) $field['image_choice_img_height'] ) ) : 160;
		$default    = isset( $field['default'] ) ? (string) $field['default'] : '';

		// Checkboxes need array notation; radios use a plain name.
		$input_name = ( 'checkbox' === $type ) ? esc_attr( $field_name ) . '[]' : esc_attr( $field_name );

		// --- Build HTML ----------------------------------------------------------
		// Inline CSS custom property so the image height is controlled per-field.
		$html = '<div class="bf-image-choice bf-image-choice--' . $columns . 'col" data-type="' . esc_attr( $type ) . '" style="--bf-ic-img-height:' . $img_height . 'px">';

		foreach ( $options as $opt ) {
			$label     = $opt['label'];
			$value     = $opt['value'];
			$image_url = $opt['image_url'];
			$checked   = ( $value === $default );

			$html .= '<label class="bf-image-choice__item' . ( $checked ? ' is-checked' : '' ) . '">';
			$html .= '<input type="' . esc_attr( $type ) . '" name="' . esc_attr( $input_name ) . '" value="' . esc_attr( $value ) . '"' . ( $checked ? ' checked' : '' ) . '>';

			// Image area.
			$html .= '<span class="bf-image-choice__img-wrap">';
			if ( '' !== $image_url ) {
				$html .= '<img src="' . esc_url( $image_url ) . '" alt="' . esc_attr( $label ) . '" loading="lazy">';
			} else {
				// Fallback for an option with no image set. The icon is drawn via a CSS
				// background SVG (see image-choice-frontend.css) rather than a dashicon,
				// because the dashicons font is not enqueued on the front end — a
				// dashicon glyph would render as an invisible/blank box for visitors.
				$html .= '<span class="bf-image-choice__img-placeholder">'
					. '<span class="bf-image-choice__img-placeholder-icon" aria-hidden="true"></span>'
					. '<span class="bf-image-choice__img-placeholder-text">' . esc_html__( 'No image', 'boldform' ) . '</span>'
					. '</span>';
			}
			$html .= '<span class="bf-image-choice__check">&#10003;</span>';
			$html .= '</span>';

			if ( '' !== $label ) {
				$html .= '<span class="bf-image-choice__label">' . esc_html( $label ) . '</span>';
			}

			$html .= '</label>';
		}

		$html .= '</div>';

		return $html;
	}
}
