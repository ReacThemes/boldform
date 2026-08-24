<?php
/**
 * Webhook module.
 *
 * Sends form submission data to one or more external HTTP endpoints.
 * Each form can define up to N webhooks; each webhook can be toggled
 * enabled/disabled independently.
 *
 * Configuration is stored inside form settings JSON under the key "webhooks"
 * as an array of webhook objects:
 *
 *   [
 *     {
 *       "enabled":  true,
 *       "label":    "My CRM",
 *       "url":      "https://example.com/hook",
 *       "method":   "POST",
 *       "format":   "json",           // "json" | "form"
 *       "auth":     "none",           // "none" | "basic" | "bearer"
 *       "auth_user":"",               // basic auth username
 *       "auth_pass":"",               // basic auth password (stored as-is; no plain-text concern — it's admin-only config in the DB)
 *       "auth_token":"",              // bearer token
 *       "headers":  [],               // [ { key, value }, … ] custom headers
 *       "fields":   "all"             // "all" | array of field IDs to include
 *     },
 *     …
 *   ]
 *
 * Delivery:
 *  - Uses wp_remote_request (WP HTTP API).
 *  - Fires asynchronously via WP Cron (schedule `boldform_webhook_dispatch`)
 *    so the form submission response is never blocked by external latency.
 *  - Cron job retries once on transient HTTP failures (5xx / timeout).
 *  - Logs last delivery status per webhook to postmeta (or options if no post).
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Webhook dispatcher module.
 */
class BoldForm_Ext_Webhooks implements BoldForm_Ext_Module_Interface {

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * Constructor.
	 *
	 * @param BoldForm_Ext $ext Extended plugin instance.
	 */
	public function __construct( $ext ) {
		$this->ext = $ext;
	}

	/**
	 * Whether this module is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return $this->ext->is_module_enabled( 'webhooks' );
	}

	/**
	 * Registers all module hooks.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ) {
		if ( ! $this->is_enabled() ) {
			return;
		}

		// ── Submission dispatch ────────────────────────────────────────────────
		// Enqueue a cron job after each successful entry is saved. For payment forms
		// this action is deferred by the payments module until the payment is
		// confirmed, so a pending/failed payment never triggers a webhook.
		$loader->add_action( 'boldform_entry_created', $this, 'enqueue_dispatch', 10, 4 );

		// ── Builder UI ────────────────────────────────────────────────────────
		// Enqueue the webhook settings JS on the builder page.
		$loader->add_action( 'boldform_builder_enqueue_assets', $this, 'enqueue_builder_assets' );

		// AJAX: test a single webhook from the builder.
		$loader->add_action( 'wp_ajax_boldform_webhook_test', $this, 'ajax_test_webhook' );
	}

	/**
	 * Registers the settings this module owns, regardless of license or toggle.
	 *
	 * Core rebuilds a form's settings blob as array_merge( $core, $extra ) on every
	 * save, so gating this filter would delete the whole `webhooks` array — every
	 * endpoint URL, secret and header the customer configured — on the next save of
	 * any form, with no warning and no undo.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader instance.
	 * @return void
	 */
	public function register_persistent_hooks( BoldForm_Ext_Loader $loader ) {
		// Merge webhook config into the form settings JSON on save.
		$loader->add_filter( 'boldform_form_settings_extra', $this, 'save_webhook_settings', 10, 2 );
	}

	/**
	 * Registers the cron delivery handlers, on the module toggle alone.
	 *
	 * Deliberately NOT gated by the license, so deliveries already queued when the
	 * license was deactivated still complete instead of firing into nothing and being
	 * dropped with no retry and no log entry. This grants nothing ongoing: the
	 * `boldform_entry_created` hook that QUEUES new deliveries stays in
	 * register_hooks(), so the drain is finite and bounded to work already committed
	 * to before gating engaged.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader instance.
	 * @return void
	 */
	public function register_protective_hooks( BoldForm_Ext_Loader $loader ) {
		// Cron job handler (+ retry).
		$loader->add_action( 'boldform_webhook_dispatch', $this, 'run_dispatch', 10, 3 );
		$loader->add_action( 'boldform_webhook_dispatch_retry', $this, 'run_dispatch', 10, 3 );
	}

