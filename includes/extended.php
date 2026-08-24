<?php
/**
 * BoldForm extended feature set.
 *
 * Composed into the standalone plugin; the plugin header lives in boldform.php.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * The plugin root file defines this before requiring either half, so this guard
 * never actually fires. It carries the product version rather than the source
 * half's own release for the benefit of anyone reading it.
 */
if ( ! defined( 'BOLDFORM_EXT_VERSION' ) ) {
	define( 'BOLDFORM_EXT_VERSION', '1.0.0' );
}
if ( ! defined( 'BOLDFORM_EXT_FILE' ) ) {
	define( 'BOLDFORM_EXT_FILE', dirname( __DIR__ ) . '/boldform.php' );
}
if ( ! defined( 'BOLDFORM_EXT_PATH' ) ) {
	define( 'BOLDFORM_EXT_PATH', plugin_dir_path( dirname( __FILE__ ) ) );
}
if ( ! defined( 'BOLDFORM_EXT_URL' ) ) {
	define( 'BOLDFORM_EXT_URL', plugin_dir_url( dirname( __FILE__ ) ) );
}
define( 'BOLDFORM_EXT_MODULES', BOLDFORM_EXT_PATH . 'modules/' );

require_once BOLDFORM_EXT_PATH . 'includes/class-boldform-ext-activator.php';
require_once BOLDFORM_EXT_PATH . 'includes/class-boldform-ext-loader.php';
require_once BOLDFORM_EXT_PATH . 'includes/class-boldform-ext-merge-tags.php';
require_once BOLDFORM_EXT_PATH . 'includes/class-boldform-ext-templates.php';
require_once BOLDFORM_EXT_PATH . 'includes/class-boldform-ext.php';
// Payment settings required early so BoldForm_Ext_Payment_Settings is available on admin_init.
require_once BOLDFORM_EXT_MODULES . 'payments/class-boldform-ext-payment-settings.php';

register_activation_hook( BOLDFORM_EXT_FILE, array( 'BoldForm_Ext_Activator', 'activate' ) );

// Run DB migrations when the stored version is outdated.
add_action( 'plugins_loaded', function () {
	if ( get_option( 'boldform_ext_db_version' ) !== BOLDFORM_EXT_VERSION ) {
		BoldForm_Ext_Activator::activate();
	}
} );


/*
 * Suppress every upgrade and locked-feature surface.
 *
 * The core renders its own upsell chrome -- the Field Library's locked premium
 * card, the template library's locked rows, the Entries screen's locked export
 * formats, and the generic "Upgrade" CTAs -- behind these four switches, because
 * in the free plugin those features genuinely are absent. Here they are all
 * present and paid for, so every one of them is turned off at the switch rather
 * than patched out of the twelve files that draw it. Anything the core adds later
 * behind the same switches is suppressed automatically.
 */
add_filter( 'boldform_show_upgrade_cta', '__return_false' );
add_filter( 'boldform_show_locked_fields_teaser', '__return_false' );
add_filter( 'boldform_show_locked_templates_teaser', '__return_false' );
add_filter( 'boldform_show_locked_export_teaser', '__return_false' );

/**
 * Returns the BoldForm singleton instance.
 *
 * @return BoldForm_Ext
 */
function boldform_ext() {
	return BoldForm_Ext::get_instance();
}

// Mark the Integrations page's static Extended-only entries as "locked" (with a
// link to activate) instead of leaving them as a plain upsell, whenever Extended
// is installed but its license isn't active. Registered unconditionally
// (outside the module/license gate in BoldForm_Ext::register_hooks()) so it
// still runs while every module stays dormant. This decorates the SAME data
// array BoldForm_Ext_Integrations::register_type_defs() would otherwise
// populate — all the "why is this locked" reasoning stays in Extended; Core only
// ever reads plain keys off each entry ('extended', now also 'locked'/'locked_url'),
// same as it always has. When the license is valid, this is a no-op: either
// the Integrations module already replaced the entry (removing 'extended'), or the
// module is deliberately switched off, which is a separate settings choice
// this filter doesn't second-guess.
add_filter(
	'boldform_integration_type_defs',
	function ( $defs ) {
		// D-04: nothing is locked. Every integration ships enabled and the
		// licence governs updates and support only, so the lock decoration this
		// callback used to apply while unlicensed is gone. Left registered as a
		// pass-through so the filter's contract is unchanged for other callers.
		return $defs;
	}
);

// Wording for the lock the filter above applies. Core's generic default says only
// "Unlock this integration" — it has no way to know a license is involved — so Extended
// supplies the real reason here, matching the Field Library and template teasers.
add_filter(
	'boldform_integration_lock_title',
	function ( $title ) {
		// No integration is locked, so there is no lock to explain.
		return $title;
	}
);

/**
 * Whether the extended feature set may boot.
 *
 * In the standalone build the core and the extended modules ship as one plugin, so
 * the core is by definition exactly the version composed in. The dependency gate
 * the add-on used against a separately-released free plugin has no meaning here and
 * is removed wholesale: keeping the version_compare() would test the product's own
 * marketing version against a floor inherited from the add-on, which fails, and the
 * failure is silent -- every module goes inert while the plugin looks healthy.
 *
 * @return bool Always true.
 */
function boldform_core_is_compatible() {
	return true;
}

