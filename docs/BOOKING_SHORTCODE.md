# The [samomind_booking] shortcode (0.6.0)

> **Samomind Bookings PR 5 is live (16 Dec 2026). Release 0.6.0 together with Samomind's sales side.** The calendar itself and
> the loader that reads `data-samomind-booking` and `data-chat` ship there. The
> readme's Stable tag stays on the last release until release day.

Source of the contract: Samomind's Bookings design, section 19.11.

## Attributes

| Attribute | Meaning | Prints as |
|---|---|---|
| `booking` | `inline` (default) or `button` | `data-booking` |
| `service` | A service slug | `data-service` |
| `person` | A person slug | `data-person` |
| `button_text` | The Book button text, plain text, at most 40 characters | `data-button-text` |

Example: `[samomind_booking service="site-visit" person="mary-wanjiku"]`

## Output

One element and nothing else:

```html
<div data-samomind-booking data-booking="..." data-service="..." data-person="..." data-button-text="..." data-via="wordpress"></div>
```

- Every value goes through `esc_attr`.
- `booking` is `inline` or `button`; anything else becomes `inline`. It is always printed.
- A slug that does not match `[a-z0-9-]{1,60}` is left out.
- `button_text` has its tags stripped, is trimmed and is cut at 40 characters. An empty one is left out.
- Unknown attributes are ignored. An attribute that is not set is not printed.
- `data-via="wordpress"` is always printed, last.

## The loader

The shortcode asks `SAMOMIND_Embed::ensure_loader()` for `widget.js`. It is the same
handle (`samomind-widget`), URL, `wp_script_attributes` filter and cache-plugin
exclusions as the chat, so WordPress prints one tag however many shortcodes (or the
chat) ask. The shortcode never prints a script.

| Chat widget setting | Site key | Script tag |
|---|---|---|
| on | valid | one tag, as for the chat |
| off | valid | one tag with `data-chat="off"` (hides the chat button) |
| any | missing or malformed | none |

The script is not added on pages a visitor does not see (admin, feeds, embeds,
previews, REST, JSON, login). The element is still printed there.

## Not connected (no valid site key)

A visitor sees nothing. A user who can `edit_posts` sees one line,
"Connect Samomind to show the booking calendar", linked to Samomind > Settings.

## Other rules

- Many shortcodes on one page: one element each, one script.
- The block editor shows the shortcode as text. There is no block.
- "Connected" means a valid site key is saved (the key is filled in when the site
  connects with a code).
- External services in `readme.txt` lists the script on shortcode pages and the
  calendar's requests. Check that text against PR 5 before release.

## Release steps (later)

See the report of the 0.6.0 task: build the zip with `sh bin/build-zip.sh` after
raising the Stable tag to 0.6.0 (the script refuses a zip while it differs from the
plugin header version), one SVN commit for trunk and tag, and the screenshots only if they change.
