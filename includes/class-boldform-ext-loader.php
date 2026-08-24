<?php
/**
 * Hook registry abstraction (mirrors BoldForm's loader).
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages deferred action and filter registration.
 */
class BoldForm_Ext_Loader {

	/**
	 * Registered actions.
	 *
	 * @var array<int, array>
	 */
	private $actions = array();

	/**
	 * Registered filters.
	 *
	 * @var array<int, array>
	 */
	private $filters = array();

	/**
	 * Registers an action to be added later via run().
	 *
	 * @param string $hook     Action name.
	 * @param mixed  $component Object or class name.
	 * @param string $callback  Method name.
	 * @param int    $priority  Hook priority (default 10).
	 * @param int    $args      Number of args the callback accepts (default 1).
	 * @return void
	 */
	public function add_action( $hook, $component, $callback, $priority = 10, $args = 1 ) {
		$this->actions[] = array(
			'hook'      => $hook,
			'component' => $component,
			'callback'  => $callback,
			'priority'  => $priority,
			'args'      => $args,
		);
	}

	/**
	 * Registers a filter to be added later via run().
	 *
	 * @param string $hook     Filter name.
	 * @param mixed  $component Object or class name.
	 * @param string $callback  Method name.
	 * @param int    $priority  Hook priority (default 10).
	 * @param int    $args      Number of args the callback accepts (default 1).
	 * @return void
	 */
	public function add_filter( $hook, $component, $callback, $priority = 10, $args = 1 ) {
		$this->filters[] = array(
			'hook'      => $hook,
			'component' => $component,
			'callback'  => $callback,
			'priority'  => $priority,
			'args'      => $args,
		);
	}

	/**
	 * Executes deferred add_filter and add_action calls.
	 *
	 * @return void
	 */
	public function run() {
		foreach ( $this->filters as $f ) {
			add_filter(
				$f['hook'],
				array( $f['component'], $f['callback'] ),
				$f['priority'],
				$f['args']
			);
		}

		foreach ( $this->actions as $a ) {
			add_action(
				$a['hook'],
				array( $a['component'], $a['callback'] ),
				$a['priority'],
				$a['args']
			);
		}
	}
}
