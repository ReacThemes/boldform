# Codebase Facts — verified evidence base

**Audited 2026-08-19** against `boldform-lite` @ `b03b408` (v1.1.8, branch `development`)
and `boldform-pro` @ `3a50725` (v1.1.5, branch `development`).

Every claim below was checked against source. This file exists so future sessions do
not re-derive the same measurements. **If you change one of these things, update this
file in the same commit** — a stale facts file is worse than none.

---

## 1. The load-order finding (the one that shapes the whole project)

Pro does not require the Pro *plugin folder*. It requires Lite's **runtime**, and it
attaches to it through a single action:

| Fact | Evidence |
|---|---|
| Lite fires `boldform_loaded` with itself as the arg | `boldform-lite/includes/class-boldform-lite.php:308` — `do_action( 'boldform_loaded', $this )` |
| Lite boots on `plugins_loaded` priority 10, and fires `boldform_loaded` from inside that call | `boldform-lite/includes/class-boldform-lite.php` |
| Pro's entire boot is one `add_action( 'boldform_loaded', … )` at file scope | `boldform-extended/extended.php`, final block |
| File-scope `add_action` runs at plugin-file include time, i.e. **before** `plugins_loaded` fires | WordPress core behaviour |

**Consequence:** a single main file that includes Lite's bootstrap and then Pro's
bootstrap produces a working composed plugin. Pro registers its listener during the
include, Lite fires the action later on `plugins_loaded`, Pro boots. No refactor of
the hook seam is required — the seam works in-process.

**This is the load-bearing assumption of the whole plan.** Phase 1 of the roadmap
exists solely to prove it empirically before anything is built on top of it.

---

## 2. Coupling direction

| Direction | Count | Notes |
|---|---|---|
| Lite → Pro | **0 references** | No `is_pro_active()`, no `BOLDFORM_PRO_*`, no folder checks. Lite is already standalone-shaped. |
| Pro → Lite hooks | **61** statically matched (**63** per `HOOKS.md`, which also resolves 3 dynamic hook patterns a grep cannot) | See the counting note below |
| Pro → `boldform_lite()` | 38 call sites | The Lite singleton accessor |
| Pro → Lite classes | 9 refs | `BoldForm_Lite_Admin` ×8, `BoldForm_Lite_Shortcode` ×3, plus `Integrations`, `Form_Handler`, `Email_Handler`, `Ajax_Save` |
| Pro → Lite constants | 9 refs | `BOLDFORM_LITE_VERSION` ×6, `BOLDFORM_LITE_URL` ×2 |

**Counting note — do not quote the raw grep.** Pro contains **114** `add_action`/`add_filter`
calls on names beginning `boldform`, but only **61** of those names are hooks Lite
statically fires. The remainder are hooks **Pro fires and consumes itself** — Pro uses the
plain `boldform_` prefix for its own hooks, not `boldform_pro_`, so a prefix grep cannot
tell the two apart. An earlier draft of this file reported 94; that figure was wrong.

The authoritative contract is `boldform-lite/HOOKS.md` — generated 2026-08-06, reconciled
2026-08-12 at the **Lite 1.1.7 / Pro 1.1.4** lock. Both sides have since released
(1.1.8 / 1.1.5), so it is **one release stale on each side**; Lite now fires 93 distinct
hooks against the 85 it documents. Regenerate it before relying on the counts.

**Priority ladder on `boldform_form_output`** (verified at runtime, recorded in `HOOKS.md`):
`4` licence gate · `5` scheduling / form-locking / entry-limit gates · `6` conversational
stand-down · `10` multi-page wrapper · `20` payments / save-resume / draft-autosave
injection · `30` conversational wrap. **Anything injecting markup into the form must run
at ≤ 20.** Composition does not change this ladder — but it is the most order-sensitive
code in the product, so it is an explicit QA case.

---

## 3. Size

| | Lite | Pro |
|---|---|---|
| PHP files (excl. vendor/build/node_modules/tests) | 32 (35 incl. Appsero SDK) | 50 |
| PHP LOC (excl. vendor, appsero) | ~25,550 | ~29,834 |
| JS + CSS LOC | ~31,569 | — (not separately measured) |
| `vendor/` on disk | 276 KB (Appsero only) | 12 MB |
| Shipped zip | 583 KB | 4.8 MB |
| Feature modules | — | 28 (`boldform-pro/modules/`) |

