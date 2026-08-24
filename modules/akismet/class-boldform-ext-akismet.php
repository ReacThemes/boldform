<?php
/**
 * Akismet Spam Filtering module for BoldForm.
 *
 * Sends each submission to Akismet's comment-check API and, when it is flagged
 * as spam, either routes it to the reviewable Spam folder or hard-blocks it,
 * per the form's chosen action.
 *
 * TWO per-form controls live in the builder "Anti-Spam" tab (persisted through
 * `boldform_form_settings_extra`, re-read from the form's settings_json at submit
 * time because Core's settings whitelist doesn't carry the keys):
 *   - `akismet_enabled` (default ON) — whether the form is protected at all.
 *   - `akismet_action`  (default 'spam') — what to do with a spam verdict:
 *       'spam'  → STORE the entry in the Spam folder (Entries → Spam) and skip
 *                 all notifications/integrations, while showing the visitor a
 *                 normal success. A false positive stays recoverable ("Not Spam"),
 *                 and a real bot gets no signal it was caught. (Recommended.)
 *       'block' → hard-reject the submission before any entry is stored.
 *
 * Both actions verify the submission once (a single API call per request): the
 * verdict is computed in the early `boldform_gate_submission` gate. 'block'
 * returns the rejection there; 'spam' lets the submission proceed and then flags
 * it via Core's `boldform_submission_is_spam` filter so Core stores it as spam.
 *
 * Key handling: uses the key entered on the Extended Settings → Features screen
 * (`boldform_ext_akismet_key`); if that is blank it falls back to a connected
 * Akismet plugin's key, so either source works. With no key the module is inert
 * (submissions pass through untouched).
 *
 * Fail-open by design: any transport error, non-200 response, or "invalid" key
 * verdict lets the submission through — Akismet being unreachable must never
 * block a legitimate user.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Akismet Spam Filtering module.
 */
class BoldForm_Ext_Akismet implements BoldForm_Ext_Module_Interface {

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * Per-request "route this form's submission to the Spam folder" verdicts,
	 * keyed by form ID.
	 *
	 * Populated in gate_submission() (which runs first and makes the single API
	 * call) and read back in mark_spam() so the verdict is never recomputed.
	 *
	 * @var array<int, bool>
	 */
	private $route_to_spam = array();

	/**
	 * Constructor.
	 *
	 * @param BoldForm_Ext $ext Extended singleton.
	 */
	public function __construct( $ext ) {
		$this->ext = $ext;
	}

	/**
	 * Whether the Akismet module is active (respects the Features toggle).
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return $this->ext->is_module_enabled( 'akismet' );
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ) {
		// Per-form Anti-Spam settings: inject the builder tab.
		$loader->add_action( 'admin_enqueue_scripts', $this, 'enqueue_builder_assets', 20 );
	}

	/**
	 * Registers the settings this module owns, regardless of license or toggle.
	 *
	 * Core rebuilds a form's settings blob as array_merge( $core, $extra ) on every
	 * save, so gating this filter would delete akismet_enabled and akismet_action on
	 * the next save of any form.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader instance.
	 * @return void
	 */
	public function register_persistent_hooks( BoldForm_Ext_Loader $loader ) {
		$loader->add_filter( 'boldform_form_settings_extra', $this, 'persist_settings', 10, 2 );
	}

	/**
	 * Registers the spam check itself, on the module toggle alone.
	 *
	 * Deliberately NOT gated by the license: spam filtering is a restriction, and
	 * dropping it silently turns a protected form into an open relay for whatever the
	 * bots are posting that week. The admin turned this on; a lapsed or deactivated
	 * license is not a reason to start accepting spam on their behalf.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader instance.
	 * @return void
	 */
	public function register_protective_hooks( BoldForm_Ext_Loader $loader ) {
		// Priority 20: run AFTER the cheap local gates (scheduling, entry limit at
		// priority 5) so an already-rejected submission never triggers a network call.
		// This is where the single Akismet call happens; 'block' rejects here.
		$loader->add_filter( 'boldform_gate_submission', $this, 'gate_submission', 20, 4 );

		// For the 'spam' action: flag the submission so Core stores it in the Spam
		// folder. Runs later than the gate (entry_data stage), reusing the gate's
		// cached verdict — no second API call.
		$loader->add_filter( 'boldform_submission_is_spam', $this, 'mark_spam', 10, 5 );
	}

	// =========================================================================
	// Per-form setting
	// =========================================================================

