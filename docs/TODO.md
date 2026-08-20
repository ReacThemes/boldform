# TODO

The single live checklist. `ROADMAP.md` explains the phases; this is what is actually
done. Update it as work lands.

`[x]` done and verified · `[ ]` not done · 🔴 **critical — blocks release**
· 👤 **needs you** · 💬 **needs a decision first**

Anything not *verified* is `[ ]`, even where the code is already composed in. Code that
exists but has never been run is not done — it is untested code, and on this project
that distinction is the whole point.

**Last updated:** 2026-08-19 (Envato standards audit)

---

## Score

| | Done | Remaining |
|---|---|---|
| Build pipeline | 16 | 1 |
| Composed plugin verified | 25 | 0 |
| Licence & entitlement | 7 | 1 |
| De-brand | 5 | 0 |
| QA & compliance | 8 | 3 |
| Docs & launch | 3 | 5 |

**No critical item remains open.** Everything still on the list is either a launch
task needing your input, or breadth (multisite, a full QA-matrix pass) rather than an
unknown.

> This section said the same thing before the runtime-parity pass, and it was wrong:
> two release-blocking bugs were still live, both invisible to every static check.
> The lesson is recorded as the harness above, not as a caveat here — "the assertions
> pass" is evidence about the tree, not about the product.

---

## ✅ Build pipeline

- [x] `sources.json` pins both sources by ref **and** resolved SHA
- [x] Fetch via `git archive` — a dirty checkout cannot leak into a release
- [x] `package.json` read from the commit (both sources `export-ignore` it)
- [x] `vendor/` copied from the checkout, declared and warned about
- [x] Select by each source's own `files` array
- [x] Place: core → root, extended → `extended/`, overlay last
- [x] Filename rename (174 files) alongside the content rename
- [x] **59 counted patches** — a count mismatch fails the build
- [x] Namespace rename: 27 overrides, 21 rules, ~5,900 sites
- [x] Build manifest recording both source SHAs
- [x] POT regeneration — 1,735 strings
- [x] **17 assertions** — A1–A4, A6–A10, A12–A19 (the numbering skips A5 and A11).
      A12 runs in the packaging step, the other 16 in the assert pass
- [x] Packaging → `build/boldform.zip`, 5.3 MB, single top-level directory
- [x] `verify.mjs` — proven to catch a planted hand-edit
- [x] **`npm run parity`** — captures what is actually REGISTERED in a live request
      under the composed plugin and under the two source plugins, and fails unless
      every difference is a deliberate one. Text checks compare a tree; this compares
      behaviour, and it is what caught the two bugs below
- [x] Tooling excluded from the shipped zip (`.compose/`, `docs/`, `build/`)
- [ ] Land the eight P1 `if ( ! defined() )` guards, and **P10**, **upstream** in the
      two sources. They are inert there, and every patch moved upstream is one fewer
      thing that can silently stop matching after a release

---

## ✅ The composed plugin — verified

### Boot and structure

- [x] Activates with no fatal; exactly one row on the Plugins screen
- [x] All **7** tables created
- [x] `boldform_loaded` fires exactly once
- [x] **21** feature modules register
- [x] `BOLDFORM_EXT_PATH` distinct from `BOLDFORM_PATH` and resolving
- [x] Activation bound to the real plugin file (the no-tables trap)
- [x] 54 / 54 registered assets resolve on disk
- [x] Conflict guard: both plugins active → HTTP 200, no redeclare fatal

### Clean install — from the shipped zip, on zero prior state

- [x] Tables dropped, options wiped, dev tree parked, **zip installed as a real plugin**
- [x] All 7 tables created from nothing
- [x] Unlicensed and **ungated** on a genuinely fresh install
- [x] Zip contains no tooling and no docs directory

### Admin

- [x] **Every admin screen and every settings tab returns 200** — 8 screens plus the
      Advanced screen's 4 tabs, and every `page=` link found in the rendered HTML
      followed and confirmed to resolve
- [x] **All 8 admin screens render** — HTTP 200, no fatals, no notices, no legacy
      namespace, no tier names
- [x] Same again on a **fresh install** (empty states)
- [x] `WP_DEBUG` + `WP_DEBUG_DISPLAY` on: **zero visible notices** anywhere

### Front end and data

- [x] Forms created by the two-plugin install render unchanged
- [x] Premium templates (payments, multi-step) render with their chrome
- [x] Submission stores an entry with the correct payload
- [x] Clean on a block theme **and** a classic theme

### Features exercised end to end

