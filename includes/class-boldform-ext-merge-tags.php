<?php
/**
 * Merge-tag engine.
 *
 * Resolves `{tag}` placeholders in an admin-authored template against one
 * submission. Core has no merge tags of its own, so this is net-new and shared:
 * the Custom Email Editor renders notification subjects/bodies with it, and the
 * Custom Thank-You message renders the on-screen confirmation with it. One
 * engine means one set of escaping rules — a fix here lands everywhere.
 *
 * Templates are authored by an admin (manage_options), but the VALUES they
 * interpolate are submitter-controlled, so every value is escaped on the way
 * out. Which escaping depends on the destination, hence the `html` context flag:
 * true escapes for markup, false flattens to a single header-safe line.
 *
 * @package BoldForm_Ext
 * @since   1.1.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders merge tags for any Extended feature that accepts an author-written template.
 */
class BoldForm_Ext_Merge_Tags {

	/**
	 * Settings key holding a form's field-name index.
	 *
	 * Named `ce_` because the Custom Email Editor introduced it. The prefix is now
	 * a misnomer — every merge-tag consumer reads the same index — but it is a
	 * stored key, so renaming it would orphan the names on forms already saved.
	 * One index per form is the point: a `{field:email}` tag has to mean the same
	 * field in a thank-you message as it does in an email.
	 */
	public const NAMES_KEY = 'ce_field_names';

	/**
	 * Maximum field names held in a form's name index.
	 *
	 * Core caps a form at 200 rows × 200 fields; this is a defensive bound on a
	 * hostile payload, not a real-world limit.
	 */
	public const MAX_FIELD_NAMES = 1000;

	/**
	 * Memoized entry IP lookups, keyed by entry ID.
	 *
	 * A single submission can render several templates (admin/user × subject/body,
	 * plus the confirmation), each a separate call. Without this, every `{ip}` in
	 * every template would be its own query.
	 *
	 * @var array<int, string>
	 */
	private $ip_cache = array();

	/**
	 * Memoized field-name indexes, keyed by form ID.
	 *
	 * @var array<int, array<string, string>>
	 */
	private $names_cache = array();

	/**
	 * Render a template.
	 *
	 * @param string               $template Author-written template.
	 * @param array<string, mixed> $args     {
	 *     Render context.
	 *
	 *     @type object   $form_record Form row (carries title/id/settings_json).
	 *     @type array    $entry_data  Submitted field rows.
	 *     @type int      $entry_id    Saved entry ID, 0 when unsaved/deferred.
	 *     @type bool     $html        True for markup, false for a single-line string.
	 *     @type string   $user_email  Submitter address, for {user_email}.
	 *     @type bool     $hide_empty  Skip empty fields in {all_fields}.
	 *     @type string   $source      Which feature is rendering ('email', 'confirmation').
	 *     @type string[] $blocked     Tag names that must resolve to '' regardless.
	 * }
	 * @return string
	 */
	public function render( $template, array $args ) {
		$template = (string) $template;

		if ( '' === $template ) {
			return '';
		}

		$context = wp_parse_args(
			$args,
			array(
				'form_record' => null,
				'entry_data'  => array(),
				'entry_id'    => 0,
				'html'        => true,
				'user_email'  => '',
				'hide_empty'  => false,
				'source'      => '',
				'blocked'     => array(),
			)
		);

		$context['entry_data'] = (array) $context['entry_data'];
		$context['entry_id']   = (int) $context['entry_id'];
		$context['html']       = (bool) $context['html'];
		$context['user_email'] = (string) $context['user_email'];
		$context['hide_empty'] = (bool) $context['hide_empty'];
		$context['blocked']    = (array) $context['blocked'];

		// Paragraph the AUTHOR's markup before any value is injected. wpautop is the
		// right tool over nl2br for two reasons: the template is stored the way
		// WordPress stores post_content, and wpautop leaves existing block markup
		// alone — so it is correct whether the author last used the Visual tab or the
		// Code tab. Running it HERE, ahead of substitution, is what keeps it off the
		// field values: a multi-line answer must not be re-wrapped by the template's
		// rules.
		if ( $context['html'] ) {
			$template = wpautop( $template );
		}

		$rendered = preg_replace_callback(
			'/\{([^{}\r\n]+)\}/',
			function ( $matches ) use ( $context ) {
				return $this->resolve_tag( $matches[1], $context );
			},
			$template
		);

		if ( $context['html'] ) {
			$rendered = $this->unwrap_block_tables( (string) $rendered );
		}

		/**
		 * Filter a fully rendered template.
		 *
		 * For a single extra merge tag prefer `boldform_merge_tag`, which is resolved
		 * in the same safe single pass as the built-in tags.
		 *
		 * @param string               $rendered Rendered template.
		 * @param array<string, mixed> $context  Render context (see render()).
		 */
		return (string) apply_filters( 'boldform_merge_tags_render', (string) $rendered, $context );
	}

