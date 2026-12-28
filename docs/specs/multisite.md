# Multisite: many sites of one owner

Decided on 29 October 2026 (`docs/DECISIONS.md`, Multisite). One install serves several sites of one owner – a freelancer's
studio, side business and course site – behind `TALEA_MULTISITE` (off by default). Several owners in one install (agencies) are
a later spec; the design below leaves room for it.

## Model

- **Owner = database.** Everything of one owner lives in one database. A second owner will be a second database, so nothing is
  ever shared across owners.
- **Site = table prefix.** Site 1 keeps the configured prefix (`tl_`); site *n* gets `tl{n}_` (`Sites::prefixFor()`). A site prefix
  never starts with the owner prefix: `Backup` and `Db::tablesSize()` select tables with `LIKE 'tl\_%'`, which must not catch
  `tl2_…`.
- **Owner tables** (`Db::OWNER_TABLES`) always use the owner prefix and are shared by every site: accounts and roles, media and
  folders, components, facts, the Claude connection (tokens, OAuth, agent sessions and journal) and the site registry
  (`sites`, `site_domains`). Every other table – pages, news, settings, jobs, stats, mail, media usage, add-on tables … – exists
  once per site prefix.
- `Db` knows both prefixes: `{pages}` expands with the site prefix, `{users}` with the owner prefix. Queries are written as before;
  a site can never read another site's rows. `Db::forSite()` opens the tables of another site on the same connection.
- A foreign key may point from a site table to an owner table (`news.author_id → users`), never the other way: an owner row
  cannot reference rows that exist once per site.

## Migrations

`Migrator::migrate()` runs the owner prefix first (owner tables and site 1), then every further site prefix. In a site run
`PrefixAdapter` sends owner table names to the owner prefix and skips every write to them (they were migrated in the owner run),
so a migration file is written once, as before. Raw SQL in a migration that touches an owner table skips it with
`MigrationSupport::ownerTableInSiteRun()` (the `table_prefix` option is the site prefix there). Index names of a further site get its prefix
(`tl2_uq_pages_slug`, `MigrationSupport::indexName()`), because PostgreSQL and SQLite want them unique in the whole database;
`Db::uniqueKeys()` keeps using the migration names. Any failure stops the run and the entrypoint refuses to start;
`bin/migrate --backup` dumps the whole database (every prefix) first.

## Per-site and owner-wide pieces

- **Cron:** `php system/docker.php cron` runs site 1 and then each further site in a child process (`cron <prefix>`), so static
  state never leaks between sites. Only live sites run, and site 1 always: the owner-wide jobs (`Scheduler::OWNER_JOBS`:
  backups, media sync, media staging, the undo journal, unused accounts) run only with it.
- **Page cache:** one folder per site: site 1 keeps `storage/cache/pages`, site *n* uses `storage/cache/pages-tl{n}_`.
- **Backups:** one file holds every prefix of the database; a restore puts back all sites at once. Rolling back a single site
  goes through site export and import. The file names its prefixes in a header line (`-- prefixes: tl_,tl2_`); a restore accepts exactly
  those (an older file without the line: the registry as it is now). Sites made after the backup are not in the restored registry, so their
  tables are dropped as part of the restore; a site removed since comes back (its tables are created first when missing: PostgreSQL and
  SQLite backups hold data only). The owner prefix is never dropped.
- **Media are owner rows, their use is per site:** `Core\MediaUsage::find()` (the Media library, the clean-up's unused list, the bulk delete,
  MCP `delete_media`) reads the places that can hold a file on every site of the owner that has tables: also one still being imported or whose
  import failed, paused, archived, or in the trash until its tables are dropped (it can be restored). A file any site uses is in use. A new
  column that can name a file goes into `MediaUsage::sources()` (or `olderSources()`) and, for a site's content, into `OwnerClone::CONTENT` or
  `OWNER_CONTENT`; a column that keeps no file gets a reason in `tests/Integration/MediaUsageSchemaTest.php`. `LinkHealing` and a class rename
  rewrite only the current site's own components; shared ones belong to every site.

## Routing and signing (phase 1, stage 1)

- `App::boot()` resolves the request's host through `site_domains` when `TALEA_MULTISITE` is on (never in the CLI, never without
  the flag: with it off the database is not asked). An unknown or trashed host is a plain 404; `/health` answers for site 1 on
  any host. `App::$site` carries the site row. The lifecycle lives in `Front\Kernel::siteLifecycle()`: paused = 503 for visitors,
  archived = 301 to the target's primary host or read-only: every request other than GET/HEAD answers 403, except a page password, unsubscribing and cancelling a booking (no GET route writes).
- `bin/migrate` is the startup guard: more than one site that is not trashed without the flag stops the container; with the flag
  and no domain on site 1, the host of `TALEA_SITE_URL` (or the `site_url` setting) becomes its primary domain.
- **Signing is bound by a per-site key, not by payloads.** Signed links (preview, form time stamp, page lock, share images …) all go
  through `Antispam::key()`. With `TALEA_SECRET_KEY` set it derives a key per site (`talea-signing|<secret>|<prefix>`; site 1 keeps
  the plain one), so no payload carries a site id and a link of one site is void on another by construction. Without the
  environment secret every site already has its own `secret_key` setting. Connector credentials keep using the environment secret
  directly: they are the owner's, not the site's. The same key seals the passwords and keys in the settings and the authenticator seeds
  (`Core\Vault`, only with the variable set): one key per install, the sealed value per site prefix (settings) and per owner (users).
  A passkey belongs to one host, so to one site: `user_passkeys.rp_id` records it (an owner table), and passkey-only sign-in counts
  only the keys of the site's own host.

## Shared components and facts, the inbox (phase 1, stage 3)

