/* global boldformPaymentsCalc */
/**
 * BoldForm — Payment Calculation Engine
 *
 * Watches product, quantity, and custom_amount fields; updates the
 * bfp-order-summary table in real-time.
 *
 * boldformPaymentsCalc = {
 *   fields: [ { id, type, product_options, product_style, linked_product,
 *                qty_min, qty_max, qty_default,
 *                amount_min, amount_max, amount_default } ],
 *   currency:          'USD',
 *   currencySymbol:    '$',
 *   decimalSeparator:  '.',
 *   thousandSeparator: ','
 * }
 */
( function ( $ ) {
	'use strict';

	/**
	 * Resolves the calc config.
	 *
	 * wp_localize_script() is the primary source. Under a block (FSE) theme a
	 * render-time localize can fail to emit before this script runs, so the render
	 * also writes the same payload onto a data attribute; that is read only when
	 * the global is missing.
	 *
	 * @return {Object|null} Config object, or null when neither source is present.
	 */
	function resolveConfig() {
		if ( typeof boldformPaymentsCalc !== 'undefined' && boldformPaymentsCalc ) {
			return boldformPaymentsCalc;
		}

		var el = document.querySelector( '[data-boldform-payments-calc]' );
		if ( ! el ) {
			return null;
		}

		try {
			return JSON.parse( el.getAttribute( 'data-boldform-payments-calc' ) );
		} catch ( e ) {
			return null;
		}
	}

	var config = resolveConfig();
	if ( ! config ) {
		return;
	}

	var fields       = config.fields || [];
	var currSymbol   = config.currencySymbol || '$';
	var decimalSep   = config.decimalSeparator || '.';
	var thousandSep  = config.thousandSeparator || ',';

	// Index fields by id for quick lookup.
	var indexed = {};
	fields.forEach( function ( f ) {
		if ( f.id ) { indexed[ f.id ] = f; }
	} );

	/**
	 * Format a number as a currency string.
	 */
	function fmt( amount ) {
		var fixed  = amount.toFixed( 2 );
		var parts  = fixed.split( '.' );
		parts[ 0 ] = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, thousandSep );
		return currSymbol + parts[ 0 ] + decimalSep + parts[ 1 ];
	}

	/**
	 * Get the selected product price for a product field.
	 */
	function getProductPrice( fieldId, $form ) {
		var field = indexed[ fieldId ];
		if ( ! field || field.type !== 'product' ) { return 0; }

		var opts = field.product_options || [];
		if ( ! opts.length ) { return 0; }

		var selectedLabel = '';
		if ( field.product_style === 'select' ) {
			selectedLabel = $form.find( 'select[name="boldform_' + fieldId + '"]' ).val() || '';
		} else {
			selectedLabel = $form.find( 'input[name="boldform_' + fieldId + '"]:checked' ).val() || '';
		}

		for ( var i = 0; i < opts.length; i++ ) {
			if ( opts[ i ].label === selectedLabel ) {
				return parseFloat( opts[ i ].price ) || 0;
			}
		}
		// Default: first option.
		return parseFloat( opts[ 0 ].price ) || 0;
	}

	/**
	 * Get the current quantity for a quantity field.
	 */
	function getQuantity( fieldId, $form ) {
		var field = indexed[ fieldId ];
		if ( ! field || field.type !== 'quantity' ) { return 1; }

		var $input = $form.find( 'input[name="boldform_' + fieldId + '"]' );
		var qty    = parseInt( $input.val(), 10 );

		if ( isNaN( qty ) || qty < 1 ) {
			qty = parseInt( field.qty_default, 10 ) || 1;
		}

		var min = parseInt( field.qty_min, 10 );
		var max = parseInt( field.qty_max, 10 );
		if ( ! isNaN( min ) ) { qty = Math.max( min, qty ); }
		if ( ! isNaN( max ) && max > 0 ) { qty = Math.min( max, qty ); }

		return qty;
	}

	/**
	 * Get the current custom amount value.
	 * Returns 0 when the input is empty — min/max only applied after the user types.
	 */
	function getCustomAmount( fieldId, $form ) {
		var field = indexed[ fieldId ];
		if ( ! field || field.type !== 'custom_amount' ) { return 0; }

		var $input   = $form.find( 'input[name="boldform_' + fieldId + '"]' );
		var rawVal   = $.trim( $input.val() );

		// Empty input = not entered yet → treat as 0, do not clamp.
		if ( rawVal === '' ) { return 0; }

		var val = parseFloat( rawVal );
		if ( isNaN( val ) || val <= 0 ) { return 0; }

		var min = parseFloat( field.amount_min );
		var max = parseFloat( field.amount_max );
		if ( ! isNaN( min ) && min > 0 && val < min ) { val = min; }
		if ( ! isNaN( max ) && max > 0 && val > max ) { val = max; }

		return val;
	}

	/**
	 * Build a qty-by-product map: product field id → quantity field id.
	 */
	function buildQtyMap() {
		var map = {};
		fields.forEach( function ( f ) {
			if ( f.type === 'quantity' && f.linked_product ) {
				map[ f.linked_product ] = f.id;
			}
		} );
		return map;
	}

	/**
	 * Recalculate and update the order summary table for a form.
	 */
	function recalculate( $form ) {
		var qtyMap    = buildQtyMap();
		var grandTotal = 0;

		// ── Update product rows ───────────────────────────────────────────────
		fields.forEach( function ( field ) {
			if ( field.type !== 'product' ) { return; }

			var price = getProductPrice( field.id, $form );
			var qty   = 1;
			if ( qtyMap[ field.id ] ) {
				qty = getQuantity( qtyMap[ field.id ], $form );
			}
			var lineTotal = price * qty;
			grandTotal   += lineTotal;

			var $row = $form.find( '.bfp-order-row[data-item-id="' + field.id + '"]' );
			if ( ! $row.length ) { return; }

			// Update the label to reflect the selected option.
			var selectedLabel = '';
			if ( field.product_style === 'select' ) {
				selectedLabel = $form.find( 'select[name="boldform_' + field.id + '"] option:selected' ).text().split( ' — ' )[ 0 ] || '';
			} else {
				selectedLabel = $form.find( 'input[name="boldform_' + field.id + '"]:checked' ).val() || '';
			}
			var baseLabel = $row.attr( 'data-base-label' ) || '';
			$row.find( '.bfp-col-item' ).text( selectedLabel ? baseLabel + ' — ' + selectedLabel : baseLabel );
			$row.find( '.bfp-col-price' ).text( fmt( price ) );
			$row.find( '.bfp-col-qty' ).text( qty );
			$row.find( '.bfp-line-total' ).text( fmt( lineTotal ) );
		} );

		// ── Update custom_amount rows ─────────────────────────────────────────
		fields.forEach( function ( field ) {
			if ( field.type !== 'custom_amount' ) { return; }

			var amount = getCustomAmount( field.id, $form );
			grandTotal += amount;

			var $row = $form.find( '.bfp-order-row[data-item-id="' + field.id + '"]' );
			if ( ! $row.length ) { return; }

			if ( amount > 0 ) {
				$row.find( '.bfp-col-price' ).text( fmt( amount ) );
				$row.find( '.bfp-line-total' ).text( fmt( amount ) );
				$row.show();
			} else {
				$row.hide();
			}
		} );

		// ── Update grand total ────────────────────────────────────────────────
		$form.find( '.bfp-grand-total' ).text( fmt( grandTotal ) );

		// ── Broadcast for gateway handlers ────────────────────────────────────
		$form.trigger( 'boldform:total_updated', {
			total:   grandTotal,
			display: fmt( grandTotal ),
		} );
	}

	/**
	 * Initialise listeners on a single form element.
	 */
	function initForm( formEl ) {
		var $form = $( formEl );

		// Collect ids of interactive field types.
		var productIds      = [];
		var quantityIds     = [];
		var customAmountIds = [];

		fields.forEach( function ( f ) {
			if ( f.type === 'product' )       { productIds.push( f.id ); }
			if ( f.type === 'quantity' )       { quantityIds.push( f.id ); }
			if ( f.type === 'custom_amount' )  { customAmountIds.push( f.id ); }
		} );

		var hasSummary = $form.find( '.bfp-order-summary' ).length > 0;

		if ( ! productIds.length && ! quantityIds.length && ! customAmountIds.length && ! hasSummary ) {
			return;
		}

		// Build change/input selectors.
		var selectors = [];

		productIds.forEach( function ( id ) {
			selectors.push( 'input[name="boldform_' + id + '"]' );
			selectors.push( 'select[name="boldform_' + id + '"]' );
		} );
		quantityIds.forEach( function ( id ) {
			selectors.push( 'input[name="boldform_' + id + '"]' );
		} );
		customAmountIds.forEach( function ( id ) {
			selectors.push( 'input[name="boldform_' + id + '"]' );
		} );

		if ( selectors.length ) {
			$form.on( 'change input', selectors.join( ', ' ), function () {
				recalculate( $form );
			} );
		}

		// Initial calculation.
		recalculate( $form );
	}

	function init() {
		$( '.boldform-form' ).each( function () {
			initForm( this );
		} );
	}

	$( init );

	$( document ).on( 'boldform:form_rendered', function ( e, $form ) {
		if ( $form && $form.length ) {
			initForm( $form[ 0 ] );
		}
	} );

	// Re-sync the order summary / totals after a successful submit resets the
	// form. A native reset reverts the product/quantity/custom-amount inputs but
	// fires no change event, so the summary would otherwise stay stale.
	$( document ).on( 'boldform_form_reset', function ( e, $form ) {
		if ( $form && $form.length ) {
			recalculate( $form );
		}
	} );

} )( jQuery );