- [x] **CSV export** — correct headers and rows
- [x] **PDF export** — valid PDF 1.7, 2 pages (proves Dompdf and `extended/vendor/`)
- [x] **Excel export** — valid XLSX, 4 rows (proves OpenSpout)
- [x] **Stripe charge path** — correct URL, bearer auth, form encoding with literal
      booleans, server-side amount, traceable metadata, redirect methods refused,
      response parsed. Verified against an intercepted HTTP layer
- [x] PayPal gateway registers and resolves

---

## ✅ Licensing — removed entirely (D-17)

BoldForm has no licence key, no activation step, no entitlement and no updater. The
buyer has already paid before the plugin is installed.

- [x] EDD Software Licensing updater removed from the build (608 lines)
- [x] Licence state machine removed (636 lines)
- [x] Envato purchase-code adapter removed (166 lines)
- [x] Licence settings tab, its CSS/JS and its 2 AJAX endpoints removed
- [x] The licence admin notice removed — no nag on any screen
- [x] Store constants removed; **zero licence words on any rendered admin screen**
- [x] Assertion **A16** rewritten to assert the layer's *absence* — files, symbols and
      EDD API calls alike. Proven to fail by re-including the updater
- [x] Verified: no outbound licensing traffic; the only `themewant.com` references left
      are the Author URI, a User-Agent string and a support link
- [x] Runtime parity re-run: removing all of it changed **nothing** about features —
      still 18/18 premium fields, 21/21 modules, 28 templates

**No longer needed, and deliberately dropped:** the EDD store item id, and the
vendor-hosted Envato verification endpoint. Both were blockers; neither exists now.

Updates reach Envato buyers through the Envato Market plugin or a re-download from
their CodeCanyon downloads page.

## ✅ De-brand

- [x] 21 user-facing strings naming a product tier, reworded
- [x] Two licence-deactivation warnings corrected — they claimed features switch off
- [x] Extended settings page renamed "Pro" → "Advanced"
- [x] Assertion A10 prevents regression
- [x] **Verified on rendered output**: no tier names on any admin screen; all external
      links legitimate (docs, support, Stripe/PayPal/Akismet dashboards); no store or
      upsell links

---

## ✅ QA & compliance

- [x] Plugin Check — **0 errors in build-authored files** (29 inherited from the
      sources, ~20 of them in the third-party EDD updater)
- [x] **PHP 7.4 → 8.3 clean** — PHPCompatibility over all 89 first-party files, zero
      issues. Vendor's two "cpdf extension" errors are false positives (the sniff
      matches Dompdf's own class name; PDF export demonstrably works)
- [x] **AJAX audit** — all 26 endpoints. Ten look unguarded to a naive sweep; all ten
      are correct, and the reason each is correct is recorded in `ENVATO.md` §4
- [x] The unescaped-return class that caused previous rejections — one shortcode,
      output passes the renderer's `wp_kses` allow-list
- [x] No hard-coded API keys; AI providers are bring-your-own
- [x] `ENVATO.md` §4 technical criteria walked, with evidence per row
- [x] `THIRD-PARTY.md` reconciled against the shipped tree — 6 Composer packages, 3
      LGPL, all with licence files; `sortable.js` confirmed **first-party**
- [x] Outbound request list documented
- [ ] Multisite
- [ ] `QA-MATRIX.md` run in full (its highest-value rows are already covered above)
- [ ] Re-run the compliance walkthrough against the **final** zip at submission time,
      on the WordPress release current then

---

## Docs & launch

- [x] **Bundled documentation** — `documentation/index.html`, self-contained, needs no
      connection. Covers install, licensing, migration, every feature, developer hooks
      and troubleshooting
- [x] `readme.txt` with changelog
- [x] Migration guidance including the CSS class-name break
- [ ] Envato item description and preview images
- [ ] 👤 💬 Price points per channel
- [ ] First release, per `BUILD.md` §8

---

## 👤 Two things only you can do

- [ ] **Push the two source tags.** The build pins by SHA and works without them; the
      tags make a release reproducible from a version number alone

  ```bash
  cd ".../boldform-lite" && git tag -a v1.1.8 -m "BoldForm Lite 1.1.8" b03b408 && git push origin v1.1.8
  cd ".../boldform-pro"  && git tag -a v1.1.5 -m "BoldForm Pro 1.1.5"  3a50725 && git push origin v1.1.5
  ```

- [ ] **Commit `composer.lock` in the Pro repo.** `vendor/` is gitignored and the lock
      is not committed, so the build cannot reproduce it from the pinned commit — it
      copies from the checkout instead. Committing the lock would make the whole build
      reproducible from git alone

---

