/**
 * BoldForm — Calculation Field Frontend Engine
 *
 * Reads `data-bf-calc` JSON attributes placed on calculation field wrappers by
 * the shortcode renderer, then watches every referenced sibling field for
 * changes and updates the readonly calculation input in real-time.
 *
 * Formula evaluation mirrors the PHP recursive-descent parser:
 *   tokenize → parse_expression → parse_term → parse_factor
 * No eval() or Function() — safe expression parsing only.
 *
 * data-bf-calc JSON shape:
 * {
 *   "formula":  "{boldform_price} * {boldform_qty} + 10",
 *   "decimals": 2,
 *   "prefix":   "$",
 *   "suffix":   ""
 * }
 */
(function ($) {
    'use strict';

    // =========================================================================
    // Tokenizer
    // =========================================================================

    /**
     * Tokenize a numeric expression string.
     *
     * Token shapes:
     *   { type: 'NUM', value: <float> }
     *   { type: 'OP',  value: '+' | '-' | '*' | '/' }
     *   { type: 'LPAREN' }
     *   { type: 'RPAREN' }
     *
     * Returns null if an invalid character is encountered.
     *
     * @param  {string} expr
     * @return {Array|null}
     */
    function tokenize(expr) {
        var tokens = [];
        var i = 0;
        var len = expr.length;

        while (i < len) {
            var ch = expr[i];

            // Skip whitespace.
            if (/\s/.test(ch)) {
                i++;
                continue;
            }

            // Number (integer or decimal).
            if (/[\d.]/.test(ch)) {
                var start = i;
                while (i < len && /[\d.]/.test(expr[i])) {
                    i++;
                }
                var numStr = expr.slice(start, i);
                var num = parseFloat(numStr);
                if (isNaN(num)) {
                    return null;
                }
                tokens.push({ type: 'NUM', value: num });
                continue;
            }

            // Operators.
            if (ch === '+' || ch === '-' || ch === '*' || ch === '/') {
                tokens.push({ type: 'OP', value: ch });
                i++;
                continue;
            }

            // Parentheses.
            if (ch === '(') {
                tokens.push({ type: 'LPAREN' });
                i++;
                continue;
            }
            if (ch === ')') {
                tokens.push({ type: 'RPAREN' });
                i++;
                continue;
            }

            // Unknown character — invalid expression.
            return null;
        }

        return tokens;
    }

    // =========================================================================
    // Recursive-descent parser (PEMDAS)
    // =========================================================================

    /**
     * Parse addition / subtraction.
     *
     * @param  {Array}  tokens
     * @param  {Object} state  { pos: <int> }
     * @return {number|null}
     */
    function parseExpression(tokens, state) {
        var left = parseTerm(tokens, state);
        if (left === null) return null;

        while (state.pos < tokens.length) {
            var tok = tokens[state.pos];
            if (tok.type !== 'OP' || (tok.value !== '+' && tok.value !== '-')) {
                break;
            }
            state.pos++;
            var right = parseTerm(tokens, state);
            if (right === null) return null;
            left = tok.value === '+' ? left + right : left - right;
        }

        return left;
    }

    /**
     * Parse multiplication / division.
     *
     * @param  {Array}  tokens
     * @param  {Object} state
     * @return {number|null}
     */
    function parseTerm(tokens, state) {
        var left = parseFactor(tokens, state);
        if (left === null) return null;

        while (state.pos < tokens.length) {
            var tok = tokens[state.pos];
            if (tok.type !== 'OP' || (tok.value !== '*' && tok.value !== '/')) {
                break;
            }
            state.pos++;
            var right = parseFactor(tokens, state);
            if (right === null) return null;
            if (tok.value === '/') {
                if (right === 0) return null; // Division by zero.
                left = left / right;
            } else {
                left = left * right;
            }
        }

        return left;
    }

    /**
     * Parse unary minus, parenthesized sub-expression, or a number literal.
     *
     * @param  {Array}  tokens
     * @param  {Object} state
     * @return {number|null}
     */
    function parseFactor(tokens, state) {
        if (state.pos >= tokens.length) return null;

        var tok = tokens[state.pos];

        // Unary minus.
        if (tok.type === 'OP' && tok.value === '-') {
            state.pos++;
            var operand = parseFactor(tokens, state);
            return operand === null ? null : -operand;
        }

        // Parenthesized expression.
        if (tok.type === 'LPAREN') {
            state.pos++;
            var val = parseExpression(tokens, state);
            if (val === null) return null;
            if (state.pos >= tokens.length || tokens[state.pos].type !== 'RPAREN') {
                return null; // Unmatched parenthesis.
            }
            state.pos++;
            return val;
        }

        // Numeric literal.
        if (tok.type === 'NUM') {
            state.pos++;
            return tok.value;
        }

        return null;
    }

    /**
     * Evaluate a fully substituted numeric expression string.
     *
     * @param  {string} expr  Expression with all {field_id} placeholders already replaced.
     * @return {number|null}  Result, or null on error.
     */
    function evaluateExpression(expr) {
        var tokens = tokenize(expr);
        if (!tokens) return null;

        var state = { pos: 0 };
        var result = parseExpression(tokens, state);

        // Ensure all tokens were consumed.
        if (state.pos !== tokens.length) return null;

        return result;
    }

    // =========================================================================
    // Field value reader
    // =========================================================================

    /**
     * Read the current value of a named form field within a given form.
     *
     * Handles checkboxes, radios, selects, and text-style inputs.
     * Returns 0 (as a string) for empty / unchecked values so the formula
     * remains numeric.
     *
     * @param  {jQuery} $form
     * @param  {string} fieldName  e.g. "boldform_price"
     * @return {string}
     */
    function getFieldValue($form, fieldName) {
        var $field = $form.find('[name="' + fieldName + '"], [name="' + fieldName + '[]"]');

        if (!$field.length) return '0';

        var type = $field.first().attr('type');

        if (type === 'checkbox') {
            // Sum all checked checkboxes (treat value as number if possible).
            var total = 0;
            $field.filter(':checked').each(function () {
                var v = parseFloat($(this).val());
                total += isNaN(v) ? 0 : v;
            });
            return String(total);
        }

        if (type === 'radio') {
            var checked = $field.filter(':checked');
            if (!checked.length) return '0';
            var rv = parseFloat(checked.val());
            return String(isNaN(rv) ? 0 : rv);
        }

        // Text, number, select, textarea.
        var raw = $field.val();
        if (Array.isArray(raw)) {
            // Multi-select.
            var sum = 0;
            raw.forEach(function (v) {
                var n = parseFloat(v);
                sum += isNaN(n) ? 0 : n;
            });
            return String(sum);
        }

        var stripped = (raw || '').replace(/[^0-9.\-]/g, ''); // strip currency symbols etc.
        return stripped === '' ? '0' : stripped;
    }

    // =========================================================================
    // Calculation engine
    // =========================================================================

    /**
     * Substitute all {field_name} placeholders in a formula with their current
     * field values, then evaluate the resulting expression.
     *
     * @param  {string} formula   Raw formula string with {boldform_*} references.
     * @param  {jQuery} $form     The form element.
     * @param  {number} decimals  Number of decimal places for output.
     * @return {string}           Formatted result (or '' on error).
     */
    function computeFormula(formula, $form, decimals) {
        // Replace every {field_id} placeholder with its current numeric value.
        // The placeholder contains the raw field ID (e.g. "field_abc123").
        // Input names in the DOM are "boldform_{field_id}", so we prepend the
        // prefix here. If the stored formula already includes the "boldform_"
        // prefix (legacy), it still works because getFieldValue finds the name directly.
        var expr = formula.replace(/\{([^}]+)\}/g, function (match, fieldId) {
            // Normalise: always look up as "boldform_{id}", strip duplicate prefix.
            var inputName = /^boldform_/.test(fieldId) ? fieldId : 'boldform_' + fieldId;
            return getFieldValue($form, inputName);
        });

        // Safety: if any non-numeric / non-operator chars remain after substitution
        // (e.g., unresolved placeholders became alpha text) — bail.
        if (/[^0-9\s\+\-\*\/\(\)\.]/.test(expr)) {
            return '';
        }

        var result = evaluateExpression(expr);

        if (result === null || isNaN(result) || !isFinite(result)) {
            return '';
        }

        return result.toFixed(decimals);
    }

    /**
     * Update a single calculation field's displayed value.
     *
     * @param {jQuery} $wrapper  The field wrapper element.
     * @param {jQuery} $form     The parent form.
     */
    function updateCalcField($wrapper, $form) {
        var config = $wrapper.data('bfCalcConfig');
        if (!config) return;

        var raw = computeFormula(config.formula, $form, config.decimals);

        // Build the display value with prefix/suffix; fall back to initial display on error.
        var display = raw === '' ? '' : (config.prefix || '') + raw + (config.suffix || '');

        // Update the hidden submit input with the raw numeric value.
        $wrapper.find('.bf-calc-value').val(raw === '' ? '0' : raw);

        // Update the visible readonly display input.
        $wrapper.find('.bf-calc-input').val(display);
    }

    // =========================================================================
    // Initialisation
    // =========================================================================

    /**
     * Recompute every calculation field in a form, repeating until values settle.
     *
     * A calculation field may reference another calculation field. Because
     * updateCalcField() writes results via .val() (which fires no event), a
     * dependent calc's own change listener never runs — so we recompute the whole
     * set in bounded passes (max = field count + 1) until nothing changes. This
     * resolves chains regardless of DOM order without risking an infinite loop.
     *
     * @param {jQuery} $form  The form element.
     */
    function recomputeForm($form) {
        var $calcs = $form.find('[data-bf-calc]');
        if (!$calcs.length) return;

        var maxPasses = $calcs.length + 1;
        for (var pass = 0; pass < maxPasses; pass++) {
            var changed = false;
            $calcs.each(function () {
                var $w     = $(this);
                var $val   = $w.find('.bf-calc-value');
                var before = $val.val();
                updateCalcField($w, $form);
                if ($val.val() !== before) {
                    changed = true;
                }
            });
            if (!changed) break;
        }
    }

    /**
     * Parse the `data-bf-calc` JSON on each calculation field wrapper, cache it,
     * then watch all referenced fields for changes.
     *
     * Called once on DOMContentLoaded (and after AJAX form loads if the
     * `boldform_frontend_init` event is triggered).
     *
     * @param {jQuery} $scope  Root element to search within (document or re-init scope).
     */
    function initCalcFields($scope) {
        $scope = $scope || $(document);

        $scope.find('[data-bf-calc]').each(function () {
            var $wrapper = $(this);

            // Avoid double-init.
            if ($wrapper.data('bfCalcInit')) return;
            $wrapper.data('bfCalcInit', true);

            var rawJson = $wrapper.attr('data-bf-calc');
            var config;
            try {
                config = JSON.parse(rawJson);
            } catch (e) {
                return;
            }

            if (!config || !config.formula) return;

            // Normalise config.
            config.decimals = (typeof config.decimals === 'number') ? Math.max(0, Math.min(10, config.decimals)) : 2;
            config.prefix   = config.prefix  || '';
            config.suffix   = config.suffix  || '';

            $wrapper.data('bfCalcConfig', config);

            var $form = $wrapper.closest('form');
            if (!$form.length) return;

            // Extract referenced field names from formula.
            var refs = [];
            var rePattern = /\{([^}]+)\}/g;
            var match;
            while ((match = rePattern.exec(config.formula)) !== null) {
                refs.push(match[1]);
            }

            // Attach change listeners to every referenced field.
            // Normalise the same way computeFormula does: prepend "boldform_" if absent.
            refs.forEach(function (fieldId) {
                var inputName = /^boldform_/.test(fieldId) ? fieldId : 'boldform_' + fieldId;
                $form.on(
                    'input change',
                    '[name="' + inputName + '"], [name="' + inputName + '[]"]',
                    function () {
                        // Recompute the whole form so chained calc references update too.
                        recomputeForm($form);
                    }
                );
            });

            // Run once immediately to show initial computed value (chains included).
            recomputeForm($form);
        });
    }

    // -------------------------------------------------------------------------
    // Bootstrap
    // -------------------------------------------------------------------------

    $(document).ready(function () {
        initCalcFields($(document));
    });

    // Re-init after AJAX-loaded forms (e.g. popup / multi-step).
    $(document).on('boldform_frontend_init boldform_step_loaded', function (e, $form) {
        initCalcFields($form ? $($form) : $(document));
    });

    // Re-compute every calculation field after a successful submit resets the
    // form (a native reset reverts the referenced inputs but fires no change
    // event, so the readonly calc display would otherwise keep its old value).
    $(document).on('boldform_form_reset', function (e, $form) {
        recomputeForm($form && $form.length ? $($form) : $(document));
    });

}(jQuery));
