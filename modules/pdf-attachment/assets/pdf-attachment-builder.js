/**
 * PDF Attachment — builder controls.
 *
 * Fills the `.boldform-email-attachment-slot` containers Core renders inside
 * each email block (admin + user) with a toggle, and — on one block only — the
 * shared filename template and password.
 *
 * Those two fields appear once because there is one PDF per submission, not one
 * per email: both notifications attach the same file. Putting them in both
 * places would imply two names for one document, and would also put two
 * elements on every id. They render on the first *enabled* block, preferring
 * admin, so they are reachable in every configuration that produces a PDF —
 * including admin email on with its PDF off and only the user confirmation
 * attaching.
 *
 * Two things this has to get right, both learned from the other email modules:
 *
 *   1. Core re-renders the whole Form Settings panel on many unrelated changes,
 *      which destroys these controls. So every edit is mirrored onto Core's live
 *      formSettings object as it happens — the value survives in the model even
 *      when the DOM carrying it does not, and comes back on the next render.
 *   2. On save we only write keys whose controls are actually present. Writing
 *      unconditionally would blank a form's settings whenever the panel happened
 *      to be showing a different tab, or whenever an email block was switched
 *      off and its slot therefore absent.
 */
( function ( $ ) {
	'use strict';

	var config = window.boldformExtPdfAttachment || {};
	var KEYS   = config.keys || {};
	var LABELS = config.labels || {};

	/**
	 * Core's live formSettings object, handed over on each render.
	 */
	var liveFS = {};

	/**
	 * Escape a value for insertion into an HTML attribute or text node.
	 *
	 * The quote replacements are not optional. Serialising a text node escapes
	 * only &, < and >, so a value carrying a double quote closes the attribute
	 * it was interpolated into: a password of my"pass renders as value="my"pass"
	 * and reads back as my, which the next save then writes to the database.
	 * That locks every later PDF with a password the admin never chose and
	 * cannot see. Core's own escapeHtml() does the same two replacements.
	 *
	 * @param {*} value Raw value.
	 * @return {string} Escaped string.
	 */
	function esc( value ) {
		return $( '<div>' ).text( null === value || undefined === value ? '' : value ).html()
			.replace( /"/g, '&quot;' ).replace( /'/g, '&#39;' );
	}

	/**
	 * Whether a block's PDF toggle is on, honouring the pre-split setting.
	 *
	 * A form saved before the per-notification split carries only the old
	 * `pa_enabled` key, which meant "attach to the admin notification". Reading
	 * it as the admin value keeps those forms showing what they actually do.
	 *
	 * @param {Object} fs    Live formSettings.
	 * @param {string} block 'admin' or 'user'.
	 * @return {boolean} Whether it is enabled.
	 */
	function isOn( fs, block ) {
		var key = KEYS[ block ];

		if ( Object.prototype.hasOwnProperty.call( fs, key ) ) {
			return !! fs[ key ];
		}

		return 'admin' === block && !! fs[ KEYS.legacy ];
	}

	/**
	 * Whether a block's slot is on the page and will actually be filled.
	 *
	 * Core omits a slot when its email block is switched off, and render() skips
	 * the user slot on a build that cannot attach to that email. A block failing
	 * either test can never show a field, so it must never be chosen to host one.
	 *
	 * @param {string} block 'admin' or 'user'.
	 * @return {boolean} Whether the block renders.
	 */
	function blockRenders( block ) {
		if ( 'user' === block && ! config.userSupported ) {
			return false;
		}

		return $( '.boldform-email-attachment-slot[data-email-slot="' + block + '"]' ).length > 0;
	}

	/**
	 * Which block should carry the shared filename and password fields.
	 *
	 * Keyed off which block is *enabled*, not merely which slot exists. Picking
	 * by slot presence alone leaves a real configuration with nowhere to put the
	 * fields: admin email on but its PDF off, user PDF on. The admin block wins
	 * the slot test, then hides its body because it is disabled, and the user
	 * block hides its own because it is not the host — so a PDF goes out with a
	 * password the admin can no longer read or change.
	 *
	 * @param {Object} fs Live formSettings.
	 * @return {string} 'admin' or 'user'.
	 */
	function filenameHost( fs ) {
		if ( blockRenders( 'admin' ) && isOn( fs, 'admin' ) ) {
			return 'admin';
		}

		if ( blockRenders( 'user' ) && isOn( fs, 'user' ) ) {
			return 'user';
		}

		// Nothing enabled, so nothing will show the fields either way; park on a
		// block that exists to keep the markup stable.
		return blockRenders( 'admin' ) ? 'admin' : 'user';
	}

	/**
	 * Build the control markup for one block.
	 *
	 * @param {Object} fs    Live formSettings.
	 * @param {string} block 'admin' or 'user'.
	 * @return {string} HTML.
	 */
	function markup( fs, block ) {
		var enabled  = isOn( fs, block );
		var showName = enabled && block === filenameHost( fs );
		var body     = '';

		// Only the host emits the fields. Rendering them hidden on the other
		// block too would put two elements on every id and two matches on every
		// class selector, and the save handler reads .val() off the first match
		// in document order -- which is the copy the admin was not editing, and
		// therefore stale.
		if ( showName ) {
			body = '<div class="bf-pa__body">' +
				'<label class="bf-pa__label" for="bf-pa-filename">' + esc( LABELS.filename ) + '</label>' +
				'<input type="text" id="bf-pa-filename" class="bf-pa-filename" ' +
					'value="' + esc( fs[ KEYS.filename ] || '' ) + '" ' +
					'placeholder="' + esc( LABELS.placeholder ) + '">' +
				'<p class="bf-pa__help">' + esc( LABELS.filenameHelp ) + '</p>' +
				'<label class="bf-pa__label" for="bf-pa-password">' + esc( LABELS.password ) + '</label>' +
				'<input type="text" id="bf-pa-password" class="bf-pa-password" ' +
					'maxlength="' + esc( config.maxPassword || 32 ) + '" ' +
					'value="' + esc( fs[ KEYS.password ] || '' ) + '" autocomplete="off">' +
				'<p class="bf-pa__help">' + esc( LABELS.passwordHelp ) + '</p>' +
			'</div>';
		}

		return '<div class="bf-pa" data-bf-pa-block="' + esc( block ) + '">' +
			'<div class="bf-pa__head">' +
				'<label class="bf-pa__toggle">' +
					'<input type="checkbox" class="bf-pa-enable"' + ( enabled ? ' checked' : '' ) + '>' +
					'<span class="bf-pa__title">' + esc( LABELS.heading ) + '</span>' +
				'</label>' +
				'<p class="bf-pa__description">' + esc( LABELS.description ) + '</p>' +
				( 'user' === block && enabled
					? '<p class="bf-pa__warning">' + esc( LABELS.userWarning ) + '</p>'
					: ''
				) +
			'</div>' +
			body +
		'</div>';
	}

	/**
	 * Render the controls into whichever slots Core put on the page.
	 *
	 * @param {Object} fs Live formSettings.
	 * @return {void}
	 */
	function render( fs ) {
		$( '.boldform-email-attachment-slot' ).each( function () {
			var block = $( this ).data( 'email-slot' );

			// Core renders the user slot only on a build that supports attaching
			// to that email; skip it otherwise rather than offering a checkbox
			// whose promise cannot be kept.
			if ( 'user' === block && ! config.userSupported ) {
				return;
			}

			$( this ).html( markup( fs, block ) );
		} );
	}

	$( document ).on( 'boldform:form_settings_rendered', function ( event, formSettings ) {
		liveFS = formSettings || {};
		render( liveFS );
	} );

	// Mirror edits onto the live model immediately — see note 1 above.
	$( document ).on( 'change', '.bf-pa-enable', function () {
		var block = $( this ).closest( '.bf-pa' ).data( 'bf-pa-block' );

		if ( ! KEYS[ block ] ) {
			return;
		}

		liveFS[ KEYS[ block ] ] = $( this ).is( ':checked' );

		// A re-render is the simplest way to keep the filename field on the right
		// block and the user warning in step with the toggle.
		render( liveFS );

		// The re-render replaced the checkbox that was focused, which drops a
		// keyboard user back to <body> and restarts their next Tab from the top
		// of the page. Put focus back on the control they just operated.
		$( '.bf-pa[data-bf-pa-block="' + block + '"] .bf-pa-enable' ).trigger( 'focus' );
	} );

	$( document ).on( 'input change', '.bf-pa-filename', function () {
		liveFS[ KEYS.filename ] = $( this ).val();
	} );

	// type="text", not "password": this locks a document rather than authenticating
	// anyone, the admin needs to read it back to share it, and masking it would
	// invite browsers to offer to save it as a login credential.
	$( document ).on( 'input change', '.bf-pa-password', function () {
		liveFS[ KEYS.password ] = $( this ).val();
	} );

	$( document ).on( 'boldform:before_save', function ( event, formSettings ) {
		if ( ! formSettings ) {
			return;
		}

		liveFS = formSettings;

		$( '.boldform-email-attachment-slot .bf-pa' ).each( function () {
			var block = $( this ).data( 'bf-pa-block' );

			if ( ! KEYS[ block ] ) {
				return;
			}

			formSettings[ KEYS[ block ] ] = $( this ).find( '.bf-pa-enable' ).is( ':checked' );
		} );

		var $name = $( '.bf-pa-filename' );

		if ( $name.length ) {
			formSettings[ KEYS.filename ] = $name.val();
		}

		var $password = $( '.bf-pa-password' );

		if ( $password.length ) {
			formSettings[ KEYS.password ] = $password.val();
		}
	} );
}( jQuery ) );
