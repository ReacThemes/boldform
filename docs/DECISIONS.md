# Decision Log

Status values: **OPEN** (needs a call) · **PROPOSED** (recommendation on the table) ·
**RATIFIED** (decided; changing it now costs real work).

---

## D-01 — Envato exclusivity · **RATIFIED** 2026-08-19 · *forced by the brief*

> **Superseded 2026-08-19 by an Envato policy change: all items are now non-exclusive.**
> The decision below reached the right destination, but there is no longer an election
> to make — the marketplace made it. Nothing in the plan changes; the two-channel brief
> was always going to require non-exclusive, and now that is simply the only mode. The
> indicative fee table below is obsolete and its figures were never verified — read the
> current author-fee schedule from Envato if you need a margin model.

Selling on both CodeCanyon and wpboldform.com requires **non-exclusive** authorship,
at a materially higher author fee (~45% vs ~12.5% — verify current rates).

| Option | Consequence |
|---|---|
| Non-exclusive | Both channels. High fee. No Envato Elements. Less promotion. |
| Exclusive | Envato only. Low fee. Contradicts the brief. |
| Exclusive + differentiated own-store product | Legally awkward, operationally two products. Not recommended. |

**Decision: non-exclusive.** The brief is "release on Envato **and** our website", and
non-exclusive is the only authorship that permits both. The decision was made when the
two-channel goal was set; recording it here only makes it explicit.

**Blocks nothing in development.** It is a Phase 7 account setting.

**Still worth doing before launch (not before code):** a margin calculation at the
intended price. If the ~45% author fee turns out not to pay for itself, the response is
to drop the Envato channel, not to change a line of the plugin — the artifact is
identical either way.

---

## D-02 — Product line shape · **RATIFIED** 2026-08-19

**Proposal:** collapse to two SKUs — **Lite** (free, wp.org, funnel) and **BoldForm**
(standalone, paid, both channels). **Retire the Pro add-on.**

Rationale: Pro has effectively no install base today, so retirement is nearly free
right now and gets permanently more expensive with every sale. Three SKUs means three
release cycles and a purchase decision buyers have to reason about.

**Decision: two SKUs.** Lite stays free on wordpress.org as the funnel; the standalone
becomes the only paid product; the Pro add-on is retired once the standalone ships.

Rejected: keeping all three. Costs a third support queue and a "which do I need?"
problem, and buys nothing identified.

**Blocks nothing in development** — the standalone is built the same way either way.
Retirement is a Phase 8 storefront task.

---

## D-03 — Keep internal names identical · **SUPERSEDED by D-11** 2026-08-19

Originally proposed keeping every internal identifier byte-identical, so migration
stayed a zero-line no-op. **Overruled by D-11:** nothing named "Lite" or "Pro" ships.

What survives from the original reasoning, and is now handled explicitly instead of
avoided:

| Surface | Original plan | Now |
|---|---|---|
| **Tables** | keep | **Keep — no change needed.** All 7 are already `boldform_*` with no infix |
| **Option keys** | keep | Renamed + one-shot migration map, 18 keys (`MIGRATION.md` §7) |
| **Hook names** | keep | 13 renamed, **both names fired** for one major (P4b) |
| **CSS classes** | keep | Renamed, **both emitted** for v1 (P4c) |
| **Classes / constants** | keep | Renamed outright — internal, no collisions |

The zero-migration property was worth stating, and it is why the migration that does
exist is 18 option keys rather than a schema rewrite.

---

## D-04 — Remove the entitlement feature-gate · **RATIFIED** 2026-08-19

`gates_pro_content()` (`class-boldform-pro.php:383`) disables modules when the licence
is not entitled. Envato **prohibits** gating item functionality behind licence
activation.

**Proposal:** make the gate inert in the standalone, in **both** channels — not
Envato-only. One artifact, one behaviour. Revenue is protected by gating **updates and
support**, which is what the licence state model already does, and which is the only
honest lever under GPL anyway.

**Decision: the gate is inert in the standalone, in both channels.** Licence state
gates **updates and support only** — never a feature. One artifact, one behaviour.

Rationale: Envato prohibits gating item functionality behind activation, and under GPL
the gate was never what protected revenue anyway. Two builds that differ in gating is
exactly the divergence `BUILD.md` §7 forbids.

**Constraint on the implementation:** `boldform_allowed_field_types` must remain
registered unconditionally so re-saving a form never strips a placed field.

---

## D-05 — Appsero telemetry · **RATIFIED** 2026-08-19

**No Appsero in the standalone.** Removed entirely (P5). No separate Appsero project
either — the standalone ships with no telemetry SDK of any kind.

