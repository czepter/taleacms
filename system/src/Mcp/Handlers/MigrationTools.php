<?php

declare(strict_types=1);

namespace Talea\Mcp\Handlers;

use Talea\Core\ImageDownloader;
use Talea\Core\MigrationReport;
use Talea\Core\Whitespace;

/**
 * MCP tools for moving a site to Talea (2.7): the parity report and the import of old form entries. Part of Mcp\Tools.
 *
 * @phpstan-ignore trait.unused
 */
trait MigrationTools
{
    /** migration_report */
    private function toolMigrationReport(string $name, array $a): mixed
    {
        if (!$this->app->auth()->isAdmin()) {
            throw new \DomainException('The migration report is for administrators.');
        }
        $id = trim((string) ($a['report_id'] ?? ''));
        if ($id === '') {
            $url = trim((string) ($a['url'] ?? ''));
            $url = preg_match('#^https?://#i', $url) ? $url : 'https://' . $url;
            if (!\Talea\Core\WebImport::validUrl($url) || !ImageDownloader::isAvailable()) {
                throw new \InvalidArgumentException('Give the address of the old site, e.g. https://www.example.com.');
            }
            $state = MigrationReport::newState($url);
        } else {
            $state = MigrationReport::load($id) ?? throw new \InvalidArgumentException('The report does not exist; start a new one with the url.');
        }
        $report = new MigrationReport($this->app, new ImageDownloader($state['web'], true));
        if ($state['phase'] !== 'done') {
            $report->step($state);
            MigrationReport::save($state);
        }
        $r = $report->result($state);
        $s = $r['summary'];
        $rows = array_values(array_filter($r['rows'], fn (array $row): bool => $row['problems'] !== []));

        return ['report_id' => $state['id'], 'old_site' => $state['web'],
            'phase' => ['finding' => 'finding', 'check' => 'checking', 'done' => 'done'][$state['phase']] ?? $state['phase'],
            'summary' => ['addresses' => $s['urls'], 'checked' => $s['checked'], 'ok' => $s['ok'], 'redirected' => $s['redirected'],
                'not_published' => $s['hidden'], 'missing' => $s['missing'], 'errors' => $s['failed'], 'warnings' => $s['warnings'], 'old_site_reachable' => !$s['unreachable']],
            'problems' => array_map(fn (array $row): array => ['old' => $row['old'], 'new' => $row['new'] ?: null, 'status' => $row['status'],
                'problems' => array_map(fn (string $p): array => ['code' => $p, 'severity' => MigrationReport::PROBLEMS[$p] ?? 'info', 'message' => MigrationReport::describe($p)], $row['problems']),
                'old_title' => $row['old_title'], 'new_title' => $row['new_title']], array_slice($rows, 0, 100)),
            'more_problems' => max(0, count($rows) - 100),
            'site_checks' => array_map(fn (array $c): array => ['message' => $c['message'], 'fix_in' => $this->app->request->origin() . $this->app->url($c['fix'])], $r['web']),
            'next' => $state['phase'] !== 'done' ? 'Call again with the same report_id until the phase is done.'
                : 'Fix what you can as drafts (save_redirect for missing addresses, descriptions, forms), list the rest for the user, and run a new report before the domain is switched.']
            + \Talea\Mcp\Untrusted::mark(['problems']);
    }

