<?php

declare(strict_types=1);

namespace Talea\Mcp\Handlers;

use Talea\Core\Sites;

/**
 * MCP tools of the owner's sites (multisite, only with TALEA_MULTISITE, administrators only): the same things the Sites area does
 * (Admin\Modules\Sites) through Core\Sites. A site is named by its public id; prefixes and row numbers never leave the server. These
 * tools work on the owner's registry, so they take no `site` argument. Part of Mcp\Tools.
 *
 * @phpstan-ignore trait.unused
 */
trait SiteTools
{
    /**
     * Definitions of the site tools, in the shape of Tools::definitions() ([name, description, schema]).
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private static function siteDefinitions(\Closure $s, \Closure $text, \Closure $pid): array
    {
        return [
            ['list_owner_sites', 'The sites of this installation (multisite, administrators, read-only): id, name, status (live | paused | archived | trashed), whether it is set up, the host names with the primary one, and where an archived site redirects. Each set-up site carries health: its open enquiries and broken links. Pass a site\'s id as the site argument of any other tool to work on that site instead of the one this connection calls.',
                $s([])],
            ['create_site', 'Creates a further site (multisite, administrators): empty, or a copy of another site with clone_of (its content and look, never its visitors\' data). It starts paused and is set up in the background right away (within a few minutes where the host cannot start processes); add a host name with add_site_domain and set it live with update_site. Only on a connection of the installation\'s own first owner (an operator): clone_of may name a site of another owner, which is copied with its media, components and facts but never its mail or AI settings, nothing linked, and owner makes the copy in another owner.',
                $s(['name' => $text('name of the site'), 'clone_of' => $pid('site id from list_owner_sites to copy (omit for an empty site); an operator of the installation may also name a site of another owner'), 'owner' => $pid('operators only: id of the owner (Owners area) that gets the new site; omit for the owner this connection belongs to'),
                    'parent' => $pid('site id (a look family\'s parent, set up): the new site takes its design system, classes, header and footer from it; omit for none')], ['name'])],
            ['set_look_parent', 'Puts a site into the look family of a parent site, or takes it out (multisite, administrators). A child takes its published design system, dark mode, classes (merged by name; its own extra classes stay) and header and footer (every language the parent has) from the parent; they are copied again whenever the parent publishes, and the child cannot change them (menus, pages and everything else stay its own). One level only: a parent cannot be a child, the same owner. Joining copies the parent\'s look at once and throws away the child\'s unpublished look draft – refused unless discard_draft is true. Leaving (parent empty) keeps the current copy; the child can roll back its look alone with restore_look_version.',
                $s(['id' => $pid('id of the site (the child) from list_owner_sites'), 'parent' => $pid('id of the parent site; empty = leave the family'), 'discard_draft' => ['type' => 'boolean', 'description' => 'true = throw away the child\'s unpublished look draft when joining']], ['id'])],
            ['transfer_site', 'Moves a site to another owner (operators of the installation only, several owners, destructive: the old site goes to the trash and stops answering at once). Always start with dry_run (the default): the result is the report of what moves – content, visitors\' data, settings and secrets, host names, media files – what becomes a local copy, which people are found in the new owner by e-mail, who loses access, warnings, blockers and a report_hash. Run it again with dry_run false and that report_hash to move the site; a hash from an older report is refused if the site changed meanwhile. The move is set up in the background within a few minutes: the new site keeps the id and state of the old one, the host names move with it, the old site goes to the trash for 30 days under a new id. cancel true gives up a move that is queued or stuck (only id is needed): the new site is removed and the old one answers again.',
                $s(['id' => $pid('id of the site to move (from list_owner_sites of its owner; never an owner\'s first site)'), 'owner' => $pid('id of the owner that gets the site (Owners area)'),
                    'dry_run' => ['type' => 'boolean', 'description' => 'true (default) = only the report; false = move the site'], 'report_hash' => $text('the hash of the report you showed the user (required when dry_run is false)'),
                    'cancel' => ['type' => 'boolean', 'description' => 'true = give up the move of this site that is under way (owner is not needed)']], ['id'])],
            ['update_site', 'Renames a site, sets its state (live | paused | archived; an archived site may redirect to another with redirect_to) and its hub card (multisite, administrators): card_summary, card_image and show_in_hub decide what the Projects element shows about it on the other sites. Putting a site into the trash is trash_site.',
                $s(['id' => $pid('site id from list_owner_sites'), 'name' => $text('new name'), 'status' => $text('live | paused | archived'), 'redirect_to' => $pid('site id an archived site redirects to; empty = none'),
                    'card_summary' => $text('one or two sentences for the hub card (at most 300 characters)'), 'card_image' => $text('media path of the hub card image, e.g. media/2026/10/studio.jpg; empty = none'),
                    'show_in_hub' => ['type' => 'boolean', 'description' => 'true = the Projects element on the other sites lists this site (when it is live)']], ['id'])],
            ['trash_site', 'Puts a site into the trash (multisite, administrators, only on the user\'s explicit request): it stops answering, and its tables are deleted for good after 30 days; restore_site brings it back until then. Never the first site, nor the site this connection calls.',
                $s(['id' => $pid('site id from list_owner_sites')], ['id'])],
            ['restore_site', 'Takes a site out of the trash (multisite, administrators); it comes back paused.',
                $s(['id' => $pid('trashed site id from list_owner_sites')], ['id'])],
            ['add_site_domain', 'Gives a site a host name such as www.example.com (multisite, administrators; lower-case, no scheme, port or path). The first host of a site is its primary one. With several owners a host added by a client starts unverified and does not answer until it is verified: the result gives verify_with (a DNS TXT record; the first owner may also use a token address); once the host points to the installation, call check_site_domain.',
                $s(['id' => $pid('site id from list_owner_sites'), 'host' => $text('host name'), 'primary' => ['type' => 'boolean', 'description' => 'true = make it the primary host name'],
                    'redirect_to_primary' => ['type' => 'boolean', 'description' => 'true = this host answers with a 301 to the primary host (not for the primary one)']], ['id', 'host'])],
            ['check_site_domain', 'Checks that a host name of a site points to this installation (multisite, administrators): it fetches the token address over HTTP, else looks for the DNS TXT record, and marks the host verified when one of them matches. Hosts that are already verified answer at once.',
                $s(['id' => $pid('site id from list_owner_sites'), 'host' => $text('one of the site\'s host names')], ['id', 'host'])],
            ['update_site_domain', 'Makes a host name of a site its primary one, or sets whether it redirects to the primary host (multisite, administrators).',
                $s(['id' => $pid('site id from list_owner_sites'), 'host' => $text('one of the site\'s host names'), 'primary' => ['type' => 'boolean', 'description' => 'true = make it the primary host name'],
                    'redirect_to_primary' => ['type' => 'boolean', 'description' => 'true = 301 to the primary host; false = answer as the site itself']], ['id', 'host'])],
            ['remove_site_domain', 'Removes a host name from a site (multisite, administrators, only on the user\'s explicit request); when it was the primary one, the oldest remaining host takes over. Not the host this connection uses.',
                $s(['id' => $pid('site id from list_owner_sites'), 'host' => $text('one of the site\'s host names')], ['id', 'host'])],
        ];
    }

    /** @return array<string, mixed> */
    private function siteOutput(array $site, bool $withDomains = true): array
    {
        $db = $this->app->db();
        $allows = fn (?int $siteId): bool => $siteId !== null && \Talea\Core\ClaudeConnection::allowsSite($db, $this->app->auth()->user(), $this->app->auth()->connectionAllowedSites(), $siteId);
        $redirectId = $site['redirect_to_site_id'] === null ? null : (int) $site['redirect_to_site_id'];
        $parentId = $site['look_parent_id'] === null ? null : (int) $site['look_parent_id'];
        $out = ['id' => (string) $site['public_id'], 'name' => (string) $site['name'], 'slug' => (string) $site['slug'], 'status' => (string) $site['status'],
            'ready' => $site['ready_at'] !== null, 'clone' => (bool) $site['clone'], 'current' => (int) $site['site_id'] === \Talea\Core\Sites::currentId($db),
            'redirect_to' => $allows($redirectId) ? (string) $db->publicId('sites', (int) $redirectId) : null,
            'look_parent' => $allows($parentId) ? (string) $db->publicId('sites', (int) $parentId) : null,
            'card' => ['summary' => (string) $site['card_summary'], 'image' => (string) $site['card_image'], 'show_in_hub' => (bool) $site['show_in_hub']]];
        if ($withDomains) {
            $out['domains'] = array_map(fn (array $d): array => ['host' => (string) $d['host'], 'primary' => (bool) $d['is_primary'], 'redirect_to_primary' => (bool) $d['redirect_to_primary'], 'kind' => (string) $d['kind'], 'verified' => $d['verified_at'] !== null]
                + ($d['verified_at'] === null ? ['verify_with' => (\Talea\Core\Domains::dnsOnly($db) ? [] : ['http' => 'http://' . $d['host'] . '/.well-known/talea-domain/' . $d['token']]) + ['dns_txt' => ['name' => '_talea.' . $d['host'], 'value' => \Talea\Core\Domains::txtValue((string) $d['token'])]]] : []), (array) ($site['domains'] ?? []));
        }

        return $out;
    }