	/**
	 * Lift {all_fields} tables out of the paragraph wpautop wrapped them in.
	 *
	 * A <table> inside a <p> is invalid — the parser closes the paragraph early and
	 * the orphaned </p> shows up as a gap. The tag can sit alone on its own line or
	 * mid-sentence, so rather than matching only the tidy case, each paragraph is
	 * split around its tables and just the surrounding prose is re-wrapped.
	 *
	 * @param string $html Rendered HTML.
	 * @return string
	 */
	private function unwrap_block_tables( $html ) {
		if ( false === stripos( $html, '<table' ) ) {
			return $html;
		}

		return (string) preg_replace_callback(
			'#<p>([\s\S]*?)</p>#i',
			static function ( $matches ) {
				if ( false === stripos( $matches[1], '<table' ) ) {
					return $matches[0];
				}

				$parts = preg_split( '#(<table[\s\S]*?</table>)#i', $matches[1], -1, PREG_SPLIT_DELIM_CAPTURE );
				$out   = '';

				foreach ( $parts as $part ) {
					if ( 0 === stripos( $part, '<table' ) ) {
						$out .= $part;
					} elseif ( '' !== trim( $part ) ) {
						$out .= '<p>' . $part . '</p>';
					}
				}

				return $out;
			},
			$html
		);
	}

