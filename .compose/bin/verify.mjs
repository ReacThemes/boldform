#!/usr/bin/env node
/**
 * Anti-divergence check.
 *
 *   npm --prefix .compose run verify
 *
 * BoldForm is generated. The single rule the whole design rests on is that nobody
 * edits the generated tree — because an edit there survives exactly until the next
 * compose, and until then it is a fix that exists in the product and in no source.
 * That rule is worth nothing if it cannot be checked, so this checks it: hash the
 * tree, recompose it from the pinned commits, hash it again, and report anything
 * that moved.
 *
 * Run it before every release, and after any support escalation that involved
 * someone editing a file on a live site.
 */

import { execFileSync } from 'node:child_process';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname( fileURLToPath( import.meta.url ) );
const COMPOSE = path.resolve( HERE, '..' );
const ROOT = path.resolve( COMPOSE, '..' );

/** Not part of the generated tree. */
const SKIP_DIRS = new Set( [ '.compose', 'docs', 'build', '.git' ] );

/**
 * Files whose contents legitimately differ between two composes of the same sources.
 *
 * Both are stamped, not derived: the manifest records the date it was built, and the
 * POT header records when it was extracted. Neither says anything about whether the
 * code was tampered with, and including them would make every verify fail for the
 * one reason that never matters.
 */
const VOLATILE = new Set( [ 'standalone/build-manifest.php', 'languages/boldform.pot' ] );

function walk( dir, base = dir, out = [] ) {
	for ( const entry of fs.readdirSync( dir, { withFileTypes: true } ) ) {
		if ( dir === base && SKIP_DIRS.has( entry.name ) ) {
			continue;
		}
		const full = path.join( dir, entry.name );
		if ( entry.isDirectory() ) {
			walk( full, base, out );
		} else if ( entry.isFile() ) {
			out.push( path.relative( base, full ) );
		}
	}
	return out;
}

function snapshot() {
	const map = new Map();
	for ( const rel of walk( ROOT ) ) {
		if ( VOLATILE.has( rel ) ) {
			continue;
		}
		map.set( rel, crypto.createHash( 'sha256' ).update( fs.readFileSync( path.join( ROOT, rel ) ) ).digest( 'hex' ) );
	}
	return map;
}

const log = ( m ) => process.stdout.write( `${ m }\n` );

log( '\n\x1b[1mVerifying BoldForm against its sources\x1b[0m' );

if ( ! fs.existsSync( path.join( ROOT, 'boldform.php' ) ) ) {
	process.stderr.write( '\n\x1b[31m✗ Nothing composed yet. Run `npm --prefix .compose run compose` first.\x1b[0m\n' );
	process.exit( 1 );
}

const manifest = fs.readFileSync( path.join( ROOT, 'standalone/build-manifest.php' ), 'utf8' );
for ( const m of manifest.matchAll( /'(tag|sha)'\s*=>\s*'([^']+)'/g ) ) {
	log( `      ${ m[ 1 ] }: ${ m[ 2 ] }` );
}

log( '\n[1/3] Snapshot the shipped tree' );
const before = snapshot();
log( `      ${ before.size } files` );

log( '\n[2/3] Recompose from the pinned commits' );
try {
	execFileSync( 'node', [ path.join( HERE, 'compose.mjs' ) ], { stdio: 'pipe' } );
} catch ( e ) {
	process.stderr.write( `\n\x1b[31m✗ Recompose failed — the build cannot reproduce itself.\x1b[0m\n${ e.stdout || e.message }\n` );
	process.exit( 1 );
}

log( '\n[3/3] Diff' );
const after = snapshot();

const edited = [];
const removed = [];
const added = [];

for ( const [ rel, hash ] of before ) {
	if ( ! after.has( rel ) ) {
		removed.push( rel );
	} else if ( after.get( rel ) !== hash ) {
		edited.push( rel );
	}
}
for ( const rel of after.keys() ) {
	if ( ! before.has( rel ) ) {
		added.push( rel );
	}
}

if ( ! edited.length && ! removed.length && ! added.length ) {
	log( '\n\x1b[32m✓ The shipped tree is exactly what the sources produce. No hand edits.\x1b[0m\n' );
	process.exit( 0 );
}

process.stderr.write( '\n\x1b[31m✗ The shipped tree does not match what its sources produce.\x1b[0m\n' );
process.stderr.write(
	'\n  Something was edited in the generated tree. That change now exists in the\n' +
		'  product and in neither source, so the next compose deletes it silently.\n' +
		'  Move it into the right source — or into .compose/overlay — and recompose.\n\n'
);

for ( const [ label, list ] of [
	[ 'edited by hand', edited ],
	[ 'present in the shipped tree but not produced by a compose', added ],
	[ 'produced by a compose but missing from the shipped tree', removed ],
] ) {
	if ( ! list.length ) {
		continue;
	}
	process.stderr.write( `  ${ list.length } ${ label }:\n` );
	for ( const f of list.slice( 0, 25 ) ) {
		process.stderr.write( `    ${ f }\n` );
	}
	if ( list.length > 25 ) {
		process.stderr.write( `    … and ${ list.length - 25 } more\n` );
	}
	process.stderr.write( '\n' );
}

process.exit( 1 );