// Register Extended field types and groups at file load time.
add_filter( 'boldform_field_library', function ( $library ) {
	// No Extended field may be OFFERED without an active license — even the always-on
	// field-type providers below. NOTE: the save-time `boldform_allowed_field_types`
	// allowlist stays permissive regardless of license, so fields already placed in
	// existing forms are never stripped when a form is re-saved while unlicensed.
	// D-04: no licence gate. Module toggles below still apply -- turning a
	// feature off still removes its fields -- but never activating a licence
	// does not.

	// Fields belonging to a TOGGLEABLE feature module appear in the builder
	// palette only while that module is enabled — so turning a feature off also
	// removes its fields, matching the toggle's intent. The always-on field
	// providers below are not gated. NOTE: the save-time `boldform_allowed_field_types`
	// allowlist stays permissive on purpose, so fields already placed in existing
	// forms are never stripped when a form is re-saved with the module disabled.
	$module_on = static function ( $key ) {
		return ! function_exists( 'boldform_ext' ) || boldform_ext()->is_module_enabled( $key );
	};

	if ( $module_on( 'multi_page' ) ) {
		$library['page_break'] = array(
			'label' => __( 'Page Break', 'boldform' ),
			'icon'  => 'dashicons-layout',
			'group' => 'extended',
		);
	}

	if ( $module_on( 'payments' ) ) {
		$library['product'] = array(
			'label' => __( 'Payment Item', 'boldform' ),
			'icon'  => 'dashicons-tag',
			'group' => 'extended',
		);
		$library['quantity'] = array(
			'label' => __( 'Quantity', 'boldform' ),
			'icon'  => 'dashicons-plus-alt2',
			'group' => 'extended',
		);
		$library['custom_amount'] = array(
			'label' => __( 'Custom Amount', 'boldform' ),
			'icon'  => 'dashicons-edit',
			'group' => 'extended',
		);
		$library['order_summary'] = array(
			'label' => __( 'Order Summary', 'boldform' ),
			'icon'  => 'dashicons-list-view',
			'group' => 'extended',
		);
	}
	$library['calculation'] = array(
		'label' => __( 'Calculation', 'boldform' ),
		'icon'  => 'dashicons-calculator',
		'group' => 'extended',
	);
	$library['image_choice'] = array(
		'label' => __( 'Image Choice', 'boldform' ),
		'icon'  => 'dashicons-format-image',
		'group' => 'extended',
	);
	$library['repeater'] = array(
		'label' => __( 'Repeater', 'boldform' ),
		'icon'  => 'dashicons-editor-table',
		'group' => 'extended',
	);
	$library['signature'] = array(
		'label' => __( 'Signature', 'boldform' ),
		'icon'  => 'dashicons-edit',
		'group' => 'extended',
	);
	$library['hidden_field'] = array(
		'label' => __( 'Hidden Field', 'boldform' ),
		'icon'  => 'dashicons-hidden',
		'group' => 'extended',
	);
	$library['password_field'] = array(
		'label' => __( 'Password', 'boldform' ),
		'icon'  => 'dashicons-lock',
		'group' => 'extended',
	);
	$library['rich_text'] = array(
		'label' => __( 'Rich Text Editor', 'boldform' ),
		'icon'  => 'dashicons-editor-bold',
		'group' => 'extended',
	);
	$library['date_range'] = array(
		'label' => __( 'Date Range', 'boldform' ),
		'icon'  => 'dashicons-calendar-alt',
		'group' => 'extended',
	);
	$library['nps'] = array(
		'label' => __( 'NPS Rating', 'boldform' ),
		'icon'  => 'dashicons-chart-bar',
		'group' => 'extended',
	);
	$library['matrix'] = array(
		'label' => __( 'Matrix / Grid', 'boldform' ),
		'icon'  => 'dashicons-grid-view',
		'group' => 'extended',
	);
	$library['lookup'] = array(
		'label' => __( 'Lookup / Autocomplete', 'boldform' ),
		'icon'  => 'dashicons-search',
		'group' => 'extended',
	);
	$library['geolocation'] = array(
		'label' => __( 'Geolocation', 'boldform' ),
		'icon'  => 'dashicons-location',
		'group' => 'extended',
	);
	if ( $module_on( 'color_picker' ) ) {
		$library['color'] = array(
			'label' => __( 'Color Picker', 'boldform' ),
			'icon'  => 'dashicons-art',
			'group' => 'extended',
		);
	}
	return $library;
} );

add_filter( 'boldform_builder_fields', function ( $fields ) {
	// Same license gate as boldform_field_library.
	// D-04: no licence gate. Module toggles below still apply -- turning a
	// feature off still removes its fields -- but never activating a licence
	// does not.

	// Same module-toggle gating as boldform_field_library: a toggleable module's
	// fields are offered only while that module is enabled.
	$module_on = static function ( $key ) {
		return ! function_exists( 'boldform_ext' ) || boldform_ext()->is_module_enabled( $key );
	};

	if ( $module_on( 'multi_page' ) && ! isset( $fields['page_break'] ) ) {
		$fields['page_break'] = array(
			'label' => __( 'Page Break', 'boldform' ),
			'icon'  => 'dashicons-layout',
			'group' => 'extended',
		);
	}
	if ( $module_on( 'payments' ) ) {
		if ( ! isset( $fields['product'] ) ) {
			$fields['product'] = array(
				'label' => __( 'Payment Item', 'boldform' ),
				'icon'  => 'dashicons-tag',
				'group' => 'extended',
			);
		}
		if ( ! isset( $fields['quantity'] ) ) {
			$fields['quantity'] = array(
				'label' => __( 'Quantity', 'boldform' ),
				'icon'  => 'dashicons-plus-alt2',
				'group' => 'extended',
			);
		}
		if ( ! isset( $fields['custom_amount'] ) ) {
			$fields['custom_amount'] = array(
				'label' => __( 'Custom Amount', 'boldform' ),
				'icon'  => 'dashicons-edit',
				'group' => 'extended',
			);
		}
		if ( ! isset( $fields['order_summary'] ) ) {
			$fields['order_summary'] = array(
				'label' => __( 'Order Summary', 'boldform' ),
				'icon'  => 'dashicons-list-view',
				'group' => 'extended',
			);
		}
	}
	if ( ! isset( $fields['calculation'] ) ) {
		$fields['calculation'] = array(
			'label' => __( 'Calculation', 'boldform' ),
			'icon'  => 'dashicons-calculator',
			'group' => 'extended',
		);
	}
	if ( ! isset( $fields['image_choice'] ) ) {
		$fields['image_choice'] = array(
			'label' => __( 'Image Choice', 'boldform' ),
			'icon'  => 'dashicons-format-image',
			'group' => 'extended',
		);
	}
	if ( ! isset( $fields['repeater'] ) ) {
		$fields['repeater'] = array(
			'label' => __( 'Repeater', 'boldform' ),
			'icon'  => 'dashicons-editor-table',
			'group' => 'extended',
		);
	}
	if ( ! isset( $fields['signature'] ) ) {
		$fields['signature'] = array(
			'label' => __( 'Signature', 'boldform' ),
			'icon'  => 'dashicons-edit',
			'group' => 'extended',
		);
	}
	if ( ! isset( $fields['hidden_field'] ) ) {
		$fields['hidden_field'] = array(
			'label' => __( 'Hidden Field', 'boldform' ),
			'icon'  => 'dashicons-hidden',
			'group' => 'extended',
		);
	}
	if ( ! isset( $fields['password_field'] ) ) {
		$fields['password_field'] = array( 'label' => __( 'Password', 'boldform' ), 'icon' => 'dashicons-lock', 'group' => 'extended' );
	}
	if ( ! isset( $fields['rich_text'] ) ) {
		$fields['rich_text'] = array( 'label' => __( 'Rich Text Editor', 'boldform' ), 'icon' => 'dashicons-editor-bold', 'group' => 'extended' );
	}
	if ( ! isset( $fields['date_range'] ) ) {
		$fields['date_range'] = array( 'label' => __( 'Date Range', 'boldform' ), 'icon' => 'dashicons-calendar-alt', 'group' => 'extended' );
	}
	if ( ! isset( $fields['nps'] ) ) {
		$fields['nps'] = array( 'label' => __( 'NPS Rating', 'boldform' ), 'icon' => 'dashicons-chart-bar', 'group' => 'extended' );
	}
	if ( ! isset( $fields['matrix'] ) ) {
		$fields['matrix'] = array( 'label' => __( 'Matrix / Grid', 'boldform' ), 'icon' => 'dashicons-grid-view', 'group' => 'extended' );
	}
	if ( ! isset( $fields['lookup'] ) ) {
		$fields['lookup'] = array( 'label' => __( 'Lookup / Autocomplete', 'boldform' ), 'icon' => 'dashicons-search', 'group' => 'extended' );
	}
	if ( ! isset( $fields['geolocation'] ) ) {
		$fields['geolocation'] = array( 'label' => __( 'Geolocation', 'boldform' ), 'icon' => 'dashicons-location', 'group' => 'extended' );
	}
	if ( $module_on( 'color_picker' ) && ! isset( $fields['color'] ) ) {
		$fields['color'] = array( 'label' => __( 'Color Picker', 'boldform' ), 'icon' => 'dashicons-art', 'group' => 'extended' );
	}
	return $fields;
} );

