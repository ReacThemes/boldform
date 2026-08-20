# Working on BoldForm

## The one rule

**Never edit anything in the generated tree.**

That is `admin/`, `assets/`, `blocks/`, `extended/`, `includes/`, `public/`,
`standalone/`, `languages/`, `boldform.php`, `core.php`, `uninstall.php`,
`readme.txt`, `index.php` — everything except `.compose/`, `docs/` and `build/`.

An edit there survives exactly until the next compose. Until then it is a fix that
exists in the shipped product and in neither source, so the next release deletes it
and nobody finds out until a customer reports the bug a second time.

`.gitignore` already excludes the whole generated tree, so a stray edit cannot be
committed by accident. `npm --prefix .compose run verify` catches one that was made
anyway — recompose, diff, and name the file.

---

## Where a change belongs

| Changing… | Goes in |
|---|---|
| Form building, entries, admin UI, integrations, email | **the core source repo** |
| Payments, multi-page, advanced fields, analytics, licensing | **the extended source repo** |
| The plugin header, boot order, identity constants | `.compose/overlay/boldform.php` |
| Conflict detection, option migration, uninstall | `.compose/overlay/standalone/` |
| A transformation applied to source code | `.compose/patches/patch-map.json` |
| An identifier or a piece of copy that must change | `.compose/bin/lib/rename.mjs` |
| A new invariant to enforce | `.compose/bin/lib/assert.mjs` |
| Which commits are composed | `.compose/sources.json` |

**Prefer the source over a patch, and a patch over an override.** Every patch is one
more thing that can stop matching when a source releases. Guards that are inert
upstream — like the eight `if ( ! defined() )` wrappers in P1 — are worth landing in
the sources instead, where they cost nothing and cannot drift.

---

## Adding a patch

1. Add it to `patch-map.json` with a **`why`** that explains what breaks without it.
   "Guard the constant" is not a why; "otherwise activation never runs and no table is
   created" is.
2. Give it an honest `expect` count. The count is the early-warning system for
   upstream drift — it is what turns a silently zero-matching patch into a build
   error.
3. `find` matches the source **pre-rename**; `file` is the path **post-placement**.
4. Recompose. If the count is wrong the build stops and tells you.

## Adding an assertion

The bar is: **does this failure announce itself in production?** If it does, it does
not need an assertion — someone will notice. Assertions are for the failures that ship
quietly. Every one currently in `assert.mjs` is there because it caught something, or
because the thing it guards has a silent failure mode that was demonstrated.

Write the failure message to explain the consequence, not just the condition. A
developer reading "A16 failed" at 2am needs to know that it means every new install
gets an empty builder.

---

## Inherited constraints

These come from the sources and still apply — the composed plugin is their code.

- **PHP 7.4 baseline.** No arrow-function-only syntax, no typed properties, no `match`.
- **WordPress Coding Standards** — tabs, Yoda conditions, braces always.
- **Sanitize on input, escape on output.** Decode JSON first, then sanitize each value
  by type. Never `sanitize_text_field()` a whole JSON blob.
- **Nonce and capability check on every privileged action.**
- **No remote code, no CDNs.**
- **The hook surface is a public API.** Both halves depend on it, and so does customer
  code. Do not rename or reorder arguments; deprecate.
- **The free plugin never depends on the paid one.** That is what makes composition
  work at all. Do not add a check for BoldForm to the core source.

---

## Verification standards

- **Verify against the real page.** A hand-built harness can pass for reasons the real
  page does not share — real enqueue order, the real CSS set, wp-admin stylesheet
  collisions. Two cases from this codebase: `wp-admin/forms.css` overriding `--bf-*`
  preview rules, and render-time `wp_localize_script` silently dropping on block
  themes.
- **Test on both a block and a classic theme.** The block theme is the one that breaks.
- **`wp eval-file` runs inside a function scope.** Use `$GLOBALS['x']`, never `global`.
  A `global` binds to `null` and the helper silently does nothing — it reads as a
  product bug for several minutes.
- **The renderer caches the form row per request.** A settings probe must insert a
  fresh row per case, or every case after the first sees the first one's settings.
- **Plugin Check** must show zero errors in build-authored files. Inherited findings
  are tracked, not fixed here — fix them in the source that owns them.

> Three of the bugs found while building this were first mistaken for product bugs and
> turned out to be probe bugs, and one probe "failure" was a wrong CSS class name in
> the assertion. Check the probe before filing the bug.

---

## Git

- Generated files are gitignored. A commit should only ever touch `.compose/`, `docs/`
  or `build/` tooling.
- Never commit a licence key, API key or Envato token. Purchase-code verification is
  server-side only; the token never goes in the plugin.
- Releases are manual — SVN for the free plugin, EDD and Envato for this one. No CI,
  by standing decision.
