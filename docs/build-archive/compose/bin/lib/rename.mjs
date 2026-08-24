/**
 * P4 — the namespace rename pass.
 *
 * This is a prefix rewrite over well-formed identifiers, not a line-anchored patch,
 * so it survives upstream refactors and stays cheap to re-apply on every recompose.
 * Correctness comes from the ORDER of the rules plus the audit in `residuals()`,
 * never from any single expression.
 *
 * Naming scheme (see docs/DECISIONS.md D-13):
 *   Lite half  ->  boldform_ / BoldForm_ / BOLDFORM_ / boldform-      ("core")
 *   Pro half   ->  boldform_ext_ / BoldForm_Ext_ / BOLDFORM_EXT_ / boldform-ext-
 *
 * A flat collapse of BOTH prefixes to `boldform` is NOT viable: it produces 4 class
 * redeclare fatals (Activator, Admin, Integrations, Loader), 4 constant collisions
 * (FILE, PATH, URL, VERSION -- PATH/URL being the one that sends every module
 * `require` to the wrong directory), and merges `boldform_lite()` with
 * `boldform_pro()`. Measured, not assumed. The distinct `EXT` prefix removes that
 * whole class of failure by construction.
 */

/**
 * Identifiers that must NOT follow the mechanical prefix rules.
 *
 * Applied before everything else, so the generic rules below never see them.
 * Each entry exists because the mechanical result would be wrong, not merely ugly.
 */
