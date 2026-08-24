/**
 * Build assertions. Every one of them guards a failure that is silent in production.
 *
 * "Silent" is the selection criterion. A build that will not activate announces
 * itself; a build whose 28 feature modules quietly never register, or whose strings
 * quietly stop translating, ships and reaches customers.
 */

import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

const read = ( root, rel ) => fs.readFileSync( path.join( root, rel ), 'utf8' );
const exists = ( root, rel ) => fs.existsSync( path.join( root, rel ) );

/**
 * Run every assertion.
 *
 * @param {Object} ctx Composition context.
 * @return {Array<{ id: string, name: string, ok: boolean, detail: string[] }>}
 */
export function runAssertions( ctx ) {
	const { root, files, residuals, renameExclude } = ctx;

	const php = files.filter( ( f ) => f.endsWith( '.php' ) );
	const own = files.filter( ( f ) => ! renameExclude.some( ( p ) => f.startsWith( p ) ) );
	const ownPhp = own.filter( ( f ) => f.endsWith( '.php' ) );
	const out = [];

	const check = ( id, name, fn, opts = {} ) => {
		let detail = [];
		try {
			detail = fn() || [];
		} catch ( e ) {
			detail = [ `assertion threw: ${ e.message }` ];
		}
		out.push( {
			id,
			name: opts.soft && detail.length ? `${ name }  \x1b[33m(advisory)\x1b[0m` : name,
			ok: opts.soft ? true : detail.length === 0,
			detail,
		} );
	};

	// -----------------------------------------------------------------------
	check( 'A1', 'Exactly one Plugin Name header in the tree', () => {
		const carriers = php.filter( ( f ) => /^\s*\*\s*Plugin Name:/m.test( read( root, f ) ) );
		return carriers.length === 1 && carriers[ 0 ] === 'boldform.php'
			? []
			: [ `expected only boldform.php, found: ${ carriers.join( ', ' ) || 'none' }` ];
	} );

	// -----------------------------------------------------------------------
	check( 'A2', 'No surviving boldform-lite / boldform-pro identifiers', () => {
		const bad = [];
		for ( const f of own ) {
			if ( ! /\.(php|css|js|json|txt|html|svg)$/.test( f ) ) {
				continue;
			}
			for ( const r of residuals( read( root, f ) ) ) {
				bad.push( `${ f }:${ r.line }  [${ r.token }]  ${ r.context }` );
			}
		}
		return bad;
	} );

	// -----------------------------------------------------------------------
	check( 'A3', 'No old plugin-directory paths in asset URLs', () => {
		const bad = [];
		for ( const f of own ) {
			const text = read( root, f );
			const m = text.match( /plugins\/boldform-(lite|pro)\//g );
			if ( m ) {
				bad.push( `${ f }: ${ m.length } occurrence(s)` );
			}
		}
		return bad;
	} );

	// -----------------------------------------------------------------------
	check( 'A4', 'Feature-module dependency gate cannot fail', () => {
		const f = 'extended/extended.php';
		if ( ! exists( root, f ) ) {
			return [ `${ f } missing` ];
		}
		const text = read( root, f );
		const bad = [];

		if ( ! /function boldform_core_is_compatible\(\) \{\s*\n\s*return true;\s*\n\}/.test( text ) ) {
			return [
				'boldform_core_is_compatible() is not an unconditional `return true`. ' +
					'The composed build has one version constant, so a surviving version_compare() ' +
					'tests the product version against a floor inherited from the add-on — it fails, ' +
					'and every feature module silently goes inert.',
			];
		}
		if ( /MIN_LITE_VERSION|MIN_CORE_VERSION/.test( text ) ) {
			bad.push( 'a minimum-version floor constant survives in extended/extended.php' );
		}
		return bad;
	} );

	// -----------------------------------------------------------------------
	check( 'A6', 'php -l clean across every composed PHP file', () => {
		const bad = [];
		for ( const f of ownPhp ) {
			try {
				execFileSync( 'php', [ '-l', path.join( root, f ) ], { stdio: 'pipe' } );
			} catch ( e ) {
				bad.push( `${ f }: ${ ( e.stdout || e.message ).toString().trim().split( '\n' )[ 0 ] }` );
			}
		}
		return bad;
	} );

	// -----------------------------------------------------------------------
	check( 'A7', 'No telemetry SDK anywhere in the tree', () => {
		const bad = files.filter( ( f ) => /appsero/i.test( f ) ).map( ( f ) => `file: ${ f }` );
		for ( const f of ownPhp ) {
			if ( /APPSERO|Appsero\\\\Client|appsero_hash/.test( read( root, f ) ) ) {
				bad.push( `reference: ${ f }` );
			}
		}
		return bad;
	} );

	// -----------------------------------------------------------------------
	check( 'A8', 'No development files in the shipped tree', () => {
		const forbidden = /(^|\/)(node_modules|tests|\.git|package\.json|package-lock\.json|composer\.json|composer\.lock|webpack\.config\.js|\.distignore|\.gitattributes)(\/|$)/;
		const bad = files
			.filter( ( f ) => forbidden.test( f ) && ! f.startsWith( 'extended/vendor/' ) )
			.map( ( f ) => `ships: ${ f }` );

		/*
		 * `files` is what compose PLACED. The zip is built from what is on DISK, and
		 * the two are not the same set: a file nobody generated and nothing tracks
		 * still gets copied. That gap shipped a .gitattributes inside the release
		 * archive while this assertion passed, so the root directory is now read
		 * directly. Only the tooling's own entries are expected here -- anything else
		 * at the root is either a stray or a new stage nobody added to this list.
		 */
		const EXPECTED_ROOT = new Set( [ 'build', 'docs' ] );

		for ( const entry of fs.readdirSync( root ) ) {
			// Dot-entries are excluded from the archive by shape, so they cannot
			// reach a customer whatever they are; this mirrors that rule rather than
			// duplicating a list of them. What matters here is the other kind of
			// stray: an ordinary file or directory at the root that no stage placed,
			// which the zip WOULD copy.
			if ( entry.startsWith( '.' ) || EXPECTED_ROOT.has( entry ) ) {
				continue;
			}
			if ( files.some( ( f ) => f === entry || f.startsWith( `${ entry }/` ) ) ) {
				continue;
			}
			bad.push( `untracked at plugin root, yet copied into the zip: ${ entry }` );
		}

		return bad;
	} );

	// -----------------------------------------------------------------------
	check( 'A9', 'Runtime dependencies present', () => {
		const bad = [];
		if ( ! exists( root, 'extended/vendor/autoload.php' ) ) {
			bad.push( 'extended/vendor/autoload.php missing — PDF and Excel export would fatal' );
		}
		return bad;
	} );

	// -----------------------------------------------------------------------
	check( 'A13', 'The shipped text domain is actually loaded', () => {
		const hits = ownPhp.filter( ( f ) =>
			/load_plugin_textdomain\(\s*'boldform'/.test( read( root, f ) )
		);
		return hits.length
			? []
			: [
					'no load_plugin_textdomain( \'boldform\', … ) call. The core half never had one ' +
						'— it relied on wordpress.org language packs. Off wordpress.org that loads ' +
						'nothing at all, including the .mo files this plugin ships itself.',
			  ];
	} );

	// -----------------------------------------------------------------------
	check( 'A14', 'No duplicate class or function declarations', () => {
		const seen = new Map();
		const bad = [];

		for ( const f of ownPhp ) {
			const text = read( root, f );
			const decls = [
				...[ ...text.matchAll( /^\s*(?:final\s+|abstract\s+)?class\s+([A-Za-z0-9_]+)/gm ) ].map(
					( m ) => `class ${ m[ 1 ] }`
				),
				...[ ...text.matchAll( /^function\s+([a-z0-9_]+)\s*\(/gm ) ].map( ( m ) => `function ${ m[ 1 ] }` ),
			];

			for ( const d of decls ) {
				if ( seen.has( d ) ) {
					bad.push( `${ d } declared in both ${ seen.get( d ) } and ${ f }` );
				} else {
					seen.set( d, f );
				}
			}
		}
		return bad;
	} );

	// -----------------------------------------------------------------------
	check( 'A15', 'Every require target resolves', () => {
		const bad = [];
		const consts = {
			BOLDFORM_PATH: '',
			BOLDFORM_EXT_PATH: 'extended/',
			BOLDFORM_EXT_MODULES: 'extended/modules/',
		};

		for ( const f of ownPhp ) {
			const text = read( root, f );
			for ( const m of text.matchAll(
				/require(?:_once)?\s+(BOLDFORM_[A-Z_]+)\s*\.\s*'([^']+)'/g
			) ) {
				const base = consts[ m[ 1 ] ];
				if ( base === undefined ) {
					bad.push( `${ f }: unknown base constant ${ m[ 1 ] }` );
					continue;
				}
				if ( ! exists( root, base + m[ 2 ] ) ) {
					bad.push( `${ f }: require ${ m[ 1 ] } . '${ m[ 2 ] }' → missing ${ base }${ m[ 2 ] }` );
				}
			}
		}
		return bad;
	} );

	// -----------------------------------------------------------------------
	check( 'A17', 'Every plugin function called is still defined', () => {
		/*
		 * Catches the failure mode the patch stage creates: a patch removes a block,
		 * that block happened to define a function, and a caller somewhere else in the
		 * tree is now a fatal — on whichever screen happens to reach it. Nothing else
		 * here sees it. php -l does not, because an undefined function is a runtime
		 * error, not a syntax one.
		 */
		const defined = new Set();
		const called = new Map();

		for ( const f of ownPhp ) {
			const text = read( root, f );

			for ( const m of text.matchAll( /^\s*function\s+(boldform_[a-z0-9_]+)\s*\(/gm ) ) {
				defined.add( m[ 1 ] );
			}
			/*
			 * Strip comments first. Doc blocks routinely cite hooks as
			 * `boldform_entry_created()`, which is prose about a hook name, not a call
			 * to a function — and reporting those buries the one real finding.
			 */
			const code = text
				.replace( /\/\*[\s\S]*?\*\//g, '' )
				.replace( /(^|[^:])\/\/[^\n]*/g, '$1' );

			// Calls, excluding declarations and anything used as a callback string.
			for ( const m of code.matchAll( /(?<!function\s)(?<![\w$>'"])\b(boldform_[a-z0-9_]+)\s*\(/g ) ) {
				if ( ! called.has( m[ 1 ] ) ) {
					called.set( m[ 1 ], f );
				}
			}
		}

		const bad = [];
		for ( const [ fn, file ] of called ) {
			if ( ! defined.has( fn ) ) {
				bad.push( `${ file }: calls ${ fn }() — not defined anywhere in the tree` );
			}
		}
		return bad;
	} );

	// -----------------------------------------------------------------------
	check( 'A16', 'No licensing machinery of any kind', () => {
		/*
		 * D-17: BoldForm has no licence-activation system.
		 *
		 * This assertion started life checking that no FEATURE was gated on a licence,
		 * and it was too narrow twice over. It watched one named method, so six gates
		 * hidden inside filter callbacks sailed past it and shipped a plugin whose
		 * builder palette was empty for every unactivated buyer. And the narrow question
		 * was the wrong one anyway: the buyer has already paid before the plugin is
		 * installed, so there is nothing for activation to establish.
		 *
		 * The whole layer is therefore gone -- the EDD updater, the licence state
		 * machine, the Envato purchase-code adapter, the settings tab, the nag notice
		 * and the store constants -- and this asserts its absence rather than its good
		 * behaviour. An absent subsystem cannot regress; a well-behaved one can.
		 */
		const bad = [];

		// Files that must not exist.
		for ( const f of [
			'extended/licenses',
			'extended/includes/class-boldform-ext-license.php',
			'includes/class-boldform-envato-license.php',
		] ) {
			if ( exists( root, f ) ) {
				bad.push( `${ f } is back in the tree; BoldForm ships no licensing (D-17).` );
			}
		}

		// Symbols that must appear nowhere, in PHP, JS or CSS.
		const BANNED = [
			[ /is_entitled/, 'an entitlement check' ],
			[ /get_license\s*\(/, 'a licence accessor' ],
			[ /EDD_SL_Plugin_Updater/, 'the EDD updater' ],
			[ /edd_action/, 'an EDD API call' ],
			[ /BoldForm_Ext_License|BoldForm_Envato_License/, 'the licence classes' ],
			[ /BOLDFORM_EXT_ITEM_ID|BOLDFORM_EXT_STORE_URL|BOLDFORM_ENVATO/, 'a store constant' ],
		];
		const scan = own.filter( ( f ) => /\.(php|js|css)$/.test( f ) );
		for ( const f of scan ) {
			// Strip comments first. This asserts about CODE; a docblock that mentions
			// the retired licence layer is a documentation problem, not a live gate,
			// and conflating the two makes the assertion cry wolf.
			const text = read( root, f )
				.replace( /\/\*[\s\S]*?\*\//g, '' )
				.replace( /^[ \t]*\/\/.*$/gm, '' );
			for ( const [ re, what ] of BANNED ) {
				if ( re.test( text ) ) {
					bad.push( `${ f } contains ${ what } (${ re.source }).` );
				}
			}
		}

		// The upsell switches the core owns must still be forced off.
		const ext = read( root, 'extended/extended.php' );
		for ( const sw of [
			'boldform_show_upgrade_cta',
			'boldform_show_locked_fields_teaser',
			'boldform_show_locked_templates_teaser',
			'boldform_show_locked_export_teaser',
		] ) {
			if ( ! ext.includes( `add_filter( '${ sw }', '__return_false' )` ) ) {
				bad.push( `${ sw } is not forced off` );
			}
		}

		// The integration lock decoration must be gone, not merely unreachable.
		if ( /\$defs\[ \$type \]\['locked'\]/.test( ext ) ) {
			bad.push( 'extended/extended.php still decorates integrations with a lock.' );
		}

		return bad;
	} );

	// -----------------------------------------------------------------------
	check( 'A18', 'Every admin link points at a page that registers', () => {
		/*
		 * The composition can silently split one slug into two.
		 *
		 * The de-brand renames the extended settings page from a tier name to
		 * 'boldform-advanced'. That override is quote-anchored, so it matched the
		 * bare literal at add_submenu_page() but not the same slug embedded in
		 * `admin_url( 'admin.php?page=...' )`, which fell through to the generic
		 * prefix rule and became a different name. The page registered under one
		 * slug and seven links pointed at the other -- among them the settings
		 * screen's own tab navigation and its post-save redirect, so saving the
		 * screen landed on "Sorry, you are not allowed to access this page."
		 *
		 * php -l cannot see it, A2 cannot see it (both names are legal), and it
		 * only appears when a human clicks. So compare the two sets directly.
		 */
		const bad = [];
		const scan = ownPhp;

		const registered = new Set();
		const linked = new Map();

		for ( const f of scan ) {
			const src = read( root, f );

			for ( const m of src.matchAll(
				/add_(?:sub)?menu_page\(([\s\S]{0,900}?)\)\s*;/g
			) ) {
				// The slug is the 5th argument of add_submenu_page and the 4th of
				// add_menu_page; both are the last quoted literal before the callback.
				// `[^']*`, not `[^']+`: an empty first argument -- add_submenu_page( '', ... )
				// registers a hidden page, and BoldForm has two -- would otherwise fail to
				// match, desynchronising every following quote pair and losing the slug.
				const args = m[ 1 ].match( /'([^']*)'/g ) || [];
				for ( const a of args ) {
					const v = a.slice( 1, -1 );
					if ( /^boldform[a-z0-9-]*$/.test( v ) ) { registered.add( v ); }
				}
			}

			for ( const m of src.matchAll( /page=(boldform[a-z0-9-]*)/g ) ) {
				if ( ! linked.has( m[ 1 ] ) ) { linked.set( m[ 1 ], new Set() ); }
				linked.get( m[ 1 ] ).add( f );
			}
		}

		for ( const [ slug, where ] of linked ) {
			if ( ! registered.has( slug ) ) {
				bad.push(
					`page=${ slug } is linked from ${ [ ...where ].join( ', ' ) } but no ` +
						`add_menu_page/add_submenu_page registers it. Registered: ` +
						`${ [ ...registered ].sort().join( ', ' ) }`
				);
			}
		}

		return bad;
	} );

	// -----------------------------------------------------------------------
	check( 'A19', 'Every enqueued local asset exists on disk', () => {
		/*
		 * The gap that shipped a broken map.
		 *
		 * The add-on bundles Leaflet under modules/advanced-fields/assets/vendor/, and
		 * its .gitignore carries a bare `vendor/` -- which matches a directory of that
		 * name at ANY depth. So Leaflet was untracked, absent from the pinned commit,
		 * and absent from the composed tree, while the code went on enqueueing
		 * `vendor/leaflet/leaflet.js`. Turning the map on gave a visitor two 404s.
		 *
		 * Nothing caught it: A9 checks the Composer autoloader, A15 checks `require`
		 * targets, and the runtime asset sweep only ever sees handles that the current
		 * request happened to enqueue -- and this one is conditional on a per-field
		 * setting. So check the literals instead: every .js/.css path a PHP file names
		 * must correspond to a file that exists somewhere in the tree.
		 */
		const bad = [];
		const onDisk = new Set( files.map( ( f ) => f.replace( /\\/g, '/' ) ) );

		for ( const f of ownPhp ) {
			const text = read( root, f ).replace( /\/\*[\s\S]*?\*\//g, '' );
			const lines = text.split( '\n' );
			for ( let i = 0; i < lines.length; i++ ) {
				for ( const m of lines[ i ].matchAll( /'([^']+\.(?:js|css))'/g ) ) {
				const ref = m[ 1 ];
				// Remote SDKs (Stripe, PayPal) and bare core handles are not our files.
				if ( /^https?:|^\/\// .test( ref ) || ! ref.includes( '/' ) ) {
					continue;
				}
				// WordPress's own files, re-registered by path. wp-color-picker and iris
				// are registered by core only inside wp-admin, so the front end has to
				// point at the same core files itself -- they are not ours to ship.
				if ( /admin_url\(|includes_url\(|site_url\(|home_url\(/.test( lines[ i ] ) ) {
					continue;
				}
				const tail = ref.replace( /^\.?\//, '' );
				if ( ! [ ...onDisk ].some( ( p ) => p === tail || p.endsWith( '/' + tail ) ) ) {
					bad.push( `${ f }: enqueues "${ ref }", which is not in the composed tree.` );
				}
				}
			}
		}
		return [ ...new Set( bad ) ];
	} );

	// -----------------------------------------------------------------------
	check( 'A10', 'No product-tier wording in user-facing strings', () => {
		/*
		 * "Pro" and "Lite" named tiers of a two-plugin product. BoldForm has one tier,
		 * so any surviving instance either sells the reader something they already own
		 * or credits a feature to a plugin that does not exist. Scoped to translatable
		 * strings, because those are the ones a person reads.
		 */
		const bad = [];
		const re = /(?:__|_e|_x|esc_html__|esc_attr__|esc_html_e|esc_attr_e)\(\s*'([^']*\b(?:Pro|Lite)\b[^']*)'/g;

		for ( const f of ownPhp ) {
			for ( const m of read( root, f ).matchAll( re ) ) {
				bad.push( `${ f }: "${ m[ 1 ].slice( 0, 90 ) }"` );
			}
		}

		/*
		 * The same words inside a shipped script. Translatable PHP was never the whole
		 * surface: a settings pane built as a string in JS is read by exactly the same
		 * person, and one of them told the user to find their Akismet key on a "Pro
		 * Settings" screen this product does not have. Sentence-shaped literals only --
		 * a bare identifier or a class name is not something anybody reads.
		 */
		// Single-line literals only, comments stripped first: an apostrophe inside a
		// prose comment ("Lite's canvas") otherwise opens a quote that runs on for
		// paragraphs and matches everything after it.
		const jsRe = /(['"])((?:[^'"\\\n]|\\.){12,}?)\1/g;

		for ( const f of files ) {
			if ( ! f.endsWith( '.js' ) || f.includes( 'vendor/' ) || f.includes( 'vendor\\' ) ) {
				continue;
			}

			const code = read( root, f )
				.replace( /\/\*[\s\S]*?\*\//g, '' )
				.replace( /^[ \t]*\/\/.*$/gm, '' );

			for ( const m of code.matchAll( jsRe ) ) {
				const lit = m[ 2 ];
				if ( ! /\b(?:Pro|Lite)\b/.test( lit ) || ! /\s/.test( lit ) ) {
					continue;
				}
				bad.push( `${ f }: "${ lit.slice( 0, 90 ) }"` );
			}
		}

		return bad;
	} );

	// -----------------------------------------------------------------------
	check( 'A20', 'No tier name anywhere in the shipped tree', () => {
		/*
		 * A10 guards the words a person READS. This guards the words a person can
		 * FIND -- which turned out to be a different, and much larger, set: after a
		 * clean compose the tree still carried 1,094 of them, in variable names
		 * (`$pro`), array keys (`'group' => 'pro'`), CSS classes
		 * (`boldform-up-col-pro`), two asset FILENAMES that load on every admin
		 * screen (`admin-pro.css`, `admin-pro.js`) and 729 lines of comment prose.
		 *
		 * None of it changed how the plugin behaved, which is exactly why nothing
		 * caught it: A2 only sees names built on the `boldform` stem, and A10 only
		 * sees translatable strings. For a single-tier product sold as one plugin,
		 * a class named "pro" in the element inspector and a file named "admin-pro"
		 * in the network tab both say the same wrong thing about what this is.
		 *
		 * Three names are stripped before the scan rather than excluded by pattern:
		 * MailerLite is an integration this plugin supports, LiteSpeed a server, and
		 * LiteLLM an API dialect. Naming them here is what makes the rename rules'
		 * claim that no rule can match them a checked fact rather than a comment --
		 * a future rule that did start rewriting them fails this assertion, because
		 * the mangled name would no longer be stripped and the residue would surface.
		 */
		const KEEP = [ 'MailerLite', 'LiteSpeed', 'LiteLLM' ];

		/*
		 * Every shape "pro" or "lite" can take as a name: a bare word, a segment
		 * joined by - or _, and either half of a camelCase identifier. Ordinary
		 * English is excluded by the boundaries alone -- "properties", "progress",
		 * "provider", "product", "prototype" and "profile" all fail every branch.
		 */
		const HITS = [
			/\b(?:pro|lite)\b/gi,
			/[_-](?:pro|lite)(?=[_-]|\b)/gi,
			/\b(?:pro|lite)[_-]/gi,
			/(?<![A-Za-z])(?:pro|lite)(?=[A-Z])/g,
			/[a-z](?:Pro|Lite)(?![a-z])/g,
		];

		const bad = [];

		/*
		 * `own` excludes extended/vendor/, which is correct for a scan that would
		 * otherwise report every "pro" in third-party prose. But Composer's own
		 * generated metadata inside that directory names the package it was built
		 * for, and it ships in the zip -- so that one file is scanned explicitly.
		 * P26 rewrites it; without this line nothing would notice if P26 stopped
		 * matching.
		 */
		const scanned = [ ...own, 'extended/vendor/composer/installed.php' ];

		for ( const f of scanned ) {
			if ( ! /\.(php|css|js|json|txt|html|svg|pot)$/.test( f ) ) {
				continue;
			}
			if ( ! exists( root, f ) ) {
				continue;
			}

			read( root, f )
				.split( '\n' )
				.forEach( ( line, i ) => {
					// The overlay must be able to name the old plugins: the conflict
					// guard detects them by plugin file and the migrator reads their
					// option keys. Same opt-in marker A2 honours.
					if ( line.includes( 'compose:allow-legacy-name' ) ) {
						return;
					}

					let scan = line;
					for ( const k of KEEP ) {
						scan = scan.split( k ).join( '' );
					}

					const tokens = new Set();
					for ( const re of HITS ) {
						for ( const m of scan.match( re ) || [] ) {
							tokens.add( m );
						}
					}

					if ( tokens.size ) {
						bad.push(
							`${ f }:${ i + 1 }  [${ [ ...tokens ].join( ', ' ) }]  ${ line.trim().slice( 0, 120 ) }`
						);
					}
				} );
		}

		return bad;
	} );

	return out;
}