	// ── Settings persistence ───────────────────────────────────────────────────

	/**
	 * Merges webhook configuration into the form settings extra array.
	 *
	 * Hooked to `boldform_form_settings_extra`.
	 *
	 * @param array<string, mixed> $extra           Existing extra settings.
	 * @param array<string, mixed> $settings_payload Raw POST settings payload.
	 * @return array<string, mixed>
	 */
	public function save_webhook_settings( array $extra, array $settings_payload ): array {
		$raw_webhooks = isset( $settings_payload['webhooks'] ) && is_array( $settings_payload['webhooks'] )
			? $settings_payload['webhooks']
			: array();

		$extra['webhooks'] = $this->normalize_webhooks( $raw_webhooks );

		return $extra;
	}

	/**
	 * Normalizes and sanitizes an array of webhook configs.
	 *
	 * @param array<int, mixed> $raw_webhooks Raw webhook array from POST.
	 * @return array<int, array<string, mixed>>
	 */
	private function normalize_webhooks( array $raw_webhooks ): array {
		$normalized = array();

		foreach ( $raw_webhooks as $hook ) {
			if ( ! is_array( $hook ) ) {
				continue;
			}

			$url = isset( $hook['url'] ) ? esc_url_raw( trim( (string) $hook['url'] ) ) : '';
			if ( empty( $url ) ) {
				continue; // Drop webhooks with no URL.
			}

			$method = isset( $hook['method'] ) && in_array( strtoupper( (string) $hook['method'] ), array( 'POST', 'GET', 'PUT', 'PATCH' ), true )
				? strtoupper( (string) $hook['method'] )
				: 'POST';

			$format = isset( $hook['format'] ) && 'form' === $hook['format'] ? 'form' : 'json';

			$auth   = isset( $hook['auth'] ) && in_array( $hook['auth'], array( 'none', 'basic', 'bearer' ), true )
				? (string) $hook['auth']
				: 'none';

			// Sanitize custom headers: array of {key, value} pairs.
			$headers_enabled = ! empty( $hook['headers_enabled'] );
			$headers         = array();
			if ( ! empty( $hook['headers'] ) && is_array( $hook['headers'] ) ) {
				foreach ( $hook['headers'] as $h ) {
					if ( is_array( $h ) && ! empty( $h['key'] ) ) {
						$headers[] = array(
							'key'   => sanitize_text_field( (string) $h['key'] ),
							'value' => sanitize_text_field( (string) ( $h['value'] ?? '' ) ),
						);
					}
				}
			}

			// Sanitize body field mapping: array of {key, value} pairs.
			$body_enabled = ! empty( $hook['body_enabled'] );
			$body_fields  = array();
			if ( ! empty( $hook['body_fields'] ) && is_array( $hook['body_fields'] ) ) {
				foreach ( $hook['body_fields'] as $f ) {
					if ( is_array( $f ) && ! empty( $f['key'] ) ) {
						$body_fields[] = array(
							'key'   => sanitize_text_field( (string) $f['key'] ),
							'value' => sanitize_text_field( (string) ( $f['value'] ?? '' ) ),
						);
					}
				}
			}

			$normalized[] = array(
				'enabled'         => ! empty( $hook['enabled'] ),
				'label'           => sanitize_text_field( (string) ( $hook['label'] ?? 'Webhook' ) ),
				'url'             => $url,
				'method'          => $method,
				'format'          => $format,
				'auth'            => $auth,
				'auth_user'       => 'basic' === $auth ? sanitize_text_field( (string) ( $hook['auth_user'] ?? '' ) ) : '',
				'auth_pass'       => 'basic' === $auth ? (string) ( $hook['auth_pass'] ?? '' ) : '',
				'auth_token'      => 'bearer' === $auth ? sanitize_text_field( (string) ( $hook['auth_token'] ?? '' ) ) : '',
				'headers_enabled' => $headers_enabled,
				'headers'         => $headers,
				'body_enabled'    => $body_enabled,
				'body_fields'     => $body_fields,
			);
		}

		return $normalized;
	}

	// ── Submission dispatch ────────────────────────────────────────────────────