Rationale: the free plugin's telemetry project must not be fed by paid installs; it is
one fewer external service to disclose to Envato; and it removes the historical source
of every Plugin Check finding in this codebase.

**Accepted consequence:** no install/deactivation analytics and no deactivation-reason
feedback on the paid product. If that data is ever wanted, it is a later-version
decision requiring its own consent flow and Envato disclosure — not something to
retro-fit quietly.

**Implementation:** no code patch. `BOLDFORM_LITE_APPSERO_HASH` is already
`if ( ! defined() )` guarded and `boldform_lite_appsero()` returns early on an empty
hash, so the bootstrap pre-defines it as `''` and the select stage drops
`includes/appsero/`. Lite's source is untouched. Assertion **A7** enforces it.

---

## D-06 — New EDD item ID · **RESOLVED as a task, not a decision** 2026-08-19

The standalone needs its own EDD download + Software Licensing item, separate from
BoldForm Pro's item 11932. That is store configuration, not a design choice.

**It does not block development.** Pro's store constants are already
`if ( ! defined() )` guarded (`BOLDFORM_PRO_STORE_URL`, `_ITEM_ID`, `_ITEM_NAME`), so
the bootstrap sets them with **no patch to Pro at all**. Build against a placeholder
item id, defined in one place, and swap the real value in when the store item exists.

**Tracked as a Phase 7 task.** Existing 11932 holders get granted the new item
server-side (`LICENSING.md` §7) — configuration, not code, so it cannot regress.

---

## D-07 — `feature/entry-limit-periodic` · **RATIFIED** 2026-08-19

Unmerged Pro branch (periodic day/week/month/year entry limits).

**Narrowed by D-10:** composing from `development` HEAD means this branch is **out of
v1 by default**. To include it, merge it into Pro and re-tag *before* the compose —
it then arrives through the pipeline with no standalone-specific work. Nothing about
the standalone changes either way.

**Decision: OUT of v1.** v1 ships exactly what Lite 1.1.8 + Pro 1.1.5 contain, so any
bug found is a composition bug rather than a feature bug (`PLAN.md` §5).

To include it later: merge into Pro, re-tag, bump `sources.json`, recompose. It arrives
through the pipeline with no standalone-specific work — which is the whole point of the
architecture.

---

## D-08 — Name and slug · **RATIFIED** · pricing is a launch task 2026-08-19

**Ratified now, because code depends on it:**

- Plugin name: **BoldForm**
- Slug, text domain and identifier namespace: **`boldform`** (free on disk, no wp.org
  conflict) — this is what D-11 renames everything to

**Deferred to Phase 7, because no code depends on it:** price point per channel,
whether the two match, and site-count tiers on the own store. None of these appear in
the plugin.

---

## D-09 — Release cadence · **RATIFIED** 2026-08-19

**Decision: recompose on every Lite or Pro release that reaches customers.**

The pipeline makes a recompose cheap — bump `sources.json`, compose, verify, QA, publish
— so batching saves little and lets drift accumulate. If a release is trivial and
customer-invisible, it may ride along with the next one; that is a judgement call, not
a schedule.

**Non-negotiable:** run `verify.mjs` (`BUILD.md` §6) before every publish. It is the
only mechanical defence against the divergence that would kill this architecture.

---

## D-11 — Full namespace rename to `boldform` · **RATIFIED, amended by D-13** 2026-08-19

**Everything becomes `boldform`.** No `boldform-lite` or `boldform-pro` anywhere in the
shipped plugin — text domain, PHP classes, constants, functions, option keys, hook
names, CSS classes, asset handles. Supersedes D-03.

**Measured scope: 4,851 identifier sites** (3,123 Lite + 1,728 Pro). Full breakdown in
`PATCHES.md` §P4.

This is a *pattern* pass over well-formed identifiers, not a set of line-anchored
patches, so it does not break when an upstream release moves code — it stays cheap to
re-apply on every recompose. Assert on **residual count = 0**.

**Four things it is not safe to do naively:**

1. **Option keys are persisted data** (18 keys) — needs a one-shot migration map
   (`MIGRATION.md` §7). Tables need nothing; they carry no infix already.
2. **13 hook names are public API** — rename, but fire both names for one major (P4b).
3. **1,440 CSS classes and handles** — renaming breaks migrating users' custom CSS.
   Emit both class names for v1, drop the legacy set in a later major (P4c).
4. **PATH / URL constants must stay distinct** — Lite's point at the plugin root,
   Pro's at `pro/`. Collapsing them to one name sends every Pro require and asset URL
   to the wrong directory. The most dangerous line in the rename (P1).

