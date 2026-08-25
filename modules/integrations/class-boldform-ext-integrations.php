<?php
/**
 * Extended Integrations module for BoldForm.
 *
 * Adds the following integrations on top of Core's free Mailchimp + Brevo:
 *
 *   - ActiveCampaign  — add/tag contacts via AC API v3
 *   - Kit (ConvertKit) — subscribe to a form or sequence
 *   - HubSpot          — create/update contacts via HubSpot CRM API v3
 *   - Google Sheets    — append rows via Google Sheets API v4 (service-account JSON key)
 *   - Slack            — post a rich message to an incoming webhook URL
 *
 * Each service is dispatched asynchronously via the `boldform_integration_dispatch_{type}`
 * action fired from BoldForm_Integrations::run_dispatch().
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Extended Integrations module.
 */
class BoldForm_Ext_Integrations implements BoldForm_Ext_Module_Interface {

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * User-Agent for outbound integration API calls.
	 *
	 * Some providers front their API with Cloudflare and bot-challenge (HTTP 403,
	 * HTML "enable JavaScript" page) the default WordPress "WordPress/x.y; <url>"
	 * user-agent that wp_remote_*() sends. MailerLite is one such provider, so we
	 * send our own identifiable UA, which the edge passes.
	 */
	const HTTP_USER_AGENT = 'BoldForm/' . BOLDFORM_EXT_VERSION . ' (+https://reactheme.com)';

	/**
	 * Extended integration type slugs.
	 */
	const EXT_TYPES = array(
		// Newsletter.
		'activecampaign', 'convertkit', 'aweber', 'getresponse', 'mailerlite',
		'constantcontact', 'drip', 'moosend',
		// CRM.
		'hubspot', 'zoho', 'helpscout', 'fluentcrm',
		'salesforce', 'pipedrive', 'freshsales', 'monday',
		// Productivity.
		'notion', 'airtable', 'trello', 'asana',
		// Automation.
		'zapier', 'make', 'pabbly',
		// Messaging.
		'slack', 'discord', 'telegram', 'msteams',
		// Payment.
		'stripe', 'paypal',
		// Storage.
		'googlesheets', 'dropbox', 'googledrive',
	);

	/**
	 * Constructor.
	 *
	 * @param BoldForm_Ext $ext Extended instance.
	 */
	public function __construct( $ext ) {
		$this->ext = $ext;
	}

	/**
	 * Whether this module is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return $this->ext->is_module_enabled( 'integrations' );
	}

	/**
	 * Registers hooks.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ): void {
		// Add Extended type definitions to the integrations page catalogue. Core has no
		// "allowed types" gate (its FREE_TYPES constant is unused), so registering the
		// definitions here is all that's needed for Extended types to save and dispatch.
		add_filter( 'boldform_integration_type_defs', array( $this, 'register_type_defs' ) );

		// Normalize extra fields for Extended types (e.g. service_account_json for Google Sheets).
		add_filter( 'boldform_connection_normalize_fields', array( $this, 'normalize_extra_fields' ), 10, 3 );

		// Dispatch handlers per type.
		foreach ( self::EXT_TYPES as $type ) {
			add_action( 'boldform_integration_dispatch_' . $type, array( $this, 'dispatch_' . str_replace( '-', '_', $type ) ), 10, 4 );
		}

		// AJAX: validate API key + fetch lists/channels for Extended types.
		// Newsletter.
		add_filter( 'boldform_connection_fetch_lists_activecampaign',  array( $this, 'fetch_activecampaign_lists' ),  10, 4 );
		add_filter( 'boldform_connection_fetch_lists_convertkit',      array( $this, 'fetch_convertkit_forms' ),      10, 4 );
		add_filter( 'boldform_connection_fetch_lists_aweber',          array( $this, 'fetch_aweber_lists' ),          10, 4 );
		add_filter( 'boldform_connection_fetch_lists_getresponse',     array( $this, 'fetch_getresponse_lists' ),     10, 4 );
		add_filter( 'boldform_connection_fetch_lists_mailerlite',      array( $this, 'fetch_mailerlite_groups' ),     10, 4 );
		add_filter( 'boldform_connection_fetch_lists_constantcontact', array( $this, 'fetch_constantcontact_lists' ), 10, 4 );
		add_filter( 'boldform_connection_fetch_lists_drip',            array( $this, 'fetch_drip_validate' ),         10, 4 );
		add_filter( 'boldform_connection_fetch_lists_moosend',         array( $this, 'fetch_moosend_lists' ),         10, 4 );
		// CRM.
		add_filter( 'boldform_connection_fetch_lists_hubspot',         array( $this, 'fetch_hubspot_validate' ),      10, 4 );
		add_filter( 'boldform_connection_fetch_lists_zoho',            array( $this, 'fetch_zoho_validate' ),         10, 4 );
		add_filter( 'boldform_connection_fetch_lists_helpscout',       array( $this, 'fetch_helpscout_mailboxes' ),   10, 4 );
		add_filter( 'boldform_connection_fetch_lists_fluentcrm',       array( $this, 'fetch_fluentcrm_lists' ),      10, 4 );
		add_filter( 'boldform_connection_fetch_lists_salesforce',       array( $this, 'fetch_salesforce_validate' ),  10, 4 );
		add_filter( 'boldform_connection_fetch_lists_pipedrive',       array( $this, 'fetch_pipedrive_validate' ),    10, 4 );
		add_filter( 'boldform_connection_fetch_lists_freshsales',      array( $this, 'fetch_freshsales_validate' ),   10, 4 );
		add_filter( 'boldform_connection_fetch_lists_monday',          array( $this, 'fetch_monday_validate' ),       10, 4 );
		// Productivity.
		add_filter( 'boldform_connection_fetch_lists_notion',          array( $this, 'fetch_notion_validate' ),       10, 4 );
		add_filter( 'boldform_connection_fetch_lists_airtable',        array( $this, 'fetch_airtable_validate' ),     10, 4 );
		add_filter( 'boldform_connection_fetch_lists_trello',          array( $this, 'fetch_trello_validate' ),       10, 4 );
		add_filter( 'boldform_connection_fetch_lists_asana',           array( $this, 'fetch_asana_validate' ),        10, 4 );
		// Automation.
		add_filter( 'boldform_connection_fetch_lists_zapier',          array( $this, 'fetch_zapier_validate' ),       10, 4 );
		add_filter( 'boldform_connection_fetch_lists_make',            array( $this, 'fetch_make_validate' ),         10, 4 );
		add_filter( 'boldform_connection_fetch_lists_pabbly',          array( $this, 'fetch_pabbly_validate' ),       10, 4 );
		// Messaging.
		add_filter( 'boldform_connection_fetch_lists_slack',           array( $this, 'fetch_slack_validate' ),        10, 4 );
		add_filter( 'boldform_connection_fetch_lists_discord',         array( $this, 'fetch_discord_validate' ),      10, 4 );
		add_filter( 'boldform_connection_fetch_lists_telegram',        array( $this, 'fetch_telegram_validate' ),     10, 4 );
		add_filter( 'boldform_connection_fetch_lists_msteams',         array( $this, 'fetch_msteams_validate' ),      10, 4 );
		// Payment.
		add_filter( 'boldform_connection_fetch_lists_stripe',          array( $this, 'fetch_stripe_validate' ),       10, 4 );
		add_filter( 'boldform_connection_fetch_lists_paypal',          array( $this, 'fetch_paypal_validate' ),       10, 4 );
		// Storage.
		add_filter( 'boldform_connection_fetch_lists_googlesheets',    array( $this, 'fetch_googlesheets_validate' ), 10, 4 );
		add_filter( 'boldform_connection_fetch_lists_dropbox',         array( $this, 'fetch_dropbox_validate' ),      10, 4 );
		add_filter( 'boldform_connection_fetch_lists_googledrive',     array( $this, 'fetch_googledrive_validate' ),  10, 4 );

		// Tell the builder JS that Extended is active.
		add_filter( 'boldform_builder_localize_data', array( $this, 'inject_builder_data' ) );

		// Tell the integrations page that Extended is active.
		add_filter( 'boldform_has_ext', '__return_true' );
	}

	// =========================================================================
	// Type registration + normalization
	// =========================================================================

	/**
	 * Injects config fields into Extended type definitions.
	 *
	 * Core defines all types with empty fields arrays.
	 * Extended populates the actual config fields so the settings modal works.
	 *
	 * @param array<string, array<string, mixed>> $defs Existing type definitions.
	 * @return array<string, array<string, mixed>>
	 */
	public function register_type_defs( array $defs ): array {
		$ext_fields = array(
			// ── Newsletter ──
			'activecampaign' => array(
				array( 'key' => 'ac_url',  'label' => 'Account URL',  'type' => 'text',        'required' => true, 'placeholder' => 'https://youraccount.api-us1.com' ),
				array( 'key' => 'api_key', 'label' => 'API Key',      'type' => 'password',    'required' => true ),
				array( 'key' => 'list_id', 'label' => 'List',         'type' => 'list_select', 'required' => false ),
				array( 'key' => 'tags',    'label' => 'Tags',         'type' => 'text',        'placeholder' => 'boldform, website' ),
			),
			'convertkit' => array(
				array( 'key' => 'api_key',   'label' => 'API Key',    'type' => 'password',    'required' => true ),
				array( 'key' => 'ck_secret', 'label' => 'API Secret', 'type' => 'password',    'placeholder' => 'For tagging (optional)' ),
				array( 'key' => 'list_id',   'label' => 'Form',       'type' => 'list_select', 'required' => true ),
				array( 'key' => 'tags',      'label' => 'Tags',       'type' => 'text',        'placeholder' => 'subscriber' ),
			),
			'aweber' => array(
				array( 'key' => 'api_key', 'label' => 'API Key',  'type' => 'password',    'required' => true ),
				array( 'key' => 'list_id', 'label' => 'List',     'type' => 'list_select', 'required' => true ),
				array( 'key' => 'tags',    'label' => 'Tags',     'type' => 'text',        'placeholder' => 'webform' ),
			),
			'getresponse' => array(
				array( 'key' => 'api_key', 'label' => 'API Key',   'type' => 'password',    'required' => true ),
				array( 'key' => 'list_id', 'label' => 'Campaign',  'type' => 'list_select', 'required' => true ),
				array( 'key' => 'tags',    'label' => 'Tags',      'type' => 'text',        'placeholder' => 'boldform' ),
			),
			'mailerlite' => array(
				array( 'key' => 'api_key', 'label' => 'API Key', 'type' => 'password',    'required' => true ),
				array( 'key' => 'list_id', 'label' => 'Group',   'type' => 'list_select', 'required' => true ),
			),
			'constantcontact' => array(
				array( 'key' => 'api_key', 'label' => 'Access Token', 'type' => 'password',    'required' => true ),
				array( 'key' => 'list_id', 'label' => 'List',         'type' => 'list_select', 'required' => true ),
			),
			'drip' => array(
				array( 'key' => 'api_key',         'label' => 'API Token',   'type' => 'password', 'required' => true ),
				array( 'key' => 'drip_account_id', 'label' => 'Account ID',  'type' => 'text',     'required' => true, 'placeholder' => '1234567' ),
				array( 'key' => 'tags',            'label' => 'Tags',        'type' => 'text',     'placeholder' => 'boldform' ),
			),
			'moosend' => array(
				array( 'key' => 'api_key', 'label' => 'API Key',      'type' => 'password',    'required' => true ),
				array( 'key' => 'list_id', 'label' => 'Mailing List', 'type' => 'list_select', 'required' => true ),
			),
			// ── CRM ──
			'hubspot' => array(
				array( 'key' => 'api_key', 'label' => 'Private App Token', 'type' => 'password',    'required' => true ),
				array( 'key' => 'list_id', 'label' => 'Portal',           'type' => 'list_select', 'required' => false ),
			),
			'zoho' => array(
				array( 'key' => 'api_key',     'label' => 'OAuth Token',  'type' => 'password', 'required' => true ),
				array( 'key' => 'zoho_domain', 'label' => 'Data Center',  'type' => 'text',     'placeholder' => 'zoho.com / zoho.eu / zoho.in' ),
				array( 'key' => 'list_id',     'label' => 'Module',       'type' => 'list_select', 'required' => false ),
			),
			'helpscout' => array(
				array( 'key' => 'api_key', 'label' => 'API Key',  'type' => 'password',    'required' => true ),
				array( 'key' => 'list_id', 'label' => 'Mailbox',  'type' => 'list_select', 'required' => true ),
			),
			'fluentcrm' => array(
				array( 'key' => 'list_id', 'label' => 'List', 'type' => 'list_select', 'required' => true ),
				array( 'key' => 'tags',    'label' => 'Tags', 'type' => 'text',        'placeholder' => 'boldform, lead' ),
			),
			'salesforce' => array(
				array( 'key' => 'sf_instance_url', 'label' => 'Instance URL',  'type' => 'text',     'required' => true, 'placeholder' => 'https://yourorg.my.salesforce.com' ),
				array( 'key' => 'api_key',          'label' => 'Access Token', 'type' => 'password', 'required' => true ),
				array( 'key' => 'list_id',          'label' => 'Object',       'type' => 'list_select', 'required' => false ),
			),
			'pipedrive' => array(
				array( 'key' => 'api_key',          'label' => 'API Token',      'type' => 'password', 'required' => true ),
				array( 'key' => 'pipedrive_domain', 'label' => 'Company Domain', 'type' => 'text',     'required' => true, 'placeholder' => 'yourcompany' ),
			),
			'freshsales' => array(
				array( 'key' => 'api_key',           'label' => 'API Key', 'type' => 'password', 'required' => true ),
				array( 'key' => 'freshsales_domain', 'label' => 'Domain',  'type' => 'text',     'required' => true, 'placeholder' => 'yourdomain.myfreshworks.com' ),
			),
			'monday' => array(
				array( 'key' => 'api_key',         'label' => 'API Token', 'type' => 'password', 'required' => true ),
				array( 'key' => 'monday_board_id', 'label' => 'Board ID',  'type' => 'text',     'required' => true, 'placeholder' => '1234567890' ),
				array( 'key' => 'monday_group_id', 'label' => 'Group ID',  'type' => 'text',     'placeholder' => 'new_group' ),
			),
			// ── Productivity ──
			'notion' => array(
				array( 'key' => 'api_key',           'label' => 'Integration Token', 'type' => 'password', 'required' => true, 'placeholder' => 'secret_...' ),
				array( 'key' => 'notion_database_id', 'label' => 'Database ID',      'type' => 'text',     'required' => true, 'placeholder' => '32-char hex from URL' ),
			),
			'airtable' => array(
				array( 'key' => 'api_key',              'label' => 'Personal Access Token', 'type' => 'password', 'required' => true ),
				array( 'key' => 'airtable_base_id',     'label' => 'Base ID',               'type' => 'text',     'required' => true, 'placeholder' => 'appXXXXXXXXXXXXXX' ),
				array( 'key' => 'airtable_table_name',  'label' => 'Table Name',            'type' => 'text',     'required' => true, 'placeholder' => 'Form Submissions' ),
			),
			'trello' => array(
				array( 'key' => 'api_key',        'label' => 'API Key',   'type' => 'password', 'required' => true ),
				array( 'key' => 'trello_token',   'label' => 'Token',     'type' => 'password', 'required' => true ),
				array( 'key' => 'trello_list_id', 'label' => 'List ID',   'type' => 'text',     'required' => true, 'placeholder' => 'From board URL or API' ),
			),
			'asana' => array(
				array( 'key' => 'api_key',           'label' => 'Personal Access Token', 'type' => 'password', 'required' => true ),
				array( 'key' => 'asana_project_id',  'label' => 'Project ID',            'type' => 'text',     'required' => true, 'placeholder' => '1234567890' ),
			),
			// ── Automation (webhook-based) ──
			'zapier' => array(
				array( 'key' => 'zapier_webhook_url', 'label' => 'Webhook URL', 'type' => 'text', 'required' => true, 'placeholder' => 'https://hooks.zapier.com/hooks/catch/...' ),
			),
			'make' => array(
				array( 'key' => 'make_webhook_url', 'label' => 'Webhook URL', 'type' => 'text', 'required' => true, 'placeholder' => 'https://hook.eu1.make.com/...' ),
			),
			'pabbly' => array(
				array( 'key' => 'pabbly_webhook_url', 'label' => 'Webhook URL', 'type' => 'text', 'required' => true, 'placeholder' => 'https://connect.pabbly.com/workflow/...' ),
			),
			// ── Messaging ──
			'slack' => array(
				array( 'key' => 'slack_webhook_url', 'label' => 'Webhook URL',      'type' => 'text',     'required' => true, 'placeholder' => 'https://hooks.slack.com/services/...' ),
				array( 'key' => 'slack_message_tpl', 'label' => 'Message Template', 'type' => 'textarea', 'placeholder' => 'New submission: {{email}}' ),
			),
			'discord' => array(
				array( 'key' => 'discord_webhook_url', 'label' => 'Webhook URL',      'type' => 'text',     'required' => true, 'placeholder' => 'https://discord.com/api/webhooks/...' ),
				array( 'key' => 'discord_message_tpl', 'label' => 'Message Template', 'type' => 'textarea', 'placeholder' => 'New submission: {{email}}' ),
			),
			'telegram' => array(
				array( 'key' => 'telegram_bot_token', 'label' => 'Bot Token',         'type' => 'password', 'required' => true, 'placeholder' => '123456:ABC-DEF...' ),
				array( 'key' => 'telegram_chat_id',   'label' => 'Chat ID',           'type' => 'text',     'required' => true, 'placeholder' => '-1001234567890' ),
				array( 'key' => 'telegram_message_tpl', 'label' => 'Message Template', 'type' => 'textarea', 'placeholder' => 'New submission: {{email}}' ),
			),
			'msteams' => array(
				array( 'key' => 'msteams_webhook_url', 'label' => 'Webhook URL',      'type' => 'text',     'required' => true, 'placeholder' => 'https://outlook.office.com/webhook/...' ),
				array( 'key' => 'msteams_message_tpl', 'label' => 'Message Template', 'type' => 'textarea', 'placeholder' => 'New submission: {{email}}' ),
			),
			// ── Payment ──
			'stripe' => array(
				array( 'key' => 'api_key',         'label' => 'Secret Key',   'type' => 'password', 'required' => true, 'placeholder' => 'sk_live_... or sk_test_...' ),
				array( 'key' => 'stripe_price_id', 'label' => 'Price ID',     'type' => 'text',     'placeholder' => 'price_XXXXXXXX (optional)' ),
			),
			'paypal' => array(
				array( 'key' => 'api_key',        'label' => 'Client ID',     'type' => 'password', 'required' => true ),
				array( 'key' => 'paypal_secret',  'label' => 'Client Secret', 'type' => 'password', 'required' => true ),
				array( 'key' => 'paypal_mode',    'label' => 'Mode',          'type' => 'text',     'placeholder' => 'sandbox or live' ),
			),
			// ── Storage ──
			'googlesheets' => array(
				array( 'key' => 'gs_service_account', 'label' => 'Service Account JSON', 'type' => 'textarea', 'required' => true, 'placeholder' => 'Paste the full JSON key file contents' ),
				array( 'key' => 'gs_spreadsheet_id',  'label' => 'Spreadsheet ID',       'type' => 'text',     'required' => true, 'placeholder' => 'From the sheet URL' ),
				array( 'key' => 'gs_sheet_name',       'label' => 'Sheet / Tab Name',     'type' => 'text',     'placeholder' => 'Sheet1' ),
			),
			'dropbox' => array(
				array( 'key' => 'api_key',        'label' => 'Access Token',  'type' => 'password', 'required' => true ),
				array( 'key' => 'dropbox_folder', 'label' => 'Upload Folder', 'type' => 'text',     'placeholder' => '/BoldForm/Submissions' ),
			),
			'googledrive' => array(
				array( 'key' => 'gs_service_account',   'label' => 'Service Account JSON', 'type' => 'textarea', 'required' => true, 'placeholder' => 'Paste the full JSON key file contents' ),
				array( 'key' => 'googledrive_folder_id', 'label' => 'Folder ID',           'type' => 'text',     'required' => true, 'placeholder' => 'From Google Drive folder URL' ),
			),
		);

		foreach ( $ext_fields as $type => $fields ) {
			if ( isset( $defs[ $type ] ) ) {
				$defs[ $type ]['fields'] = $fields;
				unset( $defs[ $type ]['extended'] );
			}
		}

		return $defs;
	}