export const OVERRIDES = [
	// The dependency gate is meaningless once both halves ship as one plugin: the
	// "core" is by definition exactly the version composed in. Renaming these
	// mechanically would leave the word LITE inside the new names.
	[ 'BOLDFORM_PRO_MIN_LITE_VERSION', 'BOLDFORM_MIN_CORE_VERSION' ],
	[ 'boldform_pro_lite_is_active', 'boldform_core_is_active' ],
	[ 'boldform_pro_lite_is_compatible', 'boldform_core_is_compatible' ],
	[ 'boldform_pro_lite_plugin_file', 'boldform_core_plugin_file' ],
	[ 'boldform_pro_lite_has_locked_teasers', 'boldform_core_has_locked_teasers' ],

	/*
	 * P7 -- copy that names the old product tiers.
	 *
	 * BoldForm has no tiers, so every one of these reads wrong: it either sells the
	 * reader something they have already bought, or labels a feature they own as
	 * belonging to a plugin that does not exist. The mechanical rules cannot fix them
	 * -- "Pro" here is an English word in a sentence, not an identifier -- so each is
	 * reworded deliberately.
	 */

	// The extended settings screen. Its tabs are License, Features, Payments and Data,
	// so "Advanced" describes it; "Pro" described a product tier that is now the whole
	// product, and would sit in the menu directly under "Settings" meaning nothing.
	[ "'boldform-pro-settings'", "'boldform-advanced'" ],

	/*
	 * The SAME slug, where it appears inside a longer string rather than as a bare
	 * literal -- `admin_url( 'admin.php?page=boldform-pro-settings' )`.
	 *
	 * The quote-anchored rule above cannot match those, so without this they fell
	 * through to the generic `boldform-pro-` rule and became `boldform-ext-settings`
	 * while the page registered as `boldform-advanced`. The result was seven links to
	 * a page that does not exist -- "Sorry, you are not allowed to access this page."
	 * -- including the tab navigation on the settings screen itself and the redirect
	 * after saving it, so saving appeared to fail. Anchored on `page=` so the CSS
	 * class of the same name (settings.php's wrapper, paired with a querySelector in
	 * admin-pro.js) is left alone. Assertion A18 now proves the two agree.
	 */
	[ 'page=boldform-pro-settings', 'page=boldform-advanced' ],
	/*
	 * `bfpro-` asset handles.
	 *
	 * Four script/style handles carry this abbreviated tier prefix -- bfpro-leaflet,
	 * bfpro-advanced-fields, bfpro-color-picker, bfpro-color-picker-builder. They are
	 * entries in WordPress's GLOBAL script/style registry, so they are exactly the kind
	 * of identifier Envato's prefixing rule is about, and they still say "pro" in a
	 * product that has no tiers. Neither the mechanical rules nor A2 saw them: every
	 * rule keys on the full `boldform` stem and A2's residual regex does the same.
	 */
	[ 'bfpro-', 'boldform-ext-' ],


	// The generated hook suffix, cited in a doc comment; derived from the slug.
	[ 'boldform_page_boldform-pro-settings', 'boldform_page_boldform-advanced' ],
	[ "'BoldForm Pro Settings'", "'BoldForm Advanced Settings'" ],
	[ "'Pro Settings'", "'Advanced'" ],
	[ "__( 'Pro', 'boldform-pro' )", "__( 'Advanced', 'boldform' )" ],
	[ "'Pro %s'", "'Version %s'" ],

	/*
	 * Entitlement copy. These renames were written while the build still carried a
	 * licence; D-17 removed it, and the replacements went stale without failing
	 * anything -- the rename pass had faithfully translated a licence prompt into a
	 * licence prompt for a product with no licence system, no key field and no
	 * activation screen. Anything that names a licence, a key or an activation step
	 * is now false on its face, so the copy states the only thing that is true.
	 */
	[
		"'BoldForm Pro is installed but not activated. Activate your license to unlock Pro features, automatic updates and support.'",
		"'BoldForm is installed and every feature is available. There is nothing to activate.'",
	],

	/*
	 * Deactivation warnings, from the same pre-D-17 era. There is no key to clear,
	 * no seat to release and no activation limit to count against, so both messages
	 * are reduced to the one fact that survives: deactivating the plugin does not
	 * touch your data.
	 */
	[
		"Your forms, entries and settings are kept, but Pro features switch off here until you activate again.",
		"Your forms, entries and settings are kept.",
	],
	[
		"Pro features switch off here and the key is cleared, but this site will still count against your activation limit until you deactivate it from your Themewant account.",
		"Your forms, entries and settings are kept.",
	],

	// A badge on the analytics screen marking the section as add-on-only.
	[ "esc_html_e( 'Pro', 'boldform-pro' )", "esc_html_e( 'Analytics', 'boldform' )" ],
	[ "'Pro active'", "'All features included'" ],
	[ "'Pro Fields'", "'Advanced Fields'" ],

	// The auto-populate helper listed the extra sources as add-on-only. They ship here.
	[
		"'Pre-fill from URL parameter (?key=value) or logged-in user data (email, first_name, last_name, display_name). Pro: also meta_*, post_meta_*, query_*.'",
		"'Pre-fill from a URL parameter (?key=value), from logged-in user data (email, first_name, last_name, display_name), or from meta_*, post_meta_* and query_*.'",
	],
	[
		"'This form collects payment, but %s is missing its API keys. Add them under BoldForm → Pro Settings → Payment Settings.'",
		"'This form collects payment, but %s is missing its API keys. Add them under BoldForm → Advanced → Payments.'",
	],

	// Upsell copy. These render only behind switches this build forces off, but a
	// string that cannot appear on screen still appears in the translation catalogue,
	// and a filter that changes later must not be able to resurrect a sales pitch
	// aimed at someone who already bought the product.
	[ "'Upgrade to Pro'", "'Upgrade'" ],
	[ "'Available in BoldForm Pro'", "'Included'" ],
	[ "'BoldForm Pro is here — get 70% off!'", "'Every premium feature is included.'" ],
	[ "'Lite (Free)'", "'Free'" ],
	[ "esc_html_e( 'Pro', 'boldform-lite' )", "esc_html_e( 'Included', 'boldform' )" ],

	// Support links point at the free plugin's wordpress.org forum. The standalone
	// is not hosted there; a blind rename would produce a 404 to a plugin that does
	// not exist. Replaced with the product's own support desk.
	[
		'https://wordpress.org/support/plugin/boldform-lite/reviews/#new-post',
		'https://wpboldform.com/feedback/',
	],
	[ 'https://wordpress.org/support/plugin/boldform-lite/', 'https://wpboldform.com/support/' ],

	/*
	 * P8 -- the last three tokens the WORD_RULES below must not be allowed to see.
	 *
	 * Each is a name that legitimately contains "pro" or "lite" and would be
	 * corrupted by a mechanical word rewrite, so it is consumed here first.
	 */

	// A Google model identifier, quoted inside a comment that explains why the code
	// does NOT pin it. `-pro` is a segment of the API name, so the hyphen rule would
	// invent "gemini-3-ext" -- a model that has never existed -- inside an
	// explanation of model naming.
	[ 'a pinned version (gemini-3-pro)', 'a pinned model ID' ],

	// Sample data in the bundled pricing-form template: the tiers of the customer's
	// imaginary product, not of this one. Harmless in the abstract, but it renders
	// as a radio label in the builder canvas, so a screenshot of BoldForm shows the
	// word "Pro" sitting in a form.
	[ "'Pro Plan'", "'Premium Plan'" ],

	// The one camelCase name with a capital P and no separator before it, so every
	// rule below walks past it: `\bPro\b` cannot fire after the "s" of "has", and
	// a rule loose enough to catch it would also rewrite "Provider" and "Progress".
	[ 'hasPro', 'hasExtended' ],
];

