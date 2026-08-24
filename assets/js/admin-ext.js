/**
 * BoldForm settings page enhancements.
 *
 * Tabs are URL-driven server-side (?tab=…, like Core) — each sidebar item is a
 * real link and only the active section card is rendered visible, so a refresh
 * or bookmark restores the exact tab. This script only adds in-page polish:
 *  - Payment gateway selectable cards (.is-selected). When a gateway is active,
 *    its key panel plus Mode/Currency are shown and the other gateway's panel is
 *    hidden; when Disabled, all payment fields are hidden. (Hidden, not removed —
 *    inputs stay in the form so their saved values are preserved on submit.)
 *  - Live feature-row highlight.
 *
 * Progressive enhancement only — everything works without JS.
 *
 * @package BoldFormExt
 */
( function () {
	'use strict';

	document.addEventListener( 'DOMContentLoaded', function () {
		var wrap = document.querySelector( '.boldform-ext-settings' );
		if ( ! wrap ) {
			return;
		}

		/* ── Payment gateway switches ──
		   One switch per gateway, any number on at once. Each gateway's key panel
		   is nested inside its own card and revealed with its switch. Mode and
		   Currency are shared and lead the card; they stay visible whatever is on,
		   because revealing them would reflow the page above the switch that was
		   just clicked. */
		var gatewayToggles = Array.prototype.slice.call( wrap.querySelectorAll( '[data-bfp-gateway-toggle]' ) );
		var keyPanels = Array.prototype.slice.call( wrap.querySelectorAll( '.boldform-ext-keys[data-bfp-gateway]' ) );

		function isGatewayOn( id ) {
			var input = wrap.querySelector( 'input[name="gateway_enabled_' + id + '"]' );
			return !! input && input.checked;
		}

		function syncGateway() {
			gatewayToggles.forEach( function ( row ) {
				row.classList.toggle( 'is-enabled', isGatewayOn( row.getAttribute( 'data-bfp-gateway-toggle' ) ) );
			} );

			// A gateway's credentials are only worth showing while it is on.
			keyPanels.forEach( function ( panel ) {
				panel.classList.toggle( 'is-hidden', ! isGatewayOn( panel.getAttribute( 'data-bfp-gateway' ) ) );
			} );
		}

		gatewayToggles.forEach( function ( card ) {
			var input = card.querySelector( 'input[type="checkbox"]' );
			if ( input ) {
				input.addEventListener( 'change', syncGateway );
			}
		} );
		syncGateway();

		/* ── Mode: one environment switch for every method ──
		   Show only the Test credential rows in Test mode and only the Live rows in
		   Live mode. Hidden (not removed) so the other mode's saved keys stay in the
		   form and survive a save.

		   Everything mode-dependent carries data-bfp-mode — credential rows, each
		   panel's header badge, and the note under the switch — so one pass keeps
		   the whole card telling the same story about which environment is active. */
		var paymentCard = wrap.querySelector( '#bfp-payments' );
		var modeInputs = Array.prototype.slice.call( wrap.querySelectorAll( 'input[name="payment_mode"]' ) );
		var modeTargets = paymentCard ? Array.prototype.slice.call( paymentCard.querySelectorAll( '[data-bfp-mode]' ) ) : [];
		var paymentConfig = wrap.querySelector( '[data-bfp-payment-config]' );

		function currentMode() {
			var checked = wrap.querySelector( 'input[name="payment_mode"]:checked' );
			return checked ? checked.value : 'test';
		}

		function syncMode() {
			var mode = currentMode();

			modeTargets.forEach( function ( el ) {
				el.classList.toggle( 'is-hidden', el.getAttribute( 'data-bfp-mode' ) !== mode );
			} );

			// Live is worth signalling on the block as a whole, not just the switch.
			if ( paymentConfig ) {
				paymentConfig.classList.toggle( 'is-live', 'live' === mode );
			}
		}

		if ( modeInputs.length ) {
			modeInputs.forEach( function ( input ) {
				input.addEventListener( 'change', syncMode );
			} );
			syncMode();
		}

		/* ── Live feature-row highlight ── */
		wrap.querySelectorAll( '.boldform-ext-feature .boldform-toggle input' ).forEach( function ( input ) {
			input.addEventListener( 'change', function () {
				var row = input.closest( '.boldform-ext-feature' );
				if ( row ) {
					row.classList.toggle( 'is-on', input.checked );
				}
			} );
		} );

		/* ── Module sub-settings ──
		   A module row can own fields that only matter while that module is on —
		   the Akismet API key is the first, and nothing here names it. Any row
		   marked data-bfp-depends-on="{key}" is revealed and hidden with the
		   matching data-bfp-module-toggle, so adding another is markup only.

		   Both hooks are attributes rather than names on purpose: every module row
		   also renders a hidden input carrying the same name as its checkbox, and
		   it comes first, so a name-based selector returns a control whose
		   `checked` is always false and which never fires `change`.

		   Rows are hidden, not removed, so a saved value survives a save made
		   while the module is off. */
		wrap.querySelectorAll( '[data-bfp-module-toggle]' ).forEach( function ( toggle ) {
			var dependents = wrap.querySelectorAll(
				'[data-bfp-depends-on="' + toggle.getAttribute( 'data-bfp-module-toggle' ) + '"]'
			);

			if ( ! dependents.length ) {
				return;
			}

			var sync = function () {
				dependents.forEach( function ( row ) {
					row.classList.toggle( 'is-hidden', ! toggle.checked );
				} );
			};

			toggle.addEventListener( 'change', sync );
			sync();
		} );

	} );
}() );
