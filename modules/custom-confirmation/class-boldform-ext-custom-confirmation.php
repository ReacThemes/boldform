<?php
/**
 * Custom Thank-You message module.
 *
 * Lets a form's confirmation message address the visitor with what they just
 * submitted — "Thanks, {field:first_name}, your reference is {entry_id}" —
 * instead of the one fixed sentence everyone sees.
 *
 * ZERO changes to Core. Core already owns the message: it stores the rich
 * `thank_you_message`, renders the editor, and returns the text through
 * `boldform_submission_result` on both the AJAX and no-JavaScript paths. This
 * module fills the picker slot Core renders beside that editor
 * (`.boldform-shortcode-slot`) and resolves the tags on the way out. Nothing new
 * is stored, so there is no migration and no per-form opt-in to manage: a
 * message with no tags in it renders exactly as it always did.
 *
 * @package BoldForm_Ext
 * @since   1.1.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Merge tags in the on-screen confirmation message.
 */
class BoldForm_Ext_Custom_Confirmation implements BoldForm_Ext_Module_Interface {

	/**
	 * Tags withheld from the confirmation.
	 *
	 * Everything else a merge tag can expose is either the visitor's own data or
	 * already public. These three are not, and the confirmation is the one template
	 * whose audience is the PUBLIC rather than the site's staff:
	 *
	 * - `admin_email` would hand a harvestable address to every submitter.
	 * - `admin_link` advertises the admin URL and the entry's ID.
	 * - `ip` is the visitor's own address, but printing it back on the page is a
	 *   surprise with no upside, and it is a needless flag for a privacy review.
	 *
	 * Withheld at RENDER, not merely hidden from the picker — the picker only
	 * governs what is easy to insert, and the message is a free-text field that
	 * anyone can hand-type a tag into.
	 *
	 * @var string[]
	 */
	private const BLOCKED_TAGS = array( 'admin_email', 'admin_link', 'ip' );

	/**
	 * Per-form setting keys, mapped to how each is sanitized on the way in.
	 *
	 * @var array<string, string>
	 */
	private const SETTING_KEYS = array(
		'cty_hide_empty' => 'bool',
	);

	/**
	 * Plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * Constructor.
	 *
	 * @param BoldForm_Ext $ext Plugin instance.
	 */
	public function __construct( $ext ) {
		$this->ext = $ext;
	}

	/**
	 * The shared merge-tag engine.
	 *
	 * @return BoldForm_Ext_Merge_Tags
	 */
	private function tags() {
		return $this->ext->get_merge_tags();
	}

	/**
	 * Whether this feature module is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return $this->ext->is_module_enabled( 'custom_confirmation' );
	}

	/**
	 * Register the hooks that must run whether or not the module is enabled.
	 *
	 * Persistence lives here rather than in register_hooks(), which the plugin only
	 * calls for enabled modules, because a disabled module has to be dormant, not
	 * destructive. Core builds stored settings as array_merge( $core, $extra ) and
	 * $core models no cty_* key, so with this filter absent the next save of any
	 * form would silently drop the stored setting.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_persistent_hooks( BoldForm_Ext_Loader $loader ) {
		$loader->add_filter( 'boldform_form_settings_extra', $this, 'persist_settings', 10, 2 );
	}

	/**
	 * Register hooks. Only called while the module is enabled.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ) {
		$loader->add_action( 'admin_enqueue_scripts', $this, 'enqueue_builder_assets', 20 );

		// Late (20): the message this renders is the one the visitor actually sees, so
		// it must run after any module that REPLACES the message wholesale — payments
		// and entry approval both do. Rendering first would resolve tags in a template
		// that is about to be thrown away, and leave the replacement's own tags raw.
		$loader->add_filter( 'boldform_submission_result', $this, 'render_message', 20, 6 );
	}

	/* ---------------------------------------------------------------------
	 * Settings persistence
	 * ------------------------------------------------------------------- */

	/**
	 * Save and expose this module's settings.
	 *
	 * Core fires this one filter in both directions — with the POST payload when
	 * saving, and with the decoded stored settings when the builder loads. Handling
	 * them identically is what makes it safe: sanitizing is idempotent, and an
	 * absent key is skipped rather than written, so a payload carrying no cty_* data
	 * can never blank a stored value.
	 *
	 * @param array<string, mixed> $extra Extra settings being assembled.
	 * @param array<string, mixed> $data  Save payload, or decoded stored settings.
	 * @return array<string, mixed>
	 */
	public function persist_settings( $extra, $data ) {
		$extra = is_array( $extra ) ? $extra : array();
		$data  = is_array( $data ) ? $data : array();

		foreach ( self::SETTING_KEYS as $key => $type ) {
			if ( ! array_key_exists( $key, $data ) ) {
				continue;
			}

			if ( 'bool' === $type ) {
				$extra[ $key ] = ! empty( $data[ $key ] );
			}
		}

		return $extra;
	}

