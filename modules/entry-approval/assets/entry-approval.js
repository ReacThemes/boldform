/**
 * BoldForm — Entry Approval panel.
 *
 * Approve releases the deferred notifications + integrations for a held entry;
 * Reject keeps it on record without notifying. Both post to admin-ajax with the
 * nonce localized in `boldformExtEntryApproval`.
 */
( function ( $ ) {
	'use strict';

	var cfg = window.boldformExtEntryApproval || {};
	var i18n = cfg.i18n || {};

	var $card = $( '#boldform-entry-approval' );
	if ( ! $card.length ) {
		return;
	}

	var $badge   = $( '#boldform-approval-badge' );
	var $hint    = $( '#boldform-approval-hint' );
	var $actions = $( '#boldform-approval-actions' );
	var $approve = $( '#boldform-approval-approve' );
	var $reject  = $( '#boldform-approval-reject' );

	function setBusy( isBusy ) {
		$approve.prop( 'disabled', isBusy );
		$reject.prop( 'disabled', isBusy );
	}

	function renderFinal( status, label, notified ) {
		$badge
			.removeClass( 'boldform-approval-badge--pending boldform-approval-badge--approved boldform-approval-badge--rejected' )
			.addClass( 'boldform-approval-badge--' + status )
			.text( label );

		// Reversible toggle: show the button for the state the entry is NOT in.
		$actions.removeAttr( 'hidden' );

		if ( 'approved' === status ) {
			$hint.text( i18n.approvedHint || '' );
			$approve.attr( 'hidden', true );
			$reject.removeAttr( 'hidden' );
		} else if ( 'rejected' === status ) {
			$hint.text( notified ? ( i18n.rejectedHintNotified || '' ) : ( i18n.rejectedHint || '' ) );
			$reject.attr( 'hidden', true );
			$approve.removeAttr( 'hidden' );
		}
	}

	function send( action, $btn ) {
		// Show a spinner + "Working…" on the clicked button so the action reads as
		// in-progress rather than stuck; keep the original markup to restore on error.
		$btn.data( 'bfOrig', $btn.html() )
			.html( '<span class="bf-approval-spinner" aria-hidden="true"></span> ' + ( i18n.working || '' ) );
		setBusy( true );

		function restore() {
			$btn.html( $btn.data( 'bfOrig' ) );
			setBusy( false );
		}

		$.post( cfg.ajaxUrl, {
			action: action,
			nonce: cfg.nonce,
			entry_id: cfg.entryId
		} )
			.done( function ( res ) {
				if ( res && res.success && res.data ) {
					restore(); // renderFinal then sets the final visibility/labels.
					renderFinal( res.data.status, res.data.label, res.data.notified );
				} else {
					window.alert( ( res && res.data && res.data.message ) || i18n.genericError );
					restore();
				}
			} )
			.fail( function () {
				window.alert( i18n.genericError );
				restore();
			} );
	}

	$approve.on( 'click', function () {
		send( 'boldform_entry_approve', $approve );
	} );

	$reject.on( 'click', function () {
		if ( ! window.confirm( i18n.confirmReject ) ) {
			return;
		}
		send( 'boldform_entry_reject', $reject );
	} );

} ( jQuery ) );
