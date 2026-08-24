/**
 * Image Choice field — frontend interactivity.
 *
 * Manages is-checked state for styled tile grids (radio/checkbox).
 * The native <input> drives form submission; CSS class drives visual state.
 */
(function ( $ ) {
	'use strict';

	function initImageChoice( $scope ) {
		$scope = $scope && $scope.length ? $scope : $( document );

		$scope.find( '.bf-image-choice' ).each( function () {
			var $grid = $( this );

			if ( $grid.data( 'bf-ic-init' ) ) {
				return;
			}
			$grid.data( 'bf-ic-init', true );

			var isCheckbox = $grid.data( 'type' ) === 'checkbox';

			// Sync visual state from any pre-checked inputs (server-side repopulation).
			$grid.find( '.bf-image-choice__item' ).each( function () {
				$( this ).toggleClass( 'is-checked', !! $( this ).find( 'input' ).prop( 'checked' ) );
			} );

			// Click handler — manage checked state fully in JS since inputs have
			// pointer-events:none and cannot be toggled natively by the browser.
			$grid.on( 'click', '.bf-image-choice__item', function ( e ) {
				e.preventDefault();

				var $item  = $( this );
				var $input = $item.find( 'input' );

				if ( isCheckbox ) {
					var nowChecked = ! $input.prop( 'checked' );
					$input.prop( 'checked', nowChecked );
					$item.toggleClass( 'is-checked', nowChecked );
				} else {
					// Radio: clear all, select this.
					$grid.find( '.bf-image-choice__item' ).removeClass( 'is-checked' );
					$grid.find( '.bf-image-choice__item input' ).prop( 'checked', false );
					$item.addClass( 'is-checked' );
					$input.prop( 'checked', true );
				}

				$input.trigger( 'change' );
			} );
		} );
	}

	$( document ).ready( function () {
		initImageChoice( $( document ) );
	} );

	$( document ).on( 'boldform_frontend_init boldform_step_loaded', function ( e, formEl ) {
		initImageChoice( formEl ? $( formEl ) : $( document ) );
	} );

	// Re-sync the is-checked visual state from the inputs after a successful
	// submit resets the form. A native reset reverts each input's checked state
	// but leaves the is-checked class on the tile, so re-derive it.
	$( document ).on( 'boldform_form_reset', function ( e, formEl ) {
		var $scope = ( formEl && formEl.length ) ? $( formEl ) : $( document );
		$scope.find( '.bf-image-choice__item' ).each( function () {
			$( this ).toggleClass( 'is-checked', !! $( this ).find( 'input' ).prop( 'checked' ) );
		} );
	} );

}( jQuery ) );
