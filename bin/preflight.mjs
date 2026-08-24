#!/usr/bin/env node
/**
 * BoldForm — release preflight.
 *
 * The checks that must hold before a zip is worth building. Each one has been a
 * real defect at some point in this plugin's history, which is the bar for
 * earning a place here: a preflight that reports things nobody has ever got
 * wrong trains you to skim past it.
 *
 * Exits non-zero on the first category that fails, and prints every failure in
 * that category so one run tells you the whole story.
 */

import { readFile, readdir, stat } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const run  = promisify( execFile );
const ROOT = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );

const failures = [];
const notes    = [];

const fail = ( check, detail ) => failures.push( `${ check }: ${ detail }` );
const ok   = ( check, detail ) => notes.push( `  PASS  ${ check }${ detail ? ' — ' + detail : '' }` );

const read = ( rel ) => readFile( path.join( ROOT, rel ), 'utf8' );

/* ── 1. Version markers all agree ─────────────────────────────────────────── */

const bootstrap = await read( 'boldform.php' );
const readme    = await read( 'readme.txt' );
const pkg       = JSON.parse( await read( 'package.json' ) );
const blockJson = JSON.parse( await read( 'blocks/form/block.json' ) );

const pick = ( source, re, label ) => {
	const m = source.match( re );
	if ( ! m ) {
		fail( 'version', `could not read ${ label }` );
		return null;
	}
	return m[ 1 ];
};

const markers = {
	'plugin header':          pick( bootstrap, /^\s*\*\s*Version:\s*(.+?)\s*$/m, 'plugin header Version' ),
	'BOLDFORM_VERSION':       pick( bootstrap, /define\(\s*'BOLDFORM_VERSION',\s*'([^']+)'/, 'BOLDFORM_VERSION' ),
	'BOLDFORM_EXT_VERSION':   pick( bootstrap, /define\(\s*'BOLDFORM_EXT_VERSION',\s*'([^']+)'/, 'BOLDFORM_EXT_VERSION' ),
	'readme Stable tag':      pick( readme, /^Stable tag:\s*(.+?)\s*$/m, 'readme Stable tag' ),
	'package.json':           pkg.version,
	'block.json':             blockJson.version,
};

const distinct = [ ...new Set( Object.values( markers ).filter( Boolean ) ) ];

if ( distinct.length > 1 ) {
	fail( 'version', 'markers disagree — ' +
		Object.entries( markers ).map( ( [ k, v ] ) => `${ k }=${ v }` ).join( ', ' ) );
} else if ( distinct.length === 1 ) {
	ok( 'version markers', `all six read ${ distinct[ 0 ] }` );
}

// The changelog has to mention the version being shipped, or buyers get a zip
// whose "what changed" section stops at the previous release.
if ( distinct.length === 1 && ! new RegExp( `^=\\s*${ distinct[ 0 ].replace( /\./g, '\\.' ) }\\s*=`, 'm' ).test( readme ) ) {
	fail( 'changelog', `readme.txt has no "= ${ distinct[ 0 ] } =" entry` );
} else if ( distinct.length === 1 ) {
	ok( 'changelog', `readme.txt documents ${ distinct[ 0 ] }` );
}

/* ── 2. Nothing that must not ship ────────────────────────────────────────── */

const FORBIDDEN = [ '.env', '.env.local', 'composer.lock', '.DS_Store' ];
const shipped   = new Set( pkg.files ?? [] );

/*
 * `files` is load-bearing and there is no fallback worth having.
 *
 * wp-scripts plugin-zip branches on it: with `files` it uses npm-packlist, and
 * WITHOUT it, it falls back to a hardcoded eleven-pattern glob covering only
 * admin, build, includes, languages, public and a few root files. That glob does
 * not include assets/, modules/, blocks/, vendor/ or documentation/ -- so
 * deleting `files` would not produce a slightly wrong zip, it would produce a
 * plugin with no stylesheets, no feature modules and no PDF engine, and the
 * packaging step would still report success.
 *
 * `.distignore` does not save us here: plugin-zip never reads it in either
 * branch. It is honoured by `wp dist-archive`, a different tool we do not use.
 */
if ( shipped.size === 0 ) {
	fail( 'packaging', 'package.json has no `files` array — plugin-zip would fall back to a glob that omits assets/, modules/, blocks/ and vendor/' );
}

for ( const name of FORBIDDEN ) {
	if ( existsSync( path.join( ROOT, name ) ) && shipped.has( name ) ) {
		fail( 'packaging', `${ name } is present and listed in package.json files` );
	}
}

