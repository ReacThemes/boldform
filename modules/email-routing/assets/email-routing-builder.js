/**
 * Conditional Email Routing — builder UI.
 *
 * Injects a rule editor into Core's declared routing slot inside the Email
 * Notification tab, under the admin notification block.
 *
 * Two things drive the design:
 *
 *   1. Core re-renders the whole settings panel on several unrelated changes,
 *      so nothing may live only in the DOM. The rule set is held in `rules`
 *      here and mirrored onto Core's live `formSettings` on every edit, which
 *      is what makes an edit survive a re-render.
 *   2. The rules are a nested structure, and a flat settings payload cannot
 *      carry one intact. They travel as a JSON string under `er_rules`; the
 *      PHP side decodes and re-sanitizes it.
 *
 * @package BoldForm_Ext
 */
( function ( $ ) {
	'use strict';

	var cfg  = window.boldformEmailRouting || {};
	var i18n = cfg.i18n || {};
	var MT   = window.BoldFormMergeTags;

	if ( ! MT ) {
		return;
	}

	/**
	 * Core's live formSettings object, handed over on each render.
	 *
	 * @type {Object|null}
	 */
	var liveFS = null;

	/**
	 * Working copy of the rule set.
	 *
	 * @type {Array}
	 */
	var rules = [];

	/**
	 * Whether the panel has been painted for the current form.
	 *
	 * Gates sync() so an untouched form never has er_* keys written to it.
	 *
	 * @type {boolean}
	 */
	var rendered = false;

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------- */

	/**
	 * Escape a string for HTML text content.
	 *
	 * Every value rendered below is admin-authored and round-trips through the
	 * DOM, so it is escaped on the way out even though PHP sanitizes on the way
	 * in. Defence in depth: neither layer assumes the other ran.
	 *
	 * @param {*} value Value.
	 * @return {string} Escaped.
	 */
	function esc( value ) {
		return MT.esc( null === value || undefined === value ? '' : String( value ) );
	}

	/**
	 * Escape a string for an HTML attribute.
	 *
	 * @param {*} value Value.
	 * @return {string} Escaped.
	 */
	function escAttr( value ) {
		return MT.escAttr( null === value || undefined === value ? '' : String( value ) );
	}

	/**
	 * A blank rule.
	 *
	 * @return {Object} Rule.
	 */
	function blankRule() {
		return { to: '', cc: '', bcc: '', logic: 'AND', conditions: [ blankCondition() ] };
	}

	/**
	 * A blank condition.
	 *
	 * @return {Object} Condition.
	 */
	function blankCondition() {
		return { field: '', operator: 'is', value: '' };
	}

	/**
	 * Whether an operator takes no comparison value.
	 *
	 * @param {string} operator Operator key.
	 * @return {boolean} True when valueless.
	 */
	function isValueless( operator ) {
		return ( cfg.valueless || [] ).indexOf( operator ) !== -1;
	}

	/**
	 * The stored type of a field, by its stable reference name.
	 *
	 * @param {string} name Field reference (bare name).
	 * @return {string} Field type, or '' when unknown.
	 */
	function fieldType( name ) {
		var tags = MT.fieldTags( liveFS ) || [];

		for ( var i = 0; i < tags.length; i++ ) {
			var n = String( tags[ i ].tag || '' ).replace( /^\{field:/, '' ).replace( /\}$/, '' );

			if ( n === name ) {
				return String( tags[ i ].desc || '' );
			}
		}

		return '';
	}

	/**
	 * Whether a field holds several values at once.
	 *
	 * A checkbox group stores every ticked option, and the engine compares against
	 * those flattened to "A, B". An exact `is`/`is_not` can then never be true once
	 * a second box is ticked, so a rule on such a field must use membership
	 * (`contains`) instead — which is what "route Sales enquiries" actually means.
	 *
	 * @param {string} name Field reference.
	 * @return {boolean} True for a multi-value field.
	 */
	function fieldIsMulti( name ) {
		return 'checkbox' === fieldType( name );
	}

	/**
	 * Push the working rule set onto Core's live settings object.
	 *
	 * Called after every edit. Core collects `formSettings` at save time, so this
	 * — not the DOM — is what actually gets persisted.
	 *
	 * @return {void}
	 */
	function sync() {
		// Only write once the panel has actually been rendered for this form. Staging
		// unconditionally would add er_enabled/er_rules to the settings_json of EVERY
		// form on its next save, including ones that never touch routing — harmless
		// at runtime, but it would make the module's "an untouched form is unaffected"
		// promise untrue of what is stored.
		if ( ! liveFS || ! rendered ) {
			return;
		}

		liveFS.er_enabled = !! liveFS.er_enabled;
		liveFS.er_rules   = JSON.stringify( rules );
	}

	/**
	 * Read the stored rule set off Core's settings object.
	 *
	 * Accepts both shapes deliberately: a JSON string is what this script wrote,
	 * an array is what PHP hands back after a save round-trip.
	 *
	 * @param {Object} fs Live formSettings.
	 * @return {Array} Rules.
	 */
	function readRules( fs ) {
		var raw = fs && fs.er_rules;

		if ( ! raw ) {
			return [];
		}

		if ( 'string' === typeof raw ) {
			try {
				raw = JSON.parse( raw );
			} catch ( e ) {
				return [];
			}
		}

		if ( ! Array.isArray( raw ) ) {
			return [];
		}

		// Normalize so the renderer never has to defend against a missing key.
		return raw.map( function ( rule ) {
			rule = rule || {};
			return {
				to:         rule.to || '',
				cc:         rule.cc || '',
				bcc:        rule.bcc || '',
				logic:      'OR' === rule.logic ? 'OR' : 'AND',
				conditions: Array.isArray( rule.conditions )
					? rule.conditions.map( function ( c ) {
						c = c || {};
						return {
							field:    c.field || '',
							operator: c.operator || 'is',
							value:    undefined === c.value ? '' : c.value
						};
					} )
					: []
			};
		} );
	}

	/* ---------------------------------------------------------------------
	 * Rendering
	 * ------------------------------------------------------------------- */

	/**
	 * The field <option> list, from the merge-tag engine's field index.
	 *
	 * Reusing `fieldTags()` means a condition references a field exactly the way
	 * a merge tag does — by stable name — so renaming a label never breaks a rule.
	 *
	 * @param {string} selected Currently selected reference.
	 * @return {string} Options markup.
	 */
	function fieldOptions( selected ) {
		var tags = MT.fieldTags( liveFS ) || [];
		var out  = '<option value="">' + esc( i18n.selectField ) + '</option>';

		tags.forEach( function ( tag ) {
			// fieldTags() yields {tag:'{field:name}', title:'Label', desc:type}; the
			// rule stores the bare name, so strip the wrapper.
			var name = String( tag.tag || '' ).replace( /^\{field:/, '' ).replace( /\}$/, '' );

			out += '<option value="' + escAttr( name ) + '"' +
				( name === selected ? ' selected' : '' ) + '>' +
				esc( tag.title || name ) + '</option>';
		} );

		return out;
	}

	/**
	 * The operator <option> list.
	 *
	 * @param {string} selected Selected operator.
	 * @return {string} Options markup.
	 */
	function operatorOptions( selected ) {
		var ops = cfg.operators || {};
		var out = '';

		Object.keys( ops ).forEach( function ( key ) {
			out += '<option value="' + escAttr( key ) + '"' +
				( key === selected ? ' selected' : '' ) + '>' +
				esc( ops[ key ] ) + '</option>';
		} );

		return out;
	}

	/**
	 * Render one condition row.
	 *
	 * @param {Object} condition Condition.
	 * @param {number} ri        Rule index.
	 * @param {number} ci        Condition index.
	 * @return {string} Markup.
	 */
	function conditionRow( condition, ri, ci ) {
		var hideValue = isValueless( condition.operator );
		// A condition with no field selected is discarded on save. Flag it, because
		// a rule that loses every condition that way is dropped entirely.
		var incomplete = ! condition.field;

		return '' +
			'<div class="bf-er-cond' + ( incomplete ? ' bf-er-cond--incomplete' : '' ) +
				'" data-rule="' + ri + '" data-cond="' + ci + '">' +
				'<select class="bf-er-cond-field">' + fieldOptions( condition.field ) + '</select>' +
				'<select class="bf-er-cond-op">' + operatorOptions( condition.operator ) + '</select>' +
				'<input type="text" class="bf-er-cond-value"' +
					( hideValue ? ' style="display:none"' : '' ) +
					' value="' + escAttr( condition.value ) + '"' +
					' placeholder="' + escAttr( i18n.valuePh ) + '">' +
				'<button type="button" class="bf-er-cond-remove" ' +
					'aria-label="' + escAttr( i18n.removeCond ) + '" ' +
					'title="' + escAttr( i18n.removeCond ) + '">&times;</button>' +
				( fieldIsMulti( condition.field )
					? '<p class="bf-er-cond-note">' + esc( i18n.multiField ) + '</p>'
					: ''
				) +
			'</div>';
	}

	/**
	 * Render one rule card.
	 *
	 * @param {Object} rule Rule.
	 * @param {number} ri   Rule index.
	 * @return {string} Markup.
	 */
	function ruleCard( rule, ri ) {
		var conditions = rule.conditions || [];
		var rowsHtml   = conditions.map( function ( c, ci ) {
			return conditionRow( c, ri, ci );
		} ).join( '' );

		var canAddCondition = conditions.length < ( cfg.maxConditions || 10 );

		// Authored conditions that would all be discarded on save. The rule itself is
		// then dropped rather than becoming an accidental catch-all, so say so here.
		var usable = conditions.filter( function ( c ) {
			return !! c.field;
		} ).length;
		var wouldDrop = conditions.length > 0 && 0 === usable;

		return '' +
			'<div class="bf-er-rule" data-rule="' + ri + '">' +
				'<div class="bf-er-rule__head">' +
					'<span class="bf-er-rule__title">' +
						esc( String( i18n.ruleLabel || 'Rule %d' ).replace( '%d', ri + 1 ) ) +
					'</span>' +
					'<button type="button" class="bf-er-rule-remove" ' +
						'aria-label="' + escAttr( i18n.removeRule ) + '">' +
						esc( i18n.removeRule ) +
					'</button>' +
				'</div>' +

				'<div class="bf-er-field">' +
					'<label>' + esc( i18n.sendTo ) + '</label>' +
					'<div class="bf-er-input-wrap">' +
						'<input type="text" class="bf-er-to" value="' + escAttr( rule.to ) + '" ' +
							'placeholder="' + escAttr( i18n.sendToPh ) + '" ' +
							'data-mt-target="er-to-' + ri + '">' +
					'</div>' +
				'</div>' +

				'<div class="bf-er-field bf-er-field--split">' +
					'<div>' +
						'<label>' + esc( i18n.ccLabel ) + '</label>' +
						'<input type="text" class="bf-er-cc" value="' + escAttr( rule.cc ) + '">' +
					'</div>' +
					'<div>' +
						'<label>' + esc( i18n.bccLabel ) + '</label>' +
						'<input type="text" class="bf-er-bcc" value="' + escAttr( rule.bcc ) + '">' +
					'</div>' +
				'</div>' +

				'<div class="bf-er-logic">' +
					'<select class="bf-er-logic-select">' +
						'<option value="AND"' + ( 'OR' !== rule.logic ? ' selected' : '' ) + '>' +
							esc( i18n.whenAll ) + '</option>' +
						'<option value="OR"' + ( 'OR' === rule.logic ? ' selected' : '' ) + '>' +
							esc( i18n.whenAny ) + '</option>' +
					'</select>' +
				'</div>' +

				'<div class="bf-er-conds">' + rowsHtml + '</div>' +

				( conditions.length
					? ''
					: '<p class="bf-er-hint bf-er-hint--warn">' + esc( i18n.always ) + '</p>'
				) +

				( wouldDrop
					? '<p class="bf-er-hint bf-er-hint--error">' + esc( i18n.pickField ) + '</p>'
					: ''
				) +

				( canAddCondition
					? '<button type="button" class="bf-er-cond-add">+ ' + esc( i18n.addCondition ) + '</button>'
					: ''
				) +
			'</div>';
	}

	/**
	 * Whether a string is plausibly an email address.
	 *
	 * Deliberately loose — this only decides which advisory sentence to show. The
	 * authority on whether an address is usable is PHP's is_email(), which runs at
	 * send time; a client-side check that disagreed in the strict direction would
	 * cry wolf over addresses that actually work.
	 *
	 * @param {string} value Address.
	 * @return {boolean} True when it looks like an address.
	 */
	function looksLikeEmail( value ) {
		return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( String( value || '' ).trim() );
	}

	/**
	 * The fallback notice: what happens to a submission matching no rule.
	 *
	 * This is the piece that ties the rule list back to the recipient cards above
	 * it. Core resolves an unmatched admin notification in two steps
	 * (email-handler.php): it seeds the recipient from the site admin email, then
	 * overrides it with the custom address only when that address is non-empty AND
	 * passes is_email(). So a blank or malformed custom address silently reverts to
	 * the site admin — a fallback the admin never chose and, before this notice,
	 * was never shown. Both of those states are errors here, not hints.
	 *
	 * @return {string} Markup.
	 */
	function fallbackNotice() {
		var custom     = liveFS && 'custom' === liveFS.admin_email_type;
		var address    = ( liveFS && liveFS.admin_email ) || '';
		var siteAdmin  = cfg.siteAdminEmail || '';
		var cls        = 'bf-er-intro';
		var text;

		if ( ! custom ) {
			text = String( i18n.introSite || '' ).replace( '%s', siteAdmin );
		} else if ( ! String( address ).trim() ) {
			cls  = 'bf-er-intro bf-er-hint bf-er-hint--error';
			text = String( i18n.introBlank || '' ).replace( '%s', siteAdmin );
		} else if ( ! looksLikeEmail( address ) ) {
			cls  = 'bf-er-intro bf-er-hint bf-er-hint--error';
			text = String( i18n.introInvalid || '' ).replace( '%s', siteAdmin );
		} else {
			text = i18n.introCustom || '';
		}

		return '<p class="' + cls + '">' + esc( text ) + '</p>';
	}

	/**
	 * Render the whole panel.
	 *
	 * @return {string} Markup.
	 */
	function panel() {
		var on       = !! ( liveFS && liveFS.er_enabled );
		var hasField = ( MT.fieldTags( liveFS ) || [] ).length > 0;
		var canAdd   = rules.length < ( cfg.maxRules || 20 );

		var body = '';

		if ( ! hasField ) {
			body = '<p class="bf-er-hint">' + esc( i18n.noFields ) + '</p>';
		} else if ( ! rules.length ) {
			body = '<p class="bf-er-hint">' + esc( i18n.noRules ) + '</p>';
		} else {
			body = rules.map( ruleCard ).join( '' );
		}

		return '' +
			'<div class="bf-er-block">' +
				'<label class="bf-er-toggle">' +
					'<input type="checkbox" class="bf-er-enable"' + ( on ? ' checked' : '' ) + '>' +
					'<span>' + esc( i18n.enable ) + '</span>' +
				'</label>' +
				'<div class="bf-er-body"' + ( on ? '' : ' style="display:none"' ) + '>' +
					'<div class="bf-er-fallback">' + fallbackNotice() + '</div>' +
					'<div class="bf-er-rules">' + body + '</div>' +
					( hasField && canAdd
						? '<button type="button" class="bf-er-rule-add">+ ' + esc( i18n.addRule ) + '</button>'
						: ''
					) +
				'</div>' +
			'</div>';
	}

	/**
	 * Paint the panel into Core's routing slot.
	 *
	 * @return {void}
	 */
	function inject() {
		if ( ! liveFS ) {
			return;
		}

		var $slot = $( '#boldform-form-settings-panel .boldform-email-routing-slot[data-email-slot="admin"]' );

		if ( ! $slot.length ) {
			return;
		}

		$slot.html( panel() );
		rendered = true;
	}

	/**
	 * Re-render only the rules list, preserving the enable state.
	 *
	 * Used after structural edits (add/remove). Values live in `rules`, so a full
	 * repaint loses nothing.
	 *
	 * @return {void}
	 */
	function repaint() {
		sync();
		inject();
	}

	/**
	 * Refresh a rule's validity markers in place, without a repaint.
	 *
	 * Picking a field from a select is a committed choice, but repainting the whole
	 * block to reflect it would blur the select and jump the scroll. So the two
	 * things a field choice changes — the per-condition "no field" outline and the
	 * rule-level "every condition would be dropped" error — are updated directly on
	 * the existing DOM instead. Without this, completing a rule leaves the red
	 * "incomplete and will never be used" notice on a rule that is now valid.
	 *
	 * @param {number} ri Rule index.
	 * @return {void}
	 */
	function updateRuleValidity( ri ) {
		var rule = rules[ ri ];

		if ( ! rule ) {
			return;
		}

		var $rule = $( '.bf-er-rule[data-rule="' + ri + '"]' );

		if ( ! $rule.length ) {
			return;
		}

		var conditions = rule.conditions || [];

		$rule.find( '.bf-er-cond' ).each( function () {
			var ci = parseInt( $( this ).data( 'cond' ), 10 );
			var c  = conditions[ ci ];

			$( this ).toggleClass( 'bf-er-cond--incomplete', !! c && ! c.field );
		} );

		var usable = conditions.filter( function ( c ) {
			return !! c.field;
		} ).length;
		var wouldDrop = conditions.length > 0 && 0 === usable;
		var $err      = $rule.find( '.bf-er-hint--error' );

		if ( wouldDrop && ! $err.length ) {
			var html    = '<p class="bf-er-hint bf-er-hint--error">' + esc( i18n.pickField ) + '</p>';
			var $addBtn = $rule.find( '.bf-er-cond-add' ).first();

			if ( $addBtn.length ) {
				$addBtn.before( html );
			} else {
				$rule.append( html );
			}
		} else if ( ! wouldDrop && $err.length ) {
			$err.remove();
		}
	}

	/**
	 * Show or remove a condition's "this field allows several answers" note.
	 *
	 * The note explains why a multi-value field routes on membership rather than an
	 * exact match. Toggled in place because the field select does not repaint.
	 *
	 * @param {jQuery}  $cond The condition row.
	 * @param {boolean} multi Whether the chosen field holds several values.
	 * @return {void}
	 */
	function applyMultiNote( $cond, multi ) {
		var $note = $cond.find( '.bf-er-cond-note' );

		if ( multi && ! $note.length ) {
			$cond.append( '<p class="bf-er-cond-note">' + esc( i18n.multiField ) + '</p>' );
		} else if ( ! multi && $note.length ) {
			$note.remove();
		}
	}

	/* ---------------------------------------------------------------------
	 * Wiring
	 * ------------------------------------------------------------------- */

	/**
	 * Reload from settings and paint.
	 *
	 * Declared once, at module scope, because whenFieldsReady() stashes its
	 * coalescing timer ON the callback object. Passing a fresh anonymous function
	 * per render would give each its own timer and defeat the coalescing, so
	 * several renders in one tick would each repaint.
	 *
	 * @return {void}
	 */
	function reloadAndInject() {
		rendered = false;
		rules    = readRules( liveFS );
		inject();
	}

	$( document ).on( 'boldform:form_settings_rendered', function ( event, formSettings ) {
		liveFS = formSettings || {};

		// The builder assigns its field-state global at the END of its ready handler,
		// AFTER this event fires — so reading fields synchronously would come up
		// empty. whenFieldsReady() defers past that.
		MT.whenFieldsReady( reloadAndInject );
	} );

	// Keep the fallback notice honest while the admin types.
	//
	// Switching the recipient radio makes Core re-render the settings panel, which
	// repaints this whole block — but typing in the address field deliberately does
	// not (a re-render mid-keystroke would steal focus). So the notice is refreshed
	// on its own here, and only the notice: repainting the panel would blur the
	// input the admin is still using.
	//
	// liveFS is written here rather than read from, even though Core's own handler
	// writes the same key: both are delegated on document, so which runs first
	// depends on bind order. Setting it makes this correct either way.
	$( document ).on( 'input.bfEr change.bfEr', '#boldform-admin-email', function () {
		if ( ! liveFS || ! rendered ) {
			return;
		}

		liveFS.admin_email = $( this ).val() || '';

		$( '#boldform-form-settings-panel .bf-er-fallback' ).html( fallbackNotice() );
	} );

	$( document ).on( 'change.bfEr', '.bf-er-enable', function () {
		if ( ! liveFS ) {
			return;
		}

		liveFS.er_enabled = this.checked;
		$( this ).closest( '.bf-er-block' ).find( '.bf-er-body' ).toggle( this.checked );

		// A first enable with no rules yet gets one, so the panel is never an empty
		// box the admin has to guess at.
		if ( this.checked && ! rules.length ) {
			rules.push( blankRule() );
			repaint();
			return;
		}

		sync();
	} );

	$( document ).on( 'click.bfEr', '.bf-er-rule-add', function () {
		if ( rules.length >= ( cfg.maxRules || 20 ) ) {
			return;
		}

		rules.push( blankRule() );
		repaint();
	} );

	$( document ).on( 'click.bfEr', '.bf-er-rule-remove', function () {
		var ri = parseInt( $( this ).closest( '.bf-er-rule' ).data( 'rule' ), 10 );

		if ( isNaN( ri ) || ! rules[ ri ] ) {
			return;
		}

		rules.splice( ri, 1 );
		repaint();
	} );

	$( document ).on( 'click.bfEr', '.bf-er-cond-add', function () {
		var ri = parseInt( $( this ).closest( '.bf-er-rule' ).data( 'rule' ), 10 );

		if ( isNaN( ri ) || ! rules[ ri ] ) {
			return;
		}

		if ( rules[ ri ].conditions.length >= ( cfg.maxConditions || 10 ) ) {
			return;
		}

		rules[ ri ].conditions.push( blankCondition() );
		repaint();
	} );

	$( document ).on( 'click.bfEr', '.bf-er-cond-remove', function () {
		var $cond = $( this ).closest( '.bf-er-cond' );
		var ri    = parseInt( $cond.data( 'rule' ), 10 );
		var ci    = parseInt( $cond.data( 'cond' ), 10 );

		if ( isNaN( ri ) || isNaN( ci ) || ! rules[ ri ] ) {
			return;
		}

		rules[ ri ].conditions.splice( ci, 1 );
		repaint();
	} );

	/**
	 * Write one edited control back into the working rule set.
	 *
	 * Text inputs deliberately do NOT repaint — that would move the caret and
	 * drop focus mid-typing. Only `rules` and `formSettings` are updated.
	 */
	$( document ).on( 'input.bfEr change.bfEr', '.bf-er-to, .bf-er-cc, .bf-er-bcc', function () {
		var ri = parseInt( $( this ).closest( '.bf-er-rule' ).data( 'rule' ), 10 );

		if ( isNaN( ri ) || ! rules[ ri ] ) {
			return;
		}

		var $el = $( this );
		var key = $el.hasClass( 'bf-er-to' ) ? 'to' : ( $el.hasClass( 'bf-er-cc' ) ? 'cc' : 'bcc' );

		rules[ ri ][ key ] = $el.val();
		sync();
	} );

	$( document ).on( 'change.bfEr', '.bf-er-logic-select', function () {
		var ri = parseInt( $( this ).closest( '.bf-er-rule' ).data( 'rule' ), 10 );

		if ( isNaN( ri ) || ! rules[ ri ] ) {
			return;
		}

		rules[ ri ].logic = 'OR' === $( this ).val() ? 'OR' : 'AND';
		sync();
	} );

	$( document ).on( 'change.bfEr', '.bf-er-cond-field, .bf-er-cond-op', function () {
		var $cond = $( this ).closest( '.bf-er-cond' );
		var ri    = parseInt( $cond.data( 'rule' ), 10 );
		var ci    = parseInt( $cond.data( 'cond' ), 10 );

		if ( isNaN( ri ) || isNaN( ci ) || ! rules[ ri ] || ! rules[ ri ].conditions[ ci ] ) {
			return;
		}

		var condition = rules[ ri ].conditions[ ci ];

		if ( $( this ).hasClass( 'bf-er-cond-field' ) ) {
			condition.field = $( this ).val();

			// A checkbox field holds several ticked options at once, flattened to
			// "A, B" before comparison, so an exact "is A" can never be true once a
			// second box is ticked — the rule silently never matches. Move it to
			// "contains", which matches when the value is among the ticked options,
			// i.e. what "route Sales enquiries" means. Done on selection so the rule
			// the person builds actually works; they can still change it back.
			if ( fieldIsMulti( condition.field )
				&& ( 'is' === condition.operator || 'is_not' === condition.operator ) ) {
				condition.operator = 'contains';
				$cond.find( '.bf-er-cond-op' ).val( 'contains' );
				$cond.find( '.bf-er-cond-value' ).toggle( ! isValueless( condition.operator ) );
			}

			applyMultiNote( $cond, fieldIsMulti( condition.field ) );
			updateRuleValidity( ri );
		} else {
			condition.operator = $( this ).val();

			// Show or hide the value box in place rather than repainting, so the
			// operator select keeps focus.
			$cond.find( '.bf-er-cond-value' ).toggle( ! isValueless( condition.operator ) );
		}

		sync();
	} );

	$( document ).on( 'input.bfEr change.bfEr', '.bf-er-cond-value', function () {
		var $cond = $( this ).closest( '.bf-er-cond' );
		var ri    = parseInt( $cond.data( 'rule' ), 10 );
		var ci    = parseInt( $cond.data( 'cond' ), 10 );

		if ( isNaN( ri ) || isNaN( ci ) || ! rules[ ri ] || ! rules[ ri ].conditions[ ci ] ) {
			return;
		}

		rules[ ri ].conditions[ ci ].value = $( this ).val();
		sync();
	} );

	// Last write before Core serializes the settings. Everything is already on
	// formSettings via sync(), but re-stating it here means a save is correct even
	// if some edit path was missed.
	$( document ).on( 'boldform:before_save', function ( event, formSettings ) {
		if ( ! formSettings ) {
			return;
		}

		liveFS = formSettings;
		sync();
	} );

}( jQuery ) );
