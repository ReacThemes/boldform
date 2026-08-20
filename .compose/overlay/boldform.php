<?php
/**
 * Plugin Name: BoldForm
 * Plugin URI:  https://wpboldform.com/
 * Description: Drag-and-drop form builder for WordPress — multi-page forms, payments, conditional logic, advanced fields, integrations and analytics.
 * Version:     __BOLDFORM_VERSION__
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Author:      Themewant
 * Author URI:  https://themewant.com/
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: boldform
 * Domain Path: /languages
 *
 * @package BoldForm
 */

/**
 * THIS FILE, AND EVERY FILE BESIDE IT, IS GENERATED.
 *
 * BoldForm is composed at build time from two sources that remain canonical:
 * the form builder core and the extended feature modules. Editing anything in the
 * generated tree is silently discarded on the next compose, and `npm run verify`
 * fails the release when it detects it. Change the sources, or change the overlay
 * in build/overlay/, and recompose. See docs/CONTRIBUTING.md.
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
 * The two PATH/URL pairs are deliberately NOT collapsed into one. The core resolves
 * to the plugin root; the extended half resolves to extended/. A single shared PATH
 * would send every module require() and every module asset URL to the wrong
 * directory.
 */
define( 'BOLDFORM_VERSION', '__BOLDFORM_VERSION__' );
define( 'BOLDFORM_FILE', __FILE__ );
define( 'BOLDFORM_PATH', plugin_dir_path( __FILE__ ) );
define( 'BOLDFORM_URL', plugin_dir_url( __FILE__ ) );

define( 'BOLDFORM_EXT_VERSION', '__BOLDFORM_VERSION__' );
define( 'BOLDFORM_EXT_FILE', __FILE__ );
define( 'BOLDFORM_EXT_PATH', BOLDFORM_PATH . 'extended/' );
define( 'BOLDFORM_EXT_URL', BOLDFORM_URL . 'extended/' );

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
require_once BOLDFORM_PATH . 'standalone/class-boldform-conflict-guard.php';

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
require_once BOLDFORM_PATH . 'core.php';
require_once BOLDFORM_EXT_PATH . 'extended.php';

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
require_once BOLDFORM_PATH . 'standalone/class-boldform-migrator.php';

register_activation_hook( BOLDFORM_FILE, array( 'BoldForm_Standalone_Migrator', 'run' ) );
add_action( 'admin_init', array( 'BoldForm_Standalone_Migrator', 'maybe_run' ) );