    /** read_old_page: one page of the old site in sections (Core\OldPage) */
    private function toolReadOldPage(string $name, array $a): mixed
    {
        if (!$this->app->auth()->isAdmin()) {
            throw new \DomainException('Old pages are read by an administrator.');
        }
        $url = trim((string) ($a['url'] ?? ''));
        $url = preg_match('#^https?://#i', $url) ? $url : 'https://' . $url;
        if (!\Talea\Core\WebImport::validUrl($url) || !ImageDownloader::isAvailable()) {
            throw new \InvalidArgumentException('Give the address of the old page, e.g. https://www.example.com/services/.');
        }
        $section = isset($a['section']) ? filter_var($a['section'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => \Talea\Core\OldPage::MAX_SECTIONS - 1]]) : null;
        if ($section === false) {
            throw new \InvalidArgumentException('section: the index of a section, 0 to ' . (\Talea\Core\OldPage::MAX_SECTIONS - 1) . '.');
        }
        $format = (string) ($a['format'] ?? 'sections');
        if (!in_array($format, ['sections', 'semantic'], true)) {
            throw new \InvalidArgumentException('format: sections or semantic.');
        }
        try {
            $page = (new \Talea\Core\OldPage(new ImageDownloader($url, true)))->read($url, $section, $format);
        } catch (\RuntimeException $e) {
            throw new \InvalidArgumentException('The old page could not be read: ' . $e->getMessage());
        }

