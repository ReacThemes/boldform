<?php
/**
 * Build manifest — generated. Do not edit.
 *
 * Records exactly which source commits this build was composed from, so any shipped
 * zip can be recomposed years later and diffed against itself. That diff is what
 * makes "never hand-edit the composed output" enforceable rather than aspirational;
 * see .compose/bin/verify.mjs.
 *
 * @package BoldForm
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'version'    => '1.0.0',
	'composed'   => '2026-08-23',
	'sources'    => array(
		'core'     => array(
			'tag' => 'v1.1.8',
			'sha' => 'b03b408cd17ba5e3d6de24e1b9a76996bfe9b0a2',
		),
		'extended' => array(
			'tag' => 'v1.1.5',
			'sha' => '3a507258dc511139c547ece0dc05563f6cda90ab',
		),
	),
);
