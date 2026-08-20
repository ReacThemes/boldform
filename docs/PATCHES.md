# Patch Specification

**Implemented — 22 counted patches.** The machine-readable source is
`.compose/patches/patch-map.json`, where every patch carries a `why`. This document
explains the ones whose reasoning does not fit on one line.

Verified against Lite `b03b408` (1.1.8) and Pro `3a50725` (1.1.5).

Paths below are **post-placement** (`core.php`, `extended/…`); `find` strings are
**pre-rename**, matching the sources exactly as committed.

---

## The set, at a glance

| Group | Count | What it does |
|---|---|---|
| **P1** | 8 | Guard the identity constants in both halves |
| **P2** | 2 | Remove the dependency gate and its machinery |
| **P3** | 2 | Strip the two sub-plugin headers |
| **P4** | 2 | Text-domain load site; delete the legacy output alias |
| **P5** | 2 | Remove the telemetry SDK |
| **P6** | 1 | Direct-access guard on the relocated uninstall routine |
| **P7** | 2 | Remove the upsell surface |
| **P8** | 1 | Ungate every feature from the licence |
| **P9** | 2 | Stop the updater advertising the old add-on |

The **namespace rename is not in this list** — it is a pattern pass, not a set of
line-anchored patches. See §P4-rename below.

---

## P1 — Guard the identity constants

**The activation trap.** In a composed plugin WordPress knows exactly one plugin file:
`boldform/boldform.php`. `register_activation_hook()` only fires for the file
WordPress considers the plugin. Left to resolve from their own `__FILE__`, both halves
bind activation to a sub-file, **the hook never fires, and no database table is ever
created** — on a plugin that activates cleanly and looks healthy.

Eight patches wrap `VERSION`, `FILE`, `PATH` and `URL` in each half with
`if ( ! defined() )`, so the bootstrap's pre-definitions win.

> **The PATH/URL pair must stay two distinct names.** The core resolves to the plugin
> root; the extended half resolves to `extended/`. One shared `BOLDFORM_PATH` would
> send every module `require()` and every module asset URL to the wrong directory.
> D-13's `EXT` prefix makes that impossible by construction — this is the single most
> dangerous line in the whole rename, and it is now dangerous only in theory.

> **Prefer landing these eight guards upstream.** They are inert in the two-plugin
> world (`__FILE__` is defined once either way), and every patch moved upstream is one
> fewer thing that can silently stop matching after a release.

---

## P2 — Remove the dependency gate

The add-on refused to boot against a free plugin older than `1.1.7`, because two
filters it depends on first shipped there. Composed, the two halves cannot disagree
about their versions — but the gate does not become harmless, it becomes **wrong**:
after the rename both halves resolve to one `BOLDFORM_VERSION`, so the check compares
the product's own `1.0.0` against the inherited `1.1.7` floor, and fails.

Its failure mode is silent. `register_hooks()` reads the gate **once at boot** to
decide whether the feature modules register at all, so a failed gate means every
premium feature is absent while the plugin reports itself active and healthy.

Two patches remove the floor constant, the base-plugin detector, the version check and
the entire install/activate/update admin notice, leaving one function that returns
`true`. **Assertion A4 fails the build if it ever stops returning `true`.**

See D-16 — an earlier draft of this document said the gate could be left in place as
"inert and harmless", which was wrong.

---

## P3 — Strip the sub-plugin headers

Only `boldform.php` may carry a `Plugin Name:` header; otherwise WordPress lists the
plugin three times. Anchored on the header docblock at file start, so the patch
survives a version bump in the sources. **Assertion A1.**

---

## P4 — The namespace rename

Settled by D-11 and amended by **D-13**: the core half takes `boldform`, the extended
half takes `boldform_ext`. Nothing named `lite` or `pro` ships.

### Why a pattern pass, not line-anchored patches

This is a prefix rewrite over well-formed identifiers. It does not break when an
upstream release moves a line, so it stays cheap to re-apply on every recompose.
Correctness comes from **rule ordering** plus a residual scan, never from any single
expression. Assert on residual count = 0 (**A2**), not on match counts.

Ordering is load-bearing: `boldform-lite-` must be consumed before `boldform-lite`, or
a CSS class gets half-rewritten into the text domain's shape. The two singleton class
names carry no trailing underscore and must be handled *after* the underscored rules,
not before.

### Measured result

~5,900 identifier sites across 145 files, plus **174 filenames** — the file names
carry the namespace too, and the `require` strings inside them are rewritten by the
same rules, so the names have to move with them.

