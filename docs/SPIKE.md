# Phase 1 — Composition Spike · **COMPLETE**

> **Historical.** This was the runbook for validating the composition strategy before
> committing to it. It was run on 2026-08-19 and the strategy held. Results are in
> `TODO.md`; the surprises it turned up are in `CODEBASE-FACTS.md` §14 and
> became decisions D-13 … D-16.
>
> **It was not run as a throwaway.** Writing the build script reached a working
> composition faster than hand-assembly would have, and the artifact it produced is
> the real one — so nothing had to be re-derived afterwards. The one risk that
> deviation carried, encoding a wrong assumption into the script permanently, was
> handled by turning each surprise into an assertion instead of a comment.
>
> Kept because the check list below is still the right thing to re-run whenever
> `sources.json` moves to a new pair of commits.

**Original brief: one day. The artifact is thrown away. Do it before anything else.**

The entire plan rests on one inference drawn from reading source: that Lite's
bootstrap + Pro's bootstrap, loaded from a single main file, boot correctly in one
process. This spike converts that inference into a fact — or kills the plan cheaply.

Prerequisite: `SETUP.md`. Nothing here needs a decision from `DECISIONS.md`.

---

## Step 1 — Stage a scratch composition

Build it **outside** the real plugin folders, by copying. Never move or symlink the
sources — a broken spike must not be able to damage Lite or Pro.

```
wp-content/plugins/boldform-spike/
├── boldform-spike.php        ← the throwaway bootstrap (Step 2)
├── admin/ assets/ blocks/ includes/ public/    ← copied from boldform-lite
├── boldform-lite.php                            ← copied, header stripped
└── pro/                                         ← copied from boldform-pro
    ├── boldform-pro.php                         ← copied, header stripped
    └── admin/ assets/ includes/ modules/ licenses/ vendor/
```

Copy only what each source's `package.json` `files` array lists. Keep
`includes/appsero/` out.

**Deactivate `boldform-lite` and `boldform-pro` before activating the spike** —
otherwise you get a fatal on redeclared classes, which is the conflict guard's problem
(Phase 3), not this spike's.

---

## Step 2 — The throwaway bootstrap

Not production code — the minimum that answers the question. Responsibilities, in order:

1. `Plugin Name:` header (spike only) and the `ABSPATH` guard
2. Pre-define, **before any require**:
   - `BOLDFORM_LITE_FILE` and `BOLDFORM_PRO_FILE` → `__FILE__`
   - `BOLDFORM_LITE_VERSION` → `'1.1.8'` ← **must clear Pro's `1.1.7` floor**
   - `BOLDFORM_PRO_VERSION` → `'1.1.5'`
   - `BOLDFORM_LITE_APPSERO_HASH` → `''`
3. Apply P1 by hand: guard those four `define()`s in the two copied bootstraps
4. Apply P3 by hand: strip both `Plugin Name:` headers
5. `require_once` `boldform-lite.php`, then `extended/extended.php`
6. `load_plugin_textdomain()` — see `PATCHES.md` §P4a

**Skip P4 (text domain) and P7 (de-upsell) entirely.** They are irrelevant to the
question being asked and would triple the spike's cost.

---

## Step 3 — The checks

Each is pass/fail. Record the result and, for any failure, the actual behaviour.

### Boot

| # | Check | How |
|---|---|---|
| S1 | Plugin activates with no fatal | Activate in wp-admin |
| S2 | Exactly **one** row on the Plugins page | Visual — proves P3 |
| S3 | All **7** tables exist | `wpx db query "SHOW TABLES LIKE '%boldform%'"` — 2 Lite + 5 Pro |
| S4 | `boldform_loaded` fires | Probe: assert `did_action( 'boldform_loaded' ) === 1` |
| S5 | **Version gate passes** | Probe: assert `boldform_pro_lite_is_compatible()` is true |
| S6 | All **28** modules registered | Probe: count `boldform_pro()`'s modules array |
| S7 | No notices under `WP_DEBUG` + `WP_DEBUG_DISPLAY` | Watch the log through every step |

> **S5 is the one that matters most.** Its failure mode is silent — the plugin looks
> healthy and only the paid half is missing (`CODEBASE-FACTS.md` §7).

### Function

| # | Check | How |
|---|---|---|
| S8 | Admin screens render | Forms, Builder, Entries, Settings, Integrations, Tools |
| S9 | Assets load — no 404s | DevTools Network on the builder and a front-end form |
| S10 | A form renders front-end | `[boldform id=N]` on a page |
| S11 | Submission stores an entry | Real submit, then check the entries table |
| S12 | A **Pro field type** renders and validates | Signature or repeater — proves the Pro↔Lite field seam |
| S13 | `boldform_form_output` ladder intact | Multi-page + payments on one form; confirm ordering (`CODEBASE-FACTS.md` §2) |
| S14 | Payment intent starts | Stripe test keys — the newest and most coupled code |
| S15 | PDF or Excel export runs | Proves `extended/vendor/autoload.php` resolved |

### Environment

| # | Check |
|---|---|
| S16 | Block (FSE) theme — form renders and submits |
| S17 | Classic theme — same |

S16 is not optional: render-time `wp_localize_script` silently drops on FSE themes and
has already broken the Stripe card element in this codebase.

---

## Step 4 — Write up the surprises

The deliverable is **not** the working plugin. It is a written list of everything that
did not behave as `ARCHITECTURE.md` predicts.

For each surprise record: what was expected, what happened, and which doc section is
now wrong. Feed corrections back into `ARCHITECTURE.md`, `PATCHES.md` and
`CODEBASE-FACTS.md` **before** Phase 2 starts — Phase 2 encodes these assumptions into
a build script, and encoding a wrong assumption is how it becomes permanent.

---

## Step 5 — Destroy the artifact

```bash
wpx plugin deactivate boldform-spike
rm -rf wp-content/plugins/boldform-spike
wpx plugin activate boldform-lite boldform-pro   # restore the working environment
```

Keep the write-up. **Delete the plugin.** A hand-assembled composition that survives
becomes the thing someone hand-edits later, which is precisely what `PLAN.md` §2
forbids.

---

## Exit criterion

> Every check S1–S17 has a recorded result, and the surprises are written up and
> folded back into the docs.

**If S1–S6 fail in a way that cannot be fixed by adjusting the bootstrap**, the
composition strategy is wrong and `PLAN.md` needs revisiting before a line of build
script is written. That outcome is a *success* for this phase — it costs one day
instead of three weeks.
