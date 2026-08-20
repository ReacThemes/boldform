# BoldForm

A single commercial WordPress form-builder plugin — no free plugin required — sold on
**CodeCanyon (Envato)** and on **wpboldform.com / themewant.com**.

**Status: building. The plugin composes, activates, and passes every assertion.**

---

## Read this first

BoldForm is **generated, not written**. Two existing plugins remain the only places
anyone edits code — the form-builder core and the extended feature modules — and a
build script composes them into this one plugin.

The whole approach rests on one property of the sources: the extended half boots from
a file-scope `add_action( 'boldform_loaded', … )`, and file-scope hook registration
runs at include time, before `plugins_loaded`, which is when the core fires that
action. Require the core then the extended half from one main file, in that order, and
the seam works unchanged in a single request — **with no refactor to either source.**

That was an inference from reading source. It is now a verified fact: the composed
plugin activates, creates all 7 tables, registers all 21 feature modules, renders and
submits forms on both a block and a classic theme.

> **The one rule: never hand-edit the generated tree.** An edit there survives exactly
> until the next compose, and until then it is a fix that exists in the product and in
> neither source. `npm --prefix .compose run verify` fails the release when it detects
> one. See `CONTRIBUTING.md`.

---

## Where things are

| Path | What |
|---|---|
| `.compose/` | The build. Tooling, overlay, patch map, `sources.json`. Never shipped |
| `docs/` | These documents. Never shipped |
| `build/` | Packaging output (`npm run zip`). Generated |
| everything else | **Generated.** Gitignored |

```bash
npm --prefix .compose run compose   # build in place
npm --prefix .compose run zip       # build, then package to build/boldform.zip
npm --prefix .compose run verify    # prove the tree matches its sources
```

---

## Where to start

| If you want to… | Read |
|---|---|
| Understand the strategy and why not to merge the two repos | `PLAN.md` |
| Change or re-run the build | `BUILD.md` |
| Know why a specific patch exists | `PATCHES.md`, then `.compose/patches/patch-map.json` |
| Know what is actually true about the sources | `CODEBASE-FACTS.md` — read §14 first |
| Know why something was decided | `DECISIONS.md` |
| Work on the code | `CONTRIBUTING.md` |
| Set up the environment | `SETUP.md` |
| Test a build | `QA-MATRIX.md` |
| Understand the composed layout at runtime | `ARCHITECTURE.md` |
| Handle upgrades from the two-plugin build | `MIGRATION.md` |
| Prepare the Envato submission | `ENVATO.md` |
| Licence model and store wiring | `LICENSING.md` |
| Third-party licence obligations | `THIRD-PARTY.md` |
| See what is done and what is not | **`TODO.md`** |
| Understand the phases behind that list | `ROADMAP.md` |

---

## What is done

- The build pipeline: fetch, select, place, 22 counted patches, namespace rename,
  manifest, POT, 17 assertions, package.
- `verify.mjs` — recompose-and-diff, proven to catch a hand edit.
- The composed plugin boots, activates and works end to end on a real site.
- Every feature ungated from the licence (D-04) and every upsell surface removed.
- Zero Plugin Check errors in build-authored code.

## What is next

**`TODO.md` is the live checklist.** It opens with eleven items marked 🔴 critical —
none started, and each one either a hard gate on a sales channel or a surface large
enough that a failure in it makes the product unusable. The two biggest:

- **No admin page's HTML has ever been rendered.** Menus register and every asset
  resolves, but that proves wiring, not rendering — and every admin screen went
  through a 5,900-site rename.
- **An Envato buyer cannot activate at all.** Only the EDD provider exists.

Nothing in the *build* is blocked. What is missing is verification and the second
licence channel.

---

## Five things that would have shipped broken

Each was found by building rather than by reading, and each is now guarded by an
assertion. They are the reason this project has 17 of them.

1. **Every feature silently off.** The licence gate is read once at boot; unlicensed —
   which is every buyer on day one — the builder palette was empty. *(A16)*
2. **A fatal on every wp-admin page.** A patch removed a function a caller in another
   file still used. `php -l` cannot see this. *(A17)*
3. **A redeclare fatal.** A flat namespace collapse collides on 4 classes and 4
   constants. *(A14, D-13)*
4. **Every form rendered twice.** Renaming a deprecated filter alias would have merged
   it with the real one, nested at the same call site. *(D-15)*
5. **A downgrade offered to every customer.** The updater fell back to the old add-on's
   store item and reported its version as an available update. *(P9)*
