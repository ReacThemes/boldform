# Migration, Conflict Guard & Uninstall

---

## 1. The headline: migration is nearly free — do not spend it

BoldForm Pro already writes into the same `{prefix}boldform_*` namespace as Lite, and
their option keys do not collide (`CODEBASE-FACTS.md` §4).

**All seven tables are already named `boldform_*` with no lite/pro infix**, and the
form-layout JSON is unchanged. So the bulk of a user's data — every form, every entry,
every payment transaction, note and saved draft — is adopted with **zero migration
code**, just by activating the standalone.

What D-11 does change is **18 option keys**, which are persisted and must be carried
across. That is a bounded, one-shot migration map (§7), not a schema rewrite — which
is the difference between a day's work and a fortnight's.

Superseded note: an earlier draft (D-03) proposed keeping every internal name
byte-identical to avoid any migration at all. D-11 overruled it — nothing named "Lite"
or "Pro" ships. The table-naming accident is what keeps the cost low anyway.

---

## 2. Conflict guard (mandatory)

A site running wp.org BoldForm Lite **and** the standalone will fatal on redeclared
classes — `BoldForm_Lite_Admin`, `boldform_lite()`, every constant.

This *will* happen: the natural buyer journey is "try the free one, then buy".

### Behaviour

On the standalone's `boldform.php`, **before any require**:

```
if ( boldform-lite/boldform-lite.php is active  OR  boldform-extended/extended.php is active ) {
    → do not load anything else
    → show an admin notice
    → offer a one-click "Deactivate BoldForm Lite and continue" action
    → never fatal, never white-screen
}
```

### Requirements

- Detection uses `is_plugin_active()` on the **path**, not a class check — the check
  must run before either plugin's classes could load, and folder names may be renamed
  by the user.
- Cover the network-active case on multisite.
- The deactivate action must be nonce-guarded and capability-guarded
  (`activate_plugins`).
- The notice must state plainly: *your forms and entries are safe, the standalone
  contains everything the free version had.* Fear of data loss is the reason people
  leave the old plugin installed.
- Also guard the reverse direction (standalone active, user activates Lite from
  wp.org). WordPress will not consult the standalone before activating Lite, so this
  is caught on the next page load — the guard must be robust to *both* being active
  at the moment it runs.

### Recommended, not required

A `Requires Plugins`-style *negative* check does not exist in WordPress. Do not try to
prevent the install; handle the collision gracefully instead.

---

## 3. Upgrade paths to support

| From | To | Path |
|---|---|---|
| Nothing | Standalone | Normal install. Activator creates all tables. |
| Lite only (wp.org) | Standalone | Deactivate Lite → activate standalone. Data adopted as-is. Pro tables created on activation. |
| Lite + Pro | Standalone | Deactivate both → activate standalone. Everything adopted. Licence: see `LICENSING.md` §7. |
| Standalone | Lite only (downgrade) | **Lossy and unsupported.** Pro-typed fields will not render. Document it; do not build for it. |

**Do not attempt to auto-deactivate Lite from the standalone's activation hook.**
Deactivating a plugin mid-activation of another is fragile. Let the conflict guard
handle it on the next request, with the user in control.

---

## 4. Uninstall

Both plugins ship an `uninstall.php` and both honour an opt-in flag
(`boldform_pro_uninstall_data` on the Pro side; Lite has its equivalent in
`boldform_lite_settings`).

The standalone needs **one merged** `uninstall.php` that:

- Drops all seven tables (2 Lite + 5 Pro) only when the user opted in
- Deletes all `boldform_*` options
- Clears scheduled hooks — at minimum `boldform_integration_dispatch`
  (`boldform-lite/boldform-lite.php:57`)
- Handles multisite (iterate sites)
- Defaults to **preserving** data. Destructive default on uninstall is how you get a
  refund request that also involves a lawyer.

---

## 5. Deactivation

Lite clears `boldform_integration_dispatch` on deactivate and preserves user data
(`boldform_lite_deactivate()`). Pro registers no deactivation hook. The composed
plugin should carry a single deactivation handler doing the union of both — currently
just the cron clear, plus any Pro-scheduled events found during Phase 1.

---

## 7. Option-key migration map (D-11)

Eighteen keys carry a `lite`/`pro` infix and must be renamed on adoption. Run once, on
activation, guarded by a one-shot marker option.

**Lite (6)**

