<?php

declare(strict_types=1);

namespace Talea\Admin\Modules;

use Talea\Admin\Kernel;
use Talea\Admin\Module;
use Talea\Admin\ChangeLog;
use Talea\Core\Antispam;
use Talea\Core\Background;
use Talea\Core\Backup;
use Talea\Core\Domains;
use Talea\Core\LookFamily;
use Talea\Core\Owners as OwnerRegistry;
use Talea\Core\Response;
use Talea\Core\SiteHealth;
use Talea\Core\SiteExport;
use Talea\Core\SiteImport;
use Talea\Core\SiteImports;
use Talea\Core\SiteFigures;
use Talea\Core\Sites as SiteRegistry;
use Talea\Core\WpFile;

/**
 * The owner's sites (Settings → Sites, only with TALEA_MULTISITE): create an empty site or a copy of one, name it, set its state, give
 * it host names, put it into the trash, and open it with the handoff. The module only writes rows: the tables of a new site are made
 * by cron (Core\Sites::provision), never on this request. Only administrators.
 */
final class Sites extends Module
{
    public const string IDENT = 'sites';
    public const string TABLE = 'sites';
    public const string NAME = 'Sites';
    public const string GROUP = 'Settings';
    public const string ICON = 'site';
    public const bool ADMIN_ONLY = true;

    public static function availableTo(\Talea\Core\App $app): bool
    {
        return SiteRegistry::enabled();
    }

    /**
     * The mark of a site in the picker: its initial on a colour of its own, the same on every screen and for everybody (one of
     * MARK_HUES, from the public id), so a glance tells the sites apart. The text colour is computed in CSS (admin.css, .site-mark).
     */
    public static function mark(string $name, string $publicId): string
    {
        return '<span class="site-mark" style="--site-hue: ' . self::MARK_HUES[crc32($publicId) % count(self::MARK_HUES)] . '" aria-hidden="true">' . e(mb_strtoupper(mb_substr(trim($name) !== '' ? trim($name) : '?', 0, 1))) . '</span>';
    }

    /** The hues a site mark takes (OKLCH), far enough apart to tell at a glance; which one comes from the site's public id. */
    private const array MARK_HUES = [25, 70, 140, 185, 235, 275, 320, 355];

    /** From this many other sites the site picker has a filter field. */
    public const int PICKER_FILTER = 5;

    /** @var array<string, array<string, mixed>|null> switcher() per site and person, once per request (the layout, the CSP and the palette ask) */
    private static array $switchers = [];

    /**
     * The site switcher: the site you work on and the other sites you can open (set up, not trashed, with a host name), each with its
     * status and primary host. null while the host is not routed to a site.
     *
     * @return array{current: string, current_id: string, current_status: string, current_host: string, others: list<array{public_id: string, name: string, status: string, host: string}>}|null
     */
    public static function switcher(\Talea\Core\App $app): ?array
    {
        if ($app->site === null) {
            return null;
        }
        $current = (int) $app->site['site_id'];
        $user = $app->auth()->user();
        $key = $app->db()->ownerPrefix . ':' . $current . ':' . (int) ($user['user_id'] ?? 0) . ':' . SiteRegistry::statusGeneration();
        if (array_key_exists($key, self::$switchers)) {
            return self::$switchers[$key];
        }
        $name = fn (array $s): string => $s['name'] !== '' ? (string) $s['name'] : (string) $s['slug'];
        $limited = SiteRegistry::limitedTo($app->db(), $user);
        $currentRow = null;
        $otherRows = [];
        foreach (SiteRegistry::overview($app->db(), false) as $s) {
            if ((int) $s['site_id'] === $current) {
                $currentRow = $s;
            } elseif ($s['ready'] && $s['status'] !== 'trashed' && $s['domains'] !== [] && ($limited === null || in_array((int) $s['site_id'], $limited, true))) {
                $otherRows[] = $s;
            }
        }
        $visible = $currentRow !== null ? [$currentRow, ...$otherRows] : $otherRows;
        $effective = SiteRegistry::effectiveStatuses($app->db(), $visible);
        $out = ['current' => '', 'current_id' => '', 'current_status' => '', 'current_host' => '', 'others' => []];
        if ($currentRow !== null) {
            $out['current'] = $name($currentRow);
            $out['current_id'] = (string) $currentRow['public_id'];
            $out['current_status'] = $effective[(int) $currentRow['site_id']] ?? (string) $currentRow['status'];
            $out['current_host'] = (string) ($currentRow['domains'][0]['host'] ?? '');
        }
        foreach ($otherRows as $s) {
            $out['others'][] = [
                'public_id' => (string) $s['public_id'],
                'name' => $name($s),
                'status' => $effective[(int) $s['site_id']] ?? (string) $s['status'],
                'host' => self::preferredHost($s['domains']),
            ];
        }

        return self::$switchers[$key] = $out;
    }

    /**
     * Preferred host from a site's domains, matching Core\Sites::primaryHost() order:
     * verified hosts first, then primary, then lowest domain_id.
     *
     * @param list<array<string, mixed>> $domains
     */
    private static function preferredHost(array $domains): string
    {
        $best = null;
        foreach ($domains as $d) {
            if ($best === null || [$d['verified_at'] === null, !(bool) $d['is_primary'], (int) $d['domain_id']]
                < [$best['verified_at'] === null, !(bool) $best['is_primary'], (int) $best['domain_id']]) {
                $best = $d;
            }
        }

        return (string) ($best['host'] ?? '');
    }

