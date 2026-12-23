# Test environment for `dev`

`docker-compose.coolify-dev.yaml` runs the `dev` branch as its own stack on Coolify, to test merged changes by hand (behind a proxy, over
HTTPS, with mail) before they go to `main`. It is not a way to run a live site.

## Decision (December 2026)

**Context.** Changes are merged to `dev` first. Until now nobody could open that state without starting it locally, and behaviour behind
the proxy (visitor addresses, secure cookies, links in mails) stayed untested.

**Decision.** One permanent stack: `web` built from the branch, PostgreSQL 18, Mailpit. Coolify deploys on every push to `dev`. Test data
only, never a copy of a live site.

**Rejected.** Starting it locally per test (no shared address, no proxy, set up again every time). A `dev` image from the registry (one more
workflow and tag to keep; the server builds from cached layers). A preview per pull request (more memory than the server has to spare).

**Consequences.** The build runs on the server, and the first one compiles the PHP extensions. Memory is capped per service
(`mem_limit`), so the running stack cannot push out its neighbours. Migrations only move forward: a change that is taken back after its
migration ran needs an empty database (delete the volumes, install again).

## Mail

- Every start sets the site's mail to SMTP `mailpit:1025` and switches indexing off. The container does not serve when that fails.
- The first start has no site yet: **restart `web` once after running the installer**. Until then nothing can leave either: the default is
  PHP's `mail()`, and the image has no mail program.
- The administration can still change the mail settings until the next start. Never enter a real mail server here.
- The Mailpit inbox shows sign-in and reset links, so it is behind a login: `MAILPIT_UI_AUTH`, one htpasswd line (`user:hash`).

## Setting it up

1. New resource → this repository through the GitHub App, branch `dev`, build pack Docker Compose, file `/docker-compose.coolify-dev.yaml`.
2. Domains: `web` with port 8080, `mailpit` with port 8025. Set `MAILPIT_UI_AUTH`.
3. Deploy and run the installer at once: until then, whoever opens the address first can claim the site.
4. Restart, then send a test mail (Settings → Mail) and look for it in Mailpit.
