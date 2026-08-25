# Roadmap

Eight phases. Each has an **exit criterion** — a phase is done when that criterion is
demonstrably met, not when the work "feels finished".

Estimates assume focused days. Total: **~3–5 weeks**.

---

## Phase 0 — Prerequisites · **30 minutes** · *no decisions outstanding*

All twelve decisions are ratified (`DECISIONS.md`). Nothing gates development.

One mechanical task remains:

```bash
cd .../boldform-lite && git tag -a v1.1.8 -m "BoldForm Lite 1.1.8" b03b408 && git push origin v1.1.8
cd .../boldform-pro  && git tag -a v1.1.5 -m "BoldForm Pro 1.1.5"  3a50725 && git push origin v1.1.5
```

The pipeline pins sources by tag **and** SHA, so a build stays reproducible from its
version number alone (`BUILD.md` §2).

**Exit:** both tags exist on `origin`.

> Phase 1 does not even need this — it works from a working-tree copy. Run the spike
> in parallel with the tagging if you like.

---

## Phase 1 — Composition spike · **DONE** 2026-08-19

Runbook: `SPIKE.md`. Results: `TODO.md`.

The load-bearing assumption held — the two bootstraps compose into one plugin with no
refactor to either source. Verified on a real site: activates, creates all 7 tables,
fires `boldform_loaded` once, registers 21 feature modules, renders and submits forms
on both a block and a classic theme.

Run as the first build rather than as a throwaway; the reasoning and the risk that
carried are recorded at the top of `SPIKE.md`.

**Five things it caught that reading source had not** — see `README.md` and
`CODEBASE-FACTS.md` §14. Each became an assertion, which is why there are 17 rather
than the 13 originally specified.

---

## Phase 2 — Build pipeline · **DONE** 2026-08-19

Implemented per `BUILD.md`: `.compose/bin/compose.mjs`, the 22-entry declarative patch
map, the namespace pass, assertions A1–A17, packaging, and `verify.mjs` — which was
tested by planting a hand edit and confirming it is caught and named.

Still worth doing: land the eight P1 `if ( ! defined() )` guards **upstream in the two
sources**. They are inert there and every patch moved upstream is one fewer thing that
can silently stop matching after a release.

**Exit met:** `npm --prefix .compose run zip` produces a 5.3 MB installable zip that
passes every assertion, and `verify` reports a clean diff.

---

## Phase 3 — Standalone overlay · **MOSTLY DONE** 2026-08-19

Done:

1. ✅ Bootstrap + build manifest
2. ✅ Conflict guard — deactivates self with an explanation rather than white-screening
3. ✅ Option migrator (scan-based, not a fixed key list — `MIGRATION.md` §8)
4. ✅ Feature gate removed (D-04, P8) — verified unlicensed at runtime, and A16 now
   fails the build if it ever comes back
5. ✅ Updater stands down until a store item is configured (P9), so an unconfigured
   build cannot offer customers the old add-on as an "update"
6. ✅ Merged `uninstall.php`, running both halves in dependency order

Not written, because they already existed: the licence manager, its state model and
the EDD provider all live in the extended half and now serve the whole plugin
unchanged. The only patch they needed was the store-item placeholder.

Remaining:

- ☐ **Envato purchase-code provider** and the reactheme.com verification endpoint
  (`LICENSING.md` §3). The token is server-side only and never ships in the plugin.
- ☐ Real EDD item id (Phase 7, D-06)

**Exit:** licence activation works end-to-end with both credential types; an update is
delivered to a test site from each.

---

## Phase 4 — De-brand & de-upsell · **MOSTLY DONE** 2026-08-19

Done as patches rather than as a 12-file diff: the upsell chrome is suppressed at the
four switches the core already owns, so anything added later behind the same switches
is suppressed automatically (P7).

- ✅ 21 user-facing strings naming a product tier, reworded
- ✅ Two licence-deactivation warnings corrected — they told the user features would
  switch off, which stopped being true when the gate was removed. A false warning
  there would stop a customer releasing a seat they are entitled to move
- ✅ Extended settings page renamed "Pro" → "Advanced" (its tabs are License,
  Features, Payments, Data)
- ✅ Assertion A10 prevents regression

Remaining:

- ☐ Screen-by-screen visual walkthrough in wp-admin. The static assertions prove no
  tier wording survives in the strings; they cannot prove a screen *looks* right.

**Exit:** a screenshot-backed walkthrough of every admin screen with zero upgrade
prompts and zero store links except on the licence screen.

---

## Phase 5 — Compliance · **2–3 days**

`ENVATO.md` §4 and `THIRD-PARTY.md` §3, all run **on the composed artifact**:

- Plugin Check
- Security audit of every entry point
- `WP_DEBUG` + `SCRIPT_DEBUG` clean across the full user journey
- `LICENSES.md`, licence-file retention in `vendor/`
- Fix `boldform-pro/composer.json`'s `"proprietary"` declaration
- Confirm no CDN loads

**Exit:** zero findings in BoldForm's own code; every finding either fixed or recorded
with a written justification.

---

## Phase 6 — QA · **3 days**

Execute `QA-MATRIX.md` in full — every upgrade path, every environment, the full
feature sweep, multisite.

**Exit:** the matrix is green, or every red cell has a triaged ticket and an explicit
ship/no-ship call.

---

## Phase 7 — Assets & submission · **3–5 days**

- Reconcile `boldform-lite/docs/*.html` into `documentation/`
- Stand up and populate the demo site
- Preview image + thumbnail
- Item description, tags, category, support policy
- `readme.txt` + 1.0.0 changelog
- Create the EDD product; swap the placeholder item id for the real one (D-06)
- Grant existing 11932 holders the new item (`LICENSING.md` §7)
- Set price points and tiers (D-08 deferred half)
- Envato margin sanity-check at the chosen price (D-01) — if it fails, drop the channel;
  the artifact does not change
- ~~Set the Envato account to non-exclusive authorship~~ — not required; Envato
  made all items non-exclusive (D-01, superseded 2026-08-19)
- Submit to Envato; publish on the own store

**Exit:** item submitted; own-store product live.

---

## Phase 8 — Post-launch

- Respond to Envato review feedback (expect at least one round; budget for it)
- Announce to existing Pro licence holders
- Publish the deprecation notice on the Pro product page
- Support channel live

---

## Maintenance model (steady state)

The thing that determines whether this project stays cheap:

- Code changes land in **Lite** or **Pro**, never in the composed output
- A standalone release = bump `sources.json` → compose → verify → QA → publish to both
  storefronts
- Decide a cadence: recompose on every Lite/Pro release, or batch monthly.
  Batching is fine; drifting is not
- Run `verify.mjs` before every release — it is the only mechanical defence against
  the divergence that would kill this

---

## Explicitly deferred

| Item | Why |
|---|---|
| New end-user features in v1 | v1 must equal Lite+Pro exactly, so any bug found is a composition bug (D-07 is the first application of this rule) |
| The React line (v1.2.0) | Separate track, hands-off |
| `feature/entry-limit-periodic` | D-07 — merge into Pro first if wanted, then it arrives via composition |
| Asset minification | On Lite's own A+ punch-list; changing it here would make the two behave differently |
| CI | Matches the standing manual-release decision for Lite and Pro |