    private function siteAdmin(): void
    {
        if (!Sites::enabled()) {
            throw new \DomainException('Multisite is not switched on for this installation.');
        }
        if (!$this->app->auth()->isAdmin()) {
            throw new \DomainException('The sites of the owner are for administrators.');
        }
    }

    /** @return array<string, mixed> the row of a site by its public id; not a trashed one unless $trashed */
    private function siteByPublicId(mixed $id, bool $trashed = false): array
    {
        $db = $this->app->db();
        $site = is_string($id) && $id !== '' ? $db->byPublicId('sites', $id) : null;
        if ($site !== null && !\Talea\Core\ClaudeConnection::allowsSite($db, $this->app->auth()->user(), $this->app->auth()->connectionAllowedSites(), (int) $site['site_id'])) {
            $site = null; // unselected site answers like an unknown site
        }
        if ($site === null || $site['transfer_by'] !== null || ($site['status'] === 'trashed') !== $trashed) {
            throw new \InvalidArgumentException($site === null ? 'No such site. list_owner_sites gives the ids.' : ($trashed ? 'This site is not in the trash.' : 'This site is in the trash – restore it first (restore_site).'));
        }

        return $site;
    }

    /** @return array<string, mixed> the Sites::overview() row of a site */
    private function siteRow(int $siteId): array
    {
        foreach (Sites::overview($this->app->db(), false) as $s) {
            if ((int) $s['site_id'] === $siteId) {
                return $s;
            }
        }
        throw new \DomainException('The site does not exist.');
    }

