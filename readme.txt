=== Samomind – AI Chatbot That Answers From Your Content ===
Contributors: samomind, kipyegofelix
Tags: ai chatbot, chatbot, woocommerce, order tracking, customer support
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.7.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

An AI assistant for your website and your WooCommerce shop. It answers from your own content, finds products and adds them to the cart in the chat.

== Description ==

Samomind answers your customers' questions from your own pages, posts and products, so your shop keeps selling when you are not there.

The plugin is free. It connects your site to Samomind, a hosted service that needs an account. Start with a 7-day free trial, no card needed. Plans and prices: https://samomind.com/pricing/.

= What Samomind does =

* **Answers from your content.** Every answer links to the page it came from.
* **You stay in control.** Choose which lists, fields and tabs it may use.
* **Hand over to a person.** Customers who want a human reach you by email.
* **Request forms.** Collect names, contacts and answers to your own questions.
* **Photos and voice notes.** Customers send a photo or a voice note and get an answer, on plans that include them.

= Built for WooCommerce shops =

* **Product search.** Customers find products by asking, with filters and sorting.
* **Product cards.** Photo, price, sale price and stock, right in the chat.
* **Add to cart.** Customers add a product to their own cart without leaving the chat.
* **Booking calendar.** Customers book a time on any page, or right in the chat.
* **Sales after a chat.** See which orders came after a chat.
* **Order status.** Customers check their own orders, once you switch it on.

= Set up in minutes =

Paste a connection code from your Samomind dashboard, click Connect and switch the chat on.

= Your data =

Only published, public content that is not password-protected is sent. Products hidden from the catalog are never sent. External services lists every request.

== External services ==

This plugin is the connector for Samomind, a hosted service of SoftwaresKe Ltd. It talks to two Samomind hosts: the Samomind API (`https://api.samomind.com`, or the API base URL an administrator sets) and, only if the chat widget is switched on, the widget host (`https://widget.samomind.com`).

Service: https://samomind.com
Terms of service: https://samomind.com/terms-and-conditions/
Privacy policy: https://samomind.com/privacy-policy/

**1. The Samomind API, from the server**

