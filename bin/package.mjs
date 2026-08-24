#!/usr/bin/env node
/**
 * BoldForm — packaging step.
 *
 * Turns the working tree into the artifact a buyer downloads, and leaves both
 * forms of it in `build/`:
 *
 *   build/boldform-<version>.zip   the thing you upload
 *   build/boldform/                the same thing unpacked, to inspect
 *
 * The unpacked copy exists because "what is actually in the zip" is the question
 * that matters at release time, and answering it by unzipping into a temp
 * directory by hand is how packaging mistakes survive to the marketplace. It is
 * also what `npm run verify` reads.
 *
 * Two things happen here that `wp-scripts plugin-zip` will not do on its own:
 *
 *   - The npm manifest is removed. npm-packlist force-includes `package.json`
 *     no matter what the `files` field says, so the zip would otherwise carry
 *     our devDependencies and internal script names to buyers. Nothing reads it
 *     at runtime.
 *   - The archive is versioned on the way into `build/`. An artifact named
 *     `boldform.zip` tells you nothing six weeks later; `boldform-1.0.0.zip`
 *     cannot be confused with the previous release.
 */

import { execFileSync } from 'node:child_process';
import { rmSync, mkdirSync, renameSync, existsSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT    = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const pkg     = JSON.parse( readFileSync( path.join( ROOT, 'package.json' ), 'utf8' ) );
const SLUG    = pkg.name;
const VERSION = pkg.version;

const BUILD_DIR = path.join( ROOT, 'build' );
const STAGED    = path.join( ROOT, `${ SLUG }.zip` );
const FINAL     = path.join( BUILD_DIR, `${ SLUG }-${ VERSION }.zip` );

const sh = ( cmd, args ) =>
	execFileSync( cmd, args, { cwd: ROOT, stdio: [ 'ignore', 'pipe', 'pipe' ] } ).toString();

console.log( `Packaging ${ SLUG } ${ VERSION }` );

// 1. Build the archive from the `files` allowlist in package.json.
sh( 'npx', [ 'wp-scripts', 'plugin-zip' ] );

if ( ! existsSync( STAGED ) ) {
	console.error( `plugin-zip produced no ${ SLUG }.zip` );
	process.exit( 1 );
}

// 2. Drop the files npm insists on adding. `zip -d` exits non-zero when an entry
//    is absent, which is not an error here -- it just means it never shipped.
for ( const entry of [ `${ SLUG }/package.json`, `${ SLUG }/README.md` ] ) {
	try {
		sh( 'zip', [ '-q', '-d', STAGED, entry ] );
		console.log( `  removed ${ entry }` );
	} catch {
		/* not present; nothing to remove */
	}
}

// 3. Rebuild build/ from scratch so a stale artifact can never be mistaken for
//    the current one, then leave both the zip and its unpacked contents.
rmSync( BUILD_DIR, { recursive: true, force: true } );
mkdirSync( BUILD_DIR, { recursive: true } );

sh( 'unzip', [ '-qo', STAGED, '-d', BUILD_DIR ] );
renameSync( STAGED, FINAL );

const entries = sh( 'unzip', [ '-Z1', FINAL ] ).split( '\n' ).filter( Boolean ).length;
const bytes   = sh( 'stat', [ '-f', '%z', FINAL ] ).trim();

console.log( `\n  build/${ path.basename( FINAL ) }  (${ entries } entries, ${ ( bytes / 1024 / 1024 ).toFixed( 2 ) } MB)` );
console.log( `  build/${ SLUG }/  unpacked for inspection` );
