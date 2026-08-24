#!/usr/bin/env node
/**
 * Composes the BoldForm plugin from its two sources.
 *
 * Run from the plugin root:  npm --prefix .compose run compose
 *
 * The sources stay canonical and are never modified. Output lands in the plugin
 * root beside this tooling, so the composed plugin IS the directory WordPress
 * activates — no staging directory, no symlink, and no chance of testing something
 * other than what ships.
 */

import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

import { rename, residuals } from './lib/rename.mjs';
import { applyPatches } from './lib/patch.mjs';
import { runAssertions } from './lib/assert.mjs';

const HERE = path.dirname( fileURLToPath( import.meta.url ) );
const COMPOSE = path.resolve( HERE, '..' );
const ROOT = path.resolve( COMPOSE, '..' );
const TMP = path.join( COMPOSE, '.tmp' );

const sources = JSON.parse( fs.readFileSync( path.join( COMPOSE, 'sources.json' ), 'utf8' ) );
const patchMap = JSON.parse( fs.readFileSync( path.join( COMPOSE, 'patches/patch-map.json' ), 'utf8' ) );

/** Directories and files the composed plugin owns. Cleared before each compose. */
const GENERATED = [
	'admin',
	'assets',
	'blocks',
	'extended',
	'includes',
	'languages',
	'public',
	'boldform.php',
	'core.php',
	'uninstall.php',
	'index.php',
	'readme.txt',
	'documentation',
	// Legacy: these files moved into includes/ (conflict guard, migrator, uninstall
	// partial, build manifest). Listed so a tree composed before the move has the old
	// directory cleared rather than left behind as orphans in the package. Safe to
	// drop once a build after the move has shipped.
	'standalone',
];

/** Never carried over from either source, whatever their `files` array says. */
const NEVER_SHIP = [
	'includes/appsero', // D-05: no telemetry SDK.
	'readme.txt', // wordpress.org metadata; BoldForm is not hosted there.
	'wpml-config.xml', // Regenerated for the new domain if it is ever needed.
	// D-17: BoldForm has no licence-activation system. These are the EDD Software
	// Licensing updater, the licence card's CSS/JS, and the licence state machine.
	'licenses',
	'includes/class-boldform-pro-license.php',
];

/** Extensions whose contents go through the rename pass. Everything else is copied verbatim. */
const TEXT = new Set( [ '.php', '.css', '.js', '.json', '.txt', '.html', '.svg', '.md', '.po', '.pot' ] );

/** Paths under the composed root that the rename must not touch. */
const RENAME_EXCLUDE = [ 'extended/vendor/' ];

const log = ( msg ) => process.stdout.write( `${ msg }\n` );
const step = ( n, msg ) => log( `\n\x1b[1m[${ n }/8]\x1b[0m ${ msg }` );

function fail( msg ) {
	process.stderr.write( `\n\x1b[31m✗ ${ msg }\x1b[0m\n` );
	process.exit( 1 );
}

// ---------------------------------------------------------------------------
// 1. Fetch
// ---------------------------------------------------------------------------

/**
 * Export one source at its pinned commit into the temp dir.
 *
 * `git archive` reads the commit, not the working tree, so a dirty checkout cannot
 * leak uncommitted work into a release. The SHA is resolved and reported so the
 * manifest records what was actually built, not what sources.json hoped for.
 *
 * @param {string} key   'lite' or 'pro'.
 * @param {Object} spec  Source spec from sources.json.
 * @return {{ dir: string, sha: string }}
 */