- `components.site_id` and `facts.site_id` (nullable): the site a row belongs to, or NULL = shared with every site of the owner. Rows that
  existed before belong to site 1. `Sites::currentId()` (the prefix's number, memoised) and `Sites::visible()` (`site_id IS NULL OR site_id = n`)
  are in every read; a component of another site is not found by number (`Components::byId`, the `/_component/<public id>` preview, MCP).
  New rows are written with `Components::create()` (the current site, or shared). With the flag off every row is site 1's and nothing changes.
- **Facts:** the unique key is `(fact_key, language, site_id)`, but a NULL never collides in a unique key (MySQL, PostgreSQL, SQLite), so
  "one shared row per key and language" is kept by `Facts::save()`, not by the database. A site's own row wins over the shared one with the
  same key and language (`Facts::all()` skips the shared row); saving with `shared = false` on a shared fact gives the site its own copy,
  deleting removes the site's own rows first and the shared row only when it has none. A translation follows its default row.
  `fact_history` is not split by site. **Components** go one way only: shared stays shared (other sites may use it); delete removes it for all.
- **Forms and shared components:** forms are a site's own rows (`forms`, enquiries). A shared component may hold no Form or form_embed
  element (`Components::formRefusal()`): sharing such a component is refused (admin and MCP `shared: true`), and so is saving or
  publishing a form into a shared one. The Forms list and `adoptAll` look at the site's own and shared components only, and rewrite only its own.
- **Cache:** a change to a shared row calls `Front\Cache::clearAll()` (`storage/cache/pages` and every `pages-*`), a local one `clear()`.
- **Clone:** `Sites::provision()` also copies the source's own components (new rows, new public ids) and facts, and repoints the
  `component` elements in the copied builds (pages, site parts, pop-ups, collections and their templates, the version history, saved
  sections, and the component copies themselves), the variants of the copied experiments, the version keys `component:<id>` and the origins
  of the forms placed in them. Shared rows are not copied. External connections (`connectors`, `agent_schedules`, `fleet_sites`) are not
  cloned: a copy would act in the clone's name. `Sites::add` skips a number whose prefix already has tables.
  Removing a site (`Sites::cleanup`) deletes its own components and facts (the site number may be given out again).
- **Inbox:** Enquiries and Bookings get "this site / all sites" (`sites=all`, administrators with more than one set-up site). Enquiries:
  `UNION ALL` of the sites' tables, paged and filtered like the list of one site; Bookings: the sites' agendas merged by time (people and
  services are per site, so those two filters are off). A row of another site names its site and opens there through the sign-in handoff
  (`Sites::landing()`: the handoff may carry an administration address to land on, validated, never a host).
- **Talea import:** `SiteImport` empties and fills owner tables (media, components, facts), which would delete the other sites' files and
  shared rows. It is refused (`SiteImport::refusal()`: the Import screen, the start and the batch itself) while the flag is on and more
  than one site is not in the trash. The Backups tab says a restore puts back every site.

## Claude (MCP) across sites (phase 1, stage 4)

- A connection (a token is an owner row) acts on the site whose host it calls. When the flag is on, `Server::withReason()` adds an optional
  `site` string (a site's public id) to every tool's schema except the site tools and the meta tools – exactly like `reason`, so the
  contract file `tools/contracts/mcp-tools.json` does not change for it. `Server::call` strips it and `Server::onSite()` resolves it among the
  owner's sites: unknown, trashed or not yet set up is an error result, never a silent fallback. The call then goes through `call()` again on a
  `Server` built for an `App` of that site (same configuration with `site_prefix`, the user and the connection signed in), so access, guardrails,
  the journal, the change log and the cache all hold for that site; a result that is an object names the site (`on_site`). Add-on tools refuse
  `site` (add-ons are loaded once for the called site). The runners (`run_read_tool`, `run_tool`, `run_destructive_tool`) take `site` too and
  pass it to the tool they run (a `site` inside `arguments` wins). **Known limit:** the listeners and filters an add-on registered at boot stay
  bound to the site the connection called, so an add-on event raised during a `site` call reaches the add-on's code of the calling site, not
  of the sibling; add-ons that react to content events should not be relied on across sites in phase 1.
- **Static state** switched for the call and put back afterwards: `Front\Cache` (page-cache folder), the time zone, `Core\Language` (site language
  and register), the memos of `Core\Slug` and `Core\Routes`. `Core\Facts` keys its memo by prefix by itself; `Sites::currentId()` is keyed by prefix.
- **Undo:** `agent_journal.site_prefix` (owner table, '' = the owner's own site) records the site an entry belongs to; `AgentJournal::undo`
  writes each row back on that site (same connection), so a session spanning several sites is taken back in one step.
- **Site tools** (`Mcp\Handlers\SiteTools`, only with the flag, administrators only, access "write" so a drafts-only or read-only connection cannot use
  them): `list_owner_sites` (read), `create_site`, `update_site` (name, status, redirect target), `trash_site` (destructive: `claude_destructive = 0` refuses it, and it routes through `run_destructive_tool`), `restore_site`, `add_site_domain`,
  `update_site_domain` (primary, redirect), `remove_site_domain` (destructive). `list_sites` and `get_site` belong to the fleet console.
  Results carry public ids only. The server instructions mention the `site` argument.
- **Per-connection site selection (`allowed_sites` on `oauth_codes` and `api_tokens`, migration `20261228100000`, TALEA-183):**
  When multisite is enabled, OAuth consent and personal-token creation require choosing at least one site among those the signed-in person may manage
  (only the called site is pre-selected); existing OAuth connections and personal tokens can be re-scoped in My account → AI connection with CSRF
  protection, effective on the next call, and never via MCP. Narrowing works directly; expanding the selection requires fresh password or passkey
  confirmation (`Auth::confirmOwn`). Connected OAuth apps show the union across all active logins of that client and apply updates to all of them
  (and pending codes) under a per-connection advisory lock (`ClaudeConnection::withConnectionLock`) shared with OAuth token refresh and code exchange.
  `NULL` keeps legacy/non-multisite connections unrestricted; any non-null empty or malformed
  value fails closed to no sites. Every MCP path enforces the intersection of the connection's selection and the user's current `Sites::limitedTo()` rights:
  `Server::user()` (401 on an unselected called site), `Server::onSite()` and `run_*` runners (unselected site answers like an unknown site),
  `list_owner_sites` (only selected sites), `SiteTools` (restricted connections cannot create or transfer sites and cannot read or manage unselected sites),
  `UploadLinks::receive` (403 once a site is removed), `MediaUsage` / `list_media_without_alt` (still protects files in use on other sites while redacting
  unselected site names), `AgentJournal` sessions/undo (hides and refuses sessions touching unselected sites), and `get_monthly_report` (filters unselected
  sites out of site 1's combined report). Refresh tokens preserve `allowed_sites`.

## Solopreneur additions (stage S)

What the freelancer with several sites still needed after phase 1. All of it needs `TALEA_MULTISITE` and an administrator; with the flag
off nothing of it exists (no tab, no setting, the element is neither offered nor printed).

- **Overview tab** (Sites area → Overview, `Core\SiteFigures`): one row per set-up site that is not in the trash, for 7 and 30 days, plus
  the totals: visitors, page views, enquiries, bookings, newsletter sign-ups and the conversion (enquiries + sign-ups per visitor). Each
  site is read through `Db::forSite()` with the Statistics screen's own query (`Report::glance`); only the bookings are counted here. The
  admin action is read-only (ParityTest: `read`); Claude gets the same numbers per site from `get_stats` with the `site` argument.
- **One monthly report** (`report_all_sites`, Settings → Reports, shown and saved on site 1 only; `Core\AllSitesReport`): site 1's report
  carries a section "Site: <name>" for each of the other set-up, not trashed sites (visits and page views against the month before,
  enquiries, sign-ups, bookings – counts only), and `MonthlyReport::runIfDue` of a further site answers "in the report of site 1" while
  the setting is on. The sections are part of the archived month (`sites` in `MonthlyReport::build`). Site 1's own report is the main
  body, so "a section per ready site" means the other sites. The setting lives in site 1's `settings`; a further site reads it from there
  (`AllSitesReport::coveredBySiteOne`).
- **Hub card** (`sites.card_summary` 300, `sites.card_image` 255, `sites.show_in_hub`; owner table, migration `20261102100047`): edited
  in the Sites area (Card on the other sites) and by MCP `update_site` (`card_summary`, `card_image`, `show_in_hub`; `list_owner_sites`
  returns `card`). The image is a `media/…` path (anything else is refused). `Sites::saveCard` clears every site's page cache, as do a
  site's state, trash and host name changes, because the cards show on the other sites.
- **Projects element** (`site_cards`, `Builder\Elements\SiteCards`, group Dynamic): the cards of the owner's OTHER sites that are set up,
  `live`, switched on for the hub and have a host name: name, summary, image (the page's image pass `Front\ImageHtml::complete` adds the
  dimensions) and a link to the primary host (scheme and port of the request, `Sites::originOn`). `Element::MULTISITE = true` marks it:
  `ElementSchema::disabledTypes()` leaves it out when the flag is off and `Renderer` prints nothing; a build that holds it stays. With one
  site (or no other card) it prints nothing; the builder shows a dashed notice.
- **Subscribers, all sites** (`sites=all`, `Core\SubscriberSites`): the same "this site / all sites" select as the inboxes; one row per
  e-mail address (compared in lower case) over the set-up sites' lists with a chip per site and its state (confirmed, awaiting
  confirmation); a chip of another site opens that site's Subscribers list through the handoff (`to=module=subscribers`). Read-only:
  deleting, sync and CSV stay per site.

## Several owners (agency, stage A) – Proposed

Decisions of the night build, marked **Proposed** for the owner's review. Needs `TALEA_MULTISITE` and `TALEA_OWNERS`; with the flag off
(or with only owner 1) nothing here is consulted and the install behaves as before.

- **Three classes of table.** `Db::INSTALL_TABLES` (`owners`) live under the install prefix (the configured `tl_`), `Db::OWNER_TABLES` under
  the owner's prefix, every other table under the site prefix. `Db` knows `installPrefix`, `ownerPrefix` and `prefix`; `table()` picks in that
  order, `forSite()` keeps the first two, `forOwner()` switches the owner (its site 1 is its owner prefix). The config `prefix` stays the
  install's; `owner_prefix` and `site_prefix` are optional.
- **Prefixes (`Owners::prefixFor`).** Owner 1 = the install prefix; owner *n* = install stem + letters (`tlb_`, `tlc_` … `tlz_`, `tlba_`); a
  further site of an owner = its prefix stem + number (`tlb2_`). Letters belong to owners and digits to sites, so no prefix starts with
  another and every `LIKE 'tlb\_%'` (backup, size, drop) is exact (unit test over 60 owners × 12 sites). The install prefix must be letters
  only to have further owners. `Owners::ownerOf()` reads the owner out of any prefix.
- **Registry.** `owners` (owner_id, public_id, name, kind person|organisation, prefix unique, status live|paused|archived, created_at,
  `ready_at`), migration `20261103100047`, row of owner 1 with the install prefix. `Owners::add` inserts a row only; cron
  (`Owners::provisionPending`, install's run) migrates, makes sure the owner's `sites` has its site 1 (the migration seeds it) and sets `ready_at`.
- **Migrations.** `Migrator::migrate`: install (owner 1: install tables, owner tables, site 1), owner 1's sites, then each further owner (its owner
  tables and site 1, then its sites). `PrefixAdapter`/`MigrationSupport`: an install table is made in the install run only and named with
  `install_prefix` everywhere; an owner table in each owner's own run. Index names carry the table's prefix unless it is the install's, so
  PostgreSQL and SQLite names stay unique database-wide (`tlb_uq_users_username`); `Db::keyName()` reads them back.
  `bin/migrate` refuses to start when further owners exist and `TALEA_OWNERS` is off.
- **Backup.** One file, header `-- prefixes: tl_,tlb_,tlb2_` (each owner followed by its sites). A restore accepts exactly the shapes of this
  install, drops the tables of owners and sites made after the backup (sites before their owner) and recreates the ones missing
  (`Migrator::migratePrefix` finds the owner from the prefix).
- **Routing.** `Sites::resolve` reads every set-up owner's `site_domains` in one `UNION ALL` and returns the owner prefix and status;
  `App::boot` sets `owner_prefix` and `site_prefix`. A host is unique in the whole install: `Owners::hostTaken` counts the hosts of all owners
  whatever their status. A paused owner answers 503 on all its hosts (admin too; `/health`, Claude's `/mcp`, its upload links and OAuth excepted), an archived owner 404; owner 1 can be
  neither (`Owners::setStatus`). The page cache folder is `pages-<site prefix>`; `Cache::clearAll()` clears only the owner being served.
- **Signing.** `Antispam::key()` derives a key for every site prefix but the install's own, so owner B's site 1 differs from owner A's.
  `TALEA_SITE_URL` locks only the install's site 1 (`SiteUrl::locked`).
- **Sessions.** The PHP session store is shared, so a session of a further owner carries `_owner`; an id presented on another owner's host
  (the cookie is host-only but a header is not) gets a fresh empty session and is left untouched. Without it a user number and password
  hash that two owners happen to share would sign one in as the other.
- **Cron.** `cron` runs owner 1's site 1, then children `cron <site>` for its sites and `cron <owner> <owner>` for each live further owner;
  that owner's run provisions its new sites and starts `cron <owner> <site>` for its live sites. A paused or archived owner runs nothing.
  The owner-wide jobs run once per owner (with its site 1); `backup` and `media_sync` only for owner 1.
- **Inside one owner, as before.** Sites list, switcher, inbox, overview, subscribers, MCP `site`, media usage, staging, provisioning, handoff
  all read the current owner's `sites` table. Only routing, `Owners`, migrations, backup and cron read another owner's registry.
- **Files of the install belong to owner 1 for now.** Backups and their off-site copy, exports/imports (the Import and export module, the staged
  WordPress file), the error log and the media archive are single folders of the install; for a further owner the screens, actions and
  jobs are refused (`Owners::sharedFilesRefusal`, `Module::INSTALL_FILE_ACTIONS`, `Transfer::availableTo`). Uploads have a folder per owner (below).
- **Further sites of one owner keep their import files apart.** `WpFile::useSite()` (set by `App::boot` from the routed site) gives a site other than the install's site 1
  its own folder `storage/import/site-<public id>/` (web import and migration check states, WordPress and Talea archives, uploads) and
  `storage/backups/site-<public id>/` for its exports; site 1 keeps the plain folders. Shared tables of the owner (users, media, components, facts) stay shared.
- **Isolation test** (`tests/Site/Multisite/OwnersIsolationTest.php`, `tests/Integration/OwnersTest.php`): two owners with the same page
  slugs, component names and media paths; public routes (page cache), search, sitemap, llms.txt, feed, admin lists, the other owner's component,
  session cookie replayed by hand, MCP tokens and `site`, signed preview links, handoff tokens, waiting files, backups and exports, owner
  state, cron and the start guard.

### Operators, owner administration, media per owner, cross-owner clone (stage B) – Proposed

- **Operators** are the administrators of owner 1 (`Owners::isOperator`: an unblocked administrator of owner 1 **asking from owner 1's own
  administration**). The row that stands for an operator inside a client owner is NOT one there: it is an ordinary administrator of that owner,
  because the client's own scripts (head code, components) run in the client's origin with that session. Operator powers – copying a site across
  owners, vouching for a host, adding a host without verification – exist only in owner 1's administration (the Owners area) and on an MCP
  connection of owner 1. Nothing is configured: a client owner has no operators of its own, and an editor of owner 1 is no operator.
- **Owners area** (Settings → Owners, `Admin\Modules\Owners`, only with `TALEA_OWNERS`, only in owner 1's administration; the module is
  not offered anywhere else and its actions answer like an unknown module). List: name, kind, state, sites, storage (tables of all its sites plus its
  media folder). Create: name, kind and the e-mail of the first administrator (`owners.admin_email`); the row is all the request writes, cron
  sets the owner up. Pause/archive/live through `Owners::setStatus` (owner 1 cannot be paused). Add the first host name to the owner's
  first site (`Sites::addDomain`, install-wide unique), then **Send the invitation**: `Owners::invite` makes the administrator in the owner's
  `users` (a password nobody knows) and mails a link valid for 3 days to the owner's first host, through the install's mail setup. Further host
  names and sites are the owner's own business. **Copy a site** (Owners → Copy a site) picks any set-up site of any owner and the owner that gets
  the copy; **Mark as verified** (owner → Host names waiting for verification) vouches for a client's host. The copy is also MCP `create_site`
  with `clone_of` and, for another owner, `owner` – on owner 1's connections only; the rest has no tool (ParityTest says so per action).
- **Cross-owner handoff** (`Owners::handoff`, action `handoff`): only an unblocked administrator of owner 1 asking from owner 1, for a live owner
  that is set up and a site of it that is set up. The token is written in the TARGET owner's `handoff_tokens` (so owner 1's
  and every other owner's table never know it), bound to that site and to the network of the person who asked (below), 60 seconds in UTC, single
  use (`Sites::claimHandoff`). It signs in the operator's row in the target owner (`Owners::operatorRow`), made on first use. It lands on the site's
  **preview host** when `TALEA_PREVIEW_DOMAIN` is set (the install controls that DNS), else on a **verified** host of the site; with neither there is
  nothing to open. Documented risk: with no preview domain the landing host is the client's own verified name.
- **Handoff tokens (every handoff, including central sign-in, site switcher, cross-owner operator access, primary-site passkey setup and remote passkey proofs) are bound to the target host, the initiating browser and the visitor network** (`handoff_tokens.target_host`, `flow_hash`, `network_hash`, `purpose`, `proof_kind`, `landing`, `context`; migration `20261229100000`). The target site first sets a first-party `HttpOnly; SameSite=Lax` flow cookie (`__Host-tl_auth_flow` on HTTPS at root path, else `tl_auth_flow`) and passes only its sha256 (`flow_hash`). The handoff token travels solely in a POST body (never in URLs, logs or Referer), is stored briefly in a `SameSite=Lax` claim cookie (`__Host-tl_handoff_claim` / `tl_handoff_claim`) and redeemed atomically on the target endpoint (`GET /admin/handoff` for login/switch/proof, or `step=save` / `step=verify` on `/admin/passkey_setup` and `/admin/proof`). A `proof` token can only be claimed when the exact same user is already signed in on the target site, and ceremony tokens (`passkey_setup`, `proof_start`) can never be redeemed on `/admin/handoff`.
- **Centralized sign-in via the primary website** (`Admin\CentralAuth`): in multisite, unauthenticated top-level visits to `/admin` on non-primary sites redirect (`303`, `Referrer-Policy: no-referrer`) to site 1's confirmed primary host after setting the target flow cookie. Signing in on the primary website for another site leaves no session and no `tl_remember` cookie on the primary website; a pre-existing primary session stays intact and requires an explicit CSRF-protected POST confirmation (`admin/central_confirm`). One passkey registered on the primary website signs in across all sites and provides remote passkey confirmation (`admin/proof_central`) for fresh-proof actions on non-primary sites. Legacy passkeys of other hosts remain usable locally during transition, and `/admin/local` provides local emergency access with identical authentication requirements (2FA, passkey-only, lockout, rate limits). Changing site 1's primary host warns and requires fresh confirmation in admin (and is refused via MCP while passkeys depend on it). Members (`Core\Members`) remain local per site.
- **"Stay signed in" goes along.** The `tl_remember` cookie is host-only, so a switch hands the right over: when the asking browser holds a
  valid one of the signed-in account (`Auth::rememberGrant`), the token row keeps its expiry (UTC, the sites may differ in time zone) and
  the account's fingerprint (`handoff_tokens.remember`, never in the address). The target sets a token and cookie of its own with that expiry,
  never a later one (`Auth::signInFromHandoff`), keeps one it already has that lasts at least as long, and sets nothing when the password or
  second factor changed between asking and claiming. It is one more row in `user_remember_tokens`, so it ends like any other (sign-out on
  that host, a new password, a second-factor change, "stay signed in" ended elsewhere, a blocked account) and counts as another device in
  My account. Operators never get one.
- **The operator's session in a client** also depends on the operator's password: the session keeps a fingerprint of the operator's password in owner 1
  (`Owners::operatorFingerprint`), compared on every request, so a new password of the operator ends it; turning two-factor sign-in on or off, removing a
  passkey, an administrator's 2FA reset or "end stay signed in" of the operator remove the operator's rows in the clients (`Auth::forgetOtherDevices` →
  `Owners::revokeOperator`).
- **The operator row** is a normal administrator row of the client's `users` flagged with `operator_user_id` (owner 1's user number; migration
  `20261104100047`), named "Operator: <name>", without e-mail, with a random password nobody has. It cannot escalate and cannot be used by
  the client: password sign-in and passkey, "stay signed in", password reset and MCP/OAuth tokens skip it (`operator_user_id IS NULL` in
  `Auth::account`, `verifyKey`, `restoreSignIn`, `PasswordReset`, `Mcp\Server::user`); the client's Users module refuses edit, save, delete,
  password link, reactivate and revoking its connections (`Users::operatorRefusal`); My account refuses every change to it (no password,
  e-mail, second factor or token); the security checks leave it out. It is only as good as the operator: every session and every claim of
  a handoff re-checks owner 1 (`Owners::operatorValid`: still an administrator, not blocked), and `Owners::revokeOperator` removes the rows
  (with their tokens) from all owners when the operator is deleted, blocked or demoted in Users. The change log shows the name, so every
  action reads "Operator: …".
- **Media per owner** (`Core\MediaFolder`): owner 1 keeps `media/Y/m/…`, a further owner writes `media/<owner public id>/Y/m/…` (the public id
  is the UUID of its `owners` row; the process learns it in `App::boot`, from routing or from the cron child's owner prefix). The path stored
  in `media` rows and content includes the folder, so rendering needs no knowledge of it; `MediaFolder::OWNER` is the optional folder in
  every pattern that recognises a media path (`Images`, `Files`, `Mailing`, `MediaStaging`, `MediaHygiene::paths`, `ImageHtml`, news, Media). Site icons
  sit in the owner's folder too. Waiting files stay in `storage/staging/` under the same relative path, which now carries the owner, so
  nothing collides and `MediaStaging` needs no per-owner root. Owner 1's archive, off-site media copy and size leave the folders of the
  other owners out (`SiteExport::mediaFiles`, `MediaFolder::bytes`). An owner's folder can be measured, copied or removed alone.
- **Cross-owner clone** (`Core\OwnerClone`, an operator's tool): the "A copy of …" list of the Sites area and MCP `create_site` with `clone_of`
  also take a site of another set-up owner, for an operator only (anybody else cannot even name such an id). The new site records
  `sites.source_owner` and is set up by cron like any clone. Copy semantics, nothing is linked: the site tables are copied as in a clone
  within one owner (never the install tables); the source's components and facts – its own and the ones it shared in its owner – become LOCAL
  rows of the new site with new ids and the builds are repointed; the media files its content (and its news usage) names are copied, with
  their variants, into the target owner's folder with new `media` rows (an earlier copy of the SAME file is reused; a different file already under that
  name is never touched – the copy gets a stem of its own and the paths in the content follow), and the paths in the copied
  content, settings, classes, menus and components are rewritten; authors, revision users, drafts of people and booking staff, which point at users
  of the source owner, are copied as NULL inside the `INSERT … SELECT` (the target's foreign keys to its own users would refuse them). Of the settings
  only `SiteExport::SETTINGS` (without `site_url`) cross owners – **never the account settings** (SMTP, mail identity, AI key). Waiting (staged) files are
  not copied. Both sites get a row in their change log (`clone_out` on the source, `clone_in` on the copy); a client's log says only "Created as a
  copy by the installation's operator" / "Copied by the installation's operator", the names stand in owner 1's log, and the request itself is logged in
  the operator's.
- **Rate-limit counters** (`Antispam::tally`/`untally`): owner 1 and every single-site install keep `storage/cache/limits/` with the file names as ever; a
  further owner's counters sit in `storage/cache/limits/<its public id>/` (`Antispam::limitsFolder()`, the owner is the one `App::boot` gave `MediaFolder`; only a
  UUID becomes a folder name). A visitor's address therefore counts per owner, and wrong page passwords, member links, MCP and firewall tries on one owner's host never
  use up the budget on another's. Keys built from a row number or an account stay prefixed as well (reset allowance per account, OAuth refresh, member link per e-mail,
  page password per site). **Exception:** the counters that run before routing (`Domains::answerEarly`: the proxy's certificate question and the token file) see no
  owner yet – the host is what routes – so they stay install-wide in the plain folder. The clean-up job (`cleanUpCounters`) sweeps the plain folder and every owner's.
  Sign-in tries were never shared: they are rows of the owner's own `ip_checks`.

## Domains and certificates (stage C) – Proposed

- **Verification.** `site_domains` gets `verified_at` (NULL = unverified), `token` (32 hex, kept until verified) and `kind` (`domain` | `preview`);
  migration `20261105100047` marks the hosts that exist verified. `Sites::resolve` returns `verified` (the row, or `TALEA_VERIFIED_HOSTS`) and `kind`;
  `App::routeHost` answers an unverified host like an unknown one (bare 404, `/health` excepted). `Sites::addDomain(…, $verify)` makes the host
  unverified with a token when `Domains::needsVerification` says so: only with `TALEA_OWNERS` and not for operators. Without several owners the
  solopreneur install is unchanged: verified on add. Operators may mark a host verified (Owners → the owner → Host names waiting for verification, in owner 1's administration only; not a tool);
  `TALEA_VERIFIED_HOSTS` vouches by name **for owner 1's hosts only** (`Sites::resolve`), never for a client's add or a later check.
- **Checks** (`Core\Domains::check`, "Check now" in the Sites area and MCP `check_site_domain`, listed as an open-world tool): **owner 1**: first
  `http://<host>/.well-known/talea-domain/<token>` must answer 200 with the token, else `TXT _talea.<host>` must hold `talea-verify=<token>`.
  **A client owner (`Domains::dnsOnly`): the TXT record only** – the token file would be answered for any name that already points at the install.
  A name a client adds must be a public name (`Sites::normalizeHost($host, true)`: at least two labels, no IP literal). The host is the
  client's input, so the fetch goes through `Links::target` (the one safe-target helper: `Outbound` normalisation, every resolved address public, standard
  ports, pinned connection, no redirects, 256 bytes) – never to loopback, private, link-local or CGNAT addresses; tests may fetch `127.0.0.1` only with
  `TALEA_LINKS_LOCAL=1`, as the link check does. The token file is answered by `Domains::answerEarly` for the host that has the pending token and no other.
- **Competing claims.** A host is unique per owner by key; across owners only VERIFIED rows block (`Owners::hostTaken`): a name nobody has proven does
  not hold it against the owner who can. When a name is verified (check, operator, or added verified), the unverified rows of the same name in every other
  owner are deleted (`Domains::dropUnverified`) and a name already verified elsewhere cannot be verified; routing prefers the verified row. An unverified
  host is removed after 14 days (`site_domains.created_at`, in the `sites_cleanup` job).
- **`GET /_talea/tls-allowed?domain=`** is answered in `App::routeHost` before routing, on any host: 200 for a verified host (owner 1's list `TALEA_VERIFIED_HOSTS`
  included) and a preview address (not of a trashed site or an archived owner), 404 for the rest, identical bodies, `no-store`, never the owner. Rate limit:
  `Antispam::tally` **per requested name**, 300 a minute, then 429, and per network unless the question comes from a trusted proxy (`TALEA_TRUSTED_PROXIES`):
  a flood of random names does not lock out the others. The token path has a counter of its own, per visitor network.
- **Preview subdomains** (`TALEA_PREVIEW_DOMAIN`): `kind = preview`, verified, never primary, not removable. Owner 1: `{slug}.{preview}`; owner n:
  `{slug}.{letters}.{preview}` (`tlb_` → `b`). Added by `Sites::provision` for a new site and by cron (`Domains::ensurePreviews`, the install's run) for the sites
  that have none – once. Always noindex: `X-Robots-Tag` in `routeHost`, the robots meta and `robots.txt` in `Front\Seo`, no IndexNow, and no page cache
  (`Front\Cache::file`), because the cache key follows the site address and not the host. `Sites::primaryHost` (handoff, switcher) prefers a verified host, so a
  site whose own host is not verified yet is still reachable through its preview address; a preview row does not count as the "first domain".
- **Open:** an alias that redirects to a primary host that is not verified yet sends visitors to a 404; DNS lookups of the TXT check use the container's
  resolver; no automatic re-verification (a host stays verified until removed).

## Agency tools (stage D) – Proposed

Decisions of the night build, marked **Proposed** for the owner's review. Needs `TALEA_MULTISITE`; the limits of owners need `TALEA_OWNERS`.

- **Roles per site.** Owner table `user_sites` (user_id, site_id; migration `20261106100047`, rows go with the user and with the site) and the flag
  `users.sites_limited` (migration `20261107100147`; people who had rows are limited). A person **who is not limited may work on every site**, one **who is
  limited only on the sites in their rows – limited with no rows works on none**: "every site" is never derived from an empty list (so a cascade after a
  site's clean-up, a saved empty checklist or a trashed site cannot make anybody unlimited). **Administrators always have every site** (flag and rows are
  ignored; so are the operators' rows in a client owner): the limit is for editors, news authors and custom roles. `Sites::limitedTo/allows/allowsHere`
  is the one question; it is asked in these places:
  - `Auth::user()`: a signed-in person (session or "stay signed in") who may not work on this site is **treated as signed out there** and sees the sign-in
    page – the simplest and safest answer, since the session is host-bound and nothing of the site is shown. `Auth::login` answers "You have no access to this
    site." only after the password was right, so the message does not reveal which accounts exist; nothing is recorded as a sign-in.
  - MCP: `Server::user()` returns no connection for a person who may not work on the site the token calls (401, like an invalid token); the `site`
    argument (`onSite`) answers "Unknown site" for a site the person may not use – the same text as for an id that does not exist.
  - The handoff: `Sites::handoffToken` refuses to make a token for such a person and `claimHandoff` returns nobody for one (a limit set after the token was made).
  - Lists: the site switcher, the inbox "all sites" filters (`Modules\Sites::inboxSites`) and the Overview (`SiteFigures::overview($db, $user)`) leave out
    the sites the person may not use. These screens are administrators' (who have every site), so the filter is defence in depth.
  - Edited in Users ("Every site" / "Only the sites ticked" and a check list, shown when there is more than one site and for anybody but yourself; saving an
    administrator clears flag and rows). The list changes only when the form carried it (`sites_shown`), and the rows of a site in the trash are kept (the list
    does not show them). There is no MCP tool for users, so there is none for this (ParityTest: users are an administration matter).
  A site made later is not in anybody's existing list: a limited person is added to it by hand. A site number is never given out twice (identity column,
    also SQLite's AUTOINCREMENT), so no old row can point at a new site.
- **Limits.** `TALEA_MAX_SITES` counts the sites that are not in the trash over **every owner** of the install (an owner not set up yet counts one);
  `TALEA_MAX_OWNERS` counts the owner rows. Creating more – and restoring a site from the trash (`Sites::restore`, admin and `restore_site`) – is refused with
  a message in the Sites and Owners areas and by `create_site`. A limit lower than what exists stops creation only; nothing is removed.
- **Health.** The Sites list shows per site the open enquiries (not resolved, not spam, not in the trash), the broken links and the storage; the Owners list per
  owner the sums over its sites, the images without a description and the storage. Media files belong to the owner (they are shared by its sites), so
  "images without a description" is **one number per owner**, not per site (`SiteHealth::mediaWithoutAlt`: the same test as the clean-up, without reading
  any file). MCP `list_owner_sites` carries `health` for each set-up site. An owner's administrator reads only its own owner; the Owners area is the operators'.
- **Usage CSV** (`SiteHealth::usageCsv`): per site and month (the last 12 by default, `months=` up to 24) – storage, e-mails sent, bookings, enquiries received.
  Storage is the size now and sits on the current month's row only (it is not recorded over time); e-mails sent come from the mail queue, which keeps 30 days, so
  older months read low. **The writing assistant is not in the file: it does not record its calls** (only the wizard and the Ask box write a change-log row).
  Administrators download their own owner's file in the Sites area, operators every owner's in the Owners area (`usageCsvAll`); `;`-separated with a byte order
  mark like the other exports, cells that start like a formula are quoted. Both are read-only actions (ParityTest `read`).
- **Open:** a site made later is not added to the limited people automatically; the limit is not shown to a limited person anywhere but at the sign-in; storage
  history and AI usage would need recording first.

## Bringing existing sites in – Proposed

Decisions for the owner's review. Needs `TALEA_MULTISITE`; Owners area needs `TALEA_OWNERS`.

- **A new site from an archive** (`Core\SiteImports`): Sites → "Import a Talea archive" (an administrator, into its own owner) and Owners → the same
  with an owner choice (operators). The request inserts the site row (not ready, `sites.import_file`, migration `20261108100047`) and stores the
  archive in `storage/import/sites/<site public id>/archive.zip` (uploaded, or a file of `storage/import` moved there: owner 1 and operators only). Cron
  (`Sites::provisionPending`, in the target owner's own run) migrates the prefix and `SiteImports::work()` imports in batches with the site's own
  state file and lock in that folder (named by the site's public id, never by the table prefix, which is handed out again) – never the install-wide `RUNNING` file, so no other site shows a maintenance notice and `SiteImport::running()`
  concerns only the classic import. The site becomes ready when it is done (`import_file` cleared, archive and working files deleted); a failure
  sets `sites.import_error` (shown in the Sites list and on the site), takes the owner rows the import added out again and leaves the site not ready;
  `Sites::pending()` skips it, a person trashes it and imports again. The cron run spends `SiteImports::SECONDS` (200) on imports and continues
  next time from the saved state.
- **Owner tables are only added to** (`SiteImport` in site mode, `$mediaDir` non-empty): the site tables go into the new, empty prefix with keys by
  order as before; `media_folders`, `media`, `components` and `facts` get new keys, a public id already taken in the owner gets a new one, and the
  references are remapped (`owner-map.json`; components are reserved first because a component may place a later one). Components and facts are the
  new site's own (`site_id`). `EMPTIED` is never used on this path; every row added is listed in `owner-rows.txt` for the undo. Media files go into
  the owner's folder (`MediaFolder::dirOf`); a name that is taken (on disk or in `media`) gets `-<6 hex>` after its stem together with its variants
  (`ArchiveMedia::intoFolder`), and the paths in the content follow (`ArchiveMedia::rename`). A media row is kept only for a file the archive brought
  and that was placed in the owner's folder; the classic import also refuses a row outside the current owner's folder (`MediaFolder::owns`). Every
  file removal (`Images::delete`, the staging cleanup) refuses a path outside the owner's folder.
- **Settings:** the archive's allow-listed settings (`SiteExport::SETTINGS`), never secrets; the account settings (mail, AI, time zone, languages)
  come from the site the importing administrator was on, as for an empty site.
- **Accounts are not imported.** The export has none. Authors go to the importing administrator (`news.author_id`, `media.owner_id`); an operator
  importing into a client is no user there, so they stay empty. The people the archive does name (news authors, booking staff with e-mails) are kept
  in `sites.import_people` and listed on the site's page so the administrator can invite them.
- **The classic import** (Transfer, empty single-site install) is unchanged; `Sites::importRefusal` now points to the new path.
- **MCP:** no import tool. `upload_file` takes media files, not archives that can be gigabytes; the admin action has a ParityTest entry saying so.
- **A client's own backups and exports** (`Backup::createForOwner/restoreForOwner/listForOwner/pathForOwner`, `OwnerFiles`, `SiteExport::create`
  for a further owner): Sites → Backups and exports for owners other than owner 1. Files live in `storage/backups/owners/<owner public id>/`
  (the id comes from the registry; names are checked against a fixed pattern and looked up in that folder only), so a client can neither list
  nor name another owner's file. A backup holds the owner prefix and its sites' tables (`-- prefixes:` as before) **without** `Backup::OWNER_KEPT`:
  `site_domains`, `sites`, `handoff_tokens` and the account and security tables (users, passkeys, permissions, remembered sign-ins, devices,
  `user_sites`, roles, API tokens, OAuth clients and codes). A restore therefore brings back content and never revives a removed operator row, an
  unblocked account, an old password, a revoked token or a host name another owner has verified since; it accepts only prefixes of that owner, refuses
  a file that names a kept table, and works only while the registered sites are exactly the file's (a site made or removed since stops it). A
  site export of a client carries the media of its owner folder only (`export-<stamp>-s<site>.zip`). The install-wide backup and restore, the
  off-site copy, the error log and the media zip stay owner 1's.
- **Open:** the restore of an owner backup meets a foreign key from a restored table to a kept user that was deleted since (PostgreSQL stops the restore
  and the safety backup brings the state back); a failed import's archive is deleted, not kept; an archive without files (JSON only) imports no media
  rows.

## Look families

A business with several locations keeps one parent site; its look is copied into child sites. Active with `TALEA_MULTISITE`, no flag of its own; `Core\LookFamily`.

- **Shape.** `sites.look_parent_id` (owner table, migration `20261109100047`, nullable, no foreign key). One level: a child cannot be a parent and a parent cannot
  become a child; the same owner by construction (a parent is found in the owner's own `sites`). Only owner administrators change it (the Sites area, MCP
  `set_look_parent`, `create_site` with `parent`); a site-limited user never.
- **What is shared.** The published design system (`design_system`) and the setting `dark_mode`; the classes, merged by name (the parent's rows overwrite same-named rows of the
  child, the child keeps and may edit its own extra classes; a name the parent has is read-only in the child, and a class the parent deletes stays in the child as its own);
  the header and footer parts (`site_parts`) of every language and variant the parent has and has published. A child language the parent lacks keeps the child's own part. The
  pages a variant applies to are page numbers of the parent: the child's page of the same address and language stands in, others drop out. Local, never pushed: menus,
  wrappers (news item, list, 404), pages, legal pages. A fact token in a shared footer renders each location's own value (facts are per site already). A parent's own components
  inside a pushed footer do not exist in the child: use shared components there.
- **Push.** Whenever the parent publishes its look: `Look::publish` (admin, MCP `publish_look`; a restored version reaches the parent's draft first, so it is pushed when published),
  `Publisher::part` for a header or footer (the builder, MCP `save_build`/`publish_build`) and a new class that goes live at once (`Look::setClass`). The same request copies the
  published look into every child that is set up and not in the trash, under `Db::lock('look-family-<prefix>')`, through `Db::forSite`. Before writing, the child's previous look goes
  to its own `look_versions` (`Look::keepVersion`, same as publishing; a class push on its own skips it), so one child can be rolled back alone; the child's page-cache folder
  is cleared (`Cache::useSite`). A pushed part drops the child's draft of it.
- **Lock.** While a child has a parent, the admin and MCP refuse: applying a look (`Looks::apply`, `apply_look`), changing the design system or dark mode (Appearance, tokens import,
  `update_design_system`, `update_settings` `dark_mode`), `save_classes`/the builder's class editor on a class name the parent has (before anything is written), editing or
  publishing a header or footer (the parts screens, `save_build`, `publish_build`, `apply_part_template`, `save_part_variant`), and publishing a look draft that holds a design system,
  parts or a class of the parent (`LookFamily::draftRefusal`). Text: `This site takes its look from %s. Change it there or leave the family.` A rollback is the exception: a child's
  `restore_look_version` marks its draft (`rollback`) and that draft may be published, which does not detach the child (until the parent's next publish overwrites it). The
  look screens say "comes from <parent>" in a child and "Publishing updates %d sites." in a parent.
- **Join.** Pushes the parent's published look at once. A child with a pending `look_draft` (or a header or footer draft) needs confirmation: the admin form carries `data-confirm`
  naming the loss, MCP refuses unless `discard_draft: true`; then the draft is thrown away. A site that is not set up yet only records the parent; `Sites::provision` pushes after it
  makes the tables. **Leave** detaches and keeps the current copy.
- **Lifecycle.** A parent that is archived, trashed or deleted detaches its children (`LookFamily::detachChildren` from `Sites::save`, `trash`, `cleanup`): each child keeps its copy and gets a
  `change_log` row `leave look family` in its own log. Pausing changes nothing.
- **Entry points.** Sites area: "Join the look family of …" on New site and on the site's page (join and leave); MCP: `parent` on `create_site`, `set_look_parent` (site, parent or empty,
  `discard_draft`), `look_parent` in `list_owner_sites`. Tests: `tests/Integration/LookFamiliesTest.php`, `tests/Site/Multisite/LookFamiliesTest.php`.

## Transfer between owners

An operator moves a site from one owner to another (a client changes agency, a location is sold). Active with `TALEA_OWNERS`; `Core\SiteTransfer`.

- **Who.** Operators only (administrators of owner 1): the Owners area and the MCP tool `transfer_site` (a site tool, operators, flag on).
- **A move, built on the cross-owner clone.** Site tables hold foreign keys to the source owner's `users` and content stores media paths with the owner folder, so tables are not
  renamed: the target owner gets a new site (a new prefix of its stem) that `Sites::provision` fills by cron with the cross-owner clone in transfer mode, then the domains move and the
  source goes to the trash (30 days, restorable without domains). The live site keeps the source's public id; the trashed source gets a fresh public id and the name suffix
  `(transferred to <owner>)`.
- **What a transfer copies beyond a clone.** Every site table except the queues (`jobs`, the mail queue, `webhook_deliveries`): enquiries, members, bookings, subscribers, change log
  and stats come along. All settings, secrets and `site_url` included (they belong to the business that moves); the signing keys are made new, so open signed and preview links end.
  User columns (authors, revisions, change log user) map to the target owner's account with the same e-mail, else NULL (the change log keeps its `user_name` text). No account
  is created; people limited to the site in the source (`user_sites`) lose it, nothing is granted in the target. Media and components as the clone: used files are copied into the
  target owner's media folder with paths rewritten (the source files stay), shared components and facts the site uses become its own rows.
- **Domains.** After the copy succeeded, in the same cron step: the `site_domains` rows move to the target owner with their verification state; the source keeps none.
- **Dry run first.** `SiteTransfer::report(site, target owner)` lists what moves (pages, news, collection items, media files and bytes, enquiries, members, bookings,
  subscribers, domains, secrets), shared components and facts that become local copies, people mapped by e-mail and unmapped, people who lose access, Claude sessions whose undo
  ends (`agent_journal` of that prefix stays in the source), warnings and blockers, and a hash of all of it. Executing needs that hash and refuses when a fresh report differs.
  MCP: `transfer_site` (`id`, `owner`, `dry_run` default true, `report_hash`).
- **Blockers.** The owner's first site (its tables are the owner prefix), a trashed site or one not set up, target = source owner, a target owner not ready, a parent of a look
  family with children, a transfer already pending for the site. **Warnings:** a look-family child leaves its family (keeps its copy), shared components or facts in use,
  people who lose access. The site limit (`TALEA_MAX_SITES`) does not count a transfer.
- **While it runs.** The source row carries `transfer_to` (target site row); the source answers the maintenance 503 from the moment the transfer is queued until it is trashed.
  A failed copy drops the target's tables and row, clears `transfer_to` and shows the error in the Owners area; the source is untouched.
- **Record.** A `change_log` row in the moved site (`moved from <owner>`) and one in owner 1's site (`transfer`), both naming the operator.

## Phases (phase 1 is done)

- **Phase 0** (no behaviour change): two prefixes in `Db`, the site registry with the row for site 1, the migration loop,
  backups over all prefixes, the cron loop, per-site cache folders.
- **Phase 1:** the flag and its startup guard, host routing (`site_domains`), the Sites area and switcher, sign-in handoff
  between hosts, clone, lifecycle states, the inbox across sites, shared components and facts, one Claude connection with an
  optional `site` argument.

### Deviations from the first design, and what stays open

- Signed links are bound to a site by a per-site derived key, not by a site id in the payload (above).
- A new site is provisioned in a process of its own, never inside a page request: the admin inserts the row and starts
  `Background::start('provision')` at once (as an import does); where processes cannot be started (or `TALEA_BACKGROUND=0`, as the
  site tests set) the next cron run (`docker.php cron`) does it. MCP `create_site` does the same; a site created for another owner is set up in that owner's cron run.
- A clone is an SQL copy (`INSERT … SELECT`) of the source's site tables without logs, queues, counters and visitors' data, with an
  allow-list of settings (`SiteExport::SETTINGS` and the account settings); secrets are made again.
- `TALEA_SITE_URL` is the address of site 1 only (`SiteUrl::locked()`); a further site edits its own `site_url`.
- The `site` argument is added to the schema like `reason` and is not in the contract file.
- Importing a Talea archive INTO a site is refused while the install has several sites (above); an archive becomes a NEW site instead ("Bringing existing sites in").
- Open for later phases: several owners (databases) in one install, per-site roles, moving a single site
  between installs.
