<?php
/**
 * Gutenberg block integration.
 *
 * @package BoldForm
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and renders the BoldForm block.
 */
class BoldForm_Block {

	/**
	 * Main plugin instance.
	 *
	 * @var BoldForm
	 */
	private $plugin;

	/**
	 * Constructor.
	 *
	 * @param BoldForm $plugin Main plugin instance.
	 */
	public function __construct( $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Registers the block and editor script.
	 *
	 * @return void
	 */
	public function register_block() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		wp_register_script(
			'boldform-block-editor',
			BOLDFORM_URL . 'assets/js/block-form.js',
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-i18n', 'wp-server-side-render' ),
			BOLDFORM_VERSION,
			true
		);

		if ( $this->has_script_translation_files() ) {
			wp_set_script_translations( 'boldform-block-editor', 'boldform', BOLDFORM_PATH . 'languages' );
		}

		// Register the form styles so they can be attached as the block's editor styles
		// below. With apiVersion 3 the editor canvas is iframed (WP 6.3+), and assets
		// enqueued on enqueue_block_editor_assets do NOT reach the iframe — so the
		// server-side-rendered block preview would render unstyled. editor_style_handles
		// loads these inside the iframe. They are editor-only; the front end continues to
		// enqueue 'boldform-frontend' via the shortcode, so front-end output is unchanged.
		if ( ! wp_style_is( 'boldform-frontend', 'registered' ) ) {
			wp_register_style( 'boldform-frontend', BOLDFORM_URL . 'assets/css/frontend.css', array(), BOLDFORM_VERSION );
		}
		if ( ! wp_style_is( 'boldform-flatpickr', 'registered' ) ) {
			wp_register_style( 'boldform-flatpickr', BOLDFORM_URL . 'assets/css/flatpickr.min.css', array(), '4.6.13' );
		}

		// Register the block explicitly to avoid metadata path resolution passing
		// unexpected null values into WordPress core on some environments.
		$block_attributes = array(
			'formId'              => array( 'type' => 'number', 'default' => 0 ),
			'hideLabels'          => array( 'type' => 'boolean', 'default' => false ),
			'hidePlaceholders'    => array( 'type' => 'boolean', 'default' => false ),
			'formMaxWidth'        => array( 'type' => 'string', 'default' => '' ),
			'formPadding'         => array( 'type' => 'string', 'default' => '' ),
			'formBgColor'         => array( 'type' => 'string', 'default' => '' ),
			'formBorderRadius'    => array( 'type' => 'string', 'default' => '' ),
			'formBorderWidth'     => array( 'type' => 'string', 'default' => '' ),
			'formBorderColor'     => array( 'type' => 'string', 'default' => '' ),
			'rowGap'              => array( 'type' => 'string', 'default' => '' ),
			'columnGap'           => array( 'type' => 'string', 'default' => '' ),
			'fieldGap'            => array( 'type' => 'string', 'default' => '' ),
			'labelColor'          => array( 'type' => 'string', 'default' => '' ),
			'labelFontSize'       => array( 'type' => 'string', 'default' => '' ),
			'fieldHeight'         => array( 'type' => 'string', 'default' => '' ),
			'textareaHeight'      => array( 'type' => 'string', 'default' => '' ),
			'fieldPadding'        => array( 'type' => 'string', 'default' => '' ),
			'fieldBgColor'        => array( 'type' => 'string', 'default' => '' ),
			'fieldTextColor'      => array( 'type' => 'string', 'default' => '' ),
			'fieldBorderWidth'    => array( 'type' => 'string', 'default' => '' ),
			'fieldBorderColor'    => array( 'type' => 'string', 'default' => '' ),
			'fieldBorderRadius'   => array( 'type' => 'string', 'default' => '' ),
			'fieldFocusColor'     => array( 'type' => 'string', 'default' => '' ),
			'fieldFocusBgColor'   => array( 'type' => 'string', 'default' => '' ),
			'buttonPadding'       => array( 'type' => 'string', 'default' => '' ),
			'buttonBgColor'       => array( 'type' => 'string', 'default' => '' ),
			'buttonTextColor'     => array( 'type' => 'string', 'default' => '' ),
			'buttonHoverBgColor'  => array( 'type' => 'string', 'default' => '' ),
			'buttonBorderRadius'  => array( 'type' => 'string', 'default' => '' ),
			'buttonFontSize'      => array( 'type' => 'string', 'default' => '' ),
			'buttonFullWidth'     => array( 'type' => 'boolean', 'default' => false ),
			'errorColor'               => array( 'type' => 'string', 'default' => '' ),
			'requiredIndicatorColor'   => array( 'type' => 'string', 'default' => '' ),
		);

		/**
		 * Filter the Gutenberg block attributes for the BoldForm block.
		 *
		 * Extended can add attributes for multi-step styling, payment fields, etc.
		 *
		 * @param array<string, array<string, mixed>> $block_attributes Block attribute definitions.
		 */
		$block_attributes = apply_filters( 'boldform_block_attributes', $block_attributes );

		register_block_type(
			'boldform/form',
			array(
				'api_version'          => 3,
				'editor_script'        => 'boldform-block-editor',
				'editor_style_handles' => array( 'boldform-frontend', 'boldform-flatpickr' ),
				'render_callback'      => array( $this, 'render_block' ),
				'attributes'           => $block_attributes,
				'supports'             => array(
					'html' => false,
				),
			)
		);
	}