function fetchSource( key, spec ) {
	const repo = path.resolve( COMPOSE, spec.repo );

	if ( ! fs.existsSync( path.join( repo, '.git' ) ) ) {
		fail( `Source "${ key }" is not a git repository: ${ repo }` );
	}

	let sha;
	try {
		sha = execFileSync( 'git', [ '-C', repo, 'rev-parse', `${ spec.ref }^{commit}` ], {
			encoding: 'utf8',
		} ).trim();
	} catch {
		fail( `Source "${ key }": ref "${ spec.ref }" does not resolve in ${ repo }` );
	}

	const dir = path.join( TMP, key );
	fs.mkdirSync( dir, { recursive: true } );

	execFileSync( 'sh', [
		'-c',
		`git -C ${ JSON.stringify( repo ) } archive ${ sha } | tar -x -C ${ JSON.stringify( dir ) }`,
	] );

	log( `      ${ key }: ${ spec.ref } → ${ sha.slice( 0, 7 ) } (${ spec.version })` );

	/*
	 * Both sources mark package.json `export-ignore`, so it is absent from the
	 * archive — but its `files` array is the ship-list this build selects by. Read it
	 * out of the commit directly rather than off disk, so the selection is pinned to
	 * the same commit as the code it selects.
	 */
	const pkg = JSON.parse(
		execFileSync( 'git', [ '-C', repo, 'show', `${ sha }:package.json` ], { encoding: 'utf8' } )
	);

	/*
	 * Runtime dependencies that git does not carry.
	 *
	 * The extended source gitignores vendor/ and does not commit composer.lock, so
	 * neither the archive nor a `composer install` can reproduce it byte-for-byte
	 * from the pinned commit. It is copied from the checkout instead — the same
	 * vendor tree that ships in that plugin's own releases today — and the manifest
	 * records that it did not come from the commit. Without it, PDF and Excel export
	 * fatal at runtime rather than failing the build.
	 */
	const vendorFromWorktree = [];
	for ( const dep of spec.worktreeDirs || [] ) {
		const from = path.join( repo, dep );
		if ( ! fs.existsSync( from ) ) {
			fail( `Source "${ key }": required runtime directory "${ dep }" is missing from ${ repo }. Run composer install there first.` );
		}
		fs.cpSync( from, path.join( dir, dep ), { recursive: true } );
		vendorFromWorktree.push( dep );
		log( `      \x1b[33m!\x1b[0m ${ key }: ${ dep }/ taken from the checkout — not tracked in git` );
	}

	return { dir, sha, pkg, vendorFromWorktree };
}

// ---------------------------------------------------------------------------
// 2–3. Select and place
// ---------------------------------------------------------------------------

function walk( dir, base = dir, out = [] ) {
	for ( const entry of fs.readdirSync( dir, { withFileTypes: true } ) ) {
		const full = path.join( dir, entry.name );
		if ( entry.isDirectory() ) {
			walk( full, base, out );
		} else if ( entry.isFile() ) {
			out.push( path.relative( base, full ) );
		}
	}
	return out;
}

/**
 * Map a source-relative path to its path in the composed tree.
 *
 * Filenames carry the old namespace too (class-boldform-lite-admin.php), and the
 * require() strings inside the files are rewritten by the same rules — so the
 * filenames have to move with them or every include breaks. The two bootstraps are
 * special-cased: both would land on "boldform.php", which is the main plugin file.
 *
 * @param {string} rel    Source-relative path.
 * @param {string} prefix ''  for the core half, 'extended/' for the other.
 * @return {string}
 */
function placedPath( rel, prefix ) {
	if ( rel === 'boldform-lite.php' ) {
		return 'core.php';
	}
	if ( rel === 'boldform-pro.php' ) {
		return 'extended/extended.php';
	}
	// Only the plugin root's uninstall.php is ever invoked by WordPress. Both halves
	// ship one, so the core's moves aside and the overlay's root file runs the two in
	// turn — otherwise the core's routine would silently never run.
	if ( rel === 'uninstall.php' && prefix === '' ) {
		return 'includes/uninstall-core.php';
	}

	return prefix + rename( rel ).text;
}

function selectAndPlace( srcDir, prefix, filesList ) {
	const allow = new Set( filesList );
	const placed = [];

	for ( const rel of walk( srcDir ) ) {
		const top = rel.split( path.sep )[ 0 ];

		// The source's own `files` array is the ship-list; reusing it means the
		// plugin inherits both plugins' packaging fixes automatically.
		if ( ! allow.has( top ) ) {
			continue;
		}
		if ( NEVER_SHIP.some( ( p ) => rel === p || rel.startsWith( `${ p }/` ) ) ) {
			continue;
		}
		// Old translation catalogues are keyed to the old text domains and are
		// regenerated at stage 6.
		if ( rel.endsWith( '.pot' ) || rel.endsWith( '.po' ) || rel.endsWith( '.mo' ) ) {
			continue;
		}

		const dest = path.join( ROOT, placedPath( rel, prefix ) );
		fs.mkdirSync( path.dirname( dest ), { recursive: true } );
		fs.copyFileSync( path.join( srcDir, rel ), dest );
		placed.push( path.relative( ROOT, dest ) );
	}

	return placed;
}

