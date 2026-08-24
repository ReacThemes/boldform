/*
 * TEMPORARY BRIDGE FILE — do not hand-edit.
 *
 * The canonical source is the file of the same name in the extended half's own
 * repository, which is not yet at the pinned commit. Generated here by running
 * the P4 rename over that file, so the two cannot drift.
 *
 * Delete this file, and the P22 patch that pairs with it, as soon as the pin
 * advances past the commit carrying the original.
 */
/**
 * BoldForm — Akismet Anti-Spam settings pane.
 *
 * Formerly a heredoc returned by builder_js(). As a real file it is cached like
 * any other script, and every visible word — including the hint that names the
 * screen where the API key is entered — now arrives through
 * wp_localize_script() and is translatable.
 */
( function ( $ ) {
	'use strict';

	var CFG     = window.boldformExtAkismetBuilder || {};
	var I18N    = CFG.i18n || {};
	var HAS_KEY = !! CFG.hasKey;

	function t( key, fallback ) {
		return I18N[ key ] || fallback;
	}

	function esc( value ) {
		return $( '<div/>' ).text( value == null ? '' : String( value ) ).html();
	}

	// Two of these carry markup from PHP (a <strong> around a screen name), so
	// they are inserted as HTML. Both are first-party translated strings, never
	// anything a user typed.
	var HINTS = {
		spam: t( 'hintSpam', 'Spam is saved to <strong>Entries &rarr; Spam</strong>, where you can review or restore it. The visitor still sees your normal success message.' ),
		block: t( 'hintBlock', 'Spam is rejected immediately and never stored. The visitor sees a neutral error message.' )
	};

	$( document ).on( 'boldform:form_settings_rendered', function ( e, formSettings ) {
		var fs = formSettings || {};
		// Default ON when the form has no saved value yet.
		var on = ( typeof fs.akismet_enabled === 'undefined' ) ? true : !! fs.akismet_enabled;
		var action = ( fs.akismet_action === 'block' ) ? 'block' : 'spam';

		var warn = HAS_KEY ? '' :
			'<p class="bf-akismet-warn">' +
			t( 'missingKey', 'Add your Akismet API key to activate spam protection.' ) +
			'</p>';

		var paneHtml =
			'<div class="bfs-stab-pane-head">' +
				'<h3>' + esc( t( 'title', 'Anti-Spam' ) ) + '</h3>' +
				'<p>' + esc( t( 'intro', 'Check submissions with Akismet and keep spam out of your entries.' ) ) + '</p>' +
			'</div>' +
			'<div class="bfs-email-block">' +
				'<div class="bfs-email-block__head">' +
					'<span class="bfs-email-block__title">' + esc( t( 'enableLabel', 'Akismet spam protection' ) ) + '</span>' +
					'<label class="boldform-switch">' +
						'<input type="checkbox" id="bf-akismet-enable"' + ( on ? ' checked' : '' ) + '>' +
						'<span class="boldform-switch__slider"></span>' +
					'</label>' +
				'</div>' +
				'<div class="bfs-email-block__body">' +
					'<p class="bf-akismet-desc">' + esc( t( 'description', 'When on, each submission to this form is checked against Akismet.' ) ) + '</p>' +
					'<div class="bf-akismet-action-row' + ( on ? '' : ' is-disabled' ) + '">' +
						'<label class="bf-akismet-action-label" for="bf-akismet-action">' + esc( t( 'actionLabel', 'When spam is detected' ) ) + '</label>' +
						'<select id="bf-akismet-action" class="bf-akismet-action"' + ( on ? '' : ' disabled' ) + '>' +
							'<option value="spam"' + ( 'spam' === action ? ' selected' : '' ) + '>' + esc( t( 'actionSpam', 'Move to spam folder (recommended)' ) ) + '</option>' +
							'<option value="block"' + ( 'block' === action ? ' selected' : '' ) + '>' + esc( t( 'actionBlock', 'Block the submission' ) ) + '</option>' +
						'</select>' +
						'<p class="bf-akismet-action-hint">' + HINTS[ action ] + '</p>' +
					'</div>' +
					warn +
				'</div>' +
			'</div>';

		var $panel = $( '#boldform-form-settings-panel' );

		$panel.find( '.bfs-stab-nav-ext-slots' ).append(
			'<button type="button" class="bfs-stab-nav-item" data-stab="antispam" data-stab-order="30">' +
				'<span class="bfs-stab-nav-icon"><span class="dashicons dashicons-shield-alt"></span></span>' +
				'<span class="bfs-stab-nav-text">' +
					'<span class="bfs-stab-nav-label">' + esc( t( 'navLabel', 'Anti-Spam' ) ) + '</span>' +
					'<span class="bfs-stab-nav-desc">' + esc( t( 'navDesc', 'Akismet spam filtering' ) ) + '</span>' +
				'</span>' +
				'<span class="bfs-stab-nav-arrow">&#8250;</span>' +
			'</button>'
		);

		$panel.find( '.bfs-stab-content' ).append(
			'<div class="bfs-stab-pane" data-pane="antispam">' + paneHtml + '</div>'
		);

		$panel.off( 'click.bf-akismet-tab', '[data-stab="antispam"]' )
			.on( 'click.bf-akismet-tab', '[data-stab="antispam"]', function () {
				$panel.find( '.bfs-stab-nav-item' ).removeClass( 'is-active' );
				$( this ).addClass( 'is-active' );
				$panel.find( '.bfs-stab-pane' ).removeClass( 'is-active' );
				$panel.find( '.bfs-stab-pane[data-pane="antispam"]' ).addClass( 'is-active' );
			} );

		// Enable/disable the action selector with the master toggle.
		$panel.off( 'change.bf-akismet-toggle', '#bf-akismet-enable' )
			.on( 'change.bf-akismet-toggle', '#bf-akismet-enable', function () {
				var checked = $( this ).is( ':checked' );
				$panel.find( '.bf-akismet-action-row' ).toggleClass( 'is-disabled', ! checked );
				$panel.find( '#bf-akismet-action' ).prop( 'disabled', ! checked );
			} );

		// Swap the explanatory hint to match the chosen action.
		$panel.off( 'change.bf-akismet-action', '#bf-akismet-action' )
			.on( 'change.bf-akismet-action', '#bf-akismet-action', function () {
				var val = ( 'block' === $( this ).val() ) ? 'block' : 'spam';
				$panel.find( '.bf-akismet-action-hint' ).html( HINTS[ val ] );
			} );
	} );

	$( document ).on( 'boldform:before_save', function ( e, formSettings ) {
		var $pane = $( '#boldform-form-settings-panel .bfs-stab-pane[data-pane="antispam"]' );
		if ( ! $pane.length ) { return; }
		$.extend( formSettings, {
			akismet_enabled: $pane.find( '#bf-akismet-enable' ).is( ':checked' ),
			akismet_action: ( 'block' === $pane.find( '#bf-akismet-action' ).val() ) ? 'block' : 'spam'
		} );
	} );

} ( jQuery ) );
