/**
 * BoldForm — Entry Export (bulk-selected Excel/PDF).
 *
 * Adds "Excel"/"PDF" items to Core's "Export Selected" dropdown in the Entries
 * bulk-action bar. The script is deliberately self-contained: it reads the same
 * row checkboxes Core uses (`.boldform-entry-checkbox`) and POSTs the checked ids
 * to our own nonce-protected endpoint. Visibility of the dropdown (shown only
 * while rows are selected) is owned entirely by Core, so this only wires the
 * click-to-export; it never calls into Core's CSV handler.
 *
 * @package BoldFormExt
 */
( function ( $ ) {
	'use strict';

	var cfg = window.boldformExtEntryExport;

	if ( ! cfg || ! cfg.url || ! cfg.nonce ) {
		return;
	}

	$( function () {
		var $items = $( '.boldform-ext-entry-export-bulk' );

		if ( ! $items.length ) {
			return;
		}

		/**
		 * Currently checked entry ids.
		 *
		 * @return {Array<string>} Selected entry ids.
		 */
		function selectedIds() {
			return $( '.boldform-entry-checkbox:checked' ).map( function () {
				return $( this ).val();
			} ).get();
		}

		// POST the selected ids to our export endpoint (a form POST, not a GET URL, so
		// any number of ids works without hitting URL-length limits).
		$items.on( 'click', function () {
			var ids = selectedIds();

			if ( ! ids.length ) {
				return;
			}

			// Close Core's dropdown (the download doesn't navigate, so it would stay open).
			$( this ).closest( '.boldform-dropdown' ).removeClass( 'is-open' );

			var format = $( this ).attr( 'data-boldform-export-format' );
			var $form  = $( '<form>', { method: 'post', action: cfg.url, style: 'display:none' } );

			$form.append( $( '<input>', { type: 'hidden', name: cfg.key, value: format } ) );
			$form.append( $( '<input>', { type: 'hidden', name: '_wpnonce', value: cfg.nonce } ) );

			ids.forEach( function ( id ) {
				$form.append( $( '<input>', { type: 'hidden', name: 'entry_ids[]', value: id } ) );
			} );

			$( 'body' ).append( $form );
			$form.trigger( 'submit' );
		} );
	} );
}( jQuery ) );