/**
 * The mechanical rules, longest and most specific first.
 *
 * Order is load-bearing: `boldform-lite-` must be consumed before `boldform-lite`,
 * or a CSS class would be half-rewritten into the text domain's shape.
 */
export const RULES = [
	// --- CSS classes, asset handles, admin page slugs ---
	[ 'boldform-lite-', 'boldform-' ],
	[ 'boldform-pro-', 'boldform-ext-' ],

	// --- functions, hooks, option keys ---
	[ 'boldform_lite_', 'boldform_' ],
	[ 'boldform_pro_', 'boldform_ext_' ],

	// --- constants ---
	[ 'BOLDFORM_LITE_', 'BOLDFORM_' ],
	[ 'BOLDFORM_PRO_', 'BOLDFORM_EXT_' ],

	// --- namespaces ---
	// Separated by a backslash, not an underscore, so none of the class rules below
	// reach them. Missed on the first build: `namespace BoldForm\\Pro\\Licenses;`
	// shipped intact until assertion A2 was taught that a backslash also separates.
	[ 'BoldForm\\Pro\\', 'BoldForm\\Ext\\' ],
	[ 'BoldForm\\Lite\\', 'BoldForm\\' ],

	// --- classes ---
	[ 'BoldForm_Lite_', 'BoldForm_' ],
	[ 'BoldForm_Pro_', 'BoldForm_Ext_' ],

	// The two singletons carry no trailing underscore, so the rules above miss them.
	// They must follow those rules, not precede them, or BoldForm_Lite_Admin would be
	// rewritten to BoldForm_Admin one step too early and lose the underscore boundary.
	[ 'BoldForm_Lite', 'BoldForm' ],
	[ 'BoldForm_Pro', 'BoldForm_Ext' ],

	// --- @package tags ---
	[ 'BoldFormLite', 'BoldForm' ],
	[ 'BoldFormPro', 'BoldFormExt' ],

	// --- camelCase JS globals (wp_localize_script object names) ---
	//
	// The only identifiers in either source with no separator at all, which is
	// exactly why every rule above walks past them: `boldform_pro_` wants an
	// underscore, `boldform-pro-` a hyphen, `BoldForm_Pro_` a capital B. Sixteen
	// object names shipped through intact, and two of them are printed into
	// FRONT-END page source on any page carrying a form --
	// `var boldformLiteFrontend = {...}`, `var boldformProMultiPage = {...}` --
	// so the two source plugins were named to anyone who opened View Source.
	//
	// residuals() could not report them either; see the note there.
	[ 'boldformLite', 'boldform' ],
	[ 'boldformPro', 'boldformExt' ],

	// --- text domains and plugin slugs (bare, no trailing separator) ---
	[ 'boldform-lite', 'boldform' ],
	[ 'boldform-pro', 'boldform' ],

	// --- the two singleton accessors ---
	[ 'boldform_lite', 'boldform' ],
	[ 'boldform_pro', 'boldform_ext' ],

	// --- display strings ---
	[ 'BoldForm Lite', 'BoldForm' ],
	[ 'BoldForm Pro', 'BoldForm' ],
	[ 'BoldForm – Drag &amp; Drop Form Builder', 'BoldForm' ],
];