	/**
	 * Enqueues editor data for the block dropdown.
	 *
	 * @return void
	 */
	public function enqueue_editor_assets() {
		wp_enqueue_style(
			'boldform-frontend',
			BOLDFORM_URL . 'assets/css/frontend.css',
			array(),
			BOLDFORM_VERSION
		);

		// Load Flatpickr + frontend behaviour so date/time fields render their picker in the
		// server-side-rendered block preview (matching the live frontend).
		if ( ! wp_style_is( 'boldform-flatpickr', 'registered' ) ) {
			wp_register_style( 'boldform-flatpickr', BOLDFORM_URL . 'assets/css/flatpickr.min.css', array(), '4.6.13' );
		}
		if ( ! wp_script_is( 'boldform-flatpickr', 'registered' ) ) {
			wp_register_script( 'boldform-flatpickr', BOLDFORM_URL . 'assets/js/flatpickr.min.js', array(), '4.6.13', true );
		}
		if ( ! wp_script_is( 'boldform-frontend', 'registered' ) ) {
			wp_register_script( 'boldform-frontend', BOLDFORM_URL . 'assets/js/frontend.js', array( 'jquery' ), BOLDFORM_VERSION, true );
		}
		wp_enqueue_style( 'boldform-flatpickr' );
		wp_enqueue_script( 'boldform-flatpickr' );
		wp_enqueue_script( 'boldform-frontend' );
		wp_localize_script(
			'boldform-frontend',
			'boldformFrontend',
			array(
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'ajaxAction'     => 'boldform_submit_form',
				'submittingText' => __( 'Submitting...', 'boldform' ),
				'successText'    => __( 'Form submitted successfully.', 'boldform' ),
				'errorText'      => __( 'Unable to submit the form.', 'boldform' ),
				'invalidEmail'   => __( 'Please enter a valid email address.', 'boldform' ),
			)
		);

		$block_data = array(
			'forms'        => $this->get_form_options(),
			'placeholder'  => __( 'Select a form', 'boldform' ),
			'emptyMessage' => __( 'No published forms found.', 'boldform' ),
			'previewText'  => __( 'Selected form will render on the frontend.', 'boldform' ),
			'builderUrl'   => admin_url( 'admin.php?page=boldform-builder&form_id=' ),
		);

		/**
		 * Filter the data passed to the Gutenberg block editor JS.
		 *
		 * Extended can add panel configs, multi-step options, etc.
		 *
		 * @param array<string, mixed> $block_data Editor data for boldformBlock.
		 */
		$block_data = apply_filters( 'boldform_block_editor_data', $block_data );

		wp_localize_script( 'boldform-block-editor', 'boldformBlock', $block_data );

		/**
		 * Fires after BoldForm block editor assets are enqueued.
		 *
		 * Extended can enqueue additional editor scripts for multi-step controls.
		 */
		do_action( 'boldform_block_editor_enqueue' );
	}

