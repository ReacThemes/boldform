<?php
/**
 * Extended form-template library for BoldForm.
 *
 * Provides the ready-made form templates that appear in the builder's
 * "Choose a Template" modal. Each template is a plain array whose
 * rows/columns/fields mirror the builder's internal structure, so Core's
 * applyTemplate() (assets/js/builder.js) can load it directly.
 *
 * Contract with Core's builder.js:
 *   - The array is localized as boldformBuilder.extTemplates and merged
 *     into the template list by getAllTemplateDefinitions().
 *   - Field IDs are normally omitted — normalizeField() assigns them at import.
 *     EXCEPTION: any field referenced by a `calculation` field's `calc_formula`
 *     MUST carry a stable `id`, because normalizeField() preserves a provided
 *     id (builder.js: `normalized.id = field.id ? field.id : generateId()`).
 *     That is what lets calculator templates ship a working formula out of the
 *     box — the front-end input name is `boldform_{id}` and the calc engine
 *     resolves `{id}` against it on both the client and the server.
 *   - `category` maps the template to a group in the modal. Valid keys mirror
 *     Core's tplCategories: general, business, events, hr_survey, health,
 *     education, payment, multi_step. (Core honours this via `tpl.category` —
 *     see the matching enabler in builder.js. Adding a brand-new category also
 *     needs a title entry in Core's tplCategories map.)
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Static provider for BoldForm form templates.
 */
class BoldForm_Ext_Templates {