    /** list_owner_sites */
    private function toolListOwnerSites(string $name, array $a): mixed
    {
        $this->siteAdmin();
        $db = $this->app->db();
        $user = $this->app->auth()->user();
        $allowedSites = $this->app->auth()->connectionAllowedSites();
        $overview = array_values(array_filter(
            Sites::overview($db, false),
            static fn (array $s): bool => \Talea\Core\ClaudeConnection::allowsSite($db, $user, $allowedSites, (int) $s['site_id']),
        ));
        foreach ($overview as $s) {
            $db->rememberPublicId('sites', (int) $s['site_id'], (string) $s['public_id']);
        }
        $sites = array_map(fn (array $s): array => $this->siteOutput($s) + ($s['ready'] && $s['status'] !== 'trashed' ? ['health' => \Talea\Core\SiteHealth::site($db->forSite((string) $s['prefix']))] : []), $overview);

        return ['sites' => $sites, 'next' => 'Pass a site\'s id as the site argument of any other tool to work on that site. create_site, update_site and add_site_domain manage the sites.'];
    }

    /** create_site */
    private function toolCreateSite(string $name, array $a): mixed
    {
        $this->siteAdmin();
        if ($this->app->auth()->isSiteRestricted()) {
            throw new \DomainException('This connection is limited to selected sites and cannot create new sites.');
        }
        $own = $this->app->db();
        $operator = \Talea\Core\Owners::isOperator($own, $this->app->auth()->user()); // owner 1's administration only: a client's connection is never one
        $db = $own;
        if (isset($a['owner']) && $a['owner'] !== '') {
            $owner = $operator ? \Talea\Core\Owners::byPublicId($own, (string) $a['owner']) : null;
            if ($owner === null || $owner['ready_at'] === null || $owner['status'] === 'archived') {
                throw new \InvalidArgumentException('No such owner.');
            }
            $db = $own->forOwner((string) $owner['prefix']);
        }
        $title = trim(mb_substr((string) ($a['name'] ?? ''), 0, 120));
        if ($title === '') {
            throw new \InvalidArgumentException('Give the site a name.');
        }
        if (($limit = Sites::limitRefusal($own)) !== null) {
            throw new \InvalidArgumentException($limit);
        }
        $source = $db === $own ? Sites::currentId($db) : 1;
        $clone = isset($a['clone_of']) && $a['clone_of'] !== '';
        $sourceOwner = '';
        if ($clone) {
            $from = is_string($a['clone_of']) ? $db->byPublicId('sites', $a['clone_of']) : null;
            if ($from === null && $operator && is_string($a['clone_of'])) {
                // a site of another owner (an operator's copy, Core\OwnerClone): files, components and facts are copied, nothing is linked
                $foreign = \Talea\Core\Owners::findSite($db, $a['clone_of']);
                $from = $foreign['site'] ?? null;
                $sourceOwner = (string) ($foreign['owner'] ?? '');
            }
            if ($from === null || $from['status'] === 'trashed') {
                throw new \InvalidArgumentException('No such site. list_owner_sites gives the ids.');
            }
            if ($from['ready_at'] === null) {
                throw new \InvalidArgumentException('The site to copy is not set up yet.');
            }
            $source = (int) $from['site_id'];
        }
        $parent = null;
        if (isset($a['parent']) && $a['parent'] !== '') {
            [$parent, $error] = \Talea\Core\LookFamily::checkParent($db, (string) $a['parent'], null);
            if ($error !== null) {
                throw new \InvalidArgumentException($error);
            }
        }
        $prefix = Sites::add($db, $title, Sites::freeSlug($db, $title), $source, $clone, $sourceOwner, (int) ($parent['site_id'] ?? 0));
        $site = $db->one('SELECT * FROM {sites} WHERE prefix = ?', [$prefix]) ?? throw new \DomainException('The site could not be created.');
        // set up now in a process of its own, as from the admin (a site of another owner is set up in that owner's cron run)
        $started = \Talea\Core\Owners::isFirst($db) && \Talea\Core\Background::start('provision');

        return ['site' => ['current' => false] + $this->siteOutput($site + ['domains' => []]),
            'next' => ($started ? 'The site is being set up now in the background' : 'The site is set up in the background within a few minutes') . ' (ready: true in list_owner_sites) and starts paused. Add a host name with add_site_domain, then set it live with update_site.'];
    }

