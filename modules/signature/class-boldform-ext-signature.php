<?php
/**
 * Signature field module for BoldForm.
 *
 * Registers the `signature` field type which renders a canvas-based signature
 * pad on the frontend and stores the captured signature as a base64-encoded PNG
 * in a hidden input, which is then submitted with the form.
 *
 * Extra field attributes:
 *  - sig_pen_color  (hex)  — pen stroke colour, default '#1e293b'
 *  - sig_pen_width  (int)  — stroke width in pixels 1–8, default 2
 *  - sig_bg_color   (hex)  — canvas background colour, default '#ffffff'
 *  - sig_height     (int)  — canvas height in pixels 80–400, default 160
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Signature field module.
 */
class BoldForm_Ext_Signature implements BoldForm_Ext_Module_Interface {

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * Default pen colour.
	 */
	const DEFAULT_PEN_COLOR = '#1e293b';

	/**
	 * Default pen width (px).
	 */
	const DEFAULT_PEN_WIDTH = 2;

	/**
	 * Default background colour.
	 */
	const DEFAULT_BG_COLOR = '#ffffff';

	/**
	 * Default canvas height (px).
	 */
	const DEFAULT_HEIGHT = 160;

	/**
	 * Maximum accepted size (bytes) of the stored signature data URI. Guards
	 * against oversized/garbage payloads bloating the entries table. A typical
	 * signature PNG data URI is well under 100 KB.
	 */
	const MAX_DATA_URI_BYTES = 1500000;

	/**
	 * Constructor.
	 *
	 * @param BoldForm_Ext $ext Extended singleton.
	 */
	public function __construct( $ext ) {
		$this->ext = $ext;
	}

	/**
	 * Whether the signature module is active.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return true;
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ) {
		// Register field in the builder library sidebar.
		$loader->add_filter( 'boldform_field_library', $this, 'register_field_library' );

		// Allow the field type through the save whitelist.
		$loader->add_filter( 'boldform_allowed_field_types', $this, 'register_allowed_types' );

		// Persist extra signature-specific field keys on save.
		$loader->add_filter( 'boldform_field_extra_keys', $this, 'register_extra_keys', 10, 3 );

		// Render the signature canvas HTML on the frontend.
		$loader->add_filter( 'boldform_field_control_html', $this, 'render_field_control', 10, 4 );

		// Enqueue builder-side assets (preview styles, mini init script).
		$loader->add_action( 'boldform_builder_enqueue_assets', $this, 'enqueue_builder_assets' );

		// Enqueue frontend assets (signature pad engine + styles) only when the
		// rendered form actually contains a signature field.
		$loader->add_filter( 'boldform_form_output', $this, 'maybe_enqueue_frontend_assets', 5, 4 );
		$loader->add_action( 'boldform_preview_enqueue_assets', $this, 'enqueue_frontend_assets' );

		// Validate/cap the signature data URI before storage.
		$loader->add_filter( 'boldform_pre_sanitize_field_value', $this, 'pre_sanitize_value', 10, 3 );

		// Render the captured signature as an image in the admin entry view.
		$loader->add_filter( 'boldform_entry_value_admin_html', $this, 'render_admin_value', 10, 3 );
	}

	/**
	 * Render the stored signature as an inline image (plus a download link) on the
	 * admin entry-detail screen. CSV/email/privacy export are untouched — they use
	 * the plain-text boldform_format_field_value filter, which keeps the
	 * "Signature provided" label.
	 *
	 * @param string $html  Current HTML ('' = no extension has handled it).
	 * @param mixed  $value Raw stored value (expected: a data:image data URI).
	 * @param string $type  Field type slug.
	 * @return string  Image markup, or the unchanged $html for non-signature fields.
	 */
	public function render_admin_value( $html, $value, $type ) {
		if ( 'signature' !== $type ) {
			return $html;
		}

		$src = is_string( $value ) ? trim( $value ) : '';

		// Only render a well-formed PNG/JPEG data URI; otherwise defer to default.
		if ( ! preg_match( '#^data:image/(png|jpe?g);base64,[A-Za-z0-9+/]+={0,2}$#', $src ) ) {
			return $html;
		}

		return sprintf(
			'<img src="%1$s" alt="%2$s" class="boldform-ext-signature-thumb" style="max-width:280px;height:auto;border:1px solid #e2e8f0;border-radius:8px;background:#fff;display:block" /><a href="%1$s" download="signature.png" class="boldform-ext-signature-download" style="display:inline-block;margin-top:6px;font-size:12px">%3$s</a>',
			esc_attr( $src ),
			esc_attr__( 'Signature', 'boldform' ),
			esc_html__( 'Download', 'boldform' )
		);
	}

