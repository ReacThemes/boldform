<?php
/**
 * Multi-page forms feature module.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Implements multi-page (step) form functionality.
 */
class BoldForm_Ext_Multi_Page implements BoldForm_Ext_Module_Interface {

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext|null
	 */
	private $ext;

	/**
	 * Constructor.
	 *
	 * @param BoldForm_Ext|null $ext Extended plugin instance (null for standalone filter usage).
	 */
	public function __construct( $ext = null ) {
		$this->ext = $ext;
	}

	/**
	 * Whether the multi-page module is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		if ( null === $this->ext ) {
			return true;
		}
		return $this->ext->is_module_enabled( 'multi_page' );
	}

	/**
	 * Registers all module hooks.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ) {
		// All hooks are registered in boldform.php at file load time
		// to guarantee they're available before admin_menu and shortcode rendering.
	}

	/**
	 * Adds page_break to the list of allowed field types (for AJAX save).
	 *
	 * @param array<int, string> $types Array of allowed type keys.
	 * @return array<int, string>
	 */
	public function add_page_break_type( $types ) {
		$types[] = 'page_break';
		return $types;
	}

	/**
	 * Adds page_break to the PHP field library so it appears in the builder sidebar.
	 *
	 * @param array<string, array<string, string>> $library Field library items.
	 * @return array<string, array<string, string>>
	 */
	public function add_page_break_to_library( $library ) {
		$library['page_break'] = array(
			'label' => __( 'Page Break', 'boldform' ),
			'icon'  => 'dashicons-layout',
			'group' => 'extended',
		);
		return $library;
	}

	/**
	 * Adds a "Extended Fields" group heading to the builder sidebar.
	 *
	 * @param array<string, string> $groups Group key => label pairs.
	 * @return array<string, string>
	 */
	public function add_ext_field_group( $groups ) {
		$groups['extended'] = __( 'Advanced Fields', 'boldform' );
		return $groups;
	}

	/**
	 * Registers frontend assets (JS + CSS).
	 *
	 * Assets are registered but not yet enqueued; they're only enqueued
	 * if a multi-page form is actually present (in wrap_form_output).
	 *
	 * @return void
	 */
	public function register_assets() {
		wp_register_style(
			'boldform-ext-multi-page',
			BOLDFORM_EXT_URL . 'modules/multi-page/assets/multi-page.css',
			array( 'boldform-frontend' ),
			BOLDFORM_EXT_VERSION
		);

		wp_register_script(
			'boldform-ext-multi-page',
			BOLDFORM_EXT_URL . 'modules/multi-page/assets/multi-page.js',
			array( 'jquery', 'boldform-frontend' ),
			BOLDFORM_EXT_VERSION,
			true
		);

		wp_localize_script(
			'boldform-ext-multi-page',
			'boldformExtMultiPage',
			array(
				'nextText'  => __( 'Next', 'boldform' ),
				'prevText'  => __( 'Previous', 'boldform' ),
				/* translators: %1$s: current step number. %2$s: total number of steps. */
				'stepText'  => __( 'Step %1$s of %2$s', 'boldform' ),
				'errorText' => __( 'Please fix the errors above before continuing.', 'boldform' ),
				'requiredText' => __( 'This field is required.', 'boldform' ),
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			)
		);
	}