    /** transfer_site */
    private function toolTransferSite(string $name, array $a): mixed
    {
        $this->siteAdmin();
        if ($this->app->auth()->isSiteRestricted()) {
            throw new \DomainException('This connection is limited to selected sites and cannot move sites to another owner.');
        }
        $db = $this->app->db();
        if (!\Talea\Core\Owners::isOperator($db, $this->app->auth()->user())) {
            throw new \DomainException('Moving a site to another owner is for the operators of the installation (several owners, the first owner\'s administration).');
        }
        if (($a['cancel'] ?? false) === true) {
            $error = \Talea\Core\SiteTransfer::cancel($db, (array) $this->app->auth()->user(), (string) ($a['id'] ?? ''));
            if ($error !== null) {
                throw new \InvalidArgumentException($error);
            }
            \Talea\Admin\ChangeLog::write($this->app, 'owners', 'transfer cancelled', (string) $a['id']);

            return ['cancelled' => true, 'site' => (string) $a['id'], 'next' => 'The move is cancelled; the site answers again.'];
        }
        $found = \Talea\Core\SiteTransfer::find($db, (string) ($a['id'] ?? ''), (string) ($a['owner'] ?? ''));
        if (is_string($found)) {
            throw new \InvalidArgumentException($found);
        }
        $report = \Talea\Core\SiteTransfer::report($found['owner'], $found['site'], $found['target']);
        if (($a['dry_run'] ?? true) !== false) {
            return ['dry_run' => true, 'report' => $report, 'next' => $report['blockers'] !== [] ? 'The blockers have to be gone before this site can move.'
                : 'Show the user what moves and the warnings. To move the site call transfer_site again with dry_run false and report_hash ' . $report['hash'] . ' – only when the user agrees.'];
        }
        $error = \Talea\Core\SiteTransfer::start($db, (array) $this->app->auth()->user(), (string) $a['id'], (string) $a['owner'], (string) ($a['report_hash'] ?? ''));
        if ($error !== null) {
            throw new \InvalidArgumentException($error);
        }
        \Talea\Admin\ChangeLog::write($this->app, 'owners', 'transfer', (string) $found['site']['name'] . ' → ' . (string) $found['target']['name']);

        return ['dry_run' => false, 'queued' => true, 'site' => (string) $found['site']['public_id'], 'owner' => (string) $found['target']['public_id'],
            'next' => 'The old site already answers 503. The move is set up in the background within a few minutes: the new site keeps this id, the host names move with it and the old site goes to the trash.'];
    }