	/**
	 * Adds type-specific extra fields during normalization.
	 *
	 * @param array<string, mixed> $item Normalized item so far.
	 * @param array<string, mixed> $raw  Raw item from POST.
	 * @param string               $type Integration type slug.
	 * @return array<string, mixed>
	 */
	public function normalize_extra_fields( array $item, array $raw, string $type ): array {
		// Extra fields map: type => [ field_key => sanitizer ].
		$extra_map = array(
			'activecampaign' => array( 'ac_url' => 'esc_url_raw' ),
			'convertkit'     => array( 'ck_secret' => 'sanitize_text_field' ),
			'drip'           => array( 'drip_account_id' => 'sanitize_text_field' ),
			'zoho'           => array( 'zoho_domain' => 'sanitize_text_field' ),
			'salesforce'     => array( 'sf_instance_url' => 'esc_url_raw' ),
			'pipedrive'      => array( 'pipedrive_domain' => 'sanitize_text_field' ),
			'freshsales'     => array( 'freshsales_domain' => 'sanitize_text_field' ),
			'monday'         => array( 'monday_board_id' => 'sanitize_text_field', 'monday_group_id' => 'sanitize_text_field' ),
			'notion'         => array( 'notion_database_id' => 'sanitize_text_field' ),
			'airtable'       => array( 'airtable_base_id' => 'sanitize_text_field', 'airtable_table_name' => 'sanitize_text_field' ),
			'trello'         => array( 'trello_token' => 'sanitize_text_field', 'trello_list_id' => 'sanitize_text_field' ),
			'asana'          => array( 'asana_project_id' => 'sanitize_text_field' ),
			'googlesheets'   => array( 'gs_spreadsheet_id' => 'sanitize_text_field', 'gs_sheet_name' => 'sanitize_text_field', 'gs_service_account' => '__return_unchanged' ),
			'dropbox'        => array( 'dropbox_folder' => 'sanitize_text_field' ),
			'googledrive'    => array( 'gs_service_account' => '__return_unchanged', 'googledrive_folder_id' => 'sanitize_text_field' ),
			'zapier'         => array( 'zapier_webhook_url' => 'esc_url_raw' ),
			'make'           => array( 'make_webhook_url' => 'esc_url_raw' ),
			'pabbly'         => array( 'pabbly_webhook_url' => 'esc_url_raw' ),
			'slack'          => array( 'slack_webhook_url' => 'esc_url_raw', 'slack_message_tpl' => 'sanitize_textarea_field' ),
			'discord'        => array( 'discord_webhook_url' => 'esc_url_raw', 'discord_message_tpl' => 'sanitize_textarea_field' ),
			'telegram'       => array( 'telegram_bot_token' => 'sanitize_text_field', 'telegram_chat_id' => 'sanitize_text_field', 'telegram_message_tpl' => 'sanitize_textarea_field' ),
			'msteams'        => array( 'msteams_webhook_url' => 'esc_url_raw', 'msteams_message_tpl' => 'sanitize_textarea_field' ),
			'stripe'         => array( 'stripe_price_id' => 'sanitize_text_field' ),
			'paypal'         => array( 'paypal_secret' => 'sanitize_text_field', 'paypal_mode' => 'sanitize_text_field' ),
		);

		if ( isset( $extra_map[ $type ] ) ) {
			foreach ( $extra_map[ $type ] as $key => $sanitizer ) {
				$val = (string) ( $raw[ $key ] ?? '' );
				$item[ $key ] = ( '__return_unchanged' === $sanitizer ) ? $val : call_user_func( $sanitizer, trim( $val ) );
			}
		}

		return $item;
	}

