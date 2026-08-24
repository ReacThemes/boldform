<?php
/**
 * Calculation field module for BoldForm.
 *
 * Registers the `calculation` field type which displays a live-computed value
 * derived from a user-defined formula that references other form fields by ID.
 *
 * Formula syntax (safe subset, no eval):
 *   {field_id} + {other_id} * 2 - {third_id} / 4
 *
 * Supported operators: + - * /
 * Supported operands : {field_id} references, numeric literals
 * Grouping          : ( )  parentheses for precedence
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Calculation field module.
 */
class BoldForm_Ext_Calculation implements BoldForm_Ext_Module_Interface {

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * Allowed operators (character whitelist for formula validation).
	 */
	const ALLOWED_CHARS = '/^[\d\s\+\-\*\/\(\)\.\{\}a-z0-9_]+$/i';

	/**
	 * Maximum formula length (characters).
	 */
	const MAX_FORMULA_LENGTH = 500;

	/**
	 * Constructor.
	 *
	 * @param BoldForm_Ext $ext Extended singleton.
	 */
	public function __construct( $ext ) {
		$this->ext = $ext;
	}

	/**
	 * Whether the calculation module is active.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return $this->ext->is_module_enabled( 'calculation' );
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ) {
		// Enqueue builder assets (formula UI panel).
		$loader->add_action( 'boldform_builder_enqueue_assets', $this, 'enqueue_builder_assets' );

		// Enqueue frontend assets (live calculation engine).
		$loader->add_action( 'wp_enqueue_scripts',      $this, 'maybe_enqueue_frontend_assets' );
		$loader->add_filter( 'boldform_form_output',    $this, 'enqueue_for_rendered_form', 5, 4 );
		$loader->add_action( 'boldform_preview_enqueue_assets', $this, 'enqueue_frontend_assets' );

		// Re-calculate on the server after validation (security layer).
		$loader->add_filter( 'boldform_submission_request', $this, 'recalculate_server_side', 20, 3 );

		// AJAX: validate formula from builder.
		$loader->add_action( 'wp_ajax_boldform_validate_formula', $this, 'ajax_validate_formula' );
	}

	// =========================================================================
	// Builder assets
	// =========================================================================

	/**
	 * Enqueue builder-side JS + CSS for the formula editor panel.
	 *
	 * @return void
	 */
	public function enqueue_builder_assets() {
		$base = BOLDFORM_EXT_URL . 'modules/calculation/assets/';
		$ver  = BOLDFORM_EXT_VERSION;

		// Only the builder CSS is needed: Core's builder.js renders and wires the
		// calculation formula editor (.bfcp-* controls) itself, so there is no Extended
		// builder JS to enqueue.
		wp_enqueue_style(
			'boldform-ext-calculation-builder',
			$base . 'calculation-builder.css',
			array(),
			$ver
		);
	}

	// =========================================================================
	// Frontend assets
	// =========================================================================

	/**
	 * Enqueues on `wp_enqueue_scripts`, but only if this page is expected to show
	 * a form.
	 *
	 * This file used to load on every page of the site, form or not. The early
	 * check answers the question from the post WordPress already queried; where it
	 * cannot tell, `enqueue_for_rendered_form()` catches the form as it renders.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public function maybe_enqueue_frontend_assets() {
		if ( function_exists( 'boldform_ext_page_may_have_form' ) && ! boldform_ext_page_may_have_form() ) {
			return;
		}

		$this->enqueue_frontend_assets();
	}

	/**
	 * Enqueues while a form containing a calculation field is being rendered.
	 *
	 * Hooked to `boldform_form_output`; returns the HTML untouched. This is the
	 * fallback for a form printed by a theme template, which the early check above
	 * cannot see. The engine is a footer script either way, so nothing about the
	 * rendered result changes.
	 *
	 * @since 1.1.6
	 *
	 * @param string      $html        Rendered form HTML.
	 * @param int         $form_id     Form ID.
	 * @param object|null $form_record Form DB row.
	 * @param array       $settings    Form settings.
	 * @return string
	 */
	public function enqueue_for_rendered_form( $html, $form_id = 0, $form_record = null, $settings = array() ) {
		if ( false !== strpos( (string) $html, 'data-bf-calc' ) ) {
			$this->enqueue_frontend_assets();
		}

		return $html;
	}