| Old | New |
|---|---|
| `boldform_lite_settings` | `boldform_settings` |
| `boldform_lite_db_version` | `boldform_db_version` |
| `boldform_lite_autoload_migrated` | `boldform_autoload_migrated` |
| `boldform_lite_ai_provider` | `boldform_ai_provider` |
| `boldform_lite_ai_api_keys` | `boldform_ai_api_keys` |
| `boldform_lite_ai_models` | `boldform_ai_models` |

**Pro (12)**

| Old | New |
|---|---|
| `boldform_pro_modules` | `boldform_modules` |
| `boldform_pro_module_*` (legacy per-module) | folded into `boldform_modules` — Pro already migrates these |
| `boldform_pro_db_version` | `boldform_db_version_modules` |
| `boldform_pro_akismet_key` | `boldform_akismet_key` |
| `boldform_pro_payment_settings` | `boldform_payment_settings` |
| `boldform_pro_uninstall_data` | `boldform_uninstall_data` |
| `boldform_pro_save_resume_db` | `boldform_save_resume_db` |
| `boldform_pro_license_key` | `boldform_license_key` |
| `boldform_pro_license_status` | `boldform_license_status` |
| `boldform_pro_license_data` | `boldform_license_data` |
| `boldform_pro_license_activated` | `boldform_license_activated` |
| `boldform_pro_license_backfilled` | `boldform_license_backfilled` |

**Rules**

- **Copy, then delete** — never delete first. A half-run migration must leave the site
  working on the old keys.
- Preserve the autoload flag per key. `boldform_lite_settings` is deliberately
  **not autoloaded** (it holds the SMTP password and captcha secrets) — recreating it
  autoloaded would leak secrets into every page load.
- `boldform_paypal_pending_*` is transient-style per-payment state. Leave it; it
  expires on its own.
- Multisite: run per site.
- The marker option makes it idempotent — safe to re-run, and it costs one autoloaded
  read per boot thereafter.

---

## 6. Verification (belongs in `QA-MATRIX.md`)

- Fresh install → all 7 tables exist
- Lite-with-data → standalone: form count, entry count, settings values all identical
  before and after
- Lite+Pro-with-data → standalone: plus module toggles, entry notes, transactions
- Both active simultaneously → notice shown, **no fatal**, one-click recovery works
- Uninstall with opt-in off → tables survive
- Uninstall with opt-in on → tables and options gone, no orphan cron
- **Option migration:** all 18 keys carried across, values identical, and
  `boldform_settings` still **not autoloaded**
- **Legacy CSS classes still emitted** (P4c) — a form styled with custom
  `.boldform-lite-form` CSS looks unchanged after migrating
- **Legacy hooks still fire** (P4b) — a site hooking `boldform_lite_admin_email_to`
  still receives it
- All of the above on multisite, network-activated


---

## 8. How the migration was actually implemented · 2026-08-19

§7 lists 18 option keys. **The implementation does not use that list.**

`standalone/class-boldform-migrator.php` scans the options table for the two old
prefixes and applies the same rewrite the build applies to the code. Two reasons the
list was the wrong shape:

1. It cannot express `boldform_pro_module_{key}` — one option per feature module, so
   the real key set depends on which modules exist.
2. It goes stale the moment either source adds an option, and the failure is silent:
   the site upgrades and one setting is quietly missing.

The scan cannot drift from the rename, because it uses the same prefix map. §7 remains
useful as the expected result to check a migration against.

**Behaviour, as built:**

- **Copy, never move.** The old keys are left in place. Deleting them would strand
  anyone who reverts to the two-plugin build after hitting a problem — the exact
  moment they can least afford to lose their licence key and gateway credentials.
- **Never overwrite.** If BoldForm already holds a value for a key, the site has been
  configured since upgrading and that configuration wins.
- **Autoload preserved per key**, read from the row rather than defaulted. The settings
  option deliberately does not autoload: it holds the SMTP password and the captcha
  secret keys, and autoloading it would put them in the object cache on every request,
  front-end ones included.
- **Runs per site on multisite**, each with its own marker.
- **Runs on activation *and* once on the first admin request.** Uploading a new zip
  over an active plugin does not always fire the activation hook, and without the
  fallback the site would look wiped.
- Fires `boldform_migrated_from_split` with the number of keys copied.

Verified: the composed plugin picked up this environment's existing licence state and
settings from the two-plugin install on first activation.
