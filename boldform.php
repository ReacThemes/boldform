<?php
/**
 * Plugin Name: BoldForm
 * Plugin URI:  https://wpboldform.com/
 * Description: AI-powered drag-and-drop form builder — describe a form and let AI build it, plus payments, conditional logic, multi-page forms, integrations and analytics.
 * Version:     1.0.0
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Author:      ReacThemes
 * Author URI:  https://reactheme.com/
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: boldform
 * Domain Path: /languages
 *
 * @package BoldForm
 */

/**
 * BoldForm is a single, self-contained plugin. This tree is the source.
 *
 * Earlier builds composed it from two upstream plugins at build time; that is no
 * longer the case and those sources are gone. Edit these files directly. The two
 * halves of the codebase remain visible in the naming -- core classes are
 * BoldForm_*, the extended feature modules are BoldForm_Ext_* -- but both are
 * maintained here and nowhere else.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Marks this as the composed single-plugin build.
 *
 * Nothing in the shipped tree branches on it today; it exists so a support engineer
 * reading a stack trace, or a snippet on a customer site, can tell this build apart
 * from a two-plugin install without inspecting version constants.
 */
define( 'BOLDFORM_STANDALONE', true );

/*
 * Identity constants, pre-defined BEFORE either half is required.
 *
 * Both halves define these themselves from their own __FILE__, and both are patched
 * to yield to an existing definition (P1). That matters for one specific reason:
 * WordPress knows exactly one plugin file here, boldform/boldform.php, and
 * register_activation_hook() only fires for the file WordPress considers the plugin.
 * Left to resolve on their own, both halves would bind activation to a sub-file, the
 * hook would never fire, and no database table would ever be created — on a plugin
 * that otherwise activates cleanly and looks healthy.
 *
 * Both PATH/URL pairs now resolve to the plugin root. The feature modules used to
 * live in their own extended/ subtree and needed a second pair pointing at it; they
 * were flattened into the standard layout (modules/, includes/, admin/, assets/,
 * vendor/), so the two pairs are the same directory. The BOLDFORM_EXT_* names are
 * kept because module code refers to them throughout.
 */
define( 'BOLDFORM_VERSION', '1.0.0' );
define( 'BOLDFORM_FILE', __FILE__ );
define( 'BOLDFORM_PATH', plugin_dir_path( __FILE__ ) );
define( 'BOLDFORM_URL', plugin_dir_url( __FILE__ ) );

define( 'BOLDFORM_EXT_VERSION', '1.0.0' );
define( 'BOLDFORM_EXT_FILE', __FILE__ );
define( 'BOLDFORM_EXT_PATH', BOLDFORM_PATH );
define( 'BOLDFORM_EXT_URL', BOLDFORM_URL );

/*
 * Serve built assets when they exist.
 *
 * `npm run build` writes a minified twin beside every first-party stylesheet and
 * script; this registers the pair of filters that swap them in. Required here,
 * before anything else loads, because it must be listening well before the first
 * asset is enqueued. It is inert on an unbuilt tree.
 */
require_once BOLDFORM_PATH . 'includes/class-boldform-assets.php';

BoldForm_Assets::init();

/*
 * No licence system, by design (D-17).
 *
 * BoldForm is sold outright. The buyer has already paid before the plugin is ever
 * installed, so there is nothing for an activation step to establish: every feature
 * works from the first request, and the plugin never contacts a licensing server.
 *
 * That also removes the one thing the two-storefront split made awkward. An Envato
 * buyer holds a purchase code and a store buyer holds a licence key, and reconciling
 * the two needed a vendor-hosted verifier holding an Envato personal token. With no
 * activation, both buyers are simply customers, and the token never has to exist.
 *
 * Updates: Envato buyers update through the Envato Market plugin or by re-downloading
 * from their CodeCanyon downloads page. There is no self-hosted update channel and no
 * bundled updater.
 */

/*
 * Refuse to run alongside the two-plugin build.
 *
 * BoldForm contains every class the free plugin and its add-on define. Loading both
 * is an immediate fatal on a redeclared class, which WordPress surfaces as a white
 * screen with no explanation and no way back into wp-admin. Detect it first, before
 * a single require, and deactivate self with a notice that says what happened.
 */
require_once BOLDFORM_PATH . 'includes/class-boldform-conflict-guard.php';

if ( BoldForm_Conflict_Guard::conflicted() ) {
	BoldForm_Conflict_Guard::engage();
	return;
}

/*
 * Load order is the whole design.
 *
 * The extended half boots from a file-scope add_action( 'boldform_loaded', … ), and
 * file-scope hook registration runs at include time — before plugins_loaded, which
 * is when the core fires that action from inside its own boot. So requiring the core
 * first and the extended half second is sufficient, in that order, with no
 * refactoring of either. Reversing these two lines breaks the product.
 */
require_once BOLDFORM_PATH . 'includes/core.php';
require_once BOLDFORM_PATH . 'includes/extended.php';

/*
 * Translations.
 *
 * The core half never called this: as a wordpress.org-hosted plugin it relied on
 * core to load language packs on its behalf. BoldForm is not distributed through
 * wordpress.org, receives no language packs, and would therefore load no
 * translations at all — including the .mo files it ships itself.
 */
add_action(
	'init',
	static function () {
		load_plugin_textdomain( 'boldform', false, dirname( plugin_basename( BOLDFORM_FILE ) ) . '/languages' );
	}
);

/*
 * One-shot migration for sites upgrading from the two-plugin build.
 *
 * Settings live under renamed option keys now. Runs on activation and, as a safety
 * net, once on the first admin request — an upgrade performed by uploading over the
 * old directory does not always fire the activation hook.
 */
require_once BOLDFORM_PATH . 'includes/class-boldform-migrator.php';

register_activation_hook( BOLDFORM_FILE, array( 'BoldForm_Standalone_Migrator', 'run' ) );
add_action( 'admin_init', array( 'BoldForm_Standalone_Migrator', 'maybe_run' ) );
