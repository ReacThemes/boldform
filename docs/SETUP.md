# Local Development Setup

Environment facts for anyone working on the standalone. Verified 2026-08-19.

---

## 1. The environment

Work in the **`develop`** Local site — it is the only environment with Lite *and* Pro
side by side, which every composition task needs.

| | |
|---|---|
| Site | `develop.local` |
| Docroot | `/Users/riaz/Local Sites/develop/app/public` |
| Plugins dir | `…/app/public/wp-content/plugins` |
| Local site id | `QVop3Rrtd` |
| Lite | `plugins/boldform-lite` — branch `development`, v1.1.8 |
| Pro | `plugins/boldform-pro` — branch `development`, v1.1.5 |
| These docs | `plugins/boldform/docs` |

**Do not use the separate `boldform` Local site.** It has no Pro plugin, is not a git
repo, and sits on the hands-off 1.2.0 React line.

---

## 2. wp-cli

**"Error establishing a database connection" does not mean the database is down.**
Local uses a socket wp-cli cannot find on its own. `wp --require` no longer works
either. Invoke it with the socket flag:

```bash
php -d mysqli.default_socket="/Users/riaz/Library/Application Support/Local/run/QVop3Rrtd/mysql/mysqld.sock" \
    /usr/local/bin/wp --path="/Users/riaz/Local Sites/develop/app/public" "$@"
```

The space in `Application Support` breaks `eval`, so **write a wrapper script** rather
than an alias or an inline variable:

```bash
#!/bin/zsh
cd "/Users/riaz/Local Sites/develop/app/public"
exec php -d mysqli.default_socket="/Users/riaz/Library/Application Support/Local/run/QVop3Rrtd/mysql/mysqld.sock" \
     /usr/local/bin/wp "$@"
```

Useful invocations:

```bash
wpx plugin list
wpx plugin activate boldform
wpx --skip-plugins=boldform-pro plugin list   # true free-only environment, no DB writes
wpx eval-file probe.php
```

---

## 3. Writing verification probes — two traps that cost hours

**`wp eval-file` runs the file inside a function scope.** A top-level `$rows = …` is a
*local*, so `global $rows;` inside a helper binds to `null` and the helper silently
does nothing. Use `$GLOBALS['rows'] = …` and `$rows = $GLOBALS['rows'];`. **Never
`global`.**

Two signatures of this bug, both of which read as product bugs for several minutes:

- *All "feature on" assertions fail, all "feature off" assertions pass* — the probe
  saved a form with no fields.
- Output files land in the site root — a null path prefix.

**Lite caches the form row per request.** Updating one row and re-rendering hands back
the **first** render's settings however many times you rewrite it; `wp_cache_flush()`
does not help because the cache is the object's own. Signature: *the first probe of
each pair passes and every later one fails*, which reads as "only the default works".
**Insert a fresh form row per case.**

---

## 4. Plugin Check

The `plugin-check` plugin is installed in this environment.

```bash
wpx plugin check boldform
```

**Slug coupling trap:** checking a plugin staged under a directory name that does not
match its declared text domain produces a flood of false
`WordPress.WP.I18n.TextDomainMismatch` errors — ~1,500 of them in one previous run.
Always stage the composed build as `boldform/`, never as `bf-relcheck/` or similar.

---

## 5. Verify against the real page

A hand-built harness can pass for reasons the real rendered page does not share —
real enqueue order, the real CSS set, wp-admin stylesheet collisions. Two cases from
this codebase:

- `wp-admin/forms.css` overrides `--bf-*` preview rules (`min-height: 40px` floored a
  field's Height), so the **preview can fail while the front end works**.
- Render-time `wp_localize_script` **silently drops on block (FSE) themes**, leaving
  the JS config `undefined` and the feature failing with no error. It bit the Stripe
  card element. Inline `window.X = window.X || {…}` next to the element instead.

Always confirm on a real page, in both a classic and a block theme.

---

## 6. Repos

| | Lite | Pro |
|---|---|---|
| `origin` | `github.com/iamibrahimriaz/boldform-lite` | `github.com/iamibrahimriaz/boldform-pro` |
| `upstream` | `github.com/Themewant/boldform-lite` | `github.com/Themewant/boldform-pro` |
| Branch | `development` | `development` |

The standalone gets a **third repo**, the `.compose/` tooling, holding only the build
script, the overlay and the patch map — never a copy of Lite or Pro (`BUILD.md` §1).

**Releases are manual.** SVN to wordpress.org for Lite, EDD for the paid side. No
GitHub Actions, no CI, by standing decision. The standalone follows the same rule.
