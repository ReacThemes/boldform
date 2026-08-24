<?php
/**
 * Extended settings page view.
 *
 * Mirrors the BoldForm settings page structure (topbar + sidebar +
 * content cards) so the two pages share one design language. Layout classes
 * (.boldform-settings-wrap, .boldform-card, .boldform-field-row, .boldform-toggle,
 * .boldform-captcha-card, .boldform-submit-area) come from Core's settings.css,
 * which is enqueued alongside this page.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$ext         = boldform_ext();
$payment     = BoldForm_Ext_Payment_Settings::get();
$currencies  = BoldForm_Ext_Payment_Settings::get_currencies();
$gateway     = $payment['payment_gateway'];
/** Registered gateways, in selector order, and which of them are switched on. */
$bfp_gateways        = BoldForm_Ext_Payment_Gateway_Registry::instance()->all();
$bfp_enabled_gateways = isset( $payment['enabled_gateways'] ) && is_array( $payment['enabled_gateways'] ) ? $payment['enabled_gateways'] : array();
$akismet_key = (string) get_option( 'boldform_ext_akismet_key', '' );

/** Dashicon per feature module. */
// A distinct, meaningful dashicon per feature module (grouped to match
// get_feature_modules()). Every key must be present so none falls through to
// the generic 'dashicons-yes' checkmark fallback below. All slugs are real
// dashicons available in WP >= 6.1 (Extended requires 6.5).
$module_icons = array(
	// Build the form.
	'multi_page'     => 'dashicons-feedback',
	'payments'       => 'dashicons-money-alt',
	'color_picker'   => 'dashicons-color-picker',
	// Protect the form.
	'form_locking'   => 'dashicons-lock',
	'akismet'        => 'dashicons-shield-alt',
	'entry_limit'    => 'dashicons-dashboard',
	// Visitor experience.
	'auto_populate'  => 'dashicons-edit-page',
	'draft_autosave' => 'dashicons-backup',
	'save_resume'    => 'dashicons-admin-links',
	// Delivery.
	'custom_confirmation' => 'dashicons-format-status',
	'custom_email'   => 'dashicons-email-alt',
	'pdf_attachment' => 'dashicons-media-document',
	'email_routing'  => 'dashicons-networking',
	'webhooks'       => 'dashicons-external',
	'integrations'   => 'dashicons-randomize',
	// Entry management.
	'entry_approval' => 'dashicons-yes-alt',
	'entry_editing'  => 'dashicons-edit',
	'entry_notes'    => 'dashicons-admin-comments',
	'entry_import'   => 'dashicons-database-import',
	'entry_export'   => 'dashicons-media-spreadsheet',
	// Reporting.
	'analytics'      => 'dashicons-chart-bar',
);

/** Sidebar sections. The active one is driven by the ?tab= query arg (like Core),
 * so a refresh or bookmark restores the exact tab. Every section still renders in
 * the DOM (non-active ones hidden) because this is one shared form — hiding, not
 * removing, keeps all fields submitting together. */
$sections = array(
	'features' => array( 'label' => __( 'Features', 'boldform' ), 'icon' => 'dashicons-admin-plugins' ),
	'payments' => array( 'label' => __( 'Payments', 'boldform' ), 'icon' => 'dashicons-money-alt' ),
	'data'     => array( 'label' => __( 'Data', 'boldform' ), 'icon' => 'dashicons-database' ),
);

$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'features'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
if ( ! isset( $sections[ $active_tab ] ) ) {
	$active_tab = 'features';
}

/**
 * Topbar nav. Kept byte-for-byte in step with Core's canonical list in
 * BoldForm_Admin::render_admin_topbar() (that method is private, so the
 * item set is replicated here rather than called). If Core's list changes,
 * update this array too so the Extended page's nav never diverges from the rest of
 * the product.
 */
