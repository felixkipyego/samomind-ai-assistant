# Changelog

## 0.7.0

- New: products with Any options can now be chosen in the chat. A variation that leaves an
  attribute open sends `null` for that option in `variants[].options`, and the product's
  `options` list every value the product allows. An open option also carries `slugs` (the
  shop's own value for each entry) and `param` (`attribute_` plus the attribute key), each only
  when complete. A product with no open option is sent exactly as in 0.6.0. An open option
  that cannot be listed in full (no values, over 20 values, over 10 options) still sends the
  product with no variants, never a null. Contract section 5.11 (docs/CATALOG_CONTRACT.md).
- New: after the update the variable products that have an Any value are sent once more,
  through the normal sync queue and its limits, so shops get the pick list without waiting for
  each product to change. It is queued once per version (`samomind_sync_any`).
- Changed: the version is 0.7.0 and the readme's Stable tag is 0.7.0.

## 0.6.0 (ready: upload after Bookings is Live)

- New: the `[samomind_booking]` shortcode (docs/BOOKING_SHORTCODE.md). It prints one
  element, `<div data-samomind-booking ...>`, and asks `SAMOMIND_Embed::ensure_loader()`
  for `widget.js`, once, with the site key, base URL and cache-plugin markers of the
  chat. With the chat switched off the tag also carries `data-chat="off"`. Without a
  valid site key a visitor sees nothing and an editor sees a line that links to the
  settings.
- New: sales after a chat (docs/SALES_AFTER_CHAT.md). The plugin reads the widget's
  `samomind_sale_ref` cookie at checkout, saves it on the order, and reports a paid order's
  total, currency and item count, with an anonymous order number, from the scheduler. A full
  refund is reported so the sale is removed. A Status line shows the last report or error.
  Nothing is sent without the cookie, and never the customer, an address or the products.
- Fixed: the sale total keeps the shop's own decimals but never more than 4, rounded half up
  with WooCommerce's own rounding, as the sales contract allows.
- Changed: the version is 0.6.0 and the readme's Stable tag stays 0.5.0 until release day.
  `tests/unit/PluginHeaderTest.php` now checks that the Stable tag is not newer than the code.

## 0.5.0 (release candidate)

Product and page details. Contract: docs/CATALOG_CONTRACT.md (SamoMind 2bd2e1b, "details v1",
A7, plus the plugin-side rules D1 to D5).

- New: `details` and `tabs` on every pushed document and `category_paths` in the
  catalog part, each sent only after a connect or check-in answer carries
  `accepts` "details_v1" (and, for the paths, `catalog.api` "category_paths").
  Against an older Samomind every request is what 0.4.2 sends, apart from the brand.
- New: Samomind > Details. Lists (taxonomies), custom fields (ACF, Meta Box, Pods,
  JetEngine, Toolset, registered meta, WooCommerce weight, dimensions and known
  identifier fields), product page tabs and spec tables, each with the owner's
  choice. A never-send list cannot be turned on. Preview, an edit screen box, a
  first run notice, a count bubble and a Status card.
- New: two-column tables in the description and the tab texts are read as exact
  name and value pairs (plain tables and TablePress).
- New: one resend of the synced types after the handshake first appears, after an
  update and after a save on the Details screen, through the existing resend way.
- Fixed: the brand is read from the owner's choice, WooCommerce's brand list, the
  shop's own brand list or the brand attribute, the most specific term first.
- Changed: if a request with these fields is refused as invalid, the plugin stops
  sending them and sends that request once without them.
- Fix-up before release: the Details footer uses WordPress's submit row and shows the note on
  every tab; spec table rows that are feature lists, option lists or long text are sent as
  `use` "text", not "filter"; `capabilities.cart` (cart v1) on connect and check-in after
  `accepts` "cart_v1", with a Status line; `data-samomind-page-item` on the widget tag of a
  single synced item. Contract: docs/CATALOG_CONTRACT.md ("Cart v1 and page item").

## 0.4.2 (release candidate)

Catalog fields and the live check (F-45 / F-16). Contract: docs/CATALOG_CONTRACT.md
(SamoMind ebe7220 plus the plugin-side rules A1, A4, A5 and A6).

- New: a `catalog` part on each product document, `catalog_shop` and
  `capabilities.catalog` on connect and check-in. All of it is sent only
  after a connect or check-in answer advertises `catalog.api` "1"; before
  that every request is what 0.4.1 sends. A 400 or 422 on a request with
  catalog fields makes the plugin forget the advertisement and resend once
  without them (A5).
- New: product types simple, variable, grouped and external; up to 100
  variants, 12 price bands, 256 KB a part; guest prices at the base
  location; brand, GTIN, image, quantity rules from WooCommerce's
  QuantityLimits (a maximum only from a real rule).
- New: readers for Tiered Pricing Table for WooCommerce and WPC Price by
  Quantity (whole order and per band). Role, wholesale and customer tiers
  are dropped. Breaks that cannot be read are sent as null.
- New: `POST /wp-json/samomind/v1/catalog/live`, signed with a key derived
  from the ingest secret (A2, A2a), replay protected, at most 10 ids.
- New: a full product resend after the first advertisement.
- Fixed: the whole product document is built as a logged-out visitor (A6).
- Fixed: untick or tick of a post type is done in pages from a stored job,
  and does not queue hidden or out of stock products.
- Changed: products hidden by "Hide out of stock items" are not sent.

## 0.4.1 (release candidate)

Product cards and order history, with the new dashboard menu name. Written
up for the release in readme.txt (External services, Changelog, Upgrade
Notice). Contract: SamoMind docs/design/F-3-order-status.md section 15, as
of 22913b9.

- New: product fields for the chat's product cards. The document `fields`
  gain `image_url` (the main image at WooCommerce's thumbnail size, https
  only), `price_display` (the guest price without "(was ...)", "(some on
  sale)" or the suffix) and `regular_price_display` (a simple or external
  product on sale). The API refuses a whole body for one bad value, so each is checked
  here and sent as null when it breaks a rule.
