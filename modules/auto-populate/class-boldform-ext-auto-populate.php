<?php
/**
 * Auto-populate feature module.
 *
 * Extends the Core auto-populate system with additional data sources:
 *  - User meta (any meta key prefixed with "meta_")
 *  - Current post/page meta (any meta key prefixed with "post_meta_")
 *  - Query var values (any key prefixed with "query_")
 *
 * Core handles:
 *  - URL parameters (?key=value)
 *  - Logged-in user built-ins (email, display_name, first_name, last_name, …)
 *
 * Extended hooks into `boldform_auto_populate_{key}` filters to handle the rest.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides extended auto-populate data sources.
 */
class BoldForm_Ext_Auto_Populate implements BoldForm_Ext_Module_Interface {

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
		return $this->ext->is_module_enabled( 'auto_populate' );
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

		// Resolve extended sources via Core's single generic auto-populate filter
		// (key passed as the 2nd arg). This replaces the old `all`-hook interception,
		// which ran for every action/filter on every request.
		$loader->add_filter( 'boldform_auto_populate_value', $this, 'resolve_value', 10, 2 );
	}

	/**
	 * Resolves a Extended auto-populate source for a given key.
	 *
	 * Hooked to `boldform_auto_populate_value`.
	 *
	 * @param string $value Value resolved so far ('' if nothing matched upstream).
	 * @param string $key   The auto-populate key.
	 * @return string
	 */
	public function resolve_value( $value, $key ) {
		// Already resolved upstream (URL param or user built-in).
		if ( '' !== (string) $value ) {
			return $value;
		}

		return $this->resolve( (string) $key );
	}

	/**
	 * Resolves extended auto-populate sources for a given key.
	 *
	 * Supported key formats:
	 *  - `meta_{meta_key}`      — current logged-in user meta (e.g. "meta_phone")
	 *  - `post_meta_{meta_key}` — current post/page meta (e.g. "post_meta_subtitle")
	 *  - `query_{var}`          — WP query var (e.g. "query_pagename")
	 *
	 * @param string $key The auto-populate key (without the "boldform_auto_populate_" prefix).
	 * @return string Resolved value, or empty string.
	 */
	private function resolve( string $key ): string {
		// ── User meta: meta_{meta_key} ─────────────────────────────────────────
		if ( 0 === strpos( $key, 'meta_' ) && is_user_logged_in() ) {
			$meta_key = substr( $key, 5 );
			$val      = get_user_meta( get_current_user_id(), $meta_key, true );
			if ( '' !== (string) $val ) {
				return sanitize_text_field( (string) $val );
			}
		}

		// ── Post meta: post_meta_{meta_key} ───────────────────────────────────
		if ( 0 === strpos( $key, 'post_meta_' ) ) {
			$meta_key  = substr( $key, 10 );
			$post_id   = get_the_ID();
			if ( $post_id ) {
				$val = get_post_meta( $post_id, $meta_key, true );
				if ( '' !== (string) $val ) {
					return sanitize_text_field( (string) $val );
				}
			}
		}

		// ── WP query var: query_{var} ──────────────────────────────────────────
		if ( 0 === strpos( $key, 'query_' ) ) {
			$var = substr( $key, 6 );
			$val = get_query_var( $var, '' );
			if ( '' !== (string) $val ) {
				return sanitize_text_field( (string) $val );
			}
		}

		return '';
	}
}