	/**
	 * Main hook: wraps form HTML with step UI when page_break fields exist.
	 *
	 * @param string                 $html         Rendered form HTML from Core.
	 * @param int                    $form_id      Form ID.
	 * @param object                 $form_record  Form DB row.
	 * @param array<string, mixed>   $settings     Form settings.
	 * @return string Wrapped or original HTML.
	 */
	public function wrap_form_output( $html, $form_id, $form_record, $settings ) {
		if ( false === strpos( $html, '<!--boldform-page-break-->' ) ) {
			return $html;
		}

		// Inside a page-builder editor preview (Gutenberg ServerSideRender or the
		// Elementor editor) the step JS does not run reliably (Gutenberg's api_v3
		// iframe loads styles but not scripts), so the form is rendered as a
		// STATIC frozen "step 1" preview: the step chrome (progress bar, counter,
		// Next/Prev) renders so it's clearly a multi-step form, but the buttons
		// don't function and the submit is hidden via the --preview CSS modifier
		// (mirrors the front-end step-1 state). $is_preview also gates the step
		// JS enqueue below so Elementor stays static too (consistent across both).
		$is_preview = $this->is_editor_preview();

		$result = $this->split_html_into_pages( $html, $form_record );
		$labels = $result['labels'];
		$pages  = $result['pages'];

		if ( count( $pages ) <= 1 ) {
			return $html;
		}

		// Enqueue assets now that we know a multi-page form is present. The step
		// JS is skipped in editor previews so the chrome stays a static step-1
		// view (the front end still loads + runs it for real stepping).
		wp_enqueue_style( 'boldform-ext-multi-page' );
		if ( ! $is_preview ) {
			wp_enqueue_script( 'boldform-ext-multi-page' );
		}

		// Read multi-step styling from form settings (global, not per-field).
		$form_settings   = is_array( $settings ) ? $settings : array();

		$total           = count( $pages );
		$progress_style  = ! empty( $form_settings['step_progress_style'] ) ? $form_settings['step_progress_style'] : 'bar';
		$next_text       = ! empty( $form_settings['step_next_text'] ) ? $form_settings['step_next_text'] : __( 'Next', 'boldform' );
		$prev_text       = ! empty( $form_settings['step_prev_text'] ) ? $form_settings['step_prev_text'] : __( 'Previous', 'boldform' );
		$btn_color       = ! empty( $form_settings['step_btn_color'] ) ? $form_settings['step_btn_color'] : '';
		$btn_text_color  = ! empty( $form_settings['step_btn_text_color'] ) ? $form_settings['step_btn_text_color'] : '';
		$btn_size        = ! empty( $form_settings['step_btn_size'] ) ? $form_settings['step_btn_size'] : 'medium';
		$btn_radius      = isset( $form_settings['step_btn_radius'] ) && '' !== $form_settings['step_btn_radius'] ? $form_settings['step_btn_radius'] : '';
		$progress_color  = ! empty( $form_settings['step_progress_color'] ) ? $form_settings['step_progress_color'] : '';
		$progress_bg     = ! empty( $form_settings['step_progress_bg_color'] ) ? $form_settings['step_progress_bg_color'] : '';

		$css_vars = '';
		if ( $btn_color ) {
			$css_vars .= '--bp-btn:' . esc_attr( $btn_color ) . ';';
		}
		if ( $btn_text_color ) {
			$css_vars .= '--bp-btn-text:' . esc_attr( $btn_text_color ) . ';';
		}
		if ( $progress_color ) {
			$css_vars .= '--bp-accent:' . esc_attr( $progress_color ) . ';';
		}
		if ( $progress_bg ) {
			$css_vars .= '--bp-track:' . esc_attr( $progress_bg ) . ';';
		}
		if ( '' !== $btn_radius ) {
			$css_vars .= '--bp-btn-radius:' . esc_attr( $btn_radius ) . 'px;';
		}

		$size_class = 'boldform-ext-btn--' . esc_attr( $btn_size );

		// Build the step wrapper HTML that goes INSIDE the form.
		ob_start();
		?>
<div class="boldform-ext-steps boldform-ext-steps--<?php echo esc_attr( $progress_style ); ?><?php echo $is_preview ? ' boldform-ext-steps--preview' : ''; ?>"
	 data-total-steps="<?php echo esc_attr( $total ); ?>"
	 <?php echo $css_vars ? 'style="' . esc_attr( $css_vars ) . '"' : ''; ?>>

	<div class="boldform-ext-steps__header">
		<?php if ( 'bar' === $progress_style ) : ?>
			<div class="boldform-ext-steps__progress"><div class="boldform-ext-steps__progress-bar" style="width:<?php echo esc_attr( round( 100 / $total ) ); ?>%"></div></div>
			<div class="boldform-ext-steps__counter" aria-live="polite">
				<?php
				/* translators: %1$s: current step number. %2$s: total number of steps. */
				printf( esc_html__( 'Step %1$s of %2$s', 'boldform' ), '<span data-current-step>1</span>', esc_html( $total ) );
				?>
				<?php if ( ! empty( $labels[0] ) ) : ?>
					 — <span data-step-title class="boldform-ext-steps__title"><?php echo esc_html( $labels[0] ); ?></span>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php if ( 'steps' === $progress_style ) : ?>
			<div class="boldform-ext-steps__dots">
				<?php for ( $i = 0; $i < $total; $i++ ) : ?>
					<div class="boldform-ext-steps__dot<?php echo 0 === $i ? ' is-active' : ''; ?>" data-step-dot="<?php echo esc_attr( $i + 1 ); ?>">
						<span class="boldform-ext-steps__dot-num"><?php echo esc_html( $i + 1 ); ?></span>
						<?php if ( ! empty( $labels[ $i ] ) ) : ?><span class="boldform-ext-steps__dot-label"><?php echo esc_html( $labels[ $i ] ); ?></span><?php endif; ?>
					</div>
					<?php if ( $i < $total - 1 ) : ?><div class="boldform-ext-steps__connector" data-connector="<?php echo esc_attr( $i + 1 ); ?>"></div><?php endif; ?>
				<?php endfor; ?>
			</div>
		<?php endif; ?>

		<?php if ( 'headings' === $progress_style ) : ?>
			<div class="boldform-ext-steps__headings">
				<?php for ( $i = 0; $i < $total; $i++ ) : ?>
					<div class="boldform-ext-steps__heading<?php echo 0 === $i ? ' is-active' : ''; ?>" data-step-heading="<?php echo esc_attr( $i + 1 ); ?>">
						<span class="boldform-ext-steps__heading-num"><?php echo esc_html( $i + 1 ); ?></span>
						<?php
						/* translators: %d: the step number (e.g. "Step 2"). */
						$bf_step_label = ! empty( $labels[ $i ] ) ? $labels[ $i ] : sprintf( __( 'Step %d', 'boldform' ), $i + 1 );
						?>
						<span class="boldform-ext-steps__heading-text"><?php echo esc_html( $bf_step_label ); ?></span>
					</div>
				<?php endfor; ?>
			</div>
		<?php endif; ?>
	</div>

	<?php foreach ( $pages as $index => $page_content ) : ?>
		<div class="boldform-ext-steps__page<?php echo 0 === $index ? ' is-active' : ''; ?>" data-step="<?php echo esc_attr( $index + 1 ); ?>" data-step-label="<?php echo esc_attr( $labels[ $index ] ?? '' ); ?>">
			<?php echo $page_content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		</div>
	<?php endforeach; ?>

	<div class="boldform-ext-steps__nav">
		<button type="button" class="boldform-ext-steps__prev boldform-ext-btn boldform-ext-btn--secondary <?php echo esc_attr( $size_class ); ?>" style="display:none" data-step-prev>
			<span class="dashicons dashicons-arrow-left-alt2"></span> <?php echo esc_html( $prev_text ); ?>
		</button>
		<button type="button" class="boldform-ext-steps__next boldform-ext-btn <?php echo esc_attr( $size_class ); ?>" data-step-next>
			<?php echo esc_html( $next_text ); ?> <span class="dashicons dashicons-arrow-right-alt2"></span>
		</button>
	</div>
</div>
		<?php
		$step_html = (string) ob_get_clean();

		// Inject step wrapper INSIDE the <form>, replacing the __fields div.
		// Keep everything before __fields (form tag, title, message)
		// and everything after __fields closing </div> (honeypot, hidden inputs, submit, </form>).

		$fields_open  = '<div class="boldform-form__fields">';
		$fields_start = strpos( $html, $fields_open );

		if ( false === $fields_start ) {
			return $html;
		}

		$before_fields = substr( $html, 0, $fields_start );

		// Find the closing </div> of __fields by counting depth.
		$inner_start = $fields_start + strlen( $fields_open );
		$depth       = 1;
		$len         = strlen( $html );
		$search_pos  = $inner_start;
		$fields_end  = $len;

		while ( $search_pos < $len && $depth > 0 ) {
			$next_open  = strpos( $html, '<div', $search_pos );
			$next_close = strpos( $html, '</div>', $search_pos );

			if ( false === $next_close ) {
				break;
			}

			if ( false !== $next_open && $next_open < $next_close ) {
				$depth++;
				$search_pos = $next_open + 4;
			} else {
				$depth--;
				if ( 0 === $depth ) {
					$fields_end = $next_close + 6; // after </div>
				}
				$search_pos = $next_close + 6;
			}
		}

		// Everything after __fields closing </div> — honeypot, hidden inputs, submit button, </form>.
		$after_fields = substr( $html, $fields_end );

		return $before_fields . $step_html . $after_fields;
	}

