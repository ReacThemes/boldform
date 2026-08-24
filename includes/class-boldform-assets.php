<?php
/**
 * Serves the built (minified) copy of a first-party asset when one exists.
 *
 * @package BoldForm
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minified-asset resolution.
 *
 * `npm run build` writes a `.min.css` / `.min.js` twin next to every first-party
 * stylesheet and script, leaving the sources in place. This class is what makes
 * the plugin actually serve those twins.
 *
 * It works as a pair of filters on the enqueue pipeline rather than as a helper
 * called at each `wp_enqueue_*` site, for two reasons. There are 88 asset URLs
 * spread across roughly forty files and thirty feature modules, so the helper
 * form would mean 88 edits to get right once and a rule every future module has
 * to remember; and the filter form degrades safely on its own — an asset with no
 * built twin is served from source, so a tree that has never been built, or one
 * built only in part, still works.
 *
 * Three conditions must all hold before a URL is rewritten:
 *
 *   1. It is ours. Only URLs under BOLDFORM_URL are considered, so a theme's or
 *      another plugin's asset is never touched even though the filter sees it.
 *   2. `SCRIPT_DEBUG` is off. With it on, WordPress convention is to serve
 *      readable sources, which is what a developer debugging this plugin wants.
 *   3. The built file is on disk. Checked per file, not assumed from a manifest,
 *      so a partial or stale build cannot produce a 404.
 */
class BoldForm_Assets {

	/**
	 * Whether minified assets should be served at all, resolved once per request.
	 *
	 * @var bool|null
	 */
	private static $enabled = null;

	/**
	 * Registers the filters.
	 *
	 * Called at file scope from the bootstrap, which is early enough: both hooks
	 * fire while assets are being printed, long after plugins load.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'script_loader_src', array( __CLASS__, 'filter_src' ), 10, 2 );
		add_filter( 'style_loader_src', array( __CLASS__, 'filter_src' ), 10, 2 );
	}

	/**
	 * Decides whether this request serves built assets.
	 *
	 * @return bool
	 */
	private static function enabled() {
		if ( null === self::$enabled ) {
			$enabled = ! ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG );

			/**
			 * Filters whether BoldForm serves its minified assets.
			 *
			 * Returning false forces the readable sources for every BoldForm asset,
			 * which is useful when reproducing a front-end bug on a site where
			 * SCRIPT_DEBUG cannot be turned on.
			 *
			 * @param bool $enabled Whether to serve minified assets.
			 */
			self::$enabled = (bool) apply_filters( 'boldform_use_minified_assets', $enabled );
		}

		return self::$enabled;
	}

	/**
	 * Rewrites a BoldForm asset URL to its built twin when one exists.
	 *
	 * @param string $src    Asset URL, possibly carrying a `?ver=` query string.
	 * @param string $handle Registered handle. Unused; present for the filter signature.
	 * @return string Original URL, or the URL of the built file.
	 */
	public static function filter_src( $src, $handle = '' ) {
		unset( $handle );

		if ( ! is_string( $src ) || '' === $src || ! self::enabled() ) {
			return $src;
		}

		// The query string is carried through untouched, so cache-busting survives.
		$query = '';
		$url   = $src;
		$mark  = strpos( $src, '?' );

		if ( false !== $mark ) {
			$url   = substr( $src, 0, $mark );
			$query = substr( $src, $mark );
		}

		// Scheme is normalised away before comparing: WordPress may serve a
		// protocol-relative or https-forced src while BOLDFORM_URL was built from
		// the stored site URL, and a scheme mismatch would silently skip every asset.
		$base    = preg_replace( '#^https?:#', '', BOLDFORM_URL );
		$compare = preg_replace( '#^https?:#', '', $url );

		if ( 0 !== strpos( $compare, $base ) ) {
			return $src;
		}

		// A source that already ships minified (the vendored flatpickr build) has
		// no twin and must not become `flatpickr.min.min.js`.
		if ( ! preg_match( '#\.(css|js)$#', $compare ) || preg_match( '#\.min\.(css|js)$#', $compare ) ) {
			return $src;
		}

		$relative = substr( $compare, strlen( $base ) );
		$minified = preg_replace( '#\.(css|js)$#', '.min.$1', $relative );

		// Guards against a crafted or unexpected handle escaping the plugin
		// directory before the path ever reaches the filesystem.
		if ( false !== strpos( $relative, '..' ) ) {
			return $src;
		}

		if ( ! file_exists( BOLDFORM_PATH . $minified ) ) {
			return $src;
		}

		return BOLDFORM_URL . $minified . $query;
	}
}