	/**
	 * Persist the per-form "protect with Akismet" toggle.
	 *
	 * Default ON: a form with no saved value (including every form created before
	 * this feature existed) is protected as soon as the module is enabled. On save
	 * the builder always sends the key, so its real state is stored; the missing-key
	 * default only applies on the builder-read of an older form.
	 *
	 * @param array<string, mixed> $extra Existing extra keys.
	 * @param array<string, mixed> $data  Raw payload (save) or decoded settings (read).
	 * @return array<string, mixed>
	 */
	public function persist_settings( $extra, $data ) {
		$data = is_array( $data ) ? $data : array();

		$extra['akismet_enabled'] = array_key_exists( 'akismet_enabled', $data )
			? ! empty( $data['akismet_enabled'] )
			: true;

		// What to do with a spam verdict: 'spam' (store in the Spam folder,
		// recoverable — the default) or 'block' (hard-reject). Anything else falls
		// back to the recoverable default.
		$action                  = isset( $data['akismet_action'] ) ? (string) $data['akismet_action'] : 'spam';
		$extra['akismet_action'] = ( 'block' === $action ) ? 'block' : 'spam';

		return $extra;
	}

	// =========================================================================
	// Gate
	// =========================================================================

	/**
	 * Check the submission with Akismet and act on a spam verdict.
	 *
	 * This is the ONE place the API is called. For the 'block' action a spam
	 * verdict is rejected here; for the 'spam' action the verdict is cached and the
	 * submission proceeds, to be flagged for storage by mark_spam() later in the
	 * pipeline (so there is never a second API call).
	 *
	 * @param array<string, mixed>|null $block    Prior gate result (honoured if a rejection).
	 * @param int                       $form_id  Form ID.
	 * @param array<string, mixed>      $settings Core form settings.
	 * @param array<string, mixed>      $request  Raw request payload.
	 * @return array<string, mixed>|null Rejection array, or null to proceed.
	 */
	public function gate_submission( $block, $form_id, $settings, $request ) {
		// Another gate already rejected — honour it (and skip the API call).
		if ( is_array( $block ) && isset( $block['success'] ) && false === $block['success'] ) {
			return $block;
		}

		$key = $this->get_api_key();
		if ( '' === $key ) {
			return null; // Not configured — fail open (no DB read either).
		}

		// One row read covers the per-form toggle, action, and field map.
		$form = $this->get_form_data( (int) $form_id );
		if ( null === $form || ! $this->form_protected( $form ) ) {
			return null; // Akismet turned off for this form.
		}

		$comment = $this->build_comment_data( $form->fields_json, is_array( $request ) ? $request : array() );

		if ( ! $this->is_spam( $key, $comment ) ) {
			return null; // Ham — proceed normally.
		}

		if ( 'block' === $this->form_action( $form ) ) {
			return array(
				'success' => false,
				// Neutral wording: never reveal "spam" (tips off bots and confuses
				// a false-positive human).
				'message' => __( 'Your submission could not be processed. Please try again later.', 'boldform' ),
			);
		}

		// 'spam' action: remember the verdict so mark_spam() routes it to the Spam
		// folder without re-calling Akismet. Let the submission proceed for now.
		$this->route_to_spam[ (int) $form_id ] = true;

		return null;
	}

	/**
	 * Flag a submission as spam so Core stores it in the Spam folder.
	 *
	 * Fires on Core's `boldform_submission_is_spam` filter (the 'spam' action).
	 * Reuses the verdict cached by gate_submission() — no additional API call.
	 * Honours a prior true so it composes with any other spam detector.
	 *
	 * @param bool                 $is_spam    Whether an earlier filter already flagged it.
	 * @param int                  $form_id    Form ID.
	 * @param array<string, mixed> $settings   Core form settings.
	 * @param array<string, mixed> $entry_data Validated entry data (unused).
	 * @param array<string, mixed> $request    Raw request payload (unused).
	 * @return bool
	 */
	public function mark_spam( $is_spam, $form_id, $settings, $entry_data, $request ) {
		if ( $is_spam ) {
			return true;
		}

		return ! empty( $this->route_to_spam[ (int) $form_id ] );
	}

	// =========================================================================
	// Akismet call
	// =========================================================================

	/**
	 * Ask Akismet whether the assembled comment data is spam.
	 *
	 * @param string               $key     Akismet API key.
	 * @param array<string, string> $comment Comment data (author, email, content).
	 * @return bool True only on a definite spam verdict; false on ham, error, or
	 *              an empty payload (fail-open).
	 */
	private function is_spam( $key, $comment ) {
		// Nothing meaningful to check — don't waste an API call or risk a false hit.
		if ( '' === $comment['author'] && '' === $comment['email'] && '' === $comment['content'] ) {
			return false;
		}

		$body = array(
			'blog'                 => home_url(),
			'user_ip'              => $this->server_value( 'REMOTE_ADDR' ),
			'user_agent'           => $this->server_value( 'HTTP_USER_AGENT' ),
			'referrer'             => $this->server_value( 'HTTP_REFERER' ),
			'comment_type'         => 'contact-form',
			'comment_author'       => $comment['author'],
			'comment_author_email' => $comment['email'],
			'comment_content'      => $comment['content'],
			'blog_lang'            => get_bloginfo( 'language' ),
			'blog_charset'         => get_bloginfo( 'charset' ),
		);

		$response = wp_remote_post(
			'https://' . rawurlencode( $key ) . '.rest.akismet.com/1.1/comment-check',
			array(
				'timeout' => 8,
				'body'    => $body,
				'headers' => array( 'User-Agent' => $this->plugin_user_agent() ),
			)
		);

		// Any transport error or non-200 → fail open (never block a real user on
		// Akismet downtime).
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}