// Everything named in `files` must exist, or the zip silently ships short. This
// is the only gate on zip contents — there is no .distignore in the pipeline.
for ( const entry of shipped ) {
	if ( ! existsSync( path.join( ROOT, entry ) ) ) {
		fail( 'packaging', `package.json files lists "${ entry }", which does not exist` );
	}
}

// vendor/ is committed on purpose: PDF and Excel export need it at runtime and
// the zip is built from the working tree, with no composer install step.
if ( shipped.has( 'vendor' ) && ! existsSync( path.join( ROOT, 'vendor/autoload.php' ) ) ) {
	fail( 'packaging', 'vendor/ ships but vendor/autoload.php is missing — PDF and Excel export would fatal' );
}

if ( ! failures.some( ( f ) => f.startsWith( 'packaging' ) ) ) {
	ok( 'packaging', `${ shipped.size } top-level entries, all present` );
}

/* ── 3. PHP syntax across every shipped file ──────────────────────────────── */

async function collectPhp( dir, out = [] ) {
	let entries;
	try {
		entries = await readdir( dir, { withFileTypes: true } );
	} catch {
		return out;
	}
	for ( const entry of entries ) {
		const full = path.join( dir, entry.name );
		if ( entry.isDirectory() ) {
			if ( ! [ 'node_modules', '.git', 'build' ].includes( entry.name ) ) await collectPhp( full, out );
		} else if ( entry.name.endsWith( '.php' ) ) {
			out.push( full );
		}
	}
	return out;
}

const phpRoots = [ ...shipped ].filter( ( e ) => ! e.endsWith( '.php' ) );
const phpFiles = [
	...[ ...shipped ].filter( ( e ) => e.endsWith( '.php' ) ).map( ( e ) => path.join( ROOT, e ) ),
	...( await Promise.all( phpRoots.map( ( r ) => collectPhp( path.join( ROOT, r ) ) ) ) ).flat(),
];

let phpBad = 0;
await Promise.all(
	phpFiles.map( async ( file ) => {
		try {
			await run( 'php', [ '-l', file ] );
		} catch ( err ) {
			phpBad++;
			fail( 'php-lint', `${ path.relative( ROOT, file ) } — ${ ( err.stdout || err.message ).trim().split( '\n' )[ 0 ] }` );
		}
	} )
);

if ( ! phpBad ) ok( 'php syntax', `${ phpFiles.length } files clean` );

/* ── 4. Debug residue in shipped code ─────────────────────────────────────── */

// Scoped to first-party code. The vendored PDF and spreadsheet libraries carry
// their own debug helpers inside error paths; they are upstream's to own, and
// rewriting them would only make the next `composer update` painful.
const firstParty = phpFiles.filter( ( f ) => ! path.relative( ROOT, f ).startsWith( 'vendor' + path.sep ) );

const residue = [];
for ( const file of firstParty ) {
	const body = await readFile( file, 'utf8' );
	for ( const pattern of [ /\bvar_dump\s*\(/, /\bprint_r\s*\([^)]*\)\s*;/, /\bdd\s*\(/ ] ) {
		if ( pattern.test( body ) ) residue.push( `${ path.relative( ROOT, file ) } (${ pattern.source })` );
	}
}
if ( residue.length ) {
	residue.forEach( ( r ) => fail( 'debug-residue', r ) );
} else {
	ok( 'debug residue', `none in ${ firstParty.length } first-party PHP files` );
}

/* ── 5. JavaScript parses — sources AND built output ──────────────────────── */

try {
	const { stdout } = await run( 'node', [ path.join( ROOT, 'bin/lint-js.mjs' ) ] );
	ok( 'js syntax', stdout.match( /Checked (\d+)/ )?.[ 1 ] + ' files parse (sources and built output)' );
} catch ( err ) {
	( err.stdout || err.stderr || err.message ).trim().split( '\n' ).slice( 1 )
		.forEach( ( line ) => line.trim() && fail( 'js-syntax', line.trim() ) );
}

/* ── 6. Built assets are present and current ──────────────────────────────── */

try {
	await run( 'node', [ path.join( ROOT, 'bin/build-assets.mjs' ), '--check' ] );
	ok( 'asset build', 'current' );
} catch ( err ) {
	fail( 'asset-build', ( err.stdout || err.stderr || err.message ).trim().split( '\n' )[ 0 ] );
}

/* ── Report ───────────────────────────────────────────────────────────────── */

console.log( 'BoldForm preflight\n' );
notes.forEach( ( n ) => console.log( n ) );

if ( failures.length ) {
	console.error( `\n${ failures.length } problem(s):` );
	failures.forEach( ( f ) => console.error( `  FAIL  ${ f }` ) );
	process.exit( 1 );
}

console.log( '\nPreflight clean.' );