add_filter( 'boldform_builder_field_groups', function ( $groups ) {
	// Same license gate as boldform_field_library/boldform_builder_fields, which
	// this group exists to hold: without it, the group heading would render with
	// zero fields under it (both of those filters correctly return nothing while
	// unlicensed) — a dead heading with nothing underneath it.
	// D-04: no licence gate. Module toggles below still apply -- turning a
	// feature off still removes its fields -- but never activating a licence
	// does not.
	$groups['extended'] = __( 'Advanced Fields', 'boldform' );
	return $groups;
} );

add_filter( 'boldform_allowed_field_types', function ( $types ) {
	$types[] = 'page_break';
	$types[] = 'product';
	$types[] = 'quantity';
	$types[] = 'custom_amount';
	$types[] = 'order_summary';
	$types[] = 'calculation';
	$types[] = 'image_choice';
	$types[] = 'repeater';
	$types[] = 'signature';
	$types[] = 'hidden_field';
	$types[] = 'password_field';
	$types[] = 'rich_text';
	$types[] = 'date_range';
	$types[] = 'nps';
	$types[] = 'matrix';
	$types[] = 'lookup';
	$types[] = 'geolocation';
	// Kept unconditional (even when the Color Picker feature is toggled off) so a
	// form already using a colour field is never stripped when it is re-saved.
	$types[] = 'color';
	return $types;
} );

/**
 * Persist extra attributes for Extended payment-related field types.
 */