$nav_items = array(
	array( 'slug' => 'boldform', 'label' => __( 'Forms', 'boldform' ), 'icon' => 'dashicons-feedback', 'brand' => true, 'url' => admin_url( 'admin.php?page=boldform' ) ),
	array( 'slug' => 'boldform-entries', 'label' => __( 'Entries', 'boldform' ), 'icon' => 'dashicons-email-alt', 'url' => admin_url( 'admin.php?page=boldform-entries' ) ),
	array( 'slug' => 'boldform-reports', 'label' => __( 'Reports', 'boldform' ), 'icon' => 'dashicons-chart-bar', 'url' => admin_url( 'admin.php?page=boldform-reports' ) ),
	array( 'slug' => 'boldform-integrations', 'label' => __( 'Integrations', 'boldform' ), 'icon' => 'dashicons-randomize', 'url' => admin_url( 'admin.php?page=boldform-integrations' ) ),
	array( 'slug' => 'boldform-settings', 'label' => __( 'Settings', 'boldform' ), 'icon' => 'dashicons-admin-generic', 'url' => admin_url( 'admin.php?page=boldform-settings' ) ),
	array( 'slug' => 'boldform-settings#smtp', 'label' => __( 'SMTP', 'boldform' ), 'icon' => 'dashicons-email', 'url' => admin_url( 'admin.php?page=boldform-settings&tab=smtp' ) ),
	array( 'slug' => 'boldform-settings#tools', 'label' => __( 'Tools', 'boldform' ), 'icon' => 'dashicons-admin-tools', 'url' => admin_url( 'admin.php?page=boldform-settings&tab=tools' ) ),
	array(
		'slug'     => 'boldform-docs',
		'label'    => __( 'Documentation', 'boldform' ),
		'icon'     => 'dashicons-book',
		'url'      => 'https://documentation.themewant.com/docs/boldform-user-guide/',
		'external' => true,
		'children' => array(
			array( 'label' => __( 'User Documentation', 'boldform' ), 'icon' => 'dashicons-admin-users', 'url' => 'https://documentation.themewant.com/docs/boldform-user-guide/', 'external' => true ),
			array( 'label' => __( 'Admin Documentation', 'boldform' ), 'icon' => 'dashicons-admin-tools', 'url' => 'https://documentation.themewant.com/docs/bold-form-developer-guide/', 'external' => true ),
		),
	),
);
$nav_items = apply_filters( 'boldform_admin_topbar_items', $nav_items, 'boldform-advanced' );
?>

