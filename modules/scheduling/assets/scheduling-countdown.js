/**
 * BoldForm — Scheduling countdown and auto-reload.
 *
 * Drives the "opens in" countdown card and the auto-reload that swaps a
 * scheduled form in (or out) exactly on time. Every value it needs is already
 * server-rendered onto the markup as a data attribute — `data-remaining` on the
 * countdown, `data-reload-in` on the wrapper — both computed from the site
 * clock, not the visitor's, so a wrong local time cannot skew the timer.
 *
 * The script is therefore stateless and configuration-free: it can be enqueued
 * as an ordinary footer asset with no localized data and no inline companion.
 *
 * @package BoldForm
 */
( function () {
	'use strict';

	function bfNow() {
		return ( window.performance && performance.now ) ? performance.now() : Date.now();
	}

	function bfScd() {
		document.querySelectorAll( '.bf-schedule-countdown' ).forEach( function ( el ) {
			if ( el.dataset.bfInit ) {
				return;
			}
			el.dataset.bfInit = '1';

			var remainMs = parseInt( el.dataset.remaining, 10 ) * 1000;
			if ( isNaN( remainMs ) ) {
				return;
			}

			var start = bfNow();
			var nums  = {};
			[ 'days', 'hours', 'minutes', 'seconds' ].forEach( function ( u ) {
				nums[ u ] = el.querySelector( '.bf-scd-num[data-unit="' + u + '"]' );
			} );
			if ( ! nums.seconds ) {
				return;
			}

			function pad( n ) {
				return ( n < 10 ? '0' : '' ) + n;
			}
			function set( u, v ) {
				if ( nums[ u ] ) {
					nums[ u ].textContent = pad( v );
				}
			}
			function tick() {
				var diff = remainMs - ( bfNow() - start );
				if ( diff <= 0 ) {
					set( 'days', 0 );
					set( 'hours', 0 );
					set( 'minutes', 0 );
					set( 'seconds', 0 );
					clearInterval( iv );
					return;
				}
				set( 'days', Math.floor( diff / 864e5 ) );
				set( 'hours', Math.floor( ( diff % 864e5 ) / 36e5 ) );
				set( 'minutes', Math.floor( ( diff % 36e5 ) / 6e4 ) );
				set( 'seconds', Math.floor( ( diff % 6e4 ) / 1e3 ) );
			}

			tick();
			var iv = setInterval( tick, 1000 );
		} );

		// Matches both the gate card wrapper (.bf-schedule-wrap, form closed) and the
		// hidden marker appended to an open form that is due to close (.bf-schedule-reload).
		document.querySelectorAll( '[data-reload-in]' ).forEach( function ( wrap ) {
			if ( wrap.dataset.bfReloadInit ) {
				return;
			}
			wrap.dataset.bfReloadInit = '1';

			var reloadMs = parseInt( wrap.dataset.reloadIn, 10 ) * 1000;
			if ( isNaN( reloadMs ) ) {
				return;
			}
			if ( reloadMs <= 0 ) {
				location.reload();
				return;
			}
			setTimeout( function () {
				location.reload();
			}, reloadMs );
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', bfScd );
	} else {
		bfScd();
	}
}() );
