<?php
/**
 * Hidden field module for BoldForm.
 *
 * Registers the `hidden_field` field type which renders a single <input type="hidden">
 * whose value is resolved server-side from one of several configurable data sources:
 *
 *  - static     — the literal value stored in `hidden_value`
 *  - url_param  — a URL query parameter whose name is stored in `hidden_value`
 *  - user_id    — the current logged-in user's numeric ID
 *  - user_email — the current logged-in user's email address
 *  - user_login — the current logged-in user's login name
 *  - post_id    — the ID of the post/page the form is embedded on
 *  - referrer   — the HTTP_REFERER header value
 *
 * No frontend JavaScript or builder asset files are needed; the field is invisible
 * to the visitor and carries no interactive UI.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hidden field module.
 */
class BoldForm_Ext_Hidden_Field implements BoldForm_Ext_Module_Interface {

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * Recognised `hidden_source` values.
	 *
	 * @var array<int, string>
	 */
	const ALLOWED_SOURCES = array(
		'static',
		'url_param',
		'user_id',
		'user_email',
		'user_login',
		'post_id',
		'referrer',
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
	 * Whether the hidden field module is active.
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

		// Persist extra hidden-field-specific attributes on save.
		$loader->add_filter( 'boldform_field_extra_keys', $this, 'register_extra_keys', 10, 3 );

		// Render the hidden input HTML on the frontend.
		//
		// We render via boldform_render_field (NOT boldform_field_control_html) so the
		// output short-circuits Core's entire field renderer: the boldform_field_control_html
		// path would still wrap the input in Core's <div class="boldform-form__field">
		// + visible <label>, leaving the field's label text and an empty control box on
		// screen. A hidden field must be completely invisible — a bare <input type="hidden">
		// with no wrapper and no label — so it short-circuits the whole field instead.
		$loader->add_filter( 'boldform_render_field', $this, 'render_field', 10, 4 );

		// Re-resolve server-authoritative hidden-field sources on submit so a posted
		// value cannot be spoofed (e.g. a tampered user_id/user_email hidden input).
		$loader->add_filter( 'boldform_submission_request', $this, 'enforce_server_values', 10, 3 );
	}

	// =========================================================================
	// Field library & type registration
	// =========================================================================

	/**
	 * Add the hidden field to the builder field library.
	 *
	 * @param array<string, array<string, string>> $library Existing library entries.
	 * @return array<string, array<string, string>>
	 */
	public function register_field_library( $library ) {
		$library['hidden_field'] = array(
			'label' => __( 'Hidden Field', 'boldform' ),
			'icon'  => 'dashicons-hidden',
			'group' => 'extended',
		);

		return $library;
	}

	/**
	 * Whitelist the `hidden_field` type so it passes the save validation.
	 *
	 * @param array<int, string> $types Allowed field type slugs.
	 * @return array<int, string>
	 */
	public function register_allowed_types( $types ) {
		$types[] = 'hidden_field';

		return $types;
	}

	/**
	 * Persist hidden-field-specific attributes when the form is saved.
	 *
	 * @param array<string, mixed> $extra      Accumulated extra key => value pairs.
	 * @param array<string, mixed> $field      Raw field data from the AJAX request.
	 * @param string               $field_type Field type slug.
	 * @return array<string, mixed>
	 */
	public function register_extra_keys( $extra, $field, $field_type ) {
		if ( 'hidden_field' !== $field_type ) {
			return $extra;
		}

		// Static value or the name of a URL param / meta key.
		$extra['hidden_value'] = isset( $field['hidden_value'] )
			? sanitize_text_field( (string) $field['hidden_value'] )
			: '';

		// Data source — must be one of the known slugs.
		$source_raw = isset( $field['hidden_source'] ) ? (string) $field['hidden_source'] : 'static';
		$extra['hidden_source'] = in_array( $source_raw, self::ALLOWED_SOURCES, true )
			? $source_raw
			: 'static';

		return $extra;
	}

	// =========================================================================
	// Frontend rendering
	// =========================================================================

