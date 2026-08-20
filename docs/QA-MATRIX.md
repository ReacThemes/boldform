# QA Matrix

Executed in Phase 6, against the **composed artifact** — never against Lite and Pro
installed separately. Composition is the whole point of failure.

Legend: ☐ not run · ✅ pass · ❌ fail · ⚠️ pass with note

---

## 1. Install & lifecycle

| # | Case | Expected | Status |
|---|---|---|---|
| L1 | Fresh install on clean site | Activates; all **7** tables created (2 Lite + 5 Pro) | ☐ |
| L2 | Activation with `WP_DEBUG` on | No notices, warnings or deprecations | ☐ |
| L3 | Deactivate | No fatal; `boldform_integration_dispatch` cleared; data preserved | ☐ |
| L4 | Reactivate | No duplicate tables; no data loss | ☐ |
| L5 | Uninstall, opt-in **off** | Tables and options survive | ☐ |
| L6 | Uninstall, opt-in **on** | All 7 tables + all `boldform_*` options gone; no orphan cron | ☐ |
| L7 | Update 1.0.0 → 1.0.1 via the updater | Applies cleanly; no data loss | ☐ |

---

## 2. Composition integrity — *the failure modes unique to this project*

| # | Case | Expected | Status |
|---|---|---|---|
| C1 | `boldform_loaded` fires and Pro boots | All 21 feature modules instantiated | ☐ |
| C2 | **Version gate** | `boldform_pro_lite_is_compatible()` returns true | ☐ |
| C3 | Only one plugin row on the Plugins page | Single entry, correct name/version/author | ☐ |
| C4 | Plugin action links render | `plugin_basename()` resolved to the standalone | ☐ |
| C5 | Asset URLs resolve | No 404s from `BOLDFORM_LITE_URL` / `BOLDFORM_PRO_URL` | ☐ |
| C6 | Text domain | All strings load from `boldform.mo`; no untranslated leakage | ☐ |
| C7 | Build manifest present and accurate | Both source SHAs match what was composed | ☐ |
| C8 | No Appsero consent notice appears | P5 applied | ☐ |
| C9 | `boldform_form_output` priority ladder intact (4·5·6·10·20·30) | Payments, save-resume, multi-page and conversational all land on the right screen | ☐ |
| C10 | Activation on a **single** site creates tables | The multisite-only safety net does not cover this (`CODEBASE-FACTS.md` §6) | ☐ |
| C11 | Zero `boldform-lite` / `boldform-pro` identifiers remain | D-11 residual count = 0 | ☐ |
| C12 | `BOLDFORM_PATH` and the Pro module path resolve to **different** directories | The most dangerous line in the rename (`PATCHES.md` §P1) | ☐ |
| C13 | Every Pro `require` and asset URL resolves | Consequence of C12 | ☐ |
| C14 | 13 legacy hook names still fire alongside the new ones | P4b | ☐ |
| C15 | Legacy CSS classes still emitted on rendered forms | P4c | ☐ |

> C2 is the highest-severity case in this matrix. Its failure mode is **silent**:
> forms list, the builder opens, and only the paid half is missing.

---

## 3. Conflict & migration

| # | Case | Expected | Status |
|---|---|---|---|
| M1 | Standalone active, then activate wp.org Lite | Notice shown, **no fatal**, one-click recovery works | ☐ |
| M2 | Lite active, then activate standalone | Same | ☐ |
| M3 | Lite + Pro active, then activate standalone | Same | ☐ |
| M4 | Lite (with data) → standalone | Form count, entry count, all settings identical before/after | ☐ |
| M5 | Lite + Pro (with data) → standalone | Plus module toggles, entry notes, transactions, saved progress | ☐ |
| M6 | Existing Pro licence key on the standalone | Recognised without re-entry (`LICENSING.md` §7) | ☐ |

---

## 4. Licensing

