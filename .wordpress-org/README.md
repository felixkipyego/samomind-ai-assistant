# WordPress.org assets

These images go to the SVN `assets/` folder (a sibling of `trunk/`), not into
the plugin zip: `.distignore` leaves this folder out. Names and sizes are the
ones WordPress.org requires.

| File | What it is | Size |
|---|---|---|
| `icon-128x128.png`, `icon-256x256.png` | plugin icon: deep purple #300A6E tile with the white mark (`samomind-mark-dark.svg` from the Samomind logo pack) | 128 and 256 px square |
| `banner-772x250.png`, `banner-1544x500.png` | page banner: deep purple #300A6E background, the white lockup (`samomind-mono-white.svg`) and the line "Answers your visitors from your own site" | 772 x 250 and 1544 x 500 px |
| `screenshot-1.png` | Samomind > Settings in 0.5.0 on a new made-up site: the Connect box, the closed Advanced fold, What is synced and the Chat widget card (demo site "Acme Studio" shown as https://acme-studio.example, plugin not connected, no keys, codes or secrets), taken on WordPress 7.2 RC5 with WooCommerce 11.3.0 | 1280 x 1095 |
| `screenshot-2.png` | Samomind > Details, Products tab, top part: the info line, Brand, Product lists and Product fields with made-up brands, lists and fields (same demo site) | 1280 x 1582 |
| `screenshot-3.png` | Samomind > Status on the connected demo site: Connection, Sync, Product details and the request log. Samomind's answers were faked by a temporary mu-plugin that is not committed | 1280 x 2106 |
| `screenshot-4.png` | the chat widget's welcome screen with suggested questions on https://demo.samomind.com (Felix's test shop "Brightfield Basics", made-up products) | 1280 x 800 |
| `screenshot-5.png` | one answer in the grey bubble with its source link and a product card with photo and price, same shop (the question "How long does shipping take, and do you have any hoodies?") | 1280 x 800 |
| `screenshot-6.png` | the widget on a phone-sized screen (390 x 844 at 2x), same shop | 780 x 1688 |
| `screenshot-7.png` | the whole "Order status in the chat" card on Samomind > Settings, from its heading to "Save order status settings" (demo site, order status off, terms not accepted). The same file as the old screenshot-6.png: that screen has not changed since 26 Nov 2026 | 1280 x 1112 |

A screenshot's number matches its line under `== Screenshots ==` in
readme.txt. The logo files are Samomind's own artwork, taken from the Samomind logo pack, rasterised as they are and never redrawn; the wordmark is not retyped.