    /**
     * Agency mode: the other owners an operator looks after, for the site picker and the palette (one query, operators only). Each leads to
     * the owner's page, which lists its sites and opens them (Owners::actionHandoff).
     *
     * @param array<string, class-string> $modules
     * @return list<array{public_id: string, name: string, status: string}>
     */
    public static function otherOwners(\Talea\Core\App $app, array $modules): array
    {
        if (!isset($modules['owners']) || !OwnerRegistry::enabled() || !OwnerRegistry::isOperator($app->db(), $app->auth()->user())) {
            return [];
        }
        $out = [];
        foreach (OwnerRegistry::all($app->db()) as $owner) {
            if ($owner['prefix'] !== $app->db()->ownerPrefix && $owner['ready_at'] !== null && $owner['status'] !== 'trashed' && (string) $owner['public_id'] !== '') {
                $out[] = ['public_id' => (string) $owner['public_id'], 'name' => (string) ($owner['name'] !== '' ? $owner['name'] : $owner['prefix']), 'status' => (string) $owner['status']];
            }
        }

        return $out;
    }

    /**
     * The origins a form on this admin page may lead to: opening another site ends in a redirect to its host, and the admin's CSP
     * form-action guards redirects too (admin.php) – without them the browser blocks the switch. Only the sites the person may open.
     *
     * @return list<string>
     */
    public static function formOrigins(\Talea\Core\App $app): array
    {
        $switcher = self::switcher($app);
        if ($switcher === null) {
            return [];
        }
        $origins = [];
        foreach ($switcher['others'] as $other) {
            $resolved = SiteRegistry::resolveTargetSite($app->db(), $other['public_id'], $other['host']);
            if ($resolved !== null) {
                $origins[] = SiteRegistry::confirmedOrigin($app->db(), $resolved['site_id'], $resolved['host']);
            }
        }

        return array_values(array_unique($origins));
    }

    /**
     * The sites an inbox list (Enquiries, Bookings) can span with "all sites": every set-up, not trashed site, the owner's first.
     * Empty unless multisite is on, the person is an administrator and there is more than one site.
     *
     * @return list<array{site_id: int, prefix: string, public_id: string, name: string, current: bool, can_open: bool}>
     */
    public static function inboxSites(\Talea\Core\App $app): array
    {
        if (!SiteRegistry::enabled() || !$app->auth()->isAdmin()) {
            return [];
        }
        $current = (int) ($app->site['site_id'] ?? 1);
        $out = [];
        $user = $app->auth()->user();
        foreach (SiteRegistry::overview($app->db(), false) as $s) {
            if ($s['ready'] && $s['status'] !== 'trashed' && SiteRegistry::allows($app->db(), $user, (int) $s['site_id'])) {
                $out[] = ['site_id' => (int) $s['site_id'], 'prefix' => (string) $s['prefix'], 'public_id' => (string) $s['public_id'], 'name' => $s['name'] !== '' ? (string) $s['name'] : (string) $s['slug'],
                    'current' => (int) $s['site_id'] === $current, 'can_open' => $s['domains'] !== []];
            }
        }

        return count($out) > 1 ? $out : [];
    }

    /** The "this site / all sites" select of an inbox list (null when there is only one site). */
    public static function inboxFilter(\Talea\Core\App $app, bool $all): ?string
    {
        if (self::inboxSites($app) === []) {
            return null;
        }

        return '<select name="sites" aria-label="' . e(t('Sites')) . '" data-submit-on-change><option value="">' . e(t('This site')) . '</option><option value="all"' . ($all ? ' selected' : '') . '>' . e(t('All sites')) . '</option></select>';
    }

    /** The site this request belongs to (1 when the host is not routed). */
    private function currentId(): int
    {
        return (int) ($this->app->site['site_id'] ?? 1);
    }

    protected function actionList(): Response
    {
        $agency = \Talea\Core\Deployment::atLeast('agency');
        $operator = $agency && OwnerRegistry::isOperator($this->db, $this->app->auth()->user());
        // an operator walks every set-up owner (filter ?owner=<public id>); everybody else sees the owner they work in
        $owners = [['prefix' => $this->db->ownerPrefix, 'public_id' => '']];
        if ($operator) {
            $owners = array_values(array_filter(OwnerRegistry::all($this->db), fn (array $o): bool => $o['ready_at'] !== null));
        }
        $ownerFilter = $operator ? $this->request->get('owner') : '';
        $search = mb_strtolower(trim($this->request->get('search')));
        $sites = [];
        $ownerNames = [];
        foreach ($owners as $o) {
            $own = (string) $o['prefix'] === $this->db->ownerPrefix;
            $db = $own ? $this->db : $this->db->forOwner((string) $o['prefix']);
            $name = OwnerRegistry::nameOf($this->db, (string) $o['prefix']);
            if ($name === (string) $o['prefix'] && $name === $this->db->installPrefix) {
                $name = t('Main owner'); // an unnamed first owner is not shown by its table prefix
            }
            $ownerNames[(string) $o['public_id']] = $name;
            if ($ownerFilter !== '' && $ownerFilter !== (string) $o['public_id']) {
                continue;
            }
            $backup = SiteHealth::lastBackup($db);
            $overview = SiteRegistry::overview($db);
            $effective = SiteRegistry::effectiveStatuses($db, $overview);
            foreach ($overview as $s) {
                if ($search !== '' && !str_contains(mb_strtolower($s['name'] . ' ' . $s['slug'] . ' ' . implode(' ', array_column($s['domains'], 'host'))), $search)) {
                    continue;
                }
                $s['effective_status'] = $effective[(int) $s['site_id']] ?? (string) $s['status'];
                $s['health'] = $s['ready'] && $s['status'] !== 'trashed' ? SiteHealth::site($db->forSite((string) $s['prefix'])) : null;
                $s['owner_name'] = $name;
                $s['own'] = $own;
                $s['unverified'] = count(array_filter($s['domains'], fn (array $d): bool => $d['verified_at'] === null));
                $s['backup'] = $backup;
                $sites[] = $s;
            }
        }

        return $this->view('list', 'Sites', ['sites' => array_values(array_filter($sites, fn (array $s): bool => $s['status'] !== 'trashed')),
            'trash' => array_values(array_filter($sites, fn (array $s): bool => $s['status'] === 'trashed' && $s['own'])), 'current' => $this->currentId(),
            'mediaWithoutAlt' => SiteHealth::mediaWithoutAlt($this->db), 'limit' => SiteRegistry::limit('MAX_SITES'),
            'agency' => $agency, 'operator' => $operator, 'ownerNames' => $ownerNames, 'ownerFilter' => $ownerFilter, 'search' => $this->request->get('search'),
            'siteCount' => SiteRegistry::installCount($this->db), 'ownerCount' => $agency ? count(OwnerRegistry::all($this->db)) : 0, 'ownerLimit' => SiteRegistry::limit('MAX_OWNERS')]);
    }

