#!/usr/bin/env node
/**
 * BoldForm — JavaScript syntax gate.
 *
 * Parses every first-party script with the same engine the browser uses, which
 * is the check that actually matters before shipping: a syntax error in an
 * enqueued file takes out whatever feature it powers, silently, with nothing in
 * the PHP logs to explain it.
 *
 * This deliberately replaces `wp-scripts lint-js`. That command loads
 * @wordpress/eslint-plugin, which pulls in the @typescript-eslint stack, which
 * fails to initialise here on a project that contains no TypeScript at all. A
 * style linter that cannot run is worse than none, because it reports success by
 * never being invoked. Style is handled by `npm run lint:css` for stylesheets;
 * for scripts this gate is the one that must never be skipped.
 */

import { readdir, readFile } from 'node:fs/promises';
import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const run  = promisify( execFile );
const ROOT = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const ROOTS = [ 'assets', 'modules', 'admin', 'public', 'blocks' ];
const SKIP = new Set( [ 'node_modules', 'vendor', 'build', '.git' ] );

async function collect( dir, out = [] ) {
	let entries;
	try {
		entries = await readdir( dir, { withFileTypes: true } );
	} catch {
		return out;
	}
	for ( const e of entries ) {
		const full = path.join( dir, e.name );
		if ( e.isDirectory() ) {
			if ( ! SKIP.has( e.name ) ) await collect( full, out );
		} else if ( e.name.endsWith( '.js' ) ) {
			out.push( full );
		}
	}
	return out;
}

const files = ( await Promise.all( ROOTS.map( ( r ) => collect( path.join( ROOT, r ) ) ) ) ).flat();
const failures = [];

await Promise.all(
	files.map( async ( file ) => {
		try {
			await run( process.execPath, [ '--check', file ] );
		} catch ( err ) {
			const msg = ( err.stderr || err.message ).split( '\n' ).find( ( l ) => /Error|error/.test( l ) ) || 'parse failed';
			failures.push( `${ path.relative( ROOT, file ) }: ${ msg.trim() }` );
		}
	} )
);

console.log( `Checked ${ files.length } JavaScript file(s).` );

if ( failures.length ) {
	console.error( `\n${ failures.length } file(s) failed to parse:` );
	failures.forEach( ( f ) => console.error( `  ${ f }` ) );
	process.exit( 1 );
}

console.log( 'All parse cleanly.' );
