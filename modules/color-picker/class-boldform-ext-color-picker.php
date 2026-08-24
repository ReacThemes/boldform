<?php
/**
 * Color Picker field module for BoldForm.
 *
 * Registers the `color` field type: a colour picker built on WordPress's bundled
 * `wp-color-picker` (Iris) widget — a swatch button that opens a hue map, hex
 * input, and a row of preset swatches. The chosen value is stored as a `#rrggbb`
 * hex string. No external/CDN dependency (Iris ships with WordPress).
 *
 * Extended-only by design — needs zero Core changes:
 *  - Frontend: renders a plain `<input type="text">` that {@see color-picker.js}
 *    upgrades to the Iris widget on load. The text input passes Core's field
 *    `wp_kses()` intact, and Iris builds its markup at runtime (after kses), so
 *    no widget HTML is ever filtered. Assets load only when a form has a colour
 *    field (via `boldform_form_output`) or in an editor preview (via
 *    `boldform_preview_enqueue_assets`), mirroring the advanced-fields module.
 *  - Builder: needs NO Core change — Core's generic field fallback renders
 *    `<input type="{type}">`, and because the slug is literally `color` that
 *    already yields a native swatch preview on the canvas; the field's initial
 *    colour reuses the builder's generic "Default Value" input, so there are no
 *    extra per-field keys to persist. (Preset swatches are baked into Extended here,
 *    not builder-configurable — see DEFAULT_PALETTE.)
 *  - Admin entry view: shows the stored hex string (e.g. `#0f766e`) via Core's
 *    default escaped-text rendering — no custom markup, which also sidesteps the
 *    strict admin-entry `wp_kses` allow-list (no inline `style` on a `span`).
 *
 * The value is validated and re-sanitised server-side with `sanitize_hex_color()`
 * so a spoofed submission can never store anything but a valid hex colour (or an
 * empty string).
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Color Picker field module.
 */
class BoldForm_Ext_Color_Picker implements BoldForm_Ext_Module_Interface {

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * Fallback colour used when no valid default is configured.
	 */
	const DEFAULT_COLOR = '#0f766e';

	/**
	 * Preset swatches offered under the picker. Baked into Extended (not builder-
	 * configurable in this native-first build): brand teal plus a balanced
	 * general-purpose set. Passed to Iris as its `palettes` option.
	 *
	 * @var string[]
	 */
	const DEFAULT_PALETTE = array(
		'#0f766e',
		'#2563eb',
		'#16a34a',
		'#eab308',
		'#f97316',
		'#dc2626',
		'#7c3aed',
		'#0f172a',
		'#64748b',
		'#ffffff',
	);

	/**
	 * Constructor.
	 *
	 * @param BoldForm_Ext $ext Extended singleton.
	 */
	public function __construct( $ext ) {
		$this->ext = $ext;
	}