    /** Archives a site from the list's row menu (the name stays; a redirect target is set on the edit page). */
    protected function actionArchive(): Response
    {
        $site = $this->site();
        if (!$this->request->isPost() || $site === null) {
            return $this->back();
        }
        if ((int) $site['site_id'] === $this->currentId()) {
            return $this->back('You are working on this site right now – open another one first.', '', [], 'error');
        }
        $error = SiteRegistry::save($this->db, (int) $site['site_id'], (string) ($site['name'] !== '' ? $site['name'] : $site['slug']), 'archived', null);

        return $error === null ? $this->back('The site has been saved.', '', [], 'ok') : $this->back($error, '', [], 'error');
    }

    /** The usage of this owner's sites per month as a CSV (administrators; an operator gets every owner's in the Owners area). */
    protected function actionUsage(): Response
    {
        $csv = SiteHealth::usageCsv($this->db, $this->request->getInt('months'));
        ChangeLog::write($this->app, 'sites', 'export CSV', '');

        return new Response($csv, 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="usage-' . date('Y-m-d') . '.csv"']);
    }

    /** The Overview tab: the figures of every set-up site for 7 and 30 days, one row each, and the totals. */
    protected function actionOverview(): Response
    {
        return $this->view('overview', 'Sites', ['figures' => SiteFigures::overview($this->db, $this->app->auth()->user()), 'periods' => SiteFigures::PERIODS]);
    }

    protected function actionNew(): Response
    {
        return $this->form('', $this->request->get('from') === 'file' ? 'file' : '');
    }

    protected function actionCreate(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back();
        }
        $name = trim(mb_substr($this->request->post('name'), 0, 120));
        $from = $this->request->post('from');
        $from = $from === 'copy' ? $this->request->post('copy_of') : $from; // "A copy of" with the site chosen in its list
        $mailSource = trim($this->request->post('mail_source'));
        $parentInput = $this->request->post('look_parent');
        // an empty site may start from a site template: applied as drafts when an administrator first opens it (Admin\Kernel)
        $template = $from === '' && \Talea\Builder\SiteTemplates::exists($this->request->post('template')) ? $this->request->post('template') : '';
        if (($limit = SiteRegistry::limitRefusal($this->db)) !== null) {
            return $this->form($name, $from, $limit, $parentInput, $mailSource);
        }
        if ($name === '') {
            return $this->form($name, $from, 'Fill in the site name.', $parentInput, $mailSource);
        }
        $mailSourceRow = null;
        if ($mailSource !== '') {
            [$mailSourceRow, $mailError] = SiteRegistry::checkMailSource($this->db, $this->app->auth()->user(), $mailSource);
            if ($mailError !== null) {
                return $this->form($name, $from, $mailError, $parentInput, $mailSource);
            }
        }
        if (($from === 'file' || $mailSourceRow !== null) && ($refusal = $this->app->auth()->requireFresh($this->request)) !== null) {
            return $this->form($name, $from, $from === 'file' ? t('Nothing was imported: %s', t($refusal)) : t('Nothing was created: %s', t($refusal)), $parentInput, $mailSource); // an archive brings a whole site in; adopting mail copies SMTP credentials
        }
        $mailSourceId = (int) ($mailSourceRow['site_id'] ?? 0);
        if ($from === 'file') {
            try {
                $prefix = self::importArchive($this->db, $this->request, $name, (int) $this->app->auth()->id(), OwnerRegistry::isFirst($this->db), $mailSourceId);
            } catch (\RuntimeException $e) {
                return $this->form($name, $from, $e->getMessage(), $parentInput, $mailSource);
            }
            ChangeLog::write($this->app, 'sites', 'import', $name);
            OwnerRegistry::isFirst($this->db) && Background::start('provision'); // starts now; where that is not possible the next cron run does it

            return $this->back('The archive is being imported in the background. The other sites keep working meanwhile.', 'progress', ['id' => (string) $this->db->value('SELECT public_id FROM {sites} WHERE prefix = ?', [$prefix])]);
        }
        $parent = null;
        if ($parentInput !== '') {
            [$parent, $error] = LookFamily::checkParent($this->db, $parentInput, null);
            if ($error !== null) {
                return $this->form($name, $from, $error, $parentInput, $mailSource);
            }
        }
        $source = $this->currentId();
        if ($from !== '') {
            $row = $this->db->byPublicId('sites', $from); // this owner's sites only: copying across owners is the operators' tool in the Owners area
            if ($row === null || $row['status'] === 'trashed' || $row['ready_at'] === null) {
                return $this->form($name, $from, 'Choose a site that is set up to copy.', $parentInput, $mailSource);
            }
            $source = (int) $row['site_id'];
        }
        $prefix = SiteRegistry::add($this->db, $name, SiteRegistry::freeSlug($this->db, $name), $source, $from !== '', '', (int) ($parent['site_id'] ?? 0), $mailSourceId);
        if ($template !== '') {
            $this->db->update('sites', ['template' => $template], ['prefix' => $prefix]);
        }
        // set up now in a process of its own, as an import is; where that is not possible the next cron run does it
        OwnerRegistry::isFirst($this->db) && Background::start('provision');

        return $this->back($template !== '' ? 'The site is created and being set up in the background. When you first open it, the template is waiting there as drafts.' : 'The site is created. It is being set up in the background and appears as ready within a few minutes.');
    }

    /** The old address of the import form: the new-site page with "Import from a file" chosen. */
    protected function actionImport(): Response
    {
        return $this->back('', 'new', ['from' => 'file']);
    }