add_filter( 'boldform_field_extra_keys', function ( $extra, $field, $field_type ) {

	if ( 'product' === $field_type ) {
		$raw_opts = isset( $field['product_options'] ) && is_array( $field['product_options'] ) ? $field['product_options'] : array();
		$opts     = array();
		foreach ( $raw_opts as $opt ) {
			if ( ! is_array( $opt ) ) { continue; }
			$opts[] = array(
				'label' => isset( $opt['label'] ) ? sanitize_text_field( (string) $opt['label'] ) : '',
				'price' => isset( $opt['price'] ) ? round( (float) $opt['price'], 2 ) : 0.00,
			);
		}
		$extra['product_options'] = $opts;
		$extra['product_style']   = isset( $field['product_style'] ) && in_array( $field['product_style'], array( 'radio', 'select' ), true ) ? $field['product_style'] : 'radio';
	}

	if ( 'quantity' === $field_type ) {
		$extra['linked_product'] = isset( $field['linked_product'] ) ? sanitize_key( (string) $field['linked_product'] ) : '';
		$extra['qty_min']        = isset( $field['qty_min'] ) && '' !== $field['qty_min'] ? max( 0, absint( $field['qty_min'] ) ) : 1;
		$extra['qty_max']        = isset( $field['qty_max'] ) && '' !== $field['qty_max'] ? absint( $field['qty_max'] ) : '';
		$extra['qty_default']    = isset( $field['qty_default'] ) && '' !== $field['qty_default'] ? max( 1, absint( $field['qty_default'] ) ) : 1;
	}

	if ( 'custom_amount' === $field_type ) {
		// "Set Amount Limits" gates whether amount_min/amount_max apply at all. The
		// bounds are still persisted while the switch is off, so toggling it back on
		// restores what the admin configured instead of resetting to blank.
		//
		// A field saved before the switch existed carries no amount_limits key. Infer
		// it from the stored values rather than defaulting to off, so upgrading never
		// silently drops a minimum an admin had deliberately set. amount_min was
		// seeded at 0.00 on every field, so only a positive value counts.
		if ( array_key_exists( 'amount_limits', $field ) ) {
			$extra['amount_limits'] = ! empty( $field['amount_limits'] );
		} else {
			$legacy_min = isset( $field['amount_min'] ) && '' !== $field['amount_min'] ? (float) $field['amount_min'] : 0.0;
			$legacy_max = isset( $field['amount_max'] ) && '' !== $field['amount_max'] ? (float) $field['amount_max'] : 0.0;
			$extra['amount_limits'] = $legacy_min > 0 || $legacy_max > 0;
		}

		$extra['amount_min'] = isset( $field['amount_min'] ) && '' !== $field['amount_min'] ? round( (float) $field['amount_min'], 2 ) : '';
		$extra['amount_max'] = isset( $field['amount_max'] ) && '' !== $field['amount_max'] ? round( (float) $field['amount_max'], 2 ) : '';

		// Empty by default: a donation box pre-filled with 0.00 forces every visitor
		// to clear it first. Only a deliberate positive value pre-fills the input.
		$extra['amount_default'] = isset( $field['amount_default'] ) && '' !== $field['amount_default'] && (float) $field['amount_default'] > 0
			? round( (float) $field['amount_default'], 2 )
			: '';
	}

	if ( 'order_summary' === $field_type ) {
		// No extra keys needed — order_summary auto-discovers all product/quantity/custom_amount fields.
	}

	if ( 'calculation' === $field_type ) {
		$extra['calc_formula']  = isset( $field['calc_formula'] ) ? sanitize_text_field( (string) $field['calc_formula'] ) : '';
		$extra['calc_decimals'] = isset( $field['calc_decimals'] ) ? max( 0, min( 10, (int) $field['calc_decimals'] ) ) : 2;
		$extra['calc_prefix']   = isset( $field['calc_prefix'] ) ? sanitize_text_field( (string) $field['calc_prefix'] ) : '';
		$extra['calc_suffix']   = isset( $field['calc_suffix'] ) ? sanitize_text_field( (string) $field['calc_suffix'] ) : '';
	}

	if ( 'image_choice' === $field_type ) {
		$raw_ic_opts = isset( $field['image_choice_options'] ) ? $field['image_choice_options'] : array();
		// Accept either an array or a JSON string from the builder.
		if ( is_string( $raw_ic_opts ) ) {
			$decoded_ic  = json_decode( $raw_ic_opts, true );
			$raw_ic_opts = is_array( $decoded_ic ) ? $decoded_ic : array();
		}
		$ic_opts = array();
		if ( is_array( $raw_ic_opts ) ) {
			foreach ( $raw_ic_opts as $ic_opt ) {
				if ( ! is_array( $ic_opt ) ) {
					continue;
				}
				$ic_opts[] = array(
					'label'     => isset( $ic_opt['label'] )     ? sanitize_text_field( (string) $ic_opt['label'] )     : '',
					'value'     => isset( $ic_opt['value'] )     ? sanitize_text_field( (string) $ic_opt['value'] )     : '',
					'image_url' => isset( $ic_opt['image_url'] ) ? esc_url_raw( (string) $ic_opt['image_url'] )         : '',
				);
			}
		}
		// Store as JSON string — the render helper json_decodes it at output time.
		$extra['image_choice_options']    = wp_json_encode( $ic_opts );
		$ic_type                          = isset( $field['image_choice_type'] ) && 'checkbox' === $field['image_choice_type'] ? 'checkbox' : 'radio';
		$extra['image_choice_type']       = $ic_type;
		$ic_cols                          = isset( $field['image_choice_columns'] ) ? (int) $field['image_choice_columns'] : 3;
		$extra['image_choice_columns']    = in_array( $ic_cols, array( 2, 3, 4, 5, 6 ), true ) ? $ic_cols : 3;
		$extra['image_choice_img_height'] = isset( $field['image_choice_img_height'] ) ? max( 60, min( 600, (int) $field['image_choice_img_height'] ) ) : 160;
	}

	if ( 'repeater' === $field_type ) {
		// Reuse the module's canonical sub-field sanitizer so the allowed sub-types,
		// per-sub-field option handling and field shape live in ONE place — the save
		// path and the render path can never drift. (The module class is loaded at
		// plugin bootstrap, so it is always available when this filter fires on save.)
		$rep_fields = BoldForm_Ext_Repeater::sanitize_sub_fields(
			isset( $field['repeater_fields'] ) ? $field['repeater_fields'] : array()
		);
		$extra['repeater_fields']       = wp_json_encode( $rep_fields );
		$extra['repeater_columns']      = isset( $field['repeater_columns'] ) ? max( 1, min( 4, (int) $field['repeater_columns'] ) ) : 2;
		$extra['repeater_min_rows']     = isset( $field['repeater_min_rows'] ) ? max( 1, min( 10, (int) $field['repeater_min_rows'] ) ) : 1;
		$extra['repeater_max_rows']     = isset( $field['repeater_max_rows'] ) ? max( 1, min( 20, (int) $field['repeater_max_rows'] ) ) : 5;
		$extra['repeater_add_label']    = isset( $field['repeater_add_label'] )    && '' !== $field['repeater_add_label']    ? sanitize_text_field( (string) $field['repeater_add_label'] )    : 'Add Row';
		$extra['repeater_remove_label'] = isset( $field['repeater_remove_label'] ) && '' !== $field['repeater_remove_label'] ? sanitize_text_field( (string) $field['repeater_remove_label'] ) : 'Remove';
	}

	if ( 'password_field' === $field_type ) {
		$extra['confirm_password'] = ! empty( $field['confirm_password'] );
	}

	if ( 'rich_text' === $field_type ) {
		$extra['rte_height'] = isset( $field['rte_height'] ) ? max( 100, min( 800, (int) $field['rte_height'] ) ) : 200;
	}

	if ( 'date_range' === $field_type ) {
		$extra['date_range_format']    = isset( $field['date_range_format'] ) ? sanitize_text_field( (string) $field['date_range_format'] ) : 'Y-m-d';
		$extra['date_range_separator'] = isset( $field['date_range_separator'] ) ? sanitize_text_field( (string) $field['date_range_separator'] ) : ' to ';
		$extra['date_range_min_days']  = isset( $field['date_range_min_days'] ) && '' !== $field['date_range_min_days'] ? max( 0, (int) $field['date_range_min_days'] ) : '';
		$extra['date_range_max_days']  = isset( $field['date_range_max_days'] ) && '' !== $field['date_range_max_days'] ? max( 1, (int) $field['date_range_max_days'] ) : '';
	}

	if ( 'nps' === $field_type ) {
		$extra['nps_low_label']  = isset( $field['nps_low_label'] )  ? sanitize_text_field( (string) $field['nps_low_label'] )  : 'Not likely';
		$extra['nps_high_label'] = isset( $field['nps_high_label'] ) ? sanitize_text_field( (string) $field['nps_high_label'] ) : 'Extremely likely';
		// Zone colours — empty string means "use the semantic default" (kept out of the
		// inline style so the CSS fallback applies). sanitize_hex_color rejects junk.
		foreach ( array( 'nps_detractor_color', 'nps_passive_color', 'nps_promoter_color' ) as $nps_color_key ) {
			$extra[ $nps_color_key ] = isset( $field[ $nps_color_key ] ) ? (string) sanitize_hex_color( (string) $field[ $nps_color_key ] ) : '';
		}
	}

	if ( 'matrix' === $field_type ) {
		$raw_rows = isset( $field['matrix_rows'] ) ? $field['matrix_rows'] : array();
		if ( is_string( $raw_rows ) ) { $raw_rows = json_decode( $raw_rows, true ) ?: array(); }
		$raw_cols = isset( $field['matrix_columns'] ) ? $field['matrix_columns'] : array();
		if ( is_string( $raw_cols ) ) { $raw_cols = json_decode( $raw_cols, true ) ?: array(); }
		$extra['matrix_rows']    = wp_json_encode( array_map( 'sanitize_text_field', array_filter( (array) $raw_rows ) ) );
		$extra['matrix_columns'] = wp_json_encode( array_map( 'sanitize_text_field', array_filter( (array) $raw_cols ) ) );
		$extra['matrix_type']    = isset( $field['matrix_type'] ) && 'checkbox' === $field['matrix_type'] ? 'checkbox' : 'radio';
	}

	if ( 'lookup' === $field_type ) {
		$raw_items = isset( $field['lookup_items'] ) ? $field['lookup_items'] : array();
		if ( is_string( $raw_items ) ) { $raw_items = json_decode( $raw_items, true ) ?: array(); }
		$extra['lookup_items']       = wp_json_encode( array_map( 'sanitize_text_field', array_filter( (array) $raw_items ) ) );
		$extra['lookup_min_chars']   = isset( $field['lookup_min_chars'] ) ? max( 1, min( 5, (int) $field['lookup_min_chars'] ) ) : 2;
		$extra['lookup_max_results'] = isset( $field['lookup_max_results'] ) ? max( 3, min( 20, (int) $field['lookup_max_results'] ) ) : 8;
		$extra['lookup_allow_custom'] = ! empty( $field['lookup_allow_custom'] );
	}

	if ( 'geolocation' === $field_type ) {
		$extra['geo_show_map']     = ! empty( $field['geo_show_map'] );
		$extra['geo_map_height']   = isset( $field['geo_map_height'] ) ? max( 150, min( 600, (int) $field['geo_map_height'] ) ) : 250;
		$extra['geo_store_format'] = isset( $field['geo_store_format'] ) && in_array( $field['geo_store_format'], array( 'latlng', 'address', 'both' ), true ) ? $field['geo_store_format'] : 'both';
	}

	return $extra;
}, 10, 3 );

