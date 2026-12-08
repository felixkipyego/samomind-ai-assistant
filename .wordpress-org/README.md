# WordPress.org assets

These images go to the SVN `assets/` folder (a sibling of `trunk/`), not into
the plugin zip: `.distignore` leaves this folder out. Names and sizes are the
ones WordPress.org requires.

| File | What it is | Size |
|---|---|---|
| `icon-128x128.png`, `icon-256x256.png` | plugin icon: deep purple #300A6E tile with the white mark (`samomind-mark-dark.svg` from the Samomind logo pack) | 128 and 256 px square |
| `banner-772x250.png`, `banner-1544x500.png` | page banner: deep purple #300A6E background, the white lockup (`samomind-mono-white.svg`) and the line "Answers your visitors from your own site" | 772 x 250 and 1544 x 500 px |
| `screenshot-1.png` | Samomind > Settings in 0.5.0 on a new made-up site: the Connect box, the closed Advanced fold, What is synced and the Chat widget card (demo site "Acme Studio" shown as https://acme-studio.example, plugin not connected, no keys, codes or secrets), taken on WordPress 7.2 RC5 with WooCommerce 11.3.0 | 1280 x 1095 |
| `screenshot-2.png` | Samomind > Details, Products tab, top part: the info line, the intro text, Brand, Product lists and Product fields with made-up brands (Sunvale, Brightwell, Norcell), lists and fields (same demo site) | 1280 x 1586 |
| `screenshot-3.png` | Samomind > Status on the connected demo site ("Acme Studio", 2 pages and 6 products), retaken on 8 Dec 2026 with the new Sync card ("Last full sync: all 8 items checked. 8 changed, 0 unchanged, 0 refused."): Connection, Sync and Product details, cut just below the Product details card. WordPress 7.2 RC6, WooCommerce 11.3.0. Samomind's answers were faked by a temporary mu-plugin that is not committed | 1280 x 1579 |
| `screenshot-4.png` | the floating chat window open over the shop page, showing its welcome screen ("Hi! I'm Samo, Brightfield Basics' AI assistant.") and the suggested questions, on https://demo.samomind.com (Felix's test shop "Brightfield Basics", made-up products). Retaken on 8 Dec 2026 after the F-47.1 deploy; the window is switched to floating with the window button in the chat header and a new chat is started. The shop page is blurred (see below) | 1280 x 800 |
| `screenshot-5.png` | the question "Show me shirts" answered with a list of matching products (header "4 Tshirts", a Category chip, the sort control and cards with photo, price, stock and View product), in the floating window, same shop. One floating window cannot show a source-link answer and a product list together, so the caption names only the product list. ("Show me hoodies" gives the header "1 hoodies", a SamoMind singular and plural defect, so it is not used.) | 1280 x 800 |
| `screenshot-6.png` | the question "Show me everything under $30" answered with a list (header "6 items", the chip "Price: under $30.00", the sort control and cards with Sale labels, prices and stock), in the floating window, same shop | 1280 x 800 |
| `screenshot-7.png` | the chat open on a phone-sized screen (390 x 844 at 2x) on the Hoodie with Zipper page, with the question "How much is this one?", its answer and the single-product card with Material, Zipper, Quantity, Add to cart and View product, same shop. On a phone the chat fills the screen, so nothing is blurred | 780 x 1688 |
| `screenshot-8.png` | the whole "Order status in the chat" card on Samomind > Settings, from its heading to "Save order status settings" (demo site, order status off, terms not accepted). The same file as the old screenshot-7.png: that screen has not changed since 26 Nov 2026 | 1280 x 1112 |

All eight screenshots (except 7) have the same blur outside the part the caption is about: a Gaussian blur of 3 px at 1280 px wide, a 4% white veil and a soft edge of about 10 px. The chat pictures keep the floating window with its shadow and the chat button sharp. The admin pictures keep the Samomind screen's content area sharp and blur the WordPress menu and admin bar. The unblurred sources are not committed.

A screenshot's number matches its line under `== Screenshots ==` in
readme.txt. The logo files are Samomind's own artwork, taken from the Samomind logo pack, rasterised as they are and never redrawn; the wordmark is not retyped.