	/**
	 * Resolve one merge tag to its replacement text.
	 *
	 * An unrecognised tag is returned verbatim, so prose that happens to use braces
	 * survives untouched instead of silently vanishing.
	 *
	 * @param string               $name    Tag name, without the braces.
	 * @param array<string, mixed> $context Render context (see render()).
	 * @return string
	 */
	private function resolve_tag( $name, array $context ) {
		$name = trim( $name );
		$html = (bool) $context['html'];

		// A blocked tag resolves to nothing rather than being left verbatim. Verbatim
		// is right for prose that merely looks like a tag, but a tag this caller
		// deliberately withheld IS a real tag — printing "{admin_email}" back would
		// read as a template bug to whoever is looking at the page.
		if ( in_array( $name, $context['blocked'], true ) ) {
			return '';
		}

		// Tags that build their own markup and must not be escaped afterwards.
		if ( 0 === stripos( $name, 'field:' ) ) {
			return $this->resolve_field_tag( substr( $name, 6 ), $context );
		}

		if ( 'all_fields' === $name ) {
			return $this->format_all_fields( $context['entry_data'], $html, $context['hide_empty'] );
		}

		$form_record = $context['form_record'];
		$entry_id    = (int) $context['entry_id'];

		switch ( $name ) {
			case 'form_title':
				$value = is_object( $form_record ) && isset( $form_record->title ) ? (string) $form_record->title : '';
				break;
			case 'form_id':
				$value = is_object( $form_record ) && isset( $form_record->id ) ? (string) (int) $form_record->id : '';
				break;
			case 'entry_id':
				$value = $entry_id > 0 ? (string) $entry_id : '';
				break;
			case 'admin_link':
				$value = $entry_id > 0 ? admin_url( 'admin.php?page=boldform-entries&entry_id=' . $entry_id ) : '';
				break;
			case 'ip':
				$value = $entry_id > 0 ? $this->entry_ip( $entry_id ) : '';
				break;
			case 'site_title':
				$value = (string) get_bloginfo( 'name' );
				break;
			case 'admin_email':
				$value = (string) get_option( 'admin_email' );
				break;
			case 'user_email':
				$value = (string) $context['user_email'];
				break;
			case 'user:display_name':
				$user  = wp_get_current_user();
				$value = ( $user && $user->exists() ) ? (string) $user->display_name : '';
				break;
			case 'date':
				$value = (string) wp_date( (string) get_option( 'date_format' ) );
				break;
			case 'time':
				$value = (string) wp_date( (string) get_option( 'time_format' ) );
				break;
			case 'datetime':
				$value = (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ) );
				break;
			default:
				/**
				 * Filter the value of an unrecognised merge tag, so add-ons can register
				 * tags of their own. Return null (the default) to leave the tag alone.
				 *
				 * @param string|null          $value   Replacement value.
				 * @param string               $name    Tag name, without the braces.
				 * @param array<string, mixed> $context Render context.
				 */
				$custom = apply_filters( 'boldform_merge_tag', null, $name, $context );

				if ( null === $custom ) {
					return '{' . $name . '}';
				}

				$value = (string) $custom;
				break;
		}