	/**
	 * Renders the dynamic block on the frontend.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string
	 */
	public function render_block( $attributes ) {
		$form_id = isset( $attributes['formId'] ) ? absint( $attributes['formId'] ) : 0;

		if ( ! $form_id ) {
			return '';
		}

		$html  = do_shortcode( sprintf( '[boldform id="%d"]', $form_id ) );
		$style = $this->build_block_inline_style( $attributes );

		// Build CSS classes for display overrides.
		$classes = array( 'boldform-block-wrap' );
		if ( ! empty( $attributes['hideLabels'] ) ) {
			$classes[] = 'boldform-hide-labels';
		}
		if ( ! empty( $attributes['hidePlaceholders'] ) ) {
			$classes[] = 'boldform-hide-ph-yes';
		}

		$needs_wrap = $style || count( $classes ) > 1;

		if ( $needs_wrap ) {
			// $html is the fully pre-escaped output of render_shortcode() via do_shortcode().
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			return '<div class="' . esc_attr( implode( ' ', $classes ) ) . '"' . ( $style ? ' style="' . esc_attr( $style ) . '"' : '' ) . '>' . $html . '</div>';
		}

		// $html is the fully pre-escaped output of render_shortcode() via do_shortcode().
		return $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Builds inline CSS custom properties from block attributes.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string
	 */
	private function build_block_inline_style( $attributes ) {
		$map = array(
			'formMaxWidth'      => '--bfb-form-max-width',
			'formPadding'       => '--bfb-form-padding',
			'formBgColor'       => '--bfb-form-bg',
			'formBorderRadius'  => '--bfb-form-radius',
			'formBorderWidth'   => '--bfb-form-border-width',
			'formBorderColor'   => '--bfb-form-border-color',
			'rowGap'            => '--bfb-row-gap',
			'columnGap'         => '--bfb-col-gap',
			'fieldGap'          => '--bfb-field-gap',
			'labelColor'        => '--bfb-label-color',
			'labelFontSize'     => '--bfb-label-font-size',
			'fieldHeight'       => '--bfb-field-height',
			'textareaHeight'    => '--bfb-textarea-height',
			'fieldPadding'      => '--bfb-field-padding',
			'fieldBgColor'      => '--bfb-field-bg',
			'fieldTextColor'    => '--bfb-field-text',
			'fieldBorderWidth'  => '--bfb-field-border-width',
			'fieldBorderColor'  => '--bfb-field-border-color',
			'fieldBorderRadius' => '--bfb-field-radius',
			'fieldFocusColor'   => '--bfb-focus-color',
			'fieldFocusBgColor' => '--bfb-focus-bg',
			'buttonPadding'     => '--bfb-btn-padding',
			'buttonBgColor'     => '--bfb-btn-bg',
			'buttonTextColor'   => '--bfb-btn-text',
			'buttonHoverBgColor'=> '--bfb-btn-hover-bg',
			'buttonBorderRadius'=> '--bfb-btn-radius',
			'buttonFontSize'    => '--bfb-btn-font-size',
			'errorColor'             => '--bfb-error-color',
			'requiredIndicatorColor' => '--bfb-required-color',
		);

		$vars = array();

		foreach ( $map as $attr => $var ) {
			if ( ! empty( $attributes[ $attr ] ) ) {
				// Strip characters that could terminate this declaration and inject
				// extra CSS properties into the shared inline style attribute. Legitimate
				// color/length values never contain ; { or }.
				$value  = str_replace( array( ';', '{', '}' ), '', sanitize_text_field( (string) $attributes[ $attr ] ) );
				$vars[] = $var . ':' . $value;
			}
		}

		if ( ! empty( $attributes['buttonFullWidth'] ) ) {
			$vars[] = '--bfb-btn-width:100%';
		}

		return implode( ';', $vars );
	}

	/**
	 * Returns published forms for the block dropdown.
	 *
	 * @return array<int, array<string, string|int>>
	 */
	private function get_form_options() {
		global $wpdb;

		$table_name = $this->plugin->get_forms_table_name();
		$cache_key  = 'boldform_block_form_options';
		$forms      = wp_cache_get( $cache_key, 'boldform' );
		$options    = array();
		$safe_table = esc_sql( $table_name );

		if ( false === $forms ) {
			$forms = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->prepare(
					"SELECT id, title FROM `{$safe_table}` WHERE status = %s ORDER BY title ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					'publish'
				)
			);
			wp_cache_set( $cache_key, $forms, 'boldform', MINUTE_IN_SECONDS );
		}

		foreach ( $forms as $form ) {
			$options[] = array(
				'value' => (int) $form->id,
				/* translators: %d: form ID number */
				'label' => $form->title ? (string) $form->title : sprintf( __( 'Form #%d', 'boldform' ), (int) $form->id ),
			);
		}

		return $options;
	}

	/**
	 * Determines whether script translation JSON files exist.
	 *
	 * @return bool
	 */
	private function has_script_translation_files() {
		$translation_files = glob( BOLDFORM_PATH . 'languages/*.json' );

		return ! empty( $translation_files );
	}
}
