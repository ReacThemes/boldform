/* global jQuery */
/**
 * BoldForm central payment controller.
 *
 * Owns the payment flow for every payment form on the page: which gateways are
 * offered, which one the customer picked, and getting that gateway's proof of
 * payment onto the form before it posts. Gateways are adapters registered into
 * BoldFormPayments.register() and never touch the form's submit event themselves.
 *
 * The shape of the flow is deliberately boring: a gateway turns card details or a
 * buyer approval into a token, the token goes into a hidden field, and the form
 * submits normally. Nothing here moves money — the server does that, during the
 * submission, once the entry has been validated and saved. So there is no state
 * to keep in step between "paid" and "submitted", because they are one request.
 *
 * The one exception is 3-D Secure, where the bank interrupts to ask the
 * cardholder a question. That is handled out of band, after the entry exists —
 * see onActionRequired().
 *
 * Config, emitted inline by PHP, keyed by form ID so two payment forms on one
 * page never share state:
 *
 *   window.boldformPayments[ formId ] = {
 *       formId, order: [ 'stripe', 'paypal' ], selected: 'stripe',
 *       gateways: { stripe: {...}, paypal: {...} }
 *   }
 *
 * Adapter contract:
 *   id            — gateway ID, matching the server-side registry.
 *   ownsSubmit    — true when the gateway supplies its own pay control (PayPal's
 *                   button) rather than using the form's submit button.
 *   activate()    — becoming the selected method: mount UI, do lazy setup.
 *   deactivate()  — no longer selected: tear down completely.
 *   tokenize()    — ownsSubmit === false only. Resolves { field, value } to post.
 *                   Must not move money.
 *   handleAction()— optional. Resolves { field, value } after completing a
 *                   gateway-side challenge the server asked for.
 */
