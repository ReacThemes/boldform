# Build Pipeline

**Implemented.** This describes what `.compose/bin/compose.mjs` actually does, verified
against Lite `b03b408` (1.1.8) and Pro `3a50725` (1.1.5).

---

## 1. Where things live

The plugin and its build tooling share one directory, because the composed plugin has
to *be* the directory WordPress activates — anything else means testing a staged copy
rather than the artifact.

```
wp-content/plugins/boldform/
├── .compose/                 ← the tooling. Never shipped.
│   ├── bin/compose.mjs         the build
│   ├── bin/verify.mjs          the anti-divergence check
│   ├── bin/lib/rename.mjs      P4, the namespace pass
│   ├── bin/lib/patch.mjs       counted literal patches
│   ├── bin/lib/assert.mjs      A1–A17
│   ├── overlay/                hand-written files (see §6)
│   ├── patches/patch-map.json  22 counted patches
│   └── sources.json            which commits this build composes
├── docs/                     ← these documents. Never shipped.
├── build/                    ← packaging output (`--zip`). Generated, gitignored.
└── everything else           ← GENERATED. Never hand-edit. Gitignored.
```

`.gitignore` lists every generated path, so `git status` shows only the tooling, the
overlay and the docs. There is **no copy of Lite or Pro here** — sources are read out
of their own repositories at their pinned commits.

Commands, run from the plugin root:

```bash
npm --prefix .compose run compose   # build in place
npm --prefix .compose run zip       # build, then package to build/boldform.zip
npm --prefix .compose run verify    # prove the tree matches its sources
```

---

## 2. Inputs — `sources.json`

```jsonc
{
  "lite": { "repo": "../../boldform-lite", "ref": "b03b408", "tag": "v1.1.8", "version": "1.1.8" },
  "pro":  { "repo": "../../boldform-pro",  "ref": "3a50725", "tag": "v1.1.5", "version": "1.1.5",
            "worktreeDirs": [ "vendor" ] },
  "product": { "slug": "boldform", "name": "BoldForm", "textdomain": "boldform", "version": "1.0.0" }
}
```

Sources are read with `git archive <sha>`, so a **dirty checkout cannot leak
uncommitted work into a release** — the build sees the commit, never the working tree.

### Two things the pinned commit cannot supply

Both were discovered during implementation and both are handled explicitly:

1. **`package.json` is `export-ignore`d** in both sources' `.gitattributes`, so it is
   absent from the archive — yet its `files` array is the ship-list the build selects
   by. It is read with `git show <sha>:package.json` instead, which keeps the selection
   pinned to the same commit as the code it selects.

2. **Pro's `vendor/` is gitignored and its `composer.lock` is not committed.** Neither
   the archive nor a `composer install` can reproduce it byte-for-byte from the pinned
   commit. It is copied from the checkout, declared in `worktreeDirs`, and the build
   prints a warning saying so. Without it, PDF and Excel export fatal at runtime.

   > **Worth fixing upstream.** Committing `composer.lock` in the Pro repository would
   > make the whole build reproducible from git alone. Until then, a release cut on a
   > machine with a different `composer install` behind it is not byte-identical.

---

## 3. Stages

| # | Stage | What happens |
|---|---|---|
| 1 | **Fetch** | `git archive` both sources at their pinned SHAs; resolve and report the full SHA; copy `worktreeDirs`. |
| 2 | **Clear** | Delete every previously generated path, so a removed source file cannot linger. |
| 3 | **Select & place** | Copy only what each source's `files` array lists. Core → root, extended → `extended/`, overlay → last (so it wins). Filenames are renamed by the same rules as file contents. |
| 4 | **Patch** | 22 counted patches. A count mismatch **fails the build**. |
| 5 | **Rename** | The namespace pass, ~5,900 identifier sites. |
| 6 | **Manifest + POT** | `standalone/build-manifest.php`; regenerate `languages/boldform.pot`. |
| 7 | **Assert** | A1–A17. Any failure aborts before packaging. |
| 8 | **Package** | `--zip` only: stage into `build/boldform/`, zip, verify one top-level directory. |

### Filenames are renamed too

174 source files carry the old namespace in their **name**
(`class-boldform-lite-admin.php`), and the `require` strings inside them are rewritten
by the rename pass — so the filenames have to move with them or every include breaks.
Two are special-cased, because both would otherwise land on `boldform.php`, which is
the main plugin file:

| Source | Composed |
|---|---|
| `boldform-lite.php` | `core.php` |
| `boldform-pro.php` | `extended/extended.php` |
| `uninstall.php` (core) | `standalone/uninstall-core.php` |

The third is not a name collision but a behaviour one: WordPress invokes only the
plugin root's `uninstall.php`, and both halves ship one. The overlay's root routine
runs them in turn — extended first, because it drops the columns it added to the
core's entries table and that has to happen while the table still exists.

---

## 4. Patch format

Patches are declarative and **counted**:

```jsonc
{
  "id": "P8-ungate-features",
  "why": "…",                                  // required: why this is not optional
  "file": "extended/includes/class-boldform.php",
  "type": "replace",                           // or "regex", for multi-line targets
  "find": "\tpublic function gates_pro_content() {\n\t\treturn ! $this->license->is_entitled();\n\t}",
  "replace": "…",
  "expect": 1
}
```

**Why the count matters:** when a source releases next, a refactor may move or
duplicate a target line. A silently zero-matching patch is exactly how the licence
ungating, or the dependency gate, would come undone with nobody noticing. The count
turns that into a build error.

Paths are **post-placement** (`extended/…`, `core.php`); `find` strings are
**pre-rename**, matching the source exactly as committed.

---

## 5. Assertions

Every one guards a failure that is *silent in production*. That is the selection
criterion — a build that will not activate announces itself; a build whose feature
modules quietly never register ships and reaches customers.

| # | Assertion | Guards against |
|---|---|---|
| A1 | Exactly one `Plugin Name:` header, in `boldform.php` | Triple listing on the Plugins screen |
| A2 | No surviving `boldform-lite` / `boldform-pro` identifier | An incomplete rename |
| A3 | No old plugin-directory paths in asset URLs | 404ing assets |
| A4 | The dependency gate cannot fail | **Every module silently inert** |
| A6 | `php -l` clean | Syntax |
| A7 | No telemetry SDK, by path or reference | D-05 |
| A8 | No development files shipped | Packaging leaks |
| A9 | `extended/vendor/autoload.php` present | PDF and Excel export fatal |
| A10 | No `Pro` / `Lite` in translatable strings | Selling the buyer what they own |
| A13 | The shipped text domain is actually loaded | A silently untranslated release |
| A14 | No duplicate class or function declarations | **Redeclare fatal** |
| A15 | Every `require` target resolves | Missing-file fatal |
| A16 | No feature is gated on the licence | **An empty builder on every new install** |
| A17 | Every plugin function called is still defined | A patch removing a function a caller still uses |

A12 (single top-level directory in the zip) runs during packaging.

A11 (POT msgid floor) is not implemented: there is no previous build to floor against
at 1.0.0. Record 1,734 as the floor for 1.0.1.

> **A14 and A17 were added because they caught real bugs during the first build.**
> A17 found a fatal on every wp-admin page: a patch removed a function that a caller
> in another file still used. Nothing else would have seen it — `php -l` cannot,
> because an undefined function is a runtime error, not a syntax one.

---

## 6. The overlay

Hand-written files that belong to no source. Copied **last**, so they win, and
deliberately **excluded from the rename pass** — they are authored in the final
namespace, and one of them must still be able to name the old plugins.

| File | Job |
|---|---|
| `boldform.php` | Plugin header; pre-defines the identity constants; requires both halves in order; loads the text domain |
| `standalone/class-boldform-conflict-guard.php` | Refuses to run alongside the two-plugin build |
| `standalone/class-boldform-migrator.php` | Re-keys stored options on upgrade |
| `uninstall.php` | Runs both halves' uninstall routines |
| `readme.txt` | Plugin metadata and changelog |
| `index.php` | Silence |

`__BOLDFORM_VERSION__` in an overlay file is substituted at copy time.

Because the rename does not touch the overlay, the conflict guard and the migrator
must name the old plugins literally. Those lines carry a
`compose:allow-legacy-name` marker, which A2 honours. Without it the rename would
rewrite the guard's detection strings into this plugin's own path — and the guard
would match itself and deactivate BoldForm on every activation.

---

## 7. `verify.mjs`

1. Hash every generated file.
2. Recompose from the pinned commits.
3. Hash again and diff.

A non-empty diff means someone edited the generated tree. `standalone/build-manifest.php`
and `languages/boldform.pot` are excluded — both are stamped with a build date, which
says nothing about tampering and would fail every run for the one reason that never
matters.

This is what makes "never hand-edit the composed output" enforceable rather than
aspirational. Run it before every release, and after any support escalation that
involved editing a file on a live site.

---

## 8. Release flow

```
1. Tag Lite and Pro at the commits to compose
2. Update sources.json (tags, SHAs, product version)
3. Update the changelog in .compose/overlay/readme.txt
4. npm --prefix .compose run zip      → builds, asserts, packages
5. npm --prefix .compose run verify   → recompose and diff
6. Install build/boldform.zip on a clean site → docs/QA-MATRIX.md
7. Upload: Envato item update + EDD store product update
8. Tag this repository
```

Step 7's two halves ship the **same zip**. One artifact, two storefronts. If they ever
must differ, the difference belongs in a runtime check inside one artifact, never in
two artifacts.

---

## 9. Deliberately not doing

- **CI.** Lite and Pro release manually with no GitHub Actions, by standing decision.
  This pipeline stays a local `npm run` for the same reason.
- **Composer autoload merging.** The core has no runtime composer dependencies once
  the telemetry SDK is dropped; `extended/vendor/autoload.php` is self-contained.
- **Asset minification.** The sources ship unminified; changing that here would make
  the two behave differently for no v1 benefit.