    /** set_look_parent */
    private function toolSetLookParent(string $name, array $a): mixed
    {
        $this->siteAdmin();
        $db = $this->app->db();
        $site = $this->siteByPublicId($a['id'] ?? null);
        $parent = null;
        if (isset($a['parent']) && $a['parent'] !== '') {
            $this->siteByPublicId($a['parent']); // an unselected parent site answers like an unknown site
            [$parent, $error] = \Talea\Core\LookFamily::checkParent($db, (string) $a['parent'], (int) $site['site_id']);
            if ($error !== null) {
                throw new \InvalidArgumentException($error);
            }
        }
        $error = \Talea\Core\LookFamily::set($db, $site, $parent, !empty($a['discard_draft']), $this->app->auth()->user()['user_id'] ?? null);
        if ($error !== null) {
            throw new \DomainException($error . ' Pass discard_draft: true to go on.');
        }
        \Talea\Admin\ChangeLog::write($this->app, 'sites', $parent === null ? 'leave look family' : 'join look family', (string) $site['name'] . ($parent === null ? '' : ' → ' . $parent['name']));

        return ['site' => $this->siteOutput($this->siteRow((int) $site['site_id'])), 'next' => $parent === null ? 'The site keeps the look it has now and can change it again.'
            : ($site['ready_at'] === null ? 'The site takes the parent\'s look as soon as it is set up.' : 'The site now has the parent\'s published look and takes it again whenever the parent publishes.')];
    }

    /** trash_site */
    private function toolTrashSite(string $name, array $a): mixed
    {
        $this->siteAdmin();
        $db = $this->app->db();
        $site = $this->siteByPublicId($a['id'] ?? null);
        if ((int) $site['site_id'] === Sites::currentId($db) && (int) $site['site_id'] !== 1) {
            throw new \DomainException('This connection works on this site right now – use another site\'s host name or trash it from there.');
        }
        $error = Sites::trash($db, (int) $site['site_id']);
        if ($error !== null) {
            throw new \DomainException($error);
        }

        return ['site' => $this->siteOutput($this->siteRow((int) $site['site_id'])), 'next' => 'The site is in the trash and is deleted for good after ' . Sites::TRASH_DAYS . ' days; restore_site brings it back.'];
    }

    /** restore_site */
    private function toolRestoreSite(string $name, array $a): mixed
    {
        $this->siteAdmin();
        $site = $this->siteByPublicId($a['id'] ?? null, true);
        $error = Sites::restore($this->app->db(), (int) $site['site_id']);
        if ($error !== null) {
            throw new \InvalidArgumentException($error);
        }

        return ['site' => $this->siteOutput($this->siteRow((int) $site['site_id'])), 'next' => 'The site is back, paused.'];
    }

