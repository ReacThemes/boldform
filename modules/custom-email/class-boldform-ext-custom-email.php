<?php
/**
 * Custom Email Editor module.
 *
 * Lets an admin design a custom Subject + HTML body (with merge tags) for the
 * admin-notification and user-confirmation emails, per form. It rides the four
 * override filters BoldForm already exposes on its email handler, so it
 * makes ZERO changes to Core and needs no database migration — every setting is
 * stored inside the form's existing `settings_json`.
 *
 * Per-form opt-in: until a form enables a custom template the filters return the
 * original Core value untouched, so existing forms are completely unaffected.
 *
 * @package BoldForm_Ext
 * @since   1.1.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Custom Email Editor.
 */
class BoldForm_Ext_Custom_Email implements BoldForm_Ext_Module_Interface {

	/**
	 * Per-form setting keys, mapped to how each is sanitized on the way in.
	 *
	 * Drives persistence, defaults, and the builder payload from one place, so the
	 * three can never drift apart. `{which}` is expanded to `admin` / `user`.
	 *
	 * @var array<string, string>
	 */
	private const SETTING_KEYS = array(
		'ce_{which}_enabled'    => 'bool',
		'ce_{which}_subject'    => 'text',
		'ce_{which}_body'       => 'html',
		'ce_{which}_hide_empty' => 'bool',
		'ce_{which}_reply_to'   => 'text',
	);

