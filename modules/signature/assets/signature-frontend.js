/**
 * BoldForm — Signature Field Frontend
 *
 * Initialises canvas-based signature pads for every `.bf-signature-wrap[data-bf-sig]`
 * element on the page. Uses vanilla mouse and touch events with quadraticCurveTo for
 * smooth stroke rendering. No third-party library is required.
 *
 * Re-initialises on the `boldform_frontend_init` custom event so that forms loaded
 * via AJAX / multi-page transitions are also handled.
 *
 * @package BoldFormExt
 */

( function ( $ ) {
	'use strict';

	/**
	 * Internal store: maps each canvas element to its stroke history so the drawing
	 * can be re-composed after a resize.
	 *
	 * @type {WeakMap<HTMLCanvasElement, Array<Array<{x:number, y:number}>>>}
	 */
	var strokeStore = ( typeof WeakMap === 'function' ) ? new WeakMap() : null;

	// -------------------------------------------------------------------------
	// Initialisation
	// -------------------------------------------------------------------------

	/**
	 * Initialise all un-initialised signature pads in the document.
	 *
	 * @return {void}
	 */
	function initAll() {
		$( '.bf-signature-wrap[data-bf-sig]' ).each( function () {
			var $wrap = $( this );

			// Prevent double-initialisation.
			if ( $wrap.data( 'bf-sig-ready' ) ) {
				return;
			}
			$wrap.data( 'bf-sig-ready', true );

			initPad( $wrap );
		} );
	}

	/**
	 * Initialise a single signature pad.
	 *
	 * @param {jQuery} $wrap The `.bf-signature-wrap` wrapper element.
	 * @return {void}
	 */
	function initPad( $wrap ) {
		var configRaw = $wrap.attr( 'data-bf-sig' );
		var config;

		try {
			config = JSON.parse( configRaw );
		} catch ( e ) {
			config = {};
		}

		var penColor = config.penColor || '#1e293b';
		var penWidth = parseInt( config.penWidth, 10 ) || 2;
		var bgColor  = config.bgColor  || '#ffffff';
		var height   = parseInt( config.height, 10 )  || 160;

		var canvas  = $wrap.find( '.bf-sig-canvas' )[ 0 ];
		var $hidden = $wrap.find( '.bf-sig-value' );
		var $clear  = $wrap.find( '.bf-sig-clear' );

		if ( ! canvas ) {
			return;
		}

		var ctx = canvas.getContext( '2d' );

		// Stroke history for resize redraw: array of stroke arrays.
		// Each stroke is an array of {x, y} normalised point objects (0–1 range).
		var strokes = [];

		// Logical (CSS-pixel) drawing dimensions. The canvas backing store is sized
		// up by devicePixelRatio so strokes stay crisp on retina / mobile screens,
		// while all drawing happens in these logical units via a scaled context.
		var logicalWidth  = 0;
		var logicalHeight = height;
		var dpr           = 1;

		// ── Canvas sizing ─────────────────────────────────────────────────────

		/**
		 * Resize the canvas to match its CSS-rendered width while preserving the
		 * configured pixel height. Redraws all stored strokes afterwards.
		 *
		 * @return {void}
		 */
		function resizeCanvas() {
			var cssWidth = $wrap.width();
			if ( cssWidth < 1 ) {
				return;
			}

			// Cap the ratio so very high-DPR screens don't blow up the backing store
			// (and the exported PNG) for no visible gain.
			var ratio = Math.min( window.devicePixelRatio || 1, 3 );

			logicalWidth  = cssWidth;
			logicalHeight = height;
			dpr           = ratio;

			// CSS size stays in logical pixels; the backing store is scaled up by DPR.
			canvas.style.width  = cssWidth + 'px';
			canvas.style.height = height + 'px';
			canvas.width  = Math.round( cssWidth * ratio );
			canvas.height = Math.round( height * ratio );

			// Setting canvas.width/height resets the transform, so re-apply the DPR
			// scale — every draw call below then works in logical (CSS) pixels.
			ctx.setTransform( ratio, 0, 0, ratio, 0, 0 );

			fillBackground();
			redrawStrokes();
		}

		/**
		 * Re-size the canvas if its visible width no longer matches the logical
		 * width it was last sized to. Covers the case where the pad is initialised
		 * inside a hidden container (a multi-step page, tab, or accordion) where
		 * `$wrap.width()` is 0 at first paint: without this the logical size stays
		 * 0, the background is never painted, and every stroke collapses onto the
		 * left edge (x = point * 0). Cheap no-op when the size is already correct.
		 *
		 * @return {void}
		 */
		function ensureSized() {
			var w = $wrap.width();
			if ( w >= 1 && Math.round( w ) !== Math.round( logicalWidth ) ) {
				resizeCanvas();
			}
		}

		/**
		 * Fill the entire canvas with the configured background colour.
		 *
		 * @return {void}
		 */
		function fillBackground() {
			ctx.fillStyle = bgColor;
			ctx.fillRect( 0, 0, logicalWidth, logicalHeight );
		}

		/**
		 * Redraw all stored strokes onto the canvas.
		 *
		 * @return {void}
		 */
		function redrawStrokes() {
			strokes.forEach( function ( stroke ) {
				drawStroke( stroke );
			} );
		}

		/**
		 * Draw a single stroke (array of normalised points) onto the canvas.
		 *
		 * Points are stored in normalised form (0–1 relative to canvas dimensions
		 * at capture time) so they scale correctly after a resize.
		 *
		 * @param {Array<{x:number, y:number}>} stroke Array of normalised points.
		 * @return {void}
		 */
		function drawStroke( stroke ) {
			if ( ! stroke || ! stroke.length ) {
				return;
			}

			var W = logicalWidth;
			var H = logicalHeight;

			// A single point (a tap/click) renders as a filled dot.
			if ( stroke.length === 1 ) {
				ctx.beginPath();
				ctx.fillStyle = penColor;
				ctx.arc( stroke[ 0 ].x * W, stroke[ 0 ].y * H, penWidth / 2, 0, Math.PI * 2 );
				ctx.fill();
				return;
			}

			ctx.beginPath();
			ctx.lineWidth   = penWidth;
			ctx.strokeStyle = penColor;
			ctx.lineJoin    = 'round';
			ctx.lineCap     = 'round';

			ctx.moveTo( stroke[ 0 ].x * W, stroke[ 0 ].y * H );

			// Smooth the path with quadratic curves through point→midpoint segments.
			for ( var i = 1; i < stroke.length - 1; i++ ) {
				var midX = ( stroke[ i ].x + stroke[ i + 1 ].x ) / 2 * W;
				var midY = ( stroke[ i ].y + stroke[ i + 1 ].y ) / 2 * H;
				ctx.quadraticCurveTo( stroke[ i ].x * W, stroke[ i ].y * H, midX, midY );
			}

			// Draw the final segment to the last point.
			var last = stroke[ stroke.length - 1 ];
			ctx.lineTo( last.x * W, last.y * H );
			ctx.stroke();
		}

		// ── Pointer position helpers ──────────────────────────────────────────

		/**
		 * Return the canvas-relative {x, y} position from a mouse or touch event.
		 *
		 * @param {MouseEvent|Touch} evt Native event or Touch object.
		 * @return {{x: number, y: number}}
		 */
		function getPos( evt ) {
			var rect = canvas.getBoundingClientRect();
			return {
				x: ( evt.clientX - rect.left ) / rect.width,
				y: ( evt.clientY - rect.top  ) / rect.height,
			};
		}

		// ── Drawing state ─────────────────────────────────────────────────────

		var isDrawing    = false;
		var currentStroke = [];

		/**
		 * Start a new stroke at the given event position.
		 *
		 * @param {MouseEvent|Touch} evt
		 * @return {void}
		 */
		function startStroke( evt ) {
			// The pad may have been initialised while hidden (logical width 0).
			// Make sure it is sized to its visible width before capturing points,
			// otherwise every coordinate collapses to the left edge.
			ensureSized();

			isDrawing     = true;
			currentStroke = [ getPos( evt ) ];

			// Render a dot immediately so a single tap is visible even before any move.
			var p = currentStroke[ 0 ];
			ctx.beginPath();
			ctx.fillStyle = penColor;
			ctx.arc( p.x * logicalWidth, p.y * logicalHeight, penWidth / 2, 0, Math.PI * 2 );
			ctx.fill();
		}

		/**
		 * Continue the current stroke.
		 *
		 * @param {MouseEvent|Touch} evt
		 * @return {void}
		 */
		function continueStroke( evt ) {
			if ( ! isDrawing ) {
				return;
			}

			var pt = getPos( evt );
			currentStroke.push( pt );

			var W   = logicalWidth;
			var H   = logicalHeight;
			var len = currentStroke.length;

			ctx.lineWidth   = penWidth;
			ctx.strokeStyle = penColor;
			ctx.lineJoin    = 'round';
			ctx.lineCap     = 'round';

			// Incremental smoothing: draw a quadratic curve between consecutive
			// midpoints using the in-between point as the control point. This is the
			// same curve the redraw produces, so the live stroke matches after resize.
			if ( len === 2 ) {
				// First segment: straight line from the start point to the first midpoint.
				var a = currentStroke[ 0 ];
				var b = currentStroke[ 1 ];
				ctx.beginPath();
				ctx.moveTo( a.x * W, a.y * H );
				ctx.lineTo( ( a.x + b.x ) / 2 * W, ( a.y + b.y ) / 2 * H );
				ctx.stroke();
			} else if ( len >= 3 ) {
				var p0 = currentStroke[ len - 3 ];
				var p1 = currentStroke[ len - 2 ];
				var p2 = currentStroke[ len - 1 ];
				ctx.beginPath();
				ctx.moveTo( ( p0.x + p1.x ) / 2 * W, ( p0.y + p1.y ) / 2 * H );
				ctx.quadraticCurveTo( p1.x * W, p1.y * H, ( p1.x + p2.x ) / 2 * W, ( p1.y + p2.y ) / 2 * H );
				ctx.stroke();
			}
		}

		/**
		 * End the current stroke, save it, and export to the hidden input.
		 *
		 * @return {void}
		 */
		function endStroke() {
			if ( ! isDrawing ) {
				return;
			}

			isDrawing = false;

			if ( currentStroke.length > 0 ) {
				strokes.push( currentStroke.slice() );
				currentStroke = [];
				exportToHidden();
				$wrap.addClass( 'has-sig' );
			}
		}

		/**
		 * Export the canvas content as a base64 PNG and store it in the hidden input.
		 *
		 * @return {void}
		 */
		function exportToHidden() {
			try {
				var dataURL = canvas.toDataURL( 'image/png' );
				$hidden.val( dataURL );
			} catch ( e ) {
				// toDataURL can throw a SecurityError when the canvas is tainted.
				$hidden.val( '' );
			}
		}

		// ── Clear ─────────────────────────────────────────────────────────────

		/**
		 * Clear all strokes, reset the canvas, and empty the hidden input.
		 *
		 * @return {void}
		 */
		function clearPad() {
			strokes       = [];
			currentStroke = [];
			isDrawing     = false;

			fillBackground();
			$hidden.val( '' );
			$wrap.removeClass( 'has-sig' );
		}

		// ── Event bindings ────────────────────────────────────────────────────

		// Mouse events.
		canvas.addEventListener( 'mousedown', function ( e ) {
			e.preventDefault();
			startStroke( e );
		} );

		canvas.addEventListener( 'mousemove', function ( e ) {
			e.preventDefault();
			continueStroke( e );
		} );

		canvas.addEventListener( 'mouseup', function ( e ) {
			e.preventDefault();
			endStroke();
		} );

		canvas.addEventListener( 'mouseleave', function () {
			endStroke();
		} );

		// Touch events.
		canvas.addEventListener( 'touchstart', function ( e ) {
			e.preventDefault();
			if ( e.touches.length > 0 ) {
				startStroke( e.touches[ 0 ] );
			}
		}, { passive: false } );

		canvas.addEventListener( 'touchmove', function ( e ) {
			e.preventDefault();
			if ( e.touches.length > 0 ) {
				continueStroke( e.touches[ 0 ] );
			}
		}, { passive: false } );

		canvas.addEventListener( 'touchend', function ( e ) {
			e.preventDefault();
			endStroke();
		}, { passive: false } );

		// Clear button.
		$clear.on( 'click', function ( e ) {
			e.preventDefault();
			clearPad();
		} );

		// Persist the stroke store for resize recovery.
		if ( strokeStore ) {
			strokeStore.set( canvas, strokes );
		}

		// Window resize — debounced.
		var resizeTimer;
		$( window ).on( 'resize.bfsig', function () {
			clearTimeout( resizeTimer );
			resizeTimer = setTimeout( resizeCanvas, 150 );
		} );

		// Re-size when the pad itself gains or changes width — fires when a hidden
		// container (multi-step page, tab, accordion) is revealed and the wrapper
		// goes from 0 to its real width, so the canvas paints and scales correctly
		// without waiting for the first stroke or a window resize.
		if ( typeof ResizeObserver === 'function' ) {
			var ro = new ResizeObserver( function () {
				ensureSized();
			} );
			ro.observe( $wrap[ 0 ] );
		}

		// Initial sizing.
		resizeCanvas();
	}

	// -------------------------------------------------------------------------
	// Bootstrap
	// -------------------------------------------------------------------------

	$( document ).ready( function () {
		initAll();
	} );

	// Re-run when BoldForm fires its frontend init event (e.g. after AJAX page loads).
	$( document ).on( 'boldform_frontend_init', function () {
		initAll();
	} );

	// Clear every signature pad after a successful submit resets the form. A
	// native reset cannot touch the canvas, so reuse each pad's Clear button —
	// which wipes the strokes, repaints the background, and empties the hidden
	// input. Falls back to all pads on the page when no form is passed.
	$( document ).on( 'boldform_form_reset', function ( e, $form ) {
		var $scope = ( $form && $form.length ) ? $( $form ) : $( document );
		$scope.find( '.bf-sig-clear' ).trigger( 'click' );
	} );

}( jQuery ) );
