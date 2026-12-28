> Copy of SamoMind docs/design/F-45-plugin-0.4.2-contract.md at 774701ad7db53508c1018ccd4dd361150f119cfe (SamoMind main). It holds section 5.11 ("Any" variations) on top of 5.10 (A7, category_paths, details v1). The details fields are specified in SamoMind docs/ingest/PUSH_INGESTION_DESIGN.md section 5.8. Do not edit above the "Plugin-side rules" section: change it in SamoMind and copy it again.

# F-45 plugin 0.4.2 contract (catalog fields and the live check)

Felix, 5 Dec 2026. Written for the plugin session. It is section 5 of `docs/design/F-45-catalog-search.md` and must stay identical to it. Section numbers 7 (live check, backend), 20 (rollout) and 22 (open questions) below refer to that file. Nothing here is built. The plugin repo is not edited by the golive session.

### 5.1 What the plugin sends, in one paragraph

Plugin 0.4.2 adds a `catalog` object to each product document it pushes, a `catalog_shop` object to each push request and to connect and check-in, and one new signed endpoint for the live check. It sends the catalog part only when the backend has advertised it (5.2). It never sends role-based, wholesale or customer-specific prices (Q3). It sends no stock quantities in v1, only the status. Everything below is plain data. No HTML.

### 5.2 Versioning and the handshake (the push models are `extra="forbid"`)

The push schemas refuse unknown fields (`backend/app/ingest/push_schemas.py:22-24`), so an old backend refuses a body with a new field, and a new backend must not break an old plugin. The rules:

1. The backend advertises the catalog API version in the connect response and the check-in response, as a new optional field `catalog`:
   `"catalog": {"api": ["1"], "resend": false}`
   It is present ONLY when `catalog_search` is Testing or Live for that tenant. Today the only advertised value is `supported_api_versions` in the check-in response (`push_schemas.py:202-205`); the plugin ignores response keys it does not read (`class-samomind-connection.php:300-330,435-445`), so old plugins are unaffected.
2. The plugin sends `catalog` and `catalog_shop` ONLY when the last connect or check-in response contained `catalog.api` with a version it speaks ("1"). Otherwise it sends exactly what 0.4.1 sends.
3. `resend: true` in a check-in response means "send the catalog part for every product again". The backend sets it when the switch has just been turned on for the tenant, and clears it when the plugin reports `catalog.resend_done` at the next check-in. The plugin does it with the cursor-based full sync restricted to products (the same pattern as `maybe_resend_products`, `sync.php:329-383`), at the plugin's own pace.
4. The plugin reports `catalog` capabilities in connect and check-in (added to the capabilities object, which today holds only `orders`, `push_schemas.py:44-66`):
   ```
   "capabilities": {
     "orders": { ...as today... },
     "catalog": {
       "api": 1,
       "live_check": true,
       "pricing_plugin": "tiered_pricing_table" | "wpc_price_by_quantity" | "none" | "other",
       "resend_done": false
     }
   }
   ```
   `pricing_plugin` is `other` when the shop has a pricing plugin the plugin cannot read, `none` when it has no quantity pricing plugin.
5. A shop on plugin 0.4.1 or older keeps today's behaviour fully. `catalog_search` is not offered for it, and Admin > Features shows the reason "needs plugin 0.4.2". The backend decides this from `sources.config.connector_version` and `sources.config.capabilities.catalog`.
6. Backend first, always. The backend is deployed with the catalog accept path before plugin 0.4.2 is released (section 20). A plugin must never send a catalog part to a backend that did not advertise it.

### 5.3 The JSON

The document-level field is `catalog`. It is a sibling of `fields`, not inside it. The backend accepts it as a bounded object (at most 256 KB serialized) and validates it in the apply step, so a bad catalog part never refuses the whole push (the document is applied for text, the catalog part is dropped, and the response lists the code `catalog_invalid` for that external id).

Request level, beside `source_id`, `documents` and `sync_cursor`:

```json
"catalog_shop": {
  "currency": "KES",
  "price_format": {
    "decimals": 2,
    "decimal_sep": ".",
    "thousand_sep": ",",
    "symbol": "KSh",
    "symbol_pos": "left"
  },
  "tax_display": "incl",
  "search_url_template": "https://shop.example/?s={q}&post_type=product"
}
```

