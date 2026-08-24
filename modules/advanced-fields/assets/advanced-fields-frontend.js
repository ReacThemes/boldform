/**
 * BoldForm — Advanced Fields Frontend
 *
 * Handles interactive behaviour for:
 *  password_field, rich_text, date_range, nps, matrix, lookup, geolocation
 */
( function () {
	'use strict';

	/**
	 * Localized strings, with English fallbacks.
	 *
	 * Only the geolocation field speaks to the visitor in words, and its strings
	 * used to be written inline here — outside the translation catalogue on markup
	 * a visitor reads. PHP now passes them in; the fallbacks keep this file working
	 * on its own if the config is ever missing.
	 */
	var BF_I18N = ( window.boldformExtAdvancedFields || {} ).i18n || {};

	function t( key, fallback ) {
		return BF_I18N[ key ] || fallback;
	}

	// =========================================================================
	// 1. Password — show/hide toggle + confirm match
	// =========================================================================

	function initPassword() {
		document.querySelectorAll( '.bf-password-toggle' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var targetId = btn.dataset.target;
				var input    = document.getElementById( targetId );
				if ( ! input ) return;
				var isText = input.type === 'text';
				input.type = isText ? 'password' : 'text';
				btn.classList.toggle( 'is-visible', ! isText );
			} );
		} );

		document.querySelectorAll( '.bf-password-confirm' ).forEach( function ( confirm ) {
			confirm.addEventListener( 'input', function () {
				var matchId   = confirm.dataset.match;
				var original  = document.getElementById( matchId );
				var msgEl     = confirm.closest( '.bf-password-wrap' ).querySelector( '.bf-password-match-msg' );
				if ( ! original || ! msgEl ) return;
				if ( confirm.value === '' ) {
					msgEl.hidden = true;
					return;
				}
				var matches = confirm.value === original.value;
				msgEl.hidden      = false;
				msgEl.textContent = matches ? '✓ Passwords match' : '✗ Passwords do not match';
				msgEl.className   = 'bf-password-match-msg ' + ( matches ? 'is-match' : 'is-mismatch' );
			} );
		} );
	}

	// =========================================================================
	// 2. Rich Text Editor — WordPress TinyMCE (wp.editor)
	// =========================================================================

	// Upgrade each .bf-rte-textarea into a full TinyMCE editor via the WordPress
	// editor API (loaded by wp_enqueue_editor() in the field renderer). Falls back
	// gracefully to a plain textarea when the editor API is unavailable; content is
	// re-sanitized server-side with wp_kses_post() on submit.
	function initRichText( retries ) {
		retries = ( typeof retries === 'number' ) ? retries : 20;

		var ready = window.wp && wp.editor && typeof wp.editor.initialize === 'function';
		if ( ! ready ) {
			// Editor scripts load in the footer; retry briefly until wp.editor exists.
			if ( retries > 0 ) {
				setTimeout( function () { initRichText( retries - 1 ); }, 150 );
			}
			return;
		}

		document.querySelectorAll( '.bf-rte-wrap[data-bf-rte] .bf-rte-textarea' ).forEach( function ( ta ) {
			if ( ! ta.id || ta.dataset.bfRteReady ) {
				return;
			}
			ta.dataset.bfRteReady = '1';

			var wrap   = ta.closest( '.bf-rte-wrap' );
			var height = wrap ? parseInt( wrap.getAttribute( 'data-height' ), 10 ) : 0;

			// Remove any stale instance for this id (re-init after AJAX / step change).
			try { wp.editor.remove( ta.id ); } catch ( e ) {}

			wp.editor.initialize( ta.id, {
				mediaButtons: false,
				quicktags: false,
				tinymce: {
					menubar: false,
					statusbar: false,
					branding: false,
					height: height || 200,
					toolbar1: 'bold italic underline | bullist numlist | link unlink | blockquote | removeformat | undo redo',
					content_style: 'body{font-family:inherit;font-size:14px}'
				}
			} );
		} );
	}

	// =========================================================================
	// 3. Date Range Picker — lightweight inline calendar
	// =========================================================================

	function initDateRange() {
		document.querySelectorAll( '.bf-daterange-wrap' ).forEach( function ( wrap ) {
			var input     = wrap.querySelector( '.bf-daterange-input' );
			var hidden    = wrap.querySelector( '.bf-daterange-value' );
			var picker    = wrap.querySelector( '.bf-daterange-picker' );
			var icon      = wrap.querySelector( '.bf-daterange-icon' );
			var clearBtn  = wrap.querySelector( '.bf-drp-clear' );
			var applyBtn  = wrap.querySelector( '.bf-drp-apply' );
			var sep       = wrap.dataset.separator || ' to ';
			var minDays   = wrap.dataset.minDays   ? parseInt( wrap.dataset.minDays, 10 )   : null;
			var maxDays   = wrap.dataset.maxDays   ? parseInt( wrap.dataset.maxDays, 10 )   : null;

			var startDate = null;
			var endDate   = null;
			var viewDate  = new Date();

			function formatDate( d ) {
				var fmt = wrap.dataset.format || 'Y-m-d';
				var mon = [ 'Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec' ][ d.getMonth() ];
				var map = {
					Y: String( d.getFullYear() ),
					m: String( d.getMonth() + 1 ).padStart( 2, '0' ),
					d: String( d.getDate() ).padStart( 2, '0' ),
					M: mon
				};
				// Replace each token once so e.g. "d M Y" no longer leaves "M" behind.
				return fmt.replace( /Y|m|d|M/g, function ( token ) { return map[ token ]; } );
			}

			function renderMonth( container, offset ) {
				var date  = new Date( viewDate.getFullYear(), viewDate.getMonth() + offset, 1 );
				var month = date.toLocaleDateString( 'en', { month: 'long', year: 'numeric' } );
				var first = new Date( date.getFullYear(), date.getMonth(), 1 ).getDay();
				var days  = new Date( date.getFullYear(), date.getMonth() + 1, 0 ).getDate();

				var html = '<div class="bf-drp-head">';
				if ( offset === 0 ) html += '<button type="button" class="bf-drp-nav bf-drp-prev">&#8249;</button>';
				else html += '<span></span>';
				html += '<span class="bf-drp-month-label">' + month + '</span>';
				if ( offset === 1 ) html += '<button type="button" class="bf-drp-nav bf-drp-next">&#8250;</button>';
				else html += '<span></span>';
				html += '</div>';
				html += '<div class="bf-drp-grid">';
				[ 'Su','Mo','Tu','We','Th','Fr','Sa' ].forEach( function (d) { html += '<span class="bf-drp-dow">' + d + '</span>'; } );
				for ( var i = 0; i < first; i++ ) html += '<span></span>';
				for ( var d2 = 1; d2 <= days; d2++ ) {
					var thisDay = new Date( date.getFullYear(), date.getMonth(), d2 );
					var cls = 'bf-drp-day';
					if ( startDate && thisDay.toDateString() === startDate.toDateString() ) cls += ' is-start';
					if ( endDate   && thisDay.toDateString() === endDate.toDateString() )   cls += ' is-end';
					if ( startDate && endDate && thisDay > startDate && thisDay < endDate )  cls += ' is-in-range';
					html += '<span class="' + cls + '" data-ts="' + thisDay.getTime() + '">' + d2 + '</span>';
				}
				html += '</div>';
				container.innerHTML = html;
			}

			function renderPicker() {
				var months = picker.querySelectorAll( '.bf-drp-month' );
				months.forEach( function ( m ) {
					renderMonth( m, parseInt( m.dataset.offset, 10 ) );
				} );
			}

			// Join a start/end as "start <sep> end" with the separator always padded
			// by single spaces, so it never runs together (the stored separator is
			// trimmed on save, e.g. " to " -> "to").
			function formatRange( a, b ) {
				var s = ( sep || '' ).trim() || 'to';
				return formatDate( a ) + ' ' + s + ' ' + formatDate( b );
			}

			// A complete range that also satisfies any min/max-days constraint.
			function isValidRange() {
				if ( ! startDate || ! endDate ) return false;
				var diff = Math.round( Math.abs( endDate - startDate ) / 86400000 );
				if ( minDays !== null && diff < minDays ) return false;
				if ( maxDays !== null && diff > maxDays ) return false;
				return true;
			}

			// Live-reflect the current selection in the input as the user picks
			// (start only, or full range). The submitted hidden value is committed
			// on Apply; closing without Apply reverts the input to the committed value.
			function updateInputDisplay() {
				if ( startDate && endDate ) {
					input.value = formatRange( startDate, endDate );
				} else if ( startDate ) {
					input.value = formatDate( startDate );
				} else {
					input.value = '';
				}
			}

			// Open/close the picker from the input or the calendar icon.
			function togglePicker() {
				picker.hidden = ! picker.hidden;
				if ( ! picker.hidden ) renderPicker();
			}
			input.addEventListener( 'click', togglePicker );
			if ( icon ) icon.addEventListener( 'click', togglePicker );

			// Navigate months / pick days
			picker.addEventListener( 'click', function ( e ) {
				// Clicks inside the picker must not reach the outside-click handler:
				// re-rendering days/nav detaches the clicked node, which would then
				// look like an outside click and wrongly close the picker.
				e.stopPropagation();
				if ( e.target.classList.contains( 'bf-drp-prev' ) ) {
					viewDate = new Date( viewDate.getFullYear(), viewDate.getMonth() - 1, 1 );
					renderPicker();
				} else if ( e.target.classList.contains( 'bf-drp-next' ) ) {
					viewDate = new Date( viewDate.getFullYear(), viewDate.getMonth() + 1, 1 );
					renderPicker();
				} else if ( e.target.classList.contains( 'bf-drp-day' ) ) {
					var ts  = parseInt( e.target.dataset.ts, 10 );
					var day = new Date( ts );
					if ( ! startDate || ( startDate && endDate ) ) {
						startDate = day; endDate = null;
					} else if ( day < startDate ) {
						endDate = startDate; startDate = day;
					} else {
						endDate = day;
					}
					renderPicker();
					updateInputDisplay();
					// Commit a complete, valid range immediately so the value persists
					// even if the user clicks away (or Next) without pressing Apply.
					if ( isValidRange() ) {
						hidden.value = formatRange( startDate, endDate );
					}
				}
			} );

			// Hover preview: once a start is picked (and no end yet), shade the
			// tentative range up to the hovered day.
			picker.addEventListener( 'mouseover', function ( e ) {
				if ( ! e.target.classList.contains( 'bf-drp-day' ) ) return;
				if ( ! startDate || endDate ) return;
				var hoverDay = new Date( parseInt( e.target.dataset.ts, 10 ) );
				var lo = hoverDay < startDate ? hoverDay : startDate;
				var hi = hoverDay < startDate ? startDate : hoverDay;
				picker.querySelectorAll( '.bf-drp-day' ).forEach( function ( cell ) {
					var cd = new Date( parseInt( cell.dataset.ts, 10 ) );
					cell.classList.toggle( 'is-preview', cd > lo && cd < hi );
					cell.classList.toggle(
						'is-preview-end',
						cd.toDateString() === hoverDay.toDateString() &&
							hoverDay.toDateString() !== startDate.toDateString()
					);
				} );
			} );

			// Clear the preview shading when the pointer leaves the calendar.
			picker.addEventListener( 'mouseleave', function () {
				picker.querySelectorAll( '.is-preview, .is-preview-end' ).forEach( function ( cell ) {
					cell.classList.remove( 'is-preview', 'is-preview-end' );
				} );
			} );

			clearBtn && clearBtn.addEventListener( 'click', function () {
				startDate = null; endDate = null;
				input.value = ''; hidden.value = '';
				picker.hidden = true;
			} );

			applyBtn && applyBtn.addEventListener( 'click', function () {
				if ( ! startDate || ! endDate ) return;
				var diff = Math.round( Math.abs( endDate - startDate ) / 86400000 );
				if ( minDays !== null && diff < minDays ) {
					alert( t( 'rangeMin', 'Please select at least %d day(s).' ).replace( '%d', minDays ) );
					return;
				}
				if ( maxDays !== null && diff > maxDays ) {
					alert( t( 'rangeMax', 'Date range cannot exceed %d day(s).' ).replace( '%d', maxDays ) );
					return;
				}
				var val      = formatRange( startDate, endDate );
				input.value  = val;
				hidden.value = val;
				picker.hidden = true;
			} );

			// Close on outside click. Revert any uncommitted live preview in the
			// input back to the last applied value so it never disagrees with the
			// submitted (hidden) value.
			document.addEventListener( 'click', function ( e ) {
				if ( ! wrap.contains( e.target ) ) {
					if ( ! picker.hidden ) {
						input.value = hidden.value;
					}
					picker.hidden = true;
				}
			} );
		} );
	}

	// =========================================================================
	// 4. NPS — colour-coded scale interaction
	// =========================================================================

	function initNps() {
		document.querySelectorAll( '.bf-nps-wrap' ).forEach( function ( wrap ) {
			wrap.addEventListener( 'change', function ( e ) {
				if ( e.target.type !== 'radio' ) return;
				var val = parseInt( e.target.value, 10 );
				wrap.querySelectorAll( '.bf-nps-btn' ).forEach( function ( btn, i ) {
					btn.classList.remove( 'is-selected', 'is-detractor', 'is-passive', 'is-promoter' );
					if ( i <= val ) {
						btn.classList.add( 'is-selected' );
						btn.classList.add( val <= 6 ? 'is-detractor' : val <= 8 ? 'is-passive' : 'is-promoter' );
					}
				} );
			} );
		} );
	}

	// =========================================================================
	// 5. Matrix — nothing extra needed (native inputs do the work)
	// =========================================================================

	// =========================================================================
	// 6. Lookup / Autocomplete
	// =========================================================================

	function initLookup() {
		document.querySelectorAll( '.bf-lookup-wrap' ).forEach( function ( wrap ) {
			var input      = wrap.querySelector( '.bf-lookup-input' );
			var list       = wrap.querySelector( '.bf-lookup-list' );
			var hidden     = wrap.querySelector( '.bf-lookup-value' );
			var items      = JSON.parse( wrap.dataset.items || '[]' );
			var minChars   = parseInt( wrap.dataset.minChars, 10 )   || 2;
			var maxResults = parseInt( wrap.dataset.maxResults, 10 ) || 8;
			var allowCustom = wrap.dataset.allowCustom === '1';

			input.addEventListener( 'input', function () {
				var q = input.value.trim().toLowerCase();
				hidden.value = allowCustom ? input.value : '';

				if ( q.length < minChars ) { list.hidden = true; list.innerHTML = ''; return; }

				var matches = items.filter( function ( item ) {
					return item.toLowerCase().indexOf( q ) !== -1;
				} ).slice( 0, maxResults );

				if ( ! matches.length ) { list.hidden = true; list.innerHTML = ''; return; }

				list.innerHTML = matches.map( function ( item ) {
					return '<li class="bf-lookup-item" tabindex="0">' + item.replace( new RegExp( '(' + q.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' ) + ')', 'gi' ), '<mark>$1</mark>' ) + '</li>';
				} ).join( '' );
				list.hidden = false;
			} );

			list.addEventListener( 'click', function ( e ) {
				var li = e.target.closest( '.bf-lookup-item' );
				if ( ! li ) return;
				var val      = li.textContent;
				input.value  = val;
				hidden.value = val;
				list.hidden  = true;
				list.innerHTML = '';
			} );

			list.addEventListener( 'keydown', function ( e ) {
				if ( e.key === 'Enter' ) {
					var active = list.querySelector( ':focus' );
					if ( active ) active.click();
				}
			} );

			document.addEventListener( 'click', function ( e ) {
				if ( ! wrap.contains( e.target ) ) { list.hidden = true; }
			} );
		} );
	}

	// =========================================================================
	// 7. Geolocation — browser Geolocation API + optional Leaflet map
	// =========================================================================

	function initGeolocation() {
		document.querySelectorAll( '.bf-geo-wrap' ).forEach( function ( wrap ) {
			var btn      = wrap.querySelector( '.bf-geo-detect-btn' );
			var addrDisp = wrap.querySelector( '.bf-geo-address' );
			var latIn    = wrap.querySelector( '.bf-geo-lat' );
			var lngIn    = wrap.querySelector( '.bf-geo-lng' );
			var addrIn   = wrap.querySelector( '.bf-geo-addr-val' );
			var status   = wrap.querySelector( '.bf-geo-status' );
			var mapEl    = wrap.querySelector( '.bf-geo-map' );
			var store    = wrap.dataset.store || 'both';
			var map      = null;
			var marker   = null;

			if ( ! btn ) return;

			// Build the text shown in the (read-only) address box. The hidden inputs
			// store coordinates and address separately; this just decides what the
			// user sees, honouring the "Store format" setting:
			//   latlng  → "lat, lng"
			//   address → the address (coords as fallback if lookup failed)
			//   both    → "address (lat, lng)"
			function composeDisplay( addr, lat, lng ) {
				var coords = lat + ', ' + lng;
				if ( 'latlng' === store ) {
					return coords;
				}
				if ( 'address' === store ) {
					return addr || coords;
				}
				return addr ? addr + ' (' + coords + ')' : coords;
			}

			// ── Map (Leaflet, bundled locally) ────────────────────────────────
			// This field auto-detects the current location; the map is a read-only
			// preview that shows where the detected point is. Built once on load (at
			// a neutral world view) when a map is configured and Leaflet is present;
			// the marker is dropped/moved when a location is detected.
			function ensureMap() {
				if ( map || ! mapEl || ! window.L ) {
					return;
				}
				map = L.map( mapEl, {
					scrollWheelZoom: false
				} ).setView( [ 20, 0 ], 2 );
				L.tileLayer( 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
					attribution: '© OpenStreetMap contributors',
					maxZoom: 19
				} ).addTo( map );
				mapEl.style.display = 'block';
				// The container starts hidden (display:none), so Leaflet first sized
				// it to 0×0 — recompute now that it is visible.
				setTimeout( function () { map.invalidateSize(); }, 60 );
			}

			function placeMarker( lat, lng ) {
				if ( ! map ) {
					return;
				}
				if ( ! marker ) {
					marker = L.marker( [ lat, lng ] ).addTo( map );
				} else {
					marker.setLatLng( [ lat, lng ] );
				}
			}

			// Store the detected coordinates, show them on the map, and reverse-
			// geocode them into the address box. The lat/lng and address hidden
			// inputs are only present per the field's "Store format" setting, so
			// every write is guarded.
			function setLocation( lat, lng ) {
				if ( latIn ) { latIn.value = lat; }
				if ( lngIn ) { lngIn.value = lng; }
				if ( map ) {
					placeMarker( lat, lng );
					map.setView( [ lat, lng ], 14 );
				}
				reverseGeocode( lat, lng );
			}

			function reverseGeocode( lat, lng ) {
				fetch( 'https://nominatim.openstreetmap.org/reverse?lat=' + lat + '&lon=' + lng + '&format=json' )
					.then( function ( r ) { return r.json(); } )
					.then( function ( data ) {
						var addr = data.display_name || '';
						// Stored address stays clean (no coords); coords live in their
						// own hidden inputs. The visible box may show both.
						if ( addrIn ) { addrIn.value = addr; }
						addrDisp.value = composeDisplay( addr, lat, lng );
						showStatus( '✓ ' + t( 'geoDetected', 'Location detected' ), false );
					} )
					.catch( function () {
						if ( addrIn ) { addrIn.value = ''; }
						addrDisp.value = composeDisplay( '', lat, lng );
						showStatus( '✓ ' + t( 'geoNoAddress', 'Location detected (address lookup failed)' ), false );
					} );
			}

			ensureMap();

			// ── Detect Location (browser Geolocation API; needs HTTPS) ─────────
			btn.addEventListener( 'click', function () {
				if ( ! navigator.geolocation ) {
					showStatus( t( 'geoUnsupported', 'Geolocation is not supported by your browser.' ), true );
					return;
				}
				btn.disabled = true;
				showStatus( t( 'geoDetecting', 'Detecting location…' ), false );

				navigator.geolocation.getCurrentPosition(
					function ( pos ) {
						btn.disabled = false;
						setLocation( pos.coords.latitude, pos.coords.longitude );
					},
					function ( err ) {
						btn.disabled = false;
						var msg = err.message || 'permission denied';
						if ( ! window.isSecureContext ) {
							msg = 'detection needs a secure (https) connection.';
						}
						showStatus( t( 'geoFailed', 'Could not detect location: %s' ).replace( '%s', msg ), true );
					},
					{ enableHighAccuracy: true, timeout: 10000 }
				);
			} );

			function showStatus( msg, isError ) {
				if ( ! status ) return;
				status.textContent = msg;
				status.className   = 'bf-geo-status' + ( isError ? ' is-error' : '' );
				status.hidden      = false;
			}
		} );
	}

	// =========================================================================
	// Rich text: sync before form submit
	// =========================================================================

	function syncRteOnSubmit() {
		document.querySelectorAll( 'form' ).forEach( function ( form ) {
			if ( ! form.querySelector( '.bf-rte-textarea' ) || form.dataset.bfRteSubmitBound ) {
				return;
			}
			form.dataset.bfRteSubmitBound = '1';

			// Capture phase so the editor content is flushed into the textarea BEFORE
			// BoldForm's own submit handler serialises the form (AJAX or classic POST).
			form.addEventListener( 'submit', function ( e ) {
				if ( window.tinymce && typeof window.tinymce.triggerSave === 'function' ) {
					window.tinymce.triggerSave();
				}

				// The textarea is hidden under TinyMCE, so validate "required" here
				// rather than relying on the native (non-focusable) required attribute.
				form.querySelectorAll( '.bf-rte-textarea[data-required]' ).forEach( function ( ta ) {
					var wrap  = ta.closest( '.bf-rte-wrap' );
					var empty = ta.value.replace( /<[^>]*>/g, '' ).replace( /&nbsp;/gi, ' ' ).trim() === '';
					if ( empty ) {
						e.preventDefault();
						if ( wrap ) wrap.classList.add( 'bf-rte-error' );
					} else if ( wrap ) {
						wrap.classList.remove( 'bf-rte-error' );
					}
				} );
			}, true );
		} );
	}

	// =========================================================================
	// Init
	// =========================================================================

	function init() {
		initPassword();
		initRichText();
		initDateRange();
		initNps();
		initLookup();
		initGeolocation();
		syncRteOnSubmit();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

	// Re-initialise the rich-text editor (and bind submit-save) for forms injected
	// after load — AJAX renders and multi-step page turns. These are jQuery custom
	// events, so listen via jQuery when present.
	if ( window.jQuery ) {
		window.jQuery( document ).on( 'boldform_frontend_init boldform_step_loaded', function () {
			initRichText();
			syncRteOnSubmit();
		} );

		// Re-sync advanced-field widgets after a successful submit resets the form.
		// A native reset clears the underlying inputs but leaves these custom
		// layers (date-range display, NPS highlight, TinyMCE body) showing stale
		// state, so reset each one explicitly.
		window.jQuery( document ).on( 'boldform_form_reset', function ( e, formEl ) {
			var $scope = ( formEl && formEl.length ) ? window.jQuery( formEl ) : window.jQuery( document );

			// Date range — reuse each picker's Clear button (resets its internal
			// start/end state plus the visible and hidden inputs).
			$scope.find( '.bf-drp-clear' ).trigger( 'click' );

			// NPS — drop the colour-coded highlight (native reset unchecks the
			// radios but leaves the selection classes behind).
			$scope.find( '.bf-nps-wrap .bf-nps-btn' ).each( function () {
				this.classList.remove( 'is-selected', 'is-detractor', 'is-passive', 'is-promoter' );
			} );

			// Rich text — empty the TinyMCE iframe body (a native reset only
			// clears the backing textarea, not the live editor).
			if ( window.tinymce ) {
				$scope.find( '.bf-rte-wrap[data-bf-rte] .bf-rte-textarea' ).each( function () {
					var ed = this.id ? window.tinymce.get( this.id ) : null;
					if ( ed ) {
						ed.setContent( '' );
					}
				} );
			}
		} );
	}

} )();
