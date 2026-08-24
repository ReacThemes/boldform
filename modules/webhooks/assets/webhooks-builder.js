/* global boldformExtWebhooks, jQuery */
/**
 * BoldForm — Webhook Builder UI
 *
 * Request Header: radio — No Headers / With Headers
 * Request Body:   radio — All Fields / Selected Fields
 * Test:           Send Test → shows Sent Request + Response tabs
 */
( function ( $ ) {
	'use strict';

	if ( typeof boldformExtWebhooks === 'undefined' ) {
		return;
	}

	var i18n    = boldformExtWebhooks.i18n;
	var nonce   = boldformExtWebhooks.nonce;
	var ajaxUrl = boldformExtWebhooks.ajaxUrl;

	var webhooks = Array.isArray( boldformExtWebhooks.webhooks )
		? boldformExtWebhooks.webhooks.map( function ( w ) { return $.extend( true, {}, w ); } )
		: [];

	// ── Helpers ───────────────────────────────────────────────────────────────

	function esc( str ) {
		return $( '<div>' ).text( String( str ) ).html();
	}

	function uid( prefix, index ) {
		return 'bfpwh-' + prefix + '-' + index + '-' + Date.now();
	}

	function syncToFormSettings() {
		$( document ).trigger( 'boldform:webhooks_updated', [ webhooks ] );
	}

	// ── KV row renderers ──────────────────────────────────────────────────────

	function renderHeaderRows( hdrs ) {
		if ( ! hdrs || ! hdrs.length ) { return ''; }
		return hdrs.map( function ( h, hi ) {
			return (
				'<div class="bfp-wh-kv-row" data-hi="' + hi + '">' +
					'<input type="text" class="bfp-wh-header-key" value="' + esc( h.key || '' ) + '" placeholder="' + esc( i18n.headerKey ) + '">' +
					'<input type="text" class="bfp-wh-header-val" value="' + esc( h.value || '' ) + '" placeholder="' + esc( i18n.headerValue ) + '">' +
					'<button type="button" class="bfp-kv-remove" data-hi="' + hi + '" title="Remove">&#x2715;</button>' +
				'</div>'
			);
		} ).join( '' );
	}

	function renderBodyRows( fields ) {
		if ( ! fields || ! fields.length ) { return ''; }
		return fields.map( function ( f, fi ) {
			return (
				'<div class="bfp-wh-kv-row" data-fi="' + fi + '">' +
					'<input type="text" class="bfp-wh-body-key" value="' + esc( f.key || '' ) + '" placeholder="' + esc( i18n.bodyKey ) + '">' +
					'<input type="text" class="bfp-wh-body-val" value="' + esc( f.value || '' ) + '" placeholder="' + esc( i18n.bodyValue ) + '">' +
					'<button type="button" class="bfp-kv-remove" data-fi="' + fi + '" title="Remove">&#x2715;</button>' +
				'</div>'
			);
		} ).join( '' );
	}

	// ── Main item renderer ────────────────────────────────────────────────────

	function renderWebhookItem( wh, index ) {
		var authNone   = ! wh.auth || 'none' === wh.auth;
		var authBasic  = 'basic'  === wh.auth;
		var authBearer = 'bearer' === wh.auth;
		var hdrsEnabled = !! wh.headers_enabled;
		var bodyAll     = ! wh.body_enabled;   // false = selected fields, true = all fields
		var hdrs        = Array.isArray( wh.headers )     ? wh.headers     : [];
		var bflds       = Array.isArray( wh.body_fields ) ? wh.body_fields : [];

		// unique IDs so labels bind to the right inputs
		var hdrNoId  = 'bfpwh-hdr-no-'  + index;
		var hdrYesId = 'bfpwh-hdr-yes-' + index;
		var bodyAllId = 'bfpwh-body-all-' + index;
		var bodySelId = 'bfpwh-body-sel-' + index;

		return (
			'<div class="bfp-webhook-item" data-index="' + index + '">' +

				/* ── Card header ── */
				'<div class="bfp-wh-item-head">' +
					'<label class="bfp-wh-toggle" title="' + esc( i18n.enabled ) + '">' +
						'<input type="checkbox" class="bfp-wh-enabled"' + ( wh.enabled ? ' checked' : '' ) + '>' +
						'<span class="bfp-wh-toggle__track"></span>' +
					'</label>' +
					'<span class="bfp-wh-item-label">' + esc( wh.label || 'Webhook' ) + '</span>' +
					'<div class="bfp-wh-item-actions">' +
						'<button type="button" class="bfp-wh-collapse" aria-expanded="true">&#9650;</button>' +
						'<button type="button" class="bfp-wh-remove-btn">' + esc( i18n.removeWebhook ) + '</button>' +
					'</div>' +
				'</div>' +

				/* ── Collapsible body ── */
				'<div class="bfp-wh-item-body">' +

					/* ── Basic fields: label / method / format ── */
					'<div class="bfp-wh-row-3col">' +
						'<div class="boldform-setting-group">' +
							'<label>' + esc( i18n.label ) + '</label>' +
							'<input type="text" class="bfp-wh-label" value="' + esc( wh.label || '' ) + '">' +
						'</div>' +
						'<div class="boldform-setting-group">' +
							'<label>' + esc( i18n.method ) + '</label>' +
							'<select class="bfp-wh-method">' +
								'<option value="POST"'  + ( 'POST'  === wh.method || ! wh.method ? ' selected' : '' ) + '>POST</option>' +
								'<option value="GET"'   + ( 'GET'   === wh.method ? ' selected' : '' ) + '>GET</option>' +
								'<option value="PUT"'   + ( 'PUT'   === wh.method ? ' selected' : '' ) + '>PUT</option>' +
								'<option value="PATCH"' + ( 'PATCH' === wh.method ? ' selected' : '' ) + '>PATCH</option>' +
							'</select>' +
						'</div>' +
						'<div class="boldform-setting-group">' +
							'<label>' + esc( i18n.format ) + '</label>' +
							'<select class="bfp-wh-format">' +
								'<option value="json"' + ( 'json' === wh.format || ! wh.format ? ' selected' : '' ) + '>' + esc( i18n.json ) + '</option>' +
								'<option value="form"' + ( 'form' === wh.format ? ' selected' : '' ) + '>' + esc( i18n.formEncoded ) + '</option>' +
							'</select>' +
						'</div>' +
					'</div>' +

					/* ── URL ── */
					'<div class="boldform-setting-group">' +
						'<label>' + esc( i18n.url ) + '</label>' +
						'<input type="url" class="bfp-wh-url" value="' + esc( wh.url || '' ) + '" placeholder="https://hooks.example.com/path">' +
					'</div>' +

					/* ── Auth ── */
					'<div class="boldform-setting-group">' +
						'<label>' + esc( i18n.auth ) + '</label>' +
						'<select class="bfp-wh-auth">' +
							'<option value="none"'   + ( authNone   ? ' selected' : '' ) + '>' + esc( i18n.none )   + '</option>' +
							'<option value="basic"'  + ( authBasic  ? ' selected' : '' ) + '>' + esc( i18n.basic )  + '</option>' +
							'<option value="bearer"' + ( authBearer ? ' selected' : '' ) + '>' + esc( i18n.bearer ) + '</option>' +
						'</select>' +
					'</div>' +
					( authBasic
						? '<div class="bfp-wh-auth-fields"><div class="bfp-wh-row-2col">' +
							'<div class="boldform-setting-group"><label>' + esc( i18n.authUser ) + '</label>' +
							'<input type="text"     class="bfp-wh-auth-user"  value="' + esc( wh.auth_user  || '' ) + '"></div>' +
							'<div class="boldform-setting-group"><label>' + esc( i18n.authPass ) + '</label>' +
							'<input type="password" class="bfp-wh-auth-pass"  value="' + esc( wh.auth_pass  || '' ) + '"></div>' +
						'</div></div>' : ''
					) +
					( authBearer
						? '<div class="bfp-wh-auth-fields"><div class="boldform-setting-group"><label>' + esc( i18n.authToken ) + '</label>' +
						  '<input type="text" class="bfp-wh-auth-token" value="' + esc( wh.auth_token || '' ) + '"></div></div>'
						: ''
					) +

					/* ════════════════════════════════════════════════
					   REQUEST HEADER  — radio: No Headers / With Headers
					   ════════════════════════════════════════════════ */
					'<div class="bfp-wh-radio-section">' +
						'<div class="bfp-wh-radio-label">' +
							esc( i18n.requestHeaders ) +
							'<span class="bfp-wh-info" title="' + esc( i18n.headersInfo ) + '">&#9432;</span>' +
						'</div>' +
						'<div class="bfp-wh-radio-group">' +
							'<label class="bfp-wh-radio-opt' + ( ! hdrsEnabled ? ' is-selected' : '' ) + '">' +
								'<input type="radio" name="' + hdrNoId + '" class="bfp-wh-headers-radio" value="0"' + ( ! hdrsEnabled ? ' checked' : '' ) + '>' +
								esc( i18n.noHeaders ) +
							'</label>' +
							'<label class="bfp-wh-radio-opt' + ( hdrsEnabled ? ' is-selected' : '' ) + '">' +
								'<input type="radio" name="' + hdrNoId + '" class="bfp-wh-headers-radio" value="1"' + ( hdrsEnabled ? ' checked' : '' ) + '>' +
								esc( i18n.withHeaders ) +
							'</label>' +
						'</div>' +
						( hdrsEnabled
							? '<div class="bfp-wh-kv-table bfp-wh-headers-table">' +
								'<div class="bfp-wh-kv-head"><span>' + esc( i18n.headerKey ) + '</span><span>' + esc( i18n.headerValue ) + '</span><span></span></div>' +
								'<div class="bfp-wh-kv-rows bfp-wh-header-rows">' + renderHeaderRows( hdrs ) + '</div>' +
								'<button type="button" class="bfp-wh-add-header bfp-kv-add">+ ' + esc( i18n.addHeader ) + '</button>' +
							'</div>'
							: ''
						) +
					'</div>' +

					/* ════════════════════════════════════════════════
					   REQUEST BODY  — radio: All Fields / Selected Fields
					   ════════════════════════════════════════════════ */
					'<div class="bfp-wh-radio-section">' +
						'<div class="bfp-wh-radio-label">' +
							esc( i18n.requestBody ) +
							'<span class="bfp-wh-info" title="' + esc( i18n.bodyInfo ) + '">&#9432;</span>' +
						'</div>' +
						'<div class="bfp-wh-radio-group">' +
							'<label class="bfp-wh-radio-opt' + ( bodyAll ? ' is-selected' : '' ) + '">' +
								'<input type="radio" name="' + bodyAllId + '" class="bfp-wh-body-radio" value="all"' + ( bodyAll ? ' checked' : '' ) + '>' +
								esc( i18n.allFields ) +
							'</label>' +
							'<label class="bfp-wh-radio-opt' + ( ! bodyAll ? ' is-selected' : '' ) + '">' +
								'<input type="radio" name="' + bodyAllId + '" class="bfp-wh-body-radio" value="selected"' + ( ! bodyAll ? ' checked' : '' ) + '>' +
								esc( i18n.selectedFields ) +
							'</label>' +
						'</div>' +
						( ! bodyAll
							? '<div class="bfp-wh-kv-table bfp-wh-body-table">' +
								'<div class="bfp-wh-kv-head"><span>' + esc( i18n.bodyKey ) + '</span><span>' + esc( i18n.bodyValue ) + '</span><span></span></div>' +
								'<div class="bfp-wh-kv-rows bfp-wh-body-rows">' + renderBodyRows( bflds ) + '</div>' +
								'<button type="button" class="bfp-wh-add-body-field bfp-kv-add">+ ' + esc( i18n.addBodyField ) + '</button>' +
							'</div>'
							: ''
						) +
					'</div>' +

					/* ── Actions: Save + Test ── */
					'<div class="bfp-wh-test-wrap">' +
						'<div class="bfp-wh-actions-row">' +
							'<button type="button" class="bfp-wh-save-btn button button-primary">' + esc( i18n.saveWebhook ) + '</button>' +
							'<button type="button" class="bfp-wh-test">' +
								'<span class="bfp-wh-test-spinner" style="display:none"></span>' +
								esc( i18n.testWebhook ) +
							'</button>' +
						'</div>' +
						'<div class="bfp-wh-test-panel" style="display:none">' +
							'<div class="bfp-wh-test-tabs">' +
								'<button type="button" class="bfp-wh-test-tab is-active" data-ttab="request">' + esc( i18n.sentRequest ) + '</button>' +
								'<button type="button" class="bfp-wh-test-tab" data-ttab="response">' + esc( i18n.receivedResponse ) + '</button>' +
							'</div>' +
							'<div class="bfp-wh-test-content" data-tcontent="request"></div>' +
							'<div class="bfp-wh-test-content is-hidden" data-tcontent="response"></div>' +
						'</div>' +
					'</div>' +

				'</div>' + /* end .bfp-wh-item-body */
			'</div>'   /* end .bfp-webhook-item */
		);
	}

	// ── Section renderer ──────────────────────────────────────────────────────

	function renderSection( formSettings ) {
		if ( formSettings && Array.isArray( formSettings.webhooks ) ) {
			webhooks = formSettings.webhooks.map( function ( w ) { return $.extend( true, {}, w ); } );
		}

		var items = '';
		webhooks.forEach( function ( w, i ) { items += renderWebhookItem( w, i ); } );

		var paneHtml =
			'<div class="bfs-stab-pane-head">' +
				'<h3>' + esc( i18n.sectionTitle ) + '<span class="boldform-ext-badge">Extended</span></h3>' +
				'<p>' + esc( i18n.sectionDesc ) + '</p>' +
			'</div>' +
			'<div class="bfp-webhooks-list">' + items + '</div>' +
			'<button type="button" class="bfp-add-webhook">+ ' + esc( i18n.addWebhook ) + '</button>';

		// Was the webhook tab active before re-render?
		var wasActive = $( '.bfs-stab-nav-item[data-stab="webhooks"]' ).hasClass( 'is-active' );

		// Remove old pane + nav item if re-rendering.
		$( '.bfs-stab-pane[data-pane="webhooks"]' ).remove();
		$( '.bfs-stab-nav-item[data-stab="webhooks"]' ).remove();

		// Inject nav item into the ext-slots area.
		var navItem =
			'<button type="button" class="bfs-stab-nav-item" data-stab="webhooks" data-stab-order="70">' +
				'<span class="bfs-stab-nav-icon"><span class="dashicons dashicons-external"></span></span>' +
				'<span class="bfs-stab-nav-text">' +
					'<span class="bfs-stab-nav-label">' + esc( i18n.sectionTitle ) + '</span>' +
					'<span class="bfs-stab-nav-desc">' + esc( i18n.sectionDesc ) + '</span>' +
				'</span>' +
				'<span class="bfs-stab-nav-arrow">&#8250;</span>' +
			'</button>';

		// Add divider before first Extended tab if not already present.
		if ( ! $( '.bfs-stab-nav-divider' ).length ) {
			$( '.bfs-stab-nav-ext-slots' ).before( '<hr class="bfs-stab-nav-divider">' );
		}
		$( '.bfs-stab-nav-ext-slots' ).append( navItem );

		// Inject pane into content area.
		var $pane = $( '<div class="bfs-stab-pane bfp-webhooks-section" data-pane="webhooks"></div>' ).html( paneHtml );
		$( '.bfs-stab-content' ).append( $pane );

		// Restore active state if webhook tab was selected before re-render.
		if ( wasActive ) {
			$( '.bfs-stab-nav-item' ).removeClass( 'is-active' );
			$( '.bfs-stab-nav-item[data-stab="webhooks"]' ).addClass( 'is-active' );
			$( '.bfs-stab-pane' ).removeClass( 'is-active' );
			$pane.addClass( 'is-active' );
		}

		bindEvents();
	}

	// ── Event binding ─────────────────────────────────────────────────────────

	function bindEvents() {
		var $p = $( '#boldform-form-settings-panel' );

		/* Add webhook */
		$p.off( 'click.bfpwh', '.bfp-add-webhook' ).on( 'click.bfpwh', '.bfp-add-webhook', function () {
			readAll();
			webhooks.push( {
				enabled: true, label: 'Webhook', url: '', method: 'POST', format: 'json',
				auth: 'none', auth_user: '', auth_pass: '', auth_token: '',
				headers_enabled: false, headers: [],
				body_enabled: false, body_fields: []
			} );
			rerender();
		} );

		/* Remove webhook */
		$p.off( 'click.bfpwh', '.bfp-wh-remove-btn' ).on( 'click.bfpwh', '.bfp-wh-remove-btn', function () {
			var idx = $( this ).closest( '.bfp-webhook-item' ).data( 'index' );
			readAll();
			webhooks.splice( idx, 1 );
			rerender();
		} );

		/* Collapse toggle */
		$p.off( 'click.bfpwh', '.bfp-wh-collapse' ).on( 'click.bfpwh', '.bfp-wh-collapse', function () {
			var $item = $( this ).closest( '.bfp-webhook-item' );
			var $body = $item.find( '.bfp-wh-item-body' );
			var open  = $body.is( ':visible' );
			$body.slideToggle( 160 );
			$( this ).html( open ? '&#9660;' : '&#9650;' ).attr( 'aria-expanded', ! open );
		} );

		/* Headers radio */
		$p.off( 'change.bfpwh', '.bfp-wh-headers-radio' ).on( 'change.bfpwh', '.bfp-wh-headers-radio', function () {
			var idx = $( this ).closest( '.bfp-webhook-item' ).data( 'index' );
			readAll();
			if ( webhooks[ idx ] ) {
				webhooks[ idx ].headers_enabled = '1' === $( this ).val();
				if ( webhooks[ idx ].headers_enabled && ! webhooks[ idx ].headers.length ) {
					webhooks[ idx ].headers.push( { key: '', value: '' } );
				}
			}
			rerender();
		} );

		/* Body radio */
		$p.off( 'change.bfpwh', '.bfp-wh-body-radio' ).on( 'change.bfpwh', '.bfp-wh-body-radio', function () {
			var idx = $( this ).closest( '.bfp-webhook-item' ).data( 'index' );
			readAll();
			if ( webhooks[ idx ] ) {
				webhooks[ idx ].body_enabled = 'selected' === $( this ).val();
				if ( webhooks[ idx ].body_enabled && ! webhooks[ idx ].body_fields.length ) {
					webhooks[ idx ].body_fields.push( { key: '', value: '' } );
				}
			}
			rerender();
		} );

		/* Auth select → re-render */
		$p.off( 'change.bfpwh', '.bfp-wh-auth' ).on( 'change.bfpwh', '.bfp-wh-auth', function () {
			readAll();
			rerender();
		} );

		/* Add header row */
		$p.off( 'click.bfpwh', '.bfp-wh-add-header' ).on( 'click.bfpwh', '.bfp-wh-add-header', function () {
			var idx = $( this ).closest( '.bfp-webhook-item' ).data( 'index' );
			readAll();
			if ( webhooks[ idx ] ) {
				if ( ! Array.isArray( webhooks[ idx ].headers ) ) { webhooks[ idx ].headers = []; }
				webhooks[ idx ].headers.push( { key: '', value: '' } );
				rerender();
			}
		} );

		/* Add body field row */
		$p.off( 'click.bfpwh', '.bfp-wh-add-body-field' ).on( 'click.bfpwh', '.bfp-wh-add-body-field', function () {
			var idx = $( this ).closest( '.bfp-webhook-item' ).data( 'index' );
			readAll();
			if ( webhooks[ idx ] ) {
				if ( ! Array.isArray( webhooks[ idx ].body_fields ) ) { webhooks[ idx ].body_fields = []; }
				webhooks[ idx ].body_fields.push( { key: '', value: '' } );
				rerender();
			}
		} );

		/* Remove KV row */
		$p.off( 'click.bfpwh', '.bfp-kv-remove' ).on( 'click.bfpwh', '.bfp-kv-remove', function () {
			var $row  = $( this ).closest( '.bfp-wh-kv-row' );
			var $item = $( this ).closest( '.bfp-webhook-item' );
			var idx   = $item.data( 'index' );
			var hi    = $row.data( 'hi' );
			var fi    = $row.data( 'fi' );
			readAll();
			if ( ! webhooks[ idx ] ) { return; }
			if ( hi !== undefined ) { webhooks[ idx ].headers.splice( hi, 1 ); }
			if ( fi !== undefined ) { webhooks[ idx ].body_fields.splice( fi, 1 ); }
			rerender();
		} );

		/* Generic input/select sync (excludes radios and enabled toggle — handled separately) */
		$p.off( 'input.bfpwh change.bfpwhinput',
			'.bfp-webhook-item input[type="text"],' +
			'.bfp-webhook-item input[type="url"],' +
			'.bfp-webhook-item input[type="password"],' +
			'.bfp-webhook-item input[type="checkbox"].bfp-wh-enabled,' +
			'.bfp-webhook-item select'
		).on( 'input.bfpwh change.bfpwhinput',
			'.bfp-webhook-item input[type="text"],' +
			'.bfp-webhook-item input[type="url"],' +
			'.bfp-webhook-item input[type="password"],' +
			'.bfp-webhook-item input[type="checkbox"].bfp-wh-enabled,' +
			'.bfp-webhook-item select',
			function () { readAll(); }
		);

		/* Save webhook → delegates to main builder save */
		$p.off( 'click.bfpwh', '.bfp-wh-save-btn' ).on( 'click.bfpwh', '.bfp-wh-save-btn', function () {
			readAll();
			var $btn = $( this );
			$btn.prop( 'disabled', true ).text( i18n.saving );
			$( '#boldform-save-form' ).trigger( 'click' );
			// Re-enable after a short delay (save is async in main builder).
			setTimeout( function () {
				$btn.prop( 'disabled', false ).text( i18n.saveWebhook );
			}, 2000 );
		} );

		/* Test tabs */
		$p.off( 'click.bfpwh', '.bfp-wh-test-tab' ).on( 'click.bfpwh', '.bfp-wh-test-tab', function () {
			var $wrap = $( this ).closest( '.bfp-wh-test-wrap' );
			var ttab  = $( this ).data( 'ttab' );
			$wrap.find( '.bfp-wh-test-tab' ).removeClass( 'is-active' );
			$( this ).addClass( 'is-active' );
			$wrap.find( '.bfp-wh-test-content' ).addClass( 'is-hidden' );
			$wrap.find( '.bfp-wh-test-content[data-tcontent="' + ttab + '"]' ).removeClass( 'is-hidden' );
		} );

		/* Test button */
		$p.off( 'click.bfpwh', '.bfp-wh-test' ).on( 'click.bfpwh', '.bfp-wh-test', function () {
			readAll();
			var $btn    = $( this );
			var $wrap   = $btn.closest( '.bfp-wh-test-wrap' );
			var $panel  = $wrap.find( '.bfp-wh-test-panel' );
			var $reqBox = $wrap.find( '[data-tcontent="request"]' );
			var $resBox = $wrap.find( '[data-tcontent="response"]' );
			var $spin   = $btn.find( '.bfp-wh-test-spinner' );
			var idx     = $btn.closest( '.bfp-webhook-item' ).data( 'index' );
			var wh      = webhooks[ idx ];

			$btn.prop( 'disabled', true );
			$spin.show();
			$panel.show();
			$reqBox.html( '<span class="bfp-wh-sending">' + esc( i18n.sending ) + '</span>' );
			$resBox.html( '' );

			// Show request tab while waiting.
			$wrap.find( '.bfp-wh-test-tab' ).removeClass( 'is-active' );
			$wrap.find( '[data-ttab="request"]' ).addClass( 'is-active' );
			$wrap.find( '.bfp-wh-test-content' ).addClass( 'is-hidden' );
			$reqBox.removeClass( 'is-hidden' );

			$.post( ajaxUrl, {
				action:  'boldform_webhook_test',
				nonce:   nonce,
				webhook: JSON.stringify( wh )
			} )
			.done( function ( res ) {
				var d = res.data || {};

				// ── Request tab ──────────────────────────────────────────────
				var method      = ( wh.method || 'POST' ).toUpperCase();
				var sentHeaders = d.request_headers || {};
				var sentBody    = d.request_body    || '';

				var reqHtml =
					'<div class="bfp-test-block">' +
						'<span class="bfp-test-method bfp-badge-' + method.toLowerCase() + '">' + esc( method ) + '</span>' +
						'<span class="bfp-test-url">' + esc( d.request_url || wh.url || '' ) + '</span>' +
					'</div>' +
					'<div class="bfp-test-block">' +
						'<div class="bfp-test-label">' + esc( i18n.headers ) + '</div>' +
						'<pre class="bfp-test-pre">' + esc( formatHeaders( sentHeaders ) ) + '</pre>' +
					'</div>' +
					( sentBody
						? '<div class="bfp-test-block">' +
							'<div class="bfp-test-label">' + esc( i18n.body ) + '</div>' +
							'<pre class="bfp-test-pre">' + esc( prettyBody( sentBody, wh.format ) ) + '</pre>' +
						'</div>'
						: ''
					);
				$reqBox.html( reqHtml );

				// ── Response tab ─────────────────────────────────────────────
				var status     = d.status || ( res.success ? 200 : 0 );
				var ok         = status >= 200 && status < 300;
				var resHeaders = d.response_headers || {};
				var resBody    = d.body || d.message || '';

				var resHtml =
					'<div class="bfp-test-block">' +
						'<span class="bfp-test-status ' + ( ok ? 'is-ok' : 'is-err' ) + '">' +
							esc( status ) + ' ' + esc( d.status_text || ( ok ? 'OK' : 'Error' ) ) +
						'</span>' +
					'</div>' +
					( Object.keys( resHeaders ).length
						? '<div class="bfp-test-block">' +
							'<div class="bfp-test-label">' + esc( i18n.headers ) + '</div>' +
							'<pre class="bfp-test-pre">' + esc( formatHeaders( resHeaders ) ) + '</pre>' +
						'</div>'
						: ''
					) +
					'<div class="bfp-test-block">' +
						'<div class="bfp-test-label">' + esc( i18n.body ) + '</div>' +
						'<pre class="bfp-test-pre">' + esc( prettyJson( resBody ) ) + '</pre>' +
					'</div>';

				$resBox.html( resHtml );

				// Auto-switch to response tab.
				$wrap.find( '.bfp-wh-test-tab' ).removeClass( 'is-active' );
				$wrap.find( '[data-ttab="response"]' ).addClass( 'is-active' );
				$wrap.find( '.bfp-wh-test-content' ).addClass( 'is-hidden' );
				$resBox.removeClass( 'is-hidden' );
			} )
			.fail( function ( xhr ) {
				$reqBox.html( '<span class="bfp-test-error">' + esc( i18n.testFail ) + ': ' + esc( xhr.statusText ) + '</span>' );
			} )
			.always( function () {
				$btn.prop( 'disabled', false );
				$spin.hide();
			} );
		} );
	}

	// ── Format helpers ────────────────────────────────────────────────────────

	function formatHeaders( obj ) {
		if ( ! obj || ! Object.keys( obj ).length ) { return '(none)'; }
		return Object.keys( obj ).map( function ( k ) { return k + ': ' + obj[ k ]; } ).join( '\n' );
	}

	function prettyJson( str ) {
		try { return JSON.stringify( JSON.parse( str ), null, 2 ); } catch ( e ) { return str; }
	}

	function prettyBody( body, format ) {
		if ( 'json' === format ) { return prettyJson( body ); }
		try { return decodeURIComponent( body ).split( '&' ).join( '\n' ); } catch ( e ) { return body; }
	}

	// ── Read all fields into webhooks[] ───────────────────────────────────────

	function readAll() {
		$( '.bfp-webhook-item' ).each( function () {
			var idx = $( this ).data( 'index' );
			if ( ! webhooks[ idx ] ) { return; }
			var wh = webhooks[ idx ];

			wh.enabled    = $( this ).find( '.bfp-wh-enabled' ).is( ':checked' );
			wh.label      = $( this ).find( '.bfp-wh-label' ).val()  || 'Webhook';
			wh.url        = $( this ).find( '.bfp-wh-url' ).val()    || '';
			wh.method     = $( this ).find( '.bfp-wh-method' ).val() || 'POST';
			wh.format     = $( this ).find( '.bfp-wh-format' ).val() || 'json';
			wh.auth       = $( this ).find( '.bfp-wh-auth' ).val()   || 'none';
			wh.auth_user  = $( this ).find( '.bfp-wh-auth-user' ).val()  || '';
			wh.auth_pass  = $( this ).find( '.bfp-wh-auth-pass' ).val()  || '';
			wh.auth_token = $( this ).find( '.bfp-wh-auth-token' ).val() || '';

			wh.headers_enabled = '1' === $( this ).find( '.bfp-wh-headers-radio:checked' ).val();
			wh.body_enabled    = 'selected' === $( this ).find( '.bfp-wh-body-radio:checked' ).val();

			var hdrs = [];
			$( this ).find( '.bfp-wh-header-rows .bfp-wh-kv-row' ).each( function () {
				hdrs.push( {
					key:   $( this ).find( '.bfp-wh-header-key' ).val() || '',
					value: $( this ).find( '.bfp-wh-header-val' ).val() || ''
				} );
			} );
			wh.headers = hdrs;

			var bflds = [];
			$( this ).find( '.bfp-wh-body-rows .bfp-wh-kv-row' ).each( function () {
				bflds.push( {
					key:   $( this ).find( '.bfp-wh-body-key' ).val() || '',
					value: $( this ).find( '.bfp-wh-body-val' ).val() || ''
				} );
			} );
			wh.body_fields = bflds;

			$( this ).find( '.bfp-wh-item-label' ).text( wh.label );
		} );

		syncToFormSettings();
	}

	// Re-render without reading from DOM first (data already in webhooks[]).
	function rerender() {
		$( '.bfp-webhooks-section' ).remove();
		renderSection( null );
	}

	// Read from DOM then re-render.
	function refresh() {
		readAll();
		rerender();
	}

	// ── Save intercept ────────────────────────────────────────────────────────

	$( document ).on( 'boldform:before_save', function ( e, formSettings ) {
		readAll();
		formSettings.webhooks = webhooks;
	} );

	// ── Init ─────────────────────────────────────────────────────────────────

	$( document ).on( 'boldform:form_settings_rendered', function ( e, formSettings ) {
		renderSection( formSettings );
	} );

} )( jQuery );
