# Deployment and updates

The product ships as a container image. One installation is one image plus a MySQL 8.4 database and three volumes. The design
decisions are in `docs/specs/update-and-deployment.md`. This is where Talea differs most from [Kaleta](https://kaletacms.com),
which ships a ZIP for PHP hosting and installs its updates from the administration.

## Install

```bash
cp docker-compose.yaml compose.yaml        # on Coolify: docker-compose.coolify-{mysql,mariadb,postgres,sqlite}.yaml
docker compose up -d                       # pulls ghcr.io/czepter/talea; TALEA_TAG pins a version (default latest)
```

Open the site and walk through the installer. Configuration is environment variables (`TALEA_*`, every one also as
`TALEA_<NAME>_FILE` for Docker secrets); nothing inside the image needs editing. The full list is in `docker/README.md`.

## Visitor addresses behind the proxy

PHP's `REMOTE_ADDR` is the proxy in front of the container, so without help every visitor shares one limit key. `TALEA_TRUSTED_PROXIES`
(comma-separated addresses or networks) names the proxies whose `X-Forwarded-For` Talea believes: it reads the header from the right,
skips trusted proxies and takes the first other address. Sign-in, reset and form limits count by that address.

- The image leaves it unset: no `X-Forwarded-For` is trusted, which is right when the container is published directly.
- `docker-compose.yaml` publishes the port on `127.0.0.1` only, so a proxy on the host reaches the container from the Docker bridge
  gateway: it trusts Docker's default address pools, `172.16.0.0/12,192.168.0.0/16` (with other `default-address-pools`, set the variable).
  The `docker-compose.coolify-*.yaml` files set all private ranges, because Coolify's proxy is a container on a shared network.
  Narrow it to the proxy's exact address or network where you can; override with the variable.
- Never set it when the container port is reachable from untrusted clients. Docker's port publishing can make outside clients appear
  as a private gateway address, and then anyone can forge the header.
- Clients inside a trusted range (for example a private LAN) can choose their own address.
- The proxy must set or append `X-Forwarded-For`, and the container must not be reachable around it. Traefik does; plain nginx
  `proxy_pass` does not and forwards the client's header unchanged, so add `proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;`
  (or `$remote_addr`). A proxy that passes the client's `X-Forwarded-For` through lets anyone choose their address.
- On Coolify every container on the shared network is inside the trusted private range, so keep the application off networks you do not control.
- Behind Cloudflare also set Settings, `trusted_proxy`; this works with your own proxy between Cloudflare and the container too.
- With a Cloudflare Tunnel the connection comes from `cloudflared` (your own container or host), not from a Cloudflare address, so
  `trusted_proxy` alone does not help. Put the address of `cloudflared` in `TALEA_TRUSTED_PROXIES`: the visitor is then read from the
  `X-Forwarded-For` header Cloudflare set. Without it all visitors share one limit.

## The site's secret

Set `TALEA_SECRET_KEY` (or `TALEA_SECRET_KEY_FILE`) to a random value of at least 32 characters, e.g. `openssl rand -hex 32`
(`docker-compose.coolify.yaml` generates one). It encrypts the stored connector credentials (OAuth secrets and tokens, API tokens), the passwords and keys in the settings (mail,
backup, captcha, AI, newsletter and webhook secret) and the secrets of the authenticator apps, and
signs forms, preview and download links and the builder clipboard, each with a key derived from it. Without it the key is the setting
`secret_key` in the database, so a database dump or backup alone decrypts every credential; System status warns about it.

When the variable is set on a site that still has its key in the database, the first request encrypts the stored credentials again
under the new key and clears the database key, in one transaction (a failure is logged and leaves everything as it was; the next
request tries again). Because the signing key changes with it, things signed before the switch stop working once: open forms ask to be
reloaded, preview and document links must be created again, visitors re-enter page passwords, a builder clipboard copied before is
pasted without its Custom HTML, and visitors of that day are counted again in the statistics.

The passwords, keys and app secrets are sealed only while the variable is set: plain values from before are sealed on an administrator's
next admin page, by the daily security job and before every backup; backups then hold only sealed values. System status (Encryption key)
says what is left.

**Keep the secret with your backups.** A database restored on another server, or after the variable was changed or removed, cannot
read the stored credentials without the same `TALEA_SECRET_KEY`: System status then reports them as unreadable. Set the variable the
database was used with, or connect the services again in Integrations.

### Locked out by passkey-only sign-in

An account (or, with the site setting, every account) that signs in only with a passkey cannot use the app code, and has no password for
confirmations. If every passkey and backup code is lost, set `TALEA_PASSKEY_ONLY_OFF=1` in the container (or `defined('TALEA_PASSKEY_ONLY_OFF') || define('TALEA_PASSKEY_ONLY_OFF', true);`
above `return` in `config.php`; the file is read more than once per run, so a plain `define()` would warn) and restart: passkey-only sign-in is off, and an administrator with neither an app nor backup codes signs in
with the password alone. System status warns while it is set. Sign in, add a passkey and new backup codes, and remove the setting.

## Update

1. Read the release notes on GitHub: what changed, and whether it is a security release (watch the repository's releases to hear of them).
2. Pull and restart:

   ```bash
   docker compose pull && docker compose up -d
   ```

On start the entrypoint

1. writes a database backup to `storage/backups/` **when migrations are pending** (`TALEA_BACKUP_BEFORE_MIGRATE=0` skips it),
2. runs `bin/migrate --if-installed`: pending migrations are applied before the container serves traffic; `GET_LOCK` serialises
   several replicas, so two containers never apply the same migration,
3. stores `TALEA_SITE_URL` as the site address when it differs (see "Site address and domain moves"),
4. starts the background-job loop (`TALEA_CRON=0` switches it off, see Replicas), then the web server.

Automatic backups run as a background job. A visit starts it only after the page has been sent (PHP-FPM, LiteSpeed): a visitor never waits
for a dump. Under mod_php or the built-in PHP server the job is left to cron (`docker.php cron`, the container's loop) and to the
administration, so a host that has neither keeps making backups only when someone makes one on the Backups tab. A run that was killed
leaves a hidden `.talea-*.part` file in `storage/backups/`: the next backup removes those older than an hour and System status shows
the interrupted run as a failed backup.

Backups in `storage/backups/` are rotated by count and by age: at most 10 files and none older than 30 days, except that the newest file is never
removed for its age. Personal data that was erased can therefore stay in a backup for up to 30 days; the erasure result says so. With an off-site target,
Talea deletes the copies it uploaded after the setting *Keep off-site backups for* days (default 90, 0 = keep them all) – only names it recorded in
`storage/backups/offsite-copies.json`, only after the storage confirmed the delete, never the newest copy. Copies uploaded by an earlier version, and any
other file at the target, stay. Set a lifecycle rule at the storage as well if you want a hard limit there.

Pin a version with a tag (`...:1.4.2`), follow a minor line (`...:1.4`) or a major (`...:1`). `latest` is the newest stable release;
a staging site follows a pre-release tag (`X.Y.Z-rc.N`). All tags: docs/RELEASING.md, "Image tags".

## Site address and domain moves

The site address (`site_url`, Settings → General) is what canonical addresses, `og:url`, the sitemap, `robots.txt`, feeds and the links
in e-mails (password resets, member sign-in, bookings) are built from; the Host header never is.

- **With `TALEA_SITE_URL` set** the variable wins. The installer takes it as the first address, and every container start compares it
  with the stored one (`php system/docker.php site-url`, never on a page request): a different value is stored, written to the change
  log (Settings, `site_url`, old → new, reason `TALEA_SITE_URL`) and the page cache is emptied, so no cached page keeps the old host.
  The admin field is read-only, and `update_settings` over MCP refuses `site_url`. A value that is not `https://host` or
  `https://host:port` (no path) is reported in the container log and changes nothing.
- **Without it** an administrator changes the address in Settings → General, or a Claude connection with full access sets `site_url`
  with `update_settings` (never a drafts-only one: password-reset and member links are built from it). The change log and the cache
  work as above.

A domain move on Coolify: add the new domain to the service (`SERVICE_URL_WEB`, which the compose files pass as `TALEA_SITE_URL`) and
restart it. Nothing to do in the administration.

**Other addresses.** "Redirect other addresses to the site address" (Settings → General, off by default; `redirect_to_site_url`) sends
a GET on any other host to the same path on the site address with a 301: with or without `www`, or the old host after a move. `/health`,
`/tasks`, `/mcp`, the OAuth and `/.well-known/` addresses, signed preview links (`preview_key`, `/_popup/…`) and the administration answer
on every host. Passkeys belong to the host they were registered on: after a move, sign in with the password (and the code) on the new
address and add the passkey again in My account.

**A domain for short links.** "Short-link domain" (Settings → Address and visibility; `short_link_domain`) lets short links answer on a
second host such as `go.example.com`. Talea does not set that up: point the name to the installation in the DNS, add it to the proxy and
give it a certificate (on Coolify, add it to the service's domains next to the site address; with several websites, add it under Host
names and verify it first).

## Health

`GET /health` answers `200 ok` when the database answers and no migration is pending, and `503` with one word (`migrations pending`,
`database`) otherwise. No session, no cache. Use it as the orchestrator's readiness probe; the image's own `HEALTHCHECK` only checks
that the port answers, so a half-migrated container is not restarted in a loop.

## Private files

`storage/` (backups, exports, uploads waiting for approval, the SQLite file) and `config.php` must never be served. The image's web
server refuses them; a hand-made setup (nginx, Apache, a static host in front) must do the same: deny `/storage/` and `/config.php`
and every other file under the site that is not meant for visitors. Once a day the `exposure` job (cron) writes a probe file into
`storage/` and `storage/backups/`, fetches it over the site address (`site_url`) and fetches `config.php`; System status → Security →
"Private files" turns to an error and the alert `security.exposed` is recorded when any of them is handed out. Behind a proxy that
the server itself cannot reach (for example a closed port or a split-horizon address), the row is a warning "not checked": fix the
site address or the route, then the next daily run clears it. To check once now, delete the `exposure` row from the jobs table or run
the cron address; a one-off `curl -I https://<site>/storage/` and `/config.php` must answer 403 or 404.

## Error tracking

Errors can go to a Sentry or GlitchTip project (GlitchTip is open source and self-hostable; both speak the same protocol). Create a
project there, copy its DSN and set it on the site:

```
TALEA_ERROR_DSN=https://<key>@glitchtip.example.com/<project>   # or TALEA_ERROR_DSN_FILE for a secret
TALEA_ERROR_ENVIRONMENT=production                             # default production; staging, test …
TALEA_ERROR_SAMPLE_RATE=1                                      # 0–1, the share of events sent
TALEA_ERROR_BROWSER=0                                          # 1 = also the public site's browser errors
```

On classic hosting the same keys go into `config.php` (`error_dsn`, `error_environment`, `error_sample_rate`, `error_browser`); the
variables win. The DSN is never a setting of the admin or of an MCP connection. After a restart, `php system/docker.php error-test`
sends a test event and prints its id or why it did not arrive; System status (Operation → Error tracking) shows the last report.

What is reported: uncaught errors and fatal errors of the site, the admin, MCP tool calls, the background jobs and `bin/migrate`,
elements and site parts that could not be rendered, an e-mail given up after its last retry, and JavaScript errors of the admin and the
builder (of the public site only with `TALEA_ERROR_BROWSER=1`). What is sent: the error with its stack trace (paths inside the install,
a few lines of source, no arguments), the release (`talea@<version>`), the area, route, admin module, MCP tool, job or add-on, the role of
the signed-in person and the browser's name and version. What is never sent: IP addresses, cookies, request bodies, names, e-mail
addresses, the values of query parameters other than `module`, `action`, `tab`, `page` and the like; messages are scrubbed of e-mail
addresses, tokens and the values in database errors. The same fault is sent once a minute at most; reports the tracker did not take
wait in `storage/log/outbox/` and are retried by the background jobs for a day. `storage/log/errors.log` keeps every uncaught error
with the request, a short trace and the event id, with or without a tracker (1 MB, one older `.1` file); PHP deprecations are logged once a
day and never stop a page. When the DSN is set, the record of processing names the tracker's host.

## Several sites

`TALEA_MULTISITE=1` turns the install into one owner with several sites (docs/specs/multisite.md). Each site answers to its own
domains (`site_domains`) and has its own tables; the first start with the flag gives site 1 the host of `TALEA_SITE_URL`.

- A host that belongs to no site, or to a trashed one, gets a bare 404; it never shows site 1. `/health` answers on any host.
- A secondary domain marked "redirect to primary" answers with a 301 to the site's primary host.
- A paused site answers visitors with 503 (signed-in people and signed preview links still see it); an archived site redirects to the
  site it points at, or stays readable and refuses forms, bookings and the member login with 403.
- Point every domain at the same container and have the proxy pass the `Host` header on unchanged.
- Without the flag the start (`bin/migrate`) stops while the database holds more than one site that is not trashed.
- With `TALEA_SECRET_KEY` set, each further site derives its own signing key from it, so a preview link of one site is void on the others.

### Several owners

`TALEA_OWNERS=1` (with `TALEA_MULTISITE=1`) adds owners: groups of tables with their own users, sites and domains (`tlb_`, `tlc_` …).
Hosts are unique in the whole install. New owners are set up by the next `docker.php cron`; a paused owner answers 503 on all its hosts, an
archived one 404. Backups, exports and the error log are the first owner's for now, and the start stops while further owners exist and the
flag is off. Cookies are host-only; the session store is shared, but a session only works on the owner that made it.

### Domains and certificates

A host routes only after it was shown to point at this install. In a single-owner install (no `TALEA_OWNERS`) nothing changes: a host added
in the Sites area, over MCP or by an operator is verified at once. With `TALEA_OWNERS=1` a host added by a client administrator starts
**unverified** and answers a bare 404 until it passes a check, started by **Check now** (Sites → the site → Host names, or the MCP tool
`check_site_domain`); an operator (an administrator of owner 1, in the Owners area) can also mark it verified, and `TALEA_VERIFIED_HOSTS`
(comma separated) vouches for **owner 1's** hosts by name (never for a client's). A client's host that is not verified after 14 days is
removed, and an unverified name never blocks the owner who can prove it.

1. Point the host (A/AAAA or CNAME) at the container, as for any domain.
2. Show that it is yours. For a **client owner** only a TXT record `_talea.<host>` holding `talea-verify=<token>` counts (any name that
   already points at the install would pass the token file). **Owner 1** may also use `http://<host>/.well-known/talea-domain/<token>`, which
   answers with the token (the install does this on its own for any host that has a pending token). The token is shown next to the host.
   Single-word names and IP addresses are refused as client host names.
3. The check is made by the server and refuses internal addresses (loopback, private and link-local ranges, redirects are not followed).

**On-demand TLS.** Let the proxy ask the install before it fetches a certificate for a name. `GET /_talea/tls-allowed?domain=<host>` answers
on any host, before routing: 200 for a verified host or a preview address, 404 for everything else; it never says which owner a host
belongs to and is rate limited (429 above 300 questions a minute from one address). With Caddy:

```
{
	on_demand_tls {
		ask http://talea:8080/_talea/tls-allowed
	}
}
https:// {
	tls { on_demand }
	reverse_proxy talea:8080
}
```

Traefik and nginx-based setups use their own "ask"/auth-request hooks the same way (Coolify: the proxy's on-demand TLS option with this URL).

**Preview addresses.** Set `TALEA_PREVIEW_DOMAIN=preview.example.com` and add a wildcard DNS record `*.preview.example.com` (owner 1's sites:
`{slug}.preview.example.com`) and, with several owners, `*.*.preview.example.com` (`{slug}.{owner letters}.preview.example.com`) to the proxy. A wildcard
certificate (DNS challenge) is the simplest; on-demand TLS works too, because the ask URL answers 200 for them. A preview address is created
when a site is set up and, once, for the sites that exist when the variable is first set (the next cron run). It routes like a host of the site, is
verified from the start, never in the page cache, and always says `noindex` (header, meta tag and `robots.txt`). Until a site's own host is verified the preview address is the
one the handoff and the site switcher use.

## Rollback

Migrations only move forward, and a release never drops what the previous release still reads (expand, then contract in a later
release). To go back:

1. stop the containers,
2. restore the dump from `storage/backups/` taken before the update (Settings → Backups → restore, or the SQL file with
   your MySQL client; a restore keeps today's accounts, tokens, keys and mail queues, see the manual, section 13),
3. start the previous image tag with the same `TALEA_SECRET_KEY` (see The site's secret).

## Testing an update end to end

`composer test:e2e` (needs Docker; not part of `composer test`) builds the production image from the checkout as version N, boots it in a
throw-away compose project (own name, own port, MySQL 8.4), installs a site and writes a page. It then builds N+1 (N plus one later
migration), replaces only the `web` container and asserts: `/health` turns 200, exactly the new migration is recorded and applied, the
page is intact and served, and the before-update dump is in `storage/backups/`. The project, its volumes and the images are removed
afterwards. The Dockerfile needs BuildKit (`docker buildx`); without it the test is skipped, or set `TALEA_E2E_IMAGE_N` to an already
built image to use as N (it is left in place).

## Replicas

Any number of web containers can share the `storage`, `media` and `extensions` volumes. Exactly one of them should run the
background loop: set `TALEA_CRON=0` on all but one. Migrations are safe to start everywhere at once.

## Files waiting for approval

Files that Claude uploads over a connection limited to drafts wait in `storage/staging/` (the `storage` volume) until a person
publishes content that uses them or approves them in Media; then they move to `media/`. Files nobody approves are deleted after
30 days. A request for a missing `/media/…` file must reach `index.php`, which shows a waiting file only to signed-in users and
draft previews: the image's Caddyfile does this; on your own nginx use the `/media/` block of `system/nginx.example.conf`
(without it, waiting files are 404 in previews too; publishing still works).

## Import limits

An import archive (Talea export, Kaleta export; the upload in Transfer and Sites → Import a Talea archive) is untrusted input: a few
kilobytes of zip can inflate to gigabytes. Nothing is unpacked before the sizes the archive states are checked against these limits and
the free disk space; then at most the stated size plus one byte is copied per entry, and an entry that is not the size it states is
refused. A refused archive stops the import with a message, leaves no working files and changes nothing on the site. A media file over
its limit is skipped and listed, the rest comes in. Every export Talea writes itself is inside the defaults. With a very large site, raise
a limit with the environment variable `TALEA_IMPORT_<NAME>` (a whole number, bytes or entries):

| Name | Default | What |
|---|---|---|
| `ENTRIES` | 200000 | entries in the archive (an image with its variants is 3 to 5) |
| `CONTENT` | 1 GB | `content.json` unpacked (the size of an import file itself) |
| `FILE` | 200 MB | one media file unpacked (what the media library takes) |
| `UNPACKED` | 2 GB + 1 MB | everything unpacked together: `content.json` and up to 1 GB of media (`SiteExport::MAX_MEDIA`) |
| `LINE` | 32 MB | one row of `content.json` |
| `WHOLE` | 64 MB | a JSON file read whole into memory: an export laid out by hand, `obsah.json` of a Kaleta export |
| `SVG` | 2 MB | one SVG file |

## Add-ons

`extensions/` is a volume, so add-ons survive an image update. After an update check that each add-on still supports the new core
version (its `extension.json` `requires`).

## Verify an image

Images are signed with cosign (keyless, GitHub OIDC) and carry provenance and an SBOM:

```bash
cosign verify ghcr.io/<owner>/talea:1.4.2 \
  --certificate-identity-regexp '^https://github\.com/<owner>/<repository>/\.github/workflows/release\.yml@refs/tags/v[0-9]+\.[0-9]+\.[0-9]+(-rc\.[0-9]+)?$' \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com
```

`<owner>/<repository>` is the GitHub repository the image is built from, written as GitHub shows it (the image name carries the owner
in lower case). The pattern accepts only a signature made by that repository's release workflow for a version tag
(`vX.Y.Z`, `vX.Y.Z-rc.N`); a signature from another workflow, branch or repository does not verify.

Each GitHub release names the digest of its image.