<div class="boldform-admin-topbar">
	<div class="boldform-admin-topbar__brand">
		<?php if ( function_exists( 'boldform_brand_icon' ) ) : ?>
			<?php boldform_brand_icon( array( 'class' => 'dashicons boldform-brand-icon' ) ); ?>
		<?php else : ?>
			<span class="dashicons dashicons-feedback"></span>
		<?php endif; ?>
		<span class="boldform-admin-topbar__name"><?php esc_html_e( 'BoldForm', 'boldform' ); ?></span>
		<?php // Show the core (Core) version so the persistent bar keeps one stable identity across every page; the Extended version is surfaced on the page heading below. ?>
		<span class="boldform-admin-topbar__version"><?php echo esc_html( defined( 'BOLDFORM_VERSION' ) ? BOLDFORM_VERSION : ( defined( 'BOLDFORM_EXT_VERSION' ) ? BOLDFORM_EXT_VERSION : '' ) ); ?></span>
	</div>
	<nav class="boldform-admin-topbar__nav">
		<?php foreach ( $nav_items as $item ) : ?>
			<?php
			$is_active   = isset( $item['slug'] ) && 'boldform-advanced' === $item['slug'];
			$target_attr = ! empty( $item['external'] ) ? ' target="_blank" rel="noopener noreferrer"' : '';
			?>
			<?php if ( ! empty( $item['children'] ) ) : ?>
				<div class="boldform-admin-topbar__item boldform-admin-topbar__item--has-children">
					<a href="<?php echo esc_url( $item['url'] ); ?>" class="boldform-admin-topbar__link<?php echo $is_active ? ' is-active' : ''; ?>" aria-haspopup="true"<?php echo $target_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static attribute string. ?>>
						<span class="dashicons <?php echo esc_attr( $item['icon'] ?? 'dashicons-marker' ); ?>"></span>
						<?php echo esc_html( $item['label'] ); ?>
						<span class="dashicons dashicons-arrow-down-alt2 boldform-admin-topbar__caret"></span>
					</a>
					<div class="boldform-admin-topbar__dropdown" role="menu">
						<?php foreach ( $item['children'] as $child ) : ?>
							<?php $child_target = ! empty( $child['external'] ) ? ' target="_blank" rel="noopener noreferrer"' : ''; ?>
							<a href="<?php echo esc_url( $child['url'] ); ?>" class="boldform-admin-topbar__dropdown-link" role="menuitem"<?php echo $child_target; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static attribute string. ?>>
								<?php if ( ! empty( $child['icon'] ) ) : ?>
									<span class="dashicons <?php echo esc_attr( $child['icon'] ); ?>"></span>
								<?php endif; ?>
								<?php echo esc_html( $child['label'] ); ?>
							</a>
						<?php endforeach; ?>
					</div>
				</div>
			<?php else : ?>
				<a href="<?php echo esc_url( $item['url'] ); ?>" class="boldform-admin-topbar__link<?php echo $is_active ? ' is-active' : ''; ?>"<?php echo $target_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static attribute string. ?>>
					<?php if ( ! empty( $item['brand'] ) && function_exists( 'boldform_brand_icon' ) ) : ?>
						<?php boldform_brand_icon( array( 'class' => 'dashicons boldform-brand-icon' ) ); ?>
					<?php else : ?>
						<span class="dashicons <?php echo esc_attr( $item['icon'] ?? 'dashicons-marker' ); ?>"></span>
					<?php endif; ?>
					<?php echo esc_html( $item['label'] ); ?>
				</a>
			<?php endif; ?>
		<?php endforeach; ?>
	</nav>
</div>