( function ( $ ) {
	'use strict';

	var controllers = [];

	/**
	 * Hands each controller a namespace of its own for the handlers it binds to
	 * document.
	 *
	 * These used to be keyed on the form ID, which is not unique: the same form can
	 * be placed on a page twice. The second controller's .off() then tore down the
	 * FIRST one's listener, and that form's payment silently never started.
	 *
	 * @type {number}
	 */
	var instanceCount = 0;

	/**
	 * Registry of gateway adapter factories, filled by the gateway scripts. They
	 * load after this file (it is their declared dependency), so the object must
	 * exist before they run.
	 *
	 * @type {Object}
	 */
	var adapterFactories = {};

	/**
	 * Resolves one form's gateway config.
	 *
	 * `window.boldformPayments` is the primary source. The render also writes the
	 * same payload onto a data attribute beside the checkout block, which is read
	 * only when the global has no entry for this form — a block (FSE) theme can
	 * render the form after the footer script has already been emitted.
	 *
	 * @param {string} formId Form ID as a string.
	 * @return {Object|undefined} Config object, or undefined when neither source has one.
	 */
	function resolveFormConfig( formId ) {
		var fromGlobal = ( window.boldformPayments || {} )[ formId ];
		if ( fromGlobal ) {
			return fromGlobal;
		}

		var el = document.querySelector(
			'[data-boldform-payments-form="' + formId + '"][data-boldform-payments]'
		);
		if ( ! el ) {
			return undefined;
		}

		try {
			return JSON.parse( el.getAttribute( 'data-boldform-payments' ) );
		} catch ( e ) {
			return undefined;
		}
	}

	/**
	 * Controls one payment form.
	 *
	 * @param {jQuery} $checkout Checkout wrapper element.
	 * @constructor
	 */
	function PaymentController( $checkout ) {
		this.$checkout = $checkout;
		this.formId    = String( $checkout.data( 'form-id' ) );
		this.config    = resolveFormConfig( this.formId );
		this.$form     = $checkout.closest( 'form' );
		this.$error    = $checkout.find( '[data-bfp-payment-error]' ).first();
		this.adapters  = {};
		this.selected  = null;
		this.busy      = false;

		// One-shot: set the moment a token has been written to the form, cleared by
		// the submit that consumes it. Every submit attempt therefore collects a
		// fresh token rather than re-posting one a previous attempt already used.
		this.tokenReady = false;

		// The gateway that has actually taken over the form's submit button, as
		// opposed to one that merely declares it wants to. Only set once the
		// gateway's control is really on screen — see releaseSubmit().
		this.submitOwnedBy = null;

		// Unique to this controller, for the handlers it binds to document.
		this.ns = '.bfpController' + ( ++instanceCount );
	}

	PaymentController.prototype = {

		/**
		 * Wires the form up. Returns false when there is nothing to control, so a
		 * form whose gateways all failed to load is simply left alone rather than
		 * half-initialised.
		 *
		 * @return {boolean} Whether the controller took ownership.
		 */
		start: function () {
			if ( ! this.config || ! this.$form.length ) {
				return false;
			}

			var order = ( this.config.order || [] ).filter( function ( id ) {
				return !! adapterFactories[ id ];
			} );

			if ( ! order.length ) {
				// Every offered gateway's script failed to load. Leave the form's own
				// submit alone: for a redirect gateway that still works (the server
				// falls back to the hosted flow), and blocking it would strand the
				// customer with no way to pay at all.
				return false;
			}

			this.order = order;
			this.bindSubmit();
			this.bindSelector();
			this.bindReset();
			this.select( this.initialSelection(), true );

			return true;
		},

		/**
		 * The gateway to start on: whichever radio is checked, else the first
		 * available in server-defined order.
		 *
		 * @return {string} Gateway ID.
		 */
		initialSelection: function () {
			var checked = this.$checkout.find( '[data-bfp-gateway-radio]:checked' ).first();

			if ( checked.length ) {
				var id = String( checked.attr( 'data-bfp-gateway-radio' ) );
				if ( this.order.indexOf( id ) !== -1 ) {
					return id;
				}
			}

			return this.order[ 0 ];
		},

		/**
		 * One delegated change handler for the whole selector, so adding gateways
		 * never adds handlers.
		 *
		 * @return {void}
		 */
		bindSelector: function () {
			var self = this;

			this.$checkout.on( 'change' + this.ns, '[data-bfp-gateway-radio]', function () {
				self.select( String( $( this ).attr( 'data-bfp-gateway-radio' ) ), false );
			} );
		},

		/**
		 * Re-arms the gateway after a completed submission.
		 *
		 * Core fires boldform_form_reset once it has shown the confirmation and
		 * reset the fields. Without this the card element would still be holding
		 * the details of a payment that already went through, so a second purchase
		 * on the same page — a donation form, a "buy another" — would fail against
		 * spent state. Tearing down and re-mounting gives the next payment the same
		 * clean start the first one had.
		 *
		 * @return {void}
		 */
		bindReset: function () {
			var self = this;

			$( document ).off( 'boldform_form_reset' + this.ns );
			$( document ).on( 'boldform_form_reset' + this.ns, function ( e, $form ) {
				if ( ! $form || $form[ 0 ] !== self.$form[ 0 ] ) {
					return;
				}

				self.clearTokens();
				self.clearRetryHandle();
				self.tokenReady = false;

				var adapter = self.adapters[ self.selected ];

				if ( ! adapter ) {
					return;
				}

				try {
					adapter.deactivate();
					adapter.activate();
				} catch ( err ) {
					self.showError( self.text( self.selected, 'errorText' ) );
				}
			} );
		},

		/**
		 * Makes a gateway the active one, tearing the previous one down first.
		 *
		 * Deactivating before activating is what stops two gateways ever being live
		 * at once — a second PayPal button instance, or a Stripe element still
		 * listening while PayPal owns the submit.
		 *
		 * @param {string}  id      Gateway ID.
		 * @param {boolean} initial Whether this is the first selection.
		 * @return {void}
		 */
		select: function ( id, initial ) {
			if ( ! initial && this.selected === id ) {
				return;
			}

			if ( this.selected && this.adapters[ this.selected ] ) {
				try {
					this.adapters[ this.selected ].deactivate();
				} catch ( e ) {
					// A gateway that throws while tearing down must not strand the
					// customer on a dead selector — carry on and activate the new one.
				}
			}

			// A token belongs to the gateway that produced it. Switching methods
			// must not leave the previous one's proof of payment on the form.
			this.clearTokens();
			this.tokenReady = false;

			this.selected = id;
			this.clearError();
			this.syncPanes();
			this.writeSelectionField();

			// Ownership of the submit button is re-earned on every selection, and
			// starts from "nobody owns it". The button is only ever taken away by a
			// gateway that has actually put its own control on screen.
			this.submitOwnedBy = null;
			this.releasedOnActivate = false;
			this.$submitButton().show();

			var adapter = this.getAdapter( id );

			if ( ! adapter ) {
				// The gateway's script never loaded. This used to return early while
				// the button was still hidden from the previous gateway's turn,
				// leaving the form unsubmittable with nothing said about it.
				this.showError( this.text( id, 'errorText' ) );
				return;
			}

			// activate() runs BEFORE ownership is claimed. A gateway whose SDK is
			// blocked cannot render its control, and must not take the submit button
			// away with nothing to replace it — that left the customer with no
			// button and no PayPal button either.
			try {
				adapter.activate();
			} catch ( e ) {
				this.showError( this.text( id, 'errorText' ) );
				return;
			}

			if ( adapter.ownsSubmit && ! this.releasedOnActivate ) {
				this.submitOwnedBy = id;
				this.$submitButton().hide();
			}
		},

		/**
		 * Hands the form's submit button back.
		 *
		 * Called by a gateway that declares ownsSubmit but could not render its own
		 * control — a blocked SDK, or a render that failed asynchronously after the
		 * button was already taken. The form stays submittable, which for a redirect
		 * gateway means the server's classic hosted flow still works.
		 *
		 * @return {void}
		 */
		releaseSubmit: function () {
			this.releasedOnActivate = true;
			this.submitOwnedBy      = null;
			this.$submitButton().show();
		},

		/**
		 * Builds an adapter on first use, so a gateway the customer never selects
		 * costs nothing — no SDK work and no network calls.
		 *
		 * @param {string} id Gateway ID.
		 * @return {Object|null} Adapter, or null when it cannot be built.
		 */
		getAdapter: function ( id ) {
			if ( this.adapters[ id ] ) {
				return this.adapters[ id ];
			}

			var factory = adapterFactories[ id ];
			var config  = ( this.config.gateways || {} )[ id ];

			if ( ! factory || ! config ) {
				return null;
			}

			var adapter;

			try {
				adapter = factory( this.context( id, config ) );
			} catch ( e ) {
				return null;
			}

			this.adapters[ id ] = adapter;

			return adapter;
		},

		/**
		 * The handle an adapter gets: its own config and pane, plus the few
		 * controller services it needs. Everything an adapter touches goes through
		 * here, which is what keeps one form's gateways out of another's DOM.
		 *
		 * @param {string} id     Gateway ID.
		 * @param {Object} config Gateway config.
		 * @return {Object} Adapter context.
		 */
		context: function ( id, config ) {
			var self = this;

			return {
				id: id,
				formId: this.formId,
				config: config,
				$form: this.$form,
				$pane: this.$checkout.find( '[data-bfp-gateway-pane="' + id + '"]' ).first(),
				$submit: this.$submitButton(),
				showError: function ( msg ) {
					self.showError( msg );
				},
				clearError: function () {
					self.clearError();
				},
				/**
				 * Current field values, for the server to price the order from. The
				 * browser never computes an amount — it only reports what was entered,
				 * and the server calculator remains authoritative.
				 *
				 * @return {Object} name → value.
				 */
				collectFields: function () {
					return self.collectFields();
				},
				/**
				 * Submits the form carrying this gateway's proof of payment.
				 *
				 * For a gateway whose own control is the pay action (PayPal's button):
				 * the buyer has approved, and the approval now rides along with an
				 * ordinary submission for the server to capture against.
				 *
				 * @param {Object} token { field, value } to post.
				 * @return {void}
				 */
				submitForm: function ( token ) {
					self.submitWithToken( token );
				},
				/**
				 * Hands the submit button back when this gateway cannot render its
				 * own pay control.
				 *
				 * @return {void}
				 */
				releaseSubmit: function () {
					self.releaseSubmit();
				},
				/**
				 * Whether the form passes client-side validation.
				 *
				 * @param {boolean} showErrors Whether to mark the offending fields.
				 * @return {boolean} Valid or not.
				 */
				validate: function ( showErrors ) {
					return self.validate( showErrors );
				},
			};
		},

		/**
		 * Client-side validity check.
		 *
		 * The server is authoritative — it validates before the entry is saved and
		 * before any payment is possible. This exists so a gateway whose pay control
		 * opens a popup or a modal (PayPal) can refuse to open it for a form that is
		 * obviously incomplete, rather than showing the customer a checkout and then
		 * failing behind it.
		 *
		 * It is deliberately allowed to be less strict than Core's own validator:
		 * nothing waits on the answer. If this says yes and Core then says no, the
		 * submission is rejected in the ordinary way and the unused token is
		 * discarded — an annoyance, not a stuck checkout.
		 *
		 * @param {boolean} showErrors Whether to mark the offending fields.
		 * @return {boolean} Whether the form is valid.
		 */
		validate: function ( showErrors ) {
			var self  = this;
			var valid = true;

			if ( showErrors ) {
				this.$form.find( '.is-invalid' ).removeClass( 'is-invalid' );
				this.$form.find( '.boldform-form__field-error' ).remove();
			}

			this.$form.find( 'input[required], textarea[required], select[required]' ).each( function () {
				var $control = $( this );

				if ( $control.prop( 'disabled' ) || $control.is( ':hidden' ) ) {
					return;
				}

				var isCheckable = 'radio' === $control.attr( 'type' ) || 'checkbox' === $control.attr( 'type' );
				var filled      = isCheckable
					? self.$form.find( '[name="' + $control.attr( 'name' ) + '"]:checked' ).length > 0
					: '' !== $.trim( String( $control.val() || '' ) );

				if ( ! filled ) {
					valid = false;

					if ( showErrors ) {
						var $wrapper = self.wrapperOf( $control );
						self.markInvalid( $wrapper, $wrapper.data( 'error' ) || self.text( self.selected, 'requiredText' ) );
					}
				}
			} );

			// A required dropdown carries its requirement on the custom widget as
			// aria-required, not on the native select, so the loop above cannot see
			// it. Same rule Core applies.
			this.$form.find( '.boldform-form__field' ).each( function () {
				var $wrapper = $( this );

				if ( ! $wrapper.find( '[aria-required="true"]' ).length ) {
					return;
				}

				var $select = $wrapper.find( 'select[data-boldform-select]' ).first();

				if ( $select.length && '' === $.trim( String( $select.val() || '' ) ) ) {
					valid = false;

					if ( showErrors ) {
						self.markInvalid( $wrapper, $wrapper.data( 'error' ) || self.text( self.selected, 'requiredText' ) );
					}
				}
			} );

			this.$form.find( 'input[type="email"]' ).each( function () {
				var $control = $( this );
				var value    = $.trim( String( $control.val() || '' ) );

				if ( '' !== value && ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( value ) ) {
					valid = false;

					if ( showErrors ) {
						self.markInvalid( self.wrapperOf( $control ), self.text( self.selected, 'emailText' ) );
					}
				}
			} );

			// Everything declared in HTML that the loop above does not cover.
			if ( valid && this.$form[ 0 ] && 'function' === typeof this.$form[ 0 ].checkValidity ) {
				valid = this.$form[ 0 ].checkValidity();

				if ( ! valid && showErrors && 'function' === typeof this.$form[ 0 ].reportValidity ) {
					this.$form[ 0 ].reportValidity();
				}
			}

			return valid;
		},

		/**
		 * The wrapper a control belongs to.
		 *
		 * @param {jQuery} $control Form control.
		 * @return {jQuery} Wrapper.
		 */
		wrapperOf: function ( $control ) {
			var $wrapper = $control.closest( '.boldform-form__field' );

			return $wrapper.length ? $wrapper : $control.parent();
		},

		/**
		 * Marks a field invalid using Core's own error element and classes, so a
		 * payment-time rejection looks identical to Core's own validation.
		 *
		 * @param {jQuery} $wrapper Field wrapper.
		 * @param {string} message  Error message.
		 * @return {void}
		 */
		markInvalid: function ( $wrapper, message ) {
			$wrapper.addClass( 'is-invalid' );

			if ( ! $wrapper.find( '.boldform-form__field-error' ).length ) {
				$wrapper.append( $( '<div>', {
					'class': 'boldform-form__field-error',
					role: 'alert',
					text: message,
				} ) );
			}
		},

		/**
		 * Shows the selected gateway's pane and hides the rest.
		 *
		 * @return {void}
		 */
		syncPanes: function () {
			var selected = this.selected;

			this.$checkout.find( '[data-bfp-gateway-pane]' ).each( function () {
				var $pane = $( this );
				$pane.prop( 'hidden', $pane.attr( 'data-bfp-gateway-pane' ) !== selected );
			} );

			this.$checkout.find( '[data-bfp-gateway-option]' ).each( function () {
				var $opt = $( this );
				$opt.toggleClass( 'is-selected', $opt.attr( 'data-bfp-gateway-option' ) === selected );
			} );
		},

		/**
		 * Writes the chosen gateway into a hidden input so it posts with the form.
		 *
		 * This hidden input, not the selector radios, is what the server reads. The
		 * radios are payment chrome and are excluded from collectFields(); their
		 * name exists only to group them. The server re-validates this value
		 * against the registry regardless: it is a claim from the browser, not an
		 * authorisation.
		 *
		 * @return {void}
		 */
		writeSelectionField: function () {
			var $input = this.$form.find( 'input[name="boldform_payment_gateway"]' ).first();

			if ( ! $input.length ) {
				$input = $( '<input>', { type: 'hidden', name: 'boldform_payment_gateway' } ).appendTo( this.$form );
			}

			$input.val( this.selected );
		},

		/**
		 * The single submit handler for this form.
		 *
		 * Its whole job is to make sure the gateway's token is on the form before
		 * the submission goes out. It takes no payment and holds nothing back
		 * afterwards: once the token is written, this is an ordinary BoldForm
		 * submission and Core owns it from there.
		 *
		 * Namespaced and bound exactly once per controller, and the controller is
		 * created once per checkout element — so however many gateways a form
		 * offers, there is one handler, and it is the controller's.
		 *
		 * @return {void}
		 */
		bindSubmit: function () {
			var self = this;

			this.$form.off( 'submit' + this.ns ).on( 'submit' + this.ns, function ( e ) {
				if ( self.busy ) {
					e.preventDefault();
					e.stopImmediatePropagation();
					return;
				}

				// The token this handler collected a moment ago. Consume it and let
				// the submission through to Core untouched.
				if ( self.tokenReady ) {
					self.tokenReady = false;
					return;
				}

				var adapter = self.adapters[ self.selected ];

				// A gateway whose own control is the pay action: an ordinary submit
				// would bypass it entirely, so refuse and point at the button. The
				// gateway's own submit arrives with tokenReady set and returns above.
				if ( self.submitOwnedBy && self.submitOwnedBy === self.selected ) {
					e.preventDefault();
					e.stopImmediatePropagation();
					self.showError( self.text( self.selected, 'payWithButtonText' ) );
					return;
				}

				if ( ! adapter || 'function' !== typeof adapter.tokenize ) {
					return;
				}

				// Hold the submission just long enough to turn the card into a token.
				// No money moves in here — if the submission is rejected afterwards,
				// the token is simply never used.
				e.preventDefault();
				e.stopImmediatePropagation();

				self.busy = true;
				self.clearError();
				self.$submitButton().prop( 'disabled', true );

				$.when( adapter.tokenize() )
					.done( function ( token ) {
						if ( ! token || ! token.field || ! token.value ) {
							self.showError( self.text( self.selected, 'errorText' ) );
							self.releaseBusy();
							return;
						}

						self.writeHidden( token.field, token.value );
						self.tokenReady = true;
						self.busy       = false;
						self.$submitButton().prop( 'disabled', false );
						self.$form.trigger( 'submit' );
					} )
					.fail( function ( err ) {
						self.showError( ( err && err.message ) || self.text( self.selected, 'errorText' ) );
						self.releaseBusy();
					} );
			} );

			// 3-D Secure. The entry is saved and the charge is pending the
			// cardholder answering their bank; everything else about the submission
			// is already done. Core's confirmation is held until that resolves.
			$( document ).off( 'boldform_form_submitted' + this.ns );
			$( document ).on( 'boldform_form_submitted' + this.ns, function ( e, $form, response ) {
				if ( ! $form || $form[ 0 ] !== self.$form[ 0 ] ) {
					return;
				}

				var payment = response && response.data && response.data.payment;

				if ( ! payment || ! payment.action ) {
					return;
				}

				e.preventDefault();
				self.onActionRequired( payment );
			} );

			// A rejected submission leaves a token on the form that the server has
			// already seen. Drop it so the next attempt collects a fresh one.
			//
			// The rejection may also carry fields to keep: when a payment was
			// declined the server names the entry it left behind, so the retry
			// updates that row instead of stranding it and inserting another.
			$( document ).off( 'boldform_form_failed' + this.ns );
			$( document ).on( 'boldform_form_failed' + this.ns, function ( e, $form, response ) {
				if ( ! $form || $form[ 0 ] !== self.$form[ 0 ] ) {
					return;
				}

				self.busy       = false;
				self.tokenReady = false;
				self.clearTokens();

				var append = response && response.data && response.data.appendFields;

				if ( append ) {
					Object.keys( append ).forEach( function ( name ) {
						self.writeHidden( name, append[ name ] );
					} );
				}
			} );
		},

		/**
		 * The gateway needs the customer to complete a challenge before the payment
		 * can finish — in practice, 3-D Secure.
		 *
		 * The entry already exists and is marked pending, so nothing is lost if the
		 * customer abandons here: they simply have an unpaid record, and no money
		 * has moved. On success the server verifies the result with the gateway
		 * before marking anything paid.
		 *
		 * @param {Object} payment Payment payload from the server.
		 * @return {void}
		 */
		onActionRequired: function ( payment ) {
			var self    = this;
			var adapter = this.adapters[ payment.gateway ] || this.adapters[ this.selected ];

			if ( ! adapter || 'function' !== typeof adapter.handleAction ) {
				this.showError( this.text( this.selected, 'errorText' ) );
				this.releaseBusy();
				return;
			}

			this.busy = true;
			this.clearError();
			this.$submitButton().prop( 'disabled', true );

			$.when( adapter.handleAction( payment ) )
				.done( function ( token ) {
					if ( ! token || ! token.value ) {
						self.showError( self.text( self.selected, 'errorText' ) );
						self.releaseBusy();
						return;
					}

					self.confirmPayment( payment, token );
				} )
				.fail( function ( err ) {
					self.showError( ( err && err.message ) || self.text( self.selected, 'errorText' ) );
					self.releaseBusy();
				} );
		},

		/**
		 * Reports a completed challenge so the server can verify it with the
		 * gateway, mark the entry paid and run the notifications it held back.
		 *
		 * On success Core's own completion routine finishes the submission, so the
		 * thank-you message, redirect and reset are identical to a form with no
		 * payment on it.
		 *
		 * @param {Object} payment Payment payload from the server.
		 * @param {Object} token   { field, value } proving the challenge completed.
		 * @return {void}
		 */
		confirmPayment: function ( payment, token ) {
			var self   = this;
			var config = ( this.config.gateways || {} )[ payment.gateway || this.selected ] || {};
			var data   = {
				action: config.confirmAction,
				entry_id: payment.entryId,
				key: payment.key,
				gateway: payment.gateway || this.selected,
				nonce: config.nonce,
			};

			data[ token.field ] = token.value;

			$.ajax( { url: config.ajaxUrl, method: 'POST', data: data } )
				.done( function ( response ) {
					if ( ! response || ! response.success ) {
						self.showError( ( response && response.data && response.data.message ) || self.text( self.selected, 'errorText' ) );
						self.releaseBusy();
						return;
					}

					self.clearTokens();
					self.clearRetryHandle();
					self.busy = false;

					if ( 'function' === typeof window.boldformCompleteSubmission ) {
						window.boldformCompleteSubmission( self.$form, response );
					}
				} )
				.fail( function ( xhr ) {
					var message = ( xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message )
						|| self.text( self.selected, 'errorText' );

					self.showError( message );
					self.releaseBusy();
				} );
		},

		/**
		 * Writes (or updates) a hidden input on the form.
		 *
		 * @param {string} name  Input name.
		 * @param {string} value Value.
		 * @return {void}
		 */
		writeHidden: function ( name, value ) {
			var $input = this.$form.find( 'input[name="' + name + '"]' ).first();

			if ( ! $input.length ) {
				$input = $( '<input>', { type: 'hidden', name: name } ).appendTo( this.$form );
			}

			$input.val( value );
		},

		/**
		 * Removes every gateway's proof-of-payment field from the form.
		 *
		 * Built from the registry rather than a hard-coded list, so a gateway added
		 * later cleans up after itself without editing this method.
		 *
		 * @return {void}
		 */
		clearTokens: function () {
			var gateways = this.config.gateways || {};
			var self     = this;

			Object.keys( gateways ).forEach( function ( id ) {
				var field = gateways[ id ].tokenField;

				if ( field ) {
					self.$form.find( 'input[name="' + field + '"]' ).remove();
				}
			} );

			// The 3-D Secure follow-up posts an intent ID, which is not any
			// gateway's declared token field.
			this.$form.find( 'input[name="boldform_stripe_intent_id"]' ).remove();
		},

		/**
		 * Drops the retry handle pointing at a previous attempt's entry.
		 *
		 * Called once a payment completes: the next submission on this page is a
		 * new order, not another go at the finished one. The server refuses to
		 * reuse a paid entry anyway, so this is tidiness rather than a guard.
		 *
		 * @return {void}
		 */
		clearRetryHandle: function () {
			this.$form.find( 'input[name="boldform_pending_entry"], input[name="boldform_pending_key"]' ).remove();
		},

		/**
		 * Re-enables the submit button after a failure, restoring the label Core
		 * remembered before it was disabled. Without the label restore, a failure
		 * on the 3-D Secure path leaves the button reading "Submitting…" forever.
		 *
		 * @return {void}
		 */
		releaseBusy: function () {
			var $submit = this.$submitButton();

			this.busy       = false;
			this.tokenReady = false;

			$submit.prop( 'disabled', false );

			if ( $submit.data( 'boldformLabel' ) ) {
				$submit.text( $submit.data( 'boldformLabel' ) );
			}
		},

		/**
		 * Puts a gateway's token on the form and submits it.
		 *
		 * Used by a gateway whose own control is the pay action: the buyer has
		 * approved in PayPal's popup, and that approval now travels with an
		 * ordinary submission. Approval is not capture — the server captures during
		 * the submission — so a submit that never arrives costs the buyer nothing.
		 *
		 * @param {Object} token { field, value } to post.
		 * @return {void}
		 */
		submitWithToken: function ( token ) {
			if ( ! token || ! token.field || ! token.value ) {
				this.showError( this.text( this.selected, 'errorText' ) );
				return;
			}

			this.writeHidden( token.field, token.value );
			this.tokenReady = true;
			this.busy       = false;
			this.$form.trigger( 'submit' );
		},

		/**
		 * Field values for the server-side calculator.
		 *
		 * @return {Object} name → value.
		 */
		collectFields: function () {
			var fields = {};

			this.$form.find( 'input, select, textarea' ).each( function () {
				var el   = $( this );
				var name = el.attr( 'name' );

				if ( ! name ) {
					return;
				}

				// The gateway radios are payment chrome, not form fields — the
				// server reads the choice from the hidden boldform_payment_gateway
				// input. They carry a name only so the browser treats them as one
				// radio group, so they have to be excluded here by hand.
				if ( el.is( '[data-bfp-gateway-radio]' ) ) {
					return;
				}

				if ( ( el.attr( 'type' ) === 'radio' || el.attr( 'type' ) === 'checkbox' ) && ! el.prop( 'checked' ) ) {
					return;
				}

				fields[ name ] = el.val();
			} );

			return fields;
		},

		/**
		 * The form's submit button.
		 *
		 * @return {jQuery} Submit button.
		 */
		$submitButton: function () {
			return this.$form.find( '[type="submit"], .boldform-form__submit' ).first();
		},

		/**
		 * A translated string from a gateway's config, with a safe fallback.
		 *
		 * @param {string} id  Gateway ID.
		 * @param {string} key Config key.
		 * @return {string} Message.
		 */
		text: function ( id, key ) {
			var config = ( this.config.gateways || {} )[ id ] || {};
			var shared = this.config.strings || {};

			// Gateway wording wins where it has any; otherwise the shared set, which
			// every gateway has. Without the shared fallback a Stripe validation
			// message would come out as the generic payment-failure text.
			return config[ key ] || shared[ key ] || config.errorText || shared.errorText || 'Payment failed. Please try again.';
		},

		/**
		 * @param {string} msg Message to show.
		 * @return {void}
		 */
		showError: function ( msg ) {
			if ( this.$error.length ) {
				this.$error.text( msg ).show();
			}
		},

		/**
		 * @return {void}
		 */
		clearError: function () {
			if ( this.$error.length ) {
				this.$error.hide().text( '' );
			}
		},
	};

	/**
	 * Public API for gateway adapters.
	 */
	window.BoldFormPayments = {

		/**
		 * Registers a gateway adapter factory.
		 *
		 * @param {string}   id      Gateway ID, matching the server-side registry.
		 * @param {Function} factory Receives the adapter context, returns an adapter.
		 * @return {void}
		 */
		register: function ( id, factory ) {
			adapterFactories[ id ] = factory;
		},

		/**
		 * Starts a controller for every checkout block that does not already have
		 * one. Idempotent, so it is safe to call again after a form is added to the
		 * page.
		 *
		 * @return {void}
		 */
		boot: function () {
			$( '[data-bfp-checkout]' ).each( function () {
				var $checkout = $( this );

				if ( $checkout.data( 'bfpBooted' ) ) {
					return;
				}

				$checkout.data( 'bfpBooted', true );

				var controller = new PaymentController( $checkout );

				if ( controller.start() ) {
					controllers.push( controller );
				}
			} );
		},

		/**
		 * Live controllers, for debugging.
		 *
		 * @return {Array} Controllers.
		 */
		controllers: function () {
			return controllers;
		},
	};

	// Adapters register on script load; this runs after all of them because the
	// gateway scripts declare this file as a dependency and jQuery's ready queue
	// fires in registration order.
	$( function () {
		window.BoldFormPayments.boot();
	} );

} )( jQuery );