    /**
     * Makes a site of $owner from the uploaded archive (field `file`) or, where the installation's own import folder is the person's (the first
     * owner), from a file already there (field `existing`).
     *
     * @return string the table prefix of the new site
     * @throws \RuntimeException
     */
    public static function importArchive(\Talea\Core\Db $owner, \Talea\Core\Request $request, string $name, int $admin, bool $fromFolder, int $mailSource = 0): string
    {
        $upload = $request->file('file');
        if ($upload !== null && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string) $upload['tmp_name'])) {
            self::requireArchive((string) $upload['tmp_name']);

            return SiteImports::create($owner, $name, (string) $upload['tmp_name'], (string) pathinfo((string) $upload['name'], PATHINFO_EXTENSION), $admin, move_uploaded_file(...), $mailSource);
        }
        $path = $fromFolder ? SiteImport::path($request->post('existing')) : null;
        if ($path === null) {
            throw new \RuntimeException('The file could not be uploaded. If it is larger than the server allows, upload it over FTP into the storage/import/ folder.');
        }
        self::requireArchive($path);

        return SiteImports::create($owner, $name, $path, (string) pathinfo($path, PATHINFO_EXTENSION), $admin, rename(...), $mailSource);
    }

    /** The same detection as Import and export: a new site starts from a Talea archive only. @throws \RuntimeException */
    private static function requireArchive(string $path): void
    {
        if (Transfer::kind($path) !== 'talea') {
            throw new \RuntimeException('This is a WordPress export. Import it into a site under Import and export; a new site starts from a Talea export.');
        }
    }

    /** "8M" from php.ini to bytes. */
    public static function bytes(string $value): int
    {
        $number = (int) $value;

        return $number <= 0 ? PHP_INT_MAX : $number * match (strtolower(substr(trim($value), -1))) {
            'g' => 1024 ** 3, 'm' => 1024 ** 2, 'k' => 1024, default => 1,
        };
    }

    /* ---------- a client's own backups and exports (docs/specs/multisite.md, "Bringing existing sites in") ---------- */

    /** The owner's own files exist for a further owner only: the first owner's are the installation's (Settings → Backups, Import and export). */
    private function ownFiles(): ?Response
    {
        return OwnerRegistry::isFirst($this->db) || \Talea\Core\Backup::refusedInDemo() ? $this->error('The page does not exist.', 404) : null;
    }

    /** The owner's backups (all its sites in one file) and the exports of its sites. */
    protected function actionFiles(): Response
    {
        return $this->ownFiles() ?? $this->view('files', 'Backups and exports', ['backups' => Backup::listForOwner($this->db), 'exports' => SiteExport::listAll($this->db), 'hasZip' => class_exists(\ZipArchive::class)]);
    }

    protected function actionBackupCreate(): Response
    {
        if (($refused = $this->ownFiles()) !== null || !$this->request->isPost()) {
            return $refused ?? $this->back();
        }
        try {
            $file = Backup::createForOwner($this->db);
        } catch (\Throwable $e) {
            return $this->back(t('The backup could not be created: %s', t($e->getMessage())), 'files', [], 'error');
        }
        ChangeLog::write($this->app, 'sites', 'backup', $file);

        return $this->back(t('Backup %s is ready.', $file), 'files');
    }

    /** A button, not a link: a backup holds the owner's sites, so it is downloaded only on purpose and with a fresh proof (as in Settings → Backups). */
    protected function actionBackupDownload(): Response
    {
        if (($refused = $this->ownFiles()) !== null || !$this->request->isPost()) {
            return $refused ?? $this->back('', 'files');
        }
        if (($refusal = $this->app->auth()->requireFresh($this->request)) !== null) {
            return $this->back(t('Nothing was downloaded: %s', t($refusal)), 'files', [], 'error');
        }
        $path = Backup::pathForOwner($this->db, $this->request->post('file'));
        if (!is_string($path)) {
            return $this->error('Backup does not exist.', 404);
        }
        $this->sendFile($path, basename($path));
    }

    protected function actionBackupDelete(): Response
    {
        if (($refused = $this->ownFiles()) !== null) {
            return $refused;
        }
        $path = Backup::pathForOwner($this->db, $this->request->post('file'));
        if ($this->request->isPost() && $path !== null) {
            unlink($path);
            ChangeLog::backup($this->app, 'sites', 'backup_delete', $path);
        }

        return $this->back('Backup deleted.', 'files');
    }

    /** Puts this owner's tables (all its sites) back from one of its backups; the state before is saved as a new backup first, and comes back if the restore fails. */
    protected function actionBackupRestore(): Response
    {
        if (($refused = $this->ownFiles()) !== null || !$this->request->isPost()) {
            return $refused ?? $this->back('', 'files');
        }
        if (($refusal = $this->app->auth()->requireFresh($this->request)) !== null) {
            return $this->back(t('Nothing was restored: %s', t($refusal)), 'files', [], 'error'); // every site of the owner is replaced
        }
        $file = $this->request->post('file');
        try {
            // the safety backup must not rotate away the file it is about to restore
            $safety = Backup::createForOwner($this->db, 'before_restore', $file);
            $report = Backup::restoreForOwnerWithReport($this->db, $file);
        } catch (\Throwable $e) {
            $reverted = false;
            if (isset($safety)) {
                try {
                    Backup::restoreForOwner($this->db, $safety, false); // the safety backup is exactly the state before: nothing of today to keep
                    $reverted = true;
                } catch (\Throwable) {
                    // the revert failed – the state before is in the backup $safety
                }
            }
            \Talea\Front\Cache::clearAll();
            Kernel::forgetMigrationsCheck($this->app->session);

            return $this->back(t('Restore failed: %s', t($e->getMessage())) . ' ' . ($reverted ? t('The database is back in its state before the restore.') : (isset($safety) ? t('The state before the restore is in backup %s – please restore it.', $safety) : '')), 'files', [], 'error');
        }
        \Talea\Front\Cache::clearAll();
        Kernel::forgetMigrationsCheck($this->app->session);
        ChangeLog::backup($this->app, 'sites', 'backup_restore', $file);

        return $this->back(t('The sites have been restored from the backup (statements: %d). The state before the restore is saved in backup %s.', $report['statements'], $safety) . \Talea\Core\RestoreGuard::summary($report), 'files');
    }

    /** An open-format export of THIS site (pages, news, media of the owner\'s folder …) that another Talea imports. */
    protected function actionExportCreate(): Response
    {
        if (($refused = $this->ownFiles()) !== null || !$this->request->isPost()) {
            return $refused ?? $this->back();
        }
        if (($refusal = $this->app->auth()->requireFresh($this->request)) !== null) {
            return $this->back(t('Nothing was exported: %s', t($refusal)), 'files', [], 'error'); // the archive carries the whole site out
        }
        try {
            $result = SiteExport::create($this->db, $this->app->settings());
        } catch (\RuntimeException $e) {
            return $this->back($e->getMessage(), 'files', [], 'error');
        }
        if ($result['reason'] !== '') {
            $this->app->session->flash('info', $result['reason']);
        }
        ChangeLog::write($this->app, 'sites', 'export', $result['file']);

        return $this->back('The export is ready – download it from the list below.', 'files');
    }

    /** A button, not a link: the archive holds the whole site, so it is downloaded only on purpose and with a fresh proof (as in Import and export). */
    protected function actionExportDownload(): Response
    {
        if (($refused = $this->ownFiles()) !== null || !$this->request->isPost()) {
            return $refused ?? $this->back('', 'files');
        }
        if (($refusal = $this->app->auth()->requireFresh($this->request)) !== null) {
            return $this->back(t('Nothing was downloaded: %s', t($refusal)), 'files', [], 'error');
        }
        $path = SiteExport::path($this->request->post('file'), $this->db);
        if (!is_string($path)) {
            return $this->error('The export does not exist.', 404);
        }
        $this->sendFile($path, basename($path));
    }

    protected function actionExportDelete(): Response
    {
        if (($refused = $this->ownFiles()) !== null) {
            return $refused;
        }
        $path = SiteExport::path($this->request->post('file'), $this->db);
        if ($this->request->isPost() && $path !== null) {
            unlink($path);
        }

        return $this->back('The export has been deleted.', 'files');
    }

    protected function actionEdit(): Response
    {
        $site = $this->site();
        if ($site !== null && $site['ready_at'] === null && $site['import_file'] !== '' && $site['import_error'] === '') {
            return $this->back('', 'progress', ['id' => $site['public_id']]); // an import in progress has its own screen
        }

        return $site === null ? $this->error('The site does not exist.', 404) : $this->editForm($site);
    }

    /** What the import of a new site is doing: the steps, the numbers and a bar; the script of the page asks `status` until the site is ready or the import stopped. */
    protected function actionProgress(): Response
    {
        $site = $this->site();
        if ($site === null) {
            return $this->error('The site does not exist.', 404);
        }
        $status = $this->importStatus($site);
        if ($status['state'] === 'ready' || $status['state'] === 'other') {
            return $this->back($status['state'] === 'ready' ? 'The site is ready.' : '', 'edit', ['id' => $site['public_id']]);
        }

        return $this->view('progress', 'Importing a site', ['site' => $site, 'status' => $status, 'statusUrl' => $this->url('status', ['id' => $site['public_id']])]);
    }

    /** The same as JSON, for the script of the progress screen. */
    protected function actionStatus(): Response
    {
        $site = $this->site();

        return $site === null ? Response::json(['state' => 'failed', 'error' => t('The site does not exist.')], 404) : Response::json($this->importStatus($site) + ['next' => $this->url('edit', ['id' => $site['public_id']])]);
    }

    /**
     * @param array<string, mixed> $site
     * @return array{state: string, percent: int, steps: list<array{label: string, state: string}>, error: string, waiting: string}
     *         state: running | ready | failed | other (not an import: the site is being set up); waiting: '' | starting | stale
     */
    private function importStatus(array $site): array
    {
        $status = ['state' => 'running', 'percent' => 0, 'steps' => [], 'error' => '', 'waiting' => ''];
        if ($site['ready_at'] !== null) {
            return ['state' => 'ready'] + $status;
        }
        $progress = SiteImports::progress($site);
        if ($site['import_error'] !== '' || ($site['import_file'] !== '' && $progress === null)) {
            return ['state' => 'failed', 'error' => $site['import_error'] !== '' ? (string) $site['import_error'] : t('The archive is gone – create the site again from the export.')] + $status;
        }
        if ($progress === null) {
            return ['state' => 'other'] + $status;
        }
        $at = ['queued' => 0, 'preparing' => 0, 'preview' => 0, 'data' => 1, 'media' => 2, 'done' => 3][$progress['phase']] ?? 0;
        $labels = [
            t('Reading the archive'),
            $at >= 1 ? t('Importing pages, news and settings (%d of %d)', $progress['rows_done'], $progress['rows']) : t('Importing pages, news and settings'),
            $at >= 2 && $progress['media'] > 0 ? t('Copying images and files (%d of %d)', $progress['media_done'], $progress['media']) : t('Copying images and files'),
            t('Finishing'),
        ];
        $status['steps'] = array_map(static fn (string $label, int $i): array => ['label' => $label, 'state' => $i < $at ? 'finished' : ($i === $at ? 'active' : '')], $labels, array_keys($labels));
        $status['percent'] = $progress['percent'];
        $status['waiting'] = $at > 0 ? '' : (time() - (int) $this->app->settings()->get('tasks_last_run') > 900 && time() - strtotime((string) $site['created_at']) > 900 ? 'stale' : 'starting');

        return $status;
    }

    protected function actionSave(): Response
    {
        $site = $this->site();
        if (!$this->request->isPost() || $site === null) {
            return $this->back();
        }
        $target = $this->request->post('redirect_to');
        $targetRow = $target === '' ? null : $this->db->byPublicId('sites', $target);
        $error = SiteRegistry::save($this->db, (int) $site['site_id'], $this->request->post('name'), $this->request->post('status'), $targetRow === null ? null : (int) $targetRow['site_id'])
            ?? SiteRegistry::saveCard($this->db, (int) $site['site_id'], $this->request->post('card_summary'), $this->request->post('card_image'), $this->request->postBool('show_in_hub'));

        return $error === null ? $this->back('The site has been saved.', 'edit', ['id' => $site['public_id']]) : $this->back($error, 'edit', ['id' => $site['public_id']], 'error');
    }

    protected function actionTrash(): Response
    {
        $site = $this->site();
        if (!$this->request->isPost() || $site === null) {
            return $this->back();
        }
        if ((int) $site['site_id'] === $this->currentId()) {
            return $this->back('You are working on this site right now – open another one first.', '', [], 'error');
        }
        $error = SiteRegistry::trash($this->db, (int) $site['site_id']);

        return $error === null ? $this->back('The site is in the trash. It is deleted for good after 30 days.', '', [], 'ok') : $this->back($error, '', [], 'error');
    }

    /** Empties the site you are working on: an export first, then every table of the site; shared media, components and facts stay. */
    protected function actionEmpty(): Response
    {
        $site = $this->site();
        if (!$this->request->isPost() || $site === null) {
            return $this->back();
        }
        $edit = ['id' => $site['public_id']];
        if ((int) $site['site_id'] === 1) {
            return $this->back('The first site cannot be emptied.', 'edit', $edit, 'error');
        }
        if ((int) $site['site_id'] !== $this->currentId()) {
            return $this->back('Open this site first, then empty it from its own administration.', 'edit', $edit, 'error');
        }
        if (trim($this->request->post('confirm_name')) !== (string) ($site['name'] !== '' ? $site['name'] : $site['slug'])) {
            return $this->back('The name does not match. Nothing was emptied.', 'edit', $edit, 'error');
        }
        try {
            $export = SiteExport::create($this->db, $this->app->settings());
        } catch (\RuntimeException) {
            return $this->back('Nothing was emptied: the export before it could not be made.', 'edit', $edit, 'error');
        }
        $settings = $this->request->postBool('reset_settings');
        SiteRegistry::emptyContent($this->db, $settings);
        WpFile::clear();
        ChangeLog::write($this->app, 'sites', 'empty', $export['file']);

        return $this->back($settings ? 'The site is empty and its settings are reset. The export made before is in Backups and exports.' : 'The site is empty. The export made before is in Backups and exports.', 'edit', $edit, 'ok');
    }

    protected function actionRestore(): Response
    {
        $site = $this->site();
        $error = $this->request->isPost() && $site !== null ? SiteRegistry::restore($this->db, (int) $site['site_id']) : null;

        return $error !== null ? $this->back($error, '', [], 'error') : $this->back('The site is restored. It is paused until you set it live.');
    }

    protected function actionDomainAdd(): Response
    {
        $site = $this->site();
        if (!$this->request->isPost() || $site === null) {
            return $this->back();
        }
        $siteId = (int) $site['site_id'];
        $verify = Domains::needsVerification($this->db, $this->app->auth()->user());
        $raw = trim($this->request->post('host'));
        $host = SiteRegistry::normalizeHost($raw, $verify);
        $first = $this->db->value("SELECT 1 FROM {site_domains} WHERE site_id = ? AND kind = 'domain'", [$siteId]) === null;
        if ($first && \Talea\Core\SiteUrl::lockedForSite($this->db, $siteId) && $host !== \Talea\Core\SiteUrl::hostOf(\Talea\Core\SiteUrl::fromEnvironment())) {
            return $this->domainBack(\Talea\Core\SiteUrl::LOCKED_MESSAGE, (string) $site['public_id'], 'error');
        }
        if ($host === null) {
            $this->retainAddressHost(mb_substr($raw, 0, 253));

            return $this->domainBack('Enter a host name such as www.example.com – no http://, no port, no path.', (string) $site['public_id'], 'error');
        }
        $willVerify = !$verify || (OwnerRegistry::isFirst($this->db) && Domains::envVerified($host));
        if ($first && $willVerify && ($refusal = $this->app->auth()->requireFresh($this->request)) !== null) {
            $this->retainAddressHost($host, forProof: true);

            return $this->domainBack(t('The host name was not added: %s', t($refusal)), (string) $site['public_id'], 'error');
        }
        $error = SiteRegistry::addDomain($this->db, $siteId, $host, $verify, $this->app);
        if ($error !== null) {
            $this->retainAddressHost($host);

            return $this->domainBack($error, (string) $site['public_id'], 'error');
        }

        return $this->domainBack($verify ? 'The host name is added. It answers once it is verified: follow the steps next to it, then choose Check now.' : 'The host name is added.', (string) $site['public_id']);
    }

    /** Retains the typed host input for the Address and visibility tab so a refused confirmation or format error preserves it. */
    private function retainAddressHost(string $host, bool $forProof = false): void
    {
        if ($this->request->post('return') !== 'address') {
            return;
        }
        $this->app->session->set('settings_invalid', [
            'tab' => 'address',
            'fields' => ['host'],
            'values' => ['host' => $host],
            'proof' => $forProof ? ['host'] : [],
        ]);
    }

    /** Checks a host that is not verified yet (the token file over HTTP, else the DNS record); the request leaves through the safe outbound path. */
    protected function actionDomainCheck(): Response
    {
        $site = $this->site();
        $domain = $site === null ? null : $this->domain((int) $site['site_id']);
        if (!$this->request->isPost() || $site === null || $domain === null) {
            return $this->back();
        }
        if (!empty($domain['is_primary']) && !Domains::isVerified($this->db, $domain)) {
            if (\Talea\Core\SiteUrl::lockedForSite($this->db, (int) $site['site_id']) && (string) $domain['host'] !== \Talea\Core\SiteUrl::hostOf(\Talea\Core\SiteUrl::fromEnvironment())) {
                return $this->domainBack(\Talea\Core\SiteUrl::LOCKED_MESSAGE, (string) $site['public_id'], 'error');
            }
            if (($refusal = $this->app->auth()->requireFresh($this->request)) !== null) {
                return $this->domainBack(t('The host name was not verified: %s', t($refusal)), (string) $site['public_id'], 'error');
            }
        }
        $error = Domains::check($this->db, $domain);

        return $error === null ? $this->domainBack('The host name is verified and answers now.', $site['public_id']) : $this->domainBack($error, $site['public_id'], 'error');
    }

    protected function actionDomainRemove(): Response
    {
        $site = $this->site();
        $domain = $site === null ? null : $this->domain((int) $site['site_id']);
        if (!$this->request->isPost() || $site === null || $domain === null) {
            return $this->back();
        }
        if (!empty($domain['is_primary'])) {
            if (\Talea\Core\SiteUrl::lockedForSite($this->db, (int) $site['site_id'])) {
                return $this->domainBack(\Talea\Core\SiteUrl::LOCKED_MESSAGE, (string) $site['public_id'], 'error');
            }
            if (($refusal = $this->app->auth()->requireFresh($this->request)) !== null) {
                return $this->domainBack(t('Nothing was removed: %s', t($refusal)), (string) $site['public_id'], 'error');
            }
        }
        $error = SiteRegistry::removeDomain($this->db, (int) $site['site_id'], (int) $domain['domain_id'], SiteRegistry::requestHost($this->request), $this->app);

        return $error === null ? $this->domainBack('The host name is removed.', $site['public_id']) : $this->domainBack($error, $site['public_id'], 'error');
    }

    protected function actionDomainPrimary(): Response
    {
        $site = $this->site();
        $domain = $site === null ? null : $this->domain((int) $site['site_id']);
        if ($this->request->isPost() && $site !== null && $domain !== null) {
            $siteId = (int) $site['site_id'];
            if (\Talea\Core\SiteUrl::lockedForSite($this->db, $siteId)) {
                return $this->domainBack(\Talea\Core\SiteUrl::LOCKED_MESSAGE, (string) $site['public_id'], 'error');
            }
            if (!Domains::isVerified($this->db, $domain)) {
                return $this->domainBack('Verify this host name before making it the primary host name.', (string) $site['public_id'], 'error');
            }
            $siteDb = $this->db->forSite((string) $site['prefix']);
            $storedUrl = $siteDb->tableExists('settings') ? trim((string) ($siteDb->value("SELECT value FROM {settings} WHERE name = 'site_url'") ?? '')) : '';
            $derivedUrl = \Talea\Core\SiteUrl::forHost($this->db, $siteId, (string) $domain['host']);
            $needsChange = empty($domain['is_primary']) || $storedUrl !== $derivedUrl;
            if ($needsChange) {
                if (($refusal = $this->app->auth()->requireFresh($this->request)) !== null) {
                    return $this->domainBack(t('The primary host name was not changed: %s', t($refusal)), (string) $site['public_id'], 'error');
                }
            }
            SiteRegistry::makePrimary($this->db, $siteId, (int) $domain['domain_id'], $this->app);
        }

        return $this->domainBack('The primary host name is changed.', (string) ($site['public_id'] ?? ''));
    }

    protected function actionDomainRedirect(): Response
    {
        $site = $this->site();
        $domain = $site === null ? null : $this->domain((int) $site['site_id']);
        if ($this->request->isPost() && $site !== null && $domain !== null) {
            SiteRegistry::setRedirect($this->db, (int) $site['site_id'], (int) $domain['domain_id'], $this->request->post('redirect') === '1');
        }

        return $this->domainBack('The host name is saved.', (string) ($site['public_id'] ?? ''));
    }

    /** Back to the site's page, or to Settings → Address and visibility when the form came from there. */
    private function domainBack(string $message, string $id, string $type = 'ok'): Response
    {
        if ($this->request->post('return') !== 'address') {
            return $this->back($message, 'edit', ['id' => $id], $type);
        }
        $this->app->session->flash($type, $message);

        return Response::redirect($this->app->url('admin.php?module=settings&tab=address'));
    }

    /**
     * Opens another site of this owner via the browser-bound handoff flow: stores a short-lived switch intent in this
     * site's session and sends the browser to the target site first so it sets its own flow cookie before returning here
     * to receive the one-time POST handoff token.
     */
    protected function actionHandoff(): Response
    {
        $site = $this->site();
        if (!$this->request->isPost() || $site === null || $this->app->site === null) {
            return $this->back();
        }
        $target = SiteRegistry::resolveTargetSite($this->db, (string) $site['public_id']);
        if ($site['status'] === 'trashed' || $site['ready_at'] === null || (int) $site['site_id'] === $this->currentId()) {
            return $this->back('This site cannot be opened now.', '', [], 'error');
        }
        if ($target === null) {
            return $this->back('Add a host name to this site first.', 'edit', ['id' => $site['public_id']], 'error');
        }
        if (!SiteRegistry::allows($this->db, $this->app->auth()->user(), $target['site_id'])) {
            return $this->back('You have no access to this site.', '', [], 'error');
        }
        if (($moving = SiteRegistry::transferRefusal($this->db, $target['site_id'], true)) !== null) {
            return $this->back($moving, '', [], 'error');
        }
        $to = SiteRegistry::landing($this->request->post('to'));
        $targetOrigin = SiteRegistry::confirmedOrigin($this->db, $target['site_id'], $target['host']);
        // If the target site requires passkey-only and this session does not carry a passkey or backup-code factor,
        // do not issue a direct switch handoff; send the browser to the target's /admin so it confirms via passkey/backup.
        if ($this->app->auth()->passkeyOnly((array) $this->app->auth()->user(), $target['site_id']) && !$this->app->auth()->hasPasskeyFactor()) {
            $toParam = $to !== null ? '?' . http_build_query(['to' => $to]) : '';

            return Response::redirect($targetOrigin . $this->request->basePath() . '/admin' . $toParam, 303)
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('Referrer-Policy', 'no-referrer');
        }
        $nonce = bin2hex(random_bytes(16));
        $this->app->session->set('switch_intent', [
            'nonce' => $nonce,
            'site_id' => $target['site_id'],
            'site_name' => $target['name'],
            'target_host' => $target['host'],
            'to' => $to,
            'expires' => time() + 120,
        ]);
        $query = [
            'start' => $nonce,
            'from' => (string) $this->app->site['public_id'],
            'from_host' => (string) $this->app->site['host'],
        ];

        return Response::redirect($targetOrigin . $this->request->basePath() . '/admin/handoff?' . http_build_query($query), 303)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    /** @return array<string, mixed>|null the site the id parameter names */
    private function site(): ?array
    {
        $site = $this->db->byPublicId('sites', $this->request->post('id') ?: $this->request->get('id'));

        return $site !== null && $site['transfer_by'] === null ? $site : null; // the new site of a move is not the owner's to edit
    }

    /** @return array<string, mixed>|null the host (parameter `host`) of a site, from its own list only */
    private function domain(int $siteId): ?array
    {
        return $this->db->one("SELECT * FROM {site_domains} WHERE site_id = ? AND host = ? AND kind = 'domain'", [$siteId, $this->request->post('host')]);
    }

    private function form(string $name, string $from, string $error = '', string $parent = '', string $mailSource = ''): Response
    {
        $ready = array_values(array_filter(SiteRegistry::overview($this->db), fn (array $s): bool => $s['ready'] && $s['status'] !== 'trashed'));
        $mailSources = SiteRegistry::mailSources($this->db, $this->app->auth()->user());

        return $this->view('form', 'New site', ['files' => OwnerRegistry::isFirst($this->db) ? SiteImport::listAll() : [], 'existing' => $this->request->post('existing'),
            'templates' => \Talea\Builder\SiteTemplates::all(), 'template' => $this->request->post('template'), 'previews' => isset($this->kernel->modules()['appearance']) && \Talea\Install\Preview::available(),
            'uploadLimit' => min(self::bytes((string) ini_get('upload_max_filesize')), self::bytes((string) ini_get('post_max_size'))), 'name' => $name, 'from' => $from, 'error' => $error, 'sites' => $ready, 'parent' => $parent, 'parents' => self::familyParents($ready, null),
            'mailSource' => $mailSource, 'mailSources' => $mailSources]);
    }

    /**
     * The sites a site can take its look from: set up, not in the trash, not a child themselves, and not the site itself. A site that is a
     * parent cannot become a child, so it is offered none.
     *
     * @param list<array<string, mixed>> $sites
     * @return list<array<string, mixed>>
     */
    private static function familyParents(array $sites, ?array $site): array
    {
        if ($site !== null && array_filter($sites, fn (array $s): bool => (int) $s['look_parent_id'] === (int) $site['site_id']) !== []) {
            return [];
        }

        return array_values(array_filter($sites, fn (array $s): bool => $s['ready'] && $s['status'] !== 'trashed' && $s['look_parent_id'] === null && (int) $s['site_id'] !== (int) ($site['site_id'] ?? 0)));
    }

    /** Join the look family of a parent site, or leave it (empty parent): docs/specs/multisite.md, "Look families". */
    protected function actionLookParent(): Response
    {
        $site = $this->site();
        if (!$this->request->isPost() || $site === null || $site['status'] === 'trashed') {
            return $this->back();
        }
        $back = fn (string $message, string $type = 'ok'): Response => $this->back($message, 'edit', ['id' => $site['public_id']], $type);
        $parent = null;
        if ($this->request->post('parent') !== '') {
            [$parent, $error] = LookFamily::checkParent($this->db, $this->request->post('parent'), (int) $site['site_id']);
            if ($error !== null) {
                return $back($error, 'error');
            }
        }
        $error = LookFamily::set($this->db, $site, $parent, $this->request->postBool('discard_draft'), $this->app->auth()->id() ?: null);
        if ($error !== null) {
            return $back($error, 'error');
        }
        ChangeLog::write($this->app, 'sites', $parent === null ? 'leave look family' : 'join look family', (string) $site['name'] . ($parent === null ? '' : ' → ' . $parent['name']));

        return $back($parent === null ? 'The site left the look family and keeps the look it has now.' : 'The site takes its look from the parent now.');
    }

    /** @param array<string, mixed> $site */
    private function editForm(array $site): Response
    {
        $overview = SiteRegistry::overview($this->db);
        $row = current(array_filter($overview, fn (array $s): bool => (int) $s['site_id'] === (int) $site['site_id']));

        $family = ['parents' => self::familyParents($overview, $row), 'parent' => null, 'children' => array_values(array_filter($overview, fn (array $s): bool => (int) $s['look_parent_id'] === (int) $site['site_id'])),
            'hasDraft' => $row['ready'] && $row['status'] !== 'trashed' && LookFamily::hasDraft($this->db->forSite((string) $row['prefix']))];
        $mailSource = null;
        foreach ($overview as $s) {
            if ((int) $s['site_id'] === (int) $row['look_parent_id']) {
                $family['parent'] = $s;
            }
            if (($row['mail_source_site_id'] ?? null) !== null && (int) $s['site_id'] === (int) $row['mail_source_site_id']) {
                $mailSource = $s;
            }
        }

        return $this->view('edit', (string) ($site['name'] !== '' ? $site['name'] : $site['slug']), ['family' => $family, 'mailSource' => $mailSource, 'site' => $row, 'others' => array_values(array_filter($overview, fn (array $s): bool => $s['ready'] && $s['status'] !== 'trashed' && (int) $s['site_id'] !== (int) $site['site_id'])),
            'current' => $this->currentId(), 'host' => SiteRegistry::requestHost($this->request), 'dnsOnly' => Domains::dnsOnly($this->db)]);
    }
}