- New: after the update every synced product is sent once more (a full sync
  of the product type only, through the normal batches). Marked done in the
  option `samomind_cards_sent`; retried by the next request or hourly run
  until it completes. A full sync started by hand or on connect also marks it
  done.
- New: order history. `capabilities.orders.history` is reported only with
  the order terms "2026-11-26" accepted. `POST /orders/start` and `verify`
  take `scope: "email"` (a code is emailed to an address that has at least
  one order; the answer is identical for an address without orders and when
  the address is over its own cap of 3 codes an hour). New `POST
  /orders/list`; `lookup` accepts an email or customer grant and adds
  `total` and each item's `image_url`; `end` removes the new grants. A
  lookup answer is held under 60 KB by dropping item image addresses from
  the last item back.
- New: a signed-in customer sees the orders of their account at once:
  `POST /orders/account/redeem` with `scope: "account"` and no order number
  makes a customer grant (needs the 2026-11-26 terms; the login session is
  checked again on every list and lookup).
- Fixed: the reconcile list no longer grows in memory with the size of the
  shop. It reads plain rows (id, type, status, password, modified time) and a
  product's visibility terms in batches of 500 instead of loading every post
  and product, and judges them with the same function as a push. About 3,000
  products used 52 MB and now use under 2 MB. A worker run also clears this
  request's copy of the object cache after each request where the cache
  supports it (never a flush of a persistent cache) and ends early when it has
  used 70% of the memory limit.
- Changed: every lookup answer, version 1 or 2, is held under 60 KB: item
  images go first (last item back), then item names are shortened, longest
  first, ending with an ellipsis. Items are never dropped.
- Changed: the order terms are version 2026-11-26 (items 1 to 3 reworded for
  order history). Shops that accepted 2026-11 keep order status exactly as
  before; the order status card shows the updated terms with an Accept
  button, and history stays off until they are accepted.
