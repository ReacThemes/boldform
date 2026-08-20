# Envato / CodeCanyon — compliance & submission

**Everything in this file needs re-verification against Envato's current
requirements before submission.** Marketplace policy changes, and it has changed
more than usual since the ownership change. Treat this as a checklist to confirm,
not a source of truth.

---

## 0. Verify first, build assets second

Before investing in preview images, a demo site and documentation:

- [ ] Confirm CodeCanyon is **accepting new WordPress plugin submissions**
- [ ] Confirm the current author fee (single rate — all items are non-exclusive)
- [ ] Confirm current preview-image dimensions and required item fields
- [ ] Confirm the item-support policy terms

---

## 1. Exclusivity — no longer a decision

**Envato moved every item to non-exclusive.** Confirmed by the author, 2026-08-19.
There is no exclusive/non-exclusive election to make and no fee split to model: the
two-channel plan (CodeCanyon **and** wpboldform.com) is simply allowed.

> This section previously framed exclusivity as "the decision with the biggest number
> attached" and carried an indicative fee table. Both are obsolete. The table's figures
> were also unreliable — do not resurrect them; read the current author-fee schedule
> from Envato directly if you need a margin model.

Tracked as **D-01**, now superseded by the policy change rather than by a decision.

---

## 2. Licensing

- WordPress items on CodeCanyon must be **GPL** (split licence: GPL for PHP, Envato
  licence terms for non-GPL assets such as bundled imagery).
- BoldForm is already `GPL-2.0-or-later` in both plugin headers. Nothing to change.
- **Understand the consequence:** buyers may legally redistribute the PHP. This is
  normal for the marketplace and is why `LICENSING.md` gates updates and support
  rather than features.
- **Fix before submission:** `boldform-pro/composer.json` declares
  `"license": "proprietary"` while the plugin header declares GPL. Contradictory, and
  a reviewer could reasonably flag it.
- Third-party library obligations: `THIRD-PARTY.md`.

---

## 3. The no-gating rule

Items must be **fully functional without licence activation**. This directly conflicts
with Pro's current `gates_pro_content()` entitlement mechanism. Resolution in
`LICENSING.md` §4. This is a hard blocker, not a nice-to-have.

---

## 4. Technical review criteria · **WALKED 2026-08-19**

Reviewers commonly reject for the list below. Each was checked against the composed
artifact — not against the two sources separately, because composition is precisely
where a guard can go missing.

| Criterion | Result |
|---|---|
| PHP notices with `WP_DEBUG` **and** `WP_DEBUG_DISPLAY` on | ✅ **Zero** across all 7 admin screens, the front end, submission and all three exports |
| Unprefixed functions, classes, options, globals | ✅ Everything carries `boldform` / `BoldForm`; assertion A2 fails the build otherwise |
| Missing nonce / capability checks | ✅ All 26 AJAX endpoints verified — see below |
| Unescaped output, unsanitised input, unsafe SQL | ✅ Plugin Check: **0 errors in build-authored files** |
| Encoded or obfuscated code | ✅ None |
| Remote code execution / CDN-loaded code | ✅ None; every asset is served from the plugin directory |
| Undisclosed external service calls | ✅ Complete list in §5 and `THIRD-PARTY.md` §5 |
| Missing or thin documentation | ✅ `documentation/index.html` ships — self-contained, needs no connection |
| Not working on the current WordPress release | ✅ Verified on the site's current release, block **and** classic themes |
| Bundled third-party code without attribution | ✅ `THIRD-PARTY.md`, reconciled against the shipped tree |

### The AJAX audit, and why a naive sweep is misleading

A static sweep of the 26 registered endpoints flags **10** as missing a nonce or a
capability check. All ten are correct, and the reason each is correct is worth knowing
before a reviewer asks:

