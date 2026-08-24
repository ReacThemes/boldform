/**
 * BoldForm — Signature Field Builder Script
 *
 * Handles the builder canvas preview for signature fields. When a field of type
 * `signature` is dropped or selected in the builder, the preview area shows a
 * non-interactive placeholder that communicates the field purpose visually.
 *
 * No complex drawing logic is needed here; the canvas element inside
 * `.boldform-canvas-signature` is intentionally static in the builder context.
 *
 * Exposes `window.boldformExtSignature` so that `builder.js` can detect that
 * this module is active (e.g. to gate type-specific panel rendering).
 *
 * @package BoldFormExt
 */

( function ( $ ) {
	'use strict';

	/**
	 * Public API — allows builder.js and other scripts to detect the module.
	 *
	 * @type {{ version: string }}
	 */
	window.boldformExtSignature = {
		version: '1.0',
	};

	/**
	 * Initialise placeholder canvases inside builder canvas preview areas.
	 *
	 * The `.bf-sig-canvas` elements rendered inside `.boldform-canvas-signature`
	 * wrappers are intentionally left non-interactive in the builder — they
	 * just need a consistent background fill so the placeholder looks clean.
	 *
	 * @return {void}
	 */
	function initBuilderPreviews() {
		$( '.boldform-canvas-signature .bf-sig-canvas' ).each( function () {
			var canvas = this;
			var $canvas = $( canvas );

			// Prevent double-init.
			if ( $canvas.data( 'bf-builder-sig-ready' ) ) {
				return;
			}
			$canvas.data( 'bf-builder-sig-ready', true );

			// Set canvas dimensions to match its container.
			var parentWidth = $canvas.parent().width() || 300;
			canvas.width  = parentWidth;
			canvas.height = parseInt( $canvas.attr( 'height' ), 10 ) || 120;

			var ctx = canvas.getContext( '2d' );
			if ( ctx ) {
				ctx.fillStyle = '#f8fafc';
				ctx.fillRect( 0, 0, canvas.width, canvas.height );
			}
		} );
	}

	// ── Bootstrap ─────────────────────────────────────────────────────────────

	$( document ).ready( function () {
		initBuilderPreviews();
	} );

	// Re-run when the builder canvas updates (e.g. after drag-and-drop).
	$( document ).on( 'boldform_builder_canvas_updated boldform_builder_field_selected', function () {
		initBuilderPreviews();
	} );

}( jQuery ) );