	/**
	 * Enqueue frontend JS that drives live calculation.
	 *
	 * @return void
	 */
	public function enqueue_frontend_assets() {
		$base = BOLDFORM_EXT_URL . 'modules/calculation/assets/';
		$ver  = BOLDFORM_EXT_VERSION;

		wp_enqueue_script(
			'boldform-ext-calculation-frontend',
			$base . 'calculation-frontend.js',
			array( 'jquery', 'boldform-frontend' ),
			$ver,
			true
		);
	}

	// =========================================================================
	// Server-side recalculation (security)
	// =========================================================================

	/**
	 * Re-evaluate every calculation field on the server before the entry is
	 * validated and saved.
	 *
	 * This prevents a tampered submission from overriding the computed value with
	 * an arbitrary number (e.g. changing a price total).
	 *
	 * Flow:
	 *   1. Find all `calculation` fields in the form definition.
	 *   2. For each, parse the formula, substitute sibling field values from
	 *      `$request`, evaluate the expression.
	 *   3. Overwrite `$request['boldform_{id}']` with the server-computed value.
	 *
	 * @param array<string, mixed>             $request  Raw POST payload.
	 * @param int                              $form_id  Form ID.
	 * @param array<int, array<string, mixed>> $fields   Flattened field definitions.
	 * @return array<string, mixed>  Modified request.
	 */
	public function recalculate_server_side( $request, $form_id, $fields ) {
		foreach ( $fields as $field ) {
			if ( 'calculation' !== ( $field['type'] ?? '' ) ) {
				continue;
			}

			$field_id = isset( $field['id'] ) ? sanitize_key( (string) $field['id'] ) : '';
			$formula  = isset( $field['calc_formula'] ) ? (string) $field['calc_formula'] : '';

			if ( '' === $field_id || '' === $formula ) {
				continue;
			}

			$computed = $this->evaluate_formula( $formula, $fields, $request );

			if ( null === $computed ) {
				// Invalid formula or missing dependency — zero out rather than let
				// arbitrary user value through.
				$request[ 'boldform_' . $field_id ] = '0';
				continue;
			}

			$decimals = isset( $field['calc_decimals'] ) ? max( 0, min( 10, (int) $field['calc_decimals'] ) ) : 2;
			$request[ 'boldform_' . $field_id ] = number_format( $computed, $decimals, '.', '' );
		}

		return $request;
	}

	// =========================================================================
	// Formula engine
	// =========================================================================

