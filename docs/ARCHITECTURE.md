# Architecture — composed standalone

Read `CODEBASE-FACTS.md` first; this file assumes its findings.

---

## 1. Composed layout

As built. Everything outside `.compose/`, `docs/` and `build/` is generated.

```
boldform/                          ← plugin slug, text domain "boldform"
├── boldform.php                   ← OVERLAY bootstrap. The only file with a plugin header
├── core.php                       ← the core bootstrap, header stripped
├── admin/  assets/  blocks/  includes/  public/     ← the core half
├── extended/
│   ├── extended.php               ← the extended bootstrap, header stripped
│   ├── admin/  assets/  includes/  modules/  licenses/
│   └── vendor/                    ← dompdf, openspout, … (~12 MB, copied from the checkout)
├── standalone/                    ← OVERLAY: the only genuinely new PHP
│   ├── class-boldform-conflict-guard.php
│   ├── class-boldform-migrator.php
│   ├── uninstall-core.php         ← the core's uninstall routine, relocated
│   └── build-manifest.php         ← which commits this build came from
├── languages/boldform.pot         ← regenerated from the composed tree (1,734 strings)
├── uninstall.php                  ← OVERLAY: runs both halves' routines
├── readme.txt                     ← OVERLAY
├── .compose/                      ← the build. Never shipped
├── docs/                          ← these documents. Never shipped
└── build/                         ← packaging output. Generated
```

**Why the core at root and the extended half under `extended/`:** both define their
own PATH constants from `plugin_dir_path( __FILE__ )`, so each resolves correctly
wherever its file sits. Keeping the core at root leaves `assets/`, `blocks/` and every
asset URL structurally identical to the free plugin's, which means near-zero risk to
enqueue paths, block registration and the builder — the highest-traffic code here.
Verified: 54 of 54 registered assets resolve on disk.

**The two PATH pairs are never collapsed.** `BOLDFORM_PATH` is the plugin root;
`BOLDFORM_EXT_PATH` is `extended/`. One shared constant would send every module
`require()` and every module asset URL to the wrong directory. D-13's separate `EXT`
prefix makes that impossible by construction.

---

## 2. Boot sequence

```
WordPress loads boldform/boldform.php
  │
  ├─ 1. Conflict guard — is the free plugin or its add-on active? → stand down
  ├─ 2. Pre-define identity constants, BEFORE any require:
  │       BOLDFORM_FILE      = BOLDFORM_EXT_FILE = __FILE__   (this bootstrap)
  │       BOLDFORM_VERSION   = BOLDFORM_EXT_VERSION = <product version>
  │       BOLDFORM_PATH / _URL          → plugin root
  │       BOLDFORM_EXT_PATH / _URL      → extended/
  │       BOLDFORM_EXT_STORE_URL / _ITEM_ID / _ITEM_NAME
  ├─ 3. require core.php              → registers activation hook, defines core services
  ├─ 4. require extended/extended.php → registers add_action( 'boldform_loaded', … )
  ├─ 5. load_plugin_textdomain( 'boldform' ) on init
  └─ 6. register_activation_hook → the option migrator
       │
       └─ plugins_loaded/10 → core boots → fires boldform_loaded → extended boots
```

**Steps 3 and 4 must be in that order.** The extended half boots from a file-scope
`add_action( 'boldform_loaded', … )`, and file-scope registration runs at include time
— before `plugins_loaded`, which is when the core fires that action from inside its
own boot. Reversing these two lines breaks the product.

**Step 2 must precede both.** WordPress knows exactly one plugin file here, and
`register_activation_hook()` only fires for the file it considers the plugin. Without
the pre-definitions, both halves bind activation to a sub-file, the hook never fires,
and no database table is ever created — on a plugin that activates cleanly.

Verified at runtime: `boldform_loaded` fires exactly once, all 7 tables are created,
21 feature modules register.

---

## 3. The mechanical patches

**`PATCHES.md` is the narrative; `.compose/patches/patch-map.json` is authoritative**
— it carries the exact source string, the expected match count and a `why` for each of
the 22 patches. Anything not patched is copied byte-for-byte.

| Group | n | Effect |
|---|---|---|
| P1 | 8 | Guard the identity constants so the bootstrap's definitions win |
| P2 | 2 | Remove the dependency gate and its admin notice entirely |
| P3 | 2 | Strip both sub-plugin headers |
| P4 | 2 | Move the text-domain load; delete the legacy output alias |
| P5 | 2 | Remove the telemetry SDK |
| P6 | 1 | Direct-access guard on the relocated uninstall routine |
| P7 | 2 | Remove the upsell surface |
| P8 | 1 | Ungate every feature from the licence |
| P9 | 2 | Stop the updater advertising the old add-on |