    /** update_site */
    private function toolUpdateSite(string $name, array $a): mixed
    {
        $this->siteAdmin();
        $db = $this->app->db();
        $site = $this->siteByPublicId($a['id'] ?? null);
        $redirect = $site['redirect_to_site_id'] === null ? null : (int) $site['redirect_to_site_id'];
        if (array_key_exists('redirect_to', $a)) {
            $redirect = $a['redirect_to'] === null || $a['redirect_to'] === '' ? null : (int) $this->siteByPublicId($a['redirect_to'])['site_id'];
        }
        $error = Sites::save($db, (int) $site['site_id'], (string) ($a['name'] ?? $site['name']), (string) ($a['status'] ?? $site['status']), $redirect);
        if ($error !== null) {
            throw new \InvalidArgumentException($error);
        }
        if (isset($a['card_summary']) || isset($a['card_image']) || isset($a['show_in_hub'])) {
            $error = Sites::saveCard($db, (int) $site['site_id'], (string) ($a['card_summary'] ?? $site['card_summary']), (string) ($a['card_image'] ?? $site['card_image']), (bool) ($a['show_in_hub'] ?? $site['show_in_hub']));
            if ($error !== null) {
                throw new \InvalidArgumentException($error);
            }
        }

        return ['site' => $this->siteOutput($this->siteRow((int) $site['site_id']))];
    }

    /** add_site_domain */
    private function toolAddSiteDomain(string $name, array $a): mixed
    {
        $this->siteAdmin();
        $db = $this->app->db();
        $site = $this->siteByPublicId($a['id'] ?? null);
        $siteId = (int) $site['site_id'];
        $verify = \Talea\Core\Domains::needsVerification($db, $this->app->auth()->user());
        $host = Sites::normalizeHost((string) ($a['host'] ?? ''), $verify);
        $first = $db->value("SELECT 1 FROM {site_domains} WHERE site_id = ? AND kind = 'domain'", [$siteId]) === null;
        $willBeVerified = $host !== null && (!$verify || (\Talea\Core\Owners::isFirst($db) && \Talea\Core\Domains::envVerified($host)));
        if (($a['primary'] ?? false) === true) {
            if (\Talea\Core\SiteUrl::lockedForSite($db, $siteId)) {
                throw new \DomainException(\Talea\Core\SiteUrl::LOCKED_MESSAGE);
            }
            if ($host !== null) {
                if (!$willBeVerified) {
                    throw new \DomainException('Verify this host name before making it the primary host name. Add it without primary first, verify it with check_site_domain, then call update_site_domain.');
                }
                $this->guardPrimaryChange($site, $host);
            }
        } elseif ($first && $willBeVerified) {
            if (\Talea\Core\SiteUrl::lockedForSite($db, $siteId) && $host !== \Talea\Core\SiteUrl::hostOf(\Talea\Core\SiteUrl::fromEnvironment())) {
                throw new \DomainException(\Talea\Core\SiteUrl::LOCKED_MESSAGE);
            }
            $this->guardPrimaryChange($site, $host);
        }
        $error = Sites::addDomain($db, $siteId, (string) ($a['host'] ?? ''), $verify, $this->app);
        if ($error !== null) {
            throw new \InvalidArgumentException($error);
        }
        $this->applyDomainFlags($site, (string) $host, $a);

        return ['site' => $this->siteOutput($this->siteRow($siteId))];
    }

    /** check_site_domain */
    private function toolCheckSiteDomain(string $name, array $a): mixed
    {
        $this->siteAdmin();
        $db = $this->app->db();
        $site = $this->siteByPublicId($a['id'] ?? null);
        $siteId = (int) $site['site_id'];
        $domain = $db->one("SELECT * FROM {site_domains} WHERE site_id = ? AND host = ? AND kind = 'domain'", [$siteId, (string) Sites::normalizeHost((string) ($a['host'] ?? ''))]);
        if ($domain === null) {
            throw new \InvalidArgumentException('This site has no such host name. list_owner_sites shows them.');
        }
        if (!empty($domain['is_primary']) && $domain['verified_at'] === null) {
            if (\Talea\Core\SiteUrl::lockedForSite($db, $siteId) && (string) $domain['host'] !== \Talea\Core\SiteUrl::hostOf(\Talea\Core\SiteUrl::fromEnvironment())) {
                throw new \DomainException(\Talea\Core\SiteUrl::LOCKED_MESSAGE);
            }
            if (!\Talea\Core\Domains::isVerified($db, $domain)) {
                $this->guardPrimaryChange($site, (string) $domain['host']);
            }
        }
        $error = \Talea\Core\Domains::check($db, $domain);
        if ($error !== null) {
            throw new \DomainException($error);
        }

        return ['site' => $this->siteOutput($this->siteRow($siteId))];
    }

