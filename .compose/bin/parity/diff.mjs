/**
 * Runtime parity: does the composed plugin still do what the two source plugins do?
 *
 * The static assertions compare TEXT. This compares BEHAVIOUR — what is actually
 * registered in a live WordPress request — because the two bugs this harness was
 * written to catch were both invisible to a text check:
 *
 *   1. Six licence gates inside filter CALLBACKS emptied the builder palette of all
 *      16 premium field types while unlicensed. A16 checked a named method, so it
 *      passed. php -l passed. The tree was valid; the product was crippled.
 *   2. The de-brand split one admin page slug into two, so seven links pointed at a
 *      page that no longer registered. Both names were legal identifiers, so A2 had
 *      nothing to complain about. (A18 now catches that one statically too.)
 *
 * Usage — capture both sides, then diff:
 *
 *   wp plugin activate boldform && wp plugin deactivate boldform-lite boldform-pro
 *   BF_PROBE_OUT=/tmp/boldform.json  wp eval-file .compose/bin/parity/probe.php
 *   wp plugin deactivate boldform && wp plugin activate boldform-lite boldform-pro
 *   BF_PROBE_OUT=/tmp/litepro.json   wp eval-file .compose/bin/parity/probe.php
 *   node .compose/bin/parity/diff.mjs /tmp/boldform.json /tmp/litepro.json
 *
 * Exit 0 only when every remaining difference is a deliberate one listed in EXPECTED.
 */
import { readFileSync } from 'node:fs';
import { rename } from '../lib/rename.mjs';
const bf = JSON.parse( readFileSync( process.argv[ 2 ], 'utf8' ) );
const lp = JSON.parse( readFileSync( process.argv[ 3 ], 'utf8' ) );
const norm = v => rename( String( v ) ).text;

// Divergences that are deliberate product decisions, each with the decision that made it.
const EXPECTED = [
	[ /appsero|insights/i,                         'telemetry removed (D-05, guarded by A7)' ],
	[ /upgrade_cta|upgrade_url|upgrade_label|upgrade_modal|lock_title|lock_text|lock_hint|locked_.*teaser/i,
	                                               'upsell surface removed (P7, guarded by A16)' ],
	[ /dependency_notice|notice_button|core_is_active|core_plugin_file|core_has_locked_teasers/i,
	                                               'dependency gate removed (D-16, guarded by A4)' ],
	[ /^plugins_api$|^pre_set_site_transient_update_plugins$|^after_plugin_row_|EDD_SL_Plugin_Updater|licen[cs]e/i,
	                                               'no licence system: no activation, no EDD updater (D-17, guarded by A16)' ],
];
const IGNORE_KEYS = /__callbacks$/;

let unexplained = 0;
for ( const key of Object.keys( lp ) ) {
	if ( IGNORE_KEYS.test( key ) ) continue;
	const isObj = ! Array.isArray( lp[ key ] );
	const L = ( isObj ? Object.keys( lp[ key ] ) : lp[ key ] ).map( norm );
	const B = ( isObj ? Object.keys( bf[ key ] ) : bf[ key ] ).map( norm );
	const Ls = new Set( L ), Bs = new Set( B );
	const missing = L.filter( k => ! Bs.has( k ) );
	const extra   = B.filter( k => ! Ls.has( k ) );

	const buckets = new Map();
	const real = [];
	for ( const m of missing ) {
		// Attribute by the file the callback came from first — that is the fact —
		// and fall back to the hook name only where no file was recorded.
		const files = isObj ? ( lp[ key ][ L.indexOf ? Object.keys( lp[ key ] ).find( k => norm( k ) === m ) : m ] || [] ) : [];
		const fromTelemetry = Array.isArray( files ) && files.length > 0 &&
			files.every( f => /includes\/appsero\//.test( f ) );
		if ( fromTelemetry ) {
			const why = 'telemetry removed (D-05, guarded by A7)';
			if ( ! buckets.has( why ) ) buckets.set( why, [] );
			buckets.get( why ).push( m );
			continue;
		}
		const hit = EXPECTED.find( ( [ re ] ) => re.test( m ) );
		if ( hit ) {
			if ( ! buckets.has( hit[ 1 ] ) ) buckets.set( hit[ 1 ], [] );
			buckets.get( hit[ 1 ] ).push( m );
		} else real.push( m );
	}
	unexplained += real.length;
	const ok = real.length === 0;
	console.log( `${ ok ? '✓' : '✗' } ${ key.padEnd( 30 ) } litepro=${ String( L.length ).padStart( 4 ) }  boldform=${ String( B.length ).padStart( 4 ) }` );
	for ( const [ why, items ] of buckets ) console.log( `      · ${ items.length } absent — ${ why }` );
	if ( extra.length ) console.log( `      · ${ extra.length } added — standalone-only: ${ extra.join( ', ' ) }` );
	if ( real.length ) console.log( `      ✗ UNEXPLAINED (${ real.length }): ${ real.join( ', ' ) }` );
}
console.log( unexplained === 0
	? '\n✓ Every difference from the two-plugin install is a deliberate, documented one.'
	: `\n✗ ${ unexplained } unexplained difference(s).` );
process.exit( unexplained === 0 ? 0 : 1 );
