/**
 * Merge tags — shared builder behaviour.
 *
 * Owned by no single module. Any Extended feature that lets an admin write a template
 * against the form's fields needs the same three things, and they must agree:
 *
 *   1. The field-name index behind {field:…} tags. There is ONE index per form,
 *      so a tag means the same field wherever it is used. It is maintained here
 *      rather than inside a module because it must survive that module being
 *      switched off — an index only the Custom Email Editor wrote would leave
 *      every thank-you template's tags unresolvable the moment someone disabled
 *      email customisation.
 *   2. The categorised tag picker.
 *   3. Caret insertion into whatever field the picker is attached to.
 *
 * Core owns the settings panel and re-renders it from scratch on some input
 * changes, so nothing here holds DOM state: callers re-render and re-bind, and
 * hand the live formSettings object back in on each pass.
 *
 * @package BoldForm_Ext
 */

( function ( $ ) {
	'use strict';

	var DATA = window.boldformMergeTags || {};
	var I18N = DATA.i18n || {};

	/**
	 * Field types that can never carry a submitted value worth merging.
	 *
	 * @type {Array<string>}
	 */
	var EXCLUDED = DATA.excluded || [];

	/**
	 * Settings key holding the field-name index.
	 *
	 * Matches BoldForm_Ext_Merge_Tags::NAMES_KEY. The `ce_` prefix is historical —
	 * see that constant's docblock.
	 *
	 * @type {string}
	 */
	var NAMES_KEY = 'ce_field_names';

	/**
	 * Escape a string for use as HTML TEXT.
	 *
	 * Serialising a text node escapes &, < and > — but NOT quotes. That makes this
	 * safe between tags and unsafe inside an attribute; use escAttr() there.
	 *
	 * @param {*} value Raw value.
	 * @return {string} Escaped value.
	 */
	function esc( value ) {
		return $( '<div/>' ).text( value == null ? '' : value ).html();
	}

	/**
	 * Escape a string for use as an HTML ATTRIBUTE VALUE.
	 *
	 * Quotes matter here and esc() leaves them intact: a Subject saved as
	 * `x" onfocus="alert(1)` would otherwise close the value and inject a live
	 * event handler on the next builder load. Templates are stored with
	 * sanitize_text_field()/wp_kses_post(), which deliberately preserve quotes, so
	 * they reach this code with quotes intact.
	 *
	 * @param {*} value Raw value.
	 * @return {string} Escaped value.
	 */
	function escAttr( value ) {
		return esc( value ).replace( /"/g, '&quot;' ).replace( /'/g, '&#39;' );
	}

	/**
	 * Every mergeable field currently on the builder canvas.
	 *
	 * @return {Array<Object>} Field objects.
	 */
	function formFields() {
		var state = window.boldformBuilderState;
		var out   = [];

		if ( ! state || ! state.structure || ! state.structure.rows ) {
			return out;
		}

		state.structure.rows.forEach( function ( row ) {
			( row.columns || [] ).forEach( function ( col ) {
				( col.fields || [] ).forEach( function ( field ) {
					if ( field && field.id && EXCLUDED.indexOf( field.type ) === -1 ) {
						out.push( field );
					}
				} );
			} );
		} );

		return out;
	}

	/**
	 * Turn a label into a readable tag name: "First Name" -> "first_name".
	 *
	 * @param {string} value Source text.
	 * @return {string} Slug, or '' if nothing usable survives.
	 */
	function slugify( value ) {
		return String( value == null ? '' : value )
			.toLowerCase()
			.replace( /[^a-z0-9]+/g, '_' )
			.replace( /^_+|_+$/g, '' )
			.slice( 0, 40 );
	}

	/**
	 * Ensure every field has an entry in the form's field-name index.
	 *
	 * A name is derived from the label ONCE and then never touched again — that is
	 * the entire point. The name is what {field:…} resolves by, so re-deriving it
	 * when someone edits a label would silently break every template referencing
	 * that field. The label is free to change; the name is the contract.
	 *
	 * The index is kept on formSettings, which Core round-trips untouched. It
	 * cannot live on the field itself: Core's builder rebuilds fields through
	 * createField() and copies only the keys it knows, so a name written there
	 * would be dropped as soon as the form reloaded.
	 *
	 * @param {Object} fs Live formSettings.
	 * @return {Object} Map of field id => name.
	 */
	function syncFieldNames( fs ) {
		if ( ! fs ) {
			return {};
		}

		var map  = $.extend( {}, fs[ NAMES_KEY ] || {} );
		var used = {};

		// Entries for deleted fields are deliberately KEPT. Dropping them to free the
		// slug looks tidy and is a trap: delete the field labelled "Email" (name
		// `email`), add a new one also labelled "Email", and it would inherit `email`
		// — silently repointing every saved {field:email} at a different field's
		// data. A retired name is never reissued; the replacement becomes `email_2`.
		// Stale entries are harmless, since a field that isn't in the entry resolves
		// to empty. The server caps the index at MAX_FIELD_NAMES.
		Object.keys( map ).forEach( function ( id ) { used[ map[ id ] ] = true; } );

		formFields().forEach( function ( field ) {
			if ( map[ field.id ] ) {
				return;
			}

			var base = slugify( field.label ) || slugify( field.type ) || 'field';
			var name = base;
			var n    = 2;

			while ( used[ name ] ) {
				name = base + '_' + n;
				n++;
			}

			used[ name ]    = true;
			map[ field.id ] = name;
		} );

		fs[ NAMES_KEY ] = map;

		return map;
	}

	/**
	 * Run a callback once the builder's field state is actually readable.
	 *
	 * Core assigns `window.boldformBuilderState` at the very END of its ready
	 * handler — AFTER renderAll() has already fired boldform:form_settings_rendered.
	 * So a listener on that event runs while the global is still undefined, and any
	 * picker it builds comes up with an empty Form Fields list on first paint.
	 *
	 * Deferring to a macrotask is enough and is deterministic: setTimeout(0) cannot
	 * run until the ready handler that fired the event has returned, by which point
	 * the assignment has happened. Later re-renders already have the global, so they
	 * run synchronously and nothing flickers.
	 *
	 * Pass a STABLE function reference — the pending timer is tracked on it, which is
	 * what makes repeat calls collapse into one.
	 *
	 * @param {Function} cb Callback.
	 * @return {void}
	 */
	function whenFieldsReady( cb ) {
		// Coalesce: a queued call is always cancelled first, so however many renders
		// fire before the macrotask drains, the callback runs exactly once. Without
		// this, a second render arriving after the global lands would run cb()
		// synchronously AND leave the queued one to run it again — re-entering a
		// consumer that tears down and rebuilds TinyMCE against the same textarea.
		if ( cb._bfMtTimer ) {
			window.clearTimeout( cb._bfMtTimer );
			cb._bfMtTimer = null;
		}

		if ( window.boldformBuilderState ) {
			cb();
			return;
		}

		cb._bfMtTimer = window.setTimeout( function () {
			cb._bfMtTimer = null;
			cb();
		}, 0 );
	}

	/**
	 * The form's own fields as merge tags.
	 *
	 * @param {Object} fs Live formSettings.
	 * @return {Array<{tag: string, title: string, desc: string}>} Field tags.
	 */
	function fieldTags( fs ) {
		var map = syncFieldNames( fs );

		return formFields().map( function ( field ) {
			return {
				tag:   '{field:' + ( map[ field.id ] || field.id ) + '}',
				title: field.label || field.id,
				desc:  field.type
			};
		} );
	}

	/**
	 * All tag groups, with the live form fields first.
	 *
	 * @param {Object}         fs     Live formSettings.
	 * @param {Array<Object>}  groups Static groups supplied by the calling module.
	 * @param {Array<string>}  block  Tag names to omit (the caller cannot resolve them).
	 * @return {Array<Object>} Groups.
	 */
	function allGroups( fs, groups, block ) {
		var blocked = block || [];

		var statics = ( groups || DATA.groups || [] ).map( function ( group ) {
			return $.extend( {}, group, {
				items: ( group.items || [] ).filter( function ( item ) {
					// Match on the bare name so a caller blocks {ip} by naming 'ip'.
					var name = String( item.tag || '' ).replace( /^\{|\}$/g, '' );
					return blocked.indexOf( name ) === -1;
				} )
			} );
		} ).filter( function ( group ) {
			return ( group.items || [] ).length > 0;
		} );

		return [ {
			key:   'fields',
			title: I18N.formFields,
			items: fieldTags( fs )
		} ].concat( statics );
	}

	/**
	 * Vertical ellipsis for a compact picker trigger.
	 *
	 * Inline rather than a dashicon: the builder page does not reliably enqueue the
	 * dashicons stylesheet, and a missing icon font would leave an empty button.
	 * currentColor lets the button's own states drive it.
	 *
	 * @type {string}
	 */
	var TRIGGER_ICON = '<svg class="bf-mt-sc__icon" viewBox="0 0 4 16" width="4" height="16" aria-hidden="true" focusable="false">' +
		'<circle cx="2" cy="2" r="1.5"/><circle cx="2" cy="8" r="1.5"/><circle cx="2" cy="14" r="1.5"/>' +
	'</svg>';

	/**
	 * Close every open picker.
	 *
	 * @return {void}
	 */
	function closePickers() {
		$( '.bf-mt-sc__pop' ).prop( 'hidden', true );
		$( '.bf-mt-sc' ).removeClass( 'is-open' );
		$( '.bf-mt-sc__trigger' ).attr( 'aria-expanded', 'false' );
	}

	/**
	 * Build a picker popover.
	 *
	 * @param {Object} opts {
	 *     @param {Object}        fs      Live formSettings.
	 *     @param {string}        target  Value for data-mt-target, echoed back on insert.
	 *     @param {Object}        trigger { content: trusted markup, modifier: class }.
	 *     @param {Array<Object>} groups  Static groups from the calling module.
	 *     @param {Array<string>} block   Tag names to omit.
	 * }
	 * @return {string} Markup.
	 */
	function picker( opts ) {
		var groups = allGroups( opts.fs, opts.groups, opts.block );
		var nav    = '';
		var panes  = '';

		groups.forEach( function ( group, index ) {
			var active = 0 === index ? ' is-active' : '';

			nav += '<button type="button" class="bf-mt-sc__cat' + active + '" data-cat="' + escAttr( group.key ) + '">' +
				esc( group.title ) +
			'</button>';

			var items = '';

			( group.items || [] ).forEach( function ( item ) {
				items += '<button type="button" class="bf-mt-sc__item" data-tag="' + escAttr( item.tag ) + '">' +
					'<span class="bf-mt-sc__item-title">' + esc( item.title ) + '</span>' +
					'<span class="bf-mt-sc__item-tag">' + esc( item.tag ) + '</span>' +
				'</button>';
			} );

			if ( ! items ) {
				items = '<p class="bf-mt-sc__empty">' + esc( I18N.noFields ) + '</p>';
			}

			panes += '<div class="bf-mt-sc__pane' + active + '" data-cat="' + escAttr( group.key ) + '">' + items + '</div>';
		} );

		return '<div class="bf-mt-sc" data-mt-target="' + escAttr( opts.target ) + '">' +
			'<button type="button" class="bf-mt-sc__trigger ' + escAttr( opts.trigger.modifier ) + '"' +
				' title="' + escAttr( I18N.insertShortcode ) + '"' +
				' aria-label="' + escAttr( I18N.insertShortcode ) + '"' +
				' aria-haspopup="true" aria-expanded="false">' +
				opts.trigger.content +
			'</button>' +
			'<div class="bf-mt-sc__pop" hidden>' +
				'<div class="bf-mt-sc__nav">' + nav + '</div>' +
				'<div class="bf-mt-sc__list">' + panes + '</div>' +
			'</div>' +
		'</div>';
	}

	/**
	 * Insert text at an input/textarea's caret, replacing any selection.
	 *
	 * @param {HTMLElement} el   Target input or textarea.
	 * @param {string}      text Text to insert.
	 * @return {void}
	 */
	function insertAtCaret( el, text ) {
		if ( ! el ) {
			return;
		}

		var start = el.selectionStart;
		var end   = el.selectionEnd;
		var value = el.value || '';

		if ( typeof start !== 'number' || typeof end !== 'number' ) {
			el.value = value + text;
			$( el ).trigger( 'input' );
			return;
		}

		el.value = value.slice( 0, start ) + text + value.slice( end );

		var caret = start + text.length;
		el.setSelectionRange( caret, caret );
		el.focus();

		$( el ).trigger( 'input' );
	}

	/**
	 * Wire every picker's tabs, dismissal and item clicks — once, for all of them.
	 *
	 * Bound here rather than by each module for two reasons. Core destroys and
	 * rebuilds the settings panel, so a handler bound to a picker's own element
	 * would die with it; and more than one module renders pickers, so a shared
	 * `off()`-then-`on()` in module code would silently unbind whichever module
	 * loaded first. Choosing an item raises an event instead of calling back, which
	 * lets any number of consumers listen and act only on their own pickers.
	 *
	 * @return {void}
	 */
	$( document )
		.on( 'click.bfMtSc', '.bf-mt-sc__trigger', function ( e ) {
			e.preventDefault();
			e.stopPropagation();

			var $sc  = $( this ).closest( '.bf-mt-sc' );
			var open = $sc.hasClass( 'is-open' );

			closePickers();

			if ( ! open ) {
				$sc.addClass( 'is-open' ).find( '.bf-mt-sc__pop' ).prop( 'hidden', false );
				$( this ).attr( 'aria-expanded', 'true' );
			}
		} )
		.on( 'click.bfMtSc', '.bf-mt-sc__cat', function ( e ) {
			e.preventDefault();

			var $pop = $( this ).closest( '.bf-mt-sc__pop' );
			var cat  = $( this ).data( 'cat' );

			$pop.find( '.bf-mt-sc__cat' ).removeClass( 'is-active' );
			$( this ).addClass( 'is-active' );
			$pop.find( '.bf-mt-sc__pane' ).removeClass( 'is-active' )
				.filter( '[data-cat="' + cat + '"]' ).addClass( 'is-active' );
		} )
		.on( 'click.bfMtSc', '.bf-mt-sc__item', function ( e ) {
			e.preventDefault();

			var $sc = $( this ).closest( '.bf-mt-sc' );

			/**
			 * A merge tag was chosen from a picker.
			 *
			 * @param {string} tag Tag text, e.g. '{field:email}'.
			 * @param {jQuery} $sc The picker element, so a listener can locate its own
			 *                     target and ignore other modules' pickers.
			 */
			$( document ).trigger( 'boldform:merge_tag_insert', [ String( $( this ).data( 'tag' ) || '' ), $sc ] );

			closePickers();
		} )
		.on( 'click.bfMtSc', function ( e ) {
			if ( ! $( e.target ).closest( '.bf-mt-sc' ).length ) {
				closePickers();
			}
		} )
		.on( 'keydown.bfMtSc', function ( e ) {
			if ( 27 === e.keyCode ) {
				closePickers();
			}
		} );

	window.BoldFormMergeTags = {
		esc:           esc,
		escAttr:       escAttr,
		formFields:    formFields,
		syncFieldNames: syncFieldNames,
		fieldTags:     fieldTags,
		allGroups:     allGroups,
		picker:        picker,
		closePickers:  closePickers,
		insertAtCaret: insertAtCaret,
		whenFieldsReady: whenFieldsReady,
		TRIGGER_ICON:  TRIGGER_ICON,
		NAMES_KEY:     NAMES_KEY,
		i18n:          I18N
	};
}( jQuery ) );