| # | Case | Expected | Status |
|---|---|---|---|
| K1 | Unlicensed | **Every feature works.** No update check. Dismissible notice. | ☐ |
| K2 | Valid EDD key | State `active`; update check succeeds | ☐ |
| K3 | Valid Envato purchase code | State `active`; update check succeeds | ☐ |
| K4 | Invalid credential | Clear error; **no feature loss** | ☐ |
| K5 | Expired | Features work; updates stop; renewal notice | ☐ |
| K6 | Licence server unreachable | **Fails open** — previous state retained, no lockout | ☐ |
| K7 | Deactivate licence | Activation freed server-side | ☐ |
| K8 | Envato personal token | **Never present in the shipped zip** | ☐ |

---

## 5. Feature sweep

Every feature must be exercised at least once on the composed build. A feature that
worked as Lite+Pro can still fail composed — asset paths, text domains and hook
ordering all moved.

**Core:** builder drag/drop · every field type · conditional logic · form settings ·
shortcode · block · Elementor widget · front-end submission · validation · email
notification · SMTP · entries list · entry detail · export CSV · templates ·
AI Form Builder · integrations (Mailchimp, Brevo) · anti-spam (reCAPTCHA / Turnstile /
Akismet) · CF7 migrator · conversational mode

**Pro modules (28):** multi-page · payments (Stripe, PayPal, **multi-gateway**) ·
calculation · signature · repeater · image choice · colour picker · advanced fields ·
hidden field · analytics · auto-populate · webhooks · entry editing · entry notes ·
entry approval · entry limit · entry import · entry export (Excel, **PDF**) ·
save & resume · draft autosave · scheduling · form locking · custom confirmation ·
custom email · conditional email routing · PDF attachment · Akismet · integrations

**Highest-risk items to test first:** multi-gateway payments (newest code, depends on
two Lite filters), PDF/Excel export (the only `vendor/` consumers — a dropped
autoload is a fatal), and the block/Elementor renderers (the only asset-path-sensitive
paths).

---

## 6. Environment

| # | Case | Status |
|---|---|---|
| E1 | PHP 7.4 (declared floor) | ☐ |
| E2 | PHP 8.1 | ☐ |
| E3 | PHP 8.3 | ☐ |
| E4 | Current WordPress release | ☐ |
| E5 | Minimum WordPress (6.5 — Pro's floor, higher than Lite's 6.3) | ☐ |
| E6 | Block theme (FSE) | ☐ |
| E7 | Classic theme | ☐ |
| E8 | Multisite, network-activated | ☐ |
| E9 | Multisite, per-site activated | ☐ |
| E10 | `WP_DEBUG` + `WP_DEBUG_DISPLAY` + `SCRIPT_DEBUG` all on, full journey | ☐ |

> **E6 is not optional.** Render-time `wp_localize_script` silently drops on FSE
> themes — it has already bitten the Stripe card element in this codebase. Any
> composed-build regression in enqueue timing surfaces here first.

---

## 7. Compliance gates

| # | Case | Status |
|---|---|---|
| P1 | Plugin Check on the composed zip — zero findings in BoldForm's own code | ☐ |
| P2 | `php -l` clean across every PHP file | ☐ |
| P3 | Security audit: every entry point, on the composed tree | ☐ |
| P4 | Escaped **return values** from shortcode / `the_content` callbacks (the class PHPCS cannot see) | ☐ |
| P5 | No CDN or remote asset loads | ☐ |
| P6 | Every external service disclosed (`ENVATO.md` §5) | ☐ |
| P7 | All third-party `LICENSE` files present in `vendor/` | ☐ |
| P8 | Zero upgrade prompts / "Lite" / "Pro" in visible text | ☐ |

---

## 8. Method notes

- Verify against the **real rendered page**, not a hand-built harness. A harness can
  pass for reasons the real page does not share — real enqueue order, real CSS set,
  real wp-admin stylesheet collisions.
- `wp eval-file` runs inside a function scope — use `$GLOBALS['x']`, never `global $x`.
- Lite caches the form row per request; insert a **new form per case** when probing
  settings.
- wp-cli on this Local site needs the socket override:
  `php -d mysqli.default_socket="…/Local/run/QVop3Rrtd/mysql/mysqld.sock" /usr/local/bin/wp`