Composed standalone will be roughly **5.4 MB** zipped, dominated by Pro's `vendor/`.

---

## 4. Data surface — why migration is nearly free

Pro already writes alongside Lite in the same schema namespace. Nothing needs merging.

**Tables** (all `{$wpdb->prefix}` + name):

| Owner | Tables |
|---|---|
| Lite | `boldform_forms`, `boldform_entries` — `boldform-lite/includes/class-boldform-lite-activator.php:86-87` |
| Pro | `boldform_payment_transactions`, `boldform_form_views`, `boldform_saved_progress`, `boldform_entry_edit_log`, `boldform_entry_notes` — `class-boldform-pro-activator.php:41,60,76,93,107` |

**Options:**

| Key | Owner | Notes |
|---|---|---|
| `boldform_lite_settings` | Lite | Single settings array. **Not autoloaded** — holds SMTP password + captcha secrets |
| `boldform_lite_db_version` | Lite | Schema gate |
| `boldform_lite_autoload_migrated` | Lite | One-shot migration flag |
| `boldform_pro_modules` | Pro | Module on/off map (autoloaded) |
| `boldform_pro_db_version` | Pro | Schema gate |
| `boldform_pro_akismet_key` | Pro | |
| `boldform_pro_uninstall_data` | Pro | Uninstall opt-in |
| `boldform_paypal_pending_*` | Pro | Transient-style payment state |

**Five Pro tables, not six.** The save-resume module also runs a `CREATE TABLE`
(`modules/save-resume/class-boldform-pro-save-resume.php:207`), but `table()` at :184
returns the same `boldform_saved_progress` the activator creates — it is a lazy
self-install for installs that predate the activator entry, not a sixth table.
**Total across the composed plugin: 7 tables** (2 Lite + 5 Pro).

**Naming accident worth knowing:** every table is already `boldform_*` with **no
lite/pro infix**, so the D-11 rename touches **no table at all**. Option keys are the
opposite — 18 carry the infix and need a migration map (`MIGRATION.md` §7).

**Namespace rename scope (D-11), measured 2026-08-19:**

| Identifier class | Lite | Pro |
|---|---|---|
| Text-domain arguments | 1,670 | 677 |
| PHP classes `BoldForm_Lite_` / `BoldForm_Pro_` | 122 | 324 |
| Constants `BOLDFORM_LITE_` / `BOLDFORM_PRO_` | 119 | 238 |
| Functions + option keys `boldform_lite_` / `boldform_pro_` | 171 | 90 |
| CSS classes + asset handles `boldform-lite-` / `boldform-pro-` | 1,041 | 399 |
| **Total** | **3,123** | **1,728** |

No class-name collisions: there is no existing `BoldForm_*` class outside the
`BoldForm_Lite_*` / `BoldForm_Pro_*` namespaces.

**No key collisions between the two.** Keeping every key and table name byte-identical
in the standalone makes the Lite→standalone and Pro→standalone upgrade a no-op.
See `MIGRATION.md`.

---

## 5. Public surface (must stay identical — buyer content depends on it)

| Surface | Value | Evidence |
|---|---|---|
| Shortcode | `[boldform id=N]` — one attribute, `id`. **Already un-prefixed; unaffected by D-11** | `class-boldform-lite-shortcode.php:236`, atts at :246-252 |
| Block | `boldform/form` | `boldform-lite/blocks/form/block.json` |
| Elementor widget | `BoldForm_Lite_Elementor_Widget` | `boldform-lite/includes/` |
| Form layout JSON | `rows → columns → fields` | Builder writes, renderer reads |

Renaming any of these breaks every page a customer has already built. They are frozen.

---

## 6. Activation / identity hooks — the composition gotcha

Both plugins bind their lifecycle to their **own** `__FILE__` via a constant:

```
boldform-lite/boldform-lite.php:25   define( 'BOLDFORM_LITE_FILE', __FILE__ );
boldform-lite/boldform-lite.php:46   register_activation_hook( BOLDFORM_LITE_FILE, … );
boldform-lite/boldform-lite.php:58   register_deactivation_hook( BOLDFORM_LITE_FILE, … );
boldform-extended/extended.php:39     define( 'BOLDFORM_PRO_FILE', __FILE__ );
boldform-extended/extended.php:67     register_activation_hook( BOLDFORM_PRO_FILE, … );
```