	/**
	 * Evaluate a formula string against current field values.
	 *
	 * Algorithm (no eval / no exec):
	 *   1. Validate formula against character whitelist.
	 *   2. Replace {field_id} tokens with their numeric values from $request.
	 *   3. Tokenize the resulting numeric expression.
	 *   4. Parse with a recursive-descent parser (PEMDAS-aware).
	 *   5. Return the computed float or null on error.
	 *
	 * @param string                           $formula  Raw formula, e.g. "{price} * {qty} - 5".
	 * @param array<int, array<string, mixed>> $fields   All form field definitions.
	 * @param array<string, mixed>             $request  Submitted request values.
	 * @return float|null  Computed result or null on error.
	 */
	public function evaluate_formula( $formula, $fields, $request ) {
		$formula = trim( $formula );

		if ( '' === $formula ) {
			return null;
		}

		// Length guard.
		if ( strlen( $formula ) > self::MAX_FORMULA_LENGTH ) {
			return null;
		}

		// Character whitelist: digits, whitespace, operators, parens, dot, braces, lowercase/digits (field IDs).
		if ( ! preg_match( self::ALLOWED_CHARS, $formula ) ) {
			return null;
		}

		// Build a lookup: field_id => numeric value from $request.
		$field_map = array();
		foreach ( $fields as $field ) {
			$fid  = isset( $field['id'] ) ? sanitize_key( (string) $field['id'] ) : '';
			$key  = 'boldform_' . $fid;
			$raw  = isset( $request[ $key ] ) ? $request[ $key ] : '0';
			$field_map[ $fid ] = is_numeric( $raw ) ? (float) $raw : 0.0;
		}

		// Replace {field_id} tokens with their numeric values.
		// Handles both {field_abc123} and {boldform_field_abc123} — strip the
		// "boldform_" prefix when present so either syntax resolves correctly.
		$expression = preg_replace_callback(
			'/\{([a-z0-9_]+)\}/i',
			function ( $matches ) use ( $field_map ) {
				$id = strtolower( $matches[1] );
				// Strip leading "boldform_" prefix if stored that way.
				if ( strpos( $id, 'boldform_' ) === 0 ) {
					$id = substr( $id, strlen( 'boldform_' ) );
				}
				return isset( $field_map[ $id ] ) ? (string) $field_map[ $id ] : '0';
			},
			$formula
		);

		// After substitution only numeric expressions should remain.
		// Second whitelist check (no braces allowed now).
		if ( ! preg_match( '/^[\d\s\+\-\*\/\(\)\.]+$/', $expression ) ) {
			return null;
		}

		// Tokenize and parse the numeric expression.
		try {
			$tokens = $this->tokenize( $expression );
			$pos    = 0;
			$result = $this->parse_expression( $tokens, $pos );
			return $result;
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * Tokenize a numeric expression string into an array of tokens.
	 *
	 * Token types: NUM (float), OP (+ - * /), LPAREN, RPAREN.
	 *
	 * @param string $expr Clean numeric expression.
	 * @return array<int, array{type:string,value:string|float}>
	 * @throws Exception On unrecognized characters.
	 */
	private function tokenize( $expr ) {
		$tokens = array();
		$len    = strlen( $expr );
		$i      = 0;

		while ( $i < $len ) {
			$ch = $expr[ $i ];

			// Skip whitespace.
			if ( ' ' === $ch || "\t" === $ch ) {
				$i++;
				continue;
			}

			// Number (integer or decimal).
			if ( ctype_digit( $ch ) || '.' === $ch ) {
				$num = '';
				while ( $i < $len && ( ctype_digit( $expr[ $i ] ) || '.' === $expr[ $i ] ) ) {
					$num .= $expr[ $i++ ];
				}
				$tokens[] = array( 'type' => 'NUM', 'value' => (float) $num );
				continue;
			}

			// Operators.
			if ( in_array( $ch, array( '+', '-', '*', '/' ), true ) ) {
				$tokens[] = array( 'type' => 'OP', 'value' => $ch );
				$i++;
				continue;
			}

			// Parentheses.
			if ( '(' === $ch ) {
				$tokens[] = array( 'type' => 'LPAREN', 'value' => '(' );
				$i++;
				continue;
			}
			if ( ')' === $ch ) {
				$tokens[] = array( 'type' => 'RPAREN', 'value' => ')' );
				$i++;
				continue;
			}

			throw new Exception( 'Unexpected character: ' . esc_html( $ch ) );
		}

		return $tokens;
	}

	/**
	 * Recursive-descent expression parser — handles PEMDAS correctly.
	 *
	 * Grammar:
	 *   expression := term ( ('+' | '-') term )*
	 *   term       := factor ( ('*' | '/') factor )*
	 *   factor     := '-' factor | NUM | '(' expression ')'
	 *
	 * @param array<int, array{type:string,value:string|float}> $tokens Tokens.
	 * @param int                                               &$pos   Current position (by reference).
	 * @return float
	 * @throws Exception On syntax errors or division by zero.
	 */
	private function parse_expression( $tokens, &$pos ) {
		$left = $this->parse_term( $tokens, $pos );

		while ( $pos < count( $tokens ) && 'OP' === $tokens[ $pos ]['type']
			&& in_array( $tokens[ $pos ]['value'], array( '+', '-' ), true ) ) {
			$op    = $tokens[ $pos++ ]['value'];
			$right = $this->parse_term( $tokens, $pos );
			if ( '+' === $op ) {
				$left += $right;
			} else {
				$left -= $right;
			}
		}

		return $left;
	}

	/**
	 * Parse a multiplication / division term.
	 *
	 * @param array<int, mixed> $tokens Tokens.
	 * @param int              &$pos   Current position.
	 * @return float
	 * @throws Exception On division by zero.
	 */
	private function parse_term( $tokens, &$pos ) {
		$left = $this->parse_factor( $tokens, $pos );

		while ( $pos < count( $tokens ) && 'OP' === $tokens[ $pos ]['type']
			&& in_array( $tokens[ $pos ]['value'], array( '*', '/' ), true ) ) {
			$op    = $tokens[ $pos++ ]['value'];
			$right = $this->parse_factor( $tokens, $pos );
			if ( '/' === $op ) {
				if ( 0.0 === (float) $right ) {
					throw new Exception( 'Division by zero.' );
				}
				$left /= $right;
			} else {
				$left *= $right;
			}
		}

		return $left;
	}

	/**
	 * Parse a factor: number, unary minus, or parenthesised sub-expression.
	 *
	 * @param array<int, mixed> $tokens Tokens.
	 * @param int              &$pos   Current position.
	 * @return float
	 * @throws Exception On unexpected token.
	 */
	private function parse_factor( $tokens, &$pos ) {
		if ( $pos >= count( $tokens ) ) {
			throw new Exception( 'Unexpected end of expression.' );
		}

		$token = $tokens[ $pos ];

		// Unary minus.
		if ( 'OP' === $token['type'] && '-' === $token['value'] ) {
			$pos++;
			return -$this->parse_factor( $tokens, $pos );
		}

		// Parenthesised sub-expression.
		if ( 'LPAREN' === $token['type'] ) {
			$pos++; // Consume '('.
			$val = $this->parse_expression( $tokens, $pos );
			if ( $pos >= count( $tokens ) || 'RPAREN' !== $tokens[ $pos ]['type'] ) {
				throw new Exception( 'Missing closing parenthesis.' );
			}
			$pos++; // Consume ')'.
			return $val;
		}

		// Numeric literal.
		if ( 'NUM' === $token['type'] ) {
			$pos++;
			return (float) $token['value'];
		}

		throw new Exception( 'Unexpected token: ' . esc_html( $token['value'] ) );
	}

	// =========================================================================
	// Formula validation (used by AJAX endpoint for builder-side feedback)
	// =========================================================================

	/**
	 * Validate a formula string.
	 *
	 * Returns an array with:
	 *   - 'valid' (bool)
	 *   - 'error' (string) — empty when valid
	 *
	 * @param string $formula Raw formula from the builder.
	 * @return array{valid: bool, error: string}
	 */
	public function validate_formula( $formula ) {
		$formula = trim( $formula );

		if ( '' === $formula ) {
			return array( 'valid' => false, 'error' => __( 'Formula is empty.', 'boldform' ) );
		}

		if ( strlen( $formula ) > self::MAX_FORMULA_LENGTH ) {
			return array( 'valid' => false, 'error' => __( 'Formula is too long.', 'boldform' ) );
		}

		if ( ! preg_match( self::ALLOWED_CHARS, $formula ) ) {
			return array( 'valid' => false, 'error' => __( 'Formula contains unsupported characters.', 'boldform' ) );
		}

		// Check balanced parentheses.
		$depth = 0;
		for ( $i = 0; $i < strlen( $formula ); $i++ ) {
			if ( '(' === $formula[ $i ] ) $depth++;
			if ( ')' === $formula[ $i ] ) $depth--;
			if ( $depth < 0 ) {
				return array( 'valid' => false, 'error' => __( 'Unmatched closing parenthesis.', 'boldform' ) );
			}
		}
		if ( $depth !== 0 ) {
			return array( 'valid' => false, 'error' => __( 'Unmatched opening parenthesis.', 'boldform' ) );
		}

		// Dry-run against dummy values to catch parse errors.
		$dummy   = preg_replace( '/\{[a-z0-9_]+\}/i', '1', $formula );
		$cleaned = preg_replace( '/[^0-9\+\-\*\/\(\)\.\s]/', '', $dummy );
		try {
			$tokens = $this->tokenize( $cleaned );
			$pos    = 0;
			$this->parse_expression( $tokens, $pos );
			if ( $pos !== count( $tokens ) ) {
				return array( 'valid' => false, 'error' => __( 'Unexpected token after expression.', 'boldform' ) );
			}
		} catch ( Exception $e ) {
			return array( 'valid' => false, 'error' => $e->getMessage() );
		}

		return array( 'valid' => true, 'error' => '' );
	}

	/**
	 * AJAX handler: validate formula from builder.
	 *
	 * @return void
	 */
	public function ajax_validate_formula() {
		check_ajax_referer( 'boldform_save_form', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Forbidden' ), 403 );
		}

		$formula = isset( $_POST['formula'] ) ? sanitize_textarea_field( wp_unslash( $_POST['formula'] ) ) : '';
		wp_send_json_success( $this->validate_formula( $formula ) );
	}
}
