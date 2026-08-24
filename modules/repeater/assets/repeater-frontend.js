/**
 * Repeater field — frontend add / remove row interactivity.
 *
 * Responsibilities:
 *   - Add a new row when the "+ Add Row" button is clicked (up to max).
 *   - Remove a row when the "Remove" button is clicked (down to min).
 *   - Re-index all row name attributes after any structural change so PHP
 *     receives a clean 0-based array.
 *   - Disable the add button and hide remove buttons at the respective limits.
 *
 * Events that trigger initialisation:
 *   - DOMContentLoaded / jQuery.ready
 *   - boldform_frontend_init  (fired by Core after dynamic form injection)
 *   - boldform_step_loaded    (fired by the multi-page module after a page turn)
 */
(function ( $ ) {
	'use strict';

	/**
	 * Initialise all .bf-repeater widgets found within $scope.
	 *
	 * @param {jQuery} $scope  Search root — defaults to $(document).
	 */
	function initRepeater( $scope ) {
		$scope = $scope && $scope.length ? $scope : $( document );

		$scope.find( '.bf-repeater[data-bf-repeater]' ).each( function () {
			var $wrap = $( this );

			// Avoid double-binding.
			if ( $wrap.data( 'bf-repeater-init' ) ) {
				return;
			}
			$wrap.data( 'bf-repeater-init', true );

			var config   = {};
			try {
				config = JSON.parse( $wrap.attr( 'data-bf-repeater' ) || '{}' );
			} catch ( err ) {
				config = {};
			}

			var min = parseInt( config.min, 10 ) || 1;
			var max = parseInt( config.max, 10 ) || 5;

			/**
			 * Return the current number of rows.
			 *
			 * @return {number}
			 */
			function getRowCount() {
				return $wrap.find( '.bf-repeater__row' ).length;
			}

			/**
			 * Show / hide remove buttons and enable / disable the add button
			 * based on the current row count vs min/max limits.
			 */
			function updateButtons() {
				var count = getRowCount();
				$wrap.find( '.bf-repeater__remove' ).toggle( count > min );
				$wrap.find( '.bf-repeater__add' )
					.prop( 'disabled', count >= max )
					.toggleClass( 'is-disabled', count >= max );
			}

			/**
			 * Re-index every input[name] inside each row so the indices are
			 * contiguous starting from 0.
			 *
			 * Input name format: FIELD_NAME[ROW_INDEX][SUB_FIELD_ID]
			 * The regex /\[\d+\]\[/ matches the first bracketed integer segment
			 * followed by a second opening bracket, replacing only the integer.
			 */
			function reindexRows() {
				$wrap.find( '.bf-repeater__row' ).each( function ( rowIdx ) {
					$( this ).find( '[name]' ).each( function () {
						var name    = $( this ).attr( 'name' );
						var updated = name.replace( /\[\d+\]\[/, '[' + rowIdx + '][' );
						$( this ).attr( 'name', updated );
					} );
				} );
			}

			// Capture a clean template from the first row (before any user input).
			/**
			 * Clear every input in a row without destroying option values.
			 *
			 * jQuery's .val('') on a radio/checkbox overwrites its `value`
			 * attribute (wiping the option) instead of unchecking it, so choice
			 * sub-fields must be reset by toggling `checked` and selects by index.
			 *
			 * @param {jQuery} $row Row to clear.
			 */
			function resetRow( $row ) {
				$row.find( 'input[type="radio"], input[type="checkbox"]' ).prop( 'checked', false );
				$row.find( 'input' ).not( '[type="radio"], [type="checkbox"]' ).val( '' );
				$row.find( 'textarea' ).val( '' );
				$row.find( 'select' ).prop( 'selectedIndex', 0 );
			}

			var $template = $wrap.find( '.bf-repeater__row' ).first().clone( false );
			resetRow( $template );

			// --- Add row ---------------------------------------------------------
			$wrap.on( 'click', '.bf-repeater__add', function () {
				if ( getRowCount() >= max ) {
					return;
				}

				var $newRow = $template.clone( false );

				// Reset all values in the cloned row.
				resetRow( $newRow );

				$wrap.find( '.bf-repeater__rows' ).append( $newRow );
				reindexRows();
				updateButtons();

				// Move focus to the first input in the new row for accessibility.
				$newRow.find( 'input:first, textarea:first, select:first' ).first().trigger( 'focus' );
			} );

			// --- Remove row ------------------------------------------------------
			$wrap.on( 'click', '.bf-repeater__remove', function () {
				if ( getRowCount() <= min ) {
					return;
				}

				$( this ).closest( '.bf-repeater__row' ).remove();
				reindexRows();
				updateButtons();
			} );

			// Set initial button state.
			updateButtons();
		} );
	}

	// --- Bootstrap -----------------------------------------------------------

	$( document ).ready( function () {
		initRepeater( $( document ) );
	} );

	$( document ).on( 'boldform_frontend_init boldform_step_loaded', function ( e, formEl ) {
		var $scope = formEl ? $( formEl ) : $( document );
		initRepeater( $scope );
	} );

	// Collapse user-added rows back to the configured minimum after a successful
	// submit resets the form. A native reset clears each input but leaves the
	// extra rows in the DOM, so reuse the Remove button (which re-indexes and
	// updates the add/remove button state) until only the minimum remain.
	$( document ).on( 'boldform_form_reset', function ( e, formEl ) {
		var $scope = formEl ? $( formEl ) : $( document );
		$scope.find( '.bf-repeater[data-bf-repeater]' ).each( function () {
			var $wrap = $( this );
			var min   = 1;
			try {
				min = parseInt( JSON.parse( $wrap.attr( 'data-bf-repeater' ) || '{}' ).min, 10 ) || 1;
			} catch ( err ) {
				min = 1;
			}
			var guard = 0;
			while ( $wrap.find( '.bf-repeater__row' ).length > min && guard++ < 50 ) {
				$wrap.find( '.bf-repeater__remove' ).last().trigger( 'click' );
			}
		} );
	} );

}( jQuery ) );