The **namespace rename is separate** — a pattern pass over well-formed identifiers
(27 overrides, 19 mechanical rules, ~5,900 sites, 174 filenames), asserted on residual
count rather than on match counts, so an upstream refactor cannot break it.

---

## 4. Version numbering

Three numbers exist and must not be confused:

| Number | Meaning | Where |
|---|---|---|
| **Standalone version** | What the buyer and the marketplace see. Starts at `1.0.0`. | `boldform.php` header, `readme.txt`, updater |
| **Lite source tag** | Which Lite commit was composed in. Satisfies the Pro gate. | `BOLDFORM_LITE_VERSION` |
| **Pro source tag** | Which Pro commit was composed in. | `BOLDFORM_PRO_VERSION` |

The build records all three in a generated `standalone/build-manifest.php` (source
repo + commit SHA + tag for each half). Support can then ask a customer for one
number and know exactly what they are running.

---

## 5. De-brand / de-upsell pass

Candidate list: 12 files, 369 raw matches (`CODEBASE-FACTS.md` §9).

Three categories, handled differently:

| Category | Handling |
|---|---|
| **Locked teasers** (integrations page, export formats) | **Self-resolving.** `$is_locked` requires a static Pro-only entry with `locked` set; with Pro present the real registration wins. Verify, don't patch. |
| **Standalone upsell UI** (banners, "Upgrade" buttons, comparison tables, store links) | Removed. Prefer removing at the *source* by wrapping them in a filter Lite already owns, so the patch is a one-line filter in the overlay rather than a diff against 12 files. |
| **Copy strings** ("premium", "Unlock", "add-on") | Reworded in place. Needs a human pass. |

> **A leftover "Upgrade to Pro" button in a plugin someone paid for is an instant
> 1-star review.** Grep produces the candidate list; a screen-by-screen walkthrough
> of every admin page is what actually finds them. Budget for the walkthrough.

Screens to walk: Forms list, Builder (all panels + all field settings), Entries,
Entry detail, Settings (all tabs), Integrations, Tools / Import / Export,
AI Builder, Templates, plugin row on the Plugins page, and every admin notice.

---

## 6. Overlay components (the genuinely new code)

Six files. Copied last so they win, and **excluded from the rename pass** — they are
authored in the final namespace, and two of them must still be able to name the old
plugins.

| Component | Responsibility | Status |
|---|---|---|
| `boldform.php` | Header, identity constants, conflict-guard call, ordered requires, text domain, migrator registration | ✅ |
| `standalone/class-boldform-conflict-guard.php` | Detect the two-plugin build, deactivate self, explain | ✅ |
| `standalone/class-boldform-migrator.php` | Re-key stored options by scanning, preserving autoload per key | ✅ |
| `uninstall.php` | Run both halves' routines, extended first | ✅ |
| `readme.txt` | Plugin metadata and changelog | ✅ |
| `standalone/build-manifest.php` | Generated provenance record | ✅ |
| Envato licence provider | Purchase-code verification | ☐ `LICENSING.md` §3 |

The licence manager, EDD provider and updater were **not** written: the extended half
already has all three, and they now serve the whole plugin unchanged. The only
patching they needed was the store-item placeholder (P9).

Because the rename skips the overlay, the guard and the migrator carry
`compose:allow-legacy-name` markers on the lines that name the old plugins. Without
them the rename would rewrite the guard's detection strings into this plugin's own
path — and the guard would match itself and deactivate BoldForm on every activation.

---

## 7. Frozen surfaces

These cannot change without breaking content customers have already published:

- Shortcode `[boldform id=N]`
- Block name `boldform/form`
- Form layout JSON shape (`rows → columns → fields`)
- Every table name and option key (`CODEBASE-FACTS.md` §4)
- The hook surface, and the `boldform_form_output` priority ladder (4·5·6·10·20·30)
- Table names and the form layout JSON shape

**Two surfaces deliberately break, and both belong in the changelog:**

- **CSS classes are renamed outright** (D-14). A site migrating from the free plugin
  with custom CSS against `.boldform-lite-*` loses that styling — ~1,440 class sites,
  `boldform-lite-form` alone appearing 654 times.
- **`boldform_lite_form_output` is deleted, not renamed** (D-15). It was a deprecated
  alias nested inside `boldform_form_output` at the same call site; renaming it would
  have run all 14 listeners twice. Third parties should use `boldform_form_output`.

Option keys are renamed too, but that is not a break — the migrator carries them over
on activation (`MIGRATION.md`).

---

## 8. Multisite

Lite's activator already branches on `is_plugin_active_for_network()`
(`class-boldform-lite-activator.php:60`). The composed plugin inherits that. Network
activation must be in the QA matrix (`QA-MATRIX.md`) because activation now runs
through a bootstrap that did not exist when that code was written.