- Changed: "Install > WordPress" in the dashboard is now "Channels >
  Website: WordPress" in every text.
- Changed: new header description and readme short description.

## 0.4.0 (release candidate)

The first public WordPress.org upload, built from main, with order status.
Written up for the release in readme.txt (External services, Changelog,
Upgrade Notice).

- Changed: the order-data terms are the final text, version 2026-11. The
  "draft, pending legal review" wording is gone.
- Fixed: the "WooCommerce is active, but products are not synced" notice
  comes back after it is dismissed. Dismissing is now remembered per user
  (user meta `samomind_dismissed_notices`, removed on uninstall).
- Changed: the sync health notice (paused, disconnected in the dashboard,
  failing for over a day) shows only on Samomind's own pages, the Plugins
  screen and the Dashboard, and still goes by itself once solved.
- Fixed: `keep_out_of_autoload()` and the key id and API address sanitizers
  called each other without end when the option row was missing and the
  Settings sanitizers were registered. A guard stops the second call.
- Fixed: the answer to Samomind's connection test (`orders/ping`) sent the
  capabilities flat. Samomind expects `"capabilities": {"orders": {...}}`, as at
  check-in, refuses unknown fields, and so refused every ping.
- Changed: the orders key description on the Settings page now points to
  Orders > Setup in the Samomind dashboard ("Create an orders key"), where the
  key lives since F-19.
- Changed: the site key hint and the allowed-address note on the Settings page,
  and the readme FAQ, name Install > WordPress in the Samomind dashboard instead
  of "Allowed origins" and the Widget screen.
- Changed: the readme installation steps, description, FAQ and screenshot
  captions follow the connect-with-a-code flow and name Install > WordPress,
  Orders > Setup and Advanced: show keys for manual setup in the Samomind
  dashboard. Two admin messages (the site key error and the manual keys
  hint) say the same. README.md and the reviewer note follow.
- Changed: screenshots 1, 3, 4 and 5 retaken, and a new screenshot 6 of the
  order status card (`.wordpress-org/`, not in the zip).
- Changed: the display name is "Samomind – AI Chatbot That Answers From Your
  Content" (Plugin Name header, readme title). The readme short description,
  tags and description follow, and the readme adds a line for WooCommerce
  shops. The slug, folder, text domain, constants and options are unchanged.
- Tests: `tests/contract/` holds one real example of every message in both
  directions, a script that checks them against Samomind's own models and
  signing code, and two integration tests (`ContractExamplesTest`,
  `ContractRequestsTest`). Run it before every release.
- Tests: the missing-row case (integration), the notice screens and exact
  words (unit), and an update test from a release zip
  (`tests/smoke/upgrade-from-zip.sh`, no activation hook, mocked API).
- Tests: a release checks suite on real WordPress (the terms text, the order
  settings always shown with no payment wording, the dismissed notice, and no
  outbound request before keys are saved or a code is pasted).

Task F-3 T3.

- Added: order status in the chat, built against SamoMind's
  docs/design/F-3-order-status.md (contract copied to
  docs/ORDERS_CONTRACT.md). Off by default and opt-in: tick the box, accept
  the versioned order-data terms and paste an orders key (separate from the
  ingest key). "Share tracking" is on and "Share item names" is off by
  default.
- Added: signed REST endpoints for Samomind under
  /wp-json/samomind/v1/orders/ (start, verify, account/redeem, lookup, end,
  ping): a signature with its own label, a 120 second window, a stored
  nonce that fails closed, a signed path, signed answers and generic error
  bodies, and the limits Samomind sends held to hard ceilings.
- Added: the email code (6 digits from a CSPRNG, stored as an HMAC, 10
  minutes, 3 tries, a resend gap and a cap, a cap on mail from the whole
  shop), sent from WooCommerce's sender on the shutdown hook after the
  response has left, with the same answer and a 500 ms floor on every path.