	// =========================================================================
	// Builder JS data
	// =========================================================================

	/**
	 * Injects Extended flag and service definitions into the builder localize data.
	 *
	 * @param array<string, mixed> $data Builder localize data.
	 * @return array<string, mixed>
	 */
	public function inject_builder_data( array $data ): array {
		$data['hasExtended'] = true;

		$data['extIntegrationServices'] = array(
			array(
				'type'      => 'activecampaign',
				'label'     => 'ActiveCampaign',
				'icon'      => 'dashicons-megaphone',
				'color'     => '#356ae6',
				'iconColor' => '#fff',
				'desc'      => 'Add contacts and apply tags in ActiveCampaign.',
				'listLabel' => 'Automation / List',
				'extraFields' => array(
					array( 'key' => 'ac_url', 'label' => 'Account URL', 'placeholder' => 'https://youraccount.api-us1.com' ),
				),
			),
			array(
				'type'      => 'convertkit',
				'label'     => 'Kit (ConvertKit)',
				'icon'      => 'dashicons-rss',
				'color'     => '#fb6970',
				'iconColor' => '#fff',
				'desc'      => 'Subscribe to a Kit form or sequence.',
				'listLabel' => 'Form / Sequence',
				'extraFields' => array(
					array( 'key' => 'ck_secret', 'label' => 'API Secret', 'placeholder' => 'API Secret (for tagging)' ),
				),
			),
			array(
				'type'      => 'hubspot',
				'label'     => 'HubSpot',
				'icon'      => 'dashicons-networking',
				'color'     => '#ff7a59',
				'iconColor' => '#fff',
				'desc'      => 'Create or update HubSpot CRM contacts.',
				'listLabel' => 'Pipeline (optional)',
			),
			array(
				'type'      => 'googlesheets',
				'label'     => 'Google Sheets',
				'icon'      => 'dashicons-media-spreadsheet',
				'color'     => '#34a853',
				'iconColor' => '#fff',
				'desc'      => 'Append each submission as a new row.',
				'listLabel' => 'Spreadsheet',
				'extraFields' => array(
					array( 'key' => 'gs_spreadsheet_id', 'label' => 'Spreadsheet ID', 'placeholder' => 'From the sheet URL' ),
					array( 'key' => 'gs_sheet_name',     'label' => 'Sheet / Tab Name', 'placeholder' => 'Sheet1' ),
					array( 'key' => 'gs_service_account','label' => 'Service Account JSON', 'placeholder' => 'Paste your service-account JSON key', 'type' => 'textarea' ),
				),
			),
			array(
				'type'      => 'slack',
				'label'     => 'Slack',
				'icon'      => 'dashicons-format-chat',
				'color'     => '#4a154b',
				'iconColor' => '#fff',
				'desc'      => 'Post a notification to a Slack channel.',
				'listLabel' => 'Channel',
				'extraFields' => array(
					array( 'key' => 'slack_webhook_url',  'label' => 'Webhook URL', 'placeholder' => 'https://hooks.slack.com/services/...' ),
					array( 'key' => 'slack_message_tpl',  'label' => 'Message Template', 'placeholder' => 'New submission: {{email}}', 'type' => 'textarea' ),
				),
			),
		);

		return $data;
	}

	// =========================================================================
	// Dispatch handlers
	// =========================================================================

	/**
	 * ActiveCampaign — add/update contact and optionally add to a list.
	 *
	 * @param array<string, mixed> $cfg        Integration config.
	 * @param array<string, mixed> $entry_data Submitted field data.
	 * @param int                  $entry_id   Entry ID.
	 * @param int                  $form_id    Form ID.
	 * @return void
	 */
	public function dispatch_activecampaign( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$api_key = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$ac_url  = rtrim( trim( (string) ( $cfg['ac_url'] ?? '' ) ), '/' );
		$email   = $this->get_field_value( $entry_data, $cfg['email_field'] ?? '' );

		if ( ! $api_key || ! $ac_url || ! is_email( $email ) ) {
			return;
		}

		$contact = array( 'email' => $email );

		$fname = $this->get_field_value( $entry_data, $cfg['fname_field'] ?? '' );
		$lname = $this->get_field_value( $entry_data, $cfg['lname_field'] ?? '' );
		if ( $fname ) $contact['firstName'] = $fname;
		if ( $lname ) $contact['lastName']  = $lname;

		$headers = array(
			'Api-Token'    => $api_key,
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
		);

		// Sync contact (upsert).
		$sync_response = wp_remote_post(
			$ac_url . '/api/3/contact/sync',
			array(
				'timeout' => 15,
				'headers' => $headers,
				'body'    => wp_json_encode( array( 'contact' => $contact ) ),
			)
		);

		if ( is_wp_error( $sync_response ) ) {
			return;
		}

		$sync_body    = json_decode( wp_remote_retrieve_body( $sync_response ), true );
		$contact_id   = (int) ( $sync_body['contact']['id'] ?? 0 );

		// Add to list if list_id is set.
		$list_id = (int) ( $cfg['list_id'] ?? 0 );
		if ( $contact_id && $list_id ) {
			wp_remote_post(
				$ac_url . '/api/3/contactLists',
				array(
					'timeout' => 15,
					'headers' => $headers,
					'body'    => wp_json_encode( array(
						'contactList' => array(
							'list'    => $list_id,
							'contact' => $contact_id,
							'status'  => 1,
						),
					) ),
				)
			);
		}

		// Apply tags.
		if ( ! empty( $cfg['tags'] ) && $contact_id ) {
			$tags = array_filter( array_map( 'trim', explode( ',', (string) $cfg['tags'] ) ) );
			foreach ( $tags as $tag ) {
				// Create tag (idempotent).
				$tag_response = wp_remote_post(
					$ac_url . '/api/3/tags',
					array(
						'timeout' => 15,
						'headers' => $headers,
						'body'    => wp_json_encode( array( 'tag' => array( 'tag' => $tag, 'tagType' => 'contact' ) ) ),
					)
				);
				$tag_body = json_decode( wp_remote_retrieve_body( $tag_response ), true );
				$tag_id   = (int) ( $tag_body['tag']['id'] ?? 0 );

				if ( $tag_id ) {
					wp_remote_post(
						$ac_url . '/api/3/contactTags',
						array(
							'timeout' => 15,
							'headers' => $headers,
							'body'    => wp_json_encode( array( 'contactTag' => array( 'contact' => $contact_id, 'tag' => $tag_id ) ) ),
						)
					);
				}
			}
		}
	}

