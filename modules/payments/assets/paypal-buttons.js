/* global paypal, jQuery, BoldFormPayments */
/**
 * BoldForm PayPal Smart Buttons adapter.
 *
 * Registers with the central payment controller. ownsSubmit is true: PayPal's
 * own button is the pay action, so when PayPal is selected the controller hides
 * the form's submit button and refuses ordinary submits, steering the customer
 * to the button instead.
 *
 * Buttons are rendered on activate() and closed on deactivate(), so switching
 * away and back cannot leave a second instance behind.
 */
( function ( $ ) {
	'use strict';

	if ( typeof BoldFormPayments === 'undefined' ) {
		return;
	}

	BoldFormPayments.register( 'paypal', function ( ctx ) {
		var buttons     = null;
		var rendered    = false;
		/**
		 * The container to render the buttons into, found by class inside this
		 * gateway's own pane rather than by id — so a form placed on the page more
		 * than once cannot have two instances rendering into the same node.
		 *
		 * @return {jQuery} Button container.
		 */
		function container() {
			return ctx.$pane.find( '.bfp-paypal-buttons' ).first();
		}

		/**
		 * Marks the request so the server starts the classic off-site approval
		 * redirect rather than expecting an in-page approval that cannot happen.
		 *
		 * @return {void}
		 */
		function writeRedirectFlag() {
			if ( ! ctx.$form.find( 'input[name="boldform_payment_redirect_flow"]' ).length ) {
				$( '<input>', {
					type: 'hidden',
					name: 'boldform_payment_redirect_flow',
					value: '1',
				} ).appendTo( ctx.$form );
			}
		}

		/**
		 * @return {void}
		 */
		function clearRedirectFlag() {
			ctx.$form.find( 'input[name="boldform_payment_redirect_flow"]' ).remove();
		}

		return {
			id: 'paypal',
			ownsSubmit: true,

			/**
			 * Renders the buttons. The rendered guard means re-selecting PayPal
			 * re-uses the existing instance instead of stacking a second one.
			 *
			 * @return {void}
			 */
			activate: function () {
				ctx.$pane.find( '[data-bfp-paypal-fallback]' ).show();

				if ( typeof paypal === 'undefined' ) {
					// SDK blocked — ad blocker, CSP, or a dead network. Hand the submit
					// button back and mark the request so the server starts the classic
					// off-site approval redirect instead.
					//
					// This used to just return: the controller had already hidden the
					// submit button on the strength of ownsSubmit, so the customer was
					// left with no button, no PayPal button, and a notice telling them
					// to use a button that did not exist.
					ctx.releaseSubmit();
					writeRedirectFlag();
					return;
				}

				if ( rendered ) {
					return;
				}

				rendered = true;

				buttons = paypal.Buttons( {
					// Keep the button disabled while the form is incomplete so a click
					// opens no popup at all — PayPal's documented pattern, and what
					// stops the "popup blinks open then closes" behaviour.
					onInit: function ( data, actions ) {
						function refresh() {
							if ( ctx.validate( false ) ) {
								actions.enable();
							} else {
								actions.disable();
							}
						}

						ctx.$form.on( 'input.bfpPaypal change.bfpPaypal', refresh );
						refresh();
					},

					// Fires even while disabled, so it is where the errors get shown.
					onClick: function ( data, actions ) {
						ctx.clearError();

						if ( ! ctx.validate( true ) ) {
							ctx.showError( ctx.config.invalidText );
							return actions.reject();
						}

						return actions.resolve();
					},

					// The popup is open and showing its spinner. Create the order from
					// the current field values so PayPal can quote a total; the server
					// prices it, never the browser.
					//
					// Creating an order takes no money — it only reserves an amount for
					// the buyer to approve. Nothing here is chargeable, which is why it
					// is safe to do before the submission exists.
					createOrder: function () {
						return $.ajax( {
							url: ctx.config.ajaxUrl,
							method: 'POST',
							data: {
								action: ctx.config.createAction,
								form_id: ctx.formId,
								nonce: ctx.config.nonce,
								field_values: ctx.collectFields(),
							},
						} ).then( function ( response ) {
							if ( ! response || ! response.success || ! response.data || ! response.data.orderId ) {
								var msg = ( response && response.data && response.data.message ) || ctx.config.errorText;
								ctx.showError( msg );
								return $.Deferred().reject( msg ).promise();
							}

							return response.data.orderId;
						} );
					},

					// Approved, not captured. PayPal is now holding an order the buyer
					// has said yes to, and no money has moved — capture is a separate
					// call the server makes during the submission.
					//
					// So the approval simply rides along with an ordinary submit. If the
					// submission is then rejected, or the customer closes the tab, the
					// order is never captured and expires unclaimed. That is what lets
					// this be a plain form post instead of a two-phase handshake.
					onApprove: function ( data ) {
						ctx.submitForm( {
							field: ctx.config.tokenField,
							value: data.orderID,
						} );
					},

					// Closing the popup is a normal choice, not a failure.
					onCancel: function () {
						ctx.clearError();
					},

					onError: function () {
						ctx.showError( ctx.config.errorText );
					},
				} );

				buttons.render( container()[ 0 ] ).then( function () {
					// Buttons are up, so the redirect fallback notice is no longer true.
					ctx.$pane.find( '[data-bfp-paypal-fallback]' ).hide();
					clearRedirectFlag();
				} ).catch( function () {
					// Render failed asynchronously, after the button was already taken
					// away. Give it back — same reasoning as the blocked-SDK branch.
					rendered = false;
					ctx.releaseSubmit();
					writeRedirectFlag();
				} );
			},

			/**
			 * Closes the button instance and drops its listeners.
			 *
			 * Without close(), switching to Stripe and back would render a second set
			 * of buttons into the same container, and the old instance's validation
			 * handler would keep running against a form it no longer controls.
			 *
			 * @return {void}
			 */
			deactivate: function () {
				ctx.$form.off( 'input.bfpPaypal change.bfpPaypal' );

				if ( buttons && 'function' === typeof buttons.close ) {
					try {
						buttons.close();
					} catch ( e ) {
						// Already torn down.
					}
				}

				buttons  = null;
				rendered = false;
				container().empty();
			},

			// No tokenize(): ownsSubmit is true, so the buyer's approval comes from
			// the PayPal button (see onApprove) rather than from the form's submit.
			// The controller checks for the method and steers accordingly.
		};
	} );

} )( jQuery );