	/**
	 * Sanitizes the signature value: accept only a reasonably-sized PNG/JPEG
	 * base64 data URI; anything else is dropped (stored empty).
	 *
	 * @param mixed  $pre  Null to defer to Core.
	 * @param string $type Field type slug.
	 * @param mixed  $raw  Raw submitted value.
	 * @return mixed Sanitized value, or $pre to defer.
	 */
	public function pre_sanitize_value( $pre, $type, $raw ) {
		if ( 'signature' !== $type ) {
			return $pre;
		}

		$raw = is_string( $raw ) ? trim( $raw ) : '';
		if ( '' === $raw ) {
			return '';
		}

		if ( strlen( $raw ) > self::MAX_DATA_URI_BYTES ) {
			return '';
		}

		if ( ! preg_match( '#^data:image/(png|jpe?g);base64,[A-Za-z0-9+/]+={0,2}$#', $raw ) ) {
			return '';
		}

		return $raw;
	}

	// =========================================================================
	// Field library & type registration
	// =========================================================================

	/**
	 * Add the signature field to the builder field library.
	 *
	 * @param array<string, array<string, string>> $library Existing library entries.
	 * @return array<string, array<string, string>>
	 */
	public function register_field_library( $library ) {
		$library['signature'] = array(
			'label' => __( 'Signature', 'boldform' ),
			'icon'  => 'dashicons-edit',
			'group' => 'extended',
		);

		return $library;
	}

	/**
	 * Whitelist the `signature` field type so it passes the save validation.
	 *
	 * @param array<int, string> $types Allowed field type slugs.
	 * @return array<int, string>
	 */
	public function register_allowed_types( $types ) {
		$types[] = 'signature';

		return $types;
	}

	/**
	 * Persist signature-specific field attributes when the form is saved.
	 *
	 * @param array<string, mixed> $extra      Accumulated extra key => value pairs.
	 * @param array<string, mixed> $field      Raw field data from the AJAX request.
	 * @param string               $field_type Field type slug.
	 * @return array<string, mixed>
	 */
	public function register_extra_keys( $extra, $field, $field_type ) {
		if ( 'signature' !== $field_type ) {
			return $extra;
		}

		// Pen colour — validate as a hex colour; fall back to default.
		$pen_color_raw = isset( $field['sig_pen_color'] ) ? (string) $field['sig_pen_color'] : '';
		$extra['sig_pen_color'] = sanitize_hex_color( $pen_color_raw ) ?: self::DEFAULT_PEN_COLOR;

		// Pen width — integer 1–8.
		$extra['sig_pen_width'] = isset( $field['sig_pen_width'] )
			? max( 1, min( 8, absint( $field['sig_pen_width'] ) ) )
			: self::DEFAULT_PEN_WIDTH;

		// Background colour — validate as hex; fall back to default.
		$bg_color_raw = isset( $field['sig_bg_color'] ) ? (string) $field['sig_bg_color'] : '';
		$extra['sig_bg_color'] = sanitize_hex_color( $bg_color_raw ) ?: self::DEFAULT_BG_COLOR;

		// Canvas height — integer 80–400.
		$extra['sig_height'] = isset( $field['sig_height'] )
			? max( 80, min( 400, absint( $field['sig_height'] ) ) )
			: self::DEFAULT_HEIGHT;

		return $extra;
	}

