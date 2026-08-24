/**
 * BoldForm — form view tracking.
 *
 * Records one view per rendered form by POSTing to the `boldform_track_view`
 * AJAX action. Everything the request needs — form ID, nonce and endpoint — is
 * server-rendered onto a hidden marker element as data attributes, so this
 * script carries no configuration and needs no localized companion.
 *
 * That matters under block (FSE) themes: a form renders during the template
 * pass, where a render-time wp_localize_script()/wp_add_inline_script() on an
 * already-printed handle is silently dropped. A plain footer asset reading the
 * DOM always runs, because wp_footer fires after the template has rendered.
 *
 * The nonce is per form and verified server-side; a stale or missing one is
 * rejected with 403 and simply means the view is not counted.
 *
 * @package BoldForm
 */
( function () {
	'use strict';

	function bfTrackViews() {
		document.querySelectorAll( '[data-boldform-view-track]' ).forEach( function ( el ) {
			// Guard against double counting if the DOM is re-scanned (e.g. a form
			// injected after load re-triggers this pass).
			if ( el.dataset.bfViewSent ) {
				return;
			}
			el.dataset.bfViewSent = '1';

			var formId = parseInt( el.dataset.boldformViewTrack, 10 );
			var nonce  = el.dataset.viewNonce || '';
			var url    = el.dataset.viewEndpoint || '';

			if ( ! formId || ! nonce || ! url ) {
				return;
			}

			var fd = new FormData();
			fd.append( 'action', 'boldform_track_view' );
			fd.append( 'form_id', formId );
			fd.append( 'nonce', nonce );

			var xhr = new XMLHttpRequest();
			xhr.open( 'POST', url, true );
			xhr.send( fd );
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', bfTrackViews );
	} else {
		bfTrackViews();
	}
}() );