`plugin_basename( BOLDFORM_LITE_FILE )` is also used for the plugin-row action links
(`includes/class-boldform-lite.php:228`) and the network-active check
(`includes/class-boldform-lite-activator.php:60`).

In a composed plugin WordPress only knows about `boldform/boldform.php`. If these
constants still point at the sub-files, **activation never runs and no tables are
created**.

There is a partial safety net, and it is important to know its limit:
`boldform_lite_maybe_create_tables()` (`boldform-lite.php:107`, hooked to
`plugins_loaded` at :123) will build the schema when the db-version option is absent —
but its **first statement returns early on any non-multisite install**. It rescues a
multisite subsite that was never initialised. It will **not** rescue a broken activation
hook on a single site. Do not let its existence lower the priority of this patch. The fix is one line each: the constants must be pre-defined by the
standalone bootstrap, which means the `define()` calls need `if ( ! defined() )`
guards. See `ARCHITECTURE.md` §3.

---

## 7. The version gate — highest-severity composition trap

`boldform-extended/extended.php:38` defines `BOLDFORM_PRO_MIN_LITE_VERSION = '1.1.7'`,
and Pro's boot callback returns early when `boldform_pro_lite_is_compatible()` is false.

If the standalone ships as `1.0.0` and naively defines `BOLDFORM_LITE_VERSION` from its
own version, **the gate fails and all 21 feature modules silently go inert**. Forms still list,
the builder still opens — only the paid half is missing. This would pass a smoke test.

The bootstrap must define `BOLDFORM_LITE_VERSION` from the *Lite source tag the build
was composed from*, independent of the standalone's marketing version.

---

## 8. Licence entitlement gating — conflicts with Envato policy

`boldform-pro/includes/class-boldform-pro.php:383` —
`gates_pro_content()` returns `! $this->license->is_entitled()`, and
`register_hooks()` reads it once at boot to decide whether modules register at all.

Envato requires items to be **fully functional without licence activation**. This
mechanism must be inert in any Envato build. See `LICENSING.md` §4.

Related and deliberate: `boldform_allowed_field_types` is registered
**unconditionally**, regardless of licence state, so re-saving a form never strips a
placed field (`class-boldform-pro.php:388-399`). Preserve that property.

---

## 9. Upsell surface to strip

369 matches for `upgrade|unlock|premium|wpboldform\.com|themewant\.com` across 12 files
(excluding `node_modules` and `appsero`):

```
admin/admin-builder.php
admin/class-boldform-lite-admin.php
admin/class-boldform-lite-integrations-page.php
admin/class-boldform-lite-export-import.php
includes/class-boldform-lite.php
includes/class-boldform-lite-integrations.php
includes/class-boldform-lite-ai-builder.php
includes/class-boldform-lite-activator.php
public/class-boldform-lite-shortcode.php
assets/js/integrations.js
assets/js/admin-select.js
assets/js/builder.js
```

Note the raw count overstates the work: locked integration teasers resolve themselves
when Pro is present (`admin/class-boldform-lite-integrations-page.php:263` — `$is_locked`
requires `$is_static && ! empty( $def['locked'] )`, and a real add-on registration clears
it). What remains is standalone banners, CTA buttons and store links. Grep gets you the
candidate list; a screen-by-screen walkthrough is what actually finds them.

---

## 10. Build tooling (both plugins, identical shape)

- `npm run build` → `makepot` → `wp-scripts plugin-zip` → unpack into `build/`.
- **`package.json` `files` is the only packaging gate.** `.distignore` is read by
  nothing in this pipeline. Confirmed empirically for both plugins.
- `npm run release` additionally refuses to run on a dirty working tree.
- `makepot` must carry `--exclude=build,node_modules,src,tests[,vendor]` or the built
  copy duplicates every msgid.

---

## 11. Bundled third-party libraries (Pro `vendor/`)

