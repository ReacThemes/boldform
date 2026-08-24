/**
 * Multi-page form step navigation.
 *
 * @package BoldFormExt
 */

jQuery( function ( $ ) {
	'use strict';

	$( '.boldform-ext-steps' ).each( function () {
		var $wrapper     = $( this );
		var $pages       = $wrapper.find( '.boldform-ext-steps__page' );
		var $prev        = $wrapper.find( '[data-step-prev]' );
		var $next        = $wrapper.find( '[data-step-next]' );
		var $bar         = $wrapper.find( '.boldform-ext-steps__progress-bar' );
		var $counter     = $wrapper.find( '[data-current-step]' );
		var $title       = $wrapper.find( '[data-step-title]' );
		var $dots        = $wrapper.find( '[data-step-dot]' );
		var $connectors  = $wrapper.find( '[data-connector]' );
		var $headings    = $wrapper.find( '[data-step-heading]' );
		var $form        = $wrapper.closest( 'form' );
		var total        = $pages.length;
		var current      = 0;

		// Find submit button/actions — could be inside last page or outside wrapper.
		var $submitOutside = $form.find( '.boldform-form__actions' ).filter( function () {
			return ! $( this ).closest( '.boldform-ext-steps__page' ).length;
		} );
		var $submitInside  = $pages.last().find( '.boldform-form__actions' );
		var $submitBtn     = $submitOutside.length ? $submitOutside : $submitInside;

		function updateUI() {
			// Show only active page.
			$pages.removeClass( 'is-active' ).eq( current ).addClass( 'is-active' );

			// Step dots.
			$dots.each( function () {
				var step = parseInt( $( this ).data( 'step-dot' ), 10 ) - 1;
				$( this ).toggleClass( 'is-active', step === current ).toggleClass( 'is-complete', step < current );
			} );

			// Connectors.
			$connectors.each( function () {
				var idx = parseInt( $( this ).data( 'connector' ), 10 ) - 1;
				$( this ).toggleClass( 'is-filled', idx < current );
			} );

			// Step headings.
			$headings.each( function () {
				var step = parseInt( $( this ).data( 'step-heading' ), 10 ) - 1;
				$( this ).toggleClass( 'is-active', step === current ).toggleClass( 'is-complete', step < current );
			} );

			// Nav buttons.
			$prev.toggle( current > 0 );
			$next.toggle( current < total - 1 );

			// Progress bar.
			var pct = Math.round( ( ( current + 1 ) / total ) * 100 );
			$bar.css( 'width', pct + '%' );

			// Counter text.
			$counter.text( current + 1 );

			// Step title.
			var label = $pages.eq( current ).data( 'step-label' ) || '';
			if ( $title.length ) {
				$title.text( label ).toggle( label.length > 0 );
			}

			// Submit button: only on last page.
			var isLast = ( current === total - 1 );
			$submitBtn.toggle( isLast );

			// On last step: move submit into the nav bar for side-by-side layout.
			var $nav = $wrapper.find( '.boldform-ext-steps__nav' );
			if ( isLast && $submitBtn.length ) {
				if ( ! $submitBtn.closest( '.boldform-ext-steps__nav' ).length ) {
					$submitBtn.addClass( 'boldform-ext-steps__submit-moved' );
					$nav.append( $submitBtn );
				}
			} else if ( $submitBtn.hasClass( 'boldform-ext-steps__submit-moved' ) ) {
				$submitBtn.removeClass( 'boldform-ext-steps__submit-moved' );
				$wrapper.after( $submitBtn );
			}
		}

		function validateCurrentPage() {
			var $page = $pages.eq( current );
			var valid = true;

			$page.find( '.boldform-form__field-error' ).remove();
			$page.find( '.is-invalid' ).removeClass( 'is-invalid' );

			$page.find( '.boldform-form__field' ).each( function () {
				var $fieldWrap = $( this );
				var $input     = $fieldWrap.find( 'input[required], textarea[required], select[required]' ).first();

				if ( ! $input.length ) { return; }

				// Skip inputs that are inside hidden conditional fields.
				if ( $input.prop( 'disabled' ) ) { return; }

				var type    = $input.attr( 'type' ) || '';
				var isEmpty = false;

				if ( 'checkbox' === type || 'radio' === type ) {
					isEmpty = ! $form.find( 'input[name="' + $input.attr( 'name' ) + '"]:checked' ).length;
				} else if ( 'hidden' === type ) {
					// Skip hidden inputs (e.g. star rating).
					return;
				} else {
					isEmpty = ! $.trim( ( $input.val() || '' ).toString() );
				}

				if ( isEmpty ) {
					$fieldWrap.addClass( 'is-invalid' );
					// The field's own custom message when it has one, otherwise the
					// localised default. The English literal is only a fallback for a
					// missing config; it is not the string a visitor normally sees.
					var errorMsg = $fieldWrap.data( 'error' )
						|| ( window.boldformExtMultiPage || {} ).requiredText
						|| 'This field is required.';
					$fieldWrap.append(
						'<div class="boldform-form__field-error">' +
						$( '<span />' ).text( errorMsg ).html() +
						'</div>'
					);
					valid = false;
				}
			} );

			return valid;
		}

		// Next button.
		$next.on( 'click', function ( e ) {
			e.preventDefault();
			if ( ! validateCurrentPage() ) {
				$wrapper.find( '.boldform-form__message' )
					.addClass( 'is-visible is-error' )
					.text( ( window.boldformExtMultiPage || {} ).errorText || 'Please fix the errors above before continuing.' );
				return;
			}
			$wrapper.find( '.boldform-form__message' ).removeClass( 'is-visible is-success is-error' ).text( '' );
			current++;
			updateUI();
			$( 'html, body' ).animate( { scrollTop: $wrapper.offset().top - 60 }, 200 );
		} );

		// Previous button.
		$prev.on( 'click', function ( e ) {
			e.preventDefault();
			current = Math.max( 0, current - 1 );
			updateUI();
			$( 'html, body' ).animate( { scrollTop: $wrapper.offset().top - 60 }, 200 );
		} );

		// Intercept submit on non-last pages.
		$form.on( 'submit', function ( event ) {
			if ( current < total - 1 ) {
				event.preventDefault();
				event.stopImmediatePropagation();
				$next.trigger( 'click' );
				return false;
			}
		} );

		// Return to the first step after a successful AJAX submit. Core fires
		// `boldform_form_reset` (with the reset form) once the entry is saved and
		// the fields have been cleared; without this the emptied multi-step form
		// would stay on its last step. Guard on the form element so each steps
		// instance only responds to its own form's reset.
		$( document ).on( 'boldform_form_reset', function ( e, $resetForm ) {
			if ( $resetForm && $resetForm.length && $resetForm[0] === $form[0] ) {
				current = 0;
				updateUI();
			}
		} );

		// Init.
		updateUI();
	} );
} );