	// =========================================================================
	// Frontend rendering
	// =========================================================================

	/**
	 * Render the signature pad HTML for the `signature` field type.
	 *
	 * Intercepts the `boldform_field_control_html` filter. When the field type
	 * is not `signature` the original HTML is returned unmodified.
	 *
	 * @param string               $html       Current control HTML (from Core renderer).
	 * @param string               $type       Field type slug.
	 * @param string               $field_name Input `name` attribute value.
	 * @param array<string, mixed> $field      Full field definition array.
	 * @return string  Rendered HTML.
	 */
	public function render_field_control( $html, $type, $field_name, $field ) {
		if ( 'signature' !== $type ) {
			return $html;
		}

		// Resolve config values with fallbacks.
		$pen_color = isset( $field['sig_pen_color'] ) && sanitize_hex_color( $field['sig_pen_color'] )
			? $field['sig_pen_color']
			: self::DEFAULT_PEN_COLOR;

		$pen_width = isset( $field['sig_pen_width'] )
			? max( 1, min( 8, (int) $field['sig_pen_width'] ) )
			: self::DEFAULT_PEN_WIDTH;

		$bg_color = isset( $field['sig_bg_color'] ) && sanitize_hex_color( $field['sig_bg_color'] )
			? $field['sig_bg_color']
			: self::DEFAULT_BG_COLOR;

		$height = isset( $field['sig_height'] )
			? max( 80, min( 400, (int) $field['sig_height'] ) )
			: self::DEFAULT_HEIGHT;

		// Build JSON config for the JS initialiser.
		$config = wp_json_encode(
			array(
				'penColor' => $pen_color,
				'penWidth' => $pen_width,
				'bgColor'  => $bg_color,
				'height'   => $height,
			)
		);

		ob_start();
		?>
		<div class="bf-signature-wrap" data-bf-sig="<?php echo esc_attr( $config ); ?>">
			<canvas class="bf-sig-canvas" width="600" height="<?php echo esc_attr( (string) $height ); ?>"></canvas>
			<input type="hidden" name="<?php echo esc_attr( $field_name ); ?>" class="bf-sig-value">
			<div class="bf-sig-toolbar">
				<button type="button" class="bf-sig-clear"><?php esc_html_e( 'Clear', 'boldform' ); ?></button>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	// =========================================================================
	// Asset enqueuing
	// =========================================================================

	/**
	 * Enqueue builder-side JS and CSS for the signature field preview.
	 *
	 * @return void
	 */
	public function enqueue_builder_assets() {
		$base = BOLDFORM_EXT_URL . 'modules/signature/assets/';
		$ver  = BOLDFORM_EXT_VERSION;

		wp_enqueue_style(
			'boldform-ext-signature-builder',
			$base . 'signature-builder.css',
			array(),
			$ver
		);

		wp_enqueue_script(
			'boldform-ext-signature-builder',
			$base . 'signature-builder.js',
			array( 'jquery', 'boldform-builder' ),
			$ver,
			true
		);
	}

	/**
	 * Enqueue frontend JS and CSS for the live signature pad.
	 *
	 * @return void
	 */
	public function enqueue_frontend_assets() {
		$base = BOLDFORM_EXT_URL . 'modules/signature/assets/';
		$ver  = BOLDFORM_EXT_VERSION;

		wp_enqueue_style(
			'boldform-ext-signature-frontend',
			$base . 'signature-frontend.css',
			array(),
			$ver
		);

		wp_enqueue_script(
			'boldform-ext-signature-frontend',
			$base . 'signature-frontend.js',
			array( 'jquery', 'boldform-frontend' ),
			$ver,
			true
		);
	}

	/**
	 * Enqueues the front-end assets only when the rendered form contains a signature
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
					if ( is_array( $field ) && 'signature' === ( $field['type'] ?? '' ) ) {
						$this->enqueue_frontend_assets();
						return $html;
					}
				}
			}
		}

		return $html;
	}
}