	/**
	 * Schedules asynchronous webhook delivery via WP Cron.
	 *
	 * Hooked to `boldform_entry_created`.
	 *
	 * @param int                  $entry_id   Entry ID.
	 * @param int                  $form_id    Form ID.
	 * @param array<string, mixed> $entry_data Submitted field data.
	 * @param array<string, mixed> $settings   Form settings (includes 'webhooks').
	 * @return void
	 */
	public function enqueue_dispatch( int $entry_id, int $form_id, array $entry_data, array $settings ): void {
		$webhooks = isset( $settings['webhooks'] ) && is_array( $settings['webhooks'] )
			? $settings['webhooks']
			: array();

		if ( empty( $webhooks ) ) {
			return;
		}

		// Build a clean, flat payload from entry_data.
		$payload   = $this->build_payload( $entry_data, $form_id, $entry_id );
		$scheduled = false;

		foreach ( $webhooks as $webhook ) {
			if ( empty( $webhook['enabled'] ) || empty( $webhook['url'] ) ) {
				continue;
			}

			// Schedule a single-event cron immediately (runs in a separate request).
			wp_schedule_single_event(
				time(),
				'boldform_webhook_dispatch',
				array( $webhook, $payload, array( 'entry_id' => $entry_id, 'form_id' => $form_id ) )
			);
			$scheduled = true;
		}

		// Kick off cron immediately without waiting for the next page load.
		if ( $scheduled ) {
			spawn_cron();
		}
	}

	/**
	 * Executes a single webhook delivery. Called by the cron job.
	 *
	 * Retries once on 5xx / timeout before giving up.
	 *
	 * @param array<string, mixed> $webhook Webhook config.
	 * @param array<string, mixed> $payload Submission payload.
	 * @param array<string, mixed> $meta    Context (entry_id, form_id).
	 * @return void
	 */
	public function run_dispatch( array $webhook, array $payload, array $meta ): void {
		$result = $this->deliver( $webhook, $payload );

		if ( ( is_wp_error( $result ) || ( isset( $result['status'] ) && $result['status'] >= 500 ) ) && empty( $meta['_retried'] ) ) {
			// One retry after 30 seconds (only once — the marker prevents a loop).
			$meta['_retried'] = true;
			wp_schedule_single_event(
				time() + 30,
				'boldform_webhook_dispatch_retry',
				array( $webhook, $payload, $meta )
			);
		}

		// Store last delivery status in an option keyed by entry_id + webhook_url hash.
		$log_key = 'boldform_wh_log_' . absint( $meta['entry_id'] ?? 0 ) . '_' . substr( md5( $webhook['url'] ), 0, 8 );
		update_option(
			$log_key,
			array(
				'time'    => time(),
				'status'  => is_wp_error( $result ) ? 'error' : $result['status'],
				'message' => is_wp_error( $result ) ? $result->get_error_message() : $result['body'],
				'url'     => $webhook['url'],
			),
			false
		);
	}

