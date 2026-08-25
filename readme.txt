=== BoldForm ===
Contributors: reacthemes
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI-powered form builder for WordPress. Describe a form and let AI build it, plus payments, conditional logic, multi-page forms and analytics.

== Description ==

BoldForm builds forms two ways: describe what you need in plain language and let AI
generate it, or drag fields onto a canvas yourself. Every feature is included — there
is no free tier to outgrow and nothing behind a paywall inside the plugin.

* AI form generation — describe your form and BoldForm builds it, ready to edit.
  Works with Anthropic, OpenAI, Google Gemini or OpenRouter using your own API key;
  BoldForm ships no key and proxies nothing through our servers. The rest of the
  plugin works fully without it.
* Drag-and-drop builder with rows, columns and live preview
* Multi-page forms with progress bars and per-step validation
* Payments through Stripe and PayPal, with products, quantities and calculated totals
* Advanced fields: signature, repeater, file upload, rich text, date range, matrix, NPS
* Conditional logic on fields, pages and notifications
* Entry management: approvals, editing, notes, import and export to CSV, Excel and PDF
* Save and resume, draft autosave, and entry limits
* Email routing, custom email templates and PDF attachments
* Integrations and webhooks
* Analytics: views, submissions and conversion rates per form
* Thirty-nine ready-made form templates across eight categories

There is no licence key, no activation step and no feature gate. Install it, activate
it, and every feature listed above is available.

== Installation ==

1. Upload the plugin through Plugins → Add New → Upload Plugin, or unzip it into
   `wp-content/plugins/`.
2. Activate it through the Plugins screen.
3. Open BoldForm in the admin menu and build your first form. There is nothing to
   activate and no key to enter.

If you were previously running the free BoldForm plugin and its add-on, deactivate
both before activating BoldForm. Your forms, entries and settings are carried over
automatically — BoldForm reads the same database tables and copies your settings on
first run.

== Frequently Asked Questions ==

= Do I need a licence key for the plugin to work? =

There is no licence key. BoldForm has no activation step and no licence system at all
— every feature works the moment you activate the plugin.

= What happens to my existing forms? =

They are kept. BoldForm reads the same tables the free plugin wrote, and copies your
settings across the first time it runs.

= Can I run BoldForm alongside the free plugin? =

No, and it will refuse to try. BoldForm contains everything both of those plugins
provide, so running them together would be a fatal conflict. BoldForm detects them
and stands down with an explanation rather than taking the site down.

== External Services ==

BoldForm sends nothing anywhere on its own. There is no telemetry, no analytics SDK
and no request on activation. Its own scripts, styles and fonts are served from your
own site, never a CDN — the only third-party assets that ever load are the ones a
feature you switched on requires, and every one of them is named below.

The complete list of outbound requests follows. Each happens only after you configure
that feature and it is used; leave the feature off and the service is never contacted.

**Stripe** — contacted when a visitor pays on a form with the Stripe gateway enabled.
Sends the payment amount, currency and the card details the visitor enters.
Terms: https://stripe.com/legal/ssa — Privacy: https://stripe.com/privacy

**PayPal** — contacted when a visitor pays on a form with the PayPal gateway enabled.
Sends the order amount, currency and line items.
Terms: https://www.paypal.com/us/legalhub/useragreement-full — Privacy: https://www.paypal.com/webapps/mpp/ua/privacy-full

**Akismet** — contacted on submission when the Akismet module is on and a key is
saved. Sends the submission content plus the visitor's IP address and user agent for
the spam check.
Terms: https://automattic.com/terms/ — Privacy: https://automattic.com/privacy/

**Google reCAPTCHA** — used only when reCAPTCHA is the selected captcha provider.
Loads api.js from google.com on any page showing a form with a captcha field, and is
contacted again on submission to verify. Sends the challenge token and the visitor's
IP address.
Terms: https://policies.google.com/terms — Privacy: https://policies.google.com/privacy

**hCaptcha** — used only when hCaptcha is the selected captcha provider. Loads api.js
from js.hcaptcha.com on any page showing a form with a captcha field, and is contacted
again on submission to verify. Sends the challenge token and the visitor's IP address.
Terms: https://www.hcaptcha.com/terms — Privacy: https://www.hcaptcha.com/privacy