| Package | Licence |
|---|---|
| `dompdf/dompdf` | LGPL-2.1 |
| `phenx/php-font-lib` | LGPL-2.1-or-later |
| `phenx/php-svg-lib` | **LGPL-3.0-or-later** |
| `masterminds/html5` | MIT |
| `openspout/openspout` | MIT |
| `sabberworm/php-css-parser` | MIT |

See `THIRD-PARTY.md` for the obligations that follow, including the GPL-2.0 vs
LGPL-3.0 interaction.

**Inconsistency found:** `boldform-pro/composer.json` declares
`"license": "proprietary"` while the plugin header declares `GPL-2.0-or-later`.
Envato requires GPL for WordPress items. Fix before submission.

---

## 12. Repos and branches

| | Lite | Pro |
|---|---|---|
| `origin` | `github.com/iamibrahimriaz/boldform-lite` | `github.com/iamibrahimriaz/boldform-pro` |
| `upstream` | `github.com/Themewant/boldform-lite` | `github.com/Themewant/boldform-pro` |
| Default line | `development` | `development` |

Unmerged Pro branch worth a decision: `feature/entry-limit-periodic`
(periodic day/week/month/year entry limits) — see `DECISIONS.md` D-07.

---

## 13. Testing reality

There is **no PHPUnit suite** in either plugin (Lite has a `composer.lock` with no
`composer.json`). Lite does have Node-driven browser probes under
`boldform-lite/tests/browser/` wired to `npm run test:browser`. Verification to date
has been ad-hoc `wp eval-file` probes. Do not claim a test suite exists.

Two recurring traps when writing probes:

- `wp eval-file` runs the file **inside a function** — use `$GLOBALS['x']`, never
  `global $x`, or helpers silently bind to `null`.
- Lite caches the form row per request. A settings probe must **insert a new form per
  case**; re-saving one row hands back the first render's settings.

---

## 14. Corrections found during implementation · 2026-08-19

Everything above was derived by reading source. Building it proved five of those
readings wrong. They are corrected here rather than silently edited above, because the
*way* each was wrong is itself worth knowing.

| # | This document said | Actually |
|---|---|---|
| 1 | "PHP classes — **no name collisions, verified**" | **4 class collisions** on a flat rename (`Activator`, `Admin`, `Integrations`, `Loader`), plus 4 constant collisions and the two singletons. The original check compared each half against itself, never against the other. See D-13 |
| 2 | The version gate becomes "vestigial, inert and harmless" after the rename | It becomes **wrong**. Both halves resolve to one `BOLDFORM_VERSION`, so it tests `1.0.0` against a `1.1.7` floor and fails — silently disabling every module. See D-16 |
| 3 | 13 infix hooks should be renamed and dual-fired | 12 rename cleanly. The 13th, `boldform_lite_form_output`, is a **nested filter at the same site** as `boldform_form_output`; renaming it runs all 14 listeners twice. See D-15 |
| 4 | 28 feature modules | **21** toggleable feature modules from `get_feature_modules()`. 28 is the **template** count |
| 5 | `extended/vendor/` just needs keeping | It is **untracked** — gitignored, with no committed `composer.lock`. `git archive` cannot supply it, so the build copies it from the checkout and says so |

### Two more facts the sources do not advertise

- **`package.json` is `export-ignore`d** in both `.gitattributes`, so it is absent from
  a `git archive` — but its `files` array is the ship-list. Read it with
  `git show <sha>:package.json`.
- **The free half never calls `load_plugin_textdomain()`.** It relies on
  wordpress.org language packs. Off wordpress.org that loads nothing at all, including
  bundled `.mo` files.

### Verified at runtime, on the composed build

| | |
|---|---|
| Tables created on activation | **7** — `forms`, `entries`, `payment_transactions`, `form_views`, `saved_progress`, `entry_edit_log`, `entry_notes` |
| `boldform_loaded` fires | exactly once |
| Feature modules registered | 21 |
| Registered assets resolving on disk | 54 / 54 |
| Admin pages | 8 |
| Forms created by the two-plugin install | render unchanged |
| Submission → entry row | works; `payment_status` / `approval_status` columns present |
| Front end | renders clean on a block theme (Twenty Twenty-Five) **and** a classic theme (Astra), no PHP notices |
| Translatable strings extracted | 1,734 |