        return ['old_page' => $page,
            'next' => 'Rebuild it section by section as semantic HTML with one <style> block (rules of one class, tokens var(--tl-…)) and call build_from_html with the id of the imported page (list_layout_queue lists them); set colours and fonts once with update_design_system; tick the page off with layout_queue.']
            + \Talea\Mcp\Untrusted::mark(['old_page']);
    }

    /** list_layout_queue */
    private function toolListLayoutQueue(string $name, array $a): mixed
    {
        return $this->layoutQueue($a, 0);
    }

    /** layout_queue: the list, and with done the pages are ticked off first */
    private function toolLayoutQueue(string $name, array $a): mixed
    {
        $ticked = \Talea\Core\LayoutQueue::done($this->app->db(), array_map('intval', array_values((array) ($a['done'] ?? []))));

        return $this->layoutQueue($a, $ticked) + ['ticked_off' => $ticked];
    }

    /**
     * The imported pages still waiting for their layout, 50 at a time.
     *
     * @return array<string, mixed>
     */
    private function layoutQueue(array $a, int $ticked): array
    {
        $auth = $this->app->auth();
        if (!$auth->isAdmin() && !$auth->hasModule('pages')) {
            throw new \DomainException('The layout queue is for people with the Pages section.');
        }
        $offset = max(0, (int) ($a['offset'] ?? 0));
        $queue = \Talea\Core\LayoutQueue::page($this->app->db(), $offset);
        $origin = $this->app->request->origin();

        return ['pages' => array_map(fn (array $p): array => [
            'id' => $p['page_id'], 'title' => $p['title'], 'old_address' => $p['old_address'], 'visible' => $p['visible'],
            'url' => $origin . $this->app->url(($p['language'] !== '' ? $p['language'] . '/' : '') . $p['slug']),
        ], $queue['pages']), 'total' => $queue['total'], 'more' => max(0, $queue['total'] - $offset - count($queue['pages']))]
            + \Talea\Mcp\Untrusted::mark(['pages']);
    }

    /** import_enquiries */
    private function toolImportEnquiries(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        if (!$auth->isAdmin() || !$auth->hasModule('enquiries')) {
            throw new \DomainException('Old enquiries are imported by an administrator with the Enquiries section.');
        }
        $source = strtolower(trim((string) ($a['source'] ?? '')));
        if (!preg_match('/^[a-z0-9][a-z0-9.\-]{1,30}$/', $source)) {
            throw new \InvalidArgumentException('source: a short name of where the entries come from, e.g. breakdance or old-site.cz.');
        }
        $entries = $a['entries'] ?? null;
        if (!is_array($entries) || $entries === [] || count($entries) > 200) {
            throw new \InvalidArgumentException('entries: a list of 1–200 entries; send more in further calls.');
        }
        $status = ['new' => 0, 'read' => 1, 'resolved' => 2][(string) ($a['status'] ?? 'read')] ?? throw new \InvalidArgumentException('status must be new, read or resolved.');
        $db = $this->app->db();
        $months = $this->app->settings()->int('enquiries_months');
        $limit = $months > 0 ? date('Y-m-d H:i:s', strtotime('-' . $months . ' months')) : null;
        $imported = $skipped = $old = $expiring = 0;
        $errors = [];
        foreach (array_values($entries) as $i => $e) {
            $entry = self::enquiryEntry($e);
            if (is_string($entry)) {
                $errors[] = 'entries[' . $i . ']: ' . $entry;
                continue;
            }
            if ($limit !== null && $entry['date'] < $limit && empty($a['allow_expiring'])) {
                $errors[] = 'entries[' . $i . ']: older than the ' . $months . ' months enquiries are kept – the next clean-up would delete it. Pass allow_expiring: true only if the user wants it anyway.';
                $expiring++;
                continue;
            }
            $key = sha1($entry['date'] . '|' . $entry['form'] . '|' . json_encode($entry['data'], JSON_UNESCAPED_UNICODE));
            if ($db->value('SELECT 1 FROM {import_map} WHERE source = ? AND type = ? AND source_id = ?', ['form:' . $source, 'enquiry', $key]) !== null) {
                $skipped++;
                continue;
            }
            $id = $db->insert('enquiries', ['created_at' => $entry['date'], 'form' => $entry['form'], 'source' => mb_substr('import:' . $source, 0, 40),
                'page' => $entry['page'], 'email' => $entry['email'], 'data' => (string) json_encode($entry['data'], JSON_UNESCAPED_UNICODE), 'status' => $status]);
            $db->run('INSERT INTO {import_map} (source, type, source_id, local_id) VALUES (?, ?, ?, ?)', ['form:' . $source, 'enquiry', $key, $id]);
            $imported++;
            if ($limit !== null && $entry['date'] < $limit) {
                $old++;
            }
        }

        return ['imported' => $imported, 'already_imported' => $skipped, 'errors' => $errors,
            'older_than_retention' => $old, 'refused_expiring' => $expiring,
            'note' => $old > 0 ? sprintf('%d entries are older than the %d months enquiries are kept (Settings → Privacy and cookies); the site deletes them with the next clean-up. Tell the user.', $old, $months) : null];
    }

    /**
     * One entry of import_enquiries, checked: {date, form, page, email, fields: [{label, value}] or {label: value}}.
     *
     * @return array{date: string, form: string, page: string, email: string, data: list<array{0: string, 1: string}>}|string the entry, or what is wrong
     */
    public static function enquiryEntry(mixed $e): array|string
    {
        if (!is_array($e)) {
            return 'an entry is an object';
        }
        $time = strtotime((string) ($e['date'] ?? ''));
        if ($time === false || $time > time() + 86400) {
            return 'date must be a date and time, e.g. 2025-03-14 09:30';
        }
        $fields = [];
        $raw = $e['fields'] ?? [];
        if (is_array($raw) && !array_is_list($raw)) {
            $raw = array_map(fn (string|int $k, mixed $v): array => ['label' => (string) $k, 'value' => $v], array_keys($raw), $raw);
        }
        foreach (is_array($raw) ? $raw : [] as $f) {
            if (!is_array($f) || !is_scalar($f['value'] ?? null)) {
                continue;
            }
            $label = mb_substr(Whitespace::trim((string) ($f['label'] ?? '')), 0, 200);
            $value = mb_substr(Whitespace::trim(strip_tags((string) $f['value'])), 0, 5000);
            if ($label !== '' && $value !== '') {
                $fields[] = [$label, $value];
            }
            if (count($fields) >= 60) {
                break;
            }
        }
        if ($fields === []) {
            return 'fields are empty';
        }
        $email = Whitespace::trim((string) ($e['email'] ?? ''));
        if ($email === '') {
            foreach ($fields as [, $value]) {
                if (filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    $email = $value;
                    break;
                }
            }
        }

        return ['date' => date('Y-m-d H:i:s', $time), 'form' => mb_substr(Whitespace::trim((string) ($e['form'] ?? '')), 0, 120),
            'page' => mb_substr(Whitespace::trim((string) ($e['page'] ?? '')), 0, 255),
            'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_substr($email, 0, 190) : '', 'data' => $fields];
    }
}
