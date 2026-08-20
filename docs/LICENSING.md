> # SUPERSEDED — 2026-08-19
>
> **BoldForm ships no licence-activation system.** See `DECISIONS.md` D-17.
>
> Everything below describes the EDD + Envato dual-channel licensing that was
> built and then removed: the key shapes, the response contract, the verifier
> endpoint. None of it exists in the product. It is kept only as the record of
> what was tried and why it was dropped — do not implement against it.

---

# Licensing & Updates — design

Two storefronts, two credential types, **one artifact and one update endpoint**.

---

## 1. Licence state model

Provider-agnostic. The rest of the plugin only ever asks the manager, never a provider.

| State | Meaning | Effect |
|---|---|---|
| `unlicensed` | No credential entered | Plugin **fully functional**. Update check disabled. Dismissible notice. |
| `active` | Verified credential | Updates enabled. Support eligible. |
| `expired` | Was valid, support period lapsed | Plugin **fully functional**. Updates stop at the last covered version. Renewal notice. |
| `invalid` | Rejected credential | Same as `unlicensed`, plus an error on the licence screen. |

**Note what is absent: no state disables a feature.** See §4.

---

## 2. Provider — EDD Software Licensing (own store)

Already built and shipping in Pro 1.1.5. Reuse it.

| | |
|---|---|
| Store | `https://themewant.com` (EDD + Software Licensing) |
| Item | `BOLDFORM_PRO_ITEM_ID` = 11932 — **a new item ID is needed for the standalone** |
| Updater | `boldform-pro/licenses/EDD_SL_Plugin_Updater.php` |
| Manager | `boldform-pro/includes/class-boldform-pro-license.php` |
| Credential | Licence key, activated per-site over AJAX |

Work required: point at a new item ID, rename the option keys into the standalone's
namespace, and strip the entitlement-gating call path (§4).

---

## 3. Provider — Envato purchase code · **IMPLEMENTED**

`standalone/class-boldform-envato-license.php`, routed in by patch P11.

### Why it is a separate provider at all

An Envato purchase code can only be verified by asking Envato's API with a **personal
token** — a secret that grants access to the author's entire account, including sales
figures and buyer details. It can never ship inside the plugin: anything in a
distributed zip is readable by everyone who bought it, and this token is not revocable
per customer.

So the plugin asks an endpoint the vendor controls, that endpoint holds the token, and
Envato only ever sees a request from the vendor's own server.

### How it routes

Routing happens at `request()` — the single point where the licence class talks to a
server — and is decided by the **shape of the key**, not by asking the buyer:

| Storefront | Key shape | Goes to |
|---|---|---|
| Own store | 32 hex characters, no separators | `BOLDFORM_EXT_STORE_URL` (EDD) |
| Envato | UUID, `8-4-4-4-12` | `BOLDFORM_ENVATO_VERIFY_URL` |

The two cannot be confused. Asking the buyer which kind they hold would be worse —
most do not know, and a wrong answer sends a valid code to the wrong verifier and
reports it as invalid.

The provider answers in the **store's response shape**, so status, entitlement, the
sticky activation flag, the settings screen and the updater all work on an Envato
licence without knowing one exists.

### Endpoint contract — what the vendor must implement

`BOLDFORM_ENVATO_VERIFY_URL` defaults to
`https://themewant.com/wp-json/boldform/v1/envato/verify` and is overridable via
`wp-config.php`, so a staging site can point at a staging verifier.

**Request** — `POST`, form-encoded:

| Field | Value |
|---|---|
| `action` | `activate` · `deactivate` · `check` |
| `code` | the purchase code |
| `url` | `home_url()` of the site activating |
| `item` | `boldform` |
| `version` | the plugin version |

**Response** — JSON. Only four fields are read:

```jsonc
{
  "success": true,
  "license": "valid",       // valid | invalid | expired | site_inactive | no_activations_left | disabled
  "expires": "lifetime",    // or "YYYY-MM-DD"
  "error":   "…"            // optional, shown to the admin verbatim
}
```

Anything outside that `license` list is coerced to `invalid` by `normalise()`.
Downstream code grants entitlement on `valid`, and a typo in the endpoint's payload
must not be able to become an entitlement.

### What the endpoint has to do

1. **Verify the code with Envato**, server-side:
   `GET https://api.envato.com/v3/market/author/sale?code={code}`
   with `Authorization: Bearer {personal token}`. A 404 means no such sale — return
   `invalid`.