**Cloudflare Turnstile** — used only when Turnstile is the selected captcha provider.
Loads api.js from challenges.cloudflare.com on any page showing a form with a captcha
field, and is contacted again on submission to verify. Sends the challenge token and
the visitor's IP address.
Terms: https://www.cloudflare.com/website-terms/ — Privacy: https://www.cloudflare.com/privacypolicy/

Only one captcha provider is active at a time, and the built-in Simple Math option
contacts nobody. If you would rather no third-party captcha script ever loaded, choose
Simple Math or turn the captcha field off.

**OpenStreetMap** — used only by the Geolocation field, and only on a form that
contains one. Two requests: map tiles are loaded from tile.openstreetmap.org to draw
the preview map, and the detected coordinates are sent to nominatim.openstreetmap.org
to turn them into a street address. The visitor's latitude and longitude therefore
reach OpenStreetMap. The Leaflet map library itself is bundled with the plugin and
served from your own site. No Geolocation field on the form means no request.
Terms: https://osmfoundation.org/wiki/Terms_of_Use — Privacy: https://osmfoundation.org/wiki/Privacy_Policy

**AI provider (optional, admin only)** — contacted only when an administrator uses
"Create with AI" in the form builder, and only if that administrator has entered
their own API key under BoldForm → Settings → AI. Sends the description typed into
the prompt box and the list of field types this site supports. No form data, no
entries and no visitor data are sent. BoldForm ships no API key of its own and
proxies nothing through our servers — the request goes from your site directly to
the provider you chose. Leave the key blank and no AI provider is ever contacted.
You choose one of:
* Anthropic — https://www.anthropic.com/legal/consumer-terms — https://www.anthropic.com/legal/privacy
* OpenAI — https://openai.com/policies/terms-of-use/ — https://openai.com/policies/privacy-policy/
* Google Gemini — https://policies.google.com/terms — https://policies.google.com/privacy
* OpenRouter — https://openrouter.ai/terms — https://openrouter.ai/privacy

**Integrations you connect** — contacted when a form mapped to that integration is
submitted. Sends only the fields you map. Terms vary by service.

**Webhook URLs you enter** — the submission is POSTed as JSON to the URL you choose.

== Credits ==

BoldForm is released under the GPL-2.0-or-later. It bundles the following open-source
libraries, each under its own licence. The full, unmodified licence text for every one of
them ships inside the plugin at the path listed below.

* dompdf 2.0.8 — LGPL-2.1 — https://github.com/dompdf/dompdf — PDF rendering
  Licence: vendor/dompdf/dompdf/LICENSE.LGPL
* phenx/php-font-lib 0.5.6 — LGPL-2.1-or-later — https://github.com/dompdf/php-font-lib
  Licence: vendor/phenx/php-font-lib/LICENSE
* phenx/php-svg-lib 0.5.4 — LGPL-3.0-or-later — https://github.com/dompdf/php-svg-lib
  Licence: vendor/phenx/php-svg-lib/LICENSE
* sabberworm/php-css-parser 8.9.0 — MIT — https://github.com/MyIntervals/PHP-CSS-Parser
  Licence: vendor/sabberworm/php-css-parser/LICENSE
* masterminds/html5 2.10.1 — MIT — https://github.com/Masterminds/html5-php
  Licence: vendor/masterminds/html5/LICENSE.txt
* openspout/openspout 3.7.4 — MIT — https://github.com/openspout/openspout — Excel export
  Licence: vendor/openspout/openspout/LICENSE
* Leaflet 1.9.4 — BSD-2-Clause — https://leafletjs.com — Geolocation field map
  Licence: modules/advanced-fields/assets/vendor/leaflet/LICENSE
* flatpickr 4.6.13 — MIT — https://flatpickr.js.org — date and time pickers
  Licence: assets/js/flatpickr.LICENSE.txt

Map tiles shown by the Geolocation field are © OpenStreetMap contributors, available
under the Open Database Licence — https://www.openstreetmap.org/copyright

== Changelog ==

= 1.0.0 =
* First release.
