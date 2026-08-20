# Third-party code shipped in BoldForm

**Reconciled against the composed tree on 2026-08-19**, at Lite `b03b408` / Pro
`3a50725`. Regenerate this whenever `sources.json` moves — attribution is a legal
obligation, not documentation hygiene.

Verify with:

```bash
python3 - <<'PY'
import json
for p in sorted(json.load(open('extended/vendor/composer/installed.json'))['packages'], key=lambda x: x['name']):
    print(p['name'], p['version'], ','.join(p.get('license', [])))
PY
```

---

## 1. PHP libraries — `extended/vendor/`

Installed by Composer, shipped whole. All six are runtime dependencies of PDF and
Excel export; dropping any of them makes those features fatal.

| Package | Version | Licence | Used for | Licence file in the zip |
|---|---|---|---|---|
| `dompdf/dompdf` | v2.0.8 | LGPL-2.1 | PDF export, PDF email attachments | `dompdf/dompdf/LICENSE.LGPL` |
| `phenx/php-font-lib` | 0.5.6 | LGPL-2.1-or-later | Font parsing for Dompdf | `phenx/php-font-lib/LICENSE` |
| `phenx/php-svg-lib` | 0.5.4 | LGPL-3.0-or-later | SVG rendering for Dompdf | `phenx/php-svg-lib/LICENSE` |
| `sabberworm/php-css-parser` | v8.9.0 | MIT | CSS parsing for Dompdf | `sabberworm/php-css-parser/LICENSE` |
| `masterminds/html5` | 2.10.1 | MIT | HTML5 parsing for Dompdf | `masterminds/html5/LICENSE.txt`, `CREDITS` |
| `openspout/openspout` | v3.7.4 | MIT | Excel (`.xlsx`) export | `openspout/openspout/LICENSE`, `LICENSE-for-cc42c1d` |

Every one ships its own licence file, unmodified, in its own directory. **Nothing in
`extended/vendor/` is patched** — the build's rename pass explicitly excludes that
path, so what ships is byte-identical to what Composer installed.

### Fonts inside Dompdf

Dompdf bundles **12 TrueType fonts** under `dompdf/dompdf/lib/fonts/` — the DejaVu
family, plus Dompdf's font metrics. DejaVu is distributed under the Bitstream Vera
Fonts Copyright, which permits redistribution and bundling. The licence text ships
inside the Dompdf package.

### LGPL compliance

Three of the six are LGPL. BoldForm satisfies the licence by:

- shipping each library **unmodified**, in its own directory, with its licence file;
- **dynamically linking** it (a `require` at runtime), never statically incorporating
  or rewriting its source;
- naming the version here, so a customer can obtain the same source from the upstream
  project and substitute their own build.

> **Do not let the rename pass reach `extended/vendor/`.** Rewriting identifiers in an
> LGPL library would turn "we ship it unmodified" into a false statement, on top of
> breaking it. `RENAME_EXCLUDE` in `compose.mjs` is what prevents that, and it is a
> licensing control as much as a technical one.

---

## 2. JavaScript

| File | Version | Licence | Notes |
|---|---|---|---|
| `assets/js/flatpickr.min.js` | 4.6.13 | MIT | Date and time picker. Licence header retained in the minified file |
| `assets/css/flatpickr.min.css` | 4.6.13 | MIT | Stylesheet for the above |
| `extended/modules/advanced-fields/assets/vendor/leaflet/leaflet.js` | 1.9.4 | BSD-2-Clause | Interactive map for the Geolocation field, loaded only when that field has its map enabled. Copyright header retained in the file |
| `…/vendor/leaflet/leaflet.css` | 1.9.4 | BSD-2-Clause | Stylesheet for the above |
| `…/vendor/leaflet/images/*.png` | 1.9.4 | BSD-2-Clause | Leaflet's own marker and layer-control sprites (5 files) |

> **Leaflet was missing from this list until 2026-08-19, and missing from the build
> entirely.** The add-on's `.gitignore` carries a bare `vendor/`, which matches a
> directory of that name at any depth — so Leaflet was untracked, absent from the
> pinned commit, and absent from the composed tree while the code went on enqueueing
> it. Turning the map on served a visitor two 404s. Fixed by adding the directory to
> `worktreeDirs`; assertion **A19** now fails the build if any enqueued local asset is
> not in the tree.
>
> Leaflet ships with its copyright and licence header intact in `leaflet.js`, but
> without a separate `LICENSE` file. BSD-2-Clause requires the copyright notice and
> the licence text to travel with a binary redistribution — the header carries the
> notice, so **add `LICENSE` from the Leaflet repository** to be unambiguous.

**`assets/js/sortable.js` is first-party.** Checked on 2026-08-19: 480 lines, no
SortableJS markers, comments in the plugin's own voice. It is *not* the SortableJS
library and needs no attribution. The filename invites the assumption — do not repeat
it without checking.

No JavaScript is loaded from a CDN. Everything is bundled and served from the plugin
directory, which is both an Envato requirement and a privacy property worth keeping.

---

## 3. Adapted third-party PHP

**None.** BoldForm ships no adapted or re-namespaced third-party PHP.

> Until 2026-08-19 this section listed `EDD_SL_Plugin_Updater.php`, Easy Digital
> Downloads' Software Licensing updater, re-namespaced into the plugin. BoldForm has
> since dropped licence activation and auto-updates entirely (D-17), so the file is no
> longer composed in — assertion A16 fails the build if it returns. It also carried
> almost half of Plugin Check's remaining findings, including `plugin_updater_detected`,
> all of which go with it.

## 4. What BoldForm does *not* bundle

Worth stating, because each is a question a reviewer or a privacy-conscious buyer will
ask:

- **No telemetry or analytics SDK.** The free plugin shipped one; it is removed here
  by design (D-05) and assertion A7 fails the build if any trace returns.
- **No CDN assets.** Nothing is fetched from a third-party host at runtime.
- **No bundled fonts of our own.** The admin UI uses the system font stack and
  WordPress's own Dashicons.
- **No remote code execution or auto-loading of remote PHP.**
- **No licence system and no updater.** Nothing to activate, no key to store, and no
  self-hosted update channel (D-17).

## 5. Outbound network requests

The complete list of hosts BoldForm can contact, and only when the relevant feature is
configured and used:

| Host | When | Why |
|---|---|---|
| `api.stripe.com` | A Stripe payment is submitted | Create and charge the payment intent |
| PayPal API | A PayPal payment is submitted | Create and capture the order |
| `rest.akismet.com` | Akismet module enabled with a key | Spam check |
| Integration endpoints | An integration is connected and a form is submitted | Deliver the submission |
| Webhook URLs | You configure them | Deliver the submission |

Nothing is sent on activation, on page load, or in the background without a feature
being configured first.