	/**
	 * Render the entire hidden field via boldform_render_field.
	 *
	 * Returning a non-empty string short-circuits Core's field renderer, so the
	 * field is emitted with NO wrapper <div> and NO <label> — just the bare
	 * <input type="hidden">. The value is resolved server-side based on
	 * `hidden_source`. When the field type is not `hidden_field` the original
	 * (empty) HTML is returned unmodified so Core continues its normal pipeline.
	 *
	 * The input `name` is derived exactly as Core derives it in render_field()
	 * (`boldform_` + sanitize_html_class( id )) so the submitted value lands under
	 * the expected key.
	 *
	 * @param string               $html  Current HTML (empty by default).
	 * @param string               $type  Field type slug.
	 * @param array<string, mixed> $field Full field definition array.
	 * @param int                  $index Field index within the form structure.
	 * @return string  Rendered HTML.
	 */
	public function render_field( $html, $type, $field, $index ) {
		if ( 'hidden_field' !== $type ) {
			return $html;
		}

		$field_id   = ! empty( $field['id'] ) ? sanitize_html_class( (string) $field['id'] ) : 'field_' . (int) $index;
		$field_name = 'boldform_' . $field_id;

		$resolved_value = $this->resolve_value( $field );

		return sprintf(
			'<input type="hidden" name="%s" value="%s">',
			esc_attr( $field_name ),
			esc_attr( $resolved_value )
		);
	}

	/**
	 * Overwrites submitted hidden-field values with their server-resolved value for
	 * sources that are authoritative at submission time, so the stored value cannot
	 * be tampered client-side.
	 *
	 * Only `static`, `user_id`, `user_email` and `user_login` are re-resolved — these
	 * are fully known on the server during the submit request. `url_param`, `post_id`
	 * and `referrer` are render-context values that cannot be re-derived on submit
	 * (the POST has no query param / post context / original referrer), so their
	 * posted value is trusted as captured at render time.
	 *
	 * Hooked to `boldform_submission_request`.
	 *
	 * @param array<string, mixed>             $request Raw request payload.
	 * @param int                              $form_id Form ID.
	 * @param array<int, array<string, mixed>> $fields  Flattened field definitions.
	 * @return array<string, mixed>
	 */
	public function enforce_server_values( $request, $form_id, $fields ) {
		if ( ! is_array( $fields ) ) {
			return $request;
		}

		$server_sources = array( 'static', 'user_id', 'user_email', 'user_login' );

		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || 'hidden_field' !== ( $field['type'] ?? '' ) ) {
				continue;
			}

			$source = isset( $field['hidden_source'] ) && in_array( $field['hidden_source'], self::ALLOWED_SOURCES, true )
				? (string) $field['hidden_source']
				: 'static';

			if ( ! in_array( $source, $server_sources, true ) ) {
				continue;
			}

			$field_id = ! empty( $field['id'] ) ? sanitize_html_class( (string) $field['id'] ) : '';

			if ( '' === $field_id ) {
				continue;
			}

			$request[ 'boldform_' . $field_id ] = $this->resolve_value( $field );
		}

		return $request;
	}

	// =========================================================================
	// Value resolution
	// =========================================================================

	/**
	 * Resolve the runtime value of the hidden field based on its configured source.
	 *
	 * @param array<string, mixed> $field Full field definition array.
	 * @return string  The resolved, sanitized value.
	 */
	private function resolve_value( $field ) {
		$source       = isset( $field['hidden_source'] ) && in_array( $field['hidden_source'], self::ALLOWED_SOURCES, true )
			? (string) $field['hidden_source']
			: 'static';
		$hidden_value = isset( $field['hidden_value'] ) ? (string) $field['hidden_value'] : '';

		switch ( $source ) {

			case 'static':
				return sanitize_text_field( $hidden_value );

			case 'url_param':
				// $hidden_value holds the query-parameter name.
				if ( '' === $hidden_value ) {
					return '';
				}
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading a URL param, not an action.
				$param = isset( $_GET[ $hidden_value ] ) ? wp_unslash( $_GET[ $hidden_value ] ) : '';
				return sanitize_text_field( (string) $param );

			case 'user_id':
				return (string) get_current_user_id();

			case 'user_email':
				$user = wp_get_current_user();
				return ( $user && $user->exists() ) ? sanitize_email( $user->user_email ) : '';

			case 'user_login':
				$user = wp_get_current_user();
				return ( $user && $user->exists() ) ? sanitize_user( $user->user_login ) : '';

			case 'post_id':
				$post_id = get_the_ID();
				return $post_id ? (string) $post_id : '';

			case 'referrer':
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- guarded by isset.
				$referrer = isset( $_SERVER['HTTP_REFERER'] ) ? wp_unslash( $_SERVER['HTTP_REFERER'] ) : '';
				return sanitize_url( (string) $referrer );

			default:
				return '';
		}
	}
}
