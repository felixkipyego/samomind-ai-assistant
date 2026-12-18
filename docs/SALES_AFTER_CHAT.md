# Sales after a chat (plugin 0.6.0)

When a visitor chats with the assistant and then pays for an order on the same shop
within 3 days, Samomind counts the order as "Bought after chatting". The plugin reports
only the order's total, currency and item count. Never the customer, an address, an
email or the products. No cookie, nothing sent. There is no setting for it.

Release only together with the booking shortcode, and only after the Samomind side of
this contract is live. Until then no shop has the cookie, so nothing is sent.

## The cookie (set by Samomind's widget, only read here)

`samomind_sale_ref`, value `sr1.` and 22 characters from `[A-Za-z0-9_-]`, first party,
`Path=/`, `SameSite=Lax`, `Secure` on https, `Max-Age=259200` (3 days). The widget sets it again after every
answer, so a later chat overwrites it and the last chat wins.

## What the plugin does

| Step | Hook | What happens |
|---|---|---|
| Save | `woocommerce_checkout_order_processed`, `woocommerce_store_api_checkout_order_processed` | A cookie value that matches the pattern is saved as `_samomind_sale_ref` (one `save()`), only when the order was created via `checkout` or `store-api`. Admin, REST and renewal orders get none. Anything else is ignored and never stored or logged. |
| Paid | `woocommerce_order_status_changed` | `$order->is_paid()` with a ref and no `_samomind_sale_reported`: set that meta (the time) and queue one job. Status flips cannot queue a second. |
| Send | `SAMOMIND/sales_job` (Action Scheduler or WP-Cron) | `POST /api/v1/plugin/sales`, signed by `SAMOMIND_Client`. |
| Refund | `woocommerce_order_fully_refunded` | For a reported order, once (`_samomind_sale_refunded`): `POST /api/v1/plugin/sales/refund` with `{"order": "<hash>"}`. Partial refunds are not reported. |

Payload of `/sales` (six fields, guarded by a test). `total` has the shop's own decimals, never more than 4: above 4 it is rounded half up to 4.

```json
{
  "ref": "sr1.AbCdEfGhIjKlMnOpQrStUv",
  "order": "<hex of hash_hmac('sha256', 'sale|<order id>', <connection secret>)>",
  "total": "2500.50",
  "currency": "KES",
  "items": 3,
  "paid_at": "2026-11-02T12:00:00Z"
}
```

## Answers

| Answer | What the plugin does |
|---|---|
| 200 or 202 (`{"counted": false}` too) | Done. No retry. |
| 401, 403 | Stop. The Status line shows the error. |
| 413 (too large), 422 (bad body) | Dropped, not retried. The Status line shows the error. |
| Other 4xx | Dropped, error shown. |
| 5xx, 429, timeout | Retry with backoff of 5 min, 30 min, 2 h and 8 h: at most 5 tries in about 10.5 hours. |

The idempotency key is the same on every try of one order.

## Status and privacy

Samomind > Status shows "Sales after a chat: On" with the time of the last report or the
last error. No order details. The WordPress privacy guide gets one paragraph about the
cookie and what is sent. The state is the option `samomind_sales_state`, removed on
uninstall.
