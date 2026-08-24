/* global Stripe, jQuery, BoldFormPayments */
/**
 * BoldForm Stripe adapter.
 *
 * Collects the card and turns it into a PaymentMethod ID. That is all it does —
 * it never charges. The server creates and confirms the PaymentIntent during the
 * submission, from an amount it calculates itself, once the entry exists.
 *
 * That split is what makes the flow safe in both directions: a customer who
 * abandons the page cannot have been charged, and a charge that goes through
 * always has a validated entry behind it. It is also why nothing here has to
 * coordinate with the submission — the token is just another field in the POST.
 *
 * The Payment Element mounts in Stripe's deferred mode (mode/amount/currency, no
 * client secret), so a page view creates no PaymentIntent at all. The amount is
 * passed only so Stripe can decide which methods to offer and what the Apple Pay
 * and Google Pay sheets display; it is kept in step with the order total but is
 * never what gets charged.
 */
( function ( $ ) {
	'use strict';

	if ( typeof BoldFormPayments === 'undefined' ) {
		return;
	}

	BoldFormPayments.register( 'stripe', function ( ctx ) {
		var stripe    = null;
		var elements  = null;
		var paymentEl = null;
		var mounted   = false;

		/**
		 * The element to mount into, found by class inside this gateway's own pane.
		 *
		 * Deliberately not looked up by id. The same form can be placed on a page
		 * twice, and while the ids are now unique per placement, resolving within
		 * the pane means this adapter cannot reach another placement's element even
		 * if that ever stopped being true.
		 *
		 * @return {Element|null} Mount node.
		 */
		function mountNode() {
			return ctx.$pane.find( '.bfp-stripe-elements' )[ 0 ] || null;
		}

		/**
		 * The order total in the smallest currency unit.
		 *
		 * Stripe's deferred mode requires a positive amount at mount time, and its
		 * documented minimum is 0.50 USD or the equivalent. A form whose total is
		 * still zero (a pay-what-you-want donation before anything is typed) would
		 * otherwise fail to mount, so the floor stands in until the customer enters
		 * something. Nothing is charged from this figure.
		 *
		 * @param {number} major Amount in major units.
		 * @return {number} Amount in minor units, at or above Stripe's minimum.
		 */
		function minorUnits( major ) {
			var zeroDecimal = [ 'bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga', 'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf' ];
			var currency    = String( ctx.config.currency || 'usd' ).toLowerCase();
			var isZeroDec   = zeroDecimal.indexOf( currency ) !== -1;
			var value       = Math.round( ( parseFloat( major ) || 0 ) * ( isZeroDec ? 1 : 100 ) );
			var floor       = isZeroDec ? 1 : 50;

			return value > floor ? value : floor;
		}

		/**
		 * Shows a fatal init message in place of the card box, rather than leaving
		 * an empty rectangle with no explanation.
		 *
		 * @param {string} message Message to show.
		 * @return {void}
		 */
		function initError( message ) {
			ctx.$pane.find( '.bfp-stripe-elements' ).hide();
			ctx.showError( message );
		}

		/**
		 * Keeps the mounted element's amount in step with the order total, so the
		 * wallet sheets quote the right figure and Stripe offers methods that are
		 * actually eligible for it.
		 *
		 * @return {void}
		 */
		function watchTotal() {
			ctx.$form.off( 'boldform:total_updated.bfpStripe' ).on( 'boldform:total_updated.bfpStripe', function ( e, data ) {
				if ( ! elements || ! data ) {
					return;
				}

				try {
					elements.update( { amount: minorUnits( data.total ) } );
				} catch ( err ) {
					// A rejected update only means the wallet sheet shows a stale
					// figure. The charge is priced server-side, so it is never wrong
					// because of this — not worth failing the checkout over.
				}
			} );
		}

		return {
			id: 'stripe',
			ownsSubmit: false,

			/**
			 * Mounts the Payment Element. Called every time Stripe becomes the
			 * selected method; the mounted guard makes a repeat selection a no-op
			 * rather than a second element.
			 *
			 * @return {void}
			 */
			activate: function () {
				if ( mounted ) {
					return;
				}

				if ( typeof Stripe === 'undefined' ) {
					// Stripe.js blocked — almost always an ad blocker or CSP, not a
					// plugin fault. Say something the visitor can act on.
					initError( ctx.config.blockedText || ctx.config.errorText );
					return;
				}

				mounted = true;
				stripe  = stripe || Stripe( ctx.config.publishableKey );

				try {
					elements = stripe.elements( {
						mode: 'payment',
						amount: minorUnits( ctx.config.amount ),
						currency: String( ctx.config.currency || 'usd' ).toLowerCase(),
						// Required to call stripe.createPaymentMethod() against this
						// group, which is how the card becomes a token without a
						// PaymentIntent existing.
						paymentMethodCreation: 'manual',
					} );

					var node = mountNode();

					if ( ! node ) {
						mounted = false;
						initError( ctx.config.errorText );
						return;
					}

					paymentEl = elements.create( 'payment', { layout: { type: 'tabs', defaultCollapsed: false } } );
					paymentEl.mount( node );
				} catch ( e ) {
					mounted = false;
					initError( ctx.config.errorText );
					return;
				}

				watchTotal();
			},

			/**
			 * Tears the element down completely.
			 *
			 * Unmounting matters: an element left mounted keeps listening for input
			 * and would still be holding card data while another gateway is the one
			 * taking the payment.
			 *
			 * @return {void}
			 */
			deactivate: function () {
				ctx.$form.off( 'boldform:total_updated.bfpStripe' );

				if ( paymentEl ) {
					try {
						paymentEl.unmount();
					} catch ( e ) {
						// Already gone; nothing to undo.
					}
				}

				paymentEl = null;
				elements  = null;
				mounted   = false;
			},

			/**
			 * Turns the entered card into a PaymentMethod ID for the form to post.
			 *
			 * No money moves here, which is the whole reason the flow can be this
			 * simple: if the submission is then rejected, or the customer closes the
			 * tab, the token is simply never used and expires on Stripe's side.
			 *
			 * @return {jQuery.Deferred} Resolves with { field, value }.
			 */
			tokenize: function () {
				var deferred = $.Deferred();

				if ( ! paymentEl || ! elements ) {
					return deferred.reject( { message: ctx.config.errorText } ).promise();
				}

				// Required before createPaymentMethod in deferred mode: it validates
				// the element's own fields and collects any wallet details.
				elements.submit().then( function ( result ) {
					if ( result.error ) {
						deferred.reject( { message: result.error.message || ctx.config.errorText } );
						return null;
					}

					return stripe.createPaymentMethod( { elements: elements } );
				} ).then( function ( result ) {
					if ( ! result ) {
						return;
					}

					if ( result.error ) {
						deferred.reject( { message: result.error.message || ctx.config.errorText } );
						return;
					}

					deferred.resolve( {
						field: ctx.config.tokenField,
						value: result.paymentMethod.id,
					} );
				} ).catch( function () {
					deferred.reject( { message: ctx.config.errorText } );
				} );

				return deferred.promise();
			},

			/**
			 * Runs a 3-D Secure challenge the bank asked for.
			 *
			 * Only reached when the server's charge came back `requires_action`. The
			 * money still has not moved: the customer authenticates, and the server
			 * re-reads the intent from Stripe before marking anything paid.
			 *
			 * @param {Object} action Server payload carrying the client secret.
			 * @return {jQuery.Deferred} Resolves with { field, value }.
			 */
			handleAction: function ( action ) {
				var deferred = $.Deferred();

				if ( ! stripe || ! action || ! action.clientSecret ) {
					return deferred.reject( { message: ctx.config.errorText } ).promise();
				}

				stripe.handleNextAction( { clientSecret: action.clientSecret } ).then( function ( result ) {
					if ( result.error ) {
						deferred.reject( { message: result.error.message || ctx.config.errorText } );
						return;
					}

					var intent = result.paymentIntent;

					if ( intent && 'succeeded' === intent.status ) {
						deferred.resolve( {
							field: 'boldform_stripe_intent_id',
							value: intent.id,
						} );
					} else {
						deferred.reject( { message: ctx.config.errorText } );
					}
				} ).catch( function () {
					deferred.reject( { message: ctx.config.errorText } );
				} );

				return deferred.promise();
			},
		};
	} );

} )( jQuery );