- `symbol_pos` is one of `left`, `right`, `left_space`, `right_space` (WooCommerce `woocommerce_currency_pos`).
- `tax_display` is `incl`, `excl` or `unknown` (`woocommerce_tax_display_shop`). It says how the shop displays prices.
- `search_url_template` is WooCommerce's default product search, `{home_url}/?s={q}&post_type=product`, sent by the plugin. It is https, the same host as the shop, and contains `{q}` exactly once. The backend fills `{q}` URL-encoded. Without it the "See all on the shop" link is hidden.
- The same object is sent as the top-level `catalog_shop` of the connect and check-in requests too (not inside `capabilities`).

Document level, for a product document (`kind: "product"`):

```json
"catalog": {
  "v": 1,
  "type": "variable",
  "price": "10000.00",
  "regular_price": "10000.00",
  "sale_price": null,
  "price_on_request": false,
  "availability": "in_stock",
  "brand": "Deye",
  "category_path": ["Inverters", "Single phase"],
  "tags": ["hybrid"],
  "sku": "SUN-5K-SG04LP1",
  "gtin": null,
  "position": 12,
  "image_url": "https://shop.example/wp-content/uploads/sun-5k-328x328.jpg",
  "attributes": [
    {"name": "Power", "slug": "pa_power", "values": ["5 kW"], "variation": true},
    {"name": "Phase", "slug": "pa_phase", "values": ["Single phase"], "variation": false}
  ],
  "options": [{"name": "Power", "values": ["5 kW", "8 kW"]}],
  "variants": [
    {
      "id": "1234",
      "sku": "SUN-5K",
      "url": "https://shop.example/product/sun-5k/?attribute_pa_power=5-kw",
      "image_url": "https://shop.example/wp-content/uploads/sun-5k-v-328x328.jpg",
      "options": {"Power": "5 kW"},
      "price": "10000.00",
      "regular_price": "10000.00",
      "sale_price": null,
      "availability": "in_stock",
      "qty_rules": {"min": 1, "max": null, "step": 1},
      "breaks": null
    }
  ],
  "qty_rules": {"min": 1, "max": null, "step": 1},
  "breaks": {
    "method": "whole_order",
    "bands": [
      {"from": 1,   "to": 100,  "unit_price": "10000.00"},
      {"from": 101, "to": 500,  "unit_price": "9500.00"},
      {"from": 501, "to": null, "unit_price": "8000.00"}
    ]
  },
  "pricing_plugin": "tiered_pricing_table",
  "variants_truncated": false
}
```

Field rules:

| Field | Rule |
|---|---|
| `v` | 1. The backend refuses (drops the catalog part) any other value. |
| `type` | `simple`, `variable`, `grouped`, `external`. A grouped product sends `variants: []`, a price range is not a price (send `price: null` and `price_on_request: false`; the backend shows the group's product link). |
| prices | Decimal strings with a dot, no symbol, no separators, in the shop's currency, exactly as the shop displays them to a guest (tax display setting applied, no role pricing). `null` when absent. A price the guest cannot see (price hidden) is `price: null` with `price_on_request: true`. |
| `sale_price` | Sent only while the sale is active now (dates checked by the plugin). |
| `availability` | `in_stock`, `out_of_stock`, `backorder`. No quantities in v1. |
| `brand` | The name of the first term in `product_brand` (WooCommerce 9.6 and later), else `null`. A third-party brand taxonomy is NOT read in v1. |
| `category_path` | Names, from the most general to the most specific, of one primary `product_cat` path. Brand and tags are separate fields (today they are mixed into `fields.categories`, so they cannot be told apart, `class-samomind-content.php:476-491`). |
| `gtin` | WooCommerce `global_unique_id` (`abstract-wc-product.php:74`), digits and dashes only. The minimum WooCommerce version that has it is NOT CONFIRMED (recalled as 9.2); the plugin sends `null` when the getter does not exist. |
| `position` | The product's `menu_order`. |
| `image_url` | https, at least 328 px wide when such a size exists (not the 150 px thumbnail), else the largest available, else `null`. |
| `attributes` | The shop's display names and values, in the shop's order. `variation: true` for attributes used to make variants. At most 30 attributes, 20 values each, 80 characters each. |
| `options` | The variation options with their values, in the shop's order (what the sizes grid shows). |
| `variants[].url` | The variant URL (the product URL with the attribute query), https, same host. |
| `variants[].options` | One value per option name. |
| `qty_rules` | `min` (default 1), `max` (`null` = none), `step` (default 1). The plugin reads `min` and `step` (`multiple_of`) the way the WooCommerce Store API computes them, through `Automattic\WooCommerce\StoreApi\Utilities\QuantityLimits` (`get_add_to_cart_limits`), for each product and each variation. `max` is sent ONLY when it comes from a real rule (sold individually, or a min/max plugin), never when it is the stock level or the 9999 default. A value that cannot be read reliably is not sent: `qty_rules` is `null` for that product or variant, and `null` means no pack-size card. The plugin session confirms the exact calls in WooCommerce's own code. |
| `breaks` | `null` when the product has no quantity pricing the plugin can read. `method` is `whole_order` (all units at the band's price) or `per_band` (each band priced separately). `bands` are sorted, start at 1, do not overlap, the last has `to: null`. Percentage tiers are converted to unit prices by the plugin (rounded to the shop's decimals). Role-only, wholesale and customer tiers are dropped. |
| `variants[].breaks` | Same shape as `breaks`, for a variant that has its own. When a variant has none, the product's `breaks` apply. |
| `pricing_plugin` | As in the capabilities object. |
| `variants_truncated` | `true` when the product had more variants than the limit (5.4). |

Prices that a quantity pricing plugin changes in the cart are NOT the catalog price. The `price` field is the base price a guest sees at quantity 1 (`get_price()` for the product page). The bands carry the rest.

### 5.4 Limits

| Limit | Value | When exceeded |
|---|---|---|
| Variants per product | 100 | The first 100 by `menu_order` are sent and `variants_truncated` is `true`. The backend shows the options it has and a "More on the shop" link. A quote for a variant that is not synced is answered from the live check (section 7) or not at all. |
| Bands per variant or product | 12 | The plugin sends no `breaks` for that product (so no quote) and the backend shows "Quantity discounts may apply at checkout." |
| Attributes, values | 30 and 20 | Extra ones are dropped by the plugin. |
| `catalog` object size | 256 KB serialized | The catalog part is dropped for that document (`catalog_invalid`). |
| Push body | 2 MiB, 50 documents (unchanged, `config.py:172-184`) | The plugin batches by bytes as it does today (`sync.php:986-1003`). A product with 100 variants and 12 bands is about 60 KB, so a batch of 50 can exceed 2 MiB: the plugin must split by bytes, not only by count. |

### 5.5 What the plugin must change about eligibility (carried from 0.4.1)

1. Honour `woocommerce_hide_out_of_stock_items`: an out-of-stock product is not eligible when it is on (queue a delete when a product goes out of stock). Out-of-stock variations are dropped by WooCommerce itself.
2. Hidden catalog visibility, private, password-protected, draft and excluded ids stay excluded (unchanged).
3. A product update that changes only a quantity-pricing plugin's meta must still queue a push. No hook exists for that today (`sync.php:493-500` watches only builder meta). The plugin session adds the two tier plugins' meta keys to the watched list, or hooks their save action.

### 5.6 Tier plugins: the normalized model and the adapter checklist

The normalized model is `breaks` and `qty_rules` above. The PLUGIN SESSION must answer each item below from the plugin's OWN code (install each plugin on a local site and read a product's post meta). Nothing here is confirmed: on 5 Dec 2026 no code of either plugin was installed locally and nothing was fetched from the network.

| # | Question to answer for "Tiered Pricing Table for WooCommerce" and for "WPC Price by Quantity" |
|---|---|
| 1 | Where the tiers are stored (post meta keys on the product and on each variation, global rules, category rules). |
| 2 | Whole order or per band: does a unit's price change for all units at a threshold, or only for the units above it? Is there a switch for it, and where is it stored? |
| 3 | Does the quantity count per variation, or across all variations of a product? |
| 4 | How percentage tiers are stored, and the base they apply to (regular price, sale price, price after another filter). |
| 5 | How sale prices interact with tiers (does a sale price replace the tier price or stack). |
| 6 | How role-only tiers are stored, so the adapter can drop them. A tier visible only to a role must never be sent. |
| 7 | What a guest can see on the product page (only that is public). |
| 8 | Whether `get_price()` returns the base price outside the cart (so the base price in `price` is right). |
| 9 | Which action or filter to hook so a change to the tiers queues a push (5.5 item 3). |
| 10 | The tested version range, and what the adapter does outside it (send no `breaks`, set `pricing_plugin: "other"`). |