		// Escape for markup; flatten to a single safe line otherwise — a subject is a
		// mail header and must never carry CR/LF.
		return $html ? esc_html( $value ) : sanitize_text_field( $value );
	}

	/**
	 * Resolve a field reference to its submitted value, as plain text.
	 *
	 * The public counterpart to resolve_field_tag(), for callers that need a
	 * field's value outside a template — comparing it in a condition, say, rather
	 * than substituting it into a message. Sharing the resolution is what keeps a
	 * reference meaning the same thing everywhere it is accepted: the same stable
	 * name, raw ID and label fallbacks, in the same order.
	 *
	 * Always plain text. An HTML-escaped value would compare wrongly against what
	 * the visitor actually typed.
	 *
	 * @since 1.1.2
	 *
	 * @param string               $reference   Field name, ID or label.
	 * @param object               $form_record Form row.
	 * @param array<string, mixed> $entry_data  Saved entry rows.
	 * @return string Value, or '' when the reference resolves to nothing.
	 */
	public function resolve_field_reference( $reference, $form_record, array $entry_data ) {
		return $this->resolve_field_tag(
			(string) $reference,
			array(
				'form_record' => $form_record,
				'entry_data'  => $entry_data,
				'html'        => false,
			)
		);
	}

	/**
	 * Whether a field reference points at a field that still exists.
	 *
	 * Resolution answers "what did they submit"; this answers "is there anything to
	 * submit". Both are '' for a field that was left blank AND for a field that has
	 * been deleted from the form, and a caller that has to tell those apart cannot
	 * do it from the value alone — a condition like "department is not Sales" is
	 * satisfied by an empty value, so a deleted field silently turns that rule into
	 * a catch-all.
	 *
	 * Checked against the form's field definitions first, deliberately: a field that
	 * exists but was left blank is absent from entry_data (Core drops unfilled
	 * fields), and that must still count as existing.
	 *
	 * Mirrors resolve_field_tag()'s three-step lookup — name, raw ID, then label —
	 * so a reference means the same thing to both.
	 *
	 * @param string               $reference   Field name, ID or label.
	 * @param object               $form_record Form row.
	 * @param array<string, mixed> $entry_data  Saved entry rows.
	 * @return bool
	 */
	public function field_reference_exists( $reference, $form_record, array $entry_data ) {
		$reference = trim( (string) $reference );

		if ( '' === $reference ) {
			return false;
		}

		// 1. A stable field name, from the form's own definitions.
		$names = $this->field_names( $form_record );

		if ( false !== array_search( strtolower( $reference ), $names, true ) ) {
			return true;
		}

		// 2. A raw field ID — either still defined on the form, or present on this
		// entry (an older entry may carry a field the form has since dropped).
		if ( isset( $names[ $reference ] ) || isset( $entry_data[ $reference ] ) ) {
			return true;
		}

		// 3. A label, for a hand-typed reference.
		foreach ( $entry_data as $field ) {
			$label = isset( $field['label'] ) ? (string) $field['label'] : '';

			if ( '' !== $label && 0 === strcasecmp( $label, $reference ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolve a `{field:name}` tag.
	 *
	 * The name is a readable slug the picker assigns once, from the field's label,
	 * and then leaves alone — which is what makes the tag both legible and
	 * rename-proof. Renaming "Name" to "Full Name" changes the label but not the
	 * name, so `{field:name}` keeps resolving.
	 *
	 * Two fallbacks follow, for tags the picker did not write: a raw field ID, and
	 * a label match for anything hand-typed.
	 *
	 * @param string               $reference Everything after `field:`.
	 * @param array<string, mixed> $context   Render context.
	 * @return string
	 */
	private function resolve_field_tag( $reference, array $context ) {
		$reference  = trim( $reference );
		$entry_data = (array) $context['entry_data'];
		$html       = (bool) $context['html'];

		if ( '' === $reference ) {
			return '';
		}

		// 1. The field's stable name — what the picker inserts. Names are stored via
		// sanitize_key(), which lowercases, so the needle is lowercased to match.
		$names   = $this->field_names( $context['form_record'] );
		$name_id = array_search( strtolower( $reference ), $names, true );

		if ( false !== $name_id ) {
			// Resolved to a known field, so stop here either way. If it is absent from
			// the entry the field simply was not submitted — Core drops an unfilled
			// file field from entry_data entirely — and that means EMPTY. Falling
			// through to the label match below could otherwise answer with a different
			// field that happens to share this one's label.
			return isset( $entry_data[ $name_id ] ) ? $this->render_value( $entry_data[ $name_id ], $html ) : '';
		}

		// 2. A raw field ID. Entry rows are keyed by ID, so this is a direct hit.
		if ( isset( $entry_data[ $reference ] ) ) {
			return $this->render_value( $entry_data[ $reference ], $html );
		}

		// 3. A label, for a hand-typed tag.
		foreach ( $entry_data as $field ) {
			$label = isset( $field['label'] ) ? (string) $field['label'] : '';

			if ( '' !== $label && 0 === strcasecmp( $label, $reference ) ) {
				return $this->render_value( $field, $html );
			}
		}

		return '';
	}

	/**
	 * Build the {all_fields} replacement.
	 *
	 * @param array $entry_data Field rows.
	 * @param bool  $html       HTML table vs plain "Label: value" list.
	 * @param bool  $hide_empty Skip fields whose value is empty.
	 * @return string
	 */
	private function format_all_fields( array $entry_data, $html, $hide_empty = false ) {
		$rows  = '';
		$lines = array();

		foreach ( $entry_data as $field ) {
			$value = $this->field_value( $field );

			if ( $hide_empty && '' === trim( $value ) ) {
				continue;
			}

			$label = ! empty( $field['label'] ) ? (string) $field['label'] : __( 'Field', 'boldform' );

			if ( $html ) {
				$rows .= '<tr><td style="padding:8px 12px;border:1px solid #e2e8f0;font-weight:600;">' . esc_html( $label )
					. '</td><td style="padding:8px 12px;border:1px solid #e2e8f0;">' . $this->render_value( $field, true ) . '</td></tr>';
			} else {
				// render_value() rather than the raw $value: this list can land in a
				// subject, so each value has to be flattened to one safe line.
				$lines[] = sanitize_text_field( $label ) . ': ' . $this->render_value( $field, false );
			}
		}

		if ( ! $html ) {
			return implode( ' | ', $lines );
		}

		if ( '' === $rows ) {
			return '';
		}

		return '<table style="border-collapse:collapse;width:100%;max-width:680px;">' . $rows . '</table>';
	}

	/**
	 * Render one field's value for output.
	 *
	 * In HTML the value's own line breaks become <br /> WITHOUT leaving the source
	 * newline behind. nl2br() keeps it, which used to hand the template-level
	 * paragraphing a stray newline to convert a second time — every multi-line
	 * answer came out double-spaced.
	 *
	 * @param array $field Field row (label/type/value).
	 * @param bool  $html  Escape and break for HTML, or return plain text.
	 * @return string
	 */
	private function render_value( $field, $html ) {
		$value = $this->field_value( $field );
		$type  = ! empty( $field['type'] ) ? (string) $field['type'] : '';

		if ( ! $html ) {
			// Plain text — e.g. a subject line. The value is submitter-controlled and a
			// textarea keeps its newlines, so returning it raw would put CR/LF into a
			// mail header. PHPMailer strips those, but that is its defence, not ours.
			return sanitize_text_field( $value );
		}

		// A URL field's value is very likely to end up inside href="{field:…}", and
		// esc_html() would pass `javascript:` straight through. esc_url() validates
		// the scheme and still reads correctly as visible text.
		if ( 'url' === $type ) {
			return esc_url( $value );
		}

		return str_replace( array( "\r\n", "\r", "\n" ), '<br />', esc_html( $value ) );
	}

	/**
	 * Flatten a single field row to a display string, reusing Core's formatter.
	 *
	 * @param array $field Field row (label/type/value).
	 * @return string
	 */
	private function field_value( $field ) {
		$value = isset( $field['value'] ) ? $field['value'] : '';
		$type  = ! empty( $field['type'] ) ? (string) $field['type'] : '';

		if ( is_callable( array( 'BoldForm', 'format_field_value' ) ) ) {
			return (string) BoldForm::format_field_value( $value, $type );
		}

		return is_array( $value ) ? implode( ', ', array_filter( array_map( 'strval', $value ) ) ) : (string) $value;
	}


	/* ---------------------------------------------------------------------
	 * Builder assets
	 * ------------------------------------------------------------------- */

	/**
	 * Enqueue the shared picker script + styles, once per request.
	 *
	 * A module that offers a picker calls this and then declares
	 * `boldform-ext-merge-tags` as a dependency of its own builder script, so the
	 * shared API is guaranteed to exist before the module's code runs.
	 *
	 * @return void
	 */
	public function enqueue_builder_assets() {
		if ( wp_script_is( 'boldform-ext-merge-tags', 'enqueued' ) ) {
			return;
		}

		$css_path = BOLDFORM_EXT_PATH . 'assets/css/merge-tags.css';
		$js_path  = BOLDFORM_EXT_PATH . 'assets/js/merge-tags.js';

		wp_enqueue_style(
			'boldform-ext-merge-tags',
			BOLDFORM_EXT_URL . 'assets/css/merge-tags.css',
			array( 'boldform-builder' ),
			file_exists( $css_path ) ? (string) filemtime( $css_path ) : BOLDFORM_EXT_VERSION
		);

		wp_enqueue_script(
			'boldform-ext-merge-tags',
			BOLDFORM_EXT_URL . 'assets/js/merge-tags.js',
			array( 'jquery', 'boldform-builder' ),
			file_exists( $js_path ) ? (string) filemtime( $js_path ) : BOLDFORM_EXT_VERSION,
			true
		);

		wp_localize_script(
			'boldform-ext-merge-tags',
			'boldformMergeTags',
			array(
				'groups'   => $this->tag_groups(),
				'excluded' => array( 'section_break', 'paragraph', 'html_editor', 'captcha', 'submit' ),
				'i18n'     => array(
					'insertShortcode' => __( 'Insert a shortcode', 'boldform' ),
					'addShortcodes'   => __( 'Add Shortcodes', 'boldform' ),
					'formFields'      => __( 'Form Fields', 'boldform' ),
					'noFields'        => __( 'Add a field to your form to use it here.', 'boldform' ),
				),
			)
		);
	}


	/**
	 * The categorised merge tags offered by the picker.
	 *
	 * Form-field tags are not listed here — the builder script derives those live
	 * from the fields currently on the canvas.
	 *
	 * A caller that cannot resolve a given tag filters it out of the picker via the
	 * `block` list rather than by editing this catalogue: the tags are the same
	 * everywhere, it is the render context that differs.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function tag_groups() {
		return array(
			array(
				'key'   => 'general',
				'title' => __( 'General', 'boldform' ),
				'items' => array(
					array(
						'tag'   => '{all_fields}',
						'title' => __( 'All Fields', 'boldform' ),
						'desc'  => __( 'Every submitted field, as a table', 'boldform' ),
					),
					array(
						'tag'   => '{form_title}',
						'title' => __( 'Form Title', 'boldform' ),
						'desc'  => __( 'The name of this form', 'boldform' ),
					),
					array(
						'tag'   => '{form_id}',
						'title' => __( 'Form ID', 'boldform' ),
						'desc'  => __( 'The numeric ID of this form', 'boldform' ),
					),
				),
			),
			array(
				'key'   => 'entry',
				'title' => __( 'Entry Attributes', 'boldform' ),
				'items' => array(
					array(
						'tag'   => '{entry_id}',
						'title' => __( 'Entry ID', 'boldform' ),
						'desc'  => __( 'The ID of this submission', 'boldform' ),
					),
					array(
						'tag'   => '{admin_link}',
						'title' => __( 'Entry Link', 'boldform' ),
						'desc'  => __( 'Link to view this entry in the admin', 'boldform' ),
					),
					array(
						'tag'   => '{ip}',
						'title' => __( 'IP Address', 'boldform' ),
						'desc'  => __( "The submitter's IP address", 'boldform' ),
					),
					array(
						'tag'   => '{date}',
						'title' => __( 'Date', 'boldform' ),
						'desc'  => __( 'Submission date', 'boldform' ),
					),
					array(
						'tag'   => '{time}',
						'title' => __( 'Time', 'boldform' ),
						'desc'  => __( 'Submission time', 'boldform' ),
					),
					array(
						'tag'   => '{datetime}',
						'title' => __( 'Date and Time', 'boldform' ),
						'desc'  => __( 'Submission date and time', 'boldform' ),
					),
				),
			),
			array(
				'key'   => 'wp',
				'title' => __( 'WordPress', 'boldform' ),
				'items' => array(
					array(
						'tag'   => '{site_title}',
						'title' => __( 'Site Title', 'boldform' ),
						'desc'  => __( 'The name of this site', 'boldform' ),
					),
					array(
						'tag'   => '{admin_email}',
						'title' => __( 'Admin Email', 'boldform' ),
						'desc'  => __( 'The site administrator address', 'boldform' ),
					),
					array(
						'tag'   => '{user_email}',
						'title' => __( 'Submitter Email', 'boldform' ),
						'desc'  => __( "The submitter's email address", 'boldform' ),
					),
					array(
						'tag'   => '{user:display_name}',
						'title' => __( 'User Display Name', 'boldform' ),
						'desc'  => __( 'Display name of the logged-in submitter', 'boldform' ),
					),
				),
			),
		);
	}

	/* ---------------------------------------------------------------------
	 * Field-name index
	 * ------------------------------------------------------------------- */

	/**
	 * Sanitize the field-name index (field ID => readable name).
	 *
	 * @param mixed $raw Raw map.
	 * @return array<string, string>
	 */
	public function sanitize_field_names( $raw ) {
		$clean = array();

		if ( ! is_array( $raw ) ) {
			return $clean;
		}

		foreach ( $raw as $field_id => $name ) {
			if ( ! is_scalar( $name ) ) {
				continue;
			}

			// sanitize_key() on the ID matches Core exactly: prepare_rows() stores every
			// field id through sanitize_key() too (admin/ajax-save.php), so this can
			// never rewrite an id into something that stops matching the entry rows.
			$field_id = sanitize_key( (string) $field_id );
			$name     = sanitize_key( (string) $name );

			if ( '' === $field_id || '' === $name ) {
				continue;
			}

			$clean[ $field_id ] = $name;

			if ( count( $clean ) >= self::MAX_FIELD_NAMES ) {
				break;
			}
		}

		return $clean;
	}

	/**
	 * The form's field-name index: field ID => readable name.
	 *
	 * The index lives in form settings rather than on the fields themselves, which
	 * looks like the wrong home until you follow the data: Core's builder rebuilds
	 * every field through createField() and copies only the keys it knows, so a
	 * `name` written onto a field would be dropped the moment the builder loaded
	 * the form. Settings round-trip untouched, so that is where it can survive
	 * without changing Core.
	 *
	 * @param object $form_record Form row.
	 * @return array<string, string>
	 */
	public function field_names( $form_record ) {
		$form_id = is_object( $form_record ) && isset( $form_record->id ) ? (int) $form_record->id : 0;

		if ( $form_id > 0 && isset( $this->names_cache[ $form_id ] ) ) {
			return $this->names_cache[ $form_id ];
		}

		$decoded = $this->decode_settings( $form_record );
		$names   = isset( $decoded[ self::NAMES_KEY ] ) && is_array( $decoded[ self::NAMES_KEY ] )
			? $this->sanitize_field_names( $decoded[ self::NAMES_KEY ] )
			: array();

		if ( $form_id > 0 ) {
			$this->names_cache[ $form_id ] = $names;
		}

		return $names;
	}

	/**
	 * Decode a form record's stored settings.
	 *
	 * @param object $form_record Form row.
	 * @return array<string, mixed>
	 */
	public function decode_settings( $form_record ) {
		if ( ! is_object( $form_record ) || ! isset( $form_record->settings_json ) ) {
			return array();
		}

		$decoded = json_decode( (string) $form_record->settings_json, true );

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Best-effort submitter address, for {user_email} and Reply-To.
	 *
	 * Reads the entry rather than the form: the first email-type field a visitor
	 * actually filled in is the address that means "them".
	 *
	 * @param array $entry_data Submitted field rows.
	 * @return string
	 */
	public function detect_submitter_email( array $entry_data ) {
		foreach ( $entry_data as $field ) {
			if ( empty( $field['type'] ) || 'email' !== $field['type'] || empty( $field['value'] ) ) {
				continue;
			}

			$email = sanitize_email( (string) ( is_array( $field['value'] ) ? reset( $field['value'] ) : $field['value'] ) );

			if ( is_email( $email ) ) {
				return $email;
			}
		}

		return '';
	}

	/**
	 * The stored IP for an entry, memoized.
	 *
	 * @param int $entry_id Entry ID.
	 * @return string
	 */
	private function entry_ip( $entry_id ) {
		$entry_id = (int) $entry_id;

		if ( isset( $this->ip_cache[ $entry_id ] ) ) {
			return $this->ip_cache[ $entry_id ];
		}

		global $wpdb;
		$table = esc_sql( boldform()->get_entries_table_name() );
		$ip    = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT user_ip FROM `{$table}` WHERE id = %d", $entry_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		$this->ip_cache[ $entry_id ] = $ip ? (string) $ip : '';

		return $this->ip_cache[ $entry_id ];
	}
}