	/**
	 * Sends a single HTTP webhook request.
	 *
	 * @param array<string, mixed> $webhook      Webhook config.
	 * @param array<string, mixed> $payload      Data to send.
	 * @param bool                 $capture_meta Whether to include request meta in the return value (for test UI).
	 * @return array<string, mixed>|WP_Error
	 */
	private function deliver( array $webhook, array $payload, bool $capture_meta = false ) {
		$url    = (string) $webhook['url'];
		$method = (string) ( $webhook['method'] ?? 'POST' );
		$format = (string) ( $webhook['format'] ?? 'json' );
		$auth   = (string) ( $webhook['auth'] ?? 'none' );

		// Build default headers.
		$headers = array(
			'Accept' => 'application/json',
		);

		if ( 'json' === $format ) {
			$headers['Content-Type'] = 'application/json';
		}

		if ( 'basic' === $auth && ! empty( $webhook['auth_user'] ) ) {
			$headers['Authorization'] = 'Basic ' . base64_encode( $webhook['auth_user'] . ':' . ( $webhook['auth_pass'] ?? '' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		} elseif ( 'bearer' === $auth && ! empty( $webhook['auth_token'] ) ) {
			$headers['Authorization'] = 'Bearer ' . $webhook['auth_token'];
		}

		// Merge custom headers when enabled (override defaults).
		if ( ! empty( $webhook['headers_enabled'] ) && ! empty( $webhook['headers'] ) && is_array( $webhook['headers'] ) ) {
			foreach ( $webhook['headers'] as $h ) {
				if ( ! empty( $h['key'] ) ) {
					$headers[ $h['key'] ] = $h['value'] ?? '';
				}
			}
		}

		// Build body payload — use custom body mapping when enabled.
		$send_payload = $payload;
		if ( ! empty( $webhook['body_enabled'] ) && ! empty( $webhook['body_fields'] ) && is_array( $webhook['body_fields'] ) ) {
			$send_payload = array();
			foreach ( $webhook['body_fields'] as $f ) {
				if ( ! empty( $f['key'] ) ) {
					// Support {{field_key}} template substitution from original payload.
					$raw_val = (string) ( $f['value'] ?? '' );
					if ( preg_match( '/^\{\{(.+)\}\}$/', trim( $raw_val ), $m ) ) {
						$map_key         = trim( $m[1] );
						$send_payload[ $f['key'] ] = $payload[ $map_key ] ?? $raw_val;
					} else {
						$send_payload[ $f['key'] ] = $raw_val;
					}
				}
			}
		}

		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => $headers,
		);

		$request_body = '';
		if ( in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true ) ) {
			$request_body    = 'json' === $format ? wp_json_encode( $send_payload ) : http_build_query( $send_payload );
			$args['body']    = $request_body;
		} elseif ( 'GET' === $method && ! empty( $send_payload ) ) {
			$url = add_query_arg( $send_payload, $url );
		}

		// Use the SSRF-hardened HTTP client: wp_safe_remote_request validates the
		// URL through wp_http_validate_url(), which rejects loopback, link-local
		// (e.g. 169.254.169.254 cloud metadata) and private IP ranges. Sites that
		// genuinely need to reach an internal endpoint can opt back in via the core
		// `http_request_host_is_external` filter.
		$response = wp_safe_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status      = (int) wp_remote_retrieve_response_code( $response );
		$status_text = (string) wp_remote_retrieve_response_message( $response );
		$body        = wp_remote_retrieve_body( $response );

		$result = array(
			'status'      => $status,
			'status_text' => $status_text,
			'body'        => $body,
		);

		if ( $capture_meta ) {
			// Flatten response headers to key => value (first value only).
			$raw_res_headers = wp_remote_retrieve_headers( $response );
			$res_headers_flat = array();
			if ( is_object( $raw_res_headers ) && method_exists( $raw_res_headers, 'getAll' ) ) {
				foreach ( $raw_res_headers->getAll() as $k => $v ) {
					$res_headers_flat[ $k ] = is_array( $v ) ? implode( ', ', $v ) : (string) $v;
				}
			} elseif ( is_array( $raw_res_headers ) ) {
				foreach ( $raw_res_headers as $k => $v ) {
					$res_headers_flat[ $k ] = is_array( $v ) ? implode( ', ', $v ) : (string) $v;
				}
			}

			$result['request_method']  = $method;
			$result['request_url']     = $url;
			$result['request_headers'] = $headers;
			$result['request_body']    = $request_body;
			$result['response_headers'] = $res_headers_flat;
		}

		return $result;
	}