function copyOverlay() {
	const src = path.join( COMPOSE, 'overlay' );
	const placed = [];

	for ( const rel of walk( src ) ) {
		const dest = path.join( ROOT, rel );
		fs.mkdirSync( path.dirname( dest ), { recursive: true } );

		let text = fs.readFileSync( path.join( src, rel ), 'utf8' );
		text = text.replaceAll( '__BOLDFORM_VERSION__', sources.product.version );
		fs.writeFileSync( dest, text );

		placed.push( rel );
	}

	return placed;
}

/**
 * Give every shipped directory the `index.php` "silence is golden" stub.
 *
 * The core half ships one in each of its own directories and the extended half
 * ships exactly one, in `languages/`. That asymmetry is invisible while both are
 * separate plugins and conspicuous once they are one tree: about thirty
 * directories under extended/ with no stub, sitting beside ten that have one.
 *
 * The stub is not a security control -- every PHP file in the tree carries its own
 * ABSPATH guard, and directory listing is a server setting -- so this is about the
 * tree reading as one plugin rather than two stitched together. Generated rather
 * than committed to the overlay so it cannot fall behind a source that adds a
 * directory.
 *
 * @return {Array<string>} Paths of the stubs this run created.
 */
function fillSilenceStubs() {
	const STUB = '<?php\n// Silence is golden.\n';
	const created = [];

	// Third-party trees are shipped exactly as their authors published them --
	// writing a file into vendor/ is modifying someone else's licensed code for
	// cosmetics. Tooling and build output are not shipped at all.
	const SKIP = new Set( [ 'vendor', 'node_modules', '.compose', 'build', 'docs', '.git' ] );

	const walkDirs = ( dir ) => {
		for ( const entry of fs.readdirSync( dir, { withFileTypes: true } ) ) {
			if ( ! entry.isDirectory() || SKIP.has( entry.name ) ) {
				continue;
			}

			const full = path.join( dir, entry.name );
			const stub = path.join( full, 'index.php' );

			if ( ! fs.existsSync( stub ) ) {
				fs.writeFileSync( stub, STUB );
				created.push( path.relative( ROOT, stub ) );
			}

			walkDirs( full );
		}
	};

	walkDirs( ROOT );

	return created;
}

// ---------------------------------------------------------------------------
// 4. Rename
// ---------------------------------------------------------------------------

/**
 * Rewrite the namespace across the composed sources.
 *
 * The overlay is deliberately NOT passed in. It is authored directly in the final
 * namespace, and it is the one place that must still be able to NAME the old
 * plugins — the conflict guard detects them by their plugin file. Renaming it would
 * rewrite those strings into this plugin's own path, so the guard would match
 * itself and BoldForm would deactivate on every activation.
 *
 * @param {string[]} files Composed-tree paths from the two sources only.
 * @return {{ totals: Object<string, number>, changed: number }}
 */
function renameTree( files ) {
	const totals = {};
	let changed = 0;

	for ( const rel of files ) {
		if ( RENAME_EXCLUDE.some( ( p ) => rel.startsWith( p ) ) ) {
			continue;
		}
		if ( ! TEXT.has( path.extname( rel ) ) ) {
			continue;
		}

		const file = path.join( ROOT, rel );
		const before = fs.readFileSync( file, 'utf8' );
		const { text, hits } = rename( before );

		if ( text !== before ) {
			fs.writeFileSync( file, text );
			changed++;
		}

		for ( const [ k, v ] of Object.entries( hits ) ) {
			totals[ k ] = ( totals[ k ] || 0 ) + v;
		}
	}

	return { totals, changed };
}

// ---------------------------------------------------------------------------
// 5. Manifest
// ---------------------------------------------------------------------------

function writeManifest( shas ) {
	const body = `<?php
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
	'version'    => '${ sources.product.version }',
	'composed'   => '${ new Date().toISOString().slice( 0, 10 ) }',
	'sources'    => array(
		'core'     => array(
			'tag' => '${ sources.lite.tag }',
			'sha' => '${ shas.lite }',
		),
		'extended' => array(
			'tag' => '${ sources.pro.tag }',
			'sha' => '${ shas.pro }',
		),
	),
);
`;

	fs.mkdirSync( path.join( ROOT, 'includes' ), { recursive: true } );
	fs.writeFileSync( path.join( ROOT, 'includes/build-manifest.php' ), body );
}