- Added: the logged-in path, a same-origin account proof (cookie and nonce,
  no CORS, never cached) that writes the shop's own one-time record, and
  grants that end when the WordPress login session ends.
- Added: lookups through WooCommerce's CRUD layer only (works with HPOS on
  or off), only the fields in the design, the fixed status vocabulary,
  sequential order numbers, and tracking from WooCommerce Shipment Tracking
  or Advanced Shipment Tracking.
- Changed: when the shop has opted in, connect and check-in also report the
  order status capabilities. Nothing new is sent before that.
- Changed (security report T5): a code email is limited to 3 an hour per
  order (keyed on the order's id, whatever the session, address or way the
  number was typed); the shop-wide cap of 20 an hour now only counts emails
  that went out, so one order cannot fill it. The answer stays 202, with
  mail_capped.
- Changed (security report T5): nonces, code records and their tries, grants,
  the one-time account record and the counters are kept in one small table
  (created with dbDelta, versioned, removed on uninstall, expired rows
  cleaned hourly) and decided by single SQL statements, so requests that
  arrive at the same moment cannot both win. No transients or add_option for
  these.
- Changed (security report T5): a signed request is refused when its path is
  not the REST path of the route that answers, or when it carries a
  rest_route parameter on a REST-prefix path.
- Added: the loader script tag carries data-samomind-ajax-url and
  data-samomind-rest-root, so the widget does not have to guess the shop's
  folder.
- Added: on a host that cannot send the code email straight away
  (cron_fallback), the settings page and Check in now say so. Order status
  can still be switched on.
- Tests: an integration suite in wp-env with WooCommerce, run with HPOS off
  and on (`composer integration`), and a CI job for it.

Task F-20 (plugin side), with the F-20.1 safeguards.

- Added: "Connect to Samomind" at the top of Settings. Paste a connection
  code (smc_ and 32 base32 characters) from the dashboard; the plugin posts
  it to `/api/v1/plugin/connect` on the API host it already uses, saves the
  site key, ingest key id, ingest secret and API address in the options
  manual setup uses, and starts the same first connection and sync. When
  connected it shows "Connected to <site name>", Disconnect (clears the keys
  on this site only) and "Use a new code". A site whose website address is not
  allowed yet is told to click Allow in the dashboard.
- Changed: the manual key id, secret and API base URL fields sit under
  "Advanced: enter keys manually". Existing installs keep working unchanged.
- Safeguards: the code is sent only to an https API address (plain http only
  for localhost, 127.0.0.1 and ::1), and an api_base in the answer that is
  not https is refused with nothing saved. Certificates are always checked and
  redirects are not followed. The code, the answer and the secret are never
  logged or stored in a transient; the log keeps a status code and the
  "error" field only. The secret option is not autoloaded and never printed.
- Changed: the manual API base URL field now follows the same rule. http is
  accepted for localhost, 127.0.0.1 and ::1 only (0.4.0 also accepted .local
  and .test hosts for the saved value).
- A secret defined in wp-config.php (SAMOMIND_API_SECRET) is not replaced by a
  code, because the new secret would be ignored and the old one revoked.

## 0.3.6 (2026-11-12)

Step 7.6.m.

- Fixed: stock and price changes made by orders, cancelled and refunded
  orders, the REST API, the CSV importer, ERP and POS plugins, variation
  saves and scheduled sales did not reach Samomind until someone edited the
  product. WooCommerce saves those with its own code, which skips the post
  save hooks the plugin listened to. The plugin now also queues the product
  on WooCommerce's stock, stock status and product update actions (a
  variation queues its parent), through the same 30 second wait.
- Changed: the price is built from WooCommerce's own prices and sent as
  clean text, "$70.00 (was $100.00)" or "$30.00 to $50.00 (some on sale)",
  in the shop's tax display, currency and number format, with a price suffix
  as plain text. It no longer carries screen-reader text, and a large sale
  price is no longer cut off at 64 characters.
