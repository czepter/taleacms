# Releasing

A release is a container image. Sites are deployed and updated by pulling a new image (docs/DEPLOYMENT.md); nothing is signed
by hand, no package is uploaded anywhere and a site never updates itself or asks for new versions.

## A release

Everything that goes to GitHub is English: commit, tag and release notes.

Three steps each need the maintainer's own go-ahead: merging into `main`, publishing the release, and the image build (publishing
starts it, so does re-running the release workflow). One go-ahead does not cover the next step.

1. Raise `TALEA_VERSION` in `system/bootstrap.php` on `main`, push, and wait for CI. A commit that changes only that line counts
   as tested when its parent passed CI, so no MySQL test job runs again, neither in CI nor for the release. CI tests MySQL only: the release always runs
   the integration and site suites on PostgreSQL 18 and on SQLite (jobs `postgres` and `sqlite`, in parallel).
2. Publish a GitHub release of a tag `vX.Y.Z` on that commit: *Releases → Draft a new release*, or
   `gh release create vX.Y.Z --target <commit> --generate-notes`. Write or generate the notes there; the workflow does not generate
   any. Only publishing a release starts the release workflow: a merge, a pushed tag or a saved draft builds no image. The tagged
   commit has to be in `main`, otherwise the workflow fails before it builds; so does a tag that does not match `TALEA_VERSION`.
3. The release workflow (`.github/workflows/release.yml`) runs the MySQL tests again only when CI has not passed for the tagged commit, runs PostgreSQL and SQLite in any case,
   builds the multi-arch image (amd64, arm64), pushes it to GHCR with the tags below and signs it with cosign. Then it appends the
   `docker pull` line and the digest to the release notes and sets or clears the release's "latest" mark as the image tag `latest`
   goes. The release is visible before its image exists; if the workflow fails, fix the cause and re-run it, or delete the release
   and its tag. Each architecture builds natively on a GitHub-hosted runner
   (`ubuntu-24.04` for amd64, `ubuntu-24.04-arm` for arm64; free while the repository is public); the job `image` joins both
   digests under one index with the tags and signs that.

A pre-release is the same with a tag `vX.Y.Z-rc.N` (and `TALEA_VERSION = 'X.Y.Z-rc.N'`), published with *Set as a pre-release*
(`--prerelease`): it gets only its own image tag. Turning a pre-release into a full release later builds nothing.

A security fix is an ordinary patch release; say so at the top of its release notes.

## Image tags

| tag | moves on | from |
| --- | --- | --- |
| `X.Y.Z`, `X.Y.Z-rc.N` | never | the published release |
| `X.Y` | the newest stable release of that minor line | a stable release |
| `X` (not for 0.x) | the newest stable release of that major line | a stable release |
| `latest` | the newest stable release | a stable release |

`tools/image-tags.sh` decides (tested in `tests/Unit/ImageTagsTest.php`). Releases are built only from commits in `main`, whose
`TALEA_VERSION` only goes up, so a stable release moves every line of its version and takes GitHub's "latest release"; there are no
patch releases of older lines. A staging site pins a release or pre-release tag.
Every image is signed with cosign (keyless: no key to keep) and carries provenance and an SBOM (docs/DEPLOYMENT.md, "Verify an image").

## Build cache

Both architectures build on GitHub-hosted runners, a fresh machine per job, so a release keeps only the changed layers through the
registry cache `ghcr.io/<owner>/talea-buildcache:main-<arch>` (every layer, `mode=max`), which every run fills into its new BuildKit
builder. Only this workflow can write the cache. CI uses hosted runners too, so pull requests from forks may run it.

## Dependency updates

`.github/dependabot.yml` opens pull requests on Mondays (06:00 Berlin time), one per group: GitHub Actions (pinned by commit SHA; the
version in the comment moves with it), Composer (Phinx, PHPUnit, ParaTest; `platform.php` stays 8.5.0), the Dockerfile's `FROM` images
(FrankenPHP/PHP, Composer, Node of the `ci` stage) and the images in `docker-compose*.yaml`. Major versions get a pull request of their
own. CI does not run on Dependabot's pull requests (the gate in `ci.yml` skips them): combine the updates into one pull request of your
own, which CI tests like any change; nothing merges by itself. MySQL, MariaDB and PostgreSQL are ignored on purpose (the engine
version is a decision), and so are the `services:` images in the workflows, which Dependabot cannot read: change those by hand together
with the compose files. A security update arrives outside the schedule; treat it like a finding below.

## From a finding to a patch

1. **Assess** (within 3 working days, see `SECURITY.md`): is it a real vulnerability, who is affected, can it be exploited
   without signing in? Close a false finding with a reason so it does not come back.
2. **Do not handle it in public.** Open a private draft advisory (*Security → Advisories → New draft*); the fix is made in the
   private branch GitHub offers. Reports from people arrive the same way (*Report a vulnerability*).
3. **Fix and test**: `composer test`, and add a test that would have caught it.
4. **Release the patch** from `main` as above. The repository is public: a fix can be read as soon as it reaches it (a pushed
   branch, a pull request, the merge of the advisory's private branch), while sites get it only with the image, which exists after
   the release workflow's tests and build. For a confidential fix, push, merge into `main`, the version commit and the release
   follow each other closely.
5. **Verify** that the demo runs the new image (`docker compose pull && docker compose up -d`, then the version in the admin).
6. **Publish the advisory** with a description, the affected versions, the fixed image tag and credit to the finder.

Fixes are made on `main` and released from there: the release workflow builds no commit that is not in `main`, so there are no
maintenance branches to release from.
