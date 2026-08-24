#!/usr/bin/env node
/**
 * BoldForm — release guard.
 *
 * Refuses to cut a release from a dirty working tree.
 *
 * The point is traceability: the zip that goes to the marketplace has to be
 * reproducible from a commit. If the tree carries uncommitted edits, the
 * artifact contains work that exists nowhere in history, and a later "what
 * exactly did we ship in 1.0.0?" has no answer. It also catches the common case
 * where `npm run makepot` rewrote the translation catalogue and nobody noticed.
 *
 * Build output is exempt -- `build/` and the generated `*.min.*` files are
 * git-ignored by design, so they never appear here in the first place.
 *
 * Not a git repository? Nothing to verify; the guard steps aside rather than
 * blocking a build.
 */

import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );

const git = ( args ) =>
	execFileSync( 'git', args, { cwd: ROOT, stdio: [ 'ignore', 'pipe', 'ignore' ] } ).toString();

try {
	git( [ 'rev-parse', '--is-inside-work-tree' ] );
} catch {
	console.log( 'Release guard: not a git repository, skipping the clean-tree check.' );
	process.exit( 0 );
}

const dirty = git( [ 'status', '--porcelain' ] ).split( '\n' ).filter( Boolean );

if ( dirty.length ) {
	console.error( 'Release guard: the working tree is not clean.\n' );
	dirty.slice( 0, 20 ).forEach( ( line ) => console.error( '  ' + line ) );
	if ( dirty.length > 20 ) console.error( `  ... and ${ dirty.length - 20 } more` );
	console.error(
		'\nCommit or stash these before releasing, so the artifact matches a commit.' +
		'\nIf languages/boldform.pot is the only change, that is `npm run makepot` doing its job -- commit it.' +
		'\n\nTo build without this check: npm run build'
	);
	process.exit( 1 );
}

const branch = git( [ 'rev-parse', '--abbrev-ref', 'HEAD' ] ).trim();
const head   = git( [ 'rev-parse', '--short', 'HEAD' ] ).trim();

console.log( `Release guard: clean tree on ${ branch } at ${ head }.` );