**Also mandatory (P4d):** the standalone must call `load_plugin_textdomain()`. Lite
never does — on wordpress.org core loads language packs for it. Off wordpress.org,
nothing loads at all.

---

## D-10 — Source basis for v1.0.0 · **RATIFIED** 2026-08-19

The standalone composes from the current `development` HEAD of both plugins:

| Source | Version | SHA |
|---|---|---|
| `boldform-lite` | 1.1.8 | `b03b408` |
| `boldform-pro` | 1.1.5 | `3a50725` |

i.e. **exactly what ships today**. No feature work lands in the standalone that is not
already in a released Lite or Pro — which is what keeps any v1 bug a *composition* bug
rather than a feature bug (`PLAN.md` §5).

**Outstanding prerequisite:** neither commit is tagged. Latest tags are `v1.1.7` (Lite)
and `v1.1.4` (Pro). Tag `v1.1.8` and `v1.1.5` before the first compose — the pipeline
pins by tag **and** SHA so a build stays reproducible from its version number alone.

---

## D-12 — Legacy CSS classes during the rename · **SUPERSEDED by D-14** 2026-08-19

D-11 renames 1,440 CSS classes and asset handles. Renaming them outright breaks the
custom CSS of exactly the users migrating from Lite.

**Decision: emit both class names for v1**, e.g.
`class="boldform-form boldform-lite-form"`. Drop the legacy set in a later major, with
a changelog note. Asset **handles** are internal and are renamed outright — nothing
external references them.

Cost: a slightly longer class attribute. Benefit: the rename is invisible to every
existing site, and no support ticket begins "my form styling broke after upgrading".

Implementation: a single helper in the renderer that emits both, so dropping the legacy
set later is a one-line change rather than a sweep.

---

## D-13 — Two prefixes, not one · **RATIFIED** 2026-08-19 · *forced by measurement*

D-11 said every identifier becomes `boldform`. Implementing it showed that a flat
collapse of **both** namespaces onto one prefix is not possible. Measured against
Lite `b03b408` and Pro `3a50725`:

| Collision | Count | What it would do |
|---|---|---|
| Classes | 4 — `Activator`, `Admin`, `Integrations`, `Loader` | Fatal on redeclare |
| Constants | 4 — `FILE`, `PATH`, `URL`, `VERSION` | See below |
| Singletons | `boldform_lite()` + `boldform_pro()` → one name | Fatal on redeclare |

The constant collisions are the dangerous ones. `PATH`/`URL` collapsing into one name
sends every module `require()` and every module asset URL to the plugin root instead
of `extended/`. `VERSION` collapsing makes the dependency gate compare the product's
own `1.0.0` against a `1.1.7` floor inherited from the add-on — which fails, silently,
leaving every feature module unregistered on a plugin that looks healthy.

**Decision:** the core half takes the bare prefix; the extended half takes `ext`.

| Half | Functions / hooks | Classes | Constants | CSS / handles |
|---|---|---|---|---|
| Core | `boldform_` | `BoldForm_` | `BOLDFORM_` | `boldform-` |
| Extended | `boldform_ext_` | `BoldForm_Ext_` | `BOLDFORM_EXT_` | `boldform-ext-` |

`ext` names what that half is — the extended feature set — carries no tier word, and
makes the collisions impossible **by construction** rather than by a hand-written list
of exceptions that someone has to keep correct. `BOLDFORM_EXT_PATH` cannot be confused
with `BOLDFORM_PATH`.

Nothing named `lite` or `pro` ships. Assertion A2 proves it; A14 proves the collisions
are gone.

---

## D-14 — Rename CSS classes outright · **RATIFIED** 2026-08-19 · *supersedes D-12*

D-12 proposed emitting both `boldform-form` and `boldform-lite-form` for one major, so
the rename stayed invisible to sites migrating from the free plugin.

**Overruled**, on instruction: nothing named `boldform-lite` ships, including in
markup. BoldForm is a new product whose buyers are overwhelmingly new installs, and
the dual-emit would have put the old name in every rendered form permanently — the
exact thing the rename exists to remove.

**Cost, stated plainly:** a site migrating from the free plugin that wrote custom CSS
against `.boldform-lite-*` loses that styling. Roughly 1,440 class sites are affected,
`boldform-lite-form` alone appearing 654 times. This belongs in the changelog as a
stated break, not left as a surprise.

---

## D-15 — Delete the legacy `boldform_lite_form_output` filter · **RATIFIED** 2026-08-19

The renderer applies **two nested filters at one site**:

```php
apply_filters( 'boldform_form_output', apply_filters( 'boldform_lite_form_output', … ), … )
```