	/**
	 * Whether the Color Picker module is active (respects the Features toggle).
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return $this->ext->is_module_enabled( 'color_picker' );
	}

	/**
	 * Register WordPress hooks.
	 *
	 * The builder-palette entry and the save-time allowlist entry are registered
	 * unconditionally in boldform.php (the allowlist stays permissive so a
	 * form already using a colour field is never stripped if this feature is later
	 * toggled off). This module owns only the render / validate / sanitise
	 * behaviour, which runs only while the feature is enabled.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ) {
		// Render the colour input (upgraded to the wp-color-picker widget) on the frontend.
		$loader->add_filter( 'boldform_field_control_html', $this, 'render_field_control', 10, 4 );

		// Reject a submitted value that is not a valid hex colour.
		$loader->add_filter( 'boldform_validate_field', $this, 'validate_field', 10, 4 );

		// Own sanitisation so only a clean hex colour (or '') is ever stored.
		$loader->add_filter( 'boldform_pre_sanitize_field_value', $this, 'pre_sanitize_value', 10, 3 );

		// Enqueue the wp-color-picker assets only when the rendered form has a colour field.
		$loader->add_filter( 'boldform_form_output', $this, 'maybe_enqueue_frontend_assets', 20, 4 );

		// Editor/preview render contexts (block SSR, Elementor) enqueue unconditionally.
		$loader->add_action( 'boldform_preview_enqueue_assets', $this, 'enqueue_frontend_assets' );

		// Builder canvas: tidy the generic native-colour preview into a swatch.
		$loader->add_action( 'boldform_builder_enqueue_assets', $this, 'enqueue_builder_assets' );
	}

	// =========================================================================
	// Frontend rendering
	// =========================================================================

	/**
	 * Render the colour field control on the frontend.
	 *
	 * Emits a plain `<input type="text">` that {@see color-picker.js} upgrades into
	 * the wp-color-picker (Iris) widget on load. The text input (with its `class`,
	 * `value`, `data-*` and `aria-label`) passes Core's field `wp_kses()` intact,
	 * and Iris builds the swatch/palette markup at runtime — after kses — so no
	 * widget markup is ever filtered. If the script fails to load the field
	 * degrades to a text box that still submits a hex value.
	 *
	 * @param string $html       Existing HTML (empty unless another filter set it).
	 * @param string $type       Field type slug.
	 * @param string $field_name Input name attribute.
	 * @param array  $field      Full field config array.
	 * @return string
	 */
	public function render_field_control( $html, $type, $field_name, $field ) {
		if ( 'color' !== $type ) {
			return $html;
		}

		$default = $this->normalize_color( isset( $field['default_value'] ) ? $field['default_value'] : '' );
		if ( '' === $default ) {
			$default = self::DEFAULT_COLOR;
		}

		$required = ! empty( $field['required'] ) ? ' required' : '';
		$input_id = 'bf-color-' . preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $field['id'] ?? '' ) );
		$label    = ! empty( $field['label'] ) ? (string) $field['label'] : __( 'Colour', 'boldform' );
		$palette  = wp_json_encode( self::DEFAULT_PALETTE );

		// NOTE: intentionally NO `data-default-color` — jQuery UI's widget factory
		// would auto-map it onto wpColorPicker's `defaultColor` option, which makes
		// the reset control a "Default" (reset-to-default) button. Omitting it gives
		// the expected "Clear" button (empties the field); the initial colour still
		// comes from the input's `value`.
		return '<input type="text" name="' . esc_attr( $field_name ) . '" id="' . esc_attr( $input_id ) . '"'
			. ' value="' . esc_attr( $default ) . '"'
			. ' class="boldform-form__input bf-color-field"'
			. ' data-bf-palette="' . esc_attr( (string) $palette ) . '"'
			. ' aria-label="' . esc_attr( $label ) . '"'
			. ' autocomplete="off"'
			. $required . '>';
	}

	// =========================================================================
	// Assets
	// =========================================================================

	/**
	 * Enqueue the wp-color-picker (Iris) engine plus this module's init script and
	 * scoped styles. WordPress bundles Iris, so nothing loads from a CDN.
	 *
	 * IMPORTANT: core registers the `iris` + `wp-color-picker` handles ONLY inside
	 * wp-admin (script-loader.php gates them behind `is_admin()`), so on the public
	 * form they are unregistered and `wp_enqueue_script('wp-color-picker')` would
	 * print nothing. We therefore register the very same core files ourselves (no
	 * copies, no CDN) before enqueueing. `color-picker.min.js` (WP 5.5+) resolves
	 * its button labels through `wp.i18n`, so `wp-i18n` is a dependency.
	 *
	 * @return void
	 */
	public function enqueue_frontend_assets() {
		$base_url = plugin_dir_url( __FILE__ ) . 'assets/';

		if ( ! wp_script_is( 'wp-color-picker', 'registered' ) ) {
			$wp_version = get_bloginfo( 'version' );

			wp_register_style(
				'wp-color-picker',
				admin_url( 'css/color-picker.min.css' ),
				array(),
				$wp_version
			);
			wp_register_script(
				'iris',
				admin_url( 'js/iris.min.js' ),
				array( 'jquery-ui-draggable', 'jquery-ui-slider', 'jquery-touch-punch' ),
				'1.1.1',
				true
			);
			wp_register_script(
				'wp-color-picker',
				admin_url( 'js/color-picker.min.js' ),
				array( 'iris', 'wp-i18n' ),
				$wp_version,
				true
			);
		}

		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );

		wp_enqueue_style(
			'boldform-ext-color-picker',
			$base_url . 'color-picker.css',
			array( 'wp-color-picker' ),
			BOLDFORM_EXT_VERSION
		);
		wp_enqueue_script(
			'boldform-ext-color-picker',
			$base_url . 'color-picker.js',
			array( 'jquery', 'wp-color-picker' ),
			BOLDFORM_EXT_VERSION,
			true
		);
	}

	/**
	 * Enqueue builder-side styles that turn Core's generic native-colour canvas
	 * preview into a tidy compact swatch. Without this the `<input type="color">`
	 * that Core's generic field fallback renders inherits the canvas's full-width
	 * input rule and shows as a stretched bar. Builder JS is intentionally NOT
	 * shipped (that would be the "A-full" builder-integrated tier).
	 *
	 * @return void
	 */
	public function enqueue_builder_assets() {
		wp_enqueue_style(
			'boldform-ext-color-picker-builder',
			plugin_dir_url( __FILE__ ) . 'assets/color-picker-builder.css',
			array(),
			BOLDFORM_EXT_VERSION
		);
	}

	/**
	 * Enqueue the colour-picker assets only when the rendered form actually
	 * contains a colour field. Hooked to `boldform_form_output`; returns the HTML
	 * unchanged.
	 *
	 * @param string $html        Rendered form HTML.
	 * @param int    $form_id     Form ID.
	 * @param object $form_record Form DB row (has fields_json).
	 * @param array  $settings    Form settings.
	 * @return string
	 */
	public function maybe_enqueue_frontend_assets( $html, $form_id = 0, $form_record = null, $settings = array() ) {
		if ( $this->form_has_color( $form_record ) ) {
			$this->enqueue_frontend_assets();
		}

		return $html;
	}

	/**
	 * Whether a form's stored layout contains at least one `color` field.
	 *
	 * @param object|null $form_record Form DB row with a fields_json property.
	 * @return bool
	 */
	private function form_has_color( $form_record ) {
		if ( ! is_object( $form_record ) || empty( $form_record->fields_json ) ) {
			return false;
		}

		$decoded = json_decode( (string) $form_record->fields_json, true );

		if ( ! is_array( $decoded ) || empty( $decoded['rows'] ) ) {
			return false;
		}

		foreach ( $decoded['rows'] as $row ) {
			foreach ( ( $row['columns'] ?? array() ) as $col ) {
				foreach ( ( $col['fields'] ?? array() ) as $field ) {
					if ( is_array( $field ) && 'color' === ( $field['type'] ?? '' ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	// =========================================================================
	// Validation & sanitisation
	// =========================================================================

	/**
	 * Reject a submitted colour value that is not a valid hex colour.
	 *
	 * A native color input always submits a valid `#rrggbb` value, so this only
	 * trips on a hand-crafted/spoofed request.
	 *
	 * @param string $error   Existing error (passed through if already set).
	 * @param mixed  $value   Submitted value.
	 * @param array  $field   Field config.
	 * @param array  $request Full request array.
	 * @return string Error message or empty string.
	 */
	public function validate_field( $error, $value, $field, $request ) {
		if ( '' !== $error ) {
			return $error;
		}

		$type = isset( $field['type'] ) ? $field['type'] : '';
		if ( 'color' === $type && '' !== (string) $value ) {
			if ( '' === $this->normalize_color( $value ) ) {
				return __( 'Please choose a valid colour.', 'boldform' );
			}
		}

		return $error;
	}

	/**
	 * Pre-sanitise short-circuit: own sanitisation for the `color` type so only a
	 * valid hex colour (or an empty string) is ever stored, regardless of what was
	 * posted. Defers every other type to Core.
	 *
	 * @param mixed  $pre  Null to defer to Core.
	 * @param string $type Field type slug.
	 * @param mixed  $raw  Raw posted value.
	 * @return mixed Sanitised value, or $pre to defer.
	 */
	public function pre_sanitize_value( $pre, $type, $raw ) {
		if ( 'color' !== $type ) {
			return $pre;
		}
		return $this->normalize_color( $raw );
	}

	// =========================================================================
	// Helpers
	// =========================================================================

	/**
	 * Coerce any value to a safe `#rrggbb`/`#rgb` hex colour, or '' if invalid.
	 *
	 * Wraps core `sanitize_hex_color()` (which returns null for an invalid or
	 * empty value) into a plain-string contract.
	 *
	 * @param mixed $value Raw value.
	 * @return string Valid hex colour, or empty string.
	 */
	private function normalize_color( $value ) {
		$clean = sanitize_hex_color( is_string( $value ) ? trim( $value ) : '' );
		return null === $clean ? '' : $clean;
	}
}