		// Body is the literal string "true" (spam) or "false" (ham); an "invalid"
		// key also lands here and is treated as ham.
		return 'true' === trim( (string) wp_remote_retrieve_body( $response ) );
	}

	// =========================================================================
	// Data assembly
	// =========================================================================

	/**
	 * Fetch a form's settings + fields in a single row read.
	 *
	 * @param int $form_id Form ID.
	 * @return object|null Row with settings_json + fields_json, or null.
	 */
	private function get_form_data( $form_id ) {
		global $wpdb;

		$forms_table = boldform()->get_forms_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_row( $wpdb->prepare( "SELECT settings_json, fields_json FROM `{$forms_table}` WHERE id = %d", $form_id ) );
	}

	/**
	 * Whether this form has Akismet protection enabled (default ON when unset).
	 *
	 * @param object $form Row with a settings_json property.
	 * @return bool
	 */
	private function form_protected( $form ) {
		$decoded = ( is_object( $form ) && ! empty( $form->settings_json ) )
			? json_decode( (string) $form->settings_json, true )
			: array();

		if ( ! is_array( $decoded ) ) {
			return true;
		}

		return array_key_exists( 'akismet_enabled', $decoded )
			? ! empty( $decoded['akismet_enabled'] )
			: true;
	}

	/**
	 * The configured action for a spam verdict on this form: 'spam' (store in the
	 * Spam folder, the default) or 'block' (hard-reject).
	 *
	 * @param object $form Row with a settings_json property.
	 * @return string 'spam'|'block'.
	 */
	private function form_action( $form ) {
		$decoded = ( is_object( $form ) && ! empty( $form->settings_json ) )
			? json_decode( (string) $form->settings_json, true )
			: array();

		if ( is_array( $decoded ) && isset( $decoded['akismet_action'] ) && 'block' === $decoded['akismet_action'] ) {
			return 'block';
		}

		return 'spam';
	}

	/**
	 * Assemble Akismet's author/email/content from the submitted request using the
	 * form's field definitions to identify the relevant fields.
	 *
	 * @param string               $fields_json Raw fields_json for the form.
	 * @param array<string, mixed> $request     Raw request (field keys are `boldform_<id>`).
	 * @return array{author:string,email:string,content:string}
	 */
	private function build_comment_data( $fields_json, $request ) {
		$author = '';
		$email  = '';
		$parts  = array();

		$text_types = array( 'text', 'textarea', 'name', 'email', 'url', 'tel', 'address', 'paragraph', 'rich_text' );

		foreach ( $this->flatten_fields( $fields_json ) as $field ) {
			$key = 'boldform_' . $field['id'];
			if ( ! isset( $request[ $key ] ) ) {
				continue;
			}

			$raw = $request[ $key ];
			$str = is_array( $raw )
				? trim( implode( ' ', array_map( 'strval', array_filter( $raw, 'is_scalar' ) ) ) )
				: trim( (string) $raw );

			if ( '' === $str ) {
				continue;
			}

			if ( 'email' === $field['type'] && '' === $email ) {
				$email = $str;
			} elseif ( 'name' === $field['type'] && '' === $author ) {
				$author = $str;
			}

			if ( in_array( $field['type'], $text_types, true ) ) {
				$parts[] = $str;
			}
		}

		// Fall back to the first text value as the author when no name field exists.
		if ( '' === $author && ! empty( $parts ) ) {
			$author = $parts[0];
		}

		return array(
			'author'  => $author,
			'email'   => $email,
			'content' => implode( "\n", $parts ),
		);
	}

	/**
	 * Flatten a form's stored layout JSON into a list of `{id, type}` descriptors.
	 *
	 * @param string $fields_json Raw fields_json.
	 * @return array<int, array{id:string,type:string}>
	 */
	private function flatten_fields( $fields_json ) {
		$decoded = $fields_json ? json_decode( (string) $fields_json, true ) : array();
		$fields  = array();

		if ( is_array( $decoded ) && ! empty( $decoded['rows'] ) ) {
			foreach ( $decoded['rows'] as $row ) {
				foreach ( ( $row['columns'] ?? array() ) as $col ) {
					foreach ( ( $col['fields'] ?? array() ) as $field ) {
						if ( is_array( $field ) && isset( $field['id'] ) ) {
							$fields[] = array(
								'id'   => (string) $field['id'],
								'type' => (string) ( $field['type'] ?? '' ),
							);
						}
					}
				}
			}
		}

		return $fields;
	}

	// =========================================================================
	// Helpers
	// =========================================================================

	/**
	 * Resolve the Akismet API key: our own setting first, then a connected Akismet
	 * plugin's key.
	 *
	 * @return string Trimmed key, or '' if none is configured.
	 */
	private function get_api_key() {
		$key = trim( (string) get_option( 'boldform_ext_akismet_key', '' ) );

		if ( '' === $key && class_exists( 'Akismet' ) && method_exists( 'Akismet', 'get_api_key' ) ) {
			$key = trim( (string) Akismet::get_api_key() );
		}

		if ( '' === $key ) {
			$key = trim( (string) get_option( 'wordpress_api_key', '' ) );
		}

		return $key;
	}

	/**
	 * Read and sanitise a server variable.
	 *
	 * @param string $name Server key (e.g. REMOTE_ADDR).
	 * @return string
	 */
	private function server_value( $name ) {
		if ( empty( $_SERVER[ $name ] ) ) {
			return '';
		}

		$value = wp_unslash( $_SERVER[ $name ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised below.

		return 'HTTP_REFERER' === $name ? esc_url_raw( (string) $value ) : sanitize_text_field( (string) $value );
	}

	/**
	 * The User-Agent Akismet expects: "Application Name/Version".
	 *
	 * @return string
	 */
	private function plugin_user_agent() {
		$version = defined( 'BOLDFORM_EXT_VERSION' ) ? BOLDFORM_EXT_VERSION : '1.0.0';

		return 'BoldForm/' . $version;
	}

	// =========================================================================
	// Builder assets
	// =========================================================================

	/**
	 * Inject the "Anti-Spam" tab into Core's Form Settings builder panel.
	 *
	 * @return void
	 */
	public function enqueue_builder_assets() {
		if ( ! wp_script_is( 'boldform-builder', 'enqueued' ) ) {
			return;
		}

		$css_path = BOLDFORM_EXT_PATH . 'modules/akismet/assets/akismet-builder.css';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : BOLDFORM_EXT_VERSION;

		wp_enqueue_style(
			'boldform-ext-akismet',
			BOLDFORM_EXT_URL . 'modules/akismet/assets/akismet-builder.css',
			array( 'boldform-builder' ),
			$css_ver
		);

		$js_path = BOLDFORM_EXT_PATH . 'modules/akismet/assets/akismet-builder.js';
		$js_ver  = file_exists( $js_path ) ? (string) filemtime( $js_path ) : BOLDFORM_EXT_VERSION;
		wp_enqueue_script(
			'boldform-ext-akismet-builder',
			BOLDFORM_EXT_URL . 'modules/akismet/assets/akismet-builder.js',
			array( 'jquery', 'boldform-builder' ),
			$js_ver,
			true
		);

		// The screen name is built from its own string so it stays one translatable
		// unit, and so the settings screen can be renamed in one place.
		$screen = '<strong>' . __( 'Advanced', 'boldform' ) . ' &rarr; ' . __( 'Features', 'boldform' ) . '</strong>';

		wp_localize_script(
			'boldform-ext-akismet-builder',
			'boldformExtAkismetBuilder',
			array(
				// Whether a key is configured — lets the tab warn when protection is inert.
				'hasKey' => '' !== $this->get_api_key(),
				'i18n'   => array(
					'title'       => __( 'Anti-Spam', 'boldform' ),
					'intro'       => __( 'Check submissions with Akismet and keep spam out of your entries.', 'boldform' ),
					'enableLabel' => __( 'Akismet spam protection', 'boldform' ),
					'description' => __( 'When on, each submission to this form is checked against Akismet.', 'boldform' ),
					'actionLabel' => __( 'When spam is detected', 'boldform' ),
					'actionSpam'  => __( 'Move to spam folder (recommended)', 'boldform' ),
					'actionBlock' => __( 'Block the submission', 'boldform' ),
					'hintSpam'    => __( 'Spam is saved to <strong>Entries &rarr; Spam</strong>, where you can review or restore it. The visitor still sees your normal success message.', 'boldform' ),
					'hintBlock'   => __( 'Spam is rejected immediately and never stored. The visitor sees a neutral error message.', 'boldform' ),
					'missingKey'  => sprintf(
						/* translators: %s: the admin screen where the Akismet API key is entered, already wrapped in <strong>. */
						__( 'Add your Akismet API key in %s to activate spam protection.', 'boldform' ),
						$screen
					),
					'navLabel'    => __( 'Anti-Spam', 'boldform' ),
					'navDesc'     => __( 'Akismet spam filtering', 'boldform' ),
				),
			)
		);
	}

}
