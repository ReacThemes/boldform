/**
 * BoldForm — Entry Editing inline editor.
 *
 * Toggles the read-only submitted-data list into an editable form and saves the
 * changed values over admin-ajax. On success the page reloads so the entry
 * re-renders from the database — the simplest way to guarantee the displayed
 * values match what was stored.
 */
( function ( $ ) {
	'use strict';

	var cfg = window.boldformExtEntryEditing || {};
	var i18n = cfg.i18n || {};

	$( function () {
		var $wrap = $( '#boldform-entry-edit' );
		if ( ! $wrap.length ) {
			return;
		}

		var $bar = $( '#boldform-entry-edit-bar' );
		var $form = $( '#boldform-entry-edit-form' );
		var $save = $( '#boldform-entry-edit-save' );
		// The read-only value list Core renders just above this editor.
		var $readonly = $wrap.closest( '.boldform-entry-main' ).find( '.boldform-entry-data' ).first();

		function enterEdit() {
			$readonly.hide();
			$bar.attr( 'hidden', true );
			$form.removeAttr( 'hidden' );
		}

		function exitEdit() {
			$form[ 0 ].reset();
			$form.attr( 'hidden', true );
			$bar.removeAttr( 'hidden' );
			$readonly.show();
		}

		$( '#boldform-entry-edit-toggle' ).on( 'click', enterEdit );
		$( '#boldform-entry-edit-cancel' ).on( 'click', exitEdit );

		$form.on( 'submit', function ( e ) {
			e.preventDefault();

			$wrap.addClass( 'is-saving' );
			$save.prop( 'disabled', true ).text( i18n.saving || '' );

			// serializeArray() collects scalar inputs and the values[fid][sub] pairs.
			var data = $form.serializeArray();
			data.push( { name: 'action', value: 'boldform_entry_update' } );
			data.push( { name: 'nonce', value: cfg.nonce } );
			data.push( { name: 'entry_id', value: cfg.entryId } );

			$.post( cfg.ajaxUrl, $.param( data ) )
				.done( function ( res ) {
					if ( res && res.success ) {
						window.location.reload();
					} else {
						window.alert( ( res && res.data && res.data.message ) || i18n.genericError || '' );
						$wrap.removeClass( 'is-saving' );
						$save.prop( 'disabled', false ).text( i18n.save || '' );
					}
				} )
				.fail( function () {
					window.alert( i18n.genericError || '' );
					$wrap.removeClass( 'is-saving' );
					$save.prop( 'disabled', false ).text( i18n.save || '' );
				} );
		} );
	} );
}( jQuery ) );