2. **Confirm the sale is for BoldForm**, not another of the author's items. The
   response carries the item id; compare it. Without this check, a purchase code for
   *any* item by the same author unlocks BoldForm.
3. **Track activations per code**, keyed by `url`, and enforce the site limit — Envato
   does not do this. `activate` on a code already at its limit returns
   `no_activations_left`; `deactivate` releases the seat.
4. **Return `expires`** from the sale's `supported_until`, or `lifetime`. Envato
   support periods end; the licence itself does not, which is why an expired support
   period must return `expired` and never `invalid`.

> **Deliberately not in this repository.** The endpoint is vendor infrastructure that
> holds a secret. Keeping it out of a repo that produces a distributed zip removes any
> path by which the token reaches a customer's disk.

### Failure behaviour

Every failure path returns a `WP_Error` with a message written for a site owner, not a
developer: an unreachable endpoint, a non-200, and unparseable JSON are three distinct
messages. An unconfigured endpoint (`BOLDFORM_ENVATO_VERIFY_URL` empty) says so rather
than silently reporting a valid code as invalid.

**None of this gates a feature.** Verified at runtime: gating stays off with a valid
licence, with no licence, and with the licence options deleted outright.

---

## 4. ⚠️ Envato's no-gating rule — the policy collision

> Envato requires marketplace items to be **fully functional without licence
> activation**. Crippling the item behind a purchase-code check is not permitted.

BoldForm Pro currently does the opposite. `boldform-pro/includes/class-boldform-pro.php:383`:

```php
public function gates_pro_content() {
    return ! $this->license->is_entitled();
}
```

`register_hooks()` reads that **once at boot** and decides there and then whether every
module registers at all.

**Decision (D-04, proposed): make the entitlement gate inert in the standalone, in
both channels.**

Rationale for both rather than Envato-only:

- One artifact, one behaviour. Two builds that differ in feature gating is exactly
  the divergence `BUILD.md` §7 forbids.
- The gate is not what protects revenue. The plugin is GPL; the honest lever is
  **updates and support**, which the state model above already gates.
- Less code, fewer states to test, fewer support tickets of the form
  "my forms stopped working".

Property to preserve while removing it: `boldform_allowed_field_types` is registered
**unconditionally** regardless of licence state, so re-saving a form never strips a
placed field (`class-boldform-pro.php:388-399`). Whatever replaces the gate must keep
that true.

---

## 5. Updates — one endpoint

Both providers resolve to the same update check on themewant.com. The request carries
whichever credential the site has; the server decides eligibility.

```
site ──▶ themewant.com update endpoint
           credential: { type: "edd", key } | { type: "envato", code }
           ◀── package URL + version, or 304
```

Why not the Envato Market plugin for Envato buyers: it requires the buyer to install a
second plugin and generate an API token, most never do, and it would give you two
update paths to support. One endpoint that understands two credential types is less
work and a better buyer experience.

**Unlicensed sites get no update check at all** — not a broken one. Show the version
and a "connect your licence to receive updates" link.

---

## 6. Licence screen UX

One admin screen, one field, provider auto-detected:

- Input accepts either an EDD key or an Envato purchase code. A purchase code is a
  UUID (`8-4-4-4-12`); anything else is tried as an EDD key. Do not make the buyer
  choose a radio button for a distinction they do not have language for.
- Show: state, source (Store / Envato), supported-until date, site activation count.
- Deactivate button that frees the activation.
- Copy must never imply features are withheld — the value proposition is
  **updates and support**.

---

## 7. Migration of existing Pro licence holders

Pro holders already have an EDD key for item 11932. On the standalone they should not
have to re-enter anything.

Options, in order of preference:

1. Server-side: grant every 11932 licence entitlement on the new standalone item.
   The key the customer already has keeps working. Zero plugin code.
2. Plugin-side: on adoption (`MIGRATION.md`), read Pro's stored key and re-verify it
   against the new item.

Prefer (1). It is a store configuration change, not code, and it cannot regress.

---

## 8. Open items

- New EDD item ID for the standalone — **D-06**
- Envato item ID (only known after the item is approved)
- Renewal / support-extension pricing on both channels
- Whether unlicensed sites see a dismissible or persistent notice (lean dismissible —
  a persistent nag on a paid product reads as adware)