// Enhance builder: add page_break to JS field library and special types.
add_action( 'admin_enqueue_scripts', function () {
	if ( ! wp_script_is( 'boldform-builder', 'enqueued' ) ) {
		return;
	}

	wp_add_inline_style( 'boldform-builder', '
		.boldform-canvas-page-break {
			display: flex;
			align-items: center;
			gap: 8px;
			padding: 12px 16px;
			background: var(--bf-field-bg, #f9fafb);
			border: 2px dashed var(--bf-field-border, #d1d5db);
			border-radius: var(--bf-field-radius, 12px);
			color: #374151;
			font-weight: 600;
			font-size: 13px;
		}
		.boldform-canvas-page-break .dashicons {
			font-size: 18px;
			width: 18px;
			height: 18px;
			color: #6b7280;
		}
		.boldform-canvas-page-break__title {
			font-weight: 400;
			color: #6b7280;
		}
	' );
}, 20 );

add_filter( 'boldform_builder_localize_data', function ( $data ) {
	// hasExtended / extModules stay populated regardless of license — they are status
	// info other builder UI reads (e.g. template-requirement warnings), not a
	// feature grant. extFileSize IS a feature grant (it swaps in a real, working
	// "Max file size" control — see builder.js) so it must follow the same license
	// gate as fieldLibrary/extTemplates below, not stay unconditionally true.
	// D-04: the builder receives the full premium payload unconditionally.
	// The unlicensed branch that stripped extFileSize and extTemplates here is
	// removed outright.

	$data['fieldLibrary']['page_break'] = array(
		'label' => __( 'Page Break', 'boldform' ),
		'icon'  => 'dashicons-layout',
		'group' => 'extended',
	);
	$data['fieldLibrary']['product'] = array(
		'label' => __( 'Payment Item', 'boldform' ),
		'icon'  => 'dashicons-tag',
		'group' => 'extended',
	);
	$data['fieldLibrary']['quantity'] = array(
		'label' => __( 'Quantity', 'boldform' ),
		'icon'  => 'dashicons-plus-alt2',
		'group' => 'extended',
	);
	$data['fieldLibrary']['custom_amount'] = array(
		'label' => __( 'Custom Amount', 'boldform' ),
		'icon'  => 'dashicons-edit',
		'group' => 'extended',
	);

	// The builder canvas previews payment amounts, so it needs the configured
	// currency symbol rather than a hard-coded "$". Core reads this defensively
	// and falls back to "$" when the add-on is absent.
	if ( class_exists( 'BoldForm_Ext_Payment_Settings' ) ) {
		$payment_global               = BoldForm_Ext_Payment_Settings::get();
		$data['paymentCurrencySymbol'] = BoldForm_Ext_Payment_Settings::get_currency_symbol( $payment_global['currency'] ?? 'USD' );
	}
	$data['fieldLibrary']['order_summary'] = array(
		'label' => __( 'Order Summary', 'boldform' ),
		'icon'  => 'dashicons-list-view',
		'group' => 'extended',
	);
	$data['fieldLibrary']['calculation'] = array(
		'label' => __( 'Calculation', 'boldform' ),
		'icon'  => 'dashicons-calculator',
		'group' => 'extended',
	);
	$data['fieldLibrary']['image_choice'] = array(
		'label' => __( 'Image Choice', 'boldform' ),
		'icon'  => 'dashicons-format-image',
		'group' => 'extended',
	);
	$data['fieldLibrary']['repeater'] = array(
		'label' => __( 'Repeater', 'boldform' ),
		'icon'  => 'dashicons-editor-table',
		'group' => 'extended',
	);
	$data['fieldLibrary']['signature'] = array(
		'label' => __( 'Signature', 'boldform' ),
		'icon'  => 'dashicons-edit',
		'group' => 'extended',
	);
	$data['fieldLibrary']['hidden_field'] = array(
		'label' => __( 'Hidden Field', 'boldform' ),
		'icon'  => 'dashicons-hidden',
		'group' => 'extended',
	);
	$data['fieldLibrary']['password_field'] = array( 'label' => __( 'Password', 'boldform' ), 'icon' => 'dashicons-lock', 'group' => 'extended' );
	$data['fieldLibrary']['rich_text']      = array( 'label' => __( 'Rich Text Editor', 'boldform' ), 'icon' => 'dashicons-editor-bold', 'group' => 'extended' );
	$data['fieldLibrary']['date_range']     = array( 'label' => __( 'Date Range', 'boldform' ), 'icon' => 'dashicons-calendar-alt', 'group' => 'extended' );
	$data['fieldLibrary']['nps']            = array( 'label' => __( 'NPS Rating', 'boldform' ), 'icon' => 'dashicons-chart-bar', 'group' => 'extended' );
	$data['fieldLibrary']['matrix']         = array( 'label' => __( 'Matrix / Grid', 'boldform' ), 'icon' => 'dashicons-grid-view', 'group' => 'extended' );
	$data['fieldLibrary']['lookup']         = array( 'label' => __( 'Lookup / Autocomplete', 'boldform' ), 'icon' => 'dashicons-search', 'group' => 'extended' );
	$data['fieldLibrary']['geolocation']    = array( 'label' => __( 'Geolocation', 'boldform' ), 'icon' => 'dashicons-location', 'group' => 'extended' );
	$data['extFileSize'] = true;
	$data['hasExtended']      = true;

	// Extended template definitions — passed to JS so the template modal can render
	// previews and load them via applyTemplate(). The full library lives in
	// BoldForm_Ext_Templates so this file stays lean; see that class for the
	// row/column/field contract and the stable-ID rule for calculator formulas.
	$data['extTemplates'] = BoldForm_Ext_Templates::get_all();

	// Current on/off state + label for every toggleable feature module, so the
	// template modal can warn when a template needs a module the user has disabled
	// (a template declares its needs via `requires_modules`). The notice clears
	// automatically once the module is re-enabled.
	$modules = array();
	if ( function_exists( 'boldform_ext' ) ) {
		foreach ( boldform_ext()->get_feature_modules() as $mkey => $minfo ) {
			$modules[ $mkey ] = array(
				'label'  => isset( $minfo['label'] ) ? $minfo['label'] : $mkey,
				'active' => boldform_ext()->is_module_enabled( $mkey ),
			);
		}
	}
	$data['extModules'] = $modules;

	return $data;
} );

/**
 * Whether this front-end request is expected to render a form.
 *
 * Front-end module assets used to load on every page of the site. The comment that
 * used to sit here explained why: a stylesheet has to be enqueued before wp_head()
 * runs, and the form is not rendered until the_content(), so there was nothing to
 * ask. That traded a flash of unstyled form for seven files on every view of every
 * page — including the ones with no form anywhere on them.
 *
 * The question can be answered early after all, from the post WordPress has already
 * queried: a shortcode, a block, or an Elementor widget naming BoldForm. When the
 * answer is yes the stylesheet goes into the head exactly as it did before, so
 * nothing about a real form page changes.
 *
 * It deliberately cannot see a form printed by a theme template calling
 * do_shortcode() directly, and it does not try. Every module below ALSO enqueues
 * from `boldform_form_output`, which fires while the form is actually rendering and
 * catches whatever this missed. Assets enqueued that late print in the footer — the
 * form is styled a moment after it paints rather than never — so the case this
 * cannot predict degrades instead of breaking.
 *
 * @since 1.1.6
 *
 * @return bool
 */
function boldform_ext_page_may_have_form() {
	static $answer = null;

	if ( null !== $answer ) {
		return $answer;
	}

	$found = false;
	$post  = get_post();

	if ( $post instanceof WP_Post ) {
		$found = has_shortcode( (string) $post->post_content, 'boldform' )
			|| has_block( 'boldform/form', $post )
			// Elementor keeps its widget tree in post meta, not in post_content.
			|| false !== strpos( (string) get_post_meta( $post->ID, '_elementor_data', true ), 'boldform' );
	}

	/**
	 * Filters whether BoldForm's front-end module assets load on this request.
	 *
	 * Return true to force them onto a page that renders a form from a template,
	 * a widget, or anywhere else this check cannot see, and get the stylesheet
	 * back into the document head.
	 *
	 * @since 1.1.6
	 *
	 * @param bool $found Whether a form is expected on this request.
	 */
	$answer = (bool) apply_filters( 'boldform_page_may_have_form', $found );

	return $answer;
}

// Register frontend multi-page assets on wp_enqueue_scripts, and enqueue them only
// when this page is expected to show a form. wrap_form_output() enqueues them again
// once it knows a multi-page form is really rendering, which is both the fallback
// for a template-rendered form and the reason a single-page form loads neither.
add_action( 'wp_enqueue_scripts', function () {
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

	if ( boldform_ext_page_may_have_form() ) {
		wp_enqueue_style( 'boldform-ext-multi-page' );
	}

	wp_localize_script(
		'boldform-ext-multi-page',
		'boldformExtMultiPage',
		array(
			'nextText'  => __( 'Next', 'boldform' ),
			'prevText'  => __( 'Previous', 'boldform' ),
			/* translators: 1: current step number, 2: total number of steps (e.g. "Step 2 of 5"). */
			'stepText'  => __( 'Step %1$s of %2$s', 'boldform' ),
			'errorText' => __( 'Please fix the errors above before continuing.', 'boldform' ),
			'requiredText' => __( 'This field is required.', 'boldform' ),
		)
	);
} );

// Load the multi-page step CSS into the Gutenberg block-editor iframe so the
// step chrome (progress bar, counter, Next/Prev) is styled in the preview. With
// block api_version 3 the editor canvas is iframed and only STYLES are copied in
// (scripts are not), so the preview is intentionally static — wrap_form_output
// renders a frozen "step 1" view and hides the submit via a CSS modifier. Gated
// to is_admin() so the front end keeps its conditional per-form enqueue.
add_action( 'enqueue_block_assets', function () {
	if ( ! is_admin() ) {
		return;
	}
	wp_enqueue_style(
		'boldform-ext-multi-page',
		BOLDFORM_EXT_URL . 'modules/multi-page/assets/multi-page.css',
		array(),
		BOLDFORM_EXT_VERSION
	);
} );

// ── License gate for forms that already use Extended fields ───────────────────────
//
// Core owns the field wrapper, the label and the required flag; Extended supplies only
// the control (via boldform_field_control_html). Gating the control alone therefore
// left a label sitting above an empty <div class="__control"></div>, while Core's
// required check — which reads the stored field definition and never asks whether a
// control was rendered — still rejected every submission. The result was a form that
// looked broken and could not be submitted at all, with no way for a visitor to fix
// it. Gating the whole form instead keeps the two halves coherent: either the form
// works, or it is visibly unavailable. Never a half-rendered form, and never a
// submission that silently stores an order with no product, quantity or total.
add_filter( 'boldform_form_output', 'boldform_ext_license_gate_output', 4, 4 );
add_filter( 'boldform_gate_submission', 'boldform_ext_license_gate_submission', 4, 4 );

/**
 * Replaces a form that uses Extended fields with an unavailable notice while gated.
 *
 * Runs at priority 4 so it precedes the Scheduling and Form Locking gates (5) and
 * the Multi-Page wrapper (10) — though none of those register while gated anyway.
 *
 * @param string      $html        Rendered form markup.
 * @param int         $form_id     Form ID.
 * @param object|null $form_record Raw form row.
 * @param array       $settings    Normalised form settings.
 * @return string
 */
function boldform_ext_license_gate_output( $html, $form_id, $form_record, $settings ) {
	if ( ! function_exists( 'boldform_ext' ) ) {
		return $html;
	}

	$ext = boldform_ext();
	if ( ! $ext->gates_ext_content() || ! $ext->form_has_ext_content( $form_record ) ) {
		return $html;
	}

	return boldform_ext_license_gate_notice();
}

/**
 * Rejects a submission to a gated form.
 *
 * The renderer above already replaced the form, so this only ever fires for a
 * directly posted request — but it must exist, or a crafted POST would bypass the
 * gate entirely. Deliberately carries NO editor/admin bypass: a real AJAX submission
 * runs through admin-ajax.php where is_admin() is true, so any such bypass would
 * disable the gate for every genuine submission.
 *
 * @param mixed $block    Existing rejection, or null to allow.
 * @param int   $form_id  Form ID.
 * @param array $settings Normalised form settings.
 * @param array $request  Submitted request data.
 * @return mixed
 */
function boldform_ext_license_gate_submission( $block, $form_id, $settings, $request ) {
	// Honour an earlier gate so this composes with Scheduling, Form Locking, etc.
	if ( is_array( $block ) && isset( $block['success'] ) && false === $block['success'] ) {
		return $block;
	}

	if ( ! function_exists( 'boldform_ext' ) || ! function_exists( 'boldform' ) ) {
		return $block;
	}

	$ext = boldform_ext();
	if ( ! $ext->gates_ext_content() ) {
		return $block;
	}

	// boldform_gate_submission passes no form record, so re-read it — same approach
	// the Webhooks and Entry Limit modules use for their own per-form lookups.
	global $wpdb;
	$table  = boldform()->get_forms_table_name();
	$record = $wpdb->get_row( $wpdb->prepare( "SELECT fields_json FROM {$table} WHERE id = %d", (int) $form_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

	if ( ! $ext->form_has_ext_content( $record ) ) {
		return $block;
	}

	return array(
		'success' => false,
		'message' => __( 'This form is temporarily unavailable. Please try again later.', 'boldform' ),
	);
}

/**
 * Builds the "form unavailable" card shown in place of a gated form.
 *
 * Visitors get a neutral message — the licensing state of the site owner's plugin is
 * none of their business, and naming it would leak commercial detail onto a public
 * page. Administrators additionally get the real reason and a link to fix it, so the
 * cause is obvious from the front end without digging through wp-admin.
 *
 * The stylesheet is enqueued once per request as its own handle rather than as
 * inline CSS on Core's frontend handle, which is not enqueued in block-editor or
 * Elementor preview contexts and would silently drop the addition. Enqueueing at
 * render time is fine: WordPress prints stylesheets registered this late in the
 * footer (see WP_Styles::do_footer_items).
 *
 * @return string Escaped markup.
 */
function boldform_ext_license_gate_notice() {
	static $style_printed = false;

	if ( ! $style_printed ) {
		$style_printed = true;

		$path = BOLDFORM_PATH . 'assets/css/license-gate.css';
		$ver  = file_exists( $path ) ? (string) filemtime( $path ) : BOLDFORM_VERSION;

		wp_enqueue_style(
			'boldform-license-gate',
			BOLDFORM_URL . 'assets/css/license-gate.css',
			array(),
			$ver
		);
	}

	$card = '<div class="bfp-license-gate"><p>'
		. esc_html__( 'This form is temporarily unavailable. Please try again later.', 'boldform' )
		. '</p>';

	if ( current_user_can( 'manage_options' ) ) {
		$card .= '<p class="bfp-license-gate__admin">'
			. esc_html__( 'Only you can see this: one or more fields on this form could not be rendered.', 'boldform' )
			. '</p>';
	}

	return $card . '</div>';
}

// Register multi-page form output wrapper at file load time.
require_once BOLDFORM_EXT_MODULES . 'class-boldform-ext-module-interface.php';
require_once BOLDFORM_EXT_MODULES . 'multi-page/class-boldform-ext-multi-page.php';

// ── Form Scheduling ────────────────────────────────────────────────────────────
require_once BOLDFORM_EXT_MODULES . 'scheduling/class-boldform-ext-scheduling.php';
BoldForm_Ext_Scheduling::boot();
add_filter( 'boldform_form_output', function ( $html, $form_id, $form_record, $settings ) {
	// Gated by the Multi-Page feature toggle AND an active license: when either is
	// off, do not split the form into steps (registered at file load for
	// load-order reasons, so the gate lives here rather than in the module's
	// register_hooks()).
	if ( function_exists( 'boldform_ext' )
		&& ( ! boldform_ext()->is_module_enabled( 'multi_page' ) || boldform_ext()->gates_ext_content() )
	) {
		return $html;
	}
	static $handler = null;
	if ( null === $handler ) {
		$handler = new BoldForm_Ext_Multi_Page( null );
	}
	return $handler->wrap_form_output( $html, $form_id, $form_record, $settings );
}, 10, 4 );

// Extended: Allow configurable max file size per field (overrides Core's fixed 2 MB).
add_filter( 'boldform_max_file_size', function ( $max_mb, $field ) {
	if ( function_exists( 'boldform_ext' ) && boldform_ext()->gates_ext_content() ) {
		return $max_mb;
	}
	if ( isset( $field['max_file_size'] ) && '' !== $field['max_file_size'] && absint( $field['max_file_size'] ) > 0 ) {
		return absint( $field['max_file_size'] );
	}
	return $max_mb;
}, 10, 2 );

// Enqueue multi-page assets on admin form preview page.
add_action( 'boldform_preview_enqueue_assets', function () {
	wp_enqueue_style(
		'boldform-ext-multi-page',
		BOLDFORM_EXT_URL . 'modules/multi-page/assets/multi-page.css',
		array( 'boldform-frontend' ),
		BOLDFORM_EXT_VERSION
	);

	wp_enqueue_script(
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
			/* translators: 1: current step number, 2: total number of steps (e.g. "Step 2 of 5"). */
			'stepText'  => __( 'Step %1$s of %2$s', 'boldform' ),
			'errorText' => __( 'Please fix the errors above before continuing.', 'boldform' ),
			'requiredText' => __( 'This field is required.', 'boldform' ),
		)
	);
} );

/**
 * Render the calculation field control HTML.
 * Hooks into boldform_field_control_html (added in Core shortcode) to inject
 * the custom calculation field markup before Core's generic input fallback.
 */
add_filter( 'boldform_field_control_html', function ( $html, $type, $field_name, $field ) {
	if ( 'calculation' !== $type ) {
		return $html;
	}
	if ( function_exists( 'boldform_ext' ) && boldform_ext()->gates_ext_content() ) {
		return $html;
	}

	$formula  = isset( $field['calc_formula'] )  ? (string) $field['calc_formula']  : '';
	$decimals = isset( $field['calc_decimals'] )  ? max( 0, min( 10, (int) $field['calc_decimals'] ) ) : 2;
	$prefix   = isset( $field['calc_prefix'] )    ? (string) $field['calc_prefix']   : '';
	$suffix   = isset( $field['calc_suffix'] )    ? (string) $field['calc_suffix']   : '';

	// Build the data-bf-calc JSON payload for the frontend engine.
	$calc_config = array(
		'formula'  => $formula,
		'decimals' => $decimals,
		'prefix'   => $prefix,
		'suffix'   => $suffix,
	);

	$raw_zero       = number_format( 0, $decimals, '.', '' );
	$sample_display = $prefix . $raw_zero . $suffix;

	$calc_json = wp_json_encode( $calc_config );
	if ( ! $calc_json ) {
		$calc_json = '{}';
	}

	$output  = '<div class="bf-calc-field-wrap" data-bf-calc="' . esc_attr( $calc_json ) . '">';
	// Hidden input submitted with the form (raw numeric). Server recalculates it anyway.
	$output .= '<input type="hidden" name="' . esc_attr( $field_name ) . '" class="bf-calc-value" value="' . esc_attr( $raw_zero ) . '">';
	// Visible read-only display input — shows prefix + value + suffix. Updated by JS.
	$output .= '<input type="text" class="bf-calc-input" value="' . esc_attr( $sample_display ) . '" readonly aria-readonly="true" tabindex="-1">';
	$output .= '</div>';

	return $output;
}, 10, 4 );

/**
 * Render the image-choice field control HTML.
 * Hooks into boldform_field_control_html to inject the image-choice grid markup
 * before Core's generic input fallback handles unknown field types.
 */
require_once BOLDFORM_EXT_MODULES . 'image-choice/class-boldform-ext-image-choice.php';
add_filter( 'boldform_field_control_html', function ( $html, $type, $field_name, $field ) {
	if ( 'image_choice' !== $type ) {
		return $html;
	}
	if ( function_exists( 'boldform_ext' ) && boldform_ext()->gates_ext_content() ) {
		return $html;
	}

	return BoldForm_Ext_Image_Choice::render_control( $field_name, $field );
}, 10, 4 );

/**
 * Render the repeater field control HTML.
 * Hooks into boldform_field_control_html to inject the repeater rows markup
 * before Core's generic input fallback handles unknown field types.
 */
require_once BOLDFORM_EXT_MODULES . 'repeater/class-boldform-ext-repeater.php';
add_filter( 'boldform_field_control_html', function ( $html, $type, $field_name, $field ) {
	if ( 'repeater' !== $type ) {
		return $html;
	}
	if ( function_exists( 'boldform_ext' ) && boldform_ext()->gates_ext_content() ) {
		return $html;
	}

	return BoldForm_Ext_Repeater::render_control( $field_name, $field );
}, 10, 4 );

/**
 * Render the page_break field via the boldform_render_field hook.
 * Core no longer contains page_break rendering; Extended injects the HTML marker here.
 * The <!--boldform-page-break--> comment is picked up by BoldForm_Ext_Multi_Page::wrap_form_output().
 *
 * Core echoes every field INSIDE its own row/column wrappers
 * (<div class="boldform-form__fields"> → __row → __column). Multiple fields —
 * including a page_break — can therefore live stacked in the SAME column. Because
 * BoldForm_Ext_Multi_Page::split_html_into_pages() splits the rendered fields HTML on
 * the bare marker, a marker sitting mid-column would leave the row/column <div>s
 * unbalanced across the split: page 1 keeps the opening tags while their closes land
 * on page 2, so the browser nests page 2 INSIDE page 1 and it collapses to "empty"
 * once page 1 is hidden. To keep each split half balanced, the marker first CLOSES the
 * current column + row, then REOPENS a fresh full-width row + column for the fields that
 * follow. wp_kses() (Core's field allowlist permits <div class style>) preserves this.
 */
add_filter( 'boldform_render_field', function ( $html, $type, $field, $index ) {
	if ( 'page_break' !== $type ) {
		return $html;
	}
	// Multi-Page disabled (by toggle OR an invalid license): render an existing
	// page break as nothing (no split marker, no row break) so the form is one
	// continuous page. Returning a non-empty comment still short-circuits Core's
	// default field renderer.
	if ( function_exists( 'boldform_ext' )
		&& ( ! boldform_ext()->is_module_enabled( 'multi_page' ) || boldform_ext()->gates_ext_content() )
	) {
		return '<!--boldform-page-break-disabled-->';
	}
	return '</div></div>'
		. '<!--boldform-page-break-->'
		. '<div class="boldform-form__row"><div class="boldform-form__column" style="width:100%;">';
}, 10, 4 );

/**
 * Skip page_break fields during form submission processing.
 * Core removed page_break from its own skip list; Extended re-adds it here so the
 * field is ignored when collecting submitted data.
 */
add_filter( 'boldform_skip_field_types', function ( $types ) {
	$types[] = 'page_break';
	return $types;
} );

/**
 * Permit the extra HTML that Extended field controls emit, which Core's field-control
 * wp_kses() pass would otherwise strip on output:
 *  - <canvas>          → signature pad
 *  - table tags        → matrix / grid field
 *  - contenteditable   → rich-text editor div
 *
 * Uses the boldform_field_kses_allowed filter Core exposes in
 * BoldForm_Shortcode::get_field_kses_allowed().
 */
add_filter( 'boldform_field_kses_allowed', function ( $allowed ) {
	if ( ! is_array( $allowed ) ) {
		return $allowed;
	}

	// Signature pad. data-* (carrying the JSON config) is covered by wp_kses's wildcard.
	$allowed['canvas'] = array(
		'class'  => true,
		'id'     => true,
		'width'  => true,
		'height' => true,
		'style'  => true,
		'data-*' => true,
	);

	// Matrix / grid field.
	foreach ( array( 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td' ) as $tag ) {
		$allowed[ $tag ] = array(
			'class'   => true,
			'id'      => true,
			'style'   => true,
			'scope'   => true,
			'colspan' => true,
			'rowspan' => true,
			'data-*'  => true,
		);
	}

	// Rich-text editor: a contenteditable <div>.
	if ( isset( $allowed['div'] ) && is_array( $allowed['div'] ) ) {
		$allowed['div']['contenteditable'] = true;
	}

	return $allowed;
} );

/**
 * Renders Extended complex field values as readable PLAIN TEXT for Core's shared
 * display helper (admin entry view, CSV export, email, privacy export). Returning
 * markup would corrupt CSV/plain-text surfaces, so every branch returns plain text.
 *
 * Uses the boldform_format_field_value filter exposed by BoldForm::format_field_value().
 */
add_filter( 'boldform_format_field_value', function ( $formatted, $value, $type ) {
	switch ( $type ) {

		case 'signature':
			$str = is_string( $value ) ? $value : '';
			return ( 0 === strpos( $str, 'data:image' ) ) ? __( 'Signature provided', 'boldform' ) : $formatted;

		case 'rich_text':
			return is_string( $value ) ? trim( wp_strip_all_tags( $value ) ) : $formatted;

		case 'geolocation':
			$arr    = is_array( $value ) ? $value : array();
			$addr   = isset( $arr['address'] ) ? trim( (string) $arr['address'] ) : '';
			$lat    = isset( $arr['lat'] ) && '' !== $arr['lat'] ? (string) $arr['lat'] : '';
			$lng    = isset( $arr['lng'] ) && '' !== $arr['lng'] ? (string) $arr['lng'] : '';
			$coords = ( '' !== $lat && '' !== $lng ) ? $lat . ', ' . $lng : '';
			if ( '' !== $addr && '' !== $coords ) {
				return $addr . ' (' . $coords . ')';
			}
			return '' !== $addr ? $addr : $coords;

		case 'matrix':
			$rows  = is_array( $value ) ? $value : array();
			$pairs = array();
			foreach ( $rows as $row_key => $row_val ) {
				$ans = is_array( $row_val )
					? implode( ', ', array_filter( array_map( 'strval', $row_val ) ) )
					: (string) $row_val;
				if ( '' === trim( $ans ) ) {
					continue;
				}
				$label   = is_numeric( $row_key )
					/* translators: %d: matrix row number */
					? sprintf( __( 'Row %d', 'boldform' ), (int) $row_key + 1 )
					: (string) $row_key;
				$pairs[] = $label . ': ' . $ans;
			}
			return implode( ' | ', $pairs );

		case 'repeater':
			$rows = $value;
			if ( is_string( $rows ) ) {
				$decoded = json_decode( $rows, true );
				if ( null === $decoded ) {
					$decoded = maybe_unserialize( $rows ); // Back-compat with serialized rows.
				}
				$rows = is_array( $decoded ) ? $decoded : array();
			}
			if ( ! is_array( $rows ) ) {
				return $formatted;
			}
			$out = array();
			foreach ( $rows as $i => $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$cells = array_filter(
					array_map( 'strval', $row ),
					static function ( $c ) {
						return '' !== trim( $c );
					}
				);
				if ( $cells ) {
					$out[] = '#' . ( (int) $i + 1 ) . ': ' . implode( ', ', $cells );
				}
			}
			return implode( ' | ', $out );
	}

	return $formatted;
}, 10, 3 );

// Boot Extended after Core fires boldform_loaded, which provides the Core instance.
// Only boot when Core meets the minimum version Extended is built against — otherwise
// the modules stay inert and the admin notice above prompts a Core update, rather
// than risking fatals/silent breakage from a missing hook or changed schema.
add_action( 'boldform_loaded', function ( $core_plugin ) {
	if ( ! boldform_core_is_compatible() ) {
		return;
	}

	boldform_ext()->boot( $core_plugin );
} );
