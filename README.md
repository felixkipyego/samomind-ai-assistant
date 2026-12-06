# Samomind – AI Chatbot That Answers From Your Content

WordPress plugin that keeps a Samomind AI assistant's knowledge base in sync
with the site's public content, and adds the Samomind chat widget.

- Requires WordPress 6.0+, PHP 7.4+. GPL-2.0-or-later.
- Architecture and conventions: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md)
- API contract (pinned copy): [docs/API_CONTRACT.md](docs/API_CONTRACT.md)
- Pilot acceptance checklist: [docs/ACCEPTANCE.md](docs/ACCEPTANCE.md)

## Install

1. Zip the plugin without the development files (`.distignore` lists
   them), or copy the folder to `wp-content/plugins/samomind-ai-assistant`.
2. Activate **Samomind – AI Chatbot That Answers From Your Content** in Plugins. A **Samomind** menu
   appears with **Status** and **Settings**.

## Connect with a code

1. In the Samomind dashboard (app.samomind.com), open **Channels >
   Website: WordPress** and click **Create connection code**. The code works once
   and expires.
2. In WordPress, open **Samomind > Settings**, paste the code under
   **Connect to Samomind** and click **Connect**. The plugin saves its keys
   itself and the first full sync starts in the background. If it asks you
   to finish in your dashboard, click **Allow** next to your website
   address under **Channels > Website: WordPress**.

**Disconnect** in the same box clears the keys on this site only. To stop
the old keys working everywhere, create a new code and connect again.

## Manual setup

1. In the Samomind dashboard, open **Channels > Website: WordPress > Advanced: show
   keys for manual setup** and click **Create an ingest key**. The
   dashboard shows a key id (a UUID) and a secret (`smik_...`). The secret
   is shown only once. Creating a new key revokes the old one at once, so
   every connected site stops until it gets the new key.
2. In WordPress, open **Samomind > Settings**, and under **Advanced: enter
   keys manually** paste the secret and click **Save secret**. Paste the
   key id and click **Save Settings**. Leave the API base URL at
   `https://api.samomind.com` unless Samomind gives you a staging address.

   To keep the secret out of the database, put it in `wp-config.php`
   instead; the constant wins and the field becomes read-only:

   ```php
   define( 'SAMOMIND_API_SECRET', 'smik_...' );
   ```

3. Open **Samomind > Status** and click **Connect**. The site appears in
   the dashboard, and the first full sync starts in the background. A
   refusal is shown with the API's own message and code.

The saved secret is never shown again, never logged, and only used to sign
requests (HMAC-SHA256, contract section 5.2). It is never sent.

## What is synced

Published, public, not password-protected:

- pages and posts
- public custom post types (public and publicly queryable; never
  attachments or WordPress internals)
- WooCommerce products when WooCommerce is active, except those with
  catalog visibility "hidden"; orders, carts and customers are never read

Per item: the post id, permalink, title, text (the rendered content with
shortcodes and blocks applied, reduced to plain text, plus the excerpt and,
for products, the short description), kind (page, post, product or
custom), modified time, and the names of its public taxonomy terms. Products
add price and stock status and, for the product cards in the chat, three card
fields: `image_url` (the main image at WooCommerce's thumbnail size, https
only, at most 2048 characters, else null), `price_display` (the price as the
shop shows it to a guest, without "(was ...)", "(some on sale)" or the suffix)
and `regular_price_display` (a simple or external product on sale). The API refuses a whole
body for one value that breaks a rule, so each is checked and sent as null
when it does. After the update to 0.4.1 every product is sent once more.

From 0.4.2, once the Samomind service advertises it, each product also
carries a `catalog` part (price, sale price, brand, GTIN, image, variants,
quantity rules and price breaks of two quantity pricing plugins) and the
shop sends `catalog_shop` (currency, price display, search address). The
service can ask the shop for a live price at
`POST /wp-json/samomind/v1/catalog/live`. See docs/CATALOG_CONTRACT.md.
Prices are always built as a logged-out visitor sees them.

