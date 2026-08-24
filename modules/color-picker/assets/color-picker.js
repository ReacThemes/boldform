/**
 * BoldForm — Color Picker field (frontend).
 *
 * Upgrades each `<input type="text" class="bf-color-field">` into the WordPress
 * `wp-color-picker` (Iris) widget: a swatch button that opens a hue map, hex
 * input, and a row of preset swatches. WordPress bundles Iris, so there is no
 * external dependency.
 *
 * Graceful degradation: if `$.fn.wpColorPicker` is unavailable for any reason,
 * the field stays a plain text input that still accepts and submits a hex value.
 *
 * @package BoldFormExt
 */
( function ( $ ) {
	'use strict';

	/**
	 * Initialise every not-yet-initialised colour field within a scope.
	 *
	 * @param {Document|HTMLElement} [context] Root to search within (defaults to document).
	 */
	function init( context ) {
		if ( ! $.fn || ! $.fn.wpColorPicker ) {
			return;
		}

		var $scope = context ? $( context ) : $( document );

		$scope.find( 'input.bf-color-field' ).each( function () {
			var $input = $( this );

			// Idempotent: never double-initialise the same input.
			if ( $input.data( 'bfColorReady' ) ) {
				return;
			}
			$input.data( 'bfColorReady', true );

			var options = {};

			// Preset swatches are supplied per-field as a JSON array of hex strings.
			var rawPalette = $input.attr( 'data-bf-palette' );
			if ( rawPalette ) {
				try {
					var parsed = JSON.parse( rawPalette );
					if ( Array.isArray( parsed ) && parsed.length ) {
						options.palettes = parsed;
					}
				} catch ( e ) {
					// Malformed palette — fall back to Iris defaults.
				}
			}

			$input.wpColorPicker( options );
		} );
	}

	// Initial page load.
	$( function () {
		init( document );
	} );

	// Re-initialise for dynamically revealed contexts (e.g. multi-step pages),
	// if the host builder emits these events. Harmless no-op otherwise.
	$( document ).on( 'boldform:step_shown boldform:page_changed', function ( e, ctx ) {
		init( ctx || document );
	} );
}( jQuery ) );