Nothing is sent when the plugin is installed or activated. Requests start only after an administrator saves an ingest key and clicks Connect (or runs `wp samomind connect`), or pastes a connection code and clicks Connect. Every request below except the connection code is a signed POST to `/api/v1/ingest/...` (sales reports go to `/api/v1/plugin/...`) with the API version, the key id, a timestamp, a request id and an HMAC signature in headers; the secret is never sent. WordPress adds its standard User-Agent (the WordPress version and this site's address), and Samomind sees the server's IP address.

* Connect with a code (`/api/v1/plugin/connect`): an unsigned HTTPS POST with the connection code the owner pasted, the site's home and site address, the plugin version and the WordPress version. Returns the public site key, an ingest key id, a new ingest secret and the API address, which the plugin saves in its settings (the secret is stored like a password and never shown again). The code is never saved or logged, and is sent only to an https address (plain http only for localhost).
* Connect, Reconnect (`/connect`): the site address, the word "wordpress", the plugin version and the WordPress version. Returns an id for this connection, the service's limits and the check-in interval.
* Check-in (`/checkin`): the connection id, the plugin version, the WordPress version and, if the last request failed, that error's code and message (up to 500 characters). When: about once a day from WP-Cron, on "Check in now", when an administrator opens Samomind > Status, or `wp samomind checkin`. Returns the connection status and the check-in interval.
* Sync (`/sync` and `/documents`): when a sync starts and finishes, and in batches between, for each published, public, not password-protected item of the post types ticked in Settings: post id, address, title, text (the content as plain text, the excerpt and, for products, the short description), type, last modified time and the names of its public categories and tags. Products add the price as the shop shows it, the regular price on sale, stock status and the main image address. When: on Connect, "Sync now" and `wp samomind sync`. Returns, per item, accepted, unchanged or refused.
* Changes (`/documents` and `/documents/delete`): when an item is published, edited, unpublished, trashed or deleted, or a post type is ticked or unticked. The first sends the item as above, the second only post ids, about 30 seconds after the last save.
* Reconcile (`/reconcile`): the post id and last modified time of every included item. When: daily after the check-in, "Reconcile now", `wp samomind reconcile`. Returns the ids Samomind lacks or holds out of date, which the plugin then sends.
* Product details (`/documents`, `/sync`, `/connect` and `/checkin`): only after the Samomind service says it accepts them, product items also carry the price and sale price as a visitor sees them, currency, whether prices show with or without tax, brand, barcode (GTIN), category and tag names, the main image address, variants with prices and options, minimum, maximum (only where a rule sets one) and step quantities, and the quantity price breaks of "Tiered Pricing Table for WooCommerce" and "WPC Price by Quantity" when active. The shop's search address is sent too. Never sent: stock counts, wholesale or role prices, customer data.
* Details (`/documents`): only after the Samomind service says it accepts them, each item can also carry its lists (categories, tags and your own lists), the custom fields you allow under Samomind > Details, and the text of the tabs a visitor sees. Products also carry weight, dimensions, every category with its parents, and the name and value rows of two-column specification tables. Never sent: cost of goods, wholesale, role or customer-group prices, supplier details, stock counts, total sales, purchase notes, download files, user ids, anything that looks like an email address or a phone number, anything named password, secret, token or key, and the Reviews tab.
* Add to cart (`/connect` and `/checkin`): only after the Samomind service accepts it, the addresses of your cart and checkout pages, so Add to cart in the chat puts the product in the customer's own cart on your site.
* Sales after a chat (`/api/v1/plugin/sales` and `/api/v1/plugin/sales/refund`): the widget sets a first-party cookie (`samomind_sale_ref`, 3 days) after the assistant answers. When an order paid within that time has the cookie, the plugin sends Samomind the order's total, currency and item count, with an anonymous order number. It never sends the customer or the products. A full refund is reported so the sale is removed.
* The page of a single item: that item's id is added to the chat widget's script tag so the assistant knows what the customer is looking at (only when the widget is on).
* Disconnect (`/disconnect`): the connection id and the reason, "admin" or "uninstall". When: an administrator clicks Disconnect, or the plugin is deleted while connected. Deactivating sends nothing.

Never sent: drafts, scheduled, private or password-protected content, users, comments, form entries, orders (except the sales report above), carts, customers, media files, the WordPress admin's data, or the list of other plugins.

**1b. Your shop, called by Samomind**

Once the Samomind service switches on the live price check, it calls your shop at `POST /wp-json/samomind/v1/catalog/live` with up to 10 product ids, when a customer asks about a product. Your shop answers with public product data. The request is signed with a key made from your ingest secret and is rejected when older than two minutes or repeated. The answer holds no customer data and no stock counts.

**2. The Samomind chat widget, from your visitors' browsers**

Only if an administrator ticks "Show the Samomind chat widget on this site" and saves a site key, or a page holds a `[samomind_booking]` shortcode and a site key is saved. The plugin then adds one script tag to the pages visitors see (never the admin, login page, feeds or REST responses). With the widget off, only the pages that hold the shortcode load anything from Samomind, and the chat button is hidden there.

* On every page view: the visitor's browser requests `widget.js` and `widget.css` from `https://widget.samomind.com`, and asks `https://api.samomind.com/api/v1/widget-appearance` for this site's colours and label, passing the site key. Samomind sees the visitor's IP address, browser user agent and the page address, as it does for the chat requests below.
* When a visitor opens the chat: the browser loads `chat.js` from `https://widget.samomind.com`, the service's own code.
* When a visitor chats: the browser sends the site key and a random visitor id to `/api/v1/session`, then each message the visitor types, with the conversation id, to `/api/v1/chat`. If the visitor opens their history or asks for a human, it also requests earlier conversations, or sends the name, email address or phone number typed into that form. The visitor id and conversation id stay in the visitor's browser (local storage); no cookie is set.
* With each chat message, the browser also sends the page the visitor is on: its address without the query and fragment, its title, the page item id the plugin prints on a single item's page (see section 1), and up to three product pages visited earlier in the same browser session (kept in the browser's session storage until the tab closes). Samomind ignores addresses that are not your own site and drops path parts that look like an email address or a long number.
* Photos and voice notes, only on plans that include them and only when a visitor attaches a photo or records a voice note (up to 60 seconds): the browser sends the file and an optional caption to `/api/v1/chat/media`. Samomind stores the file with the conversation, encrypted, and deletes it with the conversation. Your team can view the photos and play the voice notes in the Samomind dashboard. A photo of a sensitive document is not stored. Samomind passes the photo or the audio to its AI model provider, which reads the photo or turns the voice into text. The privacy policy above lists the kinds of providers Samomind uses.
* Booking calendar (the `[samomind_booking]` shortcode): the browser loads `booking.<hash>.js` from `https://widget.samomind.com` and asks `https://api.samomind.com/api/v1/booking-calendar` for this site's services and free times, passing the site key. When the visitor picks a time and presses Next, it starts a session and holds that time, keeps a visitor identifier in the browser's local storage and sends the browser's time zone. On Confirm it sends the details typed into the form, and Samomind emails the confirmation.
* Add to cart: the visitor's browser adds the product through your shop's own Store API, on your own site. It then tells Samomind that an add happened, with the product name, the option and the quantity (`/api/v1/conversations/{id}/goal-event`). The cart and the visitor are not sent.
* Request form (the Leads goal): on Send, the browser sends the name, the phone number or email address, the answers to your questions and the ticked consent to `/api/v1/conversations/{id}/lead`. Samomind stores them with the conversation and tells your team. Nothing is sent before Send.