    /** update_site_domain */
    private function toolUpdateSiteDomain(string $name, array $a): mixed
    {
        $this->siteAdmin();
        $site = $this->siteByPublicId($a['id'] ?? null);
        $host = (string) Sites::normalizeHost((string) ($a['host'] ?? ''));
        if ($this->app->db()->value('SELECT 1 FROM {site_domains} WHERE site_id = ? AND host = ?', [(int) $site['site_id'], $host]) === null) {
            throw new \InvalidArgumentException('This site has no such host name. list_owner_sites shows them.');
        }
        $this->applyDomainFlags($site, $host, $a);

        return ['site' => $this->siteOutput($this->siteRow((int) $site['site_id']))];
    }

    /** remove_site_domain */
    private function toolRemoveSiteDomain(string $name, array $a): mixed
    {
        $this->siteAdmin();
        $db = $this->app->db();
        $site = $this->siteByPublicId($a['id'] ?? null);
        $siteId = (int) $site['site_id'];
        $domain = $db->one('SELECT * FROM {site_domains} WHERE site_id = ? AND host = ?', [$siteId, (string) Sites::normalizeHost((string) ($a['host'] ?? ''))]);
        if ($domain === null) {
            throw new \InvalidArgumentException('This site has no such host name. list_owner_sites shows them.');
        }
        if (!empty($domain['is_primary'])) {
            if (\Talea\Core\SiteUrl::lockedForSite($db, $siteId)) {
                throw new \DomainException(\Talea\Core\SiteUrl::LOCKED_MESSAGE);
            }
            $nextRow = $db->one("SELECT host, verified_at FROM {site_domains} WHERE site_id = ? AND kind = 'domain' AND domain_id <> ? ORDER BY CASE WHEN verified_at IS NULL THEN 1 ELSE 0 END, domain_id LIMIT 1", [$siteId, (int) $domain['domain_id']]);
            $next = $nextRow !== null && \Talea\Core\Domains::isVerified($db, $nextRow) ? (string) $nextRow['host'] : '';
            if ($next === '' && $siteId === 1) {
                $previewRow = $db->one("SELECT host, verified_at FROM {site_domains} WHERE site_id = 1 AND kind = 'preview' ORDER BY domain_id LIMIT 1");
                if ($previewRow !== null && \Talea\Core\Domains::isVerified($db, $previewRow)) {
                    $next = (string) $previewRow['host'];
                }
            }
            $currentPrimary = $siteId === 1 ? Sites::primaryLoginHost($db) : $this->verifiedPrimaryHost($siteId);
            $oldHosts = array_values(array_unique(array_filter([(string) $domain['host'], ...$this->siteAddressHosts($site, (string) ($currentPrimary ?? ''))])));
            if (($n = \Talea\Core\SiteUrl::passkeyFallbacksForHosts($db, $oldHosts, $next)) > 0) {
                throw new \DomainException($siteId === 1
                    ? 'This is the primary sign-in host name for all websites, and ' . $n . ' account(s) have passkeys for it that would stop working. A person removes it in Settings → Address and visibility and confirms it there.'
                    : 'Removing this primary host name changes the site address, and ' . $n . ' account(s) have passkeys for it that would stop working. A person removes it in Settings → Address and visibility and confirms it there.');
            }
        }
        $error = Sites::removeDomain($db, $siteId, (int) $domain['domain_id'], Sites::requestHost($this->app->request), $this->app);
        if ($error !== null) {
            throw new \DomainException($error);
        }

        return ['site' => $this->siteOutput($this->siteRow($siteId))];
    }

