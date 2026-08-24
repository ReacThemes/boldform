/**
 * Repeater field — builder-side initialisation.
 *
 * The main builder.js handles the settings panel injection and canvas preview
 * rendering for all Extended field types generically.  This file exposes a minimal
 * namespace so other builder scripts can detect the repeater module and hook
 * into any repeater-specific preview refresh logic if needed in the future.
 */
( function ( $, window ) {
	'use strict';

	/**
	 * Public repeater builder API.
	 *
	 * @namespace boldformExtRepeater
	 * @property {string} version  Module version string.
	 */
	window.boldformExtRepeater = {
		version: '1.0',

		/**
		 * Refresh the canvas preview for all repeater fields currently rendered
		 * in the form builder canvas.
		 *
		 * Called automatically after the builder re-renders a field when its
		 * settings are changed (e.g. sub-field count, min/max rows).
		 *
		 * @return {void}
		 */
		refreshPreviews: function () {
			$( '.boldform-canvas-field[data-type="repeater"]' ).each( function () {
				var $field      = $( this );
				var $previewWrap = $field.find( '.boldform-canvas-field__control' );

				// The builder renders the preview HTML server-side via an AJAX
				// re-render call.  This hook exists so the builder can call
				// boldformExtRepeater.refreshPreviews() after receiving new HTML
				// without needing to know module internals.
				$previewWrap.trigger( 'bf:repeater:preview-updated' );
			} );
		},
	};

}( jQuery, window ) );
