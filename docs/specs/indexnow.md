# Instant indexing (IndexNow)

The site tells the participating search engines which public addresses are new, changed or gone. One submission to
`https://api.indexnow.org/indexnow` reaches all of them. Opt-in: the setting `indexnow`, off by default.

## Before this change

Key, key file (`/<indexnow_key>.txt`) and the switch existed, but only a news item was announced: one HTTP request per item, inside the
admin's POST, the answer thrown away. Pages, collection items, news published or edited over MCP after their first publication, changed
addresses and deleted content were never announced, although the card in Search engines → Overview promises "a new or changed page".

## Design: compare, do not hook

Public addresses change in dozens of places (forms, builder, MCP, bulk actions, trash, undo of a Claude session, restore, schedule, a
password, a member group, a new slug, the news address, `url_slash`, a published language). A call in each is a call that gets forgotten.
Instead **one job compares what the sitemap lists now with what was reported last**:

- `Front\Seo::sitemapEntries()` is the one list of indexable addresses with their change date; `sitemapXml()` prints it and the job
  compares it. Drafts, scheduled, hidden, noindex, gated and password content is never in it, so it is never reported.
- `Core\IndexNow::run(App)` is the scheduler job `indexnow`, every 300 seconds, on cron and on visits.
- The table `indexnow_urls` holds what the engines know: `address_hash` (sha256 of the absolute address, primary key), `address`,
  `changed` (the change date reported, as a string, '' = none), `sent_at` (NULL = recorded, never sent).

| Compared | Result |
|---|---|
| listed, not in the table | new: send |
| listed, another `changed` | changed: send |
| in the table, no longer listed, same host | gone, hidden or moved: send once (the engine meets the 404, 410 or 301), then delete the row |
| in the table, another host | a domain move: never sent; the row is deleted together with the successful report of the new host (never before, or a failed request would leave an empty table, which is a baseline) |

Rules of the protocol and how they are kept:

- **No report of old changes.** An empty table means "just switched on": everything listed is recorded with `sent_at` NULL and nothing is
  sent. While the feature is off the job empties the table, so switching it on again starts afresh. The sitemap covers the rest.
- **After a domain move everything is new** under the new host and is reported once: the case the protocol allows for a whole site.
- **The same address at most every 10 minutes** (`COOLDOWN`): a changed address whose `sent_at` is younger waits for a later run and goes out
  with its latest state. Five quick saves make at most two reports.
- **At most 10,000 addresses per request** (`BATCH`); the rest goes with the next run.
- **Answers.** 200 and 202 = accepted, the table is updated only then. Anything else leaves the table alone, so nothing is lost, and the job
  waits: 429 the time of `Retry-After` (seconds or a date; at least 10 minutes, at most a day), everything else 15 minutes, 1 hour, 6 hours,
  then 24 hours by failures in a row. The third failure in a row records the event `indexnow.failed` (warning) once.
- **The key** (32 hex characters) and `keyLocation` are sent with every request; a site in a subfolder has its key file in that folder, which
  covers exactly its addresses.

The job sends nothing (`IndexNow::refusal()`, an English sentence passed through `t()` where it is shown) while: the demo is active, `indexing` is off, the
setting `site_url` is empty or is not what `Request::origin()` gives (it falls back to the visitor's Host header, which must never decide what is reported),
the site is a preview address, in maintenance mode, paused or archived (the engines would meet a 503), or its host is local (`localhost`, an IP
address, `.test`, `.local`, `.localhost`). With multisite on, "paused", "archived", a paused owner, a site being transferred and "preview address" are read from the
registry by the current table prefix and the host of `site_url` (the command-line cron has no `App::$site`); a prefix the registry does not know refuses. The table stays as it is, so what changed meanwhile is reported afterwards.

The state for people is the setting `indexnow_state` (JSON: `at`, `count`, `status`, `error`, `failures`, `wait`). It shows on the card in Search
engines → Overview and as a row of System status, and so in MCP `get_health`.

## What changes for existing behaviour

- The calls of `Seo::indexNow()` in `Modules\News` and `Core\Notifications` go, and the method with them. `news.announced_at` stays the mark of the webhook.
- **Imported content is reported** like any other new address, in one request. The old rule ("no IndexNow for an import") protected against one request per old item.
  The webhook still stays silent for imports; the help texts say so.
- The home page and the home pages of the languages get their `lastmod` in the sitemap; without it a changed home page would go unnoticed.
- Backup and restore: `indexnow_urls` is sent state, so it is in `Backup::NEVER_RESTORED`, `Sites::NOT_CLONED` and `Sites::TRANSFER_SKIP`. After a restore the job reports what the restore changed.

## Left out on purpose

- A button "report the whole site": the protocol is not meant for old content, and the sitemap does that job.
- A log of every submission: the table knows when each address was last sent, the state knows the last answer.
- Reports for a changed header, footer, component or look: they change every page and the content of none.

## Tests

- Unit: `IndexNow::plan()` (pure: listed, known, now → send, record, drop), `IndexNow::retryAfter()`, the waiting times, the local-host check.
- Integration against a fake receiver (`tools/fake/indexnow.php`): first run records and sends nothing; a published, changed, moved, hidden, trashed page, a collection
  item and a news item are reported; a draft save is not; cooldown; 429 and 403 keep the table and wait; off empties the table; another host.
- Site: the sitemap is unchanged except for the `lastmod` of home pages; the overview card and System status show the state.
