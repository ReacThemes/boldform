<?php
/**
 * Base interface for all Extended feature modules.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Interface for feature modules.
 *
 * Besides the two required methods below, a module may declare either of these
 * OPTIONAL registration channels. They are discovered with `method_exists()` in
 * `BoldForm_Ext::register_hooks()`, so adding one to a module needs no change here
 * and leaving both out is the normal case:
 *
 * - `register_persistent_hooks( BoldForm_Ext_Loader $loader )` — runs unconditionally,
 *   ignoring BOTH the license and the module's own toggle. For data defence only.
 *   Any module that persists its config through `boldform_form_settings_extra` MUST
 *   register that filter here; Core rebuilds the whole settings blob on save, so a
 *   gated filter deletes its keys on the next save of any form.
 * - `register_protective_hooks( BoldForm_Ext_Loader $loader )` — runs when the module's
 *   toggle is on, ignoring the license. For enforcement that must never silently lift:
 *   password walls, entry caps, spam checks, hold-for-review. A lock must never be
 *   able to become an unlock.
 */
interface BoldForm_Ext_Module_Interface {

	/**
	 * Whether this module's own on/off toggle is enabled.
	 *
	 * Checks ONLY the per-module option toggle (`BoldForm_Ext::is_module_enabled()`).
	 * License validity is a separate, module-agnostic gate enforced by the central
	 * loader (`BoldForm_Ext::register_hooks()`) — a module never needs to check it
	 * itself, and implementations should not duplicate that check here.
	 *
	 * @return bool
	 */
	public function is_enabled();

	/**
	 * Register all WordPress hooks for this module via the loader.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader instance.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader );
}
