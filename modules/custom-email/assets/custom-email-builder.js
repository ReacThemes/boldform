/**
 * Custom Email Editor — builder controls.
 *
 * Injects a per-email control set (Customize toggle, Subject, a TinyMCE
 * Visual/Code body, a categorised shortcode picker, Reply-To and Hide-empty)
 * into the `.boldform-email-ext-slot` slots Core renders inside each email block
 * on the Form Settings → Email Notification tab.
 *
 * Core owns the settings panel and re-renders it from scratch on some input
 * changes, which destroys our DOM without warning. Two things follow from that,
 * and they explain most of the structure below:
 *
 *   1. Every edit is mirrored onto Core's live `formSettings` object as it
 *      happens, so a re-render can never lose an in-progress template.
 *   2. TinyMCE instances must be torn down and rebuilt around each re-render,
 *      or they are left orphaned and stop writing back to their textarea.
 *
 * @package BoldForm_Ext
 */

( function ( $ ) {
	'use strict';

	var DATA   = window.boldformCustomEmail || {};
	var I18N   = DATA.i18n || {};
	var BLOCKS = [ 'admin', 'user' ];

	/**
	 * The shared merge-tag API: the field-name index, the picker and caret
	 * insertion. Guaranteed present — `boldform-ext-merge-tags` is a declared
	 * dependency of this script.
	 *
	 * @type {Object}
	 */
	var MT = window.BoldFormMergeTags;

	var esc     = MT.esc;
	var escAttr = MT.escAttr;

	/**
	 * Core's live formSettings object, handed to us by reference on render.
	 *
	 * @type {Object|null}
	 */
	var liveFS = null;



	/**
	 * Settings key for one block's property.
	 *
	 * @param {string} which Block: 'admin' or 'user'.
	 * @param {string} prop  Property suffix.
	 * @return {string} Key.
	 */
	function key( which, prop ) {
		return 'ce_' + which + '_' + prop;
	}

	/**
	 * DOM id of a block's body textarea. Also the wp.editor instance id.
	 *
	 * @param {string} which Block: 'admin' or 'user'.
	 * @return {string} Element id.
	 */
	function bodyId( which ) {
		return 'bf-ce-body-' + which;
	}











	/* ---------------------------------------------------------------------
	 * Control set
	 * ------------------------------------------------------------------- */

	/**
	 * Markup for one email block's controls.
	 *
	 * The body is wrapped in wp_editor()'s own markup so WordPress's editor tab
	 * switching (which converts between Visual HTML and Code text) works on it
	 * exactly as it does in the post editor.
	 *
	 * @param {string} which Block: 'admin' or 'user'.
	 * @param {Object} fs    Live formSettings.
	 * @return {string} Markup.
	 */
	function controls( which, fs ) {
		var enabled   = !! fs[ key( which, 'enabled' ) ];
		var subject   = fs[ key( which, 'subject' ) ] || '';
		var body      = fs[ key( which, 'body' ) ] || '';
		var hideEmpty = !! fs[ key( which, 'hide_empty' ) ];
		var replyTo   = fs[ key( which, 'reply_to' ) ] || '';
		var subjectPh = 'user' === which ? I18N.userSubjectPh : I18N.adminSubjectPh;
		var replyHint = 'user' === which ? I18N.replyToUserHint : I18N.replyToAdminHint;
		var id        = bodyId( which );

		return '' +
			'<div class="bf-ce-block" data-ce-block="' + which + '">' +
				'<label class="boldform-switch bf-ce-switch">' +
					'<input type="checkbox" class="bf-ce-enable"' + ( enabled ? ' checked' : '' ) + '>' +
					'<span class="boldform-switch__slider"></span>' +
					'<span class="bf-ce-switch__label">' + esc( I18N.customize ) + '</span>' +
				'</label>' +

				'<div class="bf-ce-fields"' + ( enabled ? '' : ' style="display:none;"' ) + '>' +

					'<div class="boldform-setting-group bf-ce-subject-group">' +
						'<label>' + esc( I18N.subjectLabel ) + '</label>' +
						'<div class="bf-ce-subject-row">' +
							'<input type="text" class="bf-ce-subject" value="' + escAttr( subject ) + '" placeholder="' + escAttr( subjectPh ) + '">' +
							MT.picker( {
								fs:      fs,
								target:  which + ':subject',
								trigger: { content: MT.TRIGGER_ICON, modifier: 'bf-mt-sc__trigger--icon' }
							} ) +
						'</div>' +
					'</div>' +

					'<div class="boldform-setting-group bf-ce-body-group">' +
						'<div class="bf-ce-body-head">' +
							'<label for="' + id + '">' + esc( I18N.bodyLabel ) + '</label>' +
							MT.picker( {
								fs:      fs,
								target:  which + ':body',
								trigger: { content: esc( MT.i18n.addShortcodes ), modifier: 'bf-mt-sc__trigger--button' }
							} ) +
						'</div>' +
						// Only the bare textarea: wp.editor.initialize() builds the editor
						// wrap, the Visual/Code tabs and the quicktags toolbar around it.
						// Supplying that markup ourselves duplicated all three, ids included.
						'<div class="bf-ce-editor">' +
							'<textarea class="bf-ce-body" id="' + id + '" rows="10">' + esc( body ) + '</textarea>' +
						'</div>' +
					'</div>' +

					'<div class="boldform-setting-group bf-ce-replyto">' +
						'<label>' + esc( I18N.replyToLabel ) + '</label>' +
						'<input type="text" class="bf-ce-reply-to" value="' + escAttr( replyTo ) + '" placeholder="' + escAttr( I18N.replyToPh ) + '">' +
						'<p class="bf-ce-hint">' + esc( replyHint ) + '</p>' +
					'</div>' +

					'<label class="bf-ce-checkbox">' +
						'<input type="checkbox" class="bf-ce-hide-empty"' + ( hideEmpty ? ' checked' : '' ) + '> ' +
						esc( I18N.hideEmpty ) +
					'</label>' +

				'</div>' +
			'</div>';
	}

	/* ---------------------------------------------------------------------
	 * TinyMCE lifecycle
	 * ------------------------------------------------------------------- */

	/**
	 * Whether the editor API is available.
	 *
	 * @return {boolean} True when wp.editor can be used.
	 */
	function hasEditor() {
		return !! ( window.wp && window.wp.editor && window.wp.editor.initialize );
	}

	/**
	 * Tear down a block's editor.
	 *
	 * Safe to call when no instance exists — which is the common case, since a
	 * Core re-render may already have removed the DOM out from under it.
	 *
	 * @param {string} which Block: 'admin' or 'user'.
	 * @return {void}
	 */
	function removeEditor( which ) {
		if ( ! hasEditor() ) {
			return;
		}

		try {
			window.wp.editor.remove( bodyId( which ) );
		} catch ( e ) {
			// No instance to remove; nothing to do.
		}
	}

	/**
	 * Stand up a block's editor and wire it back to formSettings.
	 *
	 * @param {string} which Block: 'admin' or 'user'.
	 * @return {void}
	 */
	function initEditor( which ) {
		if ( ! hasEditor() || ! document.getElementById( bodyId( which ) ) ) {
			return;
		}

		var id = bodyId( which );

		// A previous instance can survive in TinyMCE's registry even after its DOM is
		// gone — Core replaces the settings panel's HTML and only then tells us, so a
		// removal can fail on a detached editor. Left registered, initialize() would
		// bind to the corpse and the body would silently stop syncing.
		if ( window.tinymce && window.tinymce.get( id ) ) {
			window.tinymce.remove( '#' + id );
		}

		window.wp.editor.initialize( id, {
			mediaButtons: false,
			quicktags:    true,
			tinymce:      {
				wpautop:  true,
				height:   240,
				toolbar1: 'formatselect,bold,italic,underline,bullist,numlist,blockquote,alignleft,aligncenter,alignright,link,unlink,forecolor,removeformat,undo,redo',
				toolbar2: '',
				setup:    function ( editor ) {
					// Mirror every keystroke so a Core re-render cannot lose the draft.
					editor.on( 'change keyup SetContent undo redo', function () {
						syncBody( which );
					} );
				}
			}
		} );

		// WordPress labels the second tab "Text". This editor holds an email template
		// rather than a post, so "Code" describes it better and matches the tab pair
		// users see in other form builders.
		$( '#' + id + '-html' ).text( I18N.code );
		$( '#' + id + '-tmce' ).text( I18N.visual );

		// Code view writes straight to the textarea, which TinyMCE never sees.
		$( '#' + id ).off( 'input.bfCe' ).on( 'input.bfCe', function () {
			syncBody( which );
		} );
	}

	/**
	 * Read a block's body out of whichever editor mode is active and store it.
	 *
	 * @param {string} which Block: 'admin' or 'user'.
	 * @return {void}
	 */
	function syncBody( which ) {
		if ( ! liveFS ) {
			return;
		}

		liveFS[ key( which, 'body' ) ] = readBody( which );
	}

	/**
	 * A block's current body content.
	 *
	 * wp.editor.getContent() flushes TinyMCE into the textarea first when Visual is
	 * active, so this is correct in either mode.
	 *
	 * @param {string} which Block: 'admin' or 'user'.
	 * @return {string} Body.
	 */
	function readBody( which ) {
		var id = bodyId( which );

		if ( hasEditor() && document.getElementById( id ) ) {
			return window.wp.editor.getContent( id );
		}

		return $( '#' + id ).val() || '';
	}

	/**
	 * Insert text at the caret of a block's body.
	 *
	 * @param {string} which Block: 'admin' or 'user'.
	 * @param {string} text  Text to insert.
	 * @return {void}
	 */
	function insertIntoBody( which, text ) {
		var id     = bodyId( which );
		var editor = window.tinymce && window.tinymce.get( id );

		if ( editor && ! editor.isHidden() ) {
			editor.execCommand( 'mceInsertContent', false, text );
			editor.focus();
		} else {
			MT.insertAtCaret( document.getElementById( id ), text );
		}

		syncBody( which );
	}


	/* ---------------------------------------------------------------------
	 * Injection
	 * ------------------------------------------------------------------- */

	/**
	 * Render the controls into both email slots.
	 *
	 * @return {void}
	 */
	function injectAll() {
		if ( ! liveFS ) {
			return;
		}

		var $panel = $( '#boldform-form-settings-panel' );

		if ( ! $panel.length ) {
			return;
		}

		BLOCKS.forEach( function ( which ) {
			// Tear down first, and unconditionally — before the slot check. Core has
			// already replaced the panel's HTML by the time it fires the render event,
			// so any previous instance is orphaned right now; skipping this when the
			// slot happens to be missing would leak it into TinyMCE's registry.
			removeEditor( which );

			var $slot = $panel.find( '.boldform-email-ext-slot[data-email-slot="' + which + '"]' );

			if ( ! $slot.length ) {
				return;
			}

			$slot.html( controls( which, liveFS ) );

			if ( liveFS[ key( which, 'enabled' ) ] ) {
				initEditor( which );
			}
		} );
	}

	$( document ).on( 'boldform:form_settings_rendered', function ( event, formSettings ) {
		liveFS = formSettings || {};

		// See MT.whenFieldsReady(): the field-state global does not exist yet on first
		// paint. The Email-tab click below used to be what covered this up; injecting
		// correctly the first time is what actually fixes it.
		MT.whenFieldsReady( injectAll );
	} );

	// The builder assigns its field state global after the first settings render,
	// so the field picker can come up empty on first paint. Re-inject when the
	// Email tab is opened if fields exist but no field tags were built. Idempotent:
	// values live on liveFS, not in the DOM.
	$( document ).on( 'click.bfCe', '.bfs-stab-nav-item[data-stab="email"]', function () {
		if ( liveFS && MT.fieldTags( liveFS ).length && ! $( '#boldform-form-settings-panel .bf-mt-sc__item[data-tag^="{field:"]' ).length ) {
			injectAll();
		}
	} );

	/* ---------------------------------------------------------------------
	 * Events
	 * ------------------------------------------------------------------- */

	$( document ).on( 'change.bfCe', '.bf-ce-enable', function () {
		var $block = $( this ).closest( '.bf-ce-block' );
		var which  = $block.data( 'ce-block' );
		var on     = this.checked;

		$block.find( '.bf-ce-fields' ).toggle( on );

		if ( liveFS ) {
			liveFS[ key( which, 'enabled' ) ] = on;
		}

		if ( ! on ) {
			removeEditor( which );
			return;
		}

		// Seed a starter template the first time a still-blank email is customized,
		// so nobody has to face an empty box and guess what a merge tag looks like.
		//
		// This has to happen BEFORE the editor is created. wp.editor.initialize()
		// boots TinyMCE asynchronously and reads the textarea to build its initial
		// content, so anything written into the instance while it is still starting
		// is silently discarded. Seeding the textarea first sidesteps the race.
		var $subject = $block.find( '.bf-ce-subject' );
		var $body    = $block.find( '.bf-ce-body' );

		if ( ! $subject.val() && ! $.trim( $body.val() ) ) {
			$subject.val( 'user' === which ? I18N.userSubjectPh : I18N.adminSubjectPh ).trigger( 'input' );
			$body.val( 'user' === which ? I18N.userBody : I18N.adminBody );
		}

		// Mirror straight off the textarea rather than via readBody(), which would
		// ask an editor that does not exist yet.
		if ( liveFS ) {
			liveFS[ key( which, 'body' ) ] = $body.val();
		}

		initEditor( which );
	} );

	$( document ).on( 'input.bfCe', '.bf-ce-subject', function () {
		if ( liveFS ) {
			liveFS[ key( $( this ).closest( '.bf-ce-block' ).data( 'ce-block' ), 'subject' ) ] = $( this ).val();
		}
	} );

	$( document ).on( 'input.bfCe', '.bf-ce-reply-to', function () {
		if ( liveFS ) {
			liveFS[ key( $( this ).closest( '.bf-ce-block' ).data( 'ce-block' ), 'reply_to' ) ] = $( this ).val();
		}
	} );

	$( document ).on( 'change.bfCe', '.bf-ce-hide-empty', function () {
		if ( liveFS ) {
			liveFS[ key( $( this ).closest( '.bf-ce-block' ).data( 'ce-block' ), 'hide_empty' ) ] = this.checked;
		}
	} );

	// A tag was chosen from any picker on the page. Act only on ours: the target is
	// namespaced with the block, so another module's picker never matches.
	$( document ).on( 'boldform:merge_tag_insert', function ( event, tag, $sc ) {
		var parts = String( $sc.data( 'mt-target' ) || '' ).split( ':' );
		var which = parts[ 0 ];
		var part  = parts[ 1 ];

		if ( BLOCKS.indexOf( which ) === -1 ) {
			return;
		}

		if ( 'subject' === part ) {
			MT.insertAtCaret( $sc.closest( '.bf-ce-subject-row' ).find( '.bf-ce-subject' ).get( 0 ), tag );
		} else if ( 'body' === part ) {
			insertIntoBody( which, tag );
		}
	} );

	/* ---------------------------------------------------------------------
	 * Save
	 * ------------------------------------------------------------------- */

	$( document ).on( 'boldform:before_save', function ( event, formSettings ) {
		var $panel = $( '#boldform-form-settings-panel' );

		// Reserve names for any field added since the last render, even if the Email
		// tab was never opened this session — the index has to stay complete or a
		// later template could reference a field that has no name yet.
		liveFS = formSettings || liveFS;
		MT.syncFieldNames( liveFS );

		BLOCKS.forEach( function ( which ) {
			var $block = $panel.find( '.bf-ce-block[data-ce-block="' + which + '"]' );

			// The Email tab may never have been opened this session. Carry whatever is
			// already on formSettings rather than overwriting it with empty controls.
			if ( ! $block.length ) {
				return;
			}

			formSettings[ key( which, 'enabled' ) ]    = $block.find( '.bf-ce-enable' ).is( ':checked' );
			formSettings[ key( which, 'subject' ) ]    = $block.find( '.bf-ce-subject' ).val();
			formSettings[ key( which, 'body' ) ]       = readBody( which );
			formSettings[ key( which, 'hide_empty' ) ] = $block.find( '.bf-ce-hide-empty' ).is( ':checked' );
			formSettings[ key( which, 'reply_to' ) ]   = $block.find( '.bf-ce-reply-to' ).val();
		} );
	} );

}( jQuery ) );
