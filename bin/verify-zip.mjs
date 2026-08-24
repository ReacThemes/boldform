#!/usr/bin/env node
/**
 * BoldForm — release artifact verification.
 *
 * Audits the built zip as its own artefact rather than trusting that it mirrors
 * the working tree. Most packaging defects are invisible from the source side: a
 * dev file that slipped into `files`, a built asset that never got rebuilt, a
 * missing vendor autoloader. The only way to know what a buyer receives is to
 * look inside what they download.
 */

import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import { stat } from 'node:fs/promises';
import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const run  = promisify( execFile );
const ROOT = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const pkg = JSON.parse( readFileSync( path.join( ROOT, 'package.json' ), 'utf8' ) );
const zip = process.argv[ 2 ] ?? path.join( ROOT, 'build', `${ pkg.name }-${ pkg.version }.zip` );

if ( ! existsSync( zip ) ) {
	console.error( `No artifact at ${ path.relative( ROOT, zip ) }. Run: npm run build` );
	process.exit( 1 );
}

const { stdout } = await run( 'unzip', [ '-Z1', zip ] );
const entries = stdout.split( '\n' ).filter( Boolean );
const failures = [];

/* Exactly one top-level directory, named for the plugin slug. WordPress installs
   the zip by its root folder name, so a second root or a wrong name produces a
   broken install. */
const roots = [ ...new Set( entries.map( ( e ) => e.split( '/' )[ 0 ] ) ) ];
if ( roots.length !== 1 || roots[ 0 ] !== 'boldform' ) {
	failures.push( `root folder should be exactly "boldform/", found: ${ roots.join( ', ' ) }` );
}

/* Nothing from the development side. Each of these is either a reviewer flag, a
   size problem, or a source-disclosure problem. */
const BANNED = [
	{ re: /(^|\/)node_modules\//,      why: 'development dependencies' },
	{ re: /(^|\/)\.git(\/|$)/,         why: 'git metadata' },
	{ re: /(^|\/)bin\//,               why: 'build scripts' },
	{ re: /(^|\/)package(-lock)?\.json$/, why: 'npm manifest' },
	{ re: /(^|\/)\.gitignore$/,        why: 'git config' },
	{ re: /(^|\/)\.env/,               why: 'environment file' },
	{ re: /(^|\/)\.DS_Store$/,         why: 'macOS metadata' },
	{ re: /\.map$/,                    why: 'source map' },
	{ re: /(^|\/)\.distignore$/,       why: 'packaging config' },
	{ re: /\.(zip|tar|gz)$/,           why: 'nested archive' },
];

/* Scoped to first-party paths. Composer libraries legitimately carry things
   that match these patterns -- php-font-lib ships `.map` character-encoding
   tables that are data, not source maps, and html5 ships a `bin/` code
   generator. Judging upstream's layout by our packaging rules produces noise
   that trains you to ignore the check. Vendored code is audited for licence and
   version instead, which is what actually matters about it. */
const firstParty = entries.filter( ( e ) => ! e.startsWith( 'boldform/vendor/' ) );

for ( const { re, why } of BANNED ) {
	const hits = firstParty.filter( ( e ) => re.test( e ) );
	if ( hits.length ) {
		failures.push( `${ why } in artifact (${ hits.length }): ${ hits.slice( 0, 3 ).join( ', ' ) }${ hits.length > 3 ? ' …' : '' }` );
	}
}

/* Things without which the plugin is broken on arrival. */
const REQUIRED = [
	'boldform/boldform.php',
	'boldform/readme.txt',
	'boldform/uninstall.php',
	'boldform/index.php',
	'boldform/vendor/autoload.php',
	'boldform/languages',
	'boldform/assets/js/builder.min.js',
	'boldform/assets/css/frontend.min.css',
];

const present = new Set( entries.map( ( e ) => e.replace( /\/$/, '' ) ) );
for ( const req of REQUIRED ) {
	if ( ! present.has( req ) && ! entries.some( ( e ) => e.startsWith( req + '/' ) ) ) {
		failures.push( `missing from artifact: ${ req }` );
	}
}

/* Both halves of every asset must ship: the minified file is what loads, and the
   readable source is what SCRIPT_DEBUG falls back to. Shipping only one breaks
   one of those two modes. */
const minified = entries.filter( ( e ) => /\.min\.(js|css)$/.test( e ) );
const orphans  = minified.filter( ( e ) => ! present.has( e.replace( /\.min\.(js|css)$/, '.$1' ) ) )
	.filter( ( e ) => ! /flatpickr/.test( e ) ); // vendored, ships minified only

if ( orphans.length ) {
	failures.push( `minified files with no source twin: ${ orphans.slice( 0, 3 ).join( ', ' ) }` );
}

const size = ( await stat( zip ) ).size;

console.log( `Artifact: ${ path.relative( ROOT, zip ) }` );
console.log( `  entries : ${ entries.length }` );
console.log( `  size    : ${ ( size / 1024 / 1024 ).toFixed( 2 ) } MB` );
console.log( `  minified: ${ minified.length } built assets` );

if ( failures.length ) {
	console.error( `\n${ failures.length } problem(s):` );
	failures.forEach( ( f ) => console.error( `  FAIL  ${ f }` ) );
	process.exit( 1 );
}

console.log( '\nArtifact verified.' );