	/**
	 * Return every Extended template, keyed by template slug.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_all() {
		return array_merge(
			self::general(),
			self::payment_and_calculation(),
			self::multi_step(),
			self::business(),
			self::events(),
			self::health(),
			self::education(),
			self::hr_and_surveys()
		);
	}

	/**
	 * General templates.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function general() {
		return array(

			// ── Contest / Giveaway Entry ───────────────────────────────────────
			'contest_entry' => array(
				'extended'         => true,
				'category'    => 'general',
				'title'       => __( 'Contest / Giveaway Entry', 'boldform' ),
				'description' => __( 'Run a contest or giveaway with entrant details and a skill-testing question.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',     'placeholder' => 'Your name',       'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'tel', 'label' => 'Phone Number', 'placeholder' => '+1 (555) 000-0000' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'How did you hear about this?',
								'placeholder' => 'Select an option',
								'options' => array( 'Social Media', 'Email', 'Friend / Referral', 'Website', 'Other' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'Skill-Testing Question: 5 + 7 = ?', 'placeholder' => 'Your answer', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'terms_conditions', 'label' => '', 'required' => true,
								'content' => 'I have read and agree to the <a href="#">Contest Rules</a> and <a href="#">Privacy Policy</a>.',
							),
						) ),
					) ),
				),
			),

		);
	}

	/**
	 * Payment & Calculation templates.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function payment_and_calculation() {
		return array(

			// ── Payment Order Form ────────────────────────────────────────────
			'payment_order' => array(
				'extended'              => true,
				'category'         => 'payment',
				'requires_modules' => array( 'payments' ),
				'title'            => __( 'Payment Order Form', 'boldform' ),
				'description' => __( 'Collect product orders with a payment item, quantity, custom amount, and order summary.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',     'placeholder' => 'Enter your name',          'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com',          'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'tel', 'label' => 'Phone Number', 'placeholder' => '+1 (555) 000-0000' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'country', 'label' => 'Country', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'product', 'label' => 'Select Product', 'required' => true,
								'product_options' => array(
									array( 'label' => 'Basic Plan',      'price' => 29.00 ),
									array( 'label' => 'Premium Plan',        'price' => 79.00 ),
									array( 'label' => 'Enterprise Plan', 'price' => 199.00 ),
								),
								'product_style' => 'radio',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'quantity', 'label' => 'Quantity', 'qty_min' => '1', 'qty_max' => '10', 'qty_default' => '1' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Billing Cycle', 'required' => true,
								'options' => array( 'Monthly', 'Quarterly', 'Annual' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'order_summary', 'label' => 'Order Summary' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'terms_conditions', 'label' => '', 'required' => true,
								'content' => 'I agree to the <a href="#">Terms & Conditions</a> and <a href="#">Privacy Policy</a>.',
							),
						) ),
					) ),
				),
			),

			// ── Donation Form ─────────────────────────────────────────────────
			'donation_form' => array(
				'extended'              => true,
				'category'         => 'payment',
				'requires_modules' => array( 'payments' ),
				'title'            => __( 'Donation Form', 'boldform' ),
				'description' => __( 'Accept donations with preset amounts or a custom amount and donor details.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'First Name', 'placeholder' => 'First name', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Last Name',  'placeholder' => 'Last name',  'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'product', 'label' => 'Donation Amount', 'required' => true,
								'product_options' => array(
									array( 'label' => '$10 — Supporter',   'price' => 10.00 ),
									array( 'label' => '$25 — Friend',      'price' => 25.00 ),
									array( 'label' => '$50 — Advocate',    'price' => 50.00 ),
									array( 'label' => '$100 — Champion',   'price' => 100.00 ),
								),
								'product_style' => 'radio',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'custom_amount', 'label' => 'Or Enter a Custom Amount',
								'amount_min' => 1.00, 'amount_max' => '', 'amount_default' => 0.00,
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Dedication (Optional)',
								'placeholder' => 'Select an option',
								'options' => array( 'In honor of someone', 'In memory of someone', 'No dedication' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'Dedication Message', 'placeholder' => 'Leave a note (optional)' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'order_summary', 'label' => 'Donation Summary' ),
						) ),
					) ),
				),
			),

			// ── Service Price Calculator ──────────────────────────────────────
			// The three numeric inputs carry stable IDs so the calculation field
			// can ship a WORKING formula out of the box:
			//   total = hours × rate × (1 − discount% / 100)
			'service_calculator' => array(
				'extended'         => true,
				'category'    => 'payment',
				'title'       => __( 'Service Price Calculator', 'boldform' ),
				'description' => __( 'Let users calculate a service price using quantity × rate with an instant total.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'Full Name', 'placeholder' => 'Your name', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Service Type', 'required' => true,
								'options' => array( 'Web Design', 'SEO Audit', 'Content Writing', 'Logo Design', 'Consulting' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'numeric', 'id' => 'svc_hours', 'label' => 'Hours Needed', 'placeholder' => '10', 'required' => true, 'min_value' => '1' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'numeric', 'id' => 'svc_rate', 'label' => 'Hourly Rate ($)', 'placeholder' => '50', 'required' => true, 'min_value' => '1' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'numeric', 'id' => 'svc_discount', 'label' => 'Discount (%)', 'placeholder' => '0', 'min_value' => '0', 'max_value' => '100' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'calculation', 'label' => 'Estimated Total',
								'calc_formula'  => '{svc_hours} * {svc_rate} * (1 - {svc_discount} / 100)',
								'calc_decimals' => 2,
								'calc_prefix'   => '$',
								'calc_suffix'   => '',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'Project Description', 'placeholder' => 'Describe what you need...' ),
						) ),
					) ),
				),
			),

			// ── Loan Repayment Calculator (simple interest) ───────────────────
			// EMI (compound) needs an exponent the formula engine does not have,
			// so this ships an honest SIMPLE-interest estimate:
			//   interest    = amount × rate% × years
			//   repayable   = amount + interest
			// Both calc fields reference only the base numeric inputs (never each
			// other) so the server-side recalculation is order-independent.
			'loan_calculator' => array(
				'extended'         => true,
				'category'    => 'payment',
				'title'       => __( 'Loan Repayment Calculator', 'boldform' ),
				'description' => __( 'Estimate simple-interest loan cost from amount, rate, and term — totals update live.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'section_break', 'label' => 'Loan Details',
								'description' => 'Enter your loan amount, annual interest rate, and term.',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'numeric', 'id' => 'loan_amount', 'label' => 'Loan Amount ($)', 'placeholder' => '10000', 'required' => true, 'min_value' => '1' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'numeric', 'id' => 'loan_rate', 'label' => 'Annual Interest Rate (%)', 'placeholder' => '7.5', 'required' => true, 'min_value' => '0' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'numeric', 'id' => 'loan_years', 'label' => 'Loan Term (years)', 'placeholder' => '5', 'required' => true, 'min_value' => '1' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'calculation', 'label' => 'Total Interest',
								'calc_formula'  => '{loan_amount} * {loan_rate} / 100 * {loan_years}',
								'calc_decimals' => 2,
								'calc_prefix'   => '$',
								'calc_suffix'   => '',
							),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'calculation', 'label' => 'Total Repayable',
								'calc_formula'  => '{loan_amount} + {loan_amount} * {loan_rate} / 100 * {loan_years}',
								'calc_decimals' => 2,
								'calc_prefix'   => '$',
								'calc_suffix'   => '',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'Your Name', 'placeholder' => 'Full name' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email', 'placeholder' => 'you@example.com' ),
						) ),
					) ),
				),
			),

			// ── Subscription Signup ───────────────────────────────────────────
			// Collects the plan choice + subscriber details. Actual recurring
			// billing is configured on the Payments module (Stripe); the template
			// just captures the selection and shows an order summary.
			'subscription_signup' => array(
				'extended'              => true,
				'category'         => 'payment',
				'requires_modules' => array( 'payments' ),
				'title'            => __( 'Subscription Signup', 'boldform' ),
				'description' => __( 'Let customers pick a subscription plan and sign up — pairs with recurring Stripe billing.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',     'placeholder' => 'Your name',       'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'product', 'label' => 'Choose Your Plan', 'required' => true,
								'product_options' => array(
									array( 'label' => 'Monthly — billed every month',    'price' => 9.00 ),
									array( 'label' => 'Quarterly — save 10%',            'price' => 24.00 ),
									array( 'label' => 'Annual — best value, save 20%',   'price' => 90.00 ),
								),
								'product_style' => 'radio',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'order_summary', 'label' => 'Plan Summary' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'terms_conditions', 'label' => '', 'required' => true,
								'content' => 'I agree to the <a href="#">Subscription Terms</a> and authorize recurring billing.',
							),
						) ),
					) ),
				),
			),

			// ── Gym Membership Signup ─────────────────────────────────────────
			'gym_membership' => array(
				'extended'              => true,
				'category'         => 'payment',
				'requires_modules' => array( 'payments' ),
				'title'            => __( 'Gym Membership Signup', 'boldform' ),
				'description'      => __( 'Sign up new members with a plan, add-ons, emergency contact, and payment.', 'boldform' ),
				'rows'             => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',     'placeholder' => 'Your name',       'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'tel', 'label' => 'Phone Number', 'placeholder' => '+1 (555) 000-0000', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'product', 'label' => 'Membership Plan', 'required' => true,
								'product_options' => array(
									array( 'label' => 'Monthly — no commitment', 'price' => 39.00 ),
									array( 'label' => 'Quarterly — save 15%',    'price' => 99.00 ),
									array( 'label' => 'Annual — best value',     'price' => 349.00 ),
								),
								'product_style' => 'radio',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'checkbox', 'label' => 'Add-ons (optional)',
								'options' => array( 'Personal Training', 'Locker Rental', 'Group Classes', 'Nutrition Plan' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'Emergency Contact Name', 'placeholder' => 'Full name' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'tel', 'label' => 'Emergency Contact Phone', 'placeholder' => '+1 (555) 000-0000' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'order_summary', 'label' => 'Membership Summary' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'terms_conditions', 'label' => '', 'required' => true,
								'content' => 'I agree to the <a href="#">Membership Agreement</a> and <a href="#">Waiver of Liability</a>.',
							),
						) ),
					) ),
				),
			),

		);
	}

	/**
	 * Multi-step templates.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function multi_step() {
		return array(

			// ── Multi-Step Registration ───────────────────────────────────────
			'multi_step_registration' => array(
				'extended'              => true,
				'category'         => 'multi_step',
				'requires_modules' => array( 'multi_page' ),
				'title'            => __( 'Multi-Step Registration', 'boldform' ),
				'description' => __( 'Three-step registration: personal info, account setup, and preferences.', 'boldform' ),
				'rows'        => array(
					// Step 1 header.
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'section_break', 'label' => 'Step 1 — Personal Information',
								'description' => 'Tell us a bit about yourself.',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'First Name', 'placeholder' => 'First name', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'Last Name', 'placeholder' => 'Last name', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'date', 'label' => 'Date of Birth', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'tel', 'label' => 'Phone Number', 'placeholder' => '+1 (555) 000-0000' ),
						) ),
					) ),
					// Page break → Step 2.
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'page_break', 'label' => 'Page Break',
								'step_title' => 'Account Setup',
								'next_text'  => 'Next: Account Setup',
								'prev_text'  => 'Back',
								'progress_style' => 'bar',
							),
						) ),
					) ),
					// Step 2.
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'section_break', 'label' => 'Step 2 — Account Setup',
								'description' => 'Create your login credentials.',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'Username', 'placeholder' => 'Choose a username', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Account Type', 'required' => true,
								'options' => array( 'Personal', 'Business', 'Non-Profit' ),
							),
						) ),
					) ),
					// Page break → Step 3.
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'page_break', 'label' => 'Page Break',
								'step_title' => 'Preferences',
								'next_text'  => 'Next: Preferences',
								'prev_text'  => 'Back',
								'progress_style' => 'bar',
							),
						) ),
					) ),
					// Step 3.
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'section_break', 'label' => 'Step 3 — Preferences',
								'description' => 'Customize your experience.',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'checkbox', 'label' => 'Interests',
								'options' => array( 'Technology', 'Design', 'Marketing', 'Finance', 'Health & Wellness' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'radio', 'label' => 'How did you hear about us?',
								'options' => array( 'Search Engine', 'Social Media', 'Friend / Referral', 'Advertisement', 'Other' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'terms_conditions', 'label' => '', 'required' => true,
								'content' => 'I agree to the <a href="#">Terms of Service</a> and <a href="#">Privacy Policy</a>.',
							),
						) ),
					) ),
				),
			),

			// ── Multi-Step Survey ─────────────────────────────────────────────
			'multi_step_survey' => array(
				'extended'              => true,
				'category'         => 'multi_step',
				'requires_modules' => array( 'multi_page' ),
				'title'            => __( 'Multi-Step Survey', 'boldform' ),
				'description' => __( 'Two-step customer satisfaction survey split across pages for better completion rates.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'section_break', 'label' => 'Part 1 — Your Experience',
								'description' => 'Help us understand your experience with our product.',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'star_rating', 'label' => 'Overall Satisfaction', 'required' => true, 'max_stars' => 5 ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'radio', 'label' => 'How likely are you to recommend us?',
								'options' => array( 'Very likely', 'Likely', 'Neutral', 'Unlikely', 'Very unlikely' ),
								'required' => true,
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'checkbox', 'label' => 'What did you enjoy most?',
								'options' => array( 'Ease of use', 'Customer support', 'Value for money', 'Features', 'Performance' ),
							),
						) ),
					) ),
					// Page break → Part 2.
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'page_break', 'label' => 'Page Break',
								'step_title'     => 'Feedback',
								'next_text'      => 'Next: Your Feedback',
								'prev_text'      => 'Back',
								'progress_style' => 'steps',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'section_break', 'label' => 'Part 2 — Your Feedback',
								'description' => 'Share your thoughts to help us improve.',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'What could we do better?', 'placeholder' => 'Your honest feedback helps us improve...' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'radio', 'label' => 'Would you use our product again?',
								'options' => array( 'Definitely yes', 'Probably yes', 'Not sure', 'Probably not', 'Definitely not' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'Name (Optional)', 'placeholder' => 'Your name' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email (Optional)', 'placeholder' => 'For follow-up' ),
						) ),
					) ),
				),
			),

			// ── Multi-Step Booking ────────────────────────────────────────────
			'multi_step_booking' => array(
				'extended'              => true,
				'category'         => 'multi_step',
				'requires_modules' => array( 'payments', 'multi_page' ),
				'title'            => __( 'Multi-Step Booking + Payment', 'boldform' ),
				'description' => __( 'Service booking with date/time selection, attendee details, and payment in three steps.', 'boldform' ),
				'rows'        => array(
					// Step 1 — Service.
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'section_break', 'label' => 'Step 1 — Choose Your Service' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'product', 'label' => 'Service', 'required' => true,
								'product_options' => array(
									array( 'label' => 'Initial Consultation — 30 min', 'price' => 49.00 ),
									array( 'label' => 'Full Session — 60 min',         'price' => 99.00 ),
									array( 'label' => 'Deep Dive — 90 min',            'price' => 149.00 ),
								),
								'product_style' => 'radio',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'date', 'label' => 'Preferred Date', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'time', 'label' => 'Preferred Time', 'required' => true ),
						) ),
					) ),
					// Page break → Step 2.
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'page_break', 'label' => 'Page Break',
								'step_title'     => 'Your Details',
								'next_text'      => 'Next: Your Details',
								'prev_text'      => 'Back',
								'progress_style' => 'bar',
							),
						) ),
					) ),
					// Step 2 — Details.
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'section_break', 'label' => 'Step 2 — Your Details' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',     'placeholder' => 'Your name',        'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com',  'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'tel', 'label' => 'Phone', 'placeholder' => '+1 (555) 000-0000' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'How did you find us?',
								'options' => array( 'Google', 'Social Media', 'Referral', 'Advertisement', 'Other' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'Notes', 'placeholder' => 'Anything we should know beforehand?' ),
						) ),
					) ),
					// Page break → Step 3.
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'page_break', 'label' => 'Page Break',
								'step_title'     => 'Payment',
								'next_text'      => 'Next: Payment',
								'prev_text'      => 'Back',
								'progress_style' => 'bar',
							),
						) ),
					) ),
					// Step 3 — Payment.
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'section_break', 'label' => 'Step 3 — Payment' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'order_summary', 'label' => 'Booking Summary' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'terms_conditions', 'label' => '', 'required' => true,
								'content' => 'I agree to the <a href="#">Booking Policy</a> and <a href="#">Cancellation Terms</a>.',
							),
						) ),
					) ),
				),
			),

		);
	}

	/**
	 * Business templates.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function business() {
		return array(

			// ── Quote / Estimate Request ──────────────────────────────────────
			'quote_request' => array(
				'extended'         => true,
				'category'    => 'business',
				'title'       => __( 'Project Quote Request', 'boldform' ),
				'description' => __( 'Let prospects describe a project and request a price quote with budget and timeline.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name', 'placeholder' => 'Your name', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'Company', 'placeholder' => 'Company name (optional)' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'tel', 'label' => 'Phone', 'placeholder' => '+1 (555) 000-0000' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Service Needed', 'required' => true,
								'options' => array( 'Web Design', 'Web Development', 'SEO / Marketing', 'Branding', 'Consulting', 'Other' ),
							),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Estimated Budget', 'required' => true,
								'options' => array( 'Under $1,000', '$1,000 – $5,000', '$5,000 – $10,000', '$10,000 – $25,000', '$25,000+' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Desired Timeline',
								'placeholder' => 'Select a timeline',
								'options' => array( 'ASAP', 'Within 1 month', '1 – 3 months', 'Flexible' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'Project Details', 'placeholder' => 'Tell us about your project, goals, and requirements...', 'required' => true ),
						) ),
					) ),
				),
			),

			// ── File Upload / Document Submission ──────────────────────────────
			'file_upload' => array(
				'extended'         => true,
				'category'    => 'business',
				'title'       => __( 'File Upload / Document Submission', 'boldform' ),
				'description' => __( 'Collect documents from users — resumes, contracts, invoices — with contact details.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',     'placeholder' => 'Your name',       'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Document Type',
								'placeholder' => 'Select a type',
								'options' => array( 'Resume / CV', 'Application', 'Invoice', 'Contract', 'Other' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'file', 'label' => 'Upload File', 'required' => true,
								'allowed_types'  => '.pdf,.doc,.docx,.jpg,.jpeg,.png',
								'max_file_size'  => '10',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'Message', 'placeholder' => 'Add any notes about your submission...' ),
						) ),
					) ),
				),
			),

			// ── Consent / Waiver Form ──────────────────────────────────────────
			// Showcases the Signature field: a legally-styled sign-off collected
			// alongside a required agreement.
			'consent_waiver' => array(
				'extended'         => true,
				'category'    => 'business',
				'title'       => __( 'Consent / Waiver Form', 'boldform' ),
				'description' => __( 'Capture agreement and a signature for waivers, consents, and release forms.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',     'placeholder' => 'Your full legal name', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com',      'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'date', 'label' => 'Date of Birth' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'tel', 'label' => 'Emergency Contact Phone', 'placeholder' => '+1 (555) 000-0000' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'section_break', 'label' => 'Agreement & Consent',
								'description' => 'Please read the terms below carefully before signing.',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'terms_conditions', 'label' => '', 'required' => true,
								'content' => 'I have read and agree to the <a href="#">Waiver &amp; Release of Liability</a>, and I confirm the information provided is accurate.',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'signature', 'label' => 'Signature', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'date', 'label' => 'Date Signed', 'required' => true ),
						) ),
					) ),
				),
			),

			// ── Real Estate Inquiry ────────────────────────────────────────────
			'real_estate_inquiry' => array(
				'extended'         => true,
				'category'    => 'business',
				'title'       => __( 'Real Estate Inquiry', 'boldform' ),
				'description' => __( 'Capture buyer/seller leads with inquiry type, property type, budget, and location.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',     'placeholder' => 'Your name',       'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'tel', 'label' => 'Phone Number', 'placeholder' => '+1 (555) 000-0000', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Inquiry Type', 'required' => true,
								'options' => array( 'Buying', 'Selling', 'Renting', 'Property Valuation' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Property Type',
								'placeholder' => 'Select a type',
								'options' => array( 'House', 'Apartment / Condo', 'Land', 'Commercial' ),
							),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Budget Range',
								'placeholder' => 'Select a range',
								'options' => array( 'Under $100k', '$100k – $300k', '$300k – $500k', '$500k – $1M', '$1M+' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'Preferred Location', 'placeholder' => 'City, neighborhood, or ZIP' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'Additional Details', 'placeholder' => 'Tell us what you are looking for...' ),
						) ),
					) ),
				),
			),

			// ── Testimonial Submission ─────────────────────────────────────────
			'testimonial_submission' => array(
				'extended'         => true,
				'category'    => 'business',
				'title'       => __( 'Testimonial Submission', 'boldform' ),
				'description' => __( 'Collect customer testimonials with a star rating, quote, and optional photo.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',     'placeholder' => 'Your name',       'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'Company / Role', 'placeholder' => 'e.g. Marketing Director, Acme Inc.' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'star_rating', 'label' => 'Your Rating', 'required' => true, 'max_stars' => 5 ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'Your Testimonial', 'placeholder' => 'Share your experience...', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'file', 'label' => 'Photo (optional)',
								'allowed_types' => '.jpg,.jpeg,.png',
								'max_file_size' => '5',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'terms_conditions', 'label' => '', 'required' => true,
								'content' => 'I consent to my testimonial and name being published on the website.',
							),
						) ),
					) ),
				),
			),

			// ── Rental Application ──────────────────────────────────────────────
			'rental_application' => array(
				'extended'         => true,
				'category'    => 'business',
				'title'       => __( 'Rental Application', 'boldform' ),
				'description' => __( 'Screen rental applicants with contact, employment, occupancy, and document upload.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',     'placeholder' => 'Your name',       'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'tel', 'label' => 'Phone Number', 'placeholder' => '+1 (555) 000-0000', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'date', 'label' => 'Desired Move-in Date', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'address', 'label' => 'Current Address' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Employment Status', 'required' => true,
								'options' => array( 'Employed', 'Self-employed', 'Student', 'Retired', 'Other' ),
							),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'numeric', 'label' => 'Monthly Income ($)', 'placeholder' => '3500', 'min_value' => '0' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'numeric', 'label' => 'Number of Occupants', 'placeholder' => '1', 'min_value' => '1' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'radio', 'label' => 'Any Pets?',
								'options' => array( 'No', 'Yes' ),
								'options_layout' => 'inline',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'file', 'label' => 'Upload Documents (ID, proof of income)',
								'allowed_types' => '.pdf,.jpg,.jpeg,.png',
								'max_file_size' => '10',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'terms_conditions', 'label' => '', 'required' => true,
								'content' => 'I certify the information provided is accurate and consent to a background/credit check.',
							),
						) ),
					) ),
				),
			),

			// ── Product Return / RMA Request ────────────────────────────────────
			'rma_request' => array(
				'extended'         => true,
				'category'    => 'business',
				'title'       => __( 'Product Return / RMA Request', 'boldform' ),
				'description' => __( 'Handle returns with order number, reason, preferred resolution, and a photo.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',     'placeholder' => 'Your name',       'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'Order Number', 'placeholder' => 'e.g. #10432', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'Product Name', 'placeholder' => 'Which product?' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Reason for Return', 'required' => true,
								'options' => array( 'Defective / damaged', 'Wrong item received', 'Not as described', 'No longer needed', 'Other' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'radio', 'label' => 'Preferred Resolution', 'required' => true,
								'options' => array( 'Refund', 'Replacement', 'Store credit' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'file', 'label' => 'Photo of the Issue (optional)',
								'allowed_types' => '.jpg,.jpeg,.png',
								'max_file_size' => '5',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'Details', 'placeholder' => 'Describe the issue...' ),
						) ),
					) ),
				),
			),

		);
	}

	/**
	 * Events & booking templates.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function events() {
		return array(

			// ── Restaurant / Table Reservation ─────────────────────────────────
			'restaurant_reservation' => array(
				'extended'         => true,
				'category'    => 'events',
				'title'       => __( 'Restaurant Reservation', 'boldform' ),
				'description' => __( 'Take table bookings with party size, date, time, and seating preferences.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',     'placeholder' => 'Your name',       'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'tel', 'label' => 'Phone Number', 'placeholder' => '+1 (555) 000-0000', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'numeric', 'label' => 'Party Size', 'placeholder' => '2', 'required' => true, 'min_value' => '1', 'max_value' => '20' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'date', 'label' => 'Reservation Date', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'time', 'label' => 'Reservation Time', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Seating Preference',
								'placeholder' => 'No preference',
								'options' => array( 'No preference', 'Indoor', 'Outdoor / Patio', 'Bar', 'Private Room' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'Special Requests', 'placeholder' => 'Allergies, celebrations, accessibility needs...' ),
						) ),
					) ),
				),
			),

			// ── Wedding RSVP ───────────────────────────────────────────────────
			'wedding_rsvp' => array(
				'extended'         => true,
				'category'    => 'events',
				'title'       => __( 'Wedding RSVP', 'boldform' ),
				'description' => __( 'Collect RSVPs with guest count, meal choice, and a note to the couple.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',     'placeholder' => 'Your name',       'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'radio', 'label' => 'Will you attend?', 'required' => true,
								'options' => array( 'Joyfully accepts', 'Regretfully declines' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'numeric', 'label' => 'Number of Guests', 'placeholder' => '1', 'min_value' => '0', 'max_value' => '10' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Meal Preference',
								'placeholder' => 'Select a meal',
								'options' => array( 'Chicken', 'Fish', 'Vegetarian', 'Vegan', 'Kids Meal' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'Song Request', 'placeholder' => 'A song to get you on the dance floor' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'Message to the Couple', 'placeholder' => 'Share your well wishes...' ),
						) ),
					) ),
				),
			),

			// ── Event Ticket Purchase ──────────────────────────────────────────
			'event_ticket' => array(
				'extended'              => true,
				'category'         => 'events',
				'requires_modules' => array( 'payments' ),
				'title'            => __( 'Event Ticket Purchase', 'boldform' ),
				'description'      => __( 'Sell event tickets with ticket tiers, quantity, and an order summary.', 'boldform' ),
				'rows'             => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',     'placeholder' => 'Your name',       'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'tel', 'label' => 'Phone Number', 'placeholder' => '+1 (555) 000-0000' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'product', 'label' => 'Ticket Type', 'required' => true,
								'product_options' => array(
									array( 'label' => 'General Admission', 'price' => 25.00 ),
									array( 'label' => 'VIP',              'price' => 75.00 ),
									array( 'label' => 'Early Bird',       'price' => 18.00 ),
								),
								'product_style' => 'radio',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'quantity', 'label' => 'Number of Tickets', 'qty_min' => '1', 'qty_max' => '10', 'qty_default' => '1' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'order_summary', 'label' => 'Order Summary' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'terms_conditions', 'label' => '', 'required' => true,
								'content' => 'I agree to the <a href="#">Event Terms</a> and <a href="#">Refund Policy</a>.',
							),
						) ),
					) ),
				),
			),

			// ── Catering Request Estimate ──────────────────────────────────────
			// Live estimate: guests × price-per-person. Both inputs carry stable
			// ids referenced by the calculation field's formula.
			'catering_estimate' => array(
				'extended'         => true,
				'category'    => 'events',
				'title'       => __( 'Catering Request Estimate', 'boldform' ),
				'description' => __( 'Request catering and see a live estimate from guest count × price per person.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',     'placeholder' => 'Your name',       'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'tel', 'label' => 'Phone', 'placeholder' => '+1 (555) 000-0000' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'date', 'label' => 'Event Date', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'numeric', 'id' => 'cater_guests', 'label' => 'Number of Guests', 'placeholder' => '50', 'required' => true, 'min_value' => '1' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'numeric', 'id' => 'cater_price', 'label' => 'Price per Person ($)', 'placeholder' => '45', 'default_value' => '45', 'min_value' => '0' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Menu Preference',
								'placeholder' => 'Select a menu',
								'options' => array( 'Buffet', 'Plated Dinner', 'Cocktail Reception', 'Family Style' ),
							),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'calculation', 'label' => 'Estimated Total',
								'calc_formula'  => '{cater_guests} * {cater_price}',
								'calc_decimals' => 2,
								'calc_prefix'   => '$',
								'calc_suffix'   => '',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'Dietary Requirements / Notes', 'placeholder' => 'Allergies, preferences, special requests...' ),
						) ),
					) ),
				),
			),

		);
	}

	/**
	 * Health & Medical templates.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function health() {
		return array(

			// ── Patient Intake / Medical History ───────────────────────────────
			// Uses the Signature field (always available) for consent-to-treatment.
			'patient_intake' => array(
				'extended'         => true,
				'category'    => 'health',
				'title'       => __( 'Patient Intake / Medical History', 'boldform' ),
				'description' => __( 'Gather patient details, medical history, and a consent signature before a visit.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'Full Name', 'placeholder' => 'Patient name', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'date', 'label' => 'Date of Birth', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'tel', 'label' => 'Phone Number', 'placeholder' => '+1 (555) 000-0000', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'checkbox', 'label' => 'Existing Conditions',
								'options' => array( 'Diabetes', 'Hypertension', 'Asthma', 'Heart Disease', 'None' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'Known Allergies', 'placeholder' => 'List any allergies, or write "None"' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'Current Medications', 'placeholder' => 'List medications and dosages' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'Emergency Contact Name', 'placeholder' => 'Full name' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'tel', 'label' => 'Emergency Contact Phone', 'placeholder' => '+1 (555) 000-0000' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'section_break', 'label' => 'Consent to Treatment',
								'description' => 'Please review and sign to confirm consent.',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'terms_conditions', 'label' => '', 'required' => true,
								'content' => 'I consent to treatment and confirm the medical information provided is accurate to the best of my knowledge.',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'signature', 'label' => 'Patient Signature', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'date', 'label' => 'Date', 'required' => true ),
						) ),
					) ),
				),
			),

		);
	}

	/**
	 * Education & Nonprofit templates.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function education() {
		return array(

			// ── Course Enrollment ──────────────────────────────────────────────
			'course_enrollment' => array(
				'extended'              => true,
				'category'         => 'education',
				'requires_modules' => array( 'payments' ),
				'title'            => __( 'Course Enrollment', 'boldform' ),
				'description'      => __( 'Enroll students in a course with plan selection, level, and an order summary.', 'boldform' ),
				'rows'             => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',     'placeholder' => 'Student name',    'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'product', 'label' => 'Select a Course', 'required' => true,
								'product_options' => array(
									array( 'label' => 'Beginner Course — 4 weeks',  'price' => 99.00 ),
									array( 'label' => 'Intermediate — 8 weeks',     'price' => 179.00 ),
									array( 'label' => 'Advanced Bootcamp — 12 weeks', 'price' => 299.00 ),
								),
								'product_style' => 'radio',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Experience Level',
								'placeholder' => 'Select level',
								'options' => array( 'Complete beginner', 'Some experience', 'Advanced' ),
							),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'tel', 'label' => 'Phone', 'placeholder' => '+1 (555) 000-0000' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'order_summary', 'label' => 'Enrollment Summary' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'terms_conditions', 'label' => '', 'required' => true,
								'content' => 'I agree to the <a href="#">Enrollment Terms</a> and <a href="#">Refund Policy</a>.',
							),
						) ),
					) ),
				),
			),

			// ── Volunteer Signup ───────────────────────────────────────────────
			'volunteer_signup' => array(
				'extended'         => true,
				'category'    => 'education',
				'title'       => __( 'Volunteer Signup', 'boldform' ),
				'description' => __( 'Recruit volunteers with areas of interest, availability, and experience.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',     'placeholder' => 'Your name',       'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'tel', 'label' => 'Phone Number', 'placeholder' => '+1 (555) 000-0000' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'checkbox', 'label' => 'Areas of Interest',
								'options' => array( 'Events', 'Fundraising', 'Administration', 'Community Outreach', 'Mentoring' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'checkbox', 'label' => 'Availability',
								'options' => array( 'Weekday mornings', 'Weekday evenings', 'Weekends' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'Relevant Experience', 'placeholder' => 'Tell us about any relevant experience...' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'terms_conditions', 'label' => '', 'required' => true,
								'content' => 'I agree to be contacted about volunteer opportunities.',
							),
						) ),
					) ),
				),
			),

			// ── Petition / Signature Drive ─────────────────────────────────────
			'petition' => array(
				'extended'         => true,
				'category'    => 'education',
				'title'       => __( 'Petition / Signature Drive', 'boldform' ),
				'description' => __( 'Gather supporters with a name, location, comment, and a signature.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',     'placeholder' => 'Your name',       'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email Address', 'placeholder' => 'you@example.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'City / Location', 'placeholder' => 'Where are you signing from?' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'Why do you support this?', 'placeholder' => 'Add a comment (optional)' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'terms_conditions', 'label' => '', 'required' => true,
								'content' => 'I support this petition and consent to my name being counted.',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'signature', 'label' => 'Signature', 'required' => true ),
						) ),
					) ),
				),
			),

		);
	}

	/**
	 * HR & Survey templates.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function hr_and_surveys() {
		return array(

			// ── Time-Off / Leave Request ──────────────────────────────────────
			// Pairs naturally with the Entry Approval Workflow module: a manager
			// reviews and approves each request before it is finalised.
			'time_off_request' => array(
				'extended'         => true,
				'category'    => 'hr_survey',
				'title'       => __( 'Time-Off / Leave Request', 'boldform' ),
				'description' => __( 'Employees request leave with dates and reason — ideal with the Entry Approval workflow.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Employee Name', 'placeholder' => 'Full name', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Work Email', 'placeholder' => 'you@company.com', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Department',
								'placeholder' => 'Select department',
								'options' => array( 'Engineering', 'Design', 'Marketing', 'Sales', 'Support', 'Operations', 'HR', 'Finance' ),
							),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'select', 'label' => 'Leave Type', 'required' => true,
								'options' => array( 'Vacation', 'Sick Leave', 'Personal', 'Bereavement', 'Unpaid Leave' ),
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'date', 'label' => 'Start Date', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'date', 'label' => 'End Date', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'numeric', 'label' => 'Total Days', 'placeholder' => '5', 'min_value' => '1' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Manager Email', 'placeholder' => 'manager@company.com' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'Reason / Notes', 'placeholder' => 'Add any details your manager should know...' ),
						) ),
					) ),
				),
			),

			// ── Employee Onboarding ────────────────────────────────────────────
			// Combines a file upload (documents) and a signature (policy sign-off);
			// both fields are always available (not toggleable), so no notice.
			'employee_onboarding' => array(
				'extended'         => true,
				'category'    => 'hr_survey',
				'title'       => __( 'Employee Onboarding', 'boldform' ),
				'description' => __( 'Onboard new hires: personal details, documents upload, and a policy sign-off signature.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text',  'label' => 'Full Name',   'placeholder' => 'Your name',        'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Work Email',  'placeholder' => 'you@company.com',  'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'Job Title', 'placeholder' => 'Position', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'date', 'label' => 'Start Date', 'required' => true ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'address', 'label' => 'Home Address' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'file', 'label' => 'Upload Documents (ID, signed contract)',
								'allowed_types' => '.pdf,.jpg,.jpeg,.png',
								'max_file_size' => '10',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'Emergency Contact Name', 'placeholder' => 'Full name' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'tel', 'label' => 'Emergency Contact Phone', 'placeholder' => '+1 (555) 000-0000' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'section_break', 'label' => 'Policies & Agreement',
								'description' => 'Please review and sign to complete onboarding.',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'terms_conditions', 'label' => '', 'required' => true,
								'content' => 'I acknowledge that I have read and agree to the <a href="#">Employee Handbook</a> and company policies.',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'signature', 'label' => 'Signature', 'required' => true ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'date', 'label' => 'Date', 'required' => true ),
						) ),
					) ),
				),
			),

			// ── NPS Feedback Survey ─────────────────────────────────────────────
			// Showcases the always-on NPS Rating field (0–10 recommend scale).
			'nps_survey' => array(
				'extended'         => true,
				'category'    => 'hr_survey',
				'title'       => __( 'NPS Feedback Survey', 'boldform' ),
				'description' => __( 'Measure loyalty with a Net Promoter Score question and follow-up feedback.', 'boldform' ),
				'rows'        => array(
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'nps', 'label' => 'How likely are you to recommend us to a friend or colleague?', 'required' => true,
								'nps_low_label'  => 'Not at all likely',
								'nps_high_label' => 'Extremely likely',
							),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'What is the primary reason for your score?', 'placeholder' => 'Tell us why...' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '100%', 'fields' => array(
							array( 'type' => 'textarea', 'label' => 'What could we do to improve?', 'placeholder' => 'Your suggestions...' ),
						) ),
					) ),
					array( 'columns' => array(
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'text', 'label' => 'Name (optional)', 'placeholder' => 'Your name' ),
						) ),
						array( 'width' => '50%', 'fields' => array(
							array( 'type' => 'email', 'label' => 'Email (optional)', 'placeholder' => 'For follow-up' ),
						) ),
					) ),
				),
			),

		);
	}
}