	/**
	 * Kit (ConvertKit) — subscribe to a form.
	 *
	 * @param array<string, mixed> $cfg        Integration config.
	 * @param array<string, mixed> $entry_data Submitted field data.
	 * @param int                  $entry_id   Entry ID.
	 * @param int                  $form_id    Form ID.
	 * @return void
	 */
	public function dispatch_convertkit( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$api_key  = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$ck_form  = trim( (string) ( $cfg['list_id'] ?? '' ) );
		$email    = $this->get_field_value( $entry_data, $cfg['email_field'] ?? '' );

		if ( ! $api_key || ! $ck_form || ! is_email( $email ) ) {
			return;
		}

		$body = array(
			'api_key'    => $api_key,
			'email'      => $email,
		);

		$fname = $this->get_field_value( $entry_data, $cfg['fname_field'] ?? '' );
		if ( $fname ) $body['first_name'] = $fname;

		if ( ! empty( $cfg['tags'] ) ) {
			$body['tags'] = array_values( array_filter( array_map( 'trim', explode( ',', (string) $cfg['tags'] ) ) ) );
		}

		wp_remote_post(
			"https://api.convertkit.com/v3/forms/{$ck_form}/subscribe",
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( $body ),
			)
		);
	}

	/**
	 * HubSpot — create or update a contact.
	 *
	 * @param array<string, mixed> $cfg        Integration config.
	 * @param array<string, mixed> $entry_data Submitted field data.
	 * @param int                  $entry_id   Entry ID.
	 * @param int                  $form_id    Form ID.
	 * @return void
	 */
	public function dispatch_hubspot( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$api_key = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$email   = $this->get_field_value( $entry_data, $cfg['email_field'] ?? '' );

		if ( ! $api_key || ! is_email( $email ) ) {
			return;
		}

		$properties = array(
			array( 'property' => 'email', 'value' => $email ),
		);

		$fname = $this->get_field_value( $entry_data, $cfg['fname_field'] ?? '' );
		$lname = $this->get_field_value( $entry_data, $cfg['lname_field'] ?? '' );
		if ( $fname ) $properties[] = array( 'property' => 'firstname', 'value' => $fname );
		if ( $lname ) $properties[] = array( 'property' => 'lastname',  'value' => $lname );

		wp_remote_post(
			'https://api.hubapi.com/contacts/v1/contact/createOrUpdate/email/' . rawurlencode( $email ) . '/',
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( array( 'properties' => $properties ) ),
			)
		);
	}

	/**
	 * Google Sheets — append a row using a service-account JWT.
	 *
	 * Requires: gs_spreadsheet_id, gs_sheet_name, gs_service_account (JSON key blob).
	 *
	 * @param array<string, mixed> $cfg        Integration config.
	 * @param array<string, mixed> $entry_data Submitted field data.
	 * @param int                  $entry_id   Entry ID.
	 * @param int                  $form_id    Form ID.
	 * @return void
	 */
	public function dispatch_googlesheets( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$spreadsheet_id = $this->extract_spreadsheet_id( (string) ( $cfg['gs_spreadsheet_id'] ?? '' ) );
		$sheet_name     = trim( (string) ( $cfg['gs_sheet_name'] ?? 'Sheet1' ) ) ?: 'Sheet1';
		$sa_json        = (string) ( $cfg['gs_service_account'] ?? '' );

		if ( ! $spreadsheet_id || ! $sa_json ) {
			return;
		}

		$sa = json_decode( $sa_json, true );
		if ( ! is_array( $sa ) || empty( $sa['client_email'] ) || empty( $sa['private_key'] ) ) {
			return;
		}

		$token = $this->get_google_access_token( $sa );
		if ( ! $token ) {
			return;
		}

		// Build row values from all entry fields.
		$row = array();
		foreach ( $entry_data as $field_id => $field ) {
			if ( ! is_array( $field ) ) continue;
			$val = $field['value'] ?? '';
			$row[] = is_array( $val ) ? implode( ', ', $val ) : (string) $val;
		}

		$append_url = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $spreadsheet_id ) .
			'/values/' . rawurlencode( $sheet_name ) . ':append?valueInputOption=USER_ENTERED';
		$append_args = array(
			'timeout'    => 20,
			'user-agent' => self::HTTP_USER_AGENT,
			'headers'    => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			),
			'body'       => wp_json_encode( array(
				'range'          => $sheet_name,
				'majorDimension' => 'ROWS',
				'values'         => array( $row ),
			) ),
		);

		$res = wp_remote_post( $append_url, $append_args );

		// A 400 almost always means the target tab doesn't exist (Sheets won't
		// auto-create it). Create the tab once, then retry the append — so any
		// Sheet/Tab Name the admin types just works.
		if ( ! is_wp_error( $res ) && 400 === (int) wp_remote_retrieve_response_code( $res )
			&& $this->googlesheets_add_tab( $spreadsheet_id, $sheet_name, $token ) ) {
			wp_remote_post( $append_url, $append_args );
		}
	}

	/**
	 * Creates a worksheet (tab) in a spreadsheet via the Sheets batchUpdate API.
	 *
	 * Used by {@see dispatch_googlesheets()} when an append targets a tab that
	 * doesn't exist yet. Returns false (no retry) when the tab already exists or
	 * the call fails — the dispatch then simply no-ops, as before.
	 *
	 * @param string $spreadsheet_id Spreadsheet ID.
	 * @param string $sheet_name     Tab title to create.
	 * @param string $token          Google access token.
	 * @return bool True when the tab was created.
	 */
	private function googlesheets_add_tab( string $spreadsheet_id, string $sheet_name, string $token ): bool {
		$r = wp_remote_post(
			'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $spreadsheet_id ) . ':batchUpdate',
			array(
				'timeout'    => 20,
				'user-agent' => self::HTTP_USER_AGENT,
				'headers'    => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'       => wp_json_encode( array(
					'requests' => array(
						array( 'addSheet' => array( 'properties' => array( 'title' => $sheet_name ) ) ),
					),
				) ),
			)
		);

		return ! is_wp_error( $r ) && 200 === (int) wp_remote_retrieve_response_code( $r );
	}

	/**
	 * Slack — post a notification via incoming webhook.
	 *
	 * @param array<string, mixed> $cfg        Integration config.
	 * @param array<string, mixed> $entry_data Submitted field data.
	 * @param int                  $entry_id   Entry ID.
	 * @param int                  $form_id    Form ID.
	 * @return void
	 */
	public function dispatch_slack( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$webhook_url = trim( (string) ( $cfg['slack_webhook_url'] ?? '' ) );

		if ( ! $webhook_url ) {
			return;
		}

		$tpl = trim( (string) ( $cfg['slack_message_tpl'] ?? '' ) );

		if ( $tpl ) {
			// Replace {{field_label}} placeholders.
			$message = $tpl;
			foreach ( $entry_data as $field_id => $field ) {
				if ( ! is_array( $field ) ) continue;
				$label = isset( $field['label'] ) ? sanitize_key( str_replace( ' ', '_', strtolower( (string) $field['label'] ) ) ) : $field_id;
				$val   = $field['value'] ?? '';
				$val   = is_array( $val ) ? implode( ', ', $val ) : (string) $val;
				$message = str_replace( '{{' . $label . '}}', $val, $message );
				$message = str_replace( '{{' . $field_id . '}}', $val, $message );
			}
		} else {
			// Auto-format all fields as a bulleted list.
			$lines = array( '*New BoldForm submission* (Form #' . $form_id . ')' );
			foreach ( $entry_data as $field_id => $field ) {
				if ( ! is_array( $field ) ) continue;
				$label = isset( $field['label'] ) ? (string) $field['label'] : $field_id;
				$val   = $field['value'] ?? '';
				$val   = is_array( $val ) ? implode( ', ', $val ) : (string) $val;
				$lines[] = '• *' . $label . ':* ' . $val;
			}
			$message = implode( "\n", $lines );
		}

		wp_remote_post(
			$webhook_url,
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'text' => $message ) ),
			)
		);
	}

	// =========================================================================
	// Dispatch: Newsletter (new)
	// =========================================================================

	public function dispatch_aweber( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$api_key = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$list_id = trim( (string) ( $cfg['list_id'] ?? '' ) );
		$email   = $this->get_field_value( $entry_data, $cfg['email_field'] ?? '' );
		if ( ! $api_key || ! $list_id || ! is_email( $email ) ) return;

		$body = array( 'email' => $email );
		$fname = $this->get_field_value( $entry_data, $cfg['fname_field'] ?? '' );
		if ( $fname ) $body['name'] = $fname;
		if ( ! empty( $cfg['tags'] ) ) $body['tags'] = array_filter( array_map( 'trim', explode( ',', (string) $cfg['tags'] ) ) );

		wp_remote_post( "https://api.aweber.com/1.0/accounts/1/lists/{$list_id}/subscribers", array(
			'timeout' => 15,
			'headers' => array( 'Authorization' => 'Bearer ' . $api_key, 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( $body ),
		) );
	}

	public function dispatch_getresponse( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$api_key = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$list_id = trim( (string) ( $cfg['list_id'] ?? '' ) );
		$email   = $this->get_field_value( $entry_data, $cfg['email_field'] ?? '' );
		if ( ! $api_key || ! $list_id || ! is_email( $email ) ) return;

		$body = array( 'email' => $email, 'campaign' => array( 'campaignId' => $list_id ) );
		$fname = $this->get_field_value( $entry_data, $cfg['fname_field'] ?? '' );
		if ( $fname ) $body['name'] = $fname;
		if ( ! empty( $cfg['tags'] ) ) {
			$body['tags'] = array_values( array_filter( array_map( 'trim', explode( ',', (string) $cfg['tags'] ) ) ) );
		}

		wp_remote_post( 'https://api.getresponse.com/v3/contacts', array(
			'timeout' => 15,
			'headers' => array( 'X-Auth-Token' => 'api-key ' . $api_key, 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( $body ),
		) );
	}

	public function dispatch_mailerlite( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$api_key = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$group   = trim( (string) ( $cfg['list_id'] ?? '' ) );
		$email   = $this->get_field_value( $entry_data, $cfg['email_field'] ?? '' );
		if ( ! $api_key || ! $group || ! is_email( $email ) ) return;

		$body = array( 'email' => $email );
		$fname = $this->get_field_value( $entry_data, $cfg['fname_field'] ?? '' );
		$lname = $this->get_field_value( $entry_data, $cfg['lname_field'] ?? '' );
		if ( $fname ) $body['fields']['name']      = $fname;
		if ( $lname ) $body['fields']['last_name']  = $lname;

		wp_remote_post( "https://connect.mailerlite.com/api/subscribers", array(
			'timeout'    => 15,
			'user-agent' => self::HTTP_USER_AGENT,
			'headers'    => array( 'Authorization' => 'Bearer ' . $api_key, 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
			'body'       => wp_json_encode( array_merge( $body, array( 'groups' => array( $group ) ) ) ),
		) );
	}

	public function dispatch_constantcontact( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$token   = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$list_id = trim( (string) ( $cfg['list_id'] ?? '' ) );
		$email   = $this->get_field_value( $entry_data, $cfg['email_field'] ?? '' );
		if ( ! $token || ! $list_id || ! is_email( $email ) ) return;

		$body = array( 'email_address' => array( 'address' => $email ), 'list_memberships' => array( $list_id ) );
		$fname = $this->get_field_value( $entry_data, $cfg['fname_field'] ?? '' );
		$lname = $this->get_field_value( $entry_data, $cfg['lname_field'] ?? '' );
		if ( $fname ) $body['first_name'] = $fname;
		if ( $lname ) $body['last_name']  = $lname;

		wp_remote_post( 'https://api.cc.email/v3/contacts/sign_up_form', array(
			'timeout' => 15,
			'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( $body ),
		) );
	}

	public function dispatch_drip( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$api_key    = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$account_id = trim( (string) ( $cfg['drip_account_id'] ?? '' ) );
		$email      = $this->get_field_value( $entry_data, $cfg['email_field'] ?? '' );
		if ( ! $api_key || ! $account_id || ! is_email( $email ) ) return;

		$subscriber = array( 'email' => $email );
		$fname = $this->get_field_value( $entry_data, $cfg['fname_field'] ?? '' );
		if ( $fname ) $subscriber['first_name'] = $fname;
		if ( ! empty( $cfg['tags'] ) ) $subscriber['tags'] = array_filter( array_map( 'trim', explode( ',', (string) $cfg['tags'] ) ) );

		wp_remote_post( "https://api.getdrip.com/v2/{$account_id}/subscribers", array(
			'timeout' => 15,
			'headers' => array( 'Authorization' => 'Basic ' . base64_encode( $api_key . ':' ), 'Content-Type' => 'application/json' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'body'    => wp_json_encode( array( 'subscribers' => array( $subscriber ) ) ),
		) );
	}

	public function dispatch_moosend( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$api_key = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$list_id = trim( (string) ( $cfg['list_id'] ?? '' ) );
		$email   = $this->get_field_value( $entry_data, $cfg['email_field'] ?? '' );
		if ( ! $api_key || ! $list_id || ! is_email( $email ) ) return;

		$body = array( 'Email' => $email );
		$fname = $this->get_field_value( $entry_data, $cfg['fname_field'] ?? '' );
		if ( $fname ) $body['Name'] = $fname;

		wp_remote_post( "https://api.moosend.com/v3/subscribers/{$list_id}/subscribe.json?apikey={$api_key}", array(
			'timeout' => 15,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( $body ),
		) );
	}

	// =========================================================================
	// Dispatch: CRM (new)
	// =========================================================================

	public function dispatch_zoho( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$token  = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$domain = trim( (string) ( $cfg['zoho_domain'] ?? 'zoho.com' ) );
		$email  = $this->get_field_value( $entry_data, $cfg['email_field'] ?? '' );
		if ( ! $token || ! is_email( $email ) ) return;

		$record = array( 'Email' => $email );
		$fname  = $this->get_field_value( $entry_data, $cfg['fname_field'] ?? '' );
		$lname  = $this->get_field_value( $entry_data, $cfg['lname_field'] ?? '' );
		if ( $fname ) $record['First_Name'] = $fname;
		if ( $lname ) $record['Last_Name']  = $lname;

		wp_remote_post( "https://www.zohoapis.{$domain}/crm/v2/Leads", array(
			'timeout' => 15,
			'headers' => array( 'Authorization' => 'Zoho-oauthtoken ' . $token, 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'data' => array( $record ) ) ),
		) );
	}

	public function dispatch_helpscout( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$api_key = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$mailbox = trim( (string) ( $cfg['list_id'] ?? '' ) );
		$email   = $this->get_field_value( $entry_data, $cfg['email_field'] ?? '' );
		if ( ! $api_key || ! $mailbox || ! is_email( $email ) ) return;

		$body = array(
			'type'     => 'email',
			'customer' => array( 'email' => $email ),
			'mailboxId'=> (int) $mailbox,
			'subject'  => 'New BoldForm submission',
			'threads'  => array( array( 'type' => 'customer', 'customer' => array( 'email' => $email ), 'text' => $this->format_entry_text( $entry_data ) ) ),
		);

		wp_remote_post( 'https://api.helpscout.net/v2/conversations', array(
			'timeout' => 15,
			'headers' => array( 'Authorization' => 'Bearer ' . $api_key, 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( $body ),
		) );
	}

	public function dispatch_fluentcrm( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		if ( ! function_exists( 'FluentCrmApi' ) ) return;

		$email = $this->get_field_value( $entry_data, $cfg['email_field'] ?? '' );
		if ( ! is_email( $email ) ) return;

		$data = array( 'email' => $email, 'status' => 'subscribed' );
		$fname = $this->get_field_value( $entry_data, $cfg['fname_field'] ?? '' );
		$lname = $this->get_field_value( $entry_data, $cfg['lname_field'] ?? '' );
		if ( $fname ) $data['first_name'] = $fname;
		if ( $lname ) $data['last_name']  = $lname;

		$list_id = trim( (string) ( $cfg['list_id'] ?? '' ) );
		if ( $list_id ) $data['lists'] = array( (int) $list_id );

		if ( ! empty( $cfg['tags'] ) ) {
			$tag_names = array_filter( array_map( 'trim', explode( ',', (string) $cfg['tags'] ) ) );
			if ( $tag_names ) $data['tags'] = $tag_names;
		}

		FluentCrmApi( 'contacts' )->createOrUpdate( $data );
	}

	public function dispatch_salesforce( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$token    = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$instance = rtrim( trim( (string) ( $cfg['sf_instance_url'] ?? '' ) ), '/' );
		$email    = $this->get_field_value( $entry_data, $cfg['email_field'] ?? '' );
		if ( ! $token || ! $instance || ! is_email( $email ) ) return;

		$body = array( 'Email' => $email );
		$fname = $this->get_field_value( $entry_data, $cfg['fname_field'] ?? '' );
		$lname = $this->get_field_value( $entry_data, $cfg['lname_field'] ?? '' );
		if ( $fname ) $body['FirstName'] = $fname;
		$body['LastName'] = $lname ?: 'Unknown';
		$body['Company']  = 'BoldForm Lead';

		wp_remote_post( $instance . '/services/data/v57.0/sobjects/Lead/', array(
			'timeout' => 15,
			'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( $body ),
		) );
	}

	public function dispatch_pipedrive( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$api_key = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$domain  = $this->normalize_pipedrive_domain( (string) ( $cfg['pipedrive_domain'] ?? '' ) );
		$email   = $this->get_field_value( $entry_data, $cfg['email_field'] ?? '' );
		if ( ! $api_key || ! $domain || ! is_email( $email ) ) return;

		$body = array( 'email' => array( array( 'value' => $email, 'primary' => true ) ) );
		$fname = $this->get_field_value( $entry_data, $cfg['fname_field'] ?? '' );
		$lname = $this->get_field_value( $entry_data, $cfg['lname_field'] ?? '' );
		$body['name'] = trim( ( $fname ? $fname : '' ) . ' ' . ( $lname ? $lname : '' ) ) ?: $email;

		wp_remote_post( "https://{$domain}.pipedrive.com/api/v1/persons?api_token={$api_key}", array(
			'timeout' => 15,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( $body ),
		) );
	}

	public function dispatch_freshsales( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$api_key = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$domain  = $this->normalize_api_host( (string) ( $cfg['freshsales_domain'] ?? '' ) );
		$email   = $this->get_field_value( $entry_data, $cfg['email_field'] ?? '' );
		if ( ! $api_key || ! $domain || ! is_email( $email ) ) return;

		$body = array( 'lead' => array( 'email' => $email ) );
		$fname = $this->get_field_value( $entry_data, $cfg['fname_field'] ?? '' );
		$lname = $this->get_field_value( $entry_data, $cfg['lname_field'] ?? '' );
		if ( $fname ) $body['lead']['first_name'] = $fname;
		if ( $lname ) $body['lead']['last_name']  = $lname;

		wp_remote_post( "https://{$domain}/crm/sales/api/leads", array(
			'timeout' => 15,
			'headers' => array( 'Authorization' => 'Token token=' . $api_key, 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( $body ),
		) );
	}

	public function dispatch_monday( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$api_key  = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$board_id = trim( (string) ( $cfg['monday_board_id'] ?? '' ) );
		if ( ! $api_key || ! $board_id ) return;

		$group_id = trim( (string) ( $cfg['monday_group_id'] ?? '' ) );
		$vals     = array();
		foreach ( $entry_data as $fid => $field ) {
			if ( ! is_array( $field ) ) continue;
			$label = isset( $field['label'] ) ? (string) $field['label'] : $fid;
			$val   = $field['value'] ?? '';
			$vals[] = $label . ': ' . ( is_array( $val ) ? implode( ', ', $val ) : (string) $val );
		}
		$item_name = 'BoldForm #' . $entry_id;
		$col_vals  = wp_json_encode( (object) array( 'long_text' => implode( "\n", $vals ) ) );
		$col_vals_escaped = str_replace( '"', '\\"', $col_vals );

		$query = 'mutation { create_item( board_id: ' . (int) $board_id
			. ( $group_id ? ', group_id: "' . esc_attr( $group_id ) . '"' : '' )
			. ', item_name: "' . esc_attr( $item_name ) . '"'
			. ', column_values: "' . $col_vals_escaped . '"'
			. ' ) { id } }';

		wp_remote_post( 'https://api.monday.com/v2', array(
			'timeout' => 15,
			'headers' => array( 'Authorization' => $api_key, 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'query' => $query ) ),
		) );
	}

	// =========================================================================
	// Dispatch: Productivity
	// =========================================================================

	public function dispatch_notion( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$token = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$db_id = trim( (string) ( $cfg['notion_database_id'] ?? '' ) );
		if ( ! $token || ! $db_id ) return;

		$properties = array();
		foreach ( $entry_data as $fid => $field ) {
			if ( ! is_array( $field ) ) continue;
			$label = isset( $field['label'] ) ? (string) $field['label'] : $fid;
			$val   = $field['value'] ?? '';
			$val   = is_array( $val ) ? implode( ', ', $val ) : (string) $val;
			$properties[ $label ] = array( 'rich_text' => array( array( 'text' => array( 'content' => mb_substr( $val, 0, 2000 ) ) ) ) );
		}

		wp_remote_post( 'https://api.notion.com/v1/pages', array(
			'timeout' => 20,
			'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json', 'Notion-Version' => '2022-06-28' ),
			'body'    => wp_json_encode( array( 'parent' => array( 'database_id' => $db_id ), 'properties' => $properties ) ),
		) );
	}

	public function dispatch_airtable( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$token  = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$base   = trim( (string) ( $cfg['airtable_base_id'] ?? '' ) );
		$table  = trim( (string) ( $cfg['airtable_table_name'] ?? '' ) );
		if ( ! $token || ! $base || ! $table ) return;

		$fields = array();
		foreach ( $entry_data as $fid => $field ) {
			if ( ! is_array( $field ) ) continue;
			$label = isset( $field['label'] ) ? (string) $field['label'] : $fid;
			$val   = $field['value'] ?? '';
			$fields[ $label ] = is_array( $val ) ? implode( ', ', $val ) : (string) $val;
		}

		wp_remote_post( 'https://api.airtable.com/v0/' . rawurlencode( $base ) . '/' . rawurlencode( $table ), array(
			'timeout' => 15,
			'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'fields' => $fields ) ),
		) );
	}

	public function dispatch_trello( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$api_key = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$token   = trim( (string) ( $cfg['trello_token'] ?? '' ) );
		$list_id = trim( (string) ( $cfg['trello_list_id'] ?? '' ) );
		if ( ! $api_key || ! $token || ! $list_id ) return;

		wp_remote_post( 'https://api.trello.com/1/cards', array(
			'timeout' => 15,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array(
				'key'    => $api_key,
				'token'  => $token,
				'idList' => $list_id,
				'name'   => 'BoldForm submission #' . $entry_id,
				'desc'   => $this->format_entry_text( $entry_data ),
			) ),
		) );
	}

	public function dispatch_asana( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$token   = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$project = trim( (string) ( $cfg['asana_project_id'] ?? '' ) );
		if ( ! $token || ! $project ) return;

		wp_remote_post( 'https://app.asana.com/api/1.0/tasks', array(
			'timeout' => 15,
			'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'data' => array(
				'projects' => array( $project ),
				'name'     => 'BoldForm submission #' . $entry_id,
				'notes'    => $this->format_entry_text( $entry_data ),
			) ) ),
		) );
	}

	// =========================================================================
	// Dispatch: Automation (webhooks)
	// =========================================================================

	public function dispatch_zapier( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$this->dispatch_generic_webhook( $cfg['zapier_webhook_url'] ?? '', $entry_data, $entry_id );
	}

	public function dispatch_make( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$this->dispatch_generic_webhook( $cfg['make_webhook_url'] ?? '', $entry_data, $entry_id );
	}

	public function dispatch_pabbly( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$this->dispatch_generic_webhook( $cfg['pabbly_webhook_url'] ?? '', $entry_data, $entry_id );
	}

	// =========================================================================
	// Dispatch: Messaging
	// =========================================================================

	public function dispatch_discord( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$url = trim( (string) ( $cfg['discord_webhook_url'] ?? '' ) );
		if ( ! $url ) return;

		$message = $this->build_message( $cfg['discord_message_tpl'] ?? '', $entry_data, $form_id );

		wp_remote_post( $url, array(
			'timeout' => 15,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'content' => $message ) ),
		) );
	}

	public function dispatch_telegram( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$bot_token = trim( (string) ( $cfg['telegram_bot_token'] ?? '' ) );
		$chat_id   = trim( (string) ( $cfg['telegram_chat_id'] ?? '' ) );
		if ( ! $bot_token || ! $chat_id ) return;

		$message = $this->build_message( $cfg['telegram_message_tpl'] ?? '', $entry_data, $form_id );

		wp_remote_post( "https://api.telegram.org/bot{$bot_token}/sendMessage", array(
			'timeout' => 15,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'chat_id' => $chat_id, 'text' => $message, 'parse_mode' => 'HTML' ) ),
		) );
	}

	public function dispatch_msteams( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$url = trim( (string) ( $cfg['msteams_webhook_url'] ?? '' ) );
		if ( ! $url ) return;

		$message = $this->build_message( $cfg['msteams_message_tpl'] ?? '', $entry_data, $form_id );

		wp_remote_post( $url, array(
			'timeout' => 15,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'text' => $message ) ),
		) );
	}

	// =========================================================================
	// Dispatch: Payment
	// =========================================================================

	public function dispatch_stripe( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$secret = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$email  = $this->get_field_value( $entry_data, $cfg['email_field'] ?? '' );
		if ( ! $secret ) return;

		// Create or retrieve a customer.
		$customer_body = array( 'metadata[boldform_entry]' => $entry_id );
		if ( is_email( $email ) ) $customer_body['email'] = $email;
		$fname = $this->get_field_value( $entry_data, $cfg['fname_field'] ?? '' );
		$lname = $this->get_field_value( $entry_data, $cfg['lname_field'] ?? '' );
		if ( $fname || $lname ) $customer_body['name'] = trim( $fname . ' ' . $lname );

		wp_remote_post( 'https://api.stripe.com/v1/customers', array(
			'timeout' => 15,
			'headers' => array( 'Authorization' => 'Basic ' . base64_encode( $secret . ':' ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'body'    => $customer_body,
		) );
	}

	public function dispatch_paypal( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$client_id = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$secret    = trim( (string) ( $cfg['paypal_secret'] ?? '' ) );
		$mode      = trim( (string) ( $cfg['paypal_mode'] ?? 'sandbox' ) );
		if ( ! $client_id || ! $secret ) return;

		$base = 'live' === $mode ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';

		// Get access token.
		$auth_response = wp_remote_post( $base . '/v1/oauth2/token', array(
			'timeout' => 15,
			'headers' => array( 'Authorization' => 'Basic ' . base64_encode( $client_id . ':' . $secret ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'body'    => array( 'grant_type' => 'client_credentials' ),
		) );

		if ( is_wp_error( $auth_response ) ) return;
		$auth_body = json_decode( wp_remote_retrieve_body( $auth_response ), true );
		$token     = $auth_body['access_token'] ?? '';
		if ( ! $token ) return;

		// Log submission as a metadata order note (no actual payment — that requires frontend checkout flow).
		$email = $this->get_field_value( $entry_data, $cfg['email_field'] ?? '' );
		wp_remote_post( $base . '/v2/checkout/orders', array(
			'timeout' => 15,
			'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array(
				'intent'         => 'CAPTURE',
				'purchase_units' => array( array(
					'description' => 'BoldForm submission #' . $entry_id,
					'amount'      => array( 'currency_code' => 'USD', 'value' => '0.00' ),
				) ),
				'payer'          => is_email( $email ) ? array( 'email_address' => $email ) : null,
			) ),
		) );
	}

	// =========================================================================
	// Dispatch: Storage
	// =========================================================================

	public function dispatch_dropbox( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$token  = trim( (string) ( $cfg['api_key'] ?? '' ) );
		$folder = rtrim( trim( (string) ( $cfg['dropbox_folder'] ?? '/BoldForm' ) ), '/' );
		if ( ! $token ) return;

		$content = $this->format_entry_text( $entry_data );
		$path    = $folder . '/entry-' . $entry_id . '.txt';

		wp_remote_post( 'https://content.dropboxapi.com/2/files/upload', array(
			'timeout' => 20,
			'headers' => array(
				'Authorization'   => 'Bearer ' . $token,
				'Content-Type'    => 'application/octet-stream',
				'Dropbox-API-Arg' => wp_json_encode( array( 'path' => $path, 'mode' => 'add', 'autorename' => true ) ),
			),
			'body'    => $content,
		) );
	}

	public function dispatch_googledrive( array $cfg, array $entry_data, int $entry_id, int $form_id ): void {
		$sa_json   = (string) ( $cfg['gs_service_account'] ?? '' );
		$folder_id = trim( (string) ( $cfg['googledrive_folder_id'] ?? '' ) );

		$sa = json_decode( $sa_json, true );
		if ( ! is_array( $sa ) || empty( $sa['client_email'] ) || empty( $sa['private_key'] ) || ! $folder_id ) return;

		$token = $this->get_google_access_token_with_scope( $sa, 'https://www.googleapis.com/auth/drive.file' );
		if ( ! $token ) return;

		$content  = $this->format_entry_text( $entry_data );
		$metadata = wp_json_encode( array( 'name' => 'entry-' . $entry_id . '.txt', 'parents' => array( $folder_id ) ) );
		$boundary = wp_generate_uuid4();

		$body = "--{$boundary}\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n{$metadata}\r\n--{$boundary}\r\nContent-Type: text/plain\r\n\r\n{$content}\r\n--{$boundary}--";

		wp_remote_post( 'https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart', array(
			'timeout' => 20,
			'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'multipart/related; boundary=' . $boundary ),
			'body'    => $body,
		) );
	}

	// =========================================================================
	// API key validation / list-fetch for builder AJAX
	// =========================================================================

	public function fetch_activecampaign_lists( $result, string $type, string $api_key, array $extra = array() ) {
		$key    = trim( $api_key );
		$ac_url = rtrim( trim( (string) ( $extra['ac_url'] ?? '' ) ), '/' );

		if ( ! $ac_url || ! $key ) {
			return new WP_Error( 'ac_error', 'Account URL and API Key are required.' );
		}

		$response = wp_remote_get(
			$ac_url . '/api/3/lists?limit=100',
			array(
				'timeout' => 15,
				'headers' => array( 'Api-Token' => $key, 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $response ) ) return $response;

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code !== 200 || ! isset( $body['lists'] ) ) {
			return new WP_Error( 'ac_error', $body['message'] ?? 'Invalid credentials.' );
		}

		return array_map( static fn( $l ) => array( 'id' => (string) $l['id'], 'name' => (string) $l['name'] ), (array) $body['lists'] );
	}

	/**
	 * Kit (ConvertKit) — fetch forms.
	 *
	 * @param mixed  $result  Existing result.
	 * @param string $type    Integration type.
	 * @param string $api_key ConvertKit API key.
	 * @return array<int, array{id:string,name:string}>|WP_Error
	 */
	public function fetch_convertkit_forms( $result, string $type, string $api_key, array $extra = array() ) {
		$response = wp_remote_get(
			'https://api.convertkit.com/v3/forms?api_key=' . urlencode( trim( $api_key ) ),
			array( 'timeout' => 15 )
		);

		if ( is_wp_error( $response ) ) return $response;

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code !== 200 || ! isset( $body['forms'] ) ) {
			return new WP_Error( 'ck_error', $body['message'] ?? 'Invalid API key.' );
		}

		return array_map( static fn( $f ) => array( 'id' => (string) $f['id'], 'name' => (string) $f['name'] ), (array) $body['forms'] );
	}

	/**
	 * HubSpot — validate token (returns a pseudo-list with portal info).
	 *
	 * @param mixed  $result  Existing result.
	 * @param string $type    Integration type.
	 * @param string $api_key HubSpot private app token.
	 * @return array<int, array{id:string,name:string}>|WP_Error
	 */
	public function fetch_hubspot_validate( $result, string $type, string $api_key, array $extra = array() ) {
		$response = wp_remote_get(
			'https://api.hubapi.com/integrations/v1/me',
			array(
				'timeout' => 15,
				'headers' => array( 'Authorization' => 'Bearer ' . trim( $api_key ) ),
			)
		);

		if ( is_wp_error( $response ) ) return $response;

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code !== 200 ) {
			return new WP_Error( 'hs_error', $body['message'] ?? 'Invalid API token.' );
		}

		$portal = (string) ( $body['portalId'] ?? 'unknown' );
		return array( array( 'id' => $portal, 'name' => 'Portal ' . $portal ) );
	}

	/**
	 * Extracts a Google spreadsheet ID from a raw value that may be a full URL.
	 *
	 * Admins routinely paste the whole sheet URL
	 * (https://docs.google.com/spreadsheets/d/<ID>/edit?usp=…) into the
	 * "Spreadsheet ID" field, so accept both that and a bare ID. Returns '' when
	 * nothing usable is found.
	 *
	 * @param string $raw Raw field value (URL or bare ID).
	 * @return string Spreadsheet ID, or '' when none.
	 */
	/**
	 * Normalize a Pipedrive "company domain" down to the bare subdomain.
	 *
	 * Accepts anything a user might paste — "yourcompany",
	 * "yourcompany.pipedrive.com", "https://yourcompany.pipedrive.com/",
	 * or a full URL with a path — and returns just "yourcompany". Prevents the
	 * "cURL error 6: Could not resolve host: https" caused by prepending a
	 * scheme to a value that already contains one.
	 *
	 * @param string $raw Raw company-domain field value.
	 * @return string Bare subdomain, or '' if it cannot be derived.
	 */
	private function normalize_pipedrive_domain( string $raw ): string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}
		// Drop scheme and everything from the first slash onward.
		$raw = preg_replace( '#^[a-zA-Z][a-zA-Z0-9+.-]*://#', '', $raw );
		$raw = preg_replace( '#[/?].*$#', '', (string) $raw );
		// Strip a trailing ".pipedrive.com" (any case) to leave the subdomain.
		$raw = preg_replace( '#\.pipedrive\.com$#i', '', (string) $raw );
		// Keep only valid subdomain characters.
		if ( preg_match( '#^([a-zA-Z0-9-]+)#', (string) $raw, $m ) ) {
			return strtolower( $m[1] );
		}
		return '';
	}

	/**
	 * Normalize a user-supplied API host down to a bare hostname.
	 *
	 * Accepts "host", "host/path", "https://host/", or a full URL and returns
	 * just "host" (lower-cased, scheme + path + trailing slash stripped). Use
	 * for fields that expect a full host like "yourdomain.myfreshworks.com" —
	 * prevents the "cURL error 6: Could not resolve host: https" caused by
	 * prepending "https://" to a value that already contains a scheme.
	 *
	 * @param string $raw Raw host/URL field value.
	 * @return string Bare hostname, or '' if it cannot be derived.
	 */
	private function normalize_api_host( string $raw ): string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}
		// Drop scheme and everything from the first slash, '?' or '#' onward.
		$raw = preg_replace( '#^[a-zA-Z][a-zA-Z0-9+.-]*://#', '', $raw );
		$raw = preg_replace( '~[/?\#].*$~', '', (string) $raw );
		return strtolower( trim( (string) $raw ) );
	}

	private function extract_spreadsheet_id( string $raw ): string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}
		if ( preg_match( '#/spreadsheets/d/([a-zA-Z0-9_-]+)#', $raw, $m ) ) {
			return $m[1];
		}
		// Bare ID — strip any stray trailing path/query (e.g. "<ID>/edit").
		if ( preg_match( '#^([a-zA-Z0-9_-]+)#', $raw, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Google Sheets — validate the connection against the admin-supplied sheet.
	 *
	 * Validates by reading the supplied spreadsheet's tab list via the Sheets API.
	 * This needs ONLY the Sheets API (not the Drive API) plus the sheet being
	 * shared with the service-account email — so it works without enabling the
	 * Drive API. (The previous Drive "list all spreadsheets" approach failed with
	 * a 403 whenever the project hadn't enabled the separate Drive API.)
	 *
	 * @param mixed  $result  Existing result.
	 * @param string $type    Integration type.
	 * @param string $api_key Service-account JSON blob (used as "api_key" for transport).
	 * @param array  $extra   Other fields (gs_service_account, gs_spreadsheet_id).
	 * @return array<int, array{id:string,name:string}>|WP_Error Tab names, or error.
	 */
	public function fetch_googlesheets_validate( $result, string $type, string $api_key, array $extra = array() ) {
		// Service account JSON may come as api_key or in extra.gs_service_account.
		$json = trim( $api_key ) ?: trim( (string) ( $extra['gs_service_account'] ?? '' ) );
		$sa   = json_decode( $json, true );
		if ( ! is_array( $sa ) || empty( $sa['client_email'] ) || empty( $sa['private_key'] ) ) {
			return new WP_Error( 'gs_error', 'Invalid service account JSON. Paste the full JSON key file contents.' );
		}

		$spreadsheet_id = $this->extract_spreadsheet_id( (string) ( $extra['gs_spreadsheet_id'] ?? '' ) );
		if ( '' === $spreadsheet_id ) {
			return new WP_Error( 'gs_error', 'Enter the Spreadsheet ID or URL, then test the connection.' );
		}

		$token = $this->get_google_access_token( $sa );
		if ( ! $token ) {
			return new WP_Error( 'gs_error', 'Could not obtain Google access token. Check service account permissions.' );
		}

		$response = wp_remote_get(
			'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode( $spreadsheet_id ) . '?fields=sheets.properties.title',
			array(
				'timeout'    => 15,
				'user-agent' => self::HTTP_USER_AGENT,
				'headers'    => array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $response ) ) return $response;

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 403 === $code ) {
			return new WP_Error( 'gs_error', 'Access denied. Share the spreadsheet with ' . $sa['client_email'] . ' (Editor access).' );
		}
		if ( 404 === $code ) {
			return new WP_Error( 'gs_error', 'Spreadsheet not found. Check the ID/URL and that it is shared with ' . $sa['client_email'] . '.' );
		}
		if ( 200 !== $code || ! isset( $body['sheets'] ) ) {
			$msg = isset( $body['error']['message'] ) ? (string) $body['error']['message'] : 'Could not read the spreadsheet.';
			return new WP_Error( 'gs_error', $msg );
		}

		// Return the tab names. The Sheets def uses a free-text "Sheet / Tab Name"
		// field (no dropdown), so this primarily confirms the connection works.
		return array_map(
			static fn( $s ) => array(
				'id'   => (string) ( $s['properties']['title'] ?? '' ),
				'name' => (string) ( $s['properties']['title'] ?? '' ),
			),
			(array) $body['sheets']
		);
	}

	/**
	 * Slack — validate webhook URL by sending a ping.
	 *
	 * @param mixed  $result  Existing result.
	 * @param string $type    Integration type.
	 * @param string $api_key Incoming webhook URL (used as "api_key" for transport).
	 * @return array<int, array{id:string,name:string}>|WP_Error
	 */
	public function fetch_slack_validate( $result, string $type, string $api_key, array $extra = array() ) {
		// Webhook URL may come as api_key or in extra.slack_webhook_url.
		$webhook_url = trim( $api_key ) ?: trim( (string) ( $extra['slack_webhook_url'] ?? '' ) );

		if ( ! filter_var( $webhook_url, FILTER_VALIDATE_URL ) ) {
			return new WP_Error( 'slack_error', 'Please enter a valid Slack incoming webhook URL.' );
		}

		$response = wp_remote_post(
			$webhook_url,
			array(
				'timeout' => 10,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'text' => ':white_check_mark: BoldForm connected successfully.' ) ),
			)
		);

		if ( is_wp_error( $response ) ) return $response;

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );

		if ( $code !== 200 || $body !== 'ok' ) {
			return new WP_Error( 'slack_error', 'Slack webhook test failed. Check the URL and try again.' );
		}

		return array( array( 'id' => 'webhook', 'name' => 'Slack Webhook (active)' ) );
	}

	// ── Newsletter fetch (new) ──

	public function fetch_aweber_lists( $result, string $type, string $api_key, array $extra = array() ) {
		$r = wp_remote_get( 'https://api.aweber.com/1.0/accounts/1/lists', array( 'timeout' => 15, 'headers' => array( 'Authorization' => 'Bearer ' . trim( $api_key ) ) ) );
		if ( is_wp_error( $r ) ) return $r;
		$body = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) return new WP_Error( 'aweber', $body['error']['message'] ?? 'Invalid token.' );
		return array_map( static fn( $l ) => array( 'id' => (string) $l['id'], 'name' => (string) $l['name'] ), (array) ( $body['entries'] ?? array() ) );
	}

	public function fetch_getresponse_lists( $result, string $type, string $api_key, array $extra = array() ) {
		$r = wp_remote_get( 'https://api.getresponse.com/v3/campaigns', array( 'timeout' => 15, 'headers' => array( 'X-Auth-Token' => 'api-key ' . trim( $api_key ) ) ) );
		if ( is_wp_error( $r ) ) return $r;
		$body = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) return new WP_Error( 'getresponse', 'Invalid API key.' );
		return array_map( static fn( $c ) => array( 'id' => (string) $c['campaignId'], 'name' => (string) $c['name'] ), (array) $body );
	}

	public function fetch_mailerlite_groups( $result, string $type, string $api_key, array $extra = array() ) {
		$r = wp_remote_get( 'https://connect.mailerlite.com/api/groups?limit=100', array(
			'timeout'    => 15,
			'user-agent' => self::HTTP_USER_AGENT,
			'headers'    => array( 'Authorization' => 'Bearer ' . trim( $api_key ), 'Accept' => 'application/json' ),
		) );
		if ( is_wp_error( $r ) ) return $r;
		$body = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) return new WP_Error( 'mailerlite', 'Invalid API key.' );
		return array_map( static fn( $g ) => array( 'id' => (string) $g['id'], 'name' => (string) $g['name'] ), (array) ( $body['data'] ?? array() ) );
	}

	public function fetch_constantcontact_lists( $result, string $type, string $api_key, array $extra = array() ) {
		$r = wp_remote_get( 'https://api.cc.email/v3/contact_lists', array( 'timeout' => 15, 'headers' => array( 'Authorization' => 'Bearer ' . trim( $api_key ) ) ) );
		if ( is_wp_error( $r ) ) return $r;
		$body = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) return new WP_Error( 'cc', 'Invalid access token.' );
		return array_map( static fn( $l ) => array( 'id' => (string) $l['list_id'], 'name' => (string) $l['name'] ), (array) ( $body['lists'] ?? array() ) );
	}

	public function fetch_drip_validate( $result, string $type, string $api_key, array $extra = array() ) {
		$r = wp_remote_get( 'https://api.getdrip.com/v2/accounts', array( 'timeout' => 15, 'headers' => array( 'Authorization' => 'Basic ' . base64_encode( trim( $api_key ) . ':' ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		if ( is_wp_error( $r ) ) return $r;
		$body = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) return new WP_Error( 'drip', 'Invalid API token.' );
		return array_map( static fn( $a ) => array( 'id' => (string) $a['id'], 'name' => (string) $a['name'] ), (array) ( $body['accounts'] ?? array() ) );
	}

	public function fetch_moosend_lists( $result, string $type, string $api_key, array $extra = array() ) {
		$r = wp_remote_get( 'https://api.moosend.com/v3/lists.json?apikey=' . urlencode( trim( $api_key ) ), array( 'timeout' => 15 ) );
		if ( is_wp_error( $r ) ) return $r;
		$body = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( ! isset( $body['Context']['MailingLists'] ) ) return new WP_Error( 'moosend', 'Invalid API key.' );
		return array_map( static fn( $l ) => array( 'id' => (string) $l['ID'], 'name' => (string) $l['Name'] ), (array) $body['Context']['MailingLists'] );
	}

	// ── CRM fetch (new) ──

	public function fetch_zoho_validate( $result, string $type, string $api_key, array $extra = array() ) {
		$domain = trim( (string) ( $extra['zoho_domain'] ?? 'zoho.com' ) );
		$r = wp_remote_get( "https://www.zohoapis.{$domain}/crm/v2/settings/modules", array( 'timeout' => 15, 'headers' => array( 'Authorization' => 'Zoho-oauthtoken ' . trim( $api_key ) ) ) );
		if ( is_wp_error( $r ) ) return $r;
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) return new WP_Error( 'zoho', 'Invalid OAuth token.' );
		$body = json_decode( wp_remote_retrieve_body( $r ), true );
		return array_map( static fn( $m ) => array( 'id' => (string) $m['api_name'], 'name' => (string) $m['plural_label'] ), (array) ( $body['modules'] ?? array() ) );
	}

	public function fetch_helpscout_mailboxes( $result, string $type, string $api_key, array $extra = array() ) {
		$r = wp_remote_get( 'https://api.helpscout.net/v2/mailboxes', array( 'timeout' => 15, 'headers' => array( 'Authorization' => 'Bearer ' . trim( $api_key ) ) ) );
		if ( is_wp_error( $r ) ) return $r;
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) return new WP_Error( 'helpscout', 'Invalid API key.' );
		$body = json_decode( wp_remote_retrieve_body( $r ), true );
		return array_map( static fn( $m ) => array( 'id' => (string) $m['id'], 'name' => (string) $m['name'] ), (array) ( $body['_embedded']['mailboxes'] ?? array() ) );
	}

	public function fetch_fluentcrm_lists( $result, string $type, string $api_key, array $extra = array() ) {
		if ( ! function_exists( 'FluentCrmApi' ) ) return new WP_Error( 'fluentcrm', 'FluentCRM plugin is not active.' );
		$lists = FluentCrmApi( 'lists' )->all();
		return array_map( static fn( $l ) => array( 'id' => (string) $l->id, 'name' => (string) $l->title ), $lists->toArray() );
	}

	public function fetch_salesforce_validate( $result, string $type, string $api_key, array $extra = array() ) {
		$instance = rtrim( trim( (string) ( $extra['sf_instance_url'] ?? '' ) ), '/' );
		if ( ! $instance ) return new WP_Error( 'sf', 'Instance URL is required.' );
		$r = wp_remote_get( $instance . '/services/data/v57.0/sobjects/', array( 'timeout' => 15, 'headers' => array( 'Authorization' => 'Bearer ' . trim( $api_key ) ) ) );
		if ( is_wp_error( $r ) ) return $r;
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) return new WP_Error( 'sf', 'Invalid access token or instance URL.' );
		return array( array( 'id' => 'Lead', 'name' => 'Lead' ), array( 'id' => 'Contact', 'name' => 'Contact' ) );
	}

	public function fetch_pipedrive_validate( $result, string $type, string $api_key, array $extra = array() ) {
		$domain = $this->normalize_pipedrive_domain( (string) ( $extra['pipedrive_domain'] ?? '' ) );
		if ( ! $domain ) return new WP_Error( 'pipedrive', 'Company domain is required.' );
		$r = wp_remote_get( "https://{$domain}.pipedrive.com/api/v1/users/me?api_token=" . urlencode( trim( $api_key ) ), array( 'timeout' => 15 ) );
		if ( is_wp_error( $r ) ) return $r;
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) return new WP_Error( 'pipedrive', 'Invalid API token or domain.' );
		return array( array( 'id' => 'persons', 'name' => 'Connected' ) );
	}

	public function fetch_freshsales_validate( $result, string $type, string $api_key, array $extra = array() ) {
		$domain = $this->normalize_api_host( (string) ( $extra['freshsales_domain'] ?? '' ) );
		if ( ! $domain ) return new WP_Error( 'freshsales', 'Domain is required.' );
		// Probe the module-agnostic owners selector rather than a specific
		// leads view: view IDs are large integers (never "1"), and the Leads
		// module is absent on Freshsales Suite accounts — both would 404 on an
		// otherwise valid connection.
		$r = wp_remote_get( "https://{$domain}/crm/sales/api/selector/owners", array(
			'timeout'    => 15,
			'user-agent' => self::HTTP_USER_AGENT,
			'headers'    => array( 'Authorization' => 'Token token=' . trim( $api_key ), 'Accept' => 'application/json' ),
		) );
		if ( is_wp_error( $r ) ) return $r;
		$code = (int) wp_remote_retrieve_response_code( $r );
		if ( 401 === $code || 403 === $code ) return new WP_Error( 'freshsales', 'Invalid API key.' );
		if ( 200 !== $code ) return new WP_Error( 'freshsales', 'Could not reach the Freshsales API for this domain — check the domain and that API access is enabled for your plan.' );
		return array( array( 'id' => 'leads', 'name' => 'Connected' ) );
	}

	public function fetch_monday_validate( $result, string $type, string $api_key, array $extra = array() ) {
		$r = wp_remote_post( 'https://api.monday.com/v2', array(
			'timeout' => 15,
			'headers' => array( 'Authorization' => trim( $api_key ), 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'query' => '{ me { name } }' ) ),
		) );
		if ( is_wp_error( $r ) ) return $r;
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) return new WP_Error( 'monday', 'Invalid API token.' );
		return array( array( 'id' => 'board', 'name' => 'Connected' ) );
	}

	// ── Productivity fetch ──

	public function fetch_notion_validate( $result, string $type, string $api_key, array $extra = array() ) {
		$r = wp_remote_get( 'https://api.notion.com/v1/users/me', array( 'timeout' => 15, 'headers' => array( 'Authorization' => 'Bearer ' . trim( $api_key ), 'Notion-Version' => '2022-06-28' ) ) );
		if ( is_wp_error( $r ) ) return $r;
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) return new WP_Error( 'notion', 'Invalid integration token.' );
		return array( array( 'id' => 'connected', 'name' => 'Connected' ) );
	}

	public function fetch_airtable_validate( $result, string $type, string $api_key, array $extra = array() ) {
		$token = trim( $api_key );
		$base  = trim( (string) ( $extra['airtable_base_id'] ?? '' ) );
		$table = trim( (string) ( $extra['airtable_table_name'] ?? '' ) );

		// Token check.
		$r = wp_remote_get( 'https://api.airtable.com/v0/meta/whoami', array(
			'timeout'    => 15,
			'user-agent' => self::HTTP_USER_AGENT,
			'headers'    => array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ),
		) );
		if ( is_wp_error( $r ) ) return $r;
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) return new WP_Error( 'airtable', 'Invalid access token.' );

		// Base ID + Table Name are required for submissions (dispatch writes to
		// /v0/{base}/{table}), so a green "Connection successful" must verify
		// them too — otherwise the token passes while real submissions silently
		// 404. Probe the table for a single record.
		if ( '' === $base || '' === $table ) {
			return new WP_Error( 'airtable', 'Enter the Base ID and Table Name to test the connection.' );
		}

		$probe = wp_remote_get(
			'https://api.airtable.com/v0/' . rawurlencode( $base ) . '/' . rawurlencode( $table ) . '?maxRecords=1',
			array(
				'timeout'    => 15,
				'user-agent' => self::HTTP_USER_AGENT,
				'headers'    => array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $probe ) ) return $probe;
		$code = (int) wp_remote_retrieve_response_code( $probe );
		if ( 200 === $code ) {
			return array( array( 'id' => 'connected', 'name' => 'Connected' ) );
		}
		// Airtable conflates "no access" and "wrong base/table" under a single
		// 403 INVALID_PERMISSIONS_OR_MODEL_NOT_FOUND, so name both causes; only a
		// TABLE_NOT_FOUND type pins it to the Table Name specifically.
		$err_type = '';
		$decoded  = json_decode( (string) wp_remote_retrieve_body( $probe ), true );
		if ( is_array( $decoded ) && isset( $decoded['error']['type'] ) ) {
			$err_type = (string) $decoded['error']['type'];
		}
		if ( 401 === $code ) {
			return new WP_Error( 'airtable', 'Invalid access token.' );
		}
		if ( 'TABLE_NOT_FOUND' === $err_type ) {
			return new WP_Error( 'airtable', 'Table Name not found in this base — use the table\'s tab name (or its tbl… ID), not the base name.' );
		}
		if ( 403 === $code || 404 === $code ) {
			return new WP_Error( 'airtable', 'Could not access this base/table. Check that (1) the Base ID and Table Name (the tab name, not the base name) are correct, and (2) this base is added to your token\'s access list with data.records scopes.' );
		}
		return new WP_Error( 'airtable', 'Could not verify the Airtable base/table (HTTP ' . $code . ').' );
	}

	public function fetch_trello_validate( $result, string $type, string $api_key, array $extra = array() ) {
		$token = trim( (string) ( $extra['trello_token'] ?? '' ) );
		$r = wp_remote_get( 'https://api.trello.com/1/members/me?key=' . urlencode( trim( $api_key ) ) . '&token=' . urlencode( $token ), array( 'timeout' => 15 ) );
		if ( is_wp_error( $r ) ) return $r;
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) return new WP_Error( 'trello', 'Invalid API key or token.' );
		return array( array( 'id' => 'connected', 'name' => 'Connected' ) );
	}

	public function fetch_asana_validate( $result, string $type, string $api_key, array $extra = array() ) {
		$r = wp_remote_get( 'https://app.asana.com/api/1.0/users/me', array( 'timeout' => 15, 'headers' => array( 'Authorization' => 'Bearer ' . trim( $api_key ) ) ) );
		if ( is_wp_error( $r ) ) return $r;
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) return new WP_Error( 'asana', 'Invalid access token.' );
		return array( array( 'id' => 'connected', 'name' => 'Connected' ) );
	}

	// ── Automation fetch (webhook validation) ──

	public function fetch_zapier_validate( $result, string $type, string $api_key, array $extra = array() ) {
		return $this->validate_webhook_url( $extra['zapier_webhook_url'] ?? $api_key, 'zapier' );
	}

	public function fetch_make_validate( $result, string $type, string $api_key, array $extra = array() ) {
		return $this->validate_webhook_url( $extra['make_webhook_url'] ?? $api_key, 'make' );
	}

	public function fetch_pabbly_validate( $result, string $type, string $api_key, array $extra = array() ) {
		return $this->validate_webhook_url( $extra['pabbly_webhook_url'] ?? $api_key, 'pabbly' );
	}

	// ── Messaging fetch ──

	public function fetch_discord_validate( $result, string $type, string $api_key, array $extra = array() ) {
		return $this->validate_webhook_url( $extra['discord_webhook_url'] ?? $api_key, 'discord' );
	}

	public function fetch_telegram_validate( $result, string $type, string $api_key, array $extra = array() ) {
		$bot_token = trim( (string) ( $extra['telegram_bot_token'] ?? $api_key ) );
		$r = wp_remote_get( "https://api.telegram.org/bot{$bot_token}/getMe", array( 'timeout' => 10 ) );
		if ( is_wp_error( $r ) ) return $r;
		$body = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( empty( $body['ok'] ) ) return new WP_Error( 'telegram', 'Invalid bot token.' );
		return array( array( 'id' => 'bot', 'name' => 'Bot: ' . ( $body['result']['username'] ?? 'unknown' ) ) );
	}

	public function fetch_msteams_validate( $result, string $type, string $api_key, array $extra = array() ) {
		return $this->validate_webhook_url( $extra['msteams_webhook_url'] ?? $api_key, 'msteams' );
	}

	// ── Payment fetch ──

	public function fetch_stripe_validate( $result, string $type, string $api_key, array $extra = array() ) {
		$r = wp_remote_get( 'https://api.stripe.com/v1/balance', array( 'timeout' => 15, 'headers' => array( 'Authorization' => 'Basic ' . base64_encode( trim( $api_key ) . ':' ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		if ( is_wp_error( $r ) ) return $r;
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) return new WP_Error( 'stripe', 'Invalid API key.' );
		return array( array( 'id' => 'connected', 'name' => 'Stripe Connected' ) );
	}

	public function fetch_paypal_validate( $result, string $type, string $api_key, array $extra = array() ) {
		$secret = trim( (string) ( $extra['paypal_secret'] ?? '' ) );
		$mode   = trim( (string) ( $extra['paypal_mode'] ?? 'sandbox' ) );
		$base   = 'live' === $mode ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
		$r = wp_remote_post( $base . '/v1/oauth2/token', array( 'timeout' => 15, 'headers' => array( 'Authorization' => 'Basic ' . base64_encode( trim( $api_key ) . ':' . $secret ) ), 'body' => array( 'grant_type' => 'client_credentials' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		if ( is_wp_error( $r ) ) return $r;
		$body = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( empty( $body['access_token'] ) ) return new WP_Error( 'paypal', 'Invalid credentials.' );
		return array( array( 'id' => 'connected', 'name' => 'PayPal Connected (' . $mode . ')' ) );
	}

	// ── Storage fetch ──

	public function fetch_dropbox_validate( $result, string $type, string $api_key, array $extra = array() ) {
		// Dropbox RPC endpoints reject WP's default x-www-form-urlencoded body:
		// they require Content-Type application/json. get_current_account takes no
		// parameters, so send a JSON null body.
		$r = wp_remote_post( 'https://api.dropboxapi.com/2/users/get_current_account', array(
			'timeout'    => 15,
			'user-agent' => self::HTTP_USER_AGENT,
			'headers'    => array(
				'Authorization' => 'Bearer ' . trim( $api_key ),
				'Content-Type'  => 'application/json',
			),
			'body'       => 'null',
		) );
		if ( is_wp_error( $r ) ) return $r;
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) return new WP_Error( 'dropbox', 'Invalid access token.' );
		$body = json_decode( wp_remote_retrieve_body( $r ), true );
		return array( array( 'id' => 'connected', 'name' => $body['name']['display_name'] ?? 'Dropbox Connected' ) );
	}

	public function fetch_googledrive_validate( $result, string $type, string $api_key, array $extra = array() ) {
		$json = trim( $api_key ) ?: trim( (string) ( $extra['gs_service_account'] ?? '' ) );
		$sa   = json_decode( $json, true );
		if ( ! is_array( $sa ) || empty( $sa['client_email'] ) || empty( $sa['private_key'] ) ) {
			return new WP_Error( 'gdrive', 'Invalid service account JSON.' );
		}
		$token = $this->get_google_access_token_with_scope( $sa, 'https://www.googleapis.com/auth/drive.file' );
		if ( ! $token ) return new WP_Error( 'gdrive', 'Could not obtain Google access token.' );
		return array( array( 'id' => 'connected', 'name' => 'Google Drive (' . $sa['client_email'] . ')' ) );
	}

	// =========================================================================
	// Google OAuth helper (service account JWT)
	// =========================================================================

	private function get_google_access_token( array $sa ): ?string {
		return $this->get_google_access_token_with_scope( $sa, 'https://www.googleapis.com/auth/spreadsheets https://www.googleapis.com/auth/drive.readonly' );
	}

	/**
	 * Obtains a short-lived Google access token using a service account with custom scope.
	 *
	 * @param array<string, string> $sa    Decoded service-account JSON.
	 * @param string                $scope OAuth scope(s).
	 * @return string|null Access token string, or null on failure.
	 */
	private function get_google_access_token_with_scope( array $sa, string $scope ): ?string {
		$issued_at = time();
		$expires   = $issued_at + 3600;

		$header  = $this->base64url_encode( wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) );
		$claim   = $this->base64url_encode( wp_json_encode( array(
			'iss'   => $sa['client_email'],
			'scope' => $scope,
			'aud'   => 'https://oauth2.googleapis.com/token',
			'exp'   => $expires,
			'iat'   => $issued_at,
		) ) );

		$signing_input = $header . '.' . $claim;
		$private_key   = $sa['private_key'];

		if ( ! function_exists( 'openssl_sign' ) ) {
			return null;
		}

		$signature = '';
		openssl_sign( $signing_input, $signature, $private_key, OPENSSL_ALGO_SHA256 );

		$jwt = $signing_input . '.' . $this->base64url_encode( $signature );

		$response = wp_remote_post(
			'https://oauth2.googleapis.com/token',
			array(
				'timeout' => 15,
				'body'    => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $jwt,
				),
			)
		);

		if ( is_wp_error( $response ) ) return null;

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return $body['access_token'] ?? null;
	}

	/**
	 * Base64-URL encodes a string (RFC 4648).
	 *
	 * @param string $input Raw string.
	 * @return string
	 */
	private function base64url_encode( string $input ): string {
		return rtrim( strtr( base64_encode( $input ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	// =========================================================================
	// Helpers
	// =========================================================================

	/**
	 * Extracts a scalar value from entry_data by field ID.
	 *
	 * @param array<string, mixed> $entry_data Submission data.
	 * @param string               $field_id   Field ID to look up.
	 * @return string
	 */
	private function get_field_value( array $entry_data, string $field_id ): string {
		if ( ! $field_id || ! isset( $entry_data[ $field_id ] ) ) {
			return '';
		}

		$field = $entry_data[ $field_id ];
		$val   = is_array( $field ) ? ( $field['value'] ?? '' ) : $field;

		return is_array( $val ) ? implode( ', ', $val ) : (string) $val;
	}

	/**
	 * Formats all entry fields as plain text (for Trello desc, Asana notes, Dropbox, etc.).
	 */
	private function format_entry_text( array $entry_data ): string {
		$lines = array();
		foreach ( $entry_data as $fid => $field ) {
			if ( ! is_array( $field ) ) continue;
			$label = isset( $field['label'] ) ? (string) $field['label'] : $fid;
			$val   = $field['value'] ?? '';
			$val   = is_array( $val ) ? implode( ', ', $val ) : (string) $val;
			$lines[] = $label . ': ' . $val;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Builds a message from a template or auto-formats entry data (for Slack/Discord/Telegram/Teams).
	 */
	private function build_message( string $tpl, array $entry_data, int $form_id ): string {
		$tpl = trim( $tpl );
		if ( $tpl ) {
			$message = $tpl;
			foreach ( $entry_data as $fid => $field ) {
				if ( ! is_array( $field ) ) continue;
				$label = isset( $field['label'] ) ? sanitize_key( str_replace( ' ', '_', strtolower( (string) $field['label'] ) ) ) : $fid;
				$val   = $field['value'] ?? '';
				$val   = is_array( $val ) ? implode( ', ', $val ) : (string) $val;
				$message = str_replace( '{{' . $label . '}}', $val, $message );
				$message = str_replace( '{{' . $fid . '}}', $val, $message );
			}
			return $message;
		}

		$lines = array( 'New BoldForm submission (Form #' . $form_id . ')' );
		foreach ( $entry_data as $fid => $field ) {
			if ( ! is_array( $field ) ) continue;
			$label = isset( $field['label'] ) ? (string) $field['label'] : $fid;
			$val   = $field['value'] ?? '';
			$val   = is_array( $val ) ? implode( ', ', $val ) : (string) $val;
			$lines[] = $label . ': ' . $val;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Dispatches a generic webhook POST with all entry data as JSON (for Zapier/Make/Pabbly).
	 */
	private function dispatch_generic_webhook( string $url, array $entry_data, int $entry_id ): void {
		$url = trim( $url );
		if ( ! $url ) return;

		$payload = array( 'entry_id' => $entry_id );
		foreach ( $entry_data as $fid => $field ) {
			if ( ! is_array( $field ) ) continue;
			$label = isset( $field['label'] ) ? sanitize_key( str_replace( ' ', '_', strtolower( (string) $field['label'] ) ) ) : $fid;
			$val   = $field['value'] ?? '';
			$payload[ $label ] = is_array( $val ) ? implode( ', ', $val ) : (string) $val;
		}

		wp_remote_post( $url, array(
			'timeout' => 15,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( $payload ),
		) );
	}

	/**
	 * Validates a webhook URL by checking it looks like a real URL.
	 *
	 * @return array|WP_Error
	 */
	private function validate_webhook_url( string $url, string $type ) {
		$url = trim( $url );
		if ( ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return new WP_Error( $type, 'Please enter a valid webhook URL.' );
		}
		return array( array( 'id' => 'webhook', 'name' => ucfirst( $type ) . ' Webhook (ready)' ) );
	}
}