### 27 overrides that are not mechanical

Applied before the prefix rules, because the mechanical result would be wrong rather
than merely ugly. Three kinds:

1. **Support links** pointing at the free plugin's wordpress.org forum — a blind
   rename produces a 404 to a plugin that does not exist.
2. **The dependency-gate identifiers**, whose mechanical names would still contain the
   word `LITE`.
3. **User-facing copy naming a product tier** — "Pro" in a sentence is an English
   word, not an identifier. 21 strings, each reworded deliberately, including two
   licence-deactivation warnings that said features would switch off. They no longer
   do, so those warnings had become false, and a false warning there would stop a
   customer releasing a seat they are entitled to move. **Assertion A10.**

### P4a — the text domain must actually be loaded

**The core half never called `load_plugin_textdomain()`.** As a wordpress.org-hosted
plugin it relied on core loading language packs on its behalf. BoldForm is not on
wordpress.org, gets **no language packs**, and would load **no translations at all** —
including the `.mo` files it ships itself. The bootstrap calls it; the extended half's
own call is removed so there is one obvious place it happens. **Assertion A13.**

### P4b — delete the legacy output alias

See **D-15**. Renaming it would have merged two nested filters at one site and run all
fourteen listeners twice, duplicating multi-page markup and payment fields.

### Option keys are persisted data

Renaming them orphans every existing install's settings. Handled at runtime by
`standalone/class-boldform-migrator.php`, which **scans** the options table for the
old prefixes rather than working from a fixed list — a list cannot express
`boldform_pro_module_{key}` (one option per feature module) and goes stale the moment
either source adds an option. See `MIGRATION.md`.

---

## P5 — Remove the telemetry SDK

D-05. Two patches remove the project-hash constant and the client bootstrap; the SDK
directory is excluded at the select stage. **Assertion A7** checks both the path and
any surviving reference.

This also removes the historical source of nearly every Plugin Check finding in this
codebase.

---

## P6 — Direct-access guard on the relocated uninstall routine

The core's uninstall routine guards on `WP_UNINSTALL_PLUGIN`, which is correct while
it sits at the plugin root and WordPress invokes it directly. Composed, it moves to
`standalone/uninstall-core.php` and is `require`d by the root routine — so it is now
an ordinary includable file, and needs the ordinary `ABSPATH` guard as well.

---

## P7 — Remove the upsell surface

Every teaser in the add-on answers one question: *what should a site see while it owns
the add-on but has not activated it?* BoldForm has no such state.

Rather than diff the twelve files that draw the chrome, the patch replaces the whole
teaser block with four lines at the switches the core already owns:

```php
add_filter( 'boldform_show_upgrade_cta', '__return_false' );
add_filter( 'boldform_show_locked_fields_teaser', '__return_false' );
add_filter( 'boldform_show_locked_templates_teaser', '__return_false' );
add_filter( 'boldform_show_locked_export_teaser', '__return_false' );
```

Anything the core adds later behind the same switches is suppressed automatically.
**Assertion A16** checks all four are present.

A second patch removes a back-compat branch in the extended admin that called a probe
the first patch deletes. **That branch was a fatal on every wp-admin page load**, and
it is why assertion A17 exists.

---

## P8 — Ungate every feature

`gates_pro_content()` returned `! is_entitled()`. Ten call sites read it, and
`register_hooks()` reads it once at boot to decide whether the feature modules
register at all.

Left alone, an Envato buyer — who has no licence key on day one — installs a plugin
whose **builder palette is empty**. Verified before the patch: unlicensed, the field
library returned zero entries.

It now returns `false` unconditionally. This is D-04 made real, and it is also the
Envato compliance line: items must be fully functional without activation.
**Assertion A16.**

---

## P9 — Stop the updater advertising the add-on

The licence layer falls back to the add-on's store item (`11932`) when no item is
configured. An unconfigured build asks that item for updates and is told `1.1.4` is
available — offering every BoldForm 1.0.0 customer an "update" that would **replace
the product with the old add-on**. Observed on the first build.

The fallback becomes `0`, and `register_updater()` returns early below `1`. Zero means
"no store item configured": the updater stands down rather than asking the wrong item
what version it is. The bootstrap sets the placeholder; the real id goes in at launch
(D-06).

---

## Maintenance

Every patch is pinned to source text at a specific commit. **When a source releases,
the expected counts are the early-warning system** — a zero-match patch means the line
moved, and the build stops instead of shipping a silently broken zip.

Re-verify this document whenever `sources.json` moves.
