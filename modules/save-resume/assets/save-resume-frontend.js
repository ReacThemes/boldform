/**
 * BoldForm — Save & Resume (front end).
 *
 * For every form whose config Core localised into `window.boldformSaveResume.forms`:
 *   1. Injects a "Save and continue later" button next to the submit button.
 *   2. On click, serialises the form and POSTs it to the save endpoint, then
 *      shows a panel with the private resume link (and a copy button).
 *   3. When the page was opened via a resume link, prefills every saved field.
 *
 * @package BoldFormExt
 */
( function ( $ ) {
	'use strict';

	// jQuery's ready (NOT native DOMContentLoaded): this script is a footer asset
	// that depends on `boldform-frontend`, so registering our ready callback
	// after Core's guarantees it runs AFTER Core has bound its widget handlers
	// (slider value label, custom select mirror) and initialised them — otherwise
	// our prefill would set values before those handlers exist and the visual
	// widgets would not re-sync.
	$( function () {
		var base = window.boldformSaveResumeBase || {};
		var reg  = window.boldformSaveResume || { forms: {} };
		var forms = reg.forms || {};

		Object.keys( forms ).forEach( function ( fid ) {
			var cfg   = forms[ fid ] || {};
			var $form = $( '.boldform-form[data-form-id="' + fid + '"]' ).first();

			if ( ! $form.length || $form.is( '[data-boldform-preview]' ) ) {
				return;
			}
			if ( $form.data( 'bfSrReady' ) ) {
				return;
			}
			$form.data( 'bfSrReady', true );

			setupForm( $form, fid, cfg, base );
		} );
	} );

	/**
	 * Wires a single form: resume prefill + the save button.
	 */
	function setupForm( $form, fid, cfg, base ) {
		if ( cfg.resumeData ) {
			prefill( $form, cfg.resumeData );
			if ( cfg.i18n && cfg.i18n.resumed ) {
				showNotice( $form, cfg.i18n.resumed );
			}
		}

		var $submit = $form.find( '.boldform-form__submit' ).first();
		if ( ! $submit.length ) {
			return;
		}

		var $btn = $( '<button type="button" class="boldform-sr-btn"></button>' )
			.text( cfg.buttonText || 'Save and continue later' );

		$submit.after( $btn );

		$btn.on( 'click', function ( e ) {
			e.preventDefault();
			saveProgress( $form, cfg, base, $btn );
		} );
	}

	/**
	 * Serialises the form and posts it to the save endpoint.
	 */
	function saveProgress( $form, cfg, base, $btn ) {
		if ( $btn.prop( 'disabled' ) ) {
			return;
		}
		var i18n = cfg.i18n || {};
		var orig = $btn.text();
		$btn.prop( 'disabled', true ).text( i18n.saving || 'Saving…' );

		var fd = new FormData( $form[ 0 ] );
		fd.set( 'action', 'boldform_ext_save_progress' );
		fd.set( 'save_nonce', cfg.nonce || '' );
		fd.set( 'bf_page_url', window.location.href );

		$.ajax( {
			url: base.ajaxUrl,
			type: 'POST',
			data: fd,
			processData: false,
			contentType: false
		} ).done( function ( res ) {
			if ( res && res.success && res.data && res.data.resumeUrl ) {
				showPanel( $form, cfg, res.data );
			} else {
				showError( $form, cfg, res );
			}
		} ).fail( function () {
			showError( $form, cfg, null );
		} ).always( function () {
			$btn.prop( 'disabled', false ).text( orig );
		} );
	}

	/**
	 * Renders the "your progress is saved" panel with the resume link.
	 */
	function showPanel( $form, cfg, data ) {
		clearMessages( $form );
		var i18n = cfg.i18n || {};

		var $panel = $( '<div class="boldform-sr-panel" role="status"></div>' );
		$panel.append( $( '<div class="boldform-sr-panel__title"></div>' ).text( i18n.savedTitle || 'Your progress is saved' ) );
		$panel.append( $( '<p class="boldform-sr-panel__body"></p>' ).text( i18n.savedBody || '' ) );

		var $row   = $( '<div class="boldform-sr-panel__row"></div>' );
		var $input = $( '<input type="text" class="boldform-sr-panel__link" readonly>' ).val( data.resumeUrl );
		var $copy  = $( '<button type="button" class="boldform-sr-panel__copy"></button>' ).text( i18n.copy || 'Copy link' );

		$copy.on( 'click', function () {
			$input[ 0 ].focus();
			$input[ 0 ].select();
			var done = function () {
				$copy.text( i18n.copied || 'Copied!' );
				setTimeout( function () { $copy.text( i18n.copy || 'Copy link' ); }, 2000 );
			};
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( data.resumeUrl ).then( done, function () { fallbackCopy( done ); } );
			} else {
				fallbackCopy( done );
			}
		} );

		$row.append( $input ).append( $copy );
		$panel.append( $row );

		if ( data.emailed && i18n.emailed ) {
			$panel.append( $( '<p class="boldform-sr-panel__note"></p>' ).text( i18n.emailed ) );
		}

		$form.prepend( $panel );
		if ( $panel[ 0 ].scrollIntoView ) {
			$panel[ 0 ].scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
		}
	}

	function fallbackCopy( done ) {
		try {
			document.execCommand( 'copy' );
			done();
		} catch ( e ) {} // eslint-disable-line no-empty
	}

	/**
	 * Renders an error message above the form.
	 */
	function showError( $form, cfg, res ) {
		clearMessages( $form );
		var i18n = cfg.i18n || {};
		var msg  = ( res && res.data && res.data.message ) ? res.data.message : ( i18n.error || 'Sorry, your progress could not be saved.' );
		$form.prepend( $( '<div class="boldform-sr-panel boldform-sr-panel--error" role="alert"></div>' ).text( msg ) );
	}

	/**
	 * Renders the "welcome back" notice above a resumed form.
	 */
	function showNotice( $form, text ) {
		$form.prepend( $( '<div class="boldform-sr-notice" role="status"></div>' ).text( text ) );
	}

	function clearMessages( $form ) {
		$form.find( '.boldform-sr-panel' ).remove();
	}

	/**
	 * Prefills saved values back into the form's fields.
	 *
	 * The stored keys are collapsed by PHP the way it parses bracketed input
	 * names, so we must reconstruct them:
	 *   - a plain object ({first,last} / {street,city,…}) is a composite field —
	 *     its inputs are named `base[subkey]`;
	 *   - an array (["a","b"]) is a multi-value field (checkbox group / multi
	 *     select) — its inputs are named `base[]`;
	 *   - anything else is a scalar named `base`.
	 * We fire both `input` and `change` so native controls AND the custom
	 * slider / select / star widgets re-sync.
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
	 */
	function fireEvents( $els ) {
		$els.each( function () {
			this.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			this.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
	}

	/**
	 * Sets a single-valued field (text/email/textarea/select/radio/single-checkbox/slider/date/time).
	 */
	function setScalar( $form, name, value ) {
		var $els = byName( $form, name );
		if ( ! $els.length ) {
			return;
		}

		// Flatpickr date/time fields (Core uses altInput:true): the named input is
		// hidden and holds the machine value, while a separate visible alt-input
		// shows the formatted date. Setting .val() on the hidden input does NOT
		// update the picker's state or its visible display — drive it through the
		// instance API. `setDate(value, false)` parses the stored dateFormat value
		// (Y-m-d / H:i), updates the hidden input AND the alt-input, and does not
		// fire onChange. The instance lives on the original input element.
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
	 * input keyed on the base name; the visual `.boldform-star-rating` does
	 * not re-read that input on change).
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