	/**
	 * Detects a page-builder editor preview, where the form is rendered as a
	 * static "step 1" view (chrome shown, step JS skipped, submit hidden).
	 *
	 * Two contexts:
	 *  - Gutenberg: the block renders via ServerSideRender, which calls the core
	 *    /wp/v2/block-renderer/ REST route. The api_version 3 editor is iframed
	 *    and only copies styles into the iframe — scripts never run there.
	 *  - Elementor: the editor's preview iframe / widget AJAX render runs the
	 *    form before the step JS can initialise, so the chrome half-renders.
	 *
	 * @return bool
	 */
	private function is_editor_preview() {
		$is_preview = false;

		// Gutenberg block-renderer REST request.
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			$route = '';
			if ( isset( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
				$route = (string) $GLOBALS['wp']->query_vars['rest_route'];
			} elseif ( isset( $_SERVER['REQUEST_URI'] ) ) {
				$route = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) );
			}
			if ( false !== strpos( $route, 'block-renderer' ) ) {
				$is_preview = true;
			}
		}

		// Elementor editor (edit mode panel render) or its preview iframe.
		if ( ! $is_preview && class_exists( '\Elementor\Plugin' ) ) {
			$elementor = \Elementor\Plugin::$instance;
			if (
				( isset( $elementor->editor ) && $elementor->editor->is_edit_mode() ) ||
				( isset( $elementor->preview ) && $elementor->preview->is_preview_mode() )
			) {
				$is_preview = true;
			}
		}

		/**
		 * Filters whether multi-page step UI is suppressed for the current render.
		 *
		 * Defaults to true inside a page-builder editor preview (Gutenberg block
		 * renderer or the Elementor editor). Return false to force the step UI on
		 * (e.g. a front end that renders forms over REST).
		 *
		 * @param bool $is_preview Whether this is an editor preview render.
		 */
		return (bool) apply_filters( 'boldform_ext_multi_page_is_editor_preview', $is_preview );
	}

	/**
	 * Splits rendered form HTML into pages using <!--boldform-page-break--> markers
	 * injected by Core's render_field() for page_break fields.
	 *
	 * Also reads page_break field config (step titles, colors, style) from fields_json.
	 *
	 * @param string $html         Rendered form HTML from Core.
	 * @param object $form_record  Form DB row.
	 * @return array{pages: array<int, string>, labels: array<int, string>}
	 */
	private function split_html_into_pages( $html, $form_record ) {
		$fallback = array( 'pages' => array(), 'labels' => array( '' ) );

		// Extract the content between <div class="boldform-form__fields"> and its closing </div>.
		$fields_open  = '<div class="boldform-form__fields">';
		$fields_start = strpos( $html, $fields_open );

		if ( false === $fields_start ) {
			return $fallback;
		}

		$inner_start  = $fields_start + strlen( $fields_open );

		// Find the closing </div> for __fields — it's the one that wraps all rows.
		// Count nested divs to find the matching close.
		$depth   = 1;
		$len     = strlen( $html );
		$search  = $inner_start;
		$inner_end = $len;

		while ( $search < $len && $depth > 0 ) {
			$next_open  = strpos( $html, '<div', $search );
			$next_close = strpos( $html, '</div>', $search );

			if ( false === $next_close ) {
				break;
			}

			if ( false !== $next_open && $next_open < $next_close ) {
				$depth++;
				$search = $next_open + 4;
			} else {
				$depth--;
				if ( 0 === $depth ) {
					$inner_end = $next_close;
				}
				$search = $next_close + 6;
			}
		}

		$fields_inner = substr( $html, $inner_start, $inner_end - $inner_start );

		// Split the fields inner HTML by the page break marker.
		$parts = explode( '<!--boldform-page-break-->', $fields_inner );

		if ( count( $parts ) <= 1 ) {
			return $fallback;
		}

		// Collect step titles from page_break fields in the JSON.
		$page_break_fields = array();

		if ( ! empty( $form_record->fields_json ) ) {
			$structure = json_decode( (string) $form_record->fields_json, true );

			if ( ! empty( $structure['rows'] ) && is_array( $structure['rows'] ) ) {
				foreach ( $structure['rows'] as $row ) {
					if ( empty( $row['columns'] ) || ! is_array( $row['columns'] ) ) {
						continue;
					}
					foreach ( $row['columns'] as $column ) {
						if ( empty( $column['fields'] ) || ! is_array( $column['fields'] ) ) {
							continue;
						}
						foreach ( $column['fields'] as $field ) {
							if ( isset( $field['type'] ) && 'page_break' === $field['type'] ) {
								$page_break_fields[] = $field;
							}
						}
					}
				}
			}
		}

		// Build pages and labels.
		// parts[0] = before first break (page 1, no label)
		// parts[1] = after 1st break (page 2, label from page_break_fields[0])
		// parts[N] = after Nth break (page N+1, label from page_break_fields[N-1])
		$pages  = array();
		$labels = array();

		foreach ( $parts as $i => $part ) {
			// Always add the part — even if whitespace-only, it represents a valid page.
			$pages[] = $part;

			if ( 0 === $i ) {
				// First page — before any page break, no step title.
				$labels[] = '';
			} else {
				// Pages 2+ get label from the corresponding page_break field.
				$pb = isset( $page_break_fields[ $i - 1 ] ) ? $page_break_fields[ $i - 1 ] : array();
				$label = '';
				if ( ! empty( $pb ) ) {
					$label = isset( $pb['step_title'] ) && '' !== $pb['step_title']
						? (string) $pb['step_title']
						: ( isset( $pb['label'] ) ? (string) $pb['label'] : '' );
				}
				$labels[] = $label;
			}
		}

		// Remove leading/trailing empty pages (but keep middle ones).
		// A page with only whitespace at the start means user put page_break as first field.
		while ( count( $pages ) > 1 && '' === trim( $pages[0] ) ) {
			array_shift( $pages );
			array_shift( $labels );
		}
		while ( count( $pages ) > 1 && '' === trim( end( $pages ) ) ) {
			array_pop( $pages );
			array_pop( $labels );
		}

		return array( 'pages' => $pages, 'labels' => $labels );
	}


}