/**
 * The word pass -- everything the prefix rules above cannot reach.
 *
 * The rules above all key on the `boldform` stem, which is why 1,094 places still
 * said "pro" or "lite" after a clean compose: an internal variable (`$pro`), a
 * property (`$this->lite`), an array key (`'group' => 'pro'`), a CSS class
 * (`boldform-up-col-pro`), an asset filename (`admin-pro.css`) and 729 lines of
 * comment prose carry the tier name with no `boldform` in sight. For a product with
 * one tier every one of them is wrong, and two categories are visible to anyone who
 * opens the browser's element inspector.
 *
 * These are regular expressions rather than literals because the boundary IS the
 * rule: "pro" must be rewritten in `pro_types` and left alone in `properties`. They
 * run LAST, after the prefix rules have consumed `boldform_pro_`, so what reaches
 * them is only the residue those rules do not own.
 *
 * Ordering is longest-boundary-first, exactly as above: the separator-joined forms
 * are consumed before the bare-word forms, or `-pro\b` would fire inside a token
 * that `\bpro-` should have claimed whole.
 *
 * Three names survive this pass untouched because no rule can match them:
 * MailerLite and LiteSpeed both fail `\bLite\b` (a word character sits on the side
 * the boundary needs), and LiteLLM likewise. That is checked, not assumed --
 * assertion A20 strips all three by name before it scans, so a future rule that
 * did start matching them would fail the build rather than silently ship
 * "MailerCore".
 */
export const WORD_RULES = [
	// --- separator-joined segments -----------------------------------------
	// `admin-pro.css` -> `admin-ext.css` (a real filename: placedPath() runs this
	// same pass over the path, so the file moves and every reference moves with it),
	// `boldform-email-pro-slot`, `bfs-stab-nav-pro-slots`, `boldform-reports-row--pro`.
	[ /\bpro-/g, 'ext-' ],
	[ /-pro\b/g, '-ext' ],
	[ /\blite-/g, 'core-' ],
	[ /-lite\b/g, '-core' ],

	// Prose compounds: "Pro-only", "Lite-declared", "Free-vs-Pro".
	[ /\bPro-/g, 'Extended-' ],
	[ /-Pro\b/g, '-Extended' ],
	[ /\bLite-/g, 'Core-' ],
	[ /-Lite\b/g, '-Core' ],

	// --- underscore-joined identifiers --------------------------------------
	// `gates_pro_content`, `form_has_pro_content`, `maybe_render_pro_notice`,
	// `lite_admin`, `get_lite`, `lite_supports_routing`, `boldform_has_pro`.
	[ /_pro_/g, '_ext_' ],
	[ /_pro\b/g, '_ext' ],
	[ /\bpro_/g, 'ext_' ],
	[ /_lite_/g, '_core_' ],
	[ /_lite\b/g, '_core' ],
	[ /\blite_/g, 'core_' ],

	// --- SCREAMING_CASE constants -------------------------------------------
	// `NOTICE_PRO_SALE`, `PRO_TYPES`. The BOLDFORM_PRO_ prefix rule above already
	// owns the namespaced constants, so what is left is class constants with no
	// prefix at all. The boundaries matter as much here as in the lowercase rules:
	// `_` is a word character, so `_PRO\b` cannot fire inside `DEFAULT_PROPERTIES`
	// and `_LITE\b` cannot fire inside `BF_LITERAL_DEFAULT` -- both of which are in
	// this tree, and both of which a looser rule would have quietly mangled.
	[ /_PRO_/g, '_EXT_' ],
	[ /_PRO\b/g, '_EXT' ],
	[ /\bPRO_/g, 'EXT_' ],
	[ /_LITE_/g, '_CORE_' ],
	[ /_LITE\b/g, '_CORE' ],
	[ /\bLITE_/g, 'CORE_' ],
	[ /\bPRO\b/g, 'EXTENDED' ],
	[ /\bLITE\b/g, 'CORE' ],

	// --- camelCase starts ---------------------------------------------------
	// `proTemplates`, `proModules`, `proFileSize`, `proIntegrationServices`. The
	// lookahead is what keeps "prototype" and "profile" out of it.
	[ /\bpro(?=[A-Z])/g, 'ext' ],

	// --- PHP variables and properties ---------------------------------------
	// Every feature module holds its parent as `private $pro;` -- 124 of them. The
	// class it points at is now BoldForm_Ext, so the property name was the last
	// thing still calling it Pro.
	[ /\$pro\b/g, '$ext' ],
	[ /\$lite\b/g, '$core' ],
	[ /->pro\b/g, '->ext' ],
	[ /->lite\b/g, '->core' ],

	// --- quoted array keys and group slugs -----------------------------------
	// `'group' => 'pro'` on every extended field type, `'pro' => true` on every
	// static integration definition, and the `$row['lite']` column of the
	// comparison table. Both halves of each pair are rewritten by the same rule, so
	// the producer and the consumer cannot drift apart.
	[ /'pro'/g, "'extended'" ],
	[ /'lite'/g, "'base'" ],

	// --- bare words, last ----------------------------------------------------
	// 729 lines of comment prose, plus the handful of bare identifiers the rules
	// above leave behind. "Core" and "Extended" are the names D-13 already gives the
	// two halves, so the comments end up describing the tree they actually sit in.
	[ /\bPro\b/g, 'Extended' ],
	[ /\bLite\b/g, 'Core' ],
	[ /\bpro\b/g, 'extended' ],
	[ /\blite\b/g, 'core' ],
];

