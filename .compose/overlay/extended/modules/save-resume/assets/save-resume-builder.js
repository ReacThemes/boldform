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
 * BoldForm — Save & Resume settings pane.
 *
 * Formerly a heredoc returned by builder_js() and attached with
 * wp_add_inline_script(). Moved to a real file so the pane is cached like any
 * other script and, more importantly, so every visible word comes through
 * wp_localize_script() and lands in the translation catalogue.
 */
( function ( $ ) {
	'use strict';

	var CFG          = window.boldformExtSaveResumeBuilder || {};
	var I18N         = CFG.i18n || {};
	var DEFAULT_TEXT = CFG.defaultButtonText || 'Save and continue later';

	function t( key, fallback ) {
		return I18N[ key ] || fallback;
	}

	function escHtml( s ) {
		return $( '<div>' ).text( String( s == null ? '' : s ) ).html();
	}

	function collect( $pane ) {
		return {
			save_resume_enabled:     $pane.find( '#bf-sr-enable' ).is( ':checked' ),
			save_resume_button_text: $pane.find( '#bf-sr-button-text' ).val() || '',
			save_resume_expiry_days: parseInt( $pane.find( '#bf-sr-expiry' ).val(), 10 ) || 30,
			save_resume_email:       $pane.find( '#bf-sr-email' ).is( ':checked' )
		};
	}

	$( document ).on( 'boldform:form_settings_rendered', function ( e, formSettings ) {
		var fs       = formSettings || {};
		var enabled  = !! fs.save_resume_enabled;
		var btnText  = fs.save_resume_button_text || DEFAULT_TEXT;
		var expiry   = parseInt( fs.save_resume_expiry_days, 10 ) || 30;
		var emailOn  = !! fs.save_resume_email;

		var paneHtml =
			'<div class="bfs-stab-pane-head">' +
				'<h3>' + escHtml( t( 'title', 'Save & Resume' ) ) + '</h3>' +
				'<p>' + escHtml( t( 'intro', 'Let visitors save their progress and return later through a private link.' ) ) + '</p>' +
			'</div>' +

			'<div class="bfs-email-block">' +
				'<div class="bfs-email-block__head">' +
					'<span class="bfs-email-block__title">' + escHtml( t( 'enableLabel', 'Enable Save & Resume' ) ) + '</span>' +
					'<label class="boldform-switch">' +
						'<input type="checkbox" id="bf-sr-enable"' + ( enabled ? ' checked' : '' ) + '>' +
						'<span class="boldform-switch__slider"></span>' +
					'</label>' +
				'</div>' +
				'<div class="bfs-email-block__body" id="bf-sr-body"' + ( enabled ? '' : ' hidden' ) + '>' +
					'<div class="boldform-setting-group" style="margin-bottom:12px">' +
						'<label for="bf-sr-button-text">' + escHtml( t( 'buttonLabel', 'Button label' ) ) + '</label>' +
						'<input type="text" id="bf-sr-button-text" value="' + escHtml( btnText ) + '" placeholder="' + escHtml( DEFAULT_TEXT ) + '" style="width:100%">' +
					'</div>' +
					'<div class="boldform-setting-group" style="margin-bottom:12px">' +
						'<label for="bf-sr-expiry">' + escHtml( t( 'expiryLabel', 'Link expires after (days)' ) ) + '</label>' +
						'<input type="number" id="bf-sr-expiry" min="1" max="365" value="' + escHtml( expiry ) + '" style="width:120px">' +
					'</div>' +
					'<div style="display:flex;align-items:center;gap:8px">' +
						'<input type="checkbox" id="bf-sr-email"' + ( emailOn ? ' checked' : '' ) + '>' +
						'<label for="bf-sr-email" style="margin:0;font-size:12px;cursor:pointer">' + escHtml( t( 'emailLabel', 'Email the resume link (when the form has an email field)' ) ) + '</label>' +
					'</div>' +
				'</div>' +
			'</div>';

		var $panel = $( '#boldform-form-settings-panel' );

		$panel.find( '.bfs-stab-nav-pro-slots' ).append(
			'<button type="button" class="bfs-stab-nav-item" data-stab="save-resume" data-stab-order="60">' +
				'<span class="bfs-stab-nav-icon"><span class="dashicons dashicons-admin-links"></span></span>' +
				'<span class="bfs-stab-nav-text">' +
					'<span class="bfs-stab-nav-label">' + escHtml( t( 'navLabel', 'Save & Resume' ) ) + '</span>' +
					'<span class="bfs-stab-nav-desc">' + escHtml( t( 'navDesc', 'Save progress & continue later' ) ) + '</span>' +
				'</span>' +
				'<span class="bfs-stab-nav-arrow">&#8250;</span>' +
			'</button>'
		);

		$panel.find( '.bfs-stab-content' ).append(
			'<div class="bfs-stab-pane" data-pane="save-resume">' + paneHtml + '</div>'
		);

		$panel.off( 'click.bf-sr-tab', '[data-stab="save-resume"]' )
			.on( 'click.bf-sr-tab', '[data-stab="save-resume"]', function () {
				$panel.find( '.bfs-stab-nav-item' ).removeClass( 'is-active' );
				$( this ).addClass( 'is-active' );
				$panel.find( '.bfs-stab-pane' ).removeClass( 'is-active' );
				$panel.find( '.bfs-stab-pane[data-pane="save-resume"]' ).addClass( 'is-active' );
			} );

		$panel.off( 'change.bf-sr-enable', '#bf-sr-enable' )
			.on( 'change.bf-sr-enable', '#bf-sr-enable', function () {
				var $body = $panel.find( '#bf-sr-body' );
				if ( $( this ).is( ':checked' ) ) {
					$body.removeAttr( 'hidden' );
				} else {
					$body.attr( 'hidden', true );
				}
			} );
	} );

	$( document ).on( 'boldform:before_save', function ( e, formSettings ) {
		var $pane = $( '#boldform-form-settings-panel .bfs-stab-pane[data-pane="save-resume"]' );
		if ( ! $pane.length ) return;
		$.extend( formSettings, collect( $pane ) );
	} );

} ( jQuery ) );
