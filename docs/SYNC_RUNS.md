# Full sync runs

How the plugin starts, carries on and counts a full sync. It changes no request
shape: the push, check-in, cart and page item shapes are as in `API_CONTRACT.md`.

## A run the plugin starts begins at the first item

Sync now, Connect, the 0.4.1 product re-send, the 0.4.2 catalog re-send, the
0.5.0 details re-send and the one-time repair all start a new run. A new run
always starts at the first item (cursor 0).

The cursor that `/sync` `begin` returns is **not used**. Why: the server
(`backend/app/ingest/push.py`, `sync()`) answers `begin` with its stored
`{"state": "in_progress", "cursor": X}` whenever the source's last run never
sent `complete`. The begin request carries no run id, so the server cannot tell
an old run from a new one, and the plugin cannot either. Starting at X would
skip every item before X and still end "Complete".

Decision: the returned cursor has no safe use left. A cursor only helps when it
belongs to the run that is going on, and the plugin already has that one: its
own saved cursor.

## The plugin's own interrupted run carries on

A run that was interrupted (a page load that ended, a cron run, an update, a
deactivation, a lost connection) keeps its state in the `samomind_sync` option:
run id, `begun`, cursor and counts. The next worker run goes on after that
cursor. `complete` is sent only after the last item.

## What a run counts

For every candidate item (published, not password protected, of a ticked type)
the run records one of:

- sent: in a batch, then accepted (changed), unchanged or refused by the server;
- not sendable: `get_document()` turned it down. The reason is kept: hidden from
  the catalog, out of stock and hidden by the shop, left out by a filter, no
  longer published.

Checked = sent + not sendable. The bar is checked / total. "Complete" means the
run reached the last item; the Status page says so when the number of items at
the end differs from the number at the start. A run that stops early says
"Stopped" and why (the plan's page limit, an error). The Status page, the
Documents line and `wp samomind status` read the same numbers
(`SAMOMIND_Sync::summary_line()`).

## The one-time repair

Runs of versions before 0.5.0 could start at an older run's cursor and did not
count what they checked. When 0.5.0 loads on a connected site whose last full
sync came from such a run (or stopped early), the plugin starts one full sync of
every type by itself, through the normal batches, limits and scheduler. The
option `samomind_sync_repair` records that it is done. A full run of every type
that is already going (for example the details re-send) is the repair, so no
second run starts. A site that never synced has nothing to repair.