- Hidden products: confirmed that a product with catalog visibility Hidden
  is never sent, and that a product turned Hidden by a change that skips the
  save hooks is removed from Samomind. Shop only and Search results only
  products are sent.
- New: a dismissible notice on the Status and Settings screens when
  WooCommerce is active but Products is not ticked under What is synced. The
  selection is never changed for you.

## 0.3.5 (2026-11-11)

Step 7.6.i.

- Changed: new name, Samomind (lower-case m), in every text the user sees:
  the plugin name, admin screens, notices, WP-CLI messages and the readme.
  The slug, text domain, option names, hooks and the `wp samomind` command
  are unchanged.
- Changed: signup at https://app.samomind.com is open to everyone with a
  7-day free trial. The readme no longer says access is by invitation.
- Plugin URI is now https://samomind.com/help/wordpress-plugin/, and the
  Installation section links to the full guide.
- New WordPress.org icons, banners and two settings screenshots.
- Readme and reviewer note: the External services section now says the chat
  window footer shows "Powered by Samomind" with a link to samomind.com when
  the widget is on (removable on higher plans), and drops the "no telemetry"
  wording in favour of "no tracking or usage analytics".
- No change in behaviour.

## 0.3.4 (2026-11-07)

Step 7.6.d-review-b.

- Changed: escaping and autoload hardening for the WordPress.org review. The
  health notice escapes every value in the output call itself, the secret
  form handler checks its nonce in its own body, and the key id and API base
  URL are never created as autoloaded options.
