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
 * BoldForm — Draft Auto-Save settings pane.
 *
 * This used to be a heredoc returned by the module's builder_js() and attached
 * with wp_add_inline_script(). Two things were wrong with that: every visible
 * string was written into PHP source and so sat outside the translation
 * catalogue, and the whole pane was re-sent inside the HTML on every builder
 * load rather than being cached like any other script. It is a real file now,
 * and the words come from wp_localize_script().
 */
( function ( $ ) {
	'use strict';

	var I18N = ( window.boldformExtDraftAutosaveBuilder || {} ).i18n || {};

	function t( key, fallback ) {
		return I18N[ key ] || fallback;
	}

	function esc( value ) {
		return $( '<div/>' ).text( value == null ? '' : String( value ) ).html();
	}

	function collect( $pane ) {
		return {
			draft_autosave_enabled: $pane.find( '#bf-draft-enable' ).is( ':checked' )
		};
	}

	$( document ).on( 'boldform:form_settings_rendered', function ( e, formSettings ) {
		var fs      = formSettings || {};
		var enabled = !! fs.draft_autosave_enabled;

		var paneHtml =
			'<div class="bfs-stab-pane-head">' +
				'<h3>' + esc( t( 'title', 'Draft Auto-Save' ) ) + '</h3>' +
				'<p>' + esc( t( 'intro', 'Automatically save what a visitor has typed to their own browser, and restore it if they come back.' ) ) + '</p>' +
			'</div>' +

			'<div class="bfs-draft-block">' +
				'<div class="bfs-draft-block__head">' +
					'<span class="bfs-draft-block__title">' + esc( t( 'enableLabel', 'Enable Draft Auto-Save' ) ) + '</span>' +
					'<label class="boldform-switch">' +
						'<input type="checkbox" id="bf-draft-enable"' + ( enabled ? ' checked' : '' ) + '>' +
						'<span class="boldform-switch__slider"></span>' +
					'</label>' +
				'</div>' +
				'<p class="bfs-draft-block__note">' + esc( t( 'note', 'Progress is stored only in the visitor\'s browser (nothing is sent to the server). Password, captcha, and file fields are never saved, and the draft is cleared automatically once the form is submitted.' ) ) + '</p>' +
			'</div>';

		var $panel = $( '#boldform-form-settings-panel' );

		$panel.find( '.bfs-stab-nav-ext-slots' ).append(
			'<button type="button" class="bfs-stab-nav-item" data-stab="draft-autosave" data-stab-order="50">' +
				'<span class="bfs-stab-nav-icon"><span class="dashicons dashicons-backup"></span></span>' +
				'<span class="bfs-stab-nav-text">' +
					'<span class="bfs-stab-nav-label">' + esc( t( 'navLabel', 'Draft Auto-Save' ) ) + '</span>' +
					'<span class="bfs-stab-nav-desc">' + esc( t( 'navDesc', 'Restore unsaved progress' ) ) + '</span>' +
				'</span>' +
				'<span class="bfs-stab-nav-arrow">&#8250;</span>' +
			'</button>'
		);

		$panel.find( '.bfs-stab-content' ).append(
			'<div class="bfs-stab-pane" data-pane="draft-autosave">' + paneHtml + '</div>'
		);

		$panel.off( 'click.bf-draft-tab', '[data-stab="draft-autosave"]' )
			.on( 'click.bf-draft-tab', '[data-stab="draft-autosave"]', function () {
				$panel.find( '.bfs-stab-nav-item' ).removeClass( 'is-active' );
				$( this ).addClass( 'is-active' );
				$panel.find( '.bfs-stab-pane' ).removeClass( 'is-active' );
				$panel.find( '.bfs-stab-pane[data-pane="draft-autosave"]' ).addClass( 'is-active' );
			} );
	} );

	$( document ).on( 'boldform:before_save', function ( e, formSettings ) {
		var $pane = $( '#boldform-form-settings-panel .bfs-stab-pane[data-pane="draft-autosave"]' );
		if ( ! $pane.length ) return;
		$.extend( formSettings, collect( $pane ) );
	} );

} ( jQuery ) );