A shop with any other pricing plugin: `breaks: null`, `pricing_plugin: "other"`. The backend then shows the base price plus "Quantity discounts may apply at checkout."

### 5.7 The live check endpoint (F-16), shop side

One new signed endpoint, copied from the orders pattern (`class-samomind-orders-rest.php:115-136,247-310`, `class-samomind-orders-auth.php:176-274`):

- `POST /wp-json/samomind/v1/catalog/live`, `permission_callback __return_true`, signature verified inside the handler.
- Headers: `X-SamoMind-Catalog-Key-Id`, `-Timestamp`, `-Nonce`, `-Signature` (`v1=<hex>`), `-Version` (`1`).
- Signed message: `samomind-catalog-v1\n<timestamp>\n<key_id>\n<nonce>\nPOST <path>\n<raw body>`, HMAC-SHA256. The label is its own, so a catalog signature is never valid for the orders endpoints or for ingest.
- Replay protection exactly as orders: clock window of 120 seconds, the nonce stored for 300 seconds with one INSERT against a UNIQUE key, stored only after the signature passes, fail closed.
- The response is signed with `samomind-catalog-v1-response\n<nonce>\n<status>\n<body>` in header `X-SamoMind-Catalog-Signature`. Today `serve_signed` signs only routes under `/samomind/v1/orders/` (`orders-rest.php:148-158,211-217`, NOT CONFIRMED beyond the read); the plugin session must extend that check to the catalog route.
- Request body: `{"request_id": "<uuid>", "ids": ["1234", "1235"]}`. At most 10 ids. No visitor data of any kind.
- Response body (public data only, as a guest sees it):

```json
{
  "items": [
    {
      "id": "1234",
      "found": true,
      "visible": true,
      "price": "10000.00",
      "regular_price": "10000.00",
      "sale_price": null,
      "availability": "in_stock",
      "qty_rules": {"min": 1, "max": null, "step": 1},
      "breaks": {"method": "whole_order", "bands": [ ... ]},
      "variants": [
        {"id": "1235", "price": "10000.00", "regular_price": "10000.00",
         "sale_price": null, "availability": "out_of_stock", "breaks": null}
      ]
    }
  ],
  "server_time": 1796400000
}
```

`found: false` or `visible: false` means the product is gone or hidden: the backend drops it from the list and corrects the count. The shop clamps the id count to its own ceiling (10).

The key (settled, `P3`): the live-check key is derived, not pasted. `key = HMAC-SHA256(ingest_secret, "samomind-catalog-live-v1")`, and the key id is `smck_` plus the first 12 hex characters of `SHA-256(key)`. Both sides can compute it, the label separates it from ingest signing, and a leaked live key reveals only public data. The backend reads the ingest secret, which it stores encrypted (the push signing reads it the same way to verify, `push.py` `_StoredKey.secret`). There is no fallback and no separate live secret. The key is the raw 32 bytes of the HMAC digest (not its hex text): the plugin computes `hash_hmac('sha256', 'samomind-catalog-live-v1', $ingest_secret, true)` and uses those raw bytes as the HMAC key for the request and response signatures; the key id hashes the same raw bytes.

The exact recipe (Felix, 5 Dec; both sides implement it the same way):

- `key_raw = HMAC-SHA256(key = the ingest secret as UTF-8 bytes, message = "samomind-catalog-live-v1" as UTF-8 bytes)`, 32 raw bytes (PHP: `hash_hmac('sha256', 'samomind-catalog-live-v1', $ingest_secret, true)`).
- `key_id = "smck_" + the first 12 lowercase hex characters of SHA-256(key_raw)`.
- Request and response signatures are `"v1=" + lowercase hex HMAC-SHA256(key = key_raw, message = the signed message above)`.

Test vector (a fake ingest secret, never a real one). The plugin tests against the same values, and `backend/tests/test_catalog_live_check.py` reproduces them:

```
ingest_secret   = test-vector-ingest-secret-not-real
key_raw (hex)   = d2aa4b2029c02c5349469f1a7fda3deee6ce5bc5acb102e2718228b5271b662f
key_id          = smck_6cbfcb61bb08
timestamp       = 1796400000
nonce           = 0123456789abcdef0123456789abcdef
path            = /wp-json/samomind/v1/catalog/live
body            = {"ids":["101","102"]}
request message = "samomind-catalog-v1\n1796400000\nsmck_6cbfcb61bb08\n0123456789abcdef0123456789abcdef\nPOST /wp-json/samomind/v1/catalog/live\n" + body
request sig     = v1=009bcaaf338c04066f393352c7c93431d03eb33bce3451423175a95d6854a1b2
response (nonce above, status 200, body {"items":[]}) sig
                = v1=699aa3c371f62a8a28e7b6aa9c4737a90f64b92968d079685f6417e3023f4aaa
```


### 5.8 The 0.4.1 leftover: `on_post_types_updated`

Today it is not cursor based: for each unticked type it loads every published id and writes one big queue option in the request that saves the settings (`sync.php:708-745`, `get_published_ids` content.php:846-860). With thousands of products that is one large array and one large write. Plugin 0.4.2 makes it cursor based like the full sync (`start_full_sync` and `get_candidate_ids` page by `ID > cursor LIMIT n`, `content.php:788-805`). It also stops queueing hidden products on re-tick (`get_included_ids` does not apply the hidden and excluded checks, so re-ticking queues pushes that become deletes later). Recorded as deferred from 0.4.1 in the plugin changelog.

### 5.9 Contract tests

The plugin's `tests/contract` validates its requests against `docs/openapi.json`. Phase B adds `catalog_shop`, `catalog` (as an object with documented properties), the new response fields and the live-check request and response shapes to the OpenAPI document (`make openapi`). The additive check must pass: all changes are new keys (`backend/scripts/check_openapi_additive.py`).


### 5.10 Plugin behaviour the backend accepts (F-45.1, 6 Dec 2026)

The plugin session reported rules its own copy of this contract keeps. SamoMind accepts all of them. None changes a field.

- **A1 (quantity rules), two differences.** (a) On a WooCommerce without QuantityLimits the plugin sends `min` 1, `max` null and `step` 1, and only when nothing could set a rule. (b) An unreadable `qty_rules` is left out, never sent as null. Both read as "no known rule": no pack card.
- **A4.** `capabilities.catalog` is also sent only after the backend advertised the catalog, like the `catalog` and `catalog_shop` parts.
- **A5.** After a 4xx answer, the plugin resends once without the catalog fields. The backend treats that push as a normal push without a catalog part.
- **A6.** The plugin builds the whole product document (text and fields) as a logged-out visitor, so no role price and no private field reaches the backend.
- **A7.** `brand` may come from the shop's own brand list (a custom taxonomy), not only from WooCommerce's `product_brand`. `attributes` may also carry public product taxonomies. The backend treats them as it treats any attribute or brand.
- **`category_paths` (optional, in the catalog part).** At most 10 paths of 1 to 10 names, each name 1 to 80 characters without control characters. The item's categories are the union of every name in every path. `category_path` stays for older plugins. The backend advertises `"category_paths"` inside `catalog.api` (`["1", "category_paths"]`) whenever the catalog advert is present; the plugin sends `category_paths` only after it sees it.
- **Details v1 (any post type).** After the connect or check-in response carries `"accepts": ["details_v1"]`, the plugin may send the top-level `details` and `tabs` fields of a document. They are not part of the catalog part. The backend takes them from any source the same way and uses them for answers and, for products, for facets and exact identifiers. The shapes, limits and drop reasons are in `docs/ingest/PUSH_INGESTION_DESIGN.md` section 5.8 (Details v1). An old plugin never sees the new keys; the backend ignores a plugin that never sends them.
- **Live check cap.** The backend asks the shop for at most `CATALOG_LIVE_MAX_VARIANTS` (default 200) variants in total per check, products shown first, so a shop with many variants per product is not asked for more than it can answer inside the backend's wait. Products beyond the cap keep their synced data. The request and response shapes do not change.

### 5.11 "Any" variations (27 Dec 2026, `D-F7-any-variations`)