    /** primary / redirect_to_primary of add_site_domain and update_site_domain @param array<string, mixed> $site @param array<string, mixed> $a */
    private function applyDomainFlags(array $site, string $host, array $a): void
    {
        $db = $this->app->db();
        $siteId = (int) $site['site_id'];
        $domain = (array) $db->one('SELECT * FROM {site_domains} WHERE site_id = ? AND host = ?', [$siteId, $host]);
        if (($a['primary'] ?? false) === true) {
            if (\Talea\Core\SiteUrl::lockedForSite($db, $siteId)) {
                throw new \DomainException(\Talea\Core\SiteUrl::LOCKED_MESSAGE);
            }
            if (!\Talea\Core\Domains::isVerified($db, $domain)) {
                throw new \DomainException('Verify this host name before making it the primary host name.');
            }
            $this->guardPrimaryChange($site, $host);
            Sites::makePrimary($db, $siteId, (int) $domain['domain_id'], $this->app);
        }
        if (isset($a['redirect_to_primary'])) {
            if (($a['redirect_to_primary'] === true) && (bool) ((array) $db->one('SELECT is_primary FROM {site_domains} WHERE domain_id = ?', [(int) $domain['domain_id']]))['is_primary']) {
                throw new \InvalidArgumentException('The primary host name cannot redirect to itself.');
            }
            Sites::setRedirect($db, $siteId, (int) $domain['domain_id'], $a['redirect_to_primary'] === true);
        }
    }

    /** Refuses changing a site's primary host / site_url over MCP when accounts have passkeys bound to an affected host. @param array<string, mixed> $site */
    private function guardPrimaryChange(array $site, string $newHost): void
    {
        $db = $this->app->db();
        $siteId = (int) $site['site_id'];
        $currentPrimary = $siteId === 1 ? Sites::primaryLoginHost($db) : $this->verifiedPrimaryHost($siteId);
        $oldHosts = $this->siteAddressHosts($site, (string) ($currentPrimary ?? ''));
        if (($n = \Talea\Core\SiteUrl::passkeyFallbacksForHosts($db, $oldHosts, $newHost)) > 0) {
            $affected = array_values(array_filter($oldHosts, static fn (string $h): bool => strtolower($h) !== strtolower($newHost)));
            $label = $affected[0] ?? ($currentPrimary ?? $oldHosts[0]);
            throw new \DomainException($siteId === 1
                ? 'Changing the primary host name of site 1 affects central sign-in for all websites, and ' . $n . ' account(s) have passkeys for ' . $label . ' that would stop working. A person changes it in Settings → Address and visibility and confirms it there.'
                : 'Changing the primary host name changes the site address, and ' . $n . ' account(s) have passkeys for the current address that would stop working. A person changes it in Settings → Address and visibility and confirms it there.');
        }
    }

    /** Confirmed active host of $siteId > 1 (verified primary domain, else verified preview host; never an unverified row). */
    private function verifiedPrimaryHost(int $siteId): ?string
    {
        $db = $this->app->db();
        $rows = $db->all("SELECT host, verified_at, kind FROM {site_domains} WHERE site_id = ? AND (is_primary = TRUE OR kind = 'preview') ORDER BY is_primary DESC, CASE WHEN kind = 'domain' THEN 0 ELSE 1 END, domain_id", [$siteId]);
        foreach ($rows as $row) {
            if (\Talea\Core\Domains::isVerified($db, $row)) {
                return (string) $row['host'];
            }
        }

        return null;
    }

    /** Current host names tied to $site's passkeys (primary host plus stored site_url host if diverged). @param array<string, mixed> $site @return list<string> */
    private function siteAddressHosts(array $site, string $currentPrimary): array
    {
        $siteDb = $this->app->db()->forSite((string) $site['prefix']);
        $urlHost = $siteDb->tableExists('settings')
            ? \Talea\Core\SiteUrl::hostOf((string) ($siteDb->value("SELECT value FROM {settings} WHERE name = 'site_url'") ?? ''))
            : '';

        return array_values(array_filter([$currentPrimary, $urlHost]));
    }
}