The inner one is a deprecated alias with three arguments; the outer is the real
extension point with four and **fourteen listeners**, ordered on a priority ladder
(4·5·6·10·20·30).

Renaming the alias mechanically would have produced
`apply_filters( 'boldform_form_output', apply_filters( 'boldform_form_output', … ) )` —
running all fourteen listeners **twice**, with mismatched argument counts, duplicating
multi-page markup and payment fields on every rendered form. Silently.

Neither source registers a listener on the alias, so the standalone drops it. Third
parties should use `boldform_form_output`; this belongs in the changelog.

---

## D-16 — Remove the dependency gate entirely · **RATIFIED** 2026-08-19

`PATCHES.md` originally said the version gate becomes vestigial after the rename and
could be left in place as "inert and harmless". **That was wrong**, and the error was
only visible once the rename was implemented: post-rename both halves resolve to one
`BOLDFORM_VERSION`, so the check compares the product version against a floor
inherited from the add-on. `1.0.0` against `1.1.7` fails.

The gate, its floor constant, the base-plugin detector, and the whole
install/activate/update admin notice are removed. `boldform_core_is_compatible()`
returns `true` unconditionally, and **assertion A4 fails the build if it ever stops
doing so**.

---

## Ratified

**All decisions are settled. Nothing gates development.**

- **D-01** Non-exclusive on Envato — *superseded*: Envato made all items
  non-exclusive, so there is no longer an election to make
- **D-02** Two SKUs: free Lite + paid standalone; retire the Pro add-on
- **D-03** ~~Keep internal names~~ — superseded by D-11
- **D-04** Licence gates updates and support only, never features
- **D-05** No Appsero, no telemetry SDK at all
- **D-06** New EDD item — a Phase 7 store task; build against a placeholder
- **D-07** `feature/entry-limit-periodic` out of v1
- **D-08** Name **BoldForm**, namespace `boldform`; pricing deferred to Phase 7
- **D-09** Recompose on every customer-visible Lite/Pro release
- **D-10** Source basis: Lite 1.1.8 (`b03b408`) + Pro 1.1.5 (`3a50725`)
- **D-11** Full namespace rename to `boldform` — 4,851 sites
- **D-12** ~~Emit legacy CSS classes~~ — superseded by D-14
- **D-13** Two prefixes: `boldform_` (core) and `boldform_ext_` (extended) — forced by 8 measured collisions
- **D-14** CSS classes renamed outright; the break is stated in the changelog
- **D-15** The deprecated `boldform_lite_form_output` alias is deleted, not renamed
- **D-16** The dependency gate is removed entirely, not left inert

**Deferred to Phase 7 (launch), blocking no code:** Envato margin calculation, price
points and tiers, EDD item creation.

---

## D-17 — No licence-activation system at all

**Decision.** BoldForm ships with no licence key, no activation step, no entitlement
concept and no updater. The EDD Software Licensing updater, the licence state machine,
the Envato purchase-code adapter, the settings tab, the admin notice and the store
constants are all removed from the build.

**Why.** The buyer has already paid before the plugin is installed. There is nothing
for an activation step to establish, and every line of it was a liability:

- **It withheld what the buyer paid for.** Six licence gates hidden inside filter
  callbacks emptied the builder palette of all 16 premium field types, blanked the
  premium templates and locked every integration — for anyone who had not activated,
  which is every customer on day one. That shipped, and passed every static check.
- **It could not serve both storefronts.** Activation routed by key shape, but the EDD
  updater talked to the store directly with whatever key was stored. An Envato purchase
  code sent to an EDD endpoint cannot validate, so setting a real item id would have
  given store buyers updates and Envato buyers a silent failure.
- **It needed a server that does not exist.** Verifying an Envato purchase code means
  asking Envato's API with a personal token that can never ship in a zip, so it required
  a vendor-hosted verifier — a service to build, host, secure and keep running, for a
  feature that grants nothing.
- **It spoke to the wrong customer.** Three strings pointed buyers at a "Themewant
  account" that a CodeCanyon buyer does not have.

**Consequences.**

- Envato buyers update through the Envato Market plugin or by re-downloading from their
  CodeCanyon downloads page. There is no self-hosted update channel.
- The plugin never contacts a licensing server. The only outbound requests left are the
  ones a configured feature makes (Stripe, PayPal, Akismet, integrations, webhooks).
- `gates_pro_content()` is now unconditionally false and documented as such.
- Assertion **A16** was rewritten from "no feature is gated on the licence" to "no
  licensing machinery of any kind", asserting the layer's *absence*. An absent subsystem
  cannot regress; a well-behaved one can.
- `LICENSING.md` is superseded and `ENVATO.md`'s licensing rows no longer apply.