	/**
	 * Builds a flat key => value payload from entry_data.
	 *
	 * Entry data is stored as an array of field objects with 'label' and 'value'.
	 * We emit both label-keyed and field_id-keyed entries for maximum compatibility.
	 *
	 * @param array<string, mixed> $entry_data Submission entry data.
	 * @param int                  $form_id    Form ID.
	 * @param int                  $entry_id   Entry ID.
	 * @return array<string, mixed>
	 */
	private function build_payload( array $entry_data, int $form_id, int $entry_id ): array {
		$payload = array(
			'_form_id'   => $form_id,
			'_entry_id'  => $entry_id,
			'_site_url'  => get_site_url(),
			'_submitted' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);

		foreach ( $entry_data as $field_id => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$label = isset( $field['label'] ) ? sanitize_key( str_replace( ' ', '_', strtolower( (string) $field['label'] ) ) ) : '';
			$value = $field['value'] ?? '';

			// Include by both field_id (stable) and label-derived key (human-friendly).
			$payload[ $field_id ] = $value;
			if ( $label && $label !== $field_id ) {
				$payload[ $label ] = $value;
			}
		}

		/**
		 * Filter the webhook payload before delivery.
		 *
		 * @param array<string, mixed> $payload    The payload array.
		 * @param int                  $form_id    Form ID.
		 * @param int                  $entry_id   Entry ID.
		 * @param array<string, mixed> $entry_data Raw entry data.
		 */
		return (array) apply_filters( 'boldform_webhook_payload', $payload, $form_id, $entry_id, $entry_data );
	}

	// ── Builder UI ────────────────────────────────────────────────────────────

	/**
	 * Enqueues the webhook settings JS on the form builder page.
	 *
	 * @return void
	 */
	public function enqueue_builder_assets(): void {
		// Cache-bust by file mtime (falling back to the plugin version) so CSS/JS
		// edits show up without a hard refresh — the version constant rarely
		// changes during development, which otherwise serves stale cached assets.
		$css_path = BOLDFORM_EXT_PATH . 'modules/webhooks/assets/webhooks-builder.css';
		$js_path  = BOLDFORM_EXT_PATH . 'modules/webhooks/assets/webhooks-builder.js';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : BOLDFORM_EXT_VERSION;
		$js_ver   = file_exists( $js_path ) ? (string) filemtime( $js_path ) : BOLDFORM_EXT_VERSION;

		wp_enqueue_style(
			'boldform-ext-webhooks',
			BOLDFORM_EXT_URL . 'modules/webhooks/assets/webhooks-builder.css',
			array( 'boldform-builder' ),
			$css_ver
		);

		wp_enqueue_script(
			'boldform-ext-webhooks',
			BOLDFORM_EXT_URL . 'modules/webhooks/assets/webhooks-builder.js',
			array( 'jquery', 'boldform-builder' ),
			$js_ver,
			true
		);

		wp_localize_script(
			'boldform-ext-webhooks',
			'boldformExtWebhooks',
			array(
				'nonce'          => wp_create_nonce( 'boldform_webhook_test' ),
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'webhooks'       => $this->get_current_form_webhooks(),
				'i18n'            => array(
					'sectionTitle'    => __( 'Webhooks', 'boldform' ),
					'sectionDesc'     => __( 'Send form data to external URLs after each successful submission.', 'boldform' ),
					'addWebhook'      => __( 'Add Webhook', 'boldform' ),
					'label'           => __( 'Label', 'boldform' ),
					'url'             => __( 'Endpoint URL', 'boldform' ),
					'method'          => __( 'Method', 'boldform' ),
					'format'          => __( 'Format', 'boldform' ),
					'auth'            => __( 'Authentication', 'boldform' ),
					'authUser'        => __( 'Username', 'boldform' ),
					'authPass'        => __( 'Password', 'boldform' ),
					'authToken'       => __( 'Bearer Token', 'boldform' ),
					'addHeader'       => __( 'Add Header', 'boldform' ),
					'headerKey'       => __( 'Header Name', 'boldform' ),
					'headerValue'     => __( 'Value', 'boldform' ),
					'testWebhook'     => __( 'Send Test', 'boldform' ),
					'testOk'          => __( 'Test succeeded', 'boldform' ),
					'testFail'        => __( 'Test failed', 'boldform' ),
					'enabled'         => __( 'Enabled', 'boldform' ),
					'removeWebhook'   => __( 'Remove', 'boldform' ),
					'none'            => __( 'None', 'boldform' ),
					'basic'           => __( 'Basic Auth', 'boldform' ),
					'bearer'          => __( 'Bearer Token', 'boldform' ),
					'json'            => __( 'JSON', 'boldform' ),
					'formEncoded'     => __( 'Form Encoded', 'boldform' ),
					// Radio-section strings.
					'requestHeaders'  => __( 'Request Header', 'boldform' ),
					'requestBody'     => __( 'Request Body', 'boldform' ),
					'headersInfo'     => __( 'Add custom HTTP headers to every request sent by this webhook.', 'boldform' ),
					'bodyInfo'        => __( 'Choose which fields to include in the request body. "Selected Fields" lets you map form values to custom keys.', 'boldform' ),
					'noHeaders'       => __( 'No Headers', 'boldform' ),
					'withHeaders'     => __( 'With Headers', 'boldform' ),
					'allFields'       => __( 'All Fields', 'boldform' ),
					'selectedFields'  => __( 'Selected Fields', 'boldform' ),
					'bodyKey'         => __( 'Key', 'boldform' ),
					'bodyValue'       => __( 'Value / {{field_key}}', 'boldform' ),
					'addBodyField'    => __( 'Add Field', 'boldform' ),
					// Save + test strings.
					'saveWebhook'     => __( 'Save', 'boldform' ),
					'saving'          => __( 'Saving…', 'boldform' ),
					'sentRequest'     => __( 'Sent Request', 'boldform' ),
					'receivedResponse' => __( 'Response', 'boldform' ),
					'sending'         => __( 'Sending…', 'boldform' ),
					'headers'         => __( 'Headers', 'boldform' ),
					'body'            => __( 'Body', 'boldform' ),
				),
			)
		);
	}

