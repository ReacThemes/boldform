/**
 * BoldForm — Entry Notes panel.
 *
 * Adds and deletes private admin notes on the entry-detail screen over
 * admin-ajax. The server returns already-escaped HTML for a new note, which we
 * prepend to the list; deletes remove the row and restore the empty state.
 */
( function ( $ ) {
	'use strict';

	var cfg = window.boldformExtEntryNotes || {};
	var i18n = cfg.i18n || {};

	$( function () {
		var $card = $( '#boldform-entry-notes' );
		if ( ! $card.length ) {
			return;
		}

		var $list = $( '#boldform-entry-notes-list' );
		var $input = $( '#boldform-entry-note-input' );
		var $addBtn = $( '#boldform-entry-note-add-btn' );

		/**
		 * Toggles the empty-state placeholder based on whether any notes remain.
		 */
		function syncEmptyState() {
			var hasNotes = $list.find( '.boldform-entry-note' ).length > 0;
			var $empty = $( '#boldform-entry-notes-empty' );

			if ( hasNotes ) {
				$empty.remove();
			} else if ( ! $empty.length ) {
				$list.append(
					$( '<p/>', {
						'class': 'boldform-entry-notes-empty',
						id: 'boldform-entry-notes-empty',
						text: i18n.empty || ''
					} )
				);
			}
		}

		// ── Add a note ──────────────────────────────────────────────────────────
		$addBtn.on( 'click', function () {
			var note = $.trim( $input.val() || '' );
			if ( ! note ) {
				$input.trigger( 'focus' );
				return;
			}

			$card.addClass( 'is-busy' );
			$addBtn.prop( 'disabled', true ).text( i18n.adding || '' );

			$.post( cfg.ajaxUrl, {
				action: 'boldform_entry_note_add',
				nonce: cfg.nonce,
				entry_id: cfg.entryId,
				note: note
			} )
				.done( function ( res ) {
					if ( res && res.success && res.data && res.data.html ) {
						$( '#boldform-entry-notes-empty' ).remove();
						$list.prepend( res.data.html );
						$input.val( '' );
						syncEmptyState();
					} else {
						window.alert( ( res && res.data && res.data.message ) || i18n.genericError || '' );
					}
				} )
				.fail( function () {
					window.alert( i18n.genericError || '' );
				} )
				.always( function () {
					$card.removeClass( 'is-busy' );
					$addBtn.prop( 'disabled', false ).text( i18n.addNote || '' );
				} );
		} );

		// ── Delete a note (delegated) ───────────────────────────────────────────
		$list.on( 'click', '.boldform-entry-note__delete', function () {
			var $note = $( this ).closest( '.boldform-entry-note' );
			var noteId = $note.data( 'note-id' );

			if ( ! noteId || ! window.confirm( i18n.confirmDel || '' ) ) {
				return;
			}

			$card.addClass( 'is-busy' );

			$.post( cfg.ajaxUrl, {
				action: 'boldform_entry_note_delete',
				nonce: cfg.nonce,
				note_id: noteId
			} )
				.done( function ( res ) {
					if ( res && res.success ) {
						$note.remove();
						syncEmptyState();
					} else {
						window.alert( ( res && res.data && res.data.message ) || i18n.genericError || '' );
					}
				} )
				.fail( function () {
					window.alert( i18n.genericError || '' );
				} )
				.always( function () {
					$card.removeClass( 'is-busy' );
				} );
		} );
	} );
}( jQuery ) );