**3. Order status in the chat (WooCommerce 8.2 or newer)**

Off by default. Only if an administrator ticks "Let customers check order status in the chat" under Samomind > Settings, accepts the order-data terms (the version, the administrator's user id and the time are recorded) and pastes an orders key from the Samomind dashboard. WooCommerce must be active; multisite networks are not supported. With this off, the plugin does nothing described in this section, except the short report below.

This is the one case where the plugin also **receives** requests from Samomind's servers: HTTPS POSTs to `/wp-json/samomind/v1/orders/` on this site. Each is signed with the orders key (separate from the ingest secret, never sent) with a timestamp and a one-time value; an unsigned or wrongly signed request is refused. The site also answers its own visitors' browsers at `/wp-json/samomind/v1/orders/account-proof` (same site, for a logged-in customer) and `admin-ajax.php?action=samomind_nonce`.

* When a customer asks about an order and types an order number and the billing email, or only an email address to see all their orders, Samomind sends this site what was typed, to be checked. If it matches, **this site's own WordPress mail** sends a 6-digit code to that address. The code is stored only as a hash, for 10 minutes by default.
* When the customer enters the code, Samomind sends it to be checked. If it is right, this site lets that one chat read that one order, or, after an email code, the orders of that email address, for 30 minutes by default. The email address is kept with the code for that time, then deleted.
* A logged-in customer can skip the email: the browser asks this site for a signed proof that the visitor is logged in (it names nobody), and this site records the login session. The customer then sees their account's orders. Logging out of the shop ends access at once.
* While access lasts, Samomind asks for the customer's orders. This site answers with the order number, status, dates, total and number of items and, only if you share them, the item names with product photo addresses, and the tracking carrier, number and link (from WooCommerce Shipment Tracking or Advanced Shipment Tracking). Never sent: addresses, phone numbers, email addresses, payment details, discounts, refunds, customer or order notes, the customer's name, or the orders of anyone else.
* Once order status is on, the connect and check-in requests of section 1 carry a short report: whether it and order history are on, the terms version, what is shared, the tracking plugin found, whether the shop uses WooCommerce's order tables, the WooCommerce version, how code emails are sent, and why it is off. Switching it off sends one last report.
* "Share tracking" is on and "Share item names" is off by default, and both are enforced on this site.
* Samomind does not store the email address, the code or orders. The plugin's request log never records them. No order data is sent unless a customer proves who they are, and no cookie is added.

No other outbound requests are made. There is no tracking, usage analytics or advertising. The plugin adds no links to your site's pages. When you switch the chat widget on, the chat window's footer shows "Powered by Samomind" with a link to https://samomind.com on plans that include it; it is left out on higher plans.

== Installation ==

1. In WordPress, go to Plugins > Add New Plugin, search for "Samomind" and click Install Now. (Or upload the zip under Plugins > Add New Plugin > Upload Plugin.)
2. Activate the plugin.
3. In the Samomind dashboard, open Channels, then Website: WordPress, and create a connection code. It works once and expires.
4. In WordPress, open Samomind > Settings, paste the code under "Connect to Samomind" and click Connect. The plugin sets itself up and the first sync starts in the background. If it asks you to finish in your dashboard, click Allow next to your website address under Channels > Website: WordPress.
5. Prefer to enter keys by hand? In the Samomind dashboard, open Channels > Website: WordPress > Advanced: show keys for manual setup. In WordPress, under "Advanced: enter keys manually" on Samomind > Settings, save the ingest key id and secret, then open Samomind > Status and click Connect. You can define `SAMOMIND_API_SECRET` in `wp-config.php` instead of saving the secret.
6. Optional, for WooCommerce 8.2 or newer: in the Samomind dashboard, open Orders > Setup and create an orders key. Under Samomind > Settings > Order status in the chat, paste it, accept the order-data terms, tick the box and save. Customers see all their orders after an email code once you have accepted the order-data terms version 2026-11-26. Then click Test connection in Orders > Setup.
7. Optional: to show the chat, tick "Show the Samomind chat widget on this site" under Samomind > Settings > Chat widget. Connecting with a code fills in the site key, and your site address must be allowed in the Samomind dashboard (Channels > Website: WordPress). There is nothing to paste into your theme or pages.

The full guide is at https://samomind.com/help/wordpress-plugin/.

== Frequently Asked Questions ==

= Do I need a Samomind account? =

Yes. The plugin is free, but it sends your content to your Samomind knowledge base, so you need a Samomind account and a connection code from the dashboard (Channels > Website: WordPress). Create an account at https://app.samomind.com. It starts with a 7-day free trial, and plans are on https://samomind.com/pricing/. Your Samomind plan sets how many pages the knowledge base holds; when the limit is reached the sync stops with `plan_page_cap` on Samomind > Status. Upgrade the plan or remove pages in the dashboard, then click "Sync now".

= Can I choose which fields and lists are sent? =

Yes. Open Samomind > Details. Lists, fields from known field plugins and spec tables are on by default. Fields the plugin could not identify are listed with an example value and stay off until you turn them on. Fields that hold private data, such as cost of goods or wholesale prices, are never sent and cannot be turned on. "Preview what we send" shows the result for one product or page.

= Does it work with a multi-currency plugin? =

The product data is sent in the shop's base currency only. Prices a currency switcher shows to a visitor are not sent. Product data and the live price check also need the shop address to start with https.

= What exactly is sent to Samomind? =

Only published, public content that is not password-protected, and only the post types ticked under Samomind > Settings > What is synced. Drafts, private content, users, comments, orders and customers are never part of the content sync. See "What is sent" above for the full list; order status is described under External services. The chat on your site also sends the page a visitor is on, photos and voice notes they attach, Add to cart reports and request forms they send; External services lists each one. Samomind > Status shows the last 200 requests (time, endpoint, HTTP status and error code); request bodies and credentials are never logged.

= Does it work with Elementor, Divi and other page builders? =

Yes. For each page the plugin finds the builder it was made with and asks that builder to render it, so the assistant gets the text visitors see. Elementor, Beaver Builder, Divi, WPBakery and Avada are supported, as are the block and Classic editors. Bricks and Oxygen keep their text in a form the plugin cannot render, so those pages may be sent with less text. If a builder fails or is switched off, the plugin sends the page's stored text instead and never sends raw shortcodes. Samomind > Status lists any pages that may be incomplete and why; a developer can supply the text of a page with the `SAMOMIND/content/text` filter.

= How quickly do changes show up in the assistant? =

A change is sent about 30 seconds after the last save (so several quick edits become one update), then Samomind indexes it. Stock and price changes made by orders, imports, the REST API, ERP or POS plugins and scheduled sales are sent the same way. A daily check-in and reconcile catches anything missed. If your site uses a page cache, clear it after you update the plugin: product pages tell the chat which product is open, and a cached page keeps its old widget tag until the cache is cleared. WP-Cron only runs when the site gets visits, so on a quiet site set up a real cron job that runs `wp cron event run --due-now`, or install WooCommerce, whose Action Scheduler runs the work.

= Will it slow down my site? =

No. All syncing runs in the background in small batches, never while a visitor loads a page. The only thing added to the front end is the chat widget script, and only if you turn it on under Samomind > Settings > Chat widget. It loads deferred in the footer.

= The chat widget does not show. What do I check? =

The setting is on and a site key is saved; your site address (shown under the setting) is allowed in the Samomind dashboard (Channels > Website: WordPress); and you are looking at a page on the front end, not the admin or a preview. The plugin keeps WP Rocket, LiteSpeed Cache, Autoptimize, SiteGround Speed Optimizer, Jetpack Boost, Hummingbird, Perfmatters and NitroPack from combining, minifying, deferring or delaying the widget script, and FlyingPress from minifying it. If you use FlyingPress, also add `widget.samomind.com` to its Delay JavaScript and Defer JavaScript exclusions. W3 Total Cache leaves the script alone unless you list it under its minify external files. With any other optimisation plugin, exclude `widget.samomind.com` from its JavaScript combine, minify, defer and delay options.

= Does Samomind see my customers' orders? =

Only a sale after a chat. When a visitor chats with the assistant and pays for an order on your shop within 3 days, Samomind counts it as "Bought after chatting". The plugin sends only the order's total, currency and item count, with an anonymous order number. It never sends the customer, an address, an email address or the products. A full refund removes the sale. No chat, no cookie, nothing sent. Order status in the chat is a separate, opt-in feature.

= How do I show the booking calendar? =

Put the shortcode on any page or post, for example `[samomind_booking service="site-visit" person="mary-wanjiku"]`. It shows your Samomind booking calendar in that place. `service` and `person` are slugs from your Samomind dashboard, and both are optional. Use `booking="button"` for a Book button instead of the calendar, and `button_text="Book a visit"` to change the button text (up to 40 characters). The site must be connected to Samomind. The calendar works with the chat widget on or off: with the chat off, the page shows only the calendar. You can use the shortcode more than once on a page.

= Can customers see all their orders in the chat? =

Yes, once you have accepted the updated order terms (version 2026-11-26) on Samomind > Settings. A customer types their email address, enters the 6-digit code your shop emails to them, and can then see the orders placed with that email address; a signed-in customer sees the orders of their account. A signed-in customer sees the orders of their account right away, without typing an order number. Nobody can see another email address's orders, and shops that have not accepted the updated terms keep the earlier one-order check.

= Notes for developers =

The plugin sends the first full sync when you connect, then updates as you publish, edit, trash or unpublish. A daily check-in and reconcile keeps Samomind and the site in step. The work runs in the background on Action Scheduler (with WooCommerce) or WP-Cron.

WP-CLI: `wp samomind status|connect|disconnect|sync|reconcile|checkin`.

You can change the post types with the `SAMOMIND/content/post_types` filter and leave out single posts with `SAMOMIND/content/excluded_ids`.

= What happens when I deactivate, delete or disconnect? =

Deactivating only stops the plugin's scheduled work. Nothing is sent, your documents stay in Samomind and the connection is kept, so reactivating carries on without a full sync; changes made while it was inactive are picked up by the next daily reconcile. Deleting the plugin disconnects the site if it is still connected (Samomind then removes the documents it received from this site) and removes all of the plugin's settings, logs and scheduled events. Disconnect on the Status page removes your content from Samomind but keeps the plugin and its settings. Disconnect in the "Connect to Samomind" box on Samomind > Settings clears the keys on this site only; to stop the old keys working everywhere, create a new code and connect again. If someone disconnects the site in the Samomind dashboard, the dashboard wins: the plugin stops sending, shows "Disconnected from the Samomind dashboard." on Samomind > Status and does not reconnect until you click Connect.

== Screenshots ==

1. Samomind > Settings: connect with a one-time code, choose what is synced and switch on the chat widget.
2. Samomind > Details: choose which lists, fields and product tabs are sent, with a preview for one item.
3. Samomind > Status: the connection, the sync and the product details.
4. The floating chat window's welcome screen, with suggested questions.
5. The floating chat window answering a product question with a list of matching products: cards with photo, price, stock and View product.
6. Product search in the floating chat window: a list with its header, a filter chip, a sort control and product cards with price, sale label and stock.
7. On a phone, on a product page: the product's details, Quantity and Add to cart in the chat.
8. Order status in the chat: the opt-in, the order-data terms, the orders key and what the assistant may say.

== Changelog ==

= 0.7.0 =
* New: Products with Any options can now be chosen in the chat. A variable product with an "Any size" style choice is sent with its variants, so the chat offers a pick list instead of sending the customer to the product page. After the update these products are sent again once, by themselves.

= 0.6.0 =
* New: the `[samomind_booking]` shortcode shows your Samomind booking calendar on any page or post, inline or as a Book button. It needs a connected site, and works with the chat widget on or off. External services now lists it.
* New: sales after a chat. When a visitor chats with the assistant and pays for an order within 3 days, the plugin reports only the order's total, currency and item count, so Samomind can show "Bought after chatting". Full refunds are removed. Nothing about the customer or the products is sent. External services and the privacy guide list it.

= 0.5.0 =
* New: Add to cart in the chat. The plugin tells Samomind the addresses of your cart and checkout pages and whether the WooCommerce Store API is ready, so a customer can add a product to their own cart from the chat. Samomind > Status shows "Add to cart in the chat: ready" or what to fix.
* New: on the page of a single item, the chat widget's script tag names that item, so the Samomind service can tell which item the customer is looking at.
* Fixed: a full sync always sends every item. It could start in the middle after an earlier sync that never finished. The Status page counts add up, and a site whose last sync missed items is repaired by itself after the update, with no button to press.
* Changed: the readme now describes what Samomind does and lists everything the chat sends from visitors' browsers: page details, photos, voice notes, Add to cart and request forms. Developer notes moved to the FAQ.
* Note: if your site uses a page cache, clear it after you update, so product pages carry the new widget tag.
* Fixed: lists of features and option tables in descriptions are sent as text, not as filters. Real specifications such as "Nominal Energy: 16 kWh" are still filters.
* Fixed: the Details screen's Save button now has the same space above it as other WordPress screens, and the note under it shows on every tab.
* New: Samomind > Details. Choose which lists, fields and product page tabs the assistant may use, besides the text. Lists and fields you turn on can become filters, so customers can ask for "batteries under 100,000". Fields from known field plugins are on by default. Fields we could not identify stay off until you turn them on. Private fields, such as cost of goods, are never sent. A preview shows what is sent for one product or page.
* New: specification tables. Two-column tables in product descriptions and tabs are read as name and value pairs.
* New: the text of the product page tabs a visitor sees is sent, except Reviews.
* New: every product category, with its parent categories, is sent, not only one.
* Fixed: the brand now comes from the shop's own brand list too (for example a "Brands" list), not only from WooCommerce's brand field.
* Changed: nothing new is sent until the Samomind service says it accepts it. After that, your items are sent once more in the background.

= 0.4.2 =
* New: richer product data for the Samomind assistant, once the Samomind service switches it on. Each product is sent with its price, sale price, brand, barcode (GTIN), image, variants and options, minimum and step quantities, and the quantity price breaks of the plugins "Tiered Pricing Table for WooCommerce" and "WPC Price by Quantity". The shop's currency, price display (with or without tax) and search address are sent too. No stock counts are sent. Nothing changes until the service switches it on, and after that every product is sent once more.
* New: live price check. When a customer asks about a product, Samomind can ask your shop for its current price and availability, so answers are up to date. It uses a signed request to your shop and returns public product data only.
* Fixed: product prices are always sent as a visitor sees them. Before, a change saved by a logged-in user could send that user's role price.
* Fixed: ticking or unticking the product type with thousands of products no longer loads them all at once. Hidden products and products hidden because they are out of stock (when your shop hides them) are no longer sent when a type is ticked again.
* Changed: products that WooCommerce hides when they are out of stock are removed from Samomind while they are sold out, and sent again when they are back in stock.

= 0.4.1 =
* New: product cards. Chat answers about your products can show a card with the photo and the price. After the update the plugin sends every product once more so the cards have their image and price.
* New: order history. After a 6-digit code emailed from your shop, or when signed in, a customer can see all their orders in the chat. It needs the updated order terms (version 2026-11-26): accept them on Samomind > Settings. Until you do, order status keeps working as before, one order at a time.
* Changed: the order total is now shown to a verified customer, and item names can come with their product photos.
* Changed: the Samomind dashboard's Install menu is now called Channels, with Website: WordPress. The plugin's texts follow.
* Fixed: the daily reconcile no longer uses more memory as the shop grows. On shops with thousands of products it used tens of megabytes; it now uses almost none.
* Changed: new short description and plugin description.

= 0.4.0 =
* New: order status in the chat, part of the Samomind service for WooCommerce 8.2 or newer. Customers check only their own orders, with a 6-digit code emailed from your shop or by being signed in. It is off until you switch it on and accept the order-data terms. You choose whether item names and tracking are shown. Works with the order tables (HPOS) on or off.
* New: connect with a code. Paste a one-time code from the Samomind dashboard under Samomind > Settings and the plugin sets itself up and starts the first sync. Entering keys by hand still works, under "Advanced".
* Changed: the API address must be https (plain http only for localhost).
* Fixed: the "WooCommerce is active, but products are not synced" notice now stays dismissed once you dismiss it.
* Changed: the notice about a paused or failing sync shows only on Samomind's own pages, the Plugins screen and the Dashboard, and goes away by itself once the problem is solved.
* Fixed: saving the key id or the API address when its setting was missing from the database could use up all memory. It now saves normally.

= 0.3.6 =
* Stock and price changes from orders, imports, the REST API and scheduled sales now reach the assistant within a minute. Clearer prices for sales and variable products. Hidden products are never sent.

= 0.3.5 =
* New name: Samomind. Signup is open to everyone. No change in behaviour.

= 0.3.4 =
* Escaping and autoload hardening for the WordPress.org review. Clearer External services section.

= 0.3.3 =
* New installs now sync only posts, pages and WooCommerce products by default; other content types can be ticked in Settings. Existing sites keep their current selection.

= 0.3.2 =
* Keeps the chat widget working with Jetpack Boost, Hummingbird, Perfmatters, FlyingPress and NitroPack optimisation.

= 0.3.1 =
* Keeps the chat widget working when SiteGround Speed Optimizer combines JavaScript files.

= 0.3.0 =
* The chat widget is now a setting: tick "Show the Samomind chat widget on this site" and enter the site key. The plugin loads the widget script itself, so nothing is pasted into the site and security scanners no longer flag an inline script.
* Sites that had pasted the old embed snippet keep their widget: the key is moved to the new setting on the first page load after the update.
* The widget script is kept out of WP Rocket, LiteSpeed Cache and Autoptimize combine, minify and delay options.
* Requires WordPress 6.4.

= 0.2.0 =
* Edits now reach the assistant: saves from any editor or page builder are queued, sent 30 seconds after the last save, and read fresh when sent.
* Page builder support: Elementor, Beaver Builder, Divi, WPBakery, Avada; Bricks and Oxygen read from stored content. Pages that may be incomplete are listed on the Status page.
* Ticking a post type again sends its items at once.
* The Status page checks in when opened, so a disconnect made in the Samomind dashboard shows immediately, and shows how many items are included on this site.

= 0.1.0 =
* First release: connect, full sync, event-driven updates and deletes, daily check-in and reconcile, request log, widget embed, WP-CLI commands.

== Upgrade Notice ==

= 0.7.0 =
Lets customers choose an "Any" option, such as any size, right in the chat. Such products are sent to Samomind again by themselves after the update.

= 0.6.0 =
Adds a booking calendar you can put on any page and reports orders that came after a chat. Nothing changes until you use them.

= 0.5.0 =
Adds the Details screen and a sync that always sends every item and repairs itself. If your site uses a page cache, clear it after you update. Update the Samomind service first if you run your own.

= 0.4.2 =
Prepares richer product data and a live price check for the Samomind service. Prices are now always sent as a visitor sees them. Update the Samomind service first if you run your own.

= 0.4.1 =
Adds product cards and order history in the chat. To let customers see all their orders, accept the updated order terms on the settings page. The dashboard's Install menu is now called Channels.

= 0.4.0 =
Adds order status in the chat for WooCommerce 8.2 or newer (off until you switch it on) and Connect with a code on the Settings page. Entering keys by hand still works.

= 0.3.6 =
Stock and price changes from orders, imports, the REST API and scheduled sales now reach the assistant within a minute. Clearer prices for sales and variable products. Hidden products are never sent.

= 0.3.5 =
New name: Samomind. Signup is open to everyone. No change in behaviour.

= 0.3.4 =
Hardening for the WordPress.org review and a clearer External services section. No change in behaviour.

= 0.3.3 =
New installs start with posts, pages and products only. Your current selection is kept and nothing already sent is removed.

= 0.3.2 =
Keeps the chat widget working with more optimisation plugins. If you use FlyingPress, also add widget.samomind.com to its Delay JavaScript and Defer JavaScript exclusions.

= 0.3.1 =
Fixes the chat widget disappearing on sites where SiteGround Speed Optimizer combines JavaScript files.

= 0.3.0 =
The chat widget is now a setting under Samomind > Settings > Chat widget. If you pasted the old snippet, it is converted for you. Requires WordPress 6.4.

= 0.2.0 =
Fixes edits that did not reach the assistant, adds page builder support and re-sends a post type when you tick it again.

= 0.1.0 =
First release.
