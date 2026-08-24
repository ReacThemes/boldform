/**
 * Custom Thank-You message — builder controls.
 *
 * Fills the shortcode slot Core renders beside the Thank you message editor on
 * Form Settings → Confirmation, and adds the one setting this feature owns.
 *
 * Core owns the editor itself, including its Visual/Code tabs, and reads it back
 * into formSettings immediately before `boldform:before_save` — so this file
 * never has to store the message. It only has to put text at the caret and let
 * Core pick it up.
 *
 * Core also re-renders the whole settings panel when the message changes, which
 * destroys the injected DOM without warning. Everything here is therefore
 * re-entrant: re-inject on every render, and mirror the checkbox onto Core's
 * live formSettings the moment it changes rather than reading the DOM at save.
 *
 * @package BoldForm_Ext
 */

( function ( $ ) {
	'use strict';

	var DATA      = window.boldformCustomConfirmation || {};
	var I18N      = DATA.i18n || {};
	var BLOCKED   = DATA.blocked || [];
	var EDITOR_ID = 'boldform-thank-you-message';
	var TARGET    = 'thank_you';

	/**
	 * The shared merge-tag API. Guaranteed present — `boldform-ext-merge-tags` is a
	 * declared dependency of this script.
	 *
	 * @type {Object}
	 */
	var MT = window.BoldFormMergeTags;

	/**
	 * Core's live formSettings object, handed to us by reference on render.
	 *
	 * @type {Object|null}
	 */
	var liveFS = null;

	/**
	 * Insert text into the thank-you message at the caret.
	 *
	 * Which of the two editor modes is showing decides how: TinyMCE owns the
	 * content in Visual mode and its textarea is stale until it syncs, so writing
	 * to the textarea there would be overwritten on the next flush.
	 *
	 * @param {string} text Text to insert.
	 * @return {void}
	 */
	function insert( text ) {
		var editor = window.tinymce && window.tinymce.get( EDITOR_ID );

		if ( editor && ! editor.isHidden() ) {
			editor.execCommand( 'mceInsertContent', false, text );
			editor.focus();
			return;
		}

		MT.insertAtCaret( document.getElementById( EDITOR_ID ), text );
	}

	/**
	 * Render the picker and the hide-empty control into the Confirmation pane.
	 *
	 * @return {void}
	 */
	function inject() {
		if ( ! liveFS ) {
			return;
		}

		// Core only renders the message editor in AJAX mode — the redirect modes have
		// no message to tag, so there is nothing to fill.
		var $slot = $( '#boldform-form-settings-panel .boldform-shortcode-slot[data-shortcode-slot="' + TARGET + '"]' );

		if ( ! $slot.length ) {
			return;
		}

		$slot.html( MT.picker( {
			fs:      liveFS,
			target:  TARGET,
			block:   BLOCKED,
			trigger: { content: MT.esc( MT.i18n.addShortcodes ), modifier: 'bf-mt-sc__trigger--button' }
		} ) );

		var $group = $slot.closest( '.boldform-setting-group' );

		// Guard against doubling up: a re-render replaces the slot's contents but this
		// control is a sibling of the slot, outside what Core rewrites.
		$group.find( '.bf-cty-foot' ).remove();

		$group.append(
			'<div class="bf-cty-foot">' +
				'<label class="bf-cty-checkbox">' +
					'<input type="checkbox" class="bf-cty-hide-empty"' +
						( liveFS.cty_hide_empty ? ' checked' : '' ) + '> ' +
					MT.esc( I18N.hideEmpty ) +
				'</label>' +
				'<p class="bf-cty-hint">' + MT.esc( I18N.hint ) + '</p>' +
			'</div>'
		);
	}

	$( document ).on( 'boldform:form_settings_rendered', function ( event, formSettings ) {
		liveFS = formSettings || {};

		// Deferred on first paint only: Core fires this event before it publishes the
		// field-state global, so injecting straight away would build the picker with
		// an empty Form Fields list. Confirmation is the DEFAULT tab, so there is no
		// tab click to fall back on — this has to be right the first time.
		MT.whenFieldsReady( inject );
	} );

	// Rebuild whenever the tab is opened. Core re-renders the settings panel only on
	// a few specific inputs, and adding a field to the canvas is not one of them — so
	// without this, a field added after the panel first rendered would be missing
	// from the picker until something unrelated happened to trigger a re-render.
	// Unconditional because it is cheap and idempotent: this only rewrites the slot
	// and the footer, never Core's editor, so there is no state to lose.
	$( document ).on( 'click.bfCty', '.bfs-stab-nav-item[data-stab="confirmation"]', function () {
		MT.whenFieldsReady( inject );
	} );

	// A tag was chosen from any picker on the page — act only on ours.
	$( document ).on( 'boldform:merge_tag_insert', function ( event, tag, $sc ) {
		if ( TARGET === $sc.data( 'mt-target' ) ) {
			insert( tag );
		}
	} );

	$( document ).on( 'change.bfCty', '.bf-cty-hide-empty', function () {
		if ( liveFS ) {
			liveFS.cty_hide_empty = this.checked;
		}
	} );

	$( document ).on( 'boldform:before_save', function ( event, formSettings ) {
		// Reserve names for any field added since the last render, even if the
		// Confirmation tab was never opened this session — the index has to stay
		// complete or a later template could reference a field that has no name yet.
		liveFS = formSettings || liveFS;
		MT.syncFieldNames( liveFS );

		var $box = $( '#boldform-form-settings-panel .bf-cty-hide-empty' );

		// The pane may never have been rendered this session (a redirect-mode form has
		// no message editor at all). Carry whatever is already on formSettings rather
		// than overwriting it from controls that do not exist.
		if ( $box.length ) {
			formSettings.cty_hide_empty = $box.is( ':checked' );
		}
	} );

}( jQuery ) );