## Envato standards audit — outstanding

Measured against CodeCanyon's technical requirements. Everything code-side is fixed;
these three are judgement calls I deliberately did **not** make on your behalf.

- [ ] 💬 **`'use strict'` missing from 4 JS files** — `builder.js` (488 KB),
      `frontend.js`, `block-form.js`, `sortable.js`. All four are properly scoped
      (jQuery ready wrapper or IIFE) so nothing leaks to the global object, which is
      the risk strict mode actually guards. I did **not** add it: strict mode turns
      silent failures into thrown errors, and I cannot execute browser JS to verify
      488 KB of builder code still runs. Do it with a browser open.
- [ ] 💬 **The admin class loads on the front end.** `load_dependencies()` requires
      `admin/class-boldform-admin.php` unconditionally rather than behind
      `is_admin()`. Not a security issue — it only registers admin hooks — but it is
      a deviation from the guideline, and it is inherited from the free plugin's
      architecture, so fixing it is a real refactor rather than a patch.
- [ ] 👤 **The public documentation still describes the two-plugin product.**
      `documentation.themewant.com` is live and ungated (the requirement is met) but
      it says "BoldForm Lite" and gates features under a "Pro Features" heading. That
      is the URL a reviewer opens. The **bundled** `documentation/index.html` is
      already correct for the single product; the online one needs reconciling.

---

## Bugs found and fixed while verifying

Each was found by running the thing, not by reading it. Six of the seven are now
guarded by an assertion.

| # | Bug | Guard |
|---|---|---|
| 1 | Unlicensed installs got an **empty builder palette** — the licence gate is read once at boot | A16 |
| 2 | **Fatal on every wp-admin page** — a patch removed a function another file still called | A17 |
| 3 | **Redeclare fatal** — a flat namespace collapse collides on 4 classes and 4 constants | A14, D-13 |
| 4 | **Every form rendered twice** — renaming a deprecated alias would merge two nested filters | D-15 |
| 5 | **A downgrade offered to every customer** — the updater fell back to the old add-on's store item | P9 |
| 6 | **`_load_textdomain_just_in_time` on every fresh install** — 21 translated labels built at boot to read their keys | P10 |
| 7 | **`namespace BoldForm\Pro\Licenses` shipped** — a backslash separates the parts, so neither the rename rules nor A2 saw it | A2 widened |
| 8 | **The whole premium palette withheld from every unactivated buyer** — six licence gates sat inside filter *callbacks*, where A16's check on a named method could not see them. Unlicensed: 16 field types gone from the builder, no "Advanced Fields" group, no premium templates, no Max file size control, every premium integration marked locked, all 21 module toggles disabled | P12 ×8, A16 widened |
| 10 | **A bundled library that was never composed in** — the add-on's `.gitignore` has a bare `vendor/`, which matches at ANY depth, so Leaflet was untracked and absent from the pinned commit while the code kept enqueueing it. Turning the map on served a visitor two 404s | `worktreeDirs`, **A19** |
| 11 | **Four asset handles still carried a tier name** — `bfpro-leaflet`, `bfpro-advanced-fields`, `bfpro-color-picker`, `bfpro-color-picker-builder`. These are entries in WordPress's global registry. A2 never saw them: every rule keys on the full `boldform` stem, and the abbreviation does not match | rename override, A2 widened |
| 12 | **A dead Upgrade page emitting a PHP 8.1 deprecation** — registered under an empty parent slug, hidden from the menu but reachable, where WordPress cannot resolve a title | **A18** |
| 13 | **Upsell copy shipping to every browser** — 13 builder labels and 7 dialogs offering an upgrade to features this product includes | P14 ×6 |
| 9 | **Seven admin links to a page that does not exist** — the de-brand renames the settings slug to `boldform-advanced`, but that override is quote-anchored, so the same slug *inside* `admin_url( 'admin.php?page=…' )` fell through to the generic prefix rule and became `boldform-ext-settings`. The page registered under one name and its own tab bar and post-save redirect pointed at the other, giving "Sorry, you are not allowed to access this page." | rename override, **A18** |

---

## Decisions — all settled

Full reasoning in `DECISIONS.md`. Four were made during implementation, because
building revealed the earlier plan was wrong:

- **D-13** Two prefixes, `boldform_` and `boldform_ext_` — a flat collapse hits 4 class
  and 4 constant collisions
- **D-14** CSS classes renamed outright (supersedes the dual-emit plan D-12)
- **D-15** The deprecated `boldform_lite_form_output` alias is deleted, not renamed
- **D-16** The dependency gate is removed entirely, not left "inert and harmless"