- Clearer External services section in the readme: the widget requests the
  visitor's browser makes, and what SamoMind servers see. How to get an
  account (https://app.samomind.com, by invitation) is in the Description
  and the FAQ.

## 0.3.3 (2026-11-07)

Step 7.6.h.

- Changed: new installs now sync only posts, pages and WooCommerce products by
  default; other content types can be ticked in Settings. Existing sites keep
  their current selection.
- A new install saves its selection (`samomind_post_types`) at activation.
  An existing site writes nothing on update and syncs the same types as
  before. When its owner saves the settings form, the ticked types are stored
  from then on, and deletes are queued only for types unticked in that save.

## 0.3.2 (2026-11-07)

Step 7.6.g.

- Fixed: keeps the chat widget working with Jetpack Boost, Hummingbird,
  Perfmatters, FlyingPress and NitroPack optimisation. The script is added
  to Hummingbird's delay exclusions and its combine answer, Perfmatters'
  delay, defer and minify exclusions and FlyingPress' minify exclusion, plus its
  defer and delay exclusions where the installed version supports them, and
  the tag carries `data-jetpack-boost="ignore"` and `nitro-exclude`.
- W3 Total Cache needs no change: it only touches an external script that is
  listed under its minify external files.

## 0.3.1 (2026-11-06)

Step 7.6.f.

- Fixed: keeps the chat widget working when SiteGround Speed Optimizer
  combines JavaScript files. Combine copied `widget.js` into its own file
  and removed our tag, so `data-site-key` and `data-base-url` were lost and
  no chat showed. The script is now excluded from Speed Optimizer's combine
  (by tag id and by URL) and from its defer option.

## 0.3.0 (2026-11-06)

Step 7.6.e: the chat widget is a plugin setting, no pasted script.

- Changed: SamoMind > Settings > Chat widget has a switch ("Show the
  SamoMind chat widget on this site", off by default) and a Site key field.
  The plugin enqueues `https://widget.samomind.com/widget.js` in the footer
  with the `defer` strategy and adds `data-site-key` and `data-base-url`
  through `wp_script_attributes`. No inline script, so Wordfence and Sucuri
  have nothing to flag. It never loads in wp-admin, the login page, feeds,
  REST responses, embeds or previews.
- Changed: the site key is checked against the `pk_live_` format as typed;
  markup is refused, the previous key is kept.
- New: the settings page shows the exact address to add to Allowed origins
  in the SamoMind dashboard, computed from `home_url()`.
- New: the script is excluded from combine, minify and delay in WP Rocket,
  LiteSpeed Cache and Autoptimize.
- Removed: the Embed snippet field. A site that had pasted a snippet is
  migrated once (key moved, widget turned on, old option deleted).
- Changed: requires WordPress 6.4 (`wp_script_attributes` reaches enqueued
  scripts from 6.4).
- readme.txt: External services names `widget.samomind.com`, what is sent,
  and links the terms and privacy pages.

## 0.2.0 (2026-11-05)

Fix round after the live acceptance run on a production site built with
Elementor (step 7.6.b2).

- Fixed: an edit could reach SamoMind with the old text. Saves were queued
  only from the status hook, which fires before a page builder writes its
  layout, and a worker run for any reason sent the queued id at once. Now
  `wp_after_insert_post` (block editor, Classic, Quick Edit, REST) and
  changes to the storage meta keys of Elementor, Beaver Builder, Bricks,
  Oxygen, Divi, WPBakery and Avada queue the post id; the worker sends an id
  30 seconds after its last save (filter `SAMOMIND/sync/debounce_seconds`)
  and reads the post fresh then. Each save gets its own Idempotency-Key.
- New: page builder adapters (Elementor, Beaver Builder, Divi 4 and 5,
  WPBakery, Avada; Bricks and Oxygen by fallback), a shortcode-stripping
  fallback that never sends raw shortcodes, "Pages that may be incomplete"
  on the Status page, and the `SAMOMIND/content/text` filter.
- Fixed: ticking a post type again did not send its items; only Sync now
  did. It now queues pushes at once and replaces any queued delete.
- Fixed: the Status page kept showing "Connected" after a disconnect in the
  SamoMind dashboard. Opening it now checks in (at most once a minute).
- Changed: the Status page shows "Included on this site" (published items of
  the ticked types), separate from the last full sync's counts.

Also since 0.1.0 (never released separately):

- `docs/API_CONTRACT.md` refreshed to SamoMind `ba44704` (7.6.a1: deactivation
  does nothing server-side, a dashboard disconnect wins, indexed count is an
  open item). No change to the plugin's behaviour.
- readme.txt: FAQ rewritten around the five questions a site owner asks
  first, a Screenshots section (images to come, see `.wordpress-org/`), and
  External services moved under Description so the sections keep the
  WordPress.org order.
- Development: Plugin Check static rules (`composer plugin-check`), the
  translation template, `composer build` for the release zip and a Release
  workflow on `v*` tags. `load_plugin_textdomain` is no longer called
  (WordPress loads WordPress.org translations itself).

## 0.1.0 (2026-11-03)

First release, for the pilot (step 7.6.b). Built against SamoMind's push
ingestion contract at commit `98d55ccc0091a4bfb013302b5a82cf29b50bd872`
(`docs/API_CONTRACT.md`).

- Settings: API base URL, key id, write-only secret (or the
  `SAMOMIND_API_SECRET` constant), widget embed snippet.
- Signed requests (contract 5.2) with the pinned worked example as a test
  vector.
- Connect and disconnect; status page with connection, sync progress and a
  200-row request log.
- Post type checklist on the settings page (all ticked by default); unticking
  a type removes its items from SamoMind.
- Deactivation sends nothing and keeps the connection; uninstall disconnects.
- A disconnect from the SamoMind dashboard wins: the plugin stops and waits
  for an admin to click Connect.
- Full sync in the background (Action Scheduler or WP-Cron), resumable from
  the server's cursor, stopping on the plan's page cap.
- Pushes on publish and update, deletes on trash, unpublish, private,
  password and delete; deterministic idempotency keys per event.
- Daily check-in and reconcile; retries with the contract's backoff;
  admin notice after 24 hours of failures.
- Widget snippet in the footer, accepted only from widget.samomind.com.
- WP-CLI: `wp samomind status|connect|disconnect|sync|reconcile|checkin`.
- Uninstall disconnects a connected site, then removes all options,
  transients and scheduled events.
