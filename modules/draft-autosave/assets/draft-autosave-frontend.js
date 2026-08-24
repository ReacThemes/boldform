/**
 * BoldForm — Draft Auto-Save (front end).
 *
 * For every form whose config Core localised into
 * `window.boldformDraftAutosave.forms`:
 *   1. Restores any previously auto-saved draft from `localStorage` and shows a
 *      "we restored your draft — discard?" notice.
 *   2. Auto-saves the form's current values back to `localStorage` on a debounce
 *      as the visitor types (skipping password / captcha / file fields).
 *   3. Clears the draft on a successful submit (Core fires `boldform_form_reset`
 *      once the entry is saved) or when the visitor discards it.
 *
 * Everything happens in the visitor's own browser — no data is sent to the
 * server, so there is no endpoint, token, or stored copy anywhere else.
 *
 * @package BoldFormExt
 */
( function ( $ ) {
	'use strict';

	// Debounce window for writing a draft after the last keystroke/change.
	var DEBOUNCE_MS = 800;

	// Drafts older than this are treated as stale and discarded on restore, so a
	// long-forgotten draft can never resurrect months later (localStorage has no
	// native TTL).
	var MAX_AGE_MS = 30 * 24 * 60 * 60 * 1000; // 30 days.

	// jQuery's ready (NOT native DOMContentLoaded): this script is a footer asset
	// that depends on `boldform-frontend`, so registering our ready callback
	// after Core's guarantees it runs AFTER Core has bound and initialised its
	// widget handlers (slider value label, custom select mirror) — otherwise the
	// restore would set values before those handlers exist and the visual widgets
	// would not re-sync.
	$( function () {
		var reg   = window.boldformDraftAutosave || { forms: {} };
		var forms = reg.forms || {};

		Object.keys( forms ).forEach( function ( fid ) {
			var cfg   = forms[ fid ] || {};
			var $form = $( '.boldform-form[data-form-id="' + fid + '"]' ).first();

			if ( ! $form.length || $form.is( '[data-boldform-preview]' ) ) {
				return;
			}
			if ( $form.data( 'bfDraftReady' ) ) {
				return;
			}
			$form.data( 'bfDraftReady', true );

			setupForm( $form, fid, cfg );
		} );
	} );

	/**
	 * Wires a single form: restore, then auto-save + clear-on-submit.
	 *
	 * @param {jQuery} $form Form element.
	 * @param {string} fid   Form ID (string key).
	 * @param {Object} cfg   Per-form config (storageKey, sensitive[], i18n).
	 */
	function setupForm( $form, fid, cfg ) {
		var storageKey = cfg.storageKey || ( 'boldform_draft_' + fid );
		var sensitive  = cfg.sensitive || [];
		var i18n       = cfg.i18n || {};

		// 1. Restore any saved draft — UNLESS the page loaded already showing a
		// success confirmation. That happens for a NON-AJAX form that was just
		// submitted and reloaded: Core's `boldform_form_reset` (which clears the
		// draft) only fires on AJAX success, so for the native-submit path we
		// detect the server-rendered success message instead and drop the now-
		// obsolete draft, so a just-submitted form is never re-populated.
		// (Prefill fires input/change events, so the auto-save listener is bound
		// AFTER this to avoid an immediate redundant write.)
		if ( $form.find( '.boldform-form__message.is-success' ).length ) {
			removeItem( storageKey );
		} else {
			restoreDraft( $form, storageKey, i18n );
		}

		// 2. Auto-save on any field change, debounced.
		var timer = null;
		$form.on( 'input.bfDraft change.bfDraft', function () {
			if ( timer ) {
				clearTimeout( timer );
			}
			timer = setTimeout( function () {
				saveDraft( $form, storageKey, sensitive );
			}, DEBOUNCE_MS );
		} );

		// 3. Clear the draft once the form is successfully submitted. Core fires
		// `boldform_form_reset` (with the reset form) after the entry is saved.
		$( document ).on( 'boldform_form_reset', function ( e, $resetForm ) {
			if ( $resetForm && $resetForm.length && $resetForm[ 0 ] === $form[ 0 ] ) {
				removeItem( storageKey );
			}
		} );
	}

	// =========================================================================
	// Storage
	// =========================================================================

	/**
	 * Serialises the form and writes it to localStorage (or clears it when empty).
	 *
	 * @param {jQuery}   $form     Form element.
	 * @param {string}   key       Storage key.
	 * @param {string[]} sensitive Base input names to never store.
	 */
	function saveDraft( $form, key, sensitive ) {
		var data = collect( $form, sensitive );

		// Nothing meaningful entered — drop any earlier draft rather than storing {}.
		if ( ! data || 0 === Object.keys( data ).length ) {
			removeItem( key );
			return;
		}

		setItem( key, JSON.stringify( { ts: Date.now(), data: data } ) );
	}

	/**
	 * Reads a stored draft and prefills the form, then shows the discard notice.
	 *
	 * @param {jQuery} $form Form element.
	 * @param {string} key   Storage key.
	 * @param {Object} i18n  Localised strings.
	 */
	function restoreDraft( $form, key, i18n ) {
		var raw = getItem( key );
		if ( ! raw ) {
			return;
		}

		var parsed;
		try {
			parsed = JSON.parse( raw );
		} catch ( e ) {
			removeItem( key );
			return;
		}

		if ( ! parsed || ! isPlainObject( parsed.data ) || 0 === Object.keys( parsed.data ).length ) {
			removeItem( key );
			return;
		}

		// Discard a stale draft.
		if ( parsed.ts && ( Date.now() - parsed.ts ) > MAX_AGE_MS ) {
			removeItem( key );
			return;
		}

		prefill( $form, parsed.data );
		showNotice( $form, key, i18n );
	}

	function getItem( key ) {
		try {
			return window.localStorage.getItem( key );
		} catch ( e ) {
			return null;
		}
	}

	function setItem( key, value ) {
		try {
			window.localStorage.setItem( key, value );
		} catch ( e ) {} // eslint-disable-line no-empty -- private mode / quota: silently skip.
	}

	function removeItem( key ) {
		try {
			window.localStorage.removeItem( key );
		} catch ( e ) {} // eslint-disable-line no-empty
	}

	// =========================================================================
	// Restored-draft notice
	// =========================================================================

	/**
	 * Shows a subtle notice above the form with a "Discard draft" action.
	 *
	 * @param {jQuery} $form Form element.
	 * @param {string} key   Storage key (removed on discard).
	 * @param {Object} i18n  Localised strings.
	 */
	function showNotice( $form, key, i18n ) {
		$form.find( '.boldform-draft-notice' ).remove();

		var $notice  = $( '<div class="boldform-draft-notice" role="status"></div>' );
		var $text    = $( '<span class="boldform-draft-notice__text"></span>' )
			.text( i18n.restored || 'We restored your unsaved draft.' );
		var $discard = $( '<button type="button" class="boldform-draft-notice__discard"></button>' )
			.text( i18n.discard || 'Discard draft' );

		$discard.on( 'click', function () {
			removeItem( key );
			$notice.remove();

			// Clear the fields and re-sync every widget the same way Core does on a
			// successful submit: a native reset reverts native inputs, and the
			// `boldform_form_reset` event lets custom widgets (slider, custom select,
			// star, multi-step) restore their own visuals.
			if ( $form[ 0 ] && 'function' === typeof $form[ 0 ].reset ) {
				$form[ 0 ].reset();
			}
			$( document ).trigger( 'boldform_form_reset', [ $form ] );
		} );

		$notice.append( $text ).append( $discard );
		$form.prepend( $notice );
	}

	// =========================================================================
	// Serialise (collect) — mirrors how PHP collapses bracketed input names
	// =========================================================================

	/**
	 * Serialises the form's own fields into a plain object.
	 *
	 * Produces the SAME shape the server sees when PHP parses the POST, so the
	 * prefill routine can restore it unchanged:
	 *   - `base[sub]`  → an object   ({first,last} / {street,city,…}) — composites;
	 *   - `base[]`     → an array    (checkbox group / multi select);
	 *   - `base`       → a scalar.
	 * Skips control inputs, the honeypot, sensitive fields, files (File objects),
	 * and empty values.
	 *
	 * @param {jQuery}   $form     Form element.
	 * @param {string[]} sensitive Base input names to never store.
	 * @return {Object} name => value(s).
	 */
	function collect( $form, sensitive ) {
		var data      = {};
		var skipExact = {
			action: 1, boldform_action: 1, boldform_form_id: 1,
			boldform_nonce: 1, save_nonce: 1, bf_page_url: 1
		};
		var sens = {};
		( sensitive || [] ).forEach( function ( n ) { sens[ n ] = 1; } );

		var fd;
		try {
			fd = new FormData( $form[ 0 ] );
		} catch ( e ) {
			return data;
		}

		fd.forEach( function ( value, key ) {
			// File inputs yield File objects, not strings — never stored.
			if ( 'string' !== typeof value ) {
				return;
			}
			// Only this form's own fields.
			if ( 0 !== key.indexOf( 'boldform_' ) ) {
				return;
			}
			// Skip control inputs that carry no user answer: the honeypot and the
			// math-captcha's server-issued challenge/hash. Restoring a stale captcha
			// challenge/hash over the freshly-rendered one would break validation.
			if ( skipExact[ key ] || 0 === key.indexOf( 'boldform_hp_' ) || 0 === key.indexOf( 'boldform_math_captcha_' ) ) {
				return;
			}
			if ( '' === value ) {
				return;
			}

			// Base name (strip any [sub] / [] suffix) to test against sensitive list.
			var base = key.replace( /\[.*$/, '' );
			if ( sens[ base ] ) {
				return;
			}

			var m = key.match( /^([^\[]+)\[([^\]]*)\]$/ );
			if ( m ) {
				var b   = m[ 1 ];
				var sub = m[ 2 ];
				if ( '' === sub ) {
					// base[] → array (multi value).
					if ( ! Array.isArray( data[ b ] ) ) {
						data[ b ] = [];
					}
					data[ b ].push( value );
				} else {
					// base[sub] → object (composite).
					if ( ! isPlainObject( data[ b ] ) ) {
						data[ b ] = {};
					}
					data[ b ][ sub ] = value;
				}
			} else {
				data[ key ] = value;
			}
		} );

		return data;
	}

	// =========================================================================
	// Prefill (restore values into fields) — same technique as Save & Resume
	// =========================================================================

	/**
	 * Prefills saved values back into the form's fields.
	 *
	 * @param {jQuery} $form Form element.
	 * @param {Object} data  Map of stored key => value(s).
	 */
	function prefill( $form, data ) {
		Object.keys( data ).forEach( function ( name ) {
			var value = data[ name ];

			if ( isPlainObject( value ) ) {
				Object.keys( value ).forEach( function ( sub ) {
					setScalar( $form, name + '[' + sub + ']', value[ sub ] );
				} );
			} else if ( Array.isArray( value ) ) {
				setMulti( $form, name, value.map( String ) );
			} else {
				setScalar( $form, name, value );
				syncStar( $form, name, value );
			}
		} );
	}

	function isPlainObject( v ) {
		return v && 'object' === typeof v && ! Array.isArray( v );
	}

	function byName( $form, name ) {
		return $form.find( '[name="' + String( name ).replace( /(["\\])/g, '\\$1' ) + '"]' );
	}

	/**
	 * Restores a Core custom-select (single or multi) by replaying the widget's
	 * own option-select action.
	 *
	 * The custom dropdown paints its trigger from a PRIVATE internal `selected`
	 * array (seeded from the native <select> only at init), so setting the hidden
	 * native value later does not update the display. Triggering a click on the
	 * matching option runs the widget's toggle(), which updates that state, the
	 * hidden <select>, AND the visible trigger together. The option list is
	 * re-rendered after each toggle, so we re-query per value.
	 *
	 * @param {jQuery}   $wrap  The .bf-select wrapper element.
	 * @param {string[]} values Option values to select.
	 */
	function selectCustomOption( $wrap, values ) {
		values.forEach( function ( v ) {
			var sel  = '.bf-select__option[data-val="' + String( v ).replace( /(["\\])/g, '\\$1' ) + '"]';
			var $opt = $wrap.find( sel ).first();
			if ( $opt.length ) {
				$opt.trigger( 'click' );
			}
		} );
	}

	/**
	 * Fires native input + change events so BOTH jQuery-delegated handlers AND
	 * native addEventListener handlers (Core's slider value label, custom select
	 * mirror, etc.) re-sync. jQuery's .trigger() does not invoke native listeners.
	 *
	 * Uses the `.bfDraft`-namespaced-safe raw dispatch so it also re-triggers our
	 * own debounced auto-save — harmless, since restore runs before that listener
	 * is bound.
	 *
	 * @param {jQuery} $els Elements to notify.
	 */
	function fireEvents( $els ) {
		$els.each( function () {
			this.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			this.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
	}

	/**
	 * Sets a single-valued field (text/email/textarea/select/radio/single-checkbox/slider/date/time).
	 *
	 * @param {jQuery} $form Form element.
	 * @param {string} name  Input name.
	 * @param {*}      value Value to set.
	 */
	function setScalar( $form, name, value ) {
		var $els = byName( $form, name );
		if ( ! $els.length ) {
			return;
		}

		// Flatpickr date/time fields (Core uses altInput:true): the named input is
		// hidden and holds the machine value, while a separate visible alt-input
		// shows the formatted date. Setting .val() on the hidden input does NOT
		// update the picker — drive it through the instance API. `setDate(value,
		// false)` parses the stored value, updates the hidden input AND the
		// alt-input, and does not fire onChange. The instance lives on the input.
		var fp = $els[ 0 ]._flatpickr;
		if ( fp && 'function' === typeof fp.setDate ) {
			fp.setDate( value, false );
			return;
		}

		// Custom-select widget: the native <select> is hidden and a .bf-select
		// trigger (its SIBLING, not an ancestor) is painted from the widget's own
		// state, so replay its option selection instead of setting the native value.
		if ( $els.is( 'select' ) ) {
			var $wrap = $els.siblings( '.bf-select' ).first();
			if ( $wrap.length ) {
				selectCustomOption( $wrap, [ String( value ) ] );
				return;
			}
		}

		if ( $els.is( ':radio' ) ) {
			$els.each( function () {
				this.checked = ( String( this.value ) === String( value ) );
			} );
		} else if ( $els.is( ':checkbox' ) ) {
			// A single checkbox is only ever stored when it was checked.
			$els.prop( 'checked', true );
		} else {
			$els.val( value );
		}

		fireEvents( $els );
	}

	/**
	 * Sets a multi-valued field — checkbox group or multi-select (inputs are `base[]`).
	 *
	 * @param {jQuery}   $form  Form element.
	 * @param {string}   name   Base input name (without brackets).
	 * @param {string[]} values Values to select.
	 */
	function setMulti( $form, name, values ) {
		var $els = byName( $form, name + '[]' );
		if ( ! $els.length ) {
			$els = byName( $form, name );
		}
		if ( ! $els.length ) {
			return;
		}

		if ( $els.is( 'select' ) ) {
			var $wrap = $els.siblings( '.bf-select' ).first();
			if ( $wrap.length ) {
				selectCustomOption( $wrap, values );
				return;
			}
			$els.val( values );
			fireEvents( $els );
			return;
		}

		$els.each( function () {
			this.checked = ( values.indexOf( String( this.value ) ) !== -1 );
		} );

		fireEvents( $els );
	}

	/**
	 * Restores a star-rating widget's visual state (its value lives in a hidden
	 * input keyed on the base name; the visual widget does not re-read that input
	 * on change).
	 *
	 * @param {jQuery} $form Form element.
	 * @param {string} name  Base input name.
	 * @param {*}      value Rating value.
	 */
	function syncStar( $form, name, value ) {
		var num = parseInt( value, 10 );
		if ( isNaN( num ) ) {
			return;
		}

		var $hidden = byName( $form, name ).filter( 'input[type="hidden"]' );
		if ( ! $hidden.length ) {
			return;
		}

		var $rating = $form.find( '.boldform-star-rating[data-field="' + $hidden.attr( 'id' ) + '"]' );
		if ( ! $rating.length ) {
			return;
		}

		$rating.find( '.boldform-star' ).each( function () {
			var v = parseInt( this.getAttribute( 'data-value' ), 10 );
			this.classList.toggle( 'is-active', v <= num );
			this.setAttribute( 'aria-checked', v === num ? 'true' : 'false' );
			this.setAttribute( 'tabindex', v === num ? '0' : '-1' );
		} );
	}

} ( jQuery ) );