From 0.5.0, once the Samomind service says it accepts them (`accepts`
"details_v1" in the connect and check-in answers), each item also carries
`details` (lists, allowed custom fields, weight and dimensions, rows of
two-column spec tables) and `tabs` (the text of the product page tabs a
visitor sees, except Reviews); products carry `category_paths` in the catalog
part. **Samomind > Details** lets the owner choose what is sent and previews it
for one item. Private fields (cost of goods, wholesale prices, stock counts,
supplier fields, anything that looks like an email address or a phone
number) are never sent and cannot be turned on. The brand is read from
WooCommerce's brand list or the shop's own brand list. See
docs/CATALOG_CONTRACT.md ("Details v1").

**Samomind > Settings > What is synced** lists these post types. Posts,
pages and (with WooCommerce) products are ticked on a new install; the rest
start unticked. Sites that updated from 0.3.2 or earlier keep the types they
already sync, until the owner saves the settings form. Untick a type to stop syncing it: its published items
are queued for deletion and removed from Samomind in the background.
Ticking it again queues its published items to be sent again at once. A
post type registered later, or WooCommerce activated later, is listed but
unticked until you tick it.

Never sent: drafts, scheduled, pending, private or password-protected
content, users, visitors, comments, form entries, orders, media files.

When content changes:

| On the site | Request |
|---|---|
| publish or update, in any editor or page builder | `/documents` (30 seconds after the last save, batched) |
| trash, unpublish, make private, add a password, delete | `/documents/delete` |
| connect, "Sync now" | full sync: `/sync begin`, `/documents` batches, `/sync complete`, then reconcile |
| daily | `/checkin`, then `/reconcile` |
| uninstall, "Disconnect", `wp samomind disconnect` | `/disconnect` (Samomind removes this site's documents) |
| deactivate | nothing; scheduled work stops until you reactivate |

Background work runs on Action Scheduler when WooCommerce provides it,
otherwise on WP-Cron. WP-Cron runs when the site gets visits; on a quiet
site, use a real cron job (`wp cron event run --due-now`).

If the site is disconnected in the Samomind dashboard, the dashboard wins:
the plugin forgets the connection, sends nothing more, and shows
"Disconnected from the Samomind dashboard." with a **Connect** button. It
never reconnects by itself.

The **Status** page shows the connection, how many items are included on
this site (published items of the ticked types), sync progress, the last
full sync's counts, the pages that may be incomplete, and the last 200
requests (time, endpoint, HTTP status, code; never bodies). Opening it
also checks in with Samomind (at most once a minute), so a disconnect made
in the dashboard shows at once. The Samomind API does not report the
indexed page count to the plugin; the dashboard shows it.

### Page builders

The text sent is what a visitor sees. For each page the plugin picks the
builder it was made with and asks that builder to render it, then reduces
the result to plain text.

| Editor | How it is read |
|---|---|
| Block editor, Classic editor | rendered like the theme does |
| Elementor | Elementor's own renderer |
| Beaver Builder | `FLBuilder::render_content_by_id()` |
| Divi 4 and 5 | rendered when Divi's shortcodes or blocks are loaded; otherwise the shortcode tags are removed and the text between them kept (Divi 5: the text in the block data) |
| WPBakery | its mapped shortcodes are registered, then rendered |
| Avada / Fusion Builder | rendered when the `fusion_*` shortcodes are loaded; otherwise tags removed, text kept |
| Bricks | no public renderer: only the stored content is read, so most Bricks pages show as "may be incomplete" |
| Oxygen (classic) | the text in its shortcode data; JSON-only layouts cannot be read |

When a builder fails or is not active, the plugin falls back to the stored
content with shortcode tags removed; raw shortcodes are never sent.

**Pages that may be incomplete** (Status page) lists pages where the
builder failed or was not active, shortcodes did not render, or a large page
produced almost no text. Open the listed page and ask the assistant about
it. A developer can supply the text for a page:

```php
add_filter( 'SAMOMIND/content/text', function ( $text, $post ) {
	return 123 === $post->ID ? 'The text the assistant should know.' : $text;
}, 10, 2 );
```

Another builder's storage meta key can be added with
`SAMOMIND/sync/builder_meta_keys`, and the 30 second wait changed with
`SAMOMIND/sync/debounce_seconds`.

## Chat widget

Under **Samomind > Settings > Chat widget**, tick "Show the Samomind chat
widget on this site". Connecting with a code fills in the site key; for a
manual setup, enter it from **Channels > Website: WordPress > Advanced: show keys for
manual setup**. The plugin enqueues `https://widget.samomind.com/widget.js` in the
footer with the `defer` strategy and adds the key as `data-site-key` through
the `wp_script_attributes` filter, so there is no inline script and nothing
to paste. It is off by default, and never loads in the admin, on the login
page, in feeds, REST responses or previews. Allow the site address shown under
the setting in the Samomind dashboard (**Channels > Website: WordPress**) first.

The script is excluded from combine, minify and delay in WP Rocket
(`rocket_exclude_js`, `rocket_exclude_defer_js`, `rocket_delay_js_exclusions`),
LiteSpeed Cache (`litespeed_optimize_js_excludes`,
`litespeed_optm_js_defer_exc`) and Autoptimize
(`autoptimize_filter_js_exclude`), and its tag carries `data-no-optimize`,
`data-noptimize` and `data-cfasync="false"`. Since 0.3.2 it is also kept out of Hummingbird, Perfmatters and
FlyingPress (minify; its defer and delay filter names are unconfirmed, so also add
`widget.samomind.com` to its Delay JavaScript and Defer JavaScript exclusions), and the tag carries `data-jetpack-boost="ignore"`
and `nitro-exclude`. For any other optimiser, exclude `widget.samomind.com`
by hand.

## WP-CLI

```sh
wp samomind status
wp samomind connect
wp samomind sync          # full sync in the foreground
wp samomind reconcile
wp samomind checkin
wp samomind disconnect --yes
```

Each command runs the same code as the matching admin button.

## Filters

```php
// Post types to sync (default: post, page, product with WooCommerce; other types only when ticked).
add_filter( 'SAMOMIND/content/post_types', function ( $types ) {
	return array_diff( $types, array( 'event' ) );
} );

// Post ids never sent.
add_filter( 'SAMOMIND/content/excluded_ids', function ( $ids ) {
	$ids[] = 123;
	return $ids;
} );
```

The post types filter runs after the settings page's checklist, so code
can still add a type back or remove one. Attachments are never sent,
whatever the filter returns. After changing a
filter, click **Sync now** (new exclusions are removed at the next
reconcile).

## Uninstall

Deactivating sends nothing to Samomind: it only stops the scheduled work.
The documents stay in Samomind and the connection is kept, so reactivating
picks up where it left off, without a full sync. Edits made while the
plugin was inactive are caught by the next daily reconcile (or click
**Reconcile now**).

Deleting the plugin disconnects the site if it is still connected
(Samomind removes its documents), then removes every option, notice and
scheduled event it created.

## Development

```sh
composer install
composer lint     # PHPCS, WordPress Coding Standards (phpcs.xml.dist)
composer compat   # PHPCompatibilityWP, PHP 7.4 and up
composer plugin-check  # static checks of the WordPress.org Plugin Check tool
composer pot      # regenerate languages/samomind-ai-assistant.pot (needs WP-CLI)
composer test     # unit tests with Brain Monkey, no WordPress needed
composer smoke    # wp-env smoke test (Docker), then: npx @wordpress/env destroy
composer build    # build/samomind-ai-assistant-<version>.zip from HEAD, honouring .distignore
```

To release, set the same version in the plugin header (`Version:`) and
readme.txt (`Stable tag:`), commit, then push a tag `v<version>`. The
Release workflow runs the checks, builds the zip and attaches it to a
GitHub release. Nothing is published to WordPress.org.

No build step. The tests never call the API; the client is mocked.