// ---------------------------------------------------------------------------
// 6b. Translation template
// ---------------------------------------------------------------------------

/**
 * Regenerate languages/boldform.pot from the composed tree.
 *
 * Both sources' catalogues are dropped at the select stage because they are keyed to
 * the old text domains; every msgid in them would be unreachable under 'boldform'.
 * This is the replacement, and it is why the plugin is translatable at all.
 *
 * Skipped with a warning rather than failing the build when wp-cli is unavailable —
 * the composed plugin still runs, it simply ships without a template for translators.
 */
function makePot() {
	const dest = path.join( ROOT, 'languages/boldform.pot' );
	fs.mkdirSync( path.join( ROOT, 'languages' ), { recursive: true } );

	try {
		execFileSync(
			'wp',
			[
				'i18n',
				'make-pot',
				ROOT,
				dest,
				`--slug=${ sources.product.slug }`,
				`--domain=${ sources.product.textdomain }`,
				// extended/vendor is third-party runtime code; .compose and docs are not shipped.
				'--exclude=.compose,docs,build,extended/vendor,node_modules',
				'--skip-plugins',
				'--skip-themes',
				// make-pot derives this from the plugin slug and assumes wordpress.org.
				// BoldForm is not hosted there, so the default sends a translator who
				// follows it to a support forum that does not exist.
				'--headers=' + JSON.stringify( { 'Report-Msgid-Bugs-To': 'https://wpboldform.com/support/' } ),
			],
			{ stdio: 'pipe' }
		);

		const potText = fs.readFileSync( dest, 'utf8' );

		if ( /wordpress\.org/.test( potText.split( '\n#: ' )[ 0 ] ) ) {
			throw new Error( 'POT header still points at wordpress.org' );
		}

		const msgids = ( potText.match( /^msgid /gm ) || [] ).length - 1;
		log( `      languages/boldform.pot — ${ msgids.toLocaleString() } strings` );
	} catch ( e ) {
		log( `      \x1b[33m! POT not generated (${ ( e.message || '' ).split( '\n' )[ 0 ] })\x1b[0m` );
		log( '        The plugin ships untranslatable until this runs. wp-cli is required.' );
	}
}

// ---------------------------------------------------------------------------
// 8b. Package
// ---------------------------------------------------------------------------

/** Top-level entries that are tooling or documentation, never shipped. */
const NOT_SHIPPED = new Set( [ '.compose', 'docs', 'build', '.gitignore', '.git' ] );

/**
 * Zip the composed plugin into build/boldform.zip.
 *
 * One top-level directory, named for the slug. WordPress and Envato both reject an
 * archive whose contents sit at the root or under a differently-named folder.
 */
function zip() {
	const out = path.join( ROOT, 'build' );
	const staged = path.join( out, sources.product.slug );

	fs.rmSync( out, { recursive: true, force: true } );
	fs.mkdirSync( staged, { recursive: true } );

	for ( const entry of fs.readdirSync( ROOT ) ) {
		// Dot-entries are excluded by shape, not by name. The named list below only
		// covers what this tooling creates; a stray .gitattributes -- copied in by
		// hand, tracked by nothing, generated by no stage -- shipped inside the zip
		// for exactly that reason, and Plugin Check flagged it as a hidden file.
		// A8 could not see it either: A8 scans the COMPOSED file list, and a file
		// compose never placed is not on it.
		if ( NOT_SHIPPED.has( entry ) || entry.startsWith( '.' ) ) {
			continue;
		}
		fs.cpSync( path.join( ROOT, entry ), path.join( staged, entry ), { recursive: true } );
	}

	const archive = `${ sources.product.slug }.zip`;
	execFileSync( 'zip', [ '-r', '-q', '-X', archive, sources.product.slug ], { cwd: out } );

	const listing = execFileSync( 'unzip', [ '-Z1', path.join( out, archive ) ], { encoding: 'utf8' } );
	const tops = new Set( listing.trim().split( '\n' ).map( ( l ) => l.split( '/' )[ 0 ] ) );

	if ( tops.size !== 1 || ! tops.has( sources.product.slug ) ) {
		fail( `A12: the zip must contain exactly one top-level directory "${ sources.product.slug }/", found: ${ [ ...tops ].join( ', ' ) }` );
	}

	const bytes = fs.statSync( path.join( out, archive ) ).size;
	log( `      build/${ archive } — ${ ( bytes / 1024 / 1024 ).toFixed( 1 ) } MB, ${ listing.trim().split( '\n' ).length } entries` );
	log( '      \x1b[32m✓ A12 single top-level directory\x1b[0m' );
}

