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
 * BoldForm — Form Scheduling settings pane.
 *
 * Formerly a heredoc returned by builder_js(). As a real file it is cached like
 * any other script, and the site timezone, the timezone list and every visible
 * word arrive through wp_localize_script() instead of being interpolated into
 * PHP source — which is what kept these strings out of the translation
 * catalogue.
 */
( function ( $ ) {
	'use strict';

	var CFG     = window.boldformExtSchedulingBuilder || {};
	var I18N    = CFG.i18n || {};
	var SITE_TZ = CFG.siteTimezone || '';
	var TZ_LIST = CFG.timezones || {};

	function t( key, fallback ) {
		return I18N[ key ] || fallback;
	}

	// ── Helpers ────────────────────────────────────────────────────────────

	function escHtml( s ) {
		return $( '<div>' ).text( String( s || '' ) ).html();
	}

	function buildTzOptions( selected ) {
		var html = '';
		Object.keys( TZ_LIST ).forEach( function ( tz ) {
			html += '<option value="' + escHtml( tz ) + '"' + ( tz === selected ? ' selected' : '' ) + '>' + escHtml( TZ_LIST[ tz ] ) + '</option>';
		} );
		return html;
	}

	function collectSchedulingSettings( $pane ) {
		return {
			schedule_open_date:      $pane.find( '#bf-sched-open-date' ).val()  || '',
			schedule_close_date:     $pane.find( '#bf-sched-close-date' ).val() || '',
			schedule_tz:             $pane.find( '#bf-sched-tz' ).val()         || '',
			schedule_closed_msg:     $pane.find( '#bf-sched-closed-msg' ).val() || '',
			schedule_before_msg:     $pane.find( '#bf-sched-before-msg' ).val() || '',
			schedule_show_countdown: $pane.find( '#bf-sched-countdown' ).is( ':checked' ),
		};
	}

	// ── Core: inject the Scheduling tab ────────────────────────────────────

	$( document ).on( 'boldform:form_settings_rendered', function ( e, formSettings ) {

		var fs  = formSettings || {};
		var tz  = fs.schedule_tz || SITE_TZ;

		// ── Build pane HTML ────────────────────────────────────────────────

		var openEnabled  = !! fs.schedule_open_date;
		var closeEnabled = !! fs.schedule_close_date;
		var countdown    = !! fs.schedule_show_countdown;

		var optional = '<span style="font-weight:400;color:#94a3b8">' + escHtml( t( 'optional', '(optional)' ) ) + '</span>';

		var paneHtml =
			'<div class="bfs-stab-pane-head">' +
				'<h3>' + escHtml( t( 'title', 'Scheduling' ) ) + '</h3>' +
				'<p>' + escHtml( t( 'intro', 'Automatically open and close this form at specific dates and times.' ) ) + '</p>' +
			'</div>' +

			/* ── Timezone ── */
			'<div class="bfs-email-block">' +
				'<div class="bfs-email-block__head">' +
					'<span class="bfs-email-block__title">' + escHtml( t( 'timezone', 'Timezone' ) ) + '</span>' +
				'</div>' +
				'<div class="bfs-email-block__body" style="padding-bottom:12px">' +
					'<div class="boldform-setting-group" style="margin-bottom:0">' +
						'<select id="bf-sched-tz" style="width:100%">' + buildTzOptions( tz ) + '</select>' +
						'<p style="margin:4px 0 0;font-size:11px;color:#94a3b8">' + escHtml( t( 'timezoneNote', 'All dates below are interpreted in this timezone.' ) ) + '</p>' +
					'</div>' +
				'</div>' +
			'</div>' +

			/* ── Open date ── */
			'<div class="bfs-email-block">' +
				'<div class="bfs-email-block__head">' +
					'<span class="bfs-email-block__title">' + escHtml( t( 'openTitle', 'Open Date & Time' ) ) + '</span>' +
					'<label class="boldform-switch">' +
						'<input type="checkbox" id="bf-sched-open-enable"' + ( openEnabled ? ' checked' : '' ) + '>' +
						'<span class="boldform-switch__slider"></span>' +
					'</label>' +
				'</div>' +
				'<div class="bfs-email-block__body" id="bf-sched-open-body" style="padding-bottom:12px"' + ( openEnabled ? '' : ' hidden' ) + '>' +
					'<div class="boldform-setting-group" style="margin-bottom:0">' +
						'<label for="bf-sched-open-date">' + escHtml( t( 'openLabel', 'Form opens at' ) ) + '</label>' +
						'<input type="datetime-local" id="bf-sched-open-date" value="' + escHtml( fs.schedule_open_date || '' ) + '" style="width:100%">' +
					'</div>' +
					'<div class="boldform-setting-group" style="margin-top:10px;margin-bottom:0">' +
						'<label for="bf-sched-before-msg">' + escHtml( t( 'beforeMsgLabel', 'Message before opening' ) ) + ' ' + optional + '</label>' +
						'<textarea id="bf-sched-before-msg" rows="2" placeholder="' + escHtml( t( 'beforeMsgPlaceholder', 'This form is not open yet. Please check back later.' ) ) + '" style="width:100%">' + escHtml( fs.schedule_before_msg || '' ) + '</textarea>' +
					'</div>' +
					'<div style="display:flex;align-items:center;gap:8px;margin-top:10px">' +
						'<input type="checkbox" id="bf-sched-countdown"' + ( countdown ? ' checked' : '' ) + '>' +
						'<label for="bf-sched-countdown" style="margin:0;font-size:12px;cursor:pointer">' + escHtml( t( 'countdownLabel', 'Show countdown timer' ) ) + '</label>' +
					'</div>' +
				'</div>' +
			'</div>' +

			/* ── Close date ── */
			'<div class="bfs-email-block">' +
				'<div class="bfs-email-block__head">' +
					'<span class="bfs-email-block__title">' + escHtml( t( 'closeTitle', 'Close Date & Time' ) ) + '</span>' +
					'<label class="boldform-switch">' +
						'<input type="checkbox" id="bf-sched-close-enable"' + ( closeEnabled ? ' checked' : '' ) + '>' +
						'<span class="boldform-switch__slider"></span>' +
					'</label>' +
				'</div>' +
				'<div class="bfs-email-block__body" id="bf-sched-close-body" style="padding-bottom:12px"' + ( closeEnabled ? '' : ' hidden' ) + '>' +
					'<div class="boldform-setting-group" style="margin-bottom:0">' +
						'<label for="bf-sched-close-date">' + escHtml( t( 'closeLabel', 'Form closes at' ) ) + '</label>' +
						'<input type="datetime-local" id="bf-sched-close-date" value="' + escHtml( fs.schedule_close_date || '' ) + '" style="width:100%">' +
					'</div>' +
					'<div class="boldform-setting-group" style="margin-top:10px;margin-bottom:0">' +
						'<label for="bf-sched-closed-msg">' + escHtml( t( 'closedMsgLabel', 'Message after closing' ) ) + ' ' + optional + '</label>' +
						'<textarea id="bf-sched-closed-msg" rows="2" placeholder="' + escHtml( t( 'closedMsgPlaceholder', 'This form is now closed and no longer accepting submissions.' ) ) + '" style="width:100%">' + escHtml( fs.schedule_closed_msg || '' ) + '</textarea>' +
					'</div>' +
				'</div>' +
			'</div>';

		// ── Inject nav item ────────────────────────────────────────────────

		var $panel = $( '#boldform-form-settings-panel' );

		$panel.find( '.bfs-stab-nav-ext-slots' ).append(
			'<button type="button" class="bfs-stab-nav-item" data-stab="scheduling" data-stab-order="10">' +
				'<span class="bfs-stab-nav-icon"><span class="dashicons dashicons-calendar-alt"></span></span>' +
				'<span class="bfs-stab-nav-text">' +
					'<span class="bfs-stab-nav-label">' + escHtml( t( 'navLabel', 'Scheduling' ) ) + '</span>' +
					'<span class="bfs-stab-nav-desc">' + escHtml( t( 'navDesc', 'Auto open / close by date' ) ) + '</span>' +
				'</span>' +
				'<span class="bfs-stab-nav-arrow">&#8250;</span>' +
			'</button>'
		);

		$panel.find( '.bfs-stab-content' ).append(
			'<div class="bfs-stab-pane" data-pane="scheduling">' + paneHtml + '</div>'
		);

		// Wire tab click (re-delegate because panel is rebuilt each render).
		$panel.off( 'click.bf-sched-tab', '[data-stab="scheduling"]' )
			.on( 'click.bf-sched-tab', '[data-stab="scheduling"]', function () {
				$panel.find( '.bfs-stab-nav-item' ).removeClass( 'is-active' );
				$( this ).addClass( 'is-active' );
				$panel.find( '.bfs-stab-pane' ).removeClass( 'is-active' );
				$panel.find( '.bfs-stab-pane[data-pane="scheduling"]' ).addClass( 'is-active' );
			} );

		// ── Toggle open body ───────────────────────────────────────────────
		$panel.off( 'change.bf-sched-open', '#bf-sched-open-enable' )
			.on( 'change.bf-sched-open', '#bf-sched-open-enable', function () {
				var on = $( this ).is( ':checked' );
				var $body = $panel.find( '#bf-sched-open-body' );
				if ( on ) {
					$body.removeAttr( 'hidden' );
				} else {
					$body.attr( 'hidden', true );
					$panel.find( '#bf-sched-open-date' ).val( '' );
					$panel.find( '#bf-sched-before-msg' ).val( '' );
				}
			} );

		// ── Toggle close body ──────────────────────────────────────────────
		$panel.off( 'change.bf-sched-close', '#bf-sched-close-enable' )
			.on( 'change.bf-sched-close', '#bf-sched-close-enable', function () {
				var on = $( this ).is( ':checked' );
				var $body = $panel.find( '#bf-sched-close-body' );
				if ( on ) {
					$body.removeAttr( 'hidden' );
				} else {
					$body.attr( 'hidden', true );
					$panel.find( '#bf-sched-close-date' ).val( '' );
					$panel.find( '#bf-sched-closed-msg' ).val( '' );
				}
			} );
	} );

	// ── Collect settings before save ──────────────────────────────────────

	$( document ).on( 'boldform:before_save', function ( e, formSettings ) {
		var $pane = $( '#boldform-form-settings-panel .bfs-stab-pane[data-pane="scheduling"]' );
		if ( ! $pane.length ) return;
		var s = collectSchedulingSettings( $pane );
		$.extend( formSettings, s );
	} );

} ( jQuery ) );