	/**
	 * The two email blocks this module extends.
	 *
	 * @var string[]
	 */
	private const BLOCKS = array( 'admin', 'user' );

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
		return $this->ext->is_module_enabled( 'custom_email' );
	}

	/**
	 * Register the hooks that must run whether or not the module is enabled.
	 *
	 * Persistence lives here rather than in register_hooks() — which the plugin
	 * only calls for enabled modules — because a disabled module has to be dormant,
	 * not destructive. Core builds stored settings as array_merge( $core, $extra )
	 * and $core models no ce_* key, so with this filter absent the next save of any
	 * form would silently drop every stored template.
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
		// Inject the builder "Emails" controls.
		$loader->add_action( 'admin_enqueue_scripts', $this, 'enqueue_builder_assets', 20 );

		// Override the notification subject/body when a form opts in. The admin
		// filters pass ($value, $form, $entry_data, $entry_id); the user filters
		// add $user_email before $entry_id.
		$loader->add_filter( 'boldform_admin_email_subject', $this, 'filter_admin_subject', 10, 4 );
		$loader->add_filter( 'boldform_admin_email_content', $this, 'filter_admin_content', 10, 4 );
		$loader->add_filter( 'boldform_user_email_subject', $this, 'filter_user_subject', 10, 5 );
		$loader->add_filter( 'boldform_user_email_content', $this, 'filter_user_content', 10, 5 );

		// Reply-To (and any future Cc/Bcc) via the email header filters.
		$loader->add_filter( 'boldform_admin_email_headers', $this, 'filter_admin_headers', 10, 4 );
		$loader->add_filter( 'boldform_user_email_headers', $this, 'filter_user_headers', 10, 5 );
	}

	/* ---------------------------------------------------------------------
	 * Settings persistence (boldform_form_settings_extra)
	 * ------------------------------------------------------------------- */

	/**
	 * Save and expose the custom-email settings.
	 *
	 * Core fires this one filter in both directions — with the POST payload when
	 * saving, and with the decoded stored settings when the builder loads. This
	 * handler deliberately treats them identically: it sanitizes whatever it is
	 * handed and copies across only the keys that are actually present.
	 *
	 * That symmetry is what makes it safe. Sanitizing is idempotent, so re-running
	 * it over already-stored values costs nothing; and because an absent key is
	 * skipped rather than written as '', a payload that carries no ce_* data can
	 * never blank a stored template. There is no save-vs-read marker to get wrong.
	 *
	 * @param array<string, mixed> $extra Extra settings being assembled.
	 * @param array<string, mixed> $data  Save payload, or decoded stored settings.
	 * @return array<string, mixed>
	 */
	public function persist_settings( $extra, $data ) {
		$extra = is_array( $extra ) ? $extra : array();
		$data  = is_array( $data ) ? $data : array();

		foreach ( self::BLOCKS as $which ) {
			foreach ( self::SETTING_KEYS as $template => $type ) {
				$key = str_replace( '{which}', $which, $template );

				if ( ! array_key_exists( $key, $data ) ) {
					continue;
				}

				// A non-scalar is a malformed payload. Casting it would emit an
				// "Array to string conversion" notice and store the literal "Array".
				// Booleans are exempt: ! empty() handles any type safely.
				if ( 'bool' !== $type && ! is_scalar( $data[ $key ] ) ) {
					continue;
				}

				switch ( $type ) {
					case 'bool':
						$extra[ $key ] = ! empty( $data[ $key ] );
						break;
					case 'html':
						$extra[ $key ] = wp_kses_post( (string) $data[ $key ] );
						break;
					default:
						$extra[ $key ] = sanitize_text_field( (string) $data[ $key ] );
						break;
				}
			}
		}

		// Form-level: the field-name index behind {field:…} tags.
		if ( array_key_exists( BoldForm_Ext_Merge_Tags::NAMES_KEY, $data ) ) {
			$extra[ BoldForm_Ext_Merge_Tags::NAMES_KEY ] = $this->tags()->sanitize_field_names( $data[ BoldForm_Ext_Merge_Tags::NAMES_KEY ] );
		}

		return $extra;
	}




	/**
	 * Read the custom-email settings for one email block from a form record.
	 *
	 * The Core email filters pass the full form record, which carries
	 * `settings_json`, so no extra query is needed.
	 *
	 * @param object $form_record Form row.
	 * @param string $which       'admin' or 'user'.
	 * @return array{enabled:bool,subject:string,body:string,hide_empty:bool,reply_to:string}
	 */
	private function get_settings( $form_record, $which ) {
		$decoded = $this->tags()->decode_settings( $form_record );
		$prefix  = 'ce_' . $which . '_';

		return array(
			'enabled'    => ! empty( $decoded[ $prefix . 'enabled' ] ),
			'subject'    => isset( $decoded[ $prefix . 'subject' ] ) ? (string) $decoded[ $prefix . 'subject' ] : '',
			'body'       => isset( $decoded[ $prefix . 'body' ] ) ? (string) $decoded[ $prefix . 'body' ] : '',
			'hide_empty' => ! empty( $decoded[ $prefix . 'hide_empty' ] ),
			'reply_to'   => isset( $decoded[ $prefix . 'reply_to' ] ) ? (string) $decoded[ $prefix . 'reply_to' ] : '',
		);
	}

	/* ---------------------------------------------------------------------
	 * Email filters
	 * ------------------------------------------------------------------- */

	/**
	 * Admin subject override.
	 *
	 * @param string $subject     Default subject.
	 * @param object $form_record Form row.
	 * @param array  $entry_data  Submitted field rows.
	 * @param int    $entry_id    Saved entry ID.
	 * @return string
	 */
	public function filter_admin_subject( $subject, $form_record, $entry_data, $entry_id = 0 ) {
		return $this->maybe_override( $subject, 'admin', 'subject', $form_record, $entry_data, '', false, $entry_id );
	}

	/**
	 * Admin body override.
	 *
	 * @param string $content     Default HTML body.
	 * @param object $form_record Form row.
	 * @param array  $entry_data  Submitted field rows.
	 * @param int    $entry_id    Saved entry ID.
	 * @return string
	 */
	public function filter_admin_content( $content, $form_record, $entry_data, $entry_id = 0 ) {
		return $this->maybe_override( $content, 'admin', 'body', $form_record, $entry_data, '', true, $entry_id );
	}

	/**
	 * User subject override.
	 *
	 * @param string $subject     Default subject.
	 * @param object $form_record Form row.
	 * @param array  $entry_data  Submitted field rows.
	 * @param string $user_email  Detected recipient.
	 * @param int    $entry_id    Saved entry ID.
	 * @return string
	 */
	public function filter_user_subject( $subject, $form_record, $entry_data, $user_email = '', $entry_id = 0 ) {
		return $this->maybe_override( $subject, 'user', 'subject', $form_record, $entry_data, (string) $user_email, false, $entry_id );
	}

	/**
	 * User body override.
	 *
	 * @param string $content     Default HTML body.
	 * @param object $form_record Form row.
	 * @param array  $entry_data  Submitted field rows.
	 * @param string $user_email  Detected recipient.
	 * @param int    $entry_id    Saved entry ID.
	 * @return string
	 */
	public function filter_user_content( $content, $form_record, $entry_data, $user_email = '', $entry_id = 0 ) {
		return $this->maybe_override( $content, 'user', 'body', $form_record, $entry_data, (string) $user_email, true, $entry_id );
	}

	/**
	 * Shared override gate: render the stored template, or hand back Core's default
	 * untouched when this form has not opted in (or left the template blank).
	 *
	 * @param string $default     Core's value.
	 * @param string $which       'admin' or 'user'.
	 * @param string $part        'subject' or 'body'.
	 * @param object $form_record Form row.
	 * @param mixed  $entry_data  Submitted field rows.
	 * @param string $user_email  Recipient, when Core already resolved one.
	 * @param bool   $html        True for a body, false for a subject.
	 * @param int    $entry_id    Saved entry ID.
	 * @return string
	 */
	private function maybe_override( $default, $which, $part, $form_record, $entry_data, $user_email, $html, $entry_id ) {
		$settings = $this->get_settings( $form_record, $which );

		if ( ! $settings['enabled'] || '' === trim( $settings[ $part ] ) ) {
			return $default;
		}

		$entry_data = (array) $entry_data;

		// The admin notification has no recipient of its own to borrow, so resolve
		// {user_email} from the entry the same way Core resolves the confirmation's.
		if ( '' === $user_email ) {
			$user_email = $this->tags()->detect_submitter_email( $entry_data );
		}

		return $this->tags()->render(
			$settings[ $part ],
			array(
				'form_record' => $form_record,
				'entry_data'  => $entry_data,
				'entry_id'    => (int) $entry_id,
				'html'        => (bool) $html,
				'user_email'  => $user_email,
				'hide_empty'  => $settings['hide_empty'],
				'source'      => 'email',
			)
		);
	}



	/* ---------------------------------------------------------------------
	 * Reply-To (email header filters)
	 * ------------------------------------------------------------------- */

	/**
	 * Add a Reply-To header to the admin notification when configured.
	 *
	 * @param array  $headers     wp_mail headers.
	 * @param object $form_record Form row.
	 * @param array  $entry_data  Submitted field rows.
	 * @param int    $entry_id    Saved entry ID.
	 * @return array
	 */
	public function filter_admin_headers( $headers, $form_record, $entry_data, $entry_id = 0 ) {
		return $this->maybe_add_reply_to( (array) $headers, 'admin', $form_record, (array) $entry_data, '', (int) $entry_id );
	}

	/**
	 * Add a Reply-To header to the user confirmation when configured.
	 *
	 * @param array  $headers     wp_mail headers.
	 * @param object $form_record Form row.
	 * @param array  $entry_data  Submitted field rows.
	 * @param string $user_email  Detected recipient.
	 * @param int    $entry_id    Saved entry ID.
	 * @return array
	 */
	public function filter_user_headers( $headers, $form_record, $entry_data, $user_email = '', $entry_id = 0 ) {
		return $this->maybe_add_reply_to( (array) $headers, 'user', $form_record, (array) $entry_data, (string) $user_email, (int) $entry_id );
	}

	/**
	 * Resolve a Reply-To template (which may contain merge tags) and, if it
	 * yields a valid email, append a Reply-To header.
	 *
	 * @param array  $headers     Existing headers.
	 * @param string $which       'admin' or 'user'.
	 * @param object $form_record Form row.
	 * @param array  $entry_data  Submitted field rows.
	 * @param string $user_email  Recipient, when Core already resolved one.
	 * @param int    $entry_id    Saved entry ID.
	 * @return array
	 */
	private function maybe_add_reply_to( array $headers, $which, $form_record, array $entry_data, $user_email, $entry_id ) {
		$settings = $this->get_settings( $form_record, $which );

		if ( ! $settings['enabled'] ) {
			return $headers;
		}

		$reply_to = trim( $settings['reply_to'] );
		if ( '' === $reply_to ) {
			return $headers;
		}

		// Never add a second Reply-To if one is already present.
		foreach ( $headers as $header ) {
			if ( 0 === stripos( (string) $header, 'reply-to:' ) ) {
				return $headers;
			}
		}

		if ( '' === $user_email ) {
			$user_email = $this->tags()->detect_submitter_email( $entry_data );
		}

		$resolved = trim(
			$this->tags()->render(
				$reply_to,
				array(
					'form_record' => $form_record,
					'entry_data'  => $entry_data,
					'entry_id'    => (int) $entry_id,
					'html'        => false,
					'user_email'  => $user_email,
					'source'      => 'email',
				)
			)
		);

		if ( '' !== $resolved && is_email( $resolved ) ) {
			$headers[] = 'Reply-To: ' . sanitize_email( $resolved );
		}

		return $headers;
	}

	/* ---------------------------------------------------------------------
	 * Builder tab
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

		// TinyMCE + Quicktags, so the Email Body gets real Visual/Code tabs. The
		// editors are created client-side via wp.editor.initialize(), because Core
		// renders the settings panel from JS and re-renders it on some changes.
		wp_enqueue_editor();

		// The field-name index, the tag picker and its styles.
		$this->tags()->enqueue_builder_assets();

		$css_path = BOLDFORM_EXT_PATH . 'modules/custom-email/assets/custom-email-builder.css';
		$js_path  = BOLDFORM_EXT_PATH . 'modules/custom-email/assets/custom-email-builder.js';

		wp_enqueue_style(
			'boldform-ext-custom-email',
			BOLDFORM_EXT_URL . 'modules/custom-email/assets/custom-email-builder.css',
			array( 'boldform-builder', 'boldform-ext-merge-tags' ),
			file_exists( $css_path ) ? (string) filemtime( $css_path ) : BOLDFORM_EXT_VERSION
		);

		wp_enqueue_script(
			'boldform-ext-custom-email',
			BOLDFORM_EXT_URL . 'modules/custom-email/assets/custom-email-builder.js',
			array( 'jquery', 'boldform-builder', 'boldform-ext-merge-tags', 'editor', 'quicktags' ),
			file_exists( $js_path ) ? (string) filemtime( $js_path ) : BOLDFORM_EXT_VERSION,
			true
		);

		wp_localize_script( 'boldform-ext-custom-email', 'boldformCustomEmail', $this->builder_data() );
	}

	/**
	 * Data handed to the builder script.
	 *
	 * @return array<string, mixed>
	 */
	private function builder_data() {
		return array(
			'i18n' => array(
				'customize'        => __( 'Customize this email', 'boldform' ),
				'subjectLabel'     => __( 'Subject', 'boldform' ),
				'bodyLabel'        => __( 'Email Body', 'boldform' ),
				'adminSubjectPh'   => __( 'New submission for {form_title}', 'boldform' ),
				'adminBody'        => __( "You received a new submission:\n\n{all_fields}", 'boldform' ),
				'userSubjectPh'    => __( 'We received your {form_title} submission', 'boldform' ),
				'userBody'         => __( "Thank you. We have received your submission:\n\n{all_fields}", 'boldform' ),
				'hideEmpty'        => __( 'Hide empty fields in {all_fields}', 'boldform' ),
				'replyToLabel'     => __( 'Reply-To', 'boldform' ),
				'replyToPh'        => __( 'email address or {user_email}', 'boldform' ),
				'replyToAdminHint' => __( 'Where replies go. Use {user_email} to reply straight to the submitter.', 'boldform' ),
				'replyToUserHint'  => __( 'Where replies go. Leave blank to use the site default.', 'boldform' ),
				'visual'           => __( 'Visual', 'boldform' ),
				'code'             => __( 'Code', 'boldform' ),
			),
		);
	}

}