// ---------------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------------

log( '\n\x1b[1mComposing BoldForm ' + sources.product.version + '\x1b[0m' );

step( 1, 'Fetch sources at their pinned commits' );
fs.rmSync( TMP, { recursive: true, force: true } );
const lite = fetchSource( 'lite', sources.lite );
const pro = fetchSource( 'pro', sources.pro );

step( 2, 'Clear previously generated output' );
for ( const g of GENERATED ) {
	fs.rmSync( path.join( ROOT, g ), { recursive: true, force: true } );
}

step( 3, 'Select and place' );
const placedCore = selectAndPlace( lite.dir, '', lite.pkg.files );
const placedExt = selectAndPlace( pro.dir, 'extended/', pro.pkg.files );
const placedOverlay = copyOverlay();
const allFiles = [ ...placedCore, ...placedExt, ...placedOverlay ];

const placedStubs = fillSilenceStubs();

log( `      core: ${ placedCore.length } files` );
log( `      extended: ${ placedExt.length } files` );
log( `      overlay: ${ placedOverlay.length } files` );
log( `      silence stubs: ${ placedStubs.length } added` );

step( 4, 'Patch (P1, P2, P3, P4b, P5)' );
// The same token the overlay uses. A patch that has to write the product version --
// the core half's version fallback is the one -- must not hard-code it, or the patch
// map becomes a fifth place a release bump has to remember.
const patchReport = applyPatches(
	ROOT,
	patchMap.patches.map( ( p ) => ( {
		...p,
		replace: String( p.replace ?? '' ).replaceAll( '__BOLDFORM_VERSION__', sources.product.version ),
	} ) )
);
for ( const r of patchReport ) {
	log( `      ${ r.ok ? '\x1b[32m✓\x1b[0m' : '\x1b[31m✗\x1b[0m' } ${ r.id }  ${ r.found }/${ r.expect }` );
}
if ( patchReport.some( ( r ) => ! r.ok ) ) {
	fail(
		'A patch did not match its expected count. The upstream source has moved — ' +
			're-verify docs/PATCHES.md against the new commit before shipping.'
	);
}

step( 5, 'Rename namespace (P4)' );
const { totals, changed } = renameTree( [ ...placedCore, ...placedExt ] );
const renameCount = Object.values( totals ).reduce( ( a, b ) => a + b, 0 );
log( `      ${ renameCount.toLocaleString() } identifier sites rewritten across ${ changed } files` );
for ( const [ k, v ] of Object.entries( totals ).sort( ( a, b ) => b[ 1 ] - a[ 1 ] ).slice( 0, 8 ) ) {
	log( `        ${ String( v ).padStart( 5 ) }  ${ k }` );
}

step( 6, 'Write build manifest and translation template' );
writeManifest( { lite: lite.sha, pro: pro.sha } );
makePot();

step( 7, 'Assert' );
const results = runAssertions( { root: ROOT, files: allFiles, residuals, sources, renameExclude: RENAME_EXCLUDE } );
let failed = 0;
for ( const r of results ) {
	const mark = r.ok ? '\x1b[32m✓\x1b[0m' : '\x1b[31m✗\x1b[0m';
	log( `      ${ mark } ${ r.id.padEnd( 4 ) } ${ r.name }` );
	if ( ! r.ok ) {
		failed++;
		for ( const d of r.detail.slice( 0, 12 ) ) {
			log( `           \x1b[31m${ d }\x1b[0m` );
		}
		if ( r.detail.length > 12 ) {
			log( `           … and ${ r.detail.length - 12 } more` );
		}
	}
}

step( 8, process.argv.includes( '--zip' ) ? 'Package' : 'Done' );
fs.rmSync( TMP, { recursive: true, force: true } );

if ( failed ) {
	fail( `${ failed } assertion(s) failed. Nothing was zipped.` );
}

if ( process.argv.includes( '--zip' ) ) {
	zip();
}

log( `\n\x1b[32m✓ Composed ${ allFiles.length } files into ${ ROOT }\x1b[0m\n` );