const escape = ( s ) => s.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );

const COMPILED = [ ...OVERRIDES, ...RULES ].map( ( [ find, replace ] ) => ( {
	find,
	replace,
	re: new RegExp( escape( find ), 'g' ),
} ) );

// The word pass is already expressed as regular expressions, so it skips the
// escaping step above. It is kept as a separate list, applied strictly after
// COMPILED, because its correctness depends on the prefix rules having run first.
const COMPILED_WORDS = WORD_RULES.map( ( [ re, replace ] ) => ( {
	find: re.source,
	replace,
	re,
} ) );

/**
 * Rewrite one file's contents. Returns the new text and a per-rule hit count.
 *
 * @param {string} text Source contents.
 * @return {{ text: string, hits: Object<string, number> }}
 */
export function rename( text ) {
	const hits = {};
	let out = text;

	for ( const rule of [ ...COMPILED, ...COMPILED_WORDS ] ) {
		let n = 0;
		out = out.replace( rule.re, () => {
			n++;
			return rule.replace;
		} );
		if ( n ) {
			hits[ rule.find ] = ( hits[ rule.find ] || 0 ) + n;
		}
	}

	return { text: out, hits };
}

/**
 * Find anything that still carries the old namespace after a rename pass.
 *
 * Backs assertion A2. Reports the matched token and its line so a survivor is
 * actionable rather than just a count.
 *
 * @param {string} text Renamed contents.
 * @return {Array<{ line: number, token: string, context: string }>}
 */
export function residuals( text ) {
	const found = [];
	const lines = text.split( '\n' );

	lines.forEach( ( line, i ) => {
		// The overlay has to be able to name the old plugins: the conflict guard
		// detects them by plugin file, and the migrator reads their option keys. A
		// line marked with this token is asserting that on purpose.
		if ( line.includes( 'compose:allow-legacy-name' ) ) {
			return;
		}

		// `boldform`-stemmed names AND the abbreviated `bfpro`/`bflite` forms. The
		// abbreviation is what let four asset handles ship with a tier name in them.
		const m = line.match( /(?:boldform[-_ \\]?(?:lite|pro)|bf(?:pro|lite))\b/gi ) || [];

		// camelCase JS globals -- `boldformLiteFrontend`, `boldformProMultiPage`.
		// Deliberately a SECOND, case-sensitive expression rather than a tweak to the
		// one above: that one's \b can never fire between "Pro" and the capital that
		// follows it, and relaxing it to a lookahead would be useless under /i, where
		// the very capital being looked for satisfies [a-z].
		const camel = line.match( /boldform(?:Lite|Pro)(?![a-z])/g ) || [];

		const hits = [ ...m, ...camel ];
		if ( hits.length ) {
			found.push( {
				line: i + 1,
				token: [ ...new Set( hits ) ].join( ', ' ),
				context: line.trim().slice( 0, 160 ),
			} );
		}
	} );

	return found;
}
