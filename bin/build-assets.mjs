#!/usr/bin/env node
/**
 * BoldForm — production asset build.
 *
 * Minifies every first-party stylesheet and script in the shipped tree to a
 * sibling `.min.css` / `.min.js`. Nothing is bundled and nothing moves: each
 * source keeps its path, so every `wp_enqueue_*` call site in PHP stays exactly
 * as written. The swap to the minified file happens at runtime in
 * `includes/class-boldform-assets.php`, which falls back to the source whenever
 * a `.min` twin is missing — so a tree that has never been built still works,
 * and so does one built only in part.
 *
 * Deliberately NOT touched:
 *   - `*.min.js` / `*.min.css` sources (e.g. the vendored flatpickr build) —
 *     re-minifying an already-minified file gains nothing and risks mangling a
 *     third-party bundle.
 *   - anything under a `vendor/` directory (Leaflet) — third-party code ships
 *     as its author published it, which also keeps its licence intact.
 *
 * Usage:
 *   node bin/build-assets.mjs           build
 *   node bin/build-assets.mjs --clean   remove generated files
 *   node bin/build-assets.mjs --check   fail if any output is missing/stale
 */

import { readFile, writeFile, unlink, stat, readdir } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { minify as terser } from 'terser';
import postcss from 'postcss';
import cssnano from 'cssnano';

const ROOT  = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const ROOTS = [ 'assets', 'modules', 'admin', 'public', 'blocks' ];
const SKIP_DIRS = new Set( [ 'vendor', 'node_modules', 'build', '.git' ] );

const mode = process.argv.includes( '--clean' ) ? 'clean'
	: process.argv.includes( '--check' ) ? 'check'
	: 'build';

/** Recursively collect minifiable sources under a directory. */
async function collect( dir, out = [] ) {
	let entries;
	try {
		entries = await readdir( dir, { withFileTypes: true } );
	} catch {
		return out;
	}
	for ( const entry of entries ) {
		const full = path.join( dir, entry.name );
		if ( entry.isDirectory() ) {
			if ( ! SKIP_DIRS.has( entry.name ) ) await collect( full, out );
			continue;
		}
		const ext = path.extname( entry.name );
		if ( ext !== '.js' && ext !== '.css' ) continue;
		// A source that is already minified is left alone.
		if ( /\.min\.(js|css)$/.test( entry.name ) ) continue;
		out.push( full );
	}
	return out;
}

const minPathFor = ( file ) =>
	file.replace( /\.(js|css)$/, ( _m, ext ) => `.min.${ ext }` );

const kb = ( bytes ) => ( bytes / 1024 ).toFixed( 1 ) + 'K';

/**
 * Minify one file.
 *
 * `mangle.toplevel` stays off (terser's default): these are plain browser
 * scripts, not modules, and several of them publish globals that other files
 * and inline handlers read by name. Renaming a top-level binding would break
 * that contract silently.
 */
async function minifyFile( file ) {
	const source = await readFile( file, 'utf8' );

	if ( file.endsWith( '.css' ) ) {
		const result = await postcss( [ cssnano( { preset: 'default' } ) ] )
			.process( source, { from: file, to: minPathFor( file ) } );
		return result.css;
	}

	const result = await terser( source, {
		compress: true,
		mangle: true,
		format: {
			// Keep licence and preserve banners; drop ordinary comments.
			comments: /^!|@license|@preserve|@cc_on/i,
		},
	} );

	if ( result.error ) throw result.error;
	return result.code;
}

const files = ( await Promise.all( ROOTS.map( ( r ) => collect( path.join( ROOT, r ) ) ) ) ).flat();
files.sort();

if ( mode === 'clean' ) {
	let removed = 0;
	for ( const file of files ) {
		const target = minPathFor( file );
		if ( existsSync( target ) ) {
			await unlink( target );
			removed++;
		}
	}
	console.log( `Removed ${ removed } generated file(s).` );
	process.exit( 0 );
}

if ( mode === 'check' ) {
	const stale = [];
	for ( const file of files ) {
		const target = minPathFor( file );
		if ( ! existsSync( target ) ) {
			stale.push( `missing: ${ path.relative( ROOT, target ) }` );
			continue;
		}
		const [ a, b ] = await Promise.all( [ stat( file ), stat( target ) ] );
		if ( a.mtimeMs > b.mtimeMs ) {
			stale.push( `stale:   ${ path.relative( ROOT, target ) }` );
		}
	}
	if ( stale.length ) {
		console.error( `Asset build is out of date (${ stale.length }):` );
		stale.forEach( ( s ) => console.error( '  ' + s ) );
		console.error( '\nRun: npm run build' );
		process.exit( 1 );
	}
	console.log( `Asset build is current (${ files.length } files).` );
	process.exit( 0 );
}

let srcTotal = 0;
let outTotal = 0;
const failures = [];
const rows = [];

for ( const file of files ) {
	const rel = path.relative( ROOT, file );
	try {
		const code = await minifyFile( file );
		const target = minPathFor( file );
		await writeFile( target, code, 'utf8' );

		const srcSize = ( await stat( file ) ).size;
		const outSize = Buffer.byteLength( code );
		srcTotal += srcSize;
		outTotal += outSize;
		rows.push( { rel, srcSize, outSize } );
	} catch ( err ) {
		failures.push( { rel, message: err.message } );
	}
}

rows.sort( ( a, b ) => b.srcSize - a.srcSize );
for ( const r of rows.slice( 0, 10 ) ) {
	const saved = ( ( 1 - r.outSize / r.srcSize ) * 100 ).toFixed( 0 );
	console.log( `  ${ kb( r.srcSize ).padStart( 7 ) } -> ${ kb( r.outSize ).padStart( 7 ) }  (-${ saved }%)  ${ r.rel }` );
}

console.log( `\n${ rows.length } file(s) minified.` );
console.log( `Total ${ kb( srcTotal ) } -> ${ kb( outTotal ) }  (-${ ( ( 1 - outTotal / srcTotal ) * 100 ).toFixed( 1 ) }%)` );

if ( failures.length ) {
	console.error( `\n${ failures.length } file(s) FAILED:` );
	failures.forEach( ( f ) => console.error( `  ${ f.rel }: ${ f.message }` ) );
	process.exit( 1 );
}