	/* ---------------------------------------------------------------------
	 * Rendering
	 * ------------------------------------------------------------------- */

	/**
	 * Resolve merge tags in the success message.
	 *
	 * Core hands over the message it is about to return to the browser, on both the
	 * AJAX and no-JavaScript paths, so this one filter covers both. The rendered
	 * result is re-filtered through Core's own wp_kses_post at the boundary before
	 * it is printed, and the engine escapes every interpolated value besides.
	 *
	 * @param array<string, mixed> $result     Result array (success, message, redirect_url, errors).
	 * @param int                  $form_id    Form ID.
	 * @param array                $entry_data Saved entry data.
	 * @param array<string, mixed> $settings   Form settings.
	 * @param int                  $entry_id   Saved entry ID (0 if deferred).
	 * @param array<string, mixed> $request    Raw request payload.
	 * @return array<string, mixed>
	 */
	public function render_message( $result, $form_id, $entry_data, $settings, $entry_id = 0, $request = array() ) {
		unset( $request );

		if ( ! is_array( $result ) || empty( $result['success'] ) ) {
			return $result;
		}

		$message = isset( $result['message'] ) ? (string) $result['message'] : '';

		// Nothing to do for a message with no tags in it — which is every form that
		// has not been given any. Cheaper than a form lookup, and it keeps the
		// untouched path byte-for-byte identical to Core's.
		if ( '' === $message || false === strpos( $message, '{' ) ) {
			return $result;
		}

		// A redirect means the message is never shown; Core still carries one in the
		// result, so rendering it would be work no one sees.
		if ( ! empty( $result['redirect_url'] ) ) {
			return $result;
		}

		$form_record = $this->get_form( (int) $form_id );

		if ( ! $form_record ) {
			return $result;
		}

		$decoded    = $this->tags()->decode_settings( $form_record );
		$entry_data = (array) $entry_data;

		$result['message'] = $this->tags()->render(
			$message,
			array(
				'form_record' => $form_record,
				'entry_data'  => $entry_data,
				'entry_id'    => (int) $entry_id,
				'html'        => true,
				'user_email'  => $this->tags()->detect_submitter_email( $entry_data ),
				'hide_empty'  => ! empty( $decoded['cty_hide_empty'] ),
				'source'      => 'confirmation',
				'blocked'     => self::BLOCKED_TAGS,
			)
		);

		return $result;
	}

	/**
	 * Fetch a form row.
	 *
	 * The result filter passes the form ID rather than the record, and the tags need
	 * the row for {form_title} and the field-name index.
	 *
	 * @param int $form_id Form ID.
	 * @return object|null
	 */
	private function get_form( $form_id ) {
		global $wpdb;

		if ( $form_id <= 0 ) {
			return null;
		}

		$core = $this->ext->get_core();

		if ( ! $core || ! is_callable( array( $core, 'get_forms_table_name' ) ) ) {
			return null;
		}

		$table = esc_sql( $core->get_forms_table_name() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d", $form_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/* ---------------------------------------------------------------------
	 * Builder
	 * ------------------------------------------------------------------- */

	/**
	 * Enqueue the builder assets.
	 *
	 * @return void
	 */
	public function enqueue_builder_assets() {
		if ( ! wp_script_is( 'boldform-builder', 'enqueued' ) ) {
			return;
		}

		$this->tags()->enqueue_builder_assets();

		$css_path = BOLDFORM_EXT_PATH . 'modules/custom-confirmation/assets/custom-confirmation-builder.css';
		$js_path  = BOLDFORM_EXT_PATH . 'modules/custom-confirmation/assets/custom-confirmation-builder.js';

		wp_enqueue_style(
			'boldform-ext-custom-confirmation',
			BOLDFORM_EXT_URL . 'modules/custom-confirmation/assets/custom-confirmation-builder.css',
			array( 'boldform-builder', 'boldform-ext-merge-tags' ),
			file_exists( $css_path ) ? (string) filemtime( $css_path ) : BOLDFORM_EXT_VERSION
		);

		wp_enqueue_script(
			'boldform-ext-custom-confirmation',
			BOLDFORM_EXT_URL . 'modules/custom-confirmation/assets/custom-confirmation-builder.js',
			array( 'jquery', 'boldform-builder', 'boldform-ext-merge-tags' ),
			file_exists( $js_path ) ? (string) filemtime( $js_path ) : BOLDFORM_EXT_VERSION,
			true
		);

		wp_localize_script(
			'boldform-ext-custom-confirmation',
			'boldformCustomConfirmation',
			array(
				'blocked' => self::BLOCKED_TAGS,
				'i18n'    => array(
					'hideEmpty' => __( 'Hide empty fields in {all_fields}', 'boldform' ),
					'hint'      => __( 'Insert a shortcode to greet the visitor with what they submitted.', 'boldform' ),
				),
			)
		);
	}
}
