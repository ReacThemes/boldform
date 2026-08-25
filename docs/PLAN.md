# BoldForm Standalone — Plan of Record

**Status:** Planning. No code written. Created 2026-08-19.
**Owner:** ReacThemes
**Goal:** Ship **BoldForm**, a single standalone commercial WordPress form-builder
plugin with no dependency on any free plugin, sold on **CodeCanyon (Envato)** and on
**wpboldform.com / reactheme.com**.

---

## 1. The core insight

BoldForm Lite and BoldForm Pro are already one product wearing two plugin folders.

Pro attaches to Lite through exactly one action — `boldform_loaded` — fired at
`class-boldform-lite.php:308`. Pro's whole boot is a file-scope `add_action` on it.
Load Lite's bootstrap and then Pro's bootstrap from a single main file, and the 61-hook
seam works unchanged, in the same request, in the same process.

**The standalone is therefore a packaging problem, not a rewrite.**

That reframes the project from "merge two plugins" (months, and a permanent third
codebase to maintain) to "generate one plugin from two sources" (weeks, with the two
sources still the only place anyone edits code).

Full evidence: `CODEBASE-FACTS.md` §1.

---

## 2. Chosen strategy — build-time composition

Lite and Pro remain the **sole sources of truth**. A build script composes them into
`boldform.zip` by copying both trees, generating a small bootstrap, and applying a
short list of mechanical patches.

### The one non-negotiable rule

> **Never hand-edit the composed output.** If the standalone needs something,
> it goes into Lite, into Pro, or into the standalone *overlay* — never into
> the generated tree.

The moment someone patches the output directly, you own three codebases and the
economics of this plan collapse. `BUILD.md` specifies a verify step whose entire job
is to make a violation of this rule fail loudly.

### Rejected alternatives

| Option | Why rejected |
|---|---|
| **Merge into a third repo** | The obvious answer and the trap. Every Lite bug fix and every Pro feature must then be ported by hand. Divergence measured in weeks. |
| **Fork Lite, delete the free-tier limits** | Same divergence problem, plus you throw away the Pro module system. |
| **Ship Lite+Pro as a bundle of two plugins** | Fails the brief — the buyer would still be installing a "free version". Also two update streams. |
| **Refactor the hook seam away first** | Weeks of high-risk churn in the exact code paths customers depend on, buying nothing. The seam already works in-process. |

---

## 3. Product line shape

**Ratified (D-02): collapse to two SKUs.**

| SKU | Channel | Status |
|---|---|---|
| **BoldForm Lite** | wordpress.org, free | Keep. It is the acquisition funnel and the wp.org listing is an asset. |
| **BoldForm** (standalone) | Envato + own store | **New. The only paid product.** |
| ~~BoldForm Pro (add-on)~~ | ~~own store~~ | **Retire** once standalone ships. Existing licence holders receive the standalone. |

Rationale:

- Pro has effectively **no install base today**. Retiring the add-on costs almost
  nothing right now and gets permanently more expensive with every sale made.
  This window closes on its own.
- Three SKUs means three changelogs, three release cycles, three support queues, and
  a purchase decision the buyer has to think about. Two is legible.
- The standalone strictly contains Pro, so no customer loses a feature.

Ratified 2026-08-19 as D-02. Retiring the add-on is a Phase 8 storefront task and
blocks nothing in development.

---

## 4. What the buyer gets

Everything in Lite 1.1.8 plus everything in Pro 1.1.5, with no upgrade prompts,
no locked teasers, and no second plugin to install:

- Drag-and-drop builder, blocks + Elementor + shortcode
- 28 Pro modules — multi-page, payments (Stripe + PayPal, multi-gateway),
  conditional logic, calculations, signature, repeater, image choice, file/advanced
  fields, save & resume, draft autosave, entry approval / editing / notes / limits,
  import + export (CSV/Excel/PDF), webhooks, analytics, scheduling, form locking,
  Akismet, conditional email routing, custom email editor, PDF attachments,
  auto-populate, custom confirmations, colour picker
- AI Form Builder (bring-your-own key: Anthropic / OpenAI / Gemini / OpenRouter)
- Entry management, exports, SMTP, integrations (Mailchimp, Brevo, …)

---

## 5. Scope boundaries for v1

**In scope**

- Composition build pipeline and the generated standalone
- Standalone bootstrap, conflict guard, data adoption
- Dual licensing (EDD key **or** Envato purchase code) + one update endpoint
- De-branding / de-upselling pass
- Envato compliance, documentation, demo site, submission assets

**Out of scope for v1**

- Any new end-user feature. v1 must be *exactly* Lite+Pro, so that any bug found is
  a composition bug, not a feature bug. Resist every temptation here.
- The React line (`boldform-lite@convert/reactjs`, v1.2.0). Hands-off.
- Rebuilding the module settings UI, renaming options, tidying table names.
  See `MIGRATION.md` for why the "tidy-up" instinct is actively harmful here.

---

## 6. The three things that can sink this

Decisions are settled (`DECISIONS.md`), so what remains is execution risk:

1. **Maintenance divergence** — someone hand-edits the composed output and there are
   three codebases again. Mitigated by generate-don't-edit plus the build verify step
   (`BUILD.md` §6).
2. **The Lite version gate going silently inert** — `CODEBASE-FACTS.md` §7. Total loss
   of the paid half, and it passes a smoke test. Caught by assertion A4 and spike
   check S5.
3. **The namespace rename breaking a path constant** — Lite's `PATH`/`URL` resolve to
   the plugin root, Pro's to `extended/`. Collapsing them to one name sends every Pro
   require and asset URL to the wrong directory (`PATCHES.md` §P1). QA cases C12/C13.

Settled and no longer risks: Envato's no-gating rule (D-04 removes the mechanism) and
exclusivity economics (D-01 — the fee is a Phase 7 margin check that changes no code).

---

## 7. Document map

| File | What it holds |
|---|---|
| `PLAN.md` | This file — strategy and product shape |
| `CODEBASE-FACTS.md` | Verified measurements with file:line evidence |
| `ARCHITECTURE.md` | Composed layout, the mechanical patches, overlay components |
| `BUILD.md` | Build pipeline specification |
| `LICENSING.md` | Dual-provider licence + updater design |
| `MIGRATION.md` | Conflict guard and data adoption from Lite / Pro |
| `ENVATO.md` | Marketplace compliance and submission checklist |
| `THIRD-PARTY.md` | Bundled library inventory and licence obligations |
| `QA-MATRIX.md` | Verification matrix |
| `ROADMAP.md` | Phases, exit criteria, estimates |
| `TODO.md` | Live checklist — what is done and what is not |
| `DECISIONS.md` | Decision log — open and ratified |
| `CONTRIBUTING.md` | Working rules for anyone touching this |