<div class="wrap boldform-ext-settings">
	<hr class="wp-header-end">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'BoldForm Advanced Settings', 'boldform' ); ?></h1>
	<?php if ( defined( 'BOLDFORM_EXT_VERSION' ) ) : ?>
		<?php // The Extended version lives here (not in the shared topbar badge, which stays on the core version for a consistent bar across every page). ?>
		<span class="boldform-ext-pill is-neutral boldform-ext-heading-version">
			<?php
			/* translators: %s: BoldForm version number. */
			echo esc_html( sprintf( __( 'Version %s', 'boldform' ), BOLDFORM_EXT_VERSION ) );
			?>
		</span>
	<?php endif; ?>

	<?php if ( isset( $_GET['boldform_ext_saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
		<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved successfully.', 'boldform' ); ?></p></div>
	<?php endif; ?>

	<div class="boldform-settings-wrap">

		<nav class="boldform-settings-sidebar">
			<?php foreach ( $sections as $sec_key => $sec ) : ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=boldform-advanced&tab=' . $sec_key ) ); ?>" class="boldform-nav-item<?php echo $sec_key === $active_tab ? ' is-active' : ''; ?>">
					<span class="dashicons <?php echo esc_attr( $sec['icon'] ); ?>"></span>
					<?php echo esc_html( $sec['label'] ); ?>
				</a>
			<?php endforeach; ?>
		</nav>

		<div class="boldform-settings-content">
			<h2><?php esc_html_e( 'Advanced', 'boldform' ); ?></h2>
			<p class="boldform-tab-description"><?php esc_html_e( 'Turn premium features on or off and configure payment gateways. Changes apply to all forms.', 'boldform' ); ?></p>

			<form method="post">
				<?php wp_nonce_field( 'boldform_ext_save_settings', 'boldform_ext_settings_nonce' ); ?>
				<input type="hidden" name="bfp_tab" value="<?php echo esc_attr( $active_tab ); ?>">

				<!-- Features -->
				<div class="boldform-card" id="bfp-features"<?php echo 'features' === $active_tab ? '' : ' hidden'; ?>>
					<h3><?php esc_html_e( 'Features', 'boldform' ); ?></h3>
					<p class="boldform-tab-description"><?php esc_html_e( 'Turn premium modules on or off. Disabled modules add nothing to your forms.', 'boldform' ); ?></p>
					<?php foreach ( $ext->get_feature_modules() as $module_key => $module ) : ?>
						<?php $on = $ext->is_module_enabled( $module_key ); ?>
						<div class="boldform-field-row boldform-ext-feature<?php echo $on ? ' is-on' : ''; ?>">
							<div class="boldform-field-label">
								<span class="dashicons <?php echo esc_attr( $module_icons[ $module_key ] ?? 'dashicons-yes' ); ?>"></span>
								<?php echo esc_html( $module['label'] ); ?>
							</div>
							<div class="boldform-field-control">
								<label class="boldform-toggle">
									<?php
									// Standard checkbox + hidden-fallback pair: the hidden field carries the
									// value used whenever the checkbox itself does not POST. Every toggle is
									// always editable here, so the fallback is always "0" — an unchecked
									// checkbox correctly overrides nothing, and the live checkbox carries the
									// user's choice.
									$hidden_value = '0';
									?>
									<input type="hidden" name="boldform_ext_module_<?php echo esc_attr( $module_key ); ?>" value="<?php echo esc_attr( $hidden_value ); ?>">
									<?php
									// data-bfp-module-toggle is the hook JS uses, never the name: the
									// hidden field above shares that name and comes first, so a
									// name-based selector returns the wrong element. The attribute is on
									// the checkbox alone, so the collision cannot be reintroduced.
									?>
									<input type="checkbox" name="boldform_ext_module_<?php echo esc_attr( $module_key ); ?>" value="1" data-bfp-module-toggle="<?php echo esc_attr( $module_key ); ?>" <?php checked( $on, true ); ?>>
									<span><?php echo esc_html( $module['description'] ); ?></span>
								</label>
							</div>
						</div>
						<?php
						/*
						 * A module can own sub-settings that only make sense while it is on.
						 * Mark the row `data-bfp-depends-on="{module key}"` and it is revealed
						 * and hidden with that module's toggle — the behaviour and the styling
						 * both hang off the attribute, so a new dependent row anywhere in this
						 * card needs no JavaScript and no CSS of its own.
						 *
						 * `is-hidden` is also applied server-side so the row does not flash
						 * into view before the script runs.
						 */
						?>
						<?php if ( 'akismet' === $module_key ) : ?>
						<div class="boldform-field-row<?php echo $on ? '' : ' is-hidden'; ?>" data-bfp-depends-on="akismet">
							<div class="boldform-field-label">
								<span class="dashicons dashicons-shield-alt"></span>
								<?php esc_html_e( 'Akismet API Key', 'boldform' ); ?>
							</div>
							<div class="boldform-field-control">
								<input type="text" name="boldform_ext_akismet_key" value="<?php echo esc_attr( $akismet_key ); ?>" class="regular-text" autocomplete="off" placeholder="<?php esc_attr_e( 'Your Akismet API key', 'boldform' ); ?>">
								<p class="description">
									<?php
									printf(
										/* translators: %s: akismet.com link. */
										esc_html__( 'Required for Akismet Spam Protection. Get a free key at %s. Leave blank to reuse the key from the Akismet plugin if it is installed and connected.', 'boldform' ),
										'<a href="https://akismet.com/" target="_blank" rel="noopener noreferrer">akismet.com</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static, safe anchor.
									);
									?>
								</p>
							</div>
						</div>
						<?php endif; ?>
					<?php endforeach; ?>
				</div>

				<!-- Payments -->
				<div class="boldform-card" id="bfp-payments"<?php echo 'payments' === $active_tab ? '' : ' hidden'; ?>>
					<h3><?php esc_html_e( 'Payment Settings', 'boldform' ); ?></h3>
					<p class="boldform-tab-description"><?php esc_html_e( 'Gateway and API keys apply to every form with a payment field.', 'boldform' ); ?></p>

					<?php
					// Mode + Currency lead the card. They frame everything below it —
					// each method's credential fields are labelled by the selected mode —
					// so they stay visible at all times. They used to be revealed only
					// once a method was switched on, which reflowed the page ABOVE the
					// switch the admin had just clicked.
					?>
					<div class="boldform-ext-payment-config<?php echo 'live' === $payment['payment_mode'] ? ' is-live' : ''; ?>" data-bfp-payment-config>
						<?php
						// A segmented switch rather than a select: this is a two-state
						// environment choice whose current value has to be readable at a
						// glance, because it decides which credentials every method below
						// uses and whether real money moves. One switch for all methods —
						// per-method modes would allow a form where Stripe charges for real
						// while PayPal quietly takes sandbox payments.
						?>
						<div class="boldform-field-row">
							<div class="boldform-field-label" id="bfp-mode-label"><?php esc_html_e( 'Mode', 'boldform' ); ?></div>
							<div class="boldform-field-control">
								<div class="boldform-ext-modeswitch" role="radiogroup" aria-labelledby="bfp-mode-label">
									<label class="boldform-ext-modeswitch__opt">
										<input type="radio" name="payment_mode" value="test" <?php checked( $payment['payment_mode'], 'test' ); ?>>
										<span><span class="dashicons dashicons-hammer"></span><?php esc_html_e( 'Test / Sandbox', 'boldform' ); ?></span>
									</label>
									<label class="boldform-ext-modeswitch__opt is-live">
										<input type="radio" name="payment_mode" value="live" <?php checked( $payment['payment_mode'], 'live' ); ?>>
										<span><span class="dashicons dashicons-money-alt"></span><?php esc_html_e( 'Live / Production', 'boldform' ); ?></span>
									</label>
								</div>
								<p class="description boldform-ext-modenote<?php echo 'live' === $payment['payment_mode'] ? ' is-hidden' : ''; ?>" data-bfp-mode="test"><?php esc_html_e( 'Sandbox keys, no real money. Every method below uses its Test credentials.', 'boldform' ); ?></p>
								<p class="description boldform-ext-modenote boldform-ext-modenote--live<?php echo 'live' === $payment['payment_mode'] ? '' : ' is-hidden'; ?>" data-bfp-mode="live"><?php esc_html_e( 'Real payments are collected. Every method below uses its Live credentials.', 'boldform' ); ?></p>
							</div>
						</div>

						<div class="boldform-field-row">
							<div class="boldform-field-label"><label for="currency"><?php esc_html_e( 'Currency', 'boldform' ); ?></label></div>
							<div class="boldform-field-control">
								<select id="currency" name="currency">
									<?php foreach ( $currencies as $code => $label ) : ?>
										<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $payment['currency'], $code ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
						</div>
					</div>

					<?php
					// Credential rows are shown per selected Mode: only the Test pair
					// in Test mode, only the Live pair in Live mode. Hidden (not removed)
					// so the other mode's saved keys survive a save. JS keeps this in
					// sync when the Mode select changes; this is the no-JS initial state.
					$is_live_mode    = 'live' === $payment['payment_mode'];
					$test_row_hidden = $is_live_mode ? ' is-hidden' : '';
					$live_row_hidden = $is_live_mode ? '' : ' is-hidden';

					/*
					 * Credential fields per gateway, so the registry loop below can render
					 * a method's keys directly beneath its own switch instead of collecting
					 * every method's keys at the foot of the card. A registered gateway with
					 * no entry here renders as a plain switch — it simply needs no keys.
					 *
					 * Field labels carry no "Test"/"Live" prefix: only one mode's pair is
					 * ever on screen and the panel header states which, so the prefix was
					 * repeating what the badge already says.
					 */
					$bfp_gateway_keys = array(
						'stripe' => array(
							'link'      => 'https://dashboard.stripe.com/apikeys',
							'link_text' => __( 'Stripe dashboard, under Developers → API keys', 'boldform' ),
							'fields'    => array(
								array( 'mode' => 'test', 'id' => 'stripe_pk_test', 'type' => 'text', 'label' => __( 'Publishable key', 'boldform' ), 'placeholder' => 'pk_test_...' ),
								array( 'mode' => 'test', 'id' => 'stripe_sk_test', 'type' => 'password', 'label' => __( 'Secret key', 'boldform' ), 'placeholder' => 'sk_test_...' ),
								array( 'mode' => 'live', 'id' => 'stripe_pk_live', 'type' => 'text', 'label' => __( 'Publishable key', 'boldform' ), 'placeholder' => 'pk_live_...' ),
								array( 'mode' => 'live', 'id' => 'stripe_sk_live', 'type' => 'password', 'label' => __( 'Secret key', 'boldform' ), 'placeholder' => 'sk_live_...' ),
							),
						),
						'paypal' => array(
							'link'      => 'https://developer.paypal.com/dashboard/applications',
							'link_text' => __( 'PayPal Developer dashboard, under Apps & Credentials', 'boldform' ),
							'fields'    => array(
								array( 'mode' => 'test', 'id' => 'paypal_client_id_test', 'type' => 'text', 'label' => __( 'Client ID', 'boldform' ), 'placeholder' => 'ATest...' ),
								array( 'mode' => 'test', 'id' => 'paypal_secret_test', 'type' => 'password', 'label' => __( 'Secret', 'boldform' ), 'placeholder' => 'ETest...' ),
								array( 'mode' => 'live', 'id' => 'paypal_client_id_live', 'type' => 'text', 'label' => __( 'Client ID', 'boldform' ), 'placeholder' => 'ALive...' ),
								array( 'mode' => 'live', 'id' => 'paypal_secret_live', 'type' => 'password', 'label' => __( 'Secret', 'boldform' ), 'placeholder' => 'ELive...' ),
							),
						),
					);
					?>

					<!--
						Payment Methods: one switch per registered gateway, any number on
						at once. Replaces the single "Active Gateway" radio group — with
						more than one enabled the customer picks at checkout.
						Rendered from the registry, so a gateway added later appears here
						without editing this view. Each method's API keys are nested inside
						its own card and revealed with its switch, so credentials are always
						read against the method they belong to.
					-->
					<div class="boldform-field-row boldform-ext-methods-row">
						<div class="boldform-field-label"><?php esc_html_e( 'Payment Methods', 'boldform' ); ?></div>
						<div class="boldform-field-control">
							<div class="boldform-ext-gateway-toggles">
								<?php foreach ( $bfp_gateways as $bfp_id => $bfp_gateway ) : ?>
									<?php
									$bfp_on   = in_array( $bfp_id, $bfp_enabled_gateways, true );
									$bfp_keys = $bfp_gateway_keys[ $bfp_id ] ?? null;
									?>
									<div class="boldform-ext-gateway-toggle<?php echo $bfp_on ? ' is-enabled' : ''; ?>" data-bfp-gateway-toggle="<?php echo esc_attr( $bfp_id ); ?>">
										<label class="boldform-switch__row">
											<span class="boldform-switch__text">
												<span class="dashicons <?php echo esc_attr( $bfp_gateway->get_icon() ); ?>"></span>
												<strong><?php echo esc_html( $bfp_gateway->get_label() ); ?></strong>
												<span class="boldform-ext-gateway-toggle__desc"><?php echo esc_html( $bfp_gateway->get_description() ); ?></span>
											</span>
											<input type="checkbox" name="gateway_enabled_<?php echo esc_attr( $bfp_id ); ?>" value="1" <?php checked( $bfp_on ); ?>>
											<span class="boldform-switch__track"><span class="boldform-switch__thumb"></span></span>
										</label>

										<?php if ( $bfp_keys ) : ?>
											<div class="boldform-ext-keys<?php echo $bfp_on ? '' : ' is-hidden'; ?>" data-bfp-gateway="<?php echo esc_attr( $bfp_id ); ?>">
												<h4 class="boldform-ext-keys__title">
													<?php esc_html_e( 'API credentials', 'boldform' ); ?>
													<span class="boldform-ext-keys__mode<?php echo esc_attr( $test_row_hidden ); ?>" data-bfp-mode="test"><?php esc_html_e( 'Test', 'boldform' ); ?></span>
													<span class="boldform-ext-keys__mode is-live<?php echo esc_attr( $live_row_hidden ); ?>" data-bfp-mode="live"><?php esc_html_e( 'Live', 'boldform' ); ?></span>
												</h4>
												<div class="boldform-ext-keygrid">
													<?php foreach ( $bfp_keys['fields'] as $bfp_field ) : ?>
														<?php $bfp_field_hidden = 'live' === $bfp_field['mode'] ? $live_row_hidden : $test_row_hidden; ?>
														<div class="boldform-field-row<?php echo esc_attr( $bfp_field_hidden ); ?>" data-bfp-mode="<?php echo esc_attr( $bfp_field['mode'] ); ?>">
															<div class="boldform-field-label"><label for="<?php echo esc_attr( $bfp_field['id'] ); ?>"><?php echo esc_html( $bfp_field['label'] ); ?></label></div>
															<div class="boldform-field-control">
																<input
																	type="<?php echo esc_attr( $bfp_field['type'] ); ?>"
																	id="<?php echo esc_attr( $bfp_field['id'] ); ?>"
																	name="<?php echo esc_attr( $bfp_field['id'] ); ?>"
																	value="<?php echo esc_attr( $payment[ $bfp_field['id'] ] ); ?>"
																	placeholder="<?php echo esc_attr( $bfp_field['placeholder'] ); ?>"
																	autocomplete="off"
																	<?php echo 'text' === $bfp_field['type'] ? 'spellcheck="false"' : ''; ?>
																>
															</div>
														</div>
													<?php endforeach; ?>
												</div>
												<p class="description">
													<?php
													printf(
														/* translators: %s: link to the gateway's own developer dashboard. */
														esc_html__( 'Copy these from your %s.', 'boldform' ),
														'<a href="' . esc_url( $bfp_keys['link'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $bfp_keys['link_text'] ) . '</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- anchor built from escaped parts.
													);
													?>
												</p>
											</div>
										<?php endif; ?>
									</div>
								<?php endforeach; ?>
							</div>
							<p class="description"><?php esc_html_e( 'Turn on every method you want to accept. With more than one enabled, customers choose how to pay.', 'boldform' ); ?></p>
						</div>
					</div>
				</div>

				<!-- Data -->
				<div class="boldform-card boldform-card--danger" id="bfp-data"<?php echo 'data' === $active_tab ? '' : ' hidden'; ?>>
					<h3><?php esc_html_e( 'Data &amp; Uninstall', 'boldform' ); ?></h3>
					<label class="boldform-toggle">
						<input type="checkbox" name="boldform_ext_uninstall_data" value="1" <?php checked( '1' === (string) get_option( 'boldform_ext_uninstall_data', '0' ), true ); ?>>
						<span><?php esc_html_e( 'Permanently delete all BoldForm data (payment transactions, analytics, settings) when the plugin is deleted.', 'boldform' ); ?></span>
					</label>
					<p class="boldform-tab-description" style="margin-top:10px;margin-bottom:0"><?php esc_html_e( 'Leave unchecked to preserve payment records if you ever remove the plugin. Only plugin settings are removed when this is off.', 'boldform' ); ?></p>
				</div>

				<div class="boldform-submit-area">
					<?php submit_button( __( 'Save Settings', 'boldform' ), 'primary', 'submit', false ); ?>
				</div>
			</form>
		</div>
	</div>
</div>