	/**
	 * Returns the webhook config for the form currently being edited.
	 * Called during asset enqueue, so we read from the URL form_id param.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_current_form_webhooks(): array {
		$form_id = isset( $_GET['form_id'] ) ? absint( $_GET['form_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! $form_id ) {
			return array();
		}

		global $wpdb;

		$forms_table = boldform()->get_forms_table_name();
		$row         = $wpdb->get_row( $wpdb->prepare( "SELECT settings_json FROM `{$forms_table}` WHERE id = %d", $form_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $row ) {
			return array();
		}

		$settings = json_decode( (string) $row->settings_json, true );

		return isset( $settings['webhooks'] ) && is_array( $settings['webhooks'] )
			? $settings['webhooks']
			: array();
	}

	// ── AJAX: test webhook ────────────────────────────────────────────────────

	/**
	 * AJAX handler to test a webhook with a dummy payload from the builder.
	 *
	 * @return void
	 */
	public function ajax_test_webhook(): void {
		check_ajax_referer( 'boldform_webhook_test', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'boldform' ) ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked above.
		$webhook_raw = isset( $_POST['webhook'] ) ? wp_unslash( $_POST['webhook'] ) : '';
		// phpcs:enable

		$webhook = is_array( $webhook_raw ) ? $webhook_raw : json_decode( $webhook_raw, true );

		if ( ! is_array( $webhook ) || empty( $webhook['url'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid webhook configuration.', 'boldform' ) ) );
		}

		$normalized = $this->normalize_webhooks( array( $webhook ) );
		if ( empty( $normalized ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid webhook URL.', 'boldform' ) ) );
		}

		$test_payload = array(
			'_form_id'   => 0,
			'_entry_id'  => 0,
			'_site_url'  => get_site_url(),
			'_submitted' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'_test'      => true,
			'name'       => 'Test User',
			'email'      => 'test@example.com',
			'message'    => 'This is a BoldForm webhook test.',
		);

		$result = $this->deliver( $normalized[0], $test_payload, true );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		$ok = $result['status'] >= 200 && $result['status'] < 300;

		$response_data = array(
			'status'           => $result['status'],
			'status_text'      => $result['status_text'] ?? ( $ok ? 'OK' : 'Error' ),
			'body'             => substr( (string) $result['body'], 0, 2000 ),
			'request_method'   => $result['request_method']  ?? $normalized[0]['method'],
			'request_url'      => $result['request_url']     ?? $normalized[0]['url'],
			'request_headers'  => $result['request_headers'] ?? array(),
			'request_body'     => $result['request_body']    ?? '',
			'response_headers' => $result['response_headers'] ?? array(),
		);

		if ( $ok ) {
			wp_send_json_success( $response_data );
		} else {
			$response_data['message'] = substr( (string) $result['body'], 0, 500 );
			wp_send_json_error( $response_data );
		}
	}
}