| Endpoint(s) | Why it looks wrong | Why it is right |
|---|---|---|
| `boldform_submit_form` | No nonce in the callback | Verified one level down, in `process_submission()`, before anything is read |
| `boldform_entry_approve` / `_reject` | Neither guard in the callback | Both in `validate_ajax_request()`, which every entry point calls first — `check_ajax_referer` **and** `current_user_can( 'manage_options' )` |
| `boldform_paypal_return` / `_cancel` | No nonce at all | A gateway redirect cannot carry one. Guarded by a per-entry nonce in the return URL (`boldform_paypal_return_{entry_id}`) plus an **expiring** pending record, so a replayed URL fails on both |
| `paypal_create_order`, `confirm_payment`, `track_view`, `save_progress` | Nonce present, no capability check | Public `nopriv` endpoints by design — a visitor is not logged in. A capability check here would break payment for every buyer |

**Zero real findings.** The lesson for the next audit: follow one level of delegation
before reporting. A sweep that stops at the callback body reports guards as missing
when they sit in the shared validator the callback calls on its first line.

### The class PHPCS cannot see

This team has had wp.org rejections for **unescaped return values** from
`add_shortcode` and `the_content` callbacks — `WordPress.Security.EscapeOutput` cannot
detect them, because it only inspects `echo`/`print`.

BoldForm registers exactly one shortcode, `[boldform]` →
`BoldForm_Shortcode::render_shortcode`, whose output passes through the renderer's own
`wp_kses` allow-list before it is returned. That allow-list is also what constrains
what a premium field may render — a known constraint, documented in the field-type
notes.

### Remaining before submission

- [ ] Re-run this walkthrough against the **final** zip, on a clean site
- [ ] Confirm on the WordPress release current at submission time

---

## 5. External services to disclose

Every outbound call must be declared in the item description and documentation:

| Service | Trigger | Notes |
|---|---|---|
| Anthropic / OpenAI / Gemini / OpenRouter | AI Form Builder | **Bring your own key.** No default key ships. |
| Stripe | Payments module | User-configured keys |
| PayPal | Payments module | User-configured keys |
| Mailchimp / Brevo / … | Integrations | User-configured keys |
| Akismet | Spam module | User-configured key |
| Google reCAPTCHA / Turnstile | Anti-spam | User-configured keys |
| themewant.com | Licence + update check | Only when a licence is entered |
| Envato API (via themewant.com) | Purchase-code verification | Never called directly by the plugin |
| ~~Appsero~~ | — | **Removed** (D-05). No telemetry SDK ships — nothing to disclose |

Cross-check this table against Lite's and Pro's `readme.txt` "External Services"
sections when assembling the item description — those are already written and audited.

---

## 6. Submission assets

- [ ] **Main files zip** — `boldform.zip`, single top-level `boldform/` directory
- [ ] **Documentation** — HTML, inside the zip and/or as a separate documentation
      file. You are ahead here: `boldform-lite/docs/user-guide.html` and
      `developer-guide.html` are already written and already unified across Lite+Pro.
      They need a reconciliation pass (versions, feature list, de-Pro-ing).
- [ ] **Live demo site** — required for WP plugin items. Needs a real, maintained
      install showing the builder and several example forms.
- [ ] **Preview image + thumbnail** — confirm current dimensions
- [ ] **Item description** — feature list, requirements, external services, changelog
- [ ] **Category + tags**
- [ ] **Item support policy** — 6 months included by default, extendable
- [ ] **Changelog** — the standalone starts fresh at 1.0.0; do not paste Lite's and
      Pro's histories in

---

## 7. Ongoing obligations after approval

- **Support**: 6 months per sale. Needs a real channel and a response cadence in place
  **before** launch, not after the first ticket.
- **Compatibility**: keep "tested up to" current with WordPress releases.
- **Comments**: the item comment thread is public and doubles as pre-sales.
- **Updates**: every Lite or Pro release that matters to buyers should be recomposed
  and pushed to both storefronts. Decide the cadence (see `ROADMAP.md` §Maintenance).

---

## 8. Own-store checklist (parallel, easier)

- [ ] New EDD download + Software Licensing item (D-06)
- [ ] Pricing tiers / site limits
- [ ] Existing Pro licence holders granted the new item (`LICENSING.md` §7)
- [ ] Product page, docs link, demo link
- [ ] Refund policy
- [ ] Deprecation notice on the old BoldForm Pro product page