A WooCommerce variation can leave an attribute open ("Any size"): one variation id then covers every value of that attribute, and the shopper picks the value. Until now the plugin sent such a product with no variants, so the chat sent it to the shop page. This is an **additive** change: a plugin that never sends a null value behaves exactly as before.

- **A variant says "any value" by sending `null` for that option name** in `variants[].options` (for example `{"Color": "Blue", "Size": null}`). Every other value stays a string.
- **The allowed values come from the product's own `options`.** The option named in a null must be listed there with at least one value (the shop's allowed values for it, at most 20). A null for an option that is missing from `options` or has no values makes the whole catalog part invalid: the product has no catalog row and the chat sends it to the shop page, as for any invalid part.
- **Two optional fields on an `options` entry**, read only for an option some variant leaves open: `slugs` (the shop's own value for each entry of `values`, same order and length, for example the term slugs `small`, `large`) and `param` (the shop's own add-to-cart key for the option, `attribute_pa_size`). When `slugs` is missing the shown value is sent to the shop's cart. When `param` is missing the chat uses `attribute_` plus the option name in lower case with dashes.
- **What the customer does.** On the website the card shows the variation as one choice ("Blue / Any size") and, once chosen, one pick list for each open option with the allowed values. Add to cart sends the variation id and `variation: [{attribute, value}]` to the Store API. On WhatsApp the open option is asked like any other option, with the allowed values, and the Checkout link carries `variation_id` and `attribute_pa_size=<value>`. Price and stock come from the matched variation, never from the pick.
- **Refused.** A pick that is not exactly one of the stored values, a missing pick, a repeated or extra option: the product card is refused (`expired`), and nothing is added.
- **Several variations fit.** The variation that names the chosen value wins over an open one that also fits (the shop's own order is the tie-break).
- One add-only migration (`e78c4f6b1d25`) stores the values on the item (`catalog_items.any_options`). The plugin hand-off is `ci-reports/plugin-any-spec.md` (the plugin session builds its side).

## Plugin-side rules (Felix, 5 Dec 2026), kept here

A1 is kept because two parts differ from SamoMind's text (see the last two bullets; SamoMind accepts both, section 5.10). A2, A2a and A3 are in SamoMind's file and were dropped. A4, A5 and A6 are listed in section 5.10 as accepted; their full text stays here.

A1. Quantity rules (replaces the qty_rules row of 5.3; settles open question 2):
  - Read each product's and each variation's minimum and step (multiple_of) the way WooCommerce's own Store API computes them: Automattic\WooCommerce\StoreApi\Utilities\QuantityLimits, get_add_to_cart_limits(). That covers any min/max plugin that uses WooCommerce's quantity filters, the official Min/Max Quantities extension included.
  - WooCommerce caps the maximum by the stock level, and defaults it to a large number (9999). So send `max` ONLY when it comes from a real rule (sold individually, or a min/max plugin's rule). Never send it when it equals the stock level, the default, or anything you cannot attribute to a rule. When in doubt, send `max: null`.
  - "No stock quantities in v1" must hold: no field, however named, may reveal a stock count.
  - If QuantityLimits is not available (older WooCommerce), or a value cannot be read reliably, send `qty_rules: {"min": 1, "max": null, "step": 1}` only when you know there are no rules. Otherwise send no `qty_rules` for that product.
  - Confirm all of this in WooCommerce's own code, and cite file:line in your report.

A4. EVERY new field is sent only after an advertisement. This applies to `catalog`, `catalog_shop` and `capabilities.catalog`, in pushes, connect and check-in alike. This is how 5.2 rule 2 reads for every field.
  - The first connect after install never carries them.
  - Until the backend advertises catalog.api "1", every request body must be exactly what 0.4.1 sends (only connector_version changes).

A5. Rollback safety (plugin-side behaviour, no new contract field):
  - If a request that carries any catalog field is refused as invalid (a 4xx validation error), forget the advertisement, resend that request ONCE without the catalog fields, and log one line with no data.
  - Send catalog fields again only after a later response advertises catalog.api "1".
  This keeps a shop syncing if the backend is ever rolled back.

A6. Product prices are always sent as a visitor sees them (Felix, 5 Dec 2026). The whole product document (text, fields price, price_display, regular_price_display, and the catalog part) is built as a logged-out visitor at the shop's base location, in any request, and the user is restored afterwards. This fixes a 0.4.1 leak where a push run in an admin request could carry a role price.
## Details v1 (Felix, 6 Dec 2026), the plugin's side

SamoMind built this to its own text, `docs/ingest/PUSH_INGESTION_DESIGN.md` section 5.8, which is the source of truth. This is what plugin 0.5.0 sends and when. Where SamoMind's built version is stricter, the plugin sends what passes (see "Where SamoMind's version differs").

- Version handshake: the connect and check-in responses carry an optional top-level `accepts` (list of strings). Send `details` and `tabs` only while it contains "details_v1". The catalog advert `catalog.api` may contain "category_paths": send `category_paths` only then. Ignore unknown response keys. Samomind takes these fields from any source (WordPress today, Shopify and others later), so the words in them are platform-neutral.
- On each pushed document (any post type), two new optional top-level fields:
  - `details`: at most 80 items, each:
    - `name` 1 to 140 characters (the label the shop shows);
    - `key` 1 to 100 characters, ^[A-Za-z0-9_.:-]+$ (taxonomy name, meta key, "std:weight", "std:dimensions", or "table:" plus a slug of the row name);
    - `values` 1 to 20 strings, each 1 to 300 characters, plain text (no "<" or ">");
    - `section` optional, up to 140 characters (tab title, table heading or list name);
    - `source` one of "list" (a taxonomy), "field" (a custom field), "table" (a row read from a spec table), "platform" (WooCommerce's own product data such as weight and dimensions);
    - `use` one of "filter", "text", "code" ("code" = an exact identifier such as an MPN or model number). On posts, pages and other non-product types `use` is always "text".
  - `tabs`: at most 10 items, each `title` (1 to 100 characters) and `text` (1 to 20,000 characters, plain text). Product tabs other than Description and Reviews.
- In the catalog part (products, after the catalog advert): `category_paths`, at most 10 paths of 1 to 10 names each (every category of the product, each with its ancestors, most general first). Keep sending `category_path` as today.
- Never duplicate what already has its own field: price, sale price, stock status, SKU and GTIN (catalog part), categories (fields.categories and the catalog part), the brand (catalog.brand), product attributes (catalog.attributes).
- Within the limits: if an item would pass 80 details, keep filters first, then codes, then text, in screen order; cut long values at a word boundary.

### Where SamoMind's version differs (found 6 Dec 2026, SamoMind 2bd2e1b)

1. A `<` or a `>` anywhere in a detail's name, section or value drops that detail. The design text says a lone `<` as in "< 5 mm" is fine; the built code refuses any angle bracket. The plugin sends neither character in details, and none in tabs.
2. A category path name is cut to 80 characters by the plugin (SamoMind refuses a longer one). The 0.4.2 `category_path` still allows 100.
3. The text of all tabs plus the document's own text stays within 200,000 characters. The plugin drops the last tab first when it would not fit, as SamoMind does.
4. `accepts` is in the connect and check-in responses always, not only while `catalog_search` is on. The plugin reads it on its own, apart from the catalog advert.
5. A repeated `key` keeps the first. The plugin joins the values of repeated table rows into one detail.
6. SamoMind asks the live check for at most 200 variants in total per check (`CATALOG_LIVE_MAX_VARIANTS`). The plugin changes nothing for it.

### Plugin-side rules for details (0.5.0)

D1. Fields from known field plugins and WooCommerce's public fields are sent by default. Other fields are listed with an example value and stay off until the owner turns them on. A never-send list can never be turned on: cost of goods, wholesale, role and customer-group prices, supplier fields, stock quantity and low stock level, total sales, purchase note, downloadable files, user ids, any value that looks like an email address or a phone number, and any key with password, secret, token or api key in it.
D2. The text of every product tab a logged-out visitor sees is sent, except Reviews, Description (the item's own text) and Additional information (it only repeats the attributes, weight and dimensions that have their own fields).
D3. Two-column tables in the description and in the tab texts become exact name and value pairs with `source` "table" and `use` "filter". A table with a row of three or more cells is not read. At most 60 rows an item.
D4. One coordinated round: SamoMind accepts first, then the plugin sends. One resend of the synced types follows when "details_v1" first appears, after an update, and after a save on the Details screen.
D5. If a request that carries `details`, `tabs` or `category_paths` is refused with a 400 or 422, the plugin stops sending them, sends that request again once without them (the catalog part stays), and sends them again only after a later response offers them.
A7. The brand is read, in this order, from: the owner's choice on the Details screen; WooCommerce's `product_brand`; the first list that exists for the product among `product_brands`, `pwb-brand`, `yith_product_brand`, `berocket_brand`, `brand`, `brands`; the `pa_brand` attribute. With several terms, the most specific one (no child among the product's terms) wins, then term order, then name. The list used for the brand is never also sent as a detail. A developer can change the list with the filter `SAMOMIND/catalog/brand_taxonomy`. This works against any SamoMind that takes `catalog.brand`.
A8. When two variations match the same choice (one on "Any", one fixed), WooCommerce picks the first child, not the one that names the value. So the plugin and the backend always send the variation id, and never rely on WooCommerce's own pick (checked on WooCommerce 11.3.0, 28 Dec 2026).

## Cart v1 and page item (Felix, 6 Dec 2026), the plugin's side

SamoMind builds its side of this at the same time, to this same text. The plugin sends it as follows.

### Cart v1

1. Handshake. The connect and check-in responses' `accepts` list gains "cart_v1". Send `capabilities.cart` ONLY while `accepts` contains "cart_v1" (read it the way "details_v1" is read).
2. `capabilities.cart`, in the connect and check-in requests, beside `capabilities.orders` and `capabilities.catalog`:

   ```
   {"cart": {"api": 1, "platform": "woocommerce", "add_to_cart": true,
             "cart_url": "https://shop.example/cart/",
             "checkout_url": "https://shop.example/checkout/",
             "store_api_url": "https://shop.example/wp-json/wc/store/v1/"}}
   ```

   Add to cart off (the Store API route is not there):

   ```
   {"cart": {"api": 1, "platform": "woocommerce", "add_to_cart": false, "reason": "store_api_missing",
             "cart_url": "https://shop.example/cart/",
             "checkout_url": "https://shop.example/checkout/",
             "store_api_url": "https://shop.example/wp-json/wc/store/v1/"}}
   ```

   - `api` 1; `platform` "woocommerce"; `add_to_cart` true or false; when false, `reason` (up to 64 characters, one of the words below).
   - `cart_url` = wc_get_cart_url(), `checkout_url` = wc_get_checkout_url(), `store_api_url` = rest_url( 'wc/store/v1/' ): absolute https, at most 500 characters, on the same host as the `site_url` sent (a "www." difference is fine). `store_api_url` ends with "/wc/store/v1/". An address that does not meet this is left out.
   - `add_to_cart` is true only when ALL hold: WooCommerce is active; the Store API route for adding to the cart is registered (looked up in the REST server's routes, no HTTP call); the cart and checkout pages are set and published; all three addresses are https and on the site's host. Otherwise false, with the first of these reasons that applies: "store_api_missing", "no_cart_page", "no_checkout_page", "not_https", "other_host". ("woocommerce_off" is not sent: with WooCommerce not active, `cart` is left out.)
3. SamoMind's current code refuses unknown capability keys with 422. So the plugin never sends `cart` without "cart_v1". If a request carrying `cart` gets 400 or 422, the plugin drops `cart`, sends that request once more without it, and logs a short note. It sends `cart` again after a later response offers "cart_v1".

### Page item

On the page of ONE published item of a synced post type (is_singular, public, not password-protected, not excluded by the owner), the plugin adds `data-samomind-page-item="<external id>"` to the widget's script tag: the same external id it pushes for that item (the post id as a string; 1 to 64 characters, [A-Za-z0-9_-]). Never on archives, search, the cart, checkout or account pages. It is the same for every visitor, so page caches stay correct. Developers can use the filter `SAMOMIND/embed/page_item` (return "" to leave it out). No handshake is needed: an older widget ignores unknown attributes.

### Spec table rows that are feature lists (the 0.5.0 fix-up)

A row read from a spec table is sent with `use` "text", not "filter", when its name starts with a digit or a list marker (a bullet, "-", "*"), is over 40 characters or over 6 words, or is mostly digits (a number with a unit, such as "150 Liters"), or when its value is over 60 characters or over 10 words. When most rows of one table read like that, the table is a feature list and all its rows are "text". These rows are still sent; only `use` changes.
