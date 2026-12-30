<?php

declare(strict_types=1);

namespace Talea\Core;

use Talea\Builder\Build;
use Talea\Builder\Check;
use Talea\Builder\Components;
use Talea\Builder\SampleContent;

/**
 * Site audit (1.9): what hurts a site in search engines and for visitors, collected across the whole site – for the
 * administrator (Administration → Site audit) and for Claude (site_audit), who can then fix it.
 *
 *  - links on the site to pages, news or items that do not exist (pages, site parts, templates, components, pop-ups,
 *    the menu, collection items and news), and broken external links found by the background link check (Core\Links:
 *    since 2.14 in page builds and collection items too, with the element);
 *  - orphan pages (2.14, Core\InternalLinks): published pages, news and items nothing on the site links to;
 *  - pages and item pages without a description, duplicate titles;
 *  - menu items pointing at hidden or deleted pages;
 *  - sample content (#54, Builder\SampleContent): visible pages that still show the starter sites' placeholders in square
 *    brackets or the invented reviews, names and prices of earlier starters, and text pages and news with placeholders;
 *  - the builder check of every published build: buttons without a link, images without alt, the heading outline;
 *  - the most frequent addresses that end in 404 and have no redirect;
 *  - accessibility (2.3, the European Accessibility Act, WCAG 2.2 AA): colour contrast of the design system, links that
 *    do not say where they lead, images in text without alt, empty links, tables without header cells, frames without a
 *    title, and whether the site has an accessibility statement;
 *  - real-user speed (2.8): pages whose p75 LCP got worse by more than a quarter against the previous 30 days (Core\WebVitals);
 *  - review by (2.10): pages, news items, collection items and pop-ups whose review-by day has come (Core\Validity);
 *  - before handing the site over (2.4): what an agency checks before a client takes it – mail, backups, two-step sign-in,
 *    legal pages, indexing, tracking without consent, the client's own account, the agency's contact; since 2.8 also the
 *    security hygiene (Core\SecurityHygiene): unused accounts and Claude connections, the automatic suspension.
 *
 * Runs on demand only: a company site has hundreds of rows, not millions.
 */
final class Audit
{
    /** Kinds of findings in the order they are shown. */
    public const array KINDS = [
        'sample' => 'Sample content', 'short_link' => 'Short links', 'link' => 'Broken links', 'orphan' => 'Pages nobody links to', 'menu' => 'Menu', 'description' => 'Missing descriptions', 'title' => 'Duplicate titles',
        'build' => 'Buttons, images and headings', 'review' => 'Review by', 'job' => 'Job openings', 'document' => 'Document expires soon', 'accessibility' => 'Accessibility', 'not_found' => 'Frequent 404 errors', 'speed' => 'Speed', 'fact' => 'Facts', 'blueprint' => 'Industry checks', 'handover' => 'Before handing over',
    ];

    /** Points of a kind that has no finding; the weights sum to 100 (the site score). */
    public const array WEIGHT = [
        'sample' => 10, 'link' => 10, 'description' => 10, 'title' => 8, 'build' => 8, 'accessibility' => 8, 'speed' => 8, 'orphan' => 6, 'not_found' => 6,
        'handover' => 4, 'short_link' => 2, 'menu' => 4, 'blueprint' => 4, 'review' => 3, 'job' => 3, 'document' => 3, 'fact' => 3,
    ];

    /** The tab of each kind on the audit screen. */
    public const array CATEGORY = [
        'sample' => 'basics', 'description' => 'basics', 'title' => 'basics', 'build' => 'basics', 'orphan' => 'basics', 'menu' => 'basics',
        'link' => 'advanced', 'short_link' => 'advanced', 'not_found' => 'advanced', 'review' => 'advanced', 'job' => 'advanced', 'document' => 'advanced', 'fact' => 'advanced', 'blueprint' => 'advanced',
        'speed' => 'speed', 'handover' => 'security', 'accessibility' => 'security',
    ];

    /** At most this many findings of one kind – beyond that the list would not help anyone. */
    private const int PER_KIND = 100;

    /** @var array<string, bool> resolved internal paths */
    private array $resolved = [];

    /** @var list<array<string, mixed>> */
    private array $findings = [];

    /** @var array<string, list<array<string, mixed>>>|null slug => fields of every collection, loaded once per run (the display conditions on a field's value) */
    private ?array $collectionFields = null;

    /** @var list<array<string, mixed>>|null non-deleted pages with parsed builds, loaded once per run */
    private ?array $cachedPages = null;

    /** @var list<array<string, mixed>>|null visible news items, loaded once per run */
    private ?array $cachedNews = null;

    /** @var list<array<string, mixed>>|null visible collection items with their collections, loaded once per run */
    private ?array $cachedItems = null;

    /** @var array<string, true>|null lowercased "language|slug" of visible non-deleted pages */
    private ?array $visiblePageSlugs = null;

    /** @var array<string, true>|null lowercased "language|collection|slug" of visible detail collection items */
    private ?array $detailItemSlugs = null;

    /** @var array<string, true>|null lowercased slugs of visible non-deleted news items */
    private ?array $visibleNewsSlugs = null;

    /** @var array<string, true>|null lowercased "language|slug" of news categories */
    private ?array $categorySlugs = null;

    /** @var array<string, true>|null lowercased slugs of news tags */
    private ?array $tagSlugs = null;

    /** @var array<string, true>|null lowercased from_path of active exact redirects */
    private ?array $exactRedirects = null;

    public function __construct(private readonly App $app)
    {
    }

    /**
     * @return list<array{kind: string, where: string, message: string, edit: string, url: string, target: array<string, int|string>, element?: string}>
     */
    public function run(): array
    {
        $this->findings = [];
        $this->resolved = [];
        $this->collectionFields = null;
        $this->cachedPages = null;
        $this->cachedNews = null;
        $this->cachedItems = null;
        $this->visiblePageSlugs = null;
        $this->detailItemSlugs = null;
        $this->visibleNewsSlugs = null;
        $this->categorySlugs = null;
        $this->tagSlugs = null;
        $this->exactRedirects = null;
        $this->pages();
        $this->parts();
        $this->forms();
        $this->collections();
        $this->menus();
        $this->news();
        $this->shortLinks();
        $this->brokenLinks();
        $this->orphans();
        $this->review();
        $this->jobs();
        $this->documents();
        $this->accessibility();
        $this->notFound();
        $this->speed();
        $this->facts();
        $this->blueprint();
        $this->handover();
        $order = array_flip(array_keys(self::KINDS));
        $counts = [];
        $out = [];
        foreach ($this->findings as $f) {
            $counts[$f['kind']] = ($counts[$f['kind']] ?? 0) + 1;
            if ($counts[$f['kind']] <= self::PER_KIND) {
                $out[] = $f;
            }
        }
        usort($out, fn (array $a, array $b): int => $order[$a['kind']] <=> $order[$b['kind']]);

        return $out;
    }

    /**
     * The score of a run: the weights of the kinds without a finding.
     *
     * @param list<array{kind: string}> $findings
     * @return array{score: int, passed: list<string>, failed: array<string, int>}
     */
    public static function score(array $findings): array
    {
        $failed = array_count_values(array_column($findings, 'kind'));
        $passed = array_values(array_diff(array_keys(self::KINDS), array_keys($failed)));

        return ['score' => array_sum(array_intersect_key(self::WEIGHT, array_flip($passed))), 'passed' => $passed, 'failed' => $failed];
    }

    /**
     * The audit as the screen and site_audit show it. $persist (the admin screen only): the score is stored; the one it replaces becomes seo_audit_previous when it differs.
     * Without it nothing is written and the stored values are only read (MCP site_audit stores nothing).
     *
     * @return array{findings: list<array<string, mixed>>, score: int, previous: ?int, passed: list<string>, failed: array<string, int>}
     */
    public function scored(bool $persist = false): array
    {
        $findings = $this->run();
        $result = self::score($findings);
        $settings = $this->app->settings();
        if ($persist) {
            $before = $settings->get('seo_audit_score');
            if ($before !== '' && $before !== (string) $result['score']) {
                $settings->set('seo_audit_previous', $before);
            }
            $settings->set('seo_audit_score', (string) $result['score']);
        }
        $previous = $settings->get('seo_audit_previous');

        return ['findings' => $findings, 'previous' => $previous === '' ? null : (int) $previous] + $result;
    }

    /**
     * Only the checks of the whole site before handing it over (2.7: the end of the migration parity report).
     *
     * @return list<array<string, mixed>>
     */
    public function handoverFindings(): array
    {
        $this->findings = [];
        $this->handover();

        return $this->findings;
    }

    /* ---------- sources ---------- */

    private function pages(): void
    {
        $db = $this->app->db();
        $home = (int) $this->app->settings()->get('home_page');
        $titles = [];
        $components = Components::builds($db);
        // Load visible items before scanning page links so resolves() can index cached items without a duplicate query.
        $visibleItems = $this->visibleItems();
        foreach ($this->activePages() as $p) {
            $where = t('Page “%s”', $p['title']);
            $target = ['page' => (int) $p['page_id']];
            $url = (int) $p['page_id'] === $home ? '' : (string) $p['slug'];
            $publicId = (string) $p['public_id'];
            $edit = 'admin.php?module=pages&action=edit&id=' . $publicId;
            $builder = 'admin.php?module=pages&action=builder&id=' . $publicId;
            /** @var array<string, mixed>|null $build */
            $build = $p['_build'];
            $this->links($p['build'] ?? (string) $p['text'], $where, $build !== null ? $builder : $edit, $url, $target);
            if (!$p['visible']) {
                continue; // a hidden page is not in search engines – only its links matter (it may be published later)
            }
            $sample = $build !== null ? SampleContent::find($build) : [];
            if ($sample !== []) {
                $this->add('sample', $where, SampleContent::summary($sample), $builder, $url, $target, $sample[0]['id']);
            } elseif ($build === null && ($found = SampleContent::inText((string) $p['text'])) !== []) {
                $this->add('sample', $where, t('The page text still has placeholders in square brackets (%s) – fill them in or delete them.', implode(', ', array_slice($found, 0, 3))), $edit, $url, $target);
            }
            if ($build !== null) {
                foreach ([...Check::builds($build, true, 50, $components, siteEmail: $this->app->settings()->get('site_email')), ...Check::choiceConditions($build, null, $this->collectionFields(...))] as $c) {
                    $this->add('build', $where, $c['message'], $builder, $url, $target, $c['id']);
                }
            }
            if ($p['noindex']) {
                continue;
            }
            if (trim((string) $p['description']) === '') {
                $this->add('description', $where, t('No description for search engines – they then make up their own from the page text.'), $edit, $url, $target);
            }
            $titles[$p['language'] . '|' . mb_strtolower(trim($p['seo_title'] !== '' ? (string) $p['seo_title'] : (string) $p['title']))][] = [$where, $edit, $url, $target];
        }
        $decodedFields = [];
        foreach ($visibleItems as $p) {
            if (!$p['detail'] || $p['noindex']) {
                continue;
            }
            $where = t('Item “%s” (%s)', $p['name'], $p['collection_name']);
            $edit = 'admin.php?module=collections&action=item&id=' . $p['collection_public_id'] . '&item=' . $p['public_id'];
            $url = ($p['language'] !== '' ? $p['language'] . '/' : '') . $p['collection'] . '/' . $p['slug'];
            $target = ['collection' => (string) $p['collection'], 'item' => (int) $p['item_id']];
            $values = [];
            $rawData = json_decode((string) $p['data'], true);
            $data = is_array($rawData) ? $rawData : [];
            array_walk_recursive($data, static function (mixed $v) use (&$values): void {
                $values[] = is_string($v) ? $v : '';
            });
            if (($found = SampleContent::inText(implode(' ', $values))) !== []) {
                $this->add('sample', $where, t('The item still has placeholders in square brackets (%s) – fill them in or delete them.', implode(', ', array_slice($found, 0, 3))), $edit, $url, $target);
            }
            $collectionId = (int) $p['collection_id'];
            if (!isset($decodedFields[$collectionId])) {
                $rawFields = json_decode((string) $p['fields'], true);
                $decodedFields[$collectionId] = is_array($rawFields) ? $rawFields : [];
            }
            if (trim((string) $p['description']) === '' && !$this->hasLongerText($data, $decodedFields[$collectionId])) {
                $this->add('description', $where, t('No description for search engines and no longer text to take one from.'), $edit, $url, $target);
            }
            $titles[$p['language'] . '|' . mb_strtolower(trim($p['seo_title'] !== '' ? (string) $p['seo_title'] : (string) $p['name']))][] = [$where, $edit, $url, $target];
        }
        foreach ($titles as $key => $same) {
            if (count($same) < 2) {
                continue;
            }
            foreach ($same as [$where, $edit, $url, $target]) {
                $this->add('title', $where, t('The title “%s” is used %d times – search engines cannot tell the pages apart.', explode('|', $key, 2)[1], count($same)), $edit, $url, $target);
            }
        }
    }

    /** The published forms (records): the builder's check of each one, e.g. a file field that promises more than the server takes. */
    private function forms(): void
    {
        $db = $this->app->db();
        foreach ($db->all('SELECT form_id, public_id, name, build FROM {forms} WHERE build IS NOT NULL') as $f) {
            $build = Build::fromJson((string) $f['build']);
            foreach ($build === null ? [] : Check::builds($build, false, 50, siteEmail: $this->app->settings()->get('site_email')) as $c) {
                $this->add('build', t('Form “%s”', (string) $f['name']), $c['message'], 'admin.php?module=forms&action=detail&id=' . $f['public_id'], null, ['form' => (string) $f['public_id']], $c['id']);
            }
        }
    }

    private function parts(): void
    {
        $db = $this->app->db();
        foreach ($db->all('SELECT type, language, variant, name, build FROM {site_parts} WHERE build IS NOT NULL') as $c) {
            $where = t('Site part “%s”', trim($c['type'] . ' ' . $c['variant'] . ' ' . $c['language']));
            $edit = 'admin.php?module=parts&action=builder&type=' . rawurlencode((string) $c['type']) . ($c['variant'] !== '' ? '&variant=' . rawurlencode((string) $c['variant']) : '') . '&language=' . rawurlencode((string) $c['language']);
            $this->links((string) $c['build'], $where, $edit, null, ['part' => (string) $c['type']]);
            $partBuild = (array) Build::fromJson((string) $c['build']);
            $news = $c['type'] === 'news_item';
            foreach ([...($news ? Check::newsWrapper($partBuild) : []), ...Check::builds($partBuild, false, 50, item: $news, itemKeys: $news ? \Talea\Builder\NewsWrapper::KEYS : null, siteEmail: $this->app->settings()->get('site_email')), ...Check::choiceConditions($partBuild, $news ? [] : null, $this->collectionFields(...))] as $f) {
                $this->add('build', $where, $f['message'], $edit, null, ['part' => (string) $c['type']], $f['id']);
            }
        }
        foreach ($db->all('SELECT component_id, public_id, name, build, properties FROM {components} WHERE build IS NOT NULL AND ' . Sites::visible($db)) as $c) {
            $edit = 'admin.php?module=components&action=builder&id=' . $c['public_id'];
            $this->links((string) $c['build'], t('Component “%s”', $c['name']), $edit, null, ['component' => (int) $c['component_id']]);
            $this->choiceConditions((string) $c['build'], json_decode((string) $c['properties'], true) ?: [], t('Component “%s”', $c['name']), $edit, ['component' => (int) $c['component_id']]);
        }
        foreach ($db->all('SELECT popup_id, public_id, name, build FROM {popups} WHERE build IS NOT NULL AND active = TRUE') as $c) {
            $edit = 'admin.php?module=popups&action=builder&id=' . $c['public_id'];
            $this->links((string) $c['build'], t('Pop-up “%s”', $c['name']), $edit, null, ['popup' => (int) $c['popup_id']]);
            $this->choiceConditions((string) $c['build'], null, t('Pop-up “%s”', $c['name']), $edit, ['popup' => (int) $c['popup_id']]);
        }
    }

    private function collections(): void
    {
        $db = $this->app->db();
        $collections = $db->all('SELECT collection_id, public_id, name, slug, detail, build, fields FROM {collections}');
        $templatesByCollection = [];
        if (array_filter($collections, static fn (array $k): bool => (bool) $k['detail']) !== []) {
            foreach ($db->all('SELECT collection_id, language, build FROM {collection_templates} WHERE build IS NOT NULL ORDER BY language') as $t) {
                $templatesByCollection[(int) $t['collection_id']][] = $t;
            }
        }
        foreach ($collections as $k) {
            $fields = null;
            if ($k['detail'] && $k['build'] !== null) {
                $edit = 'admin.php?module=collections&action=builder&id=' . $k['public_id'];
                $rawFields = json_decode((string) $k['fields'], true);
                $fields = is_array($rawFields) ? $rawFields : [];
                $this->links((string) $k['build'], t('Item template of “%s”', $k['name']), $edit, null, ['collection' => (string) $k['slug']]);
                $this->choiceConditions((string) $k['build'], $fields, t('Item template of “%s”', $k['name']), $edit, ['collection' => (string) $k['slug']]);
            }
            if ($k['detail']) {
                // the templates of the language versions (the default language has its own in collections)
                foreach ($templatesByCollection[(int) $k['collection_id']] ?? [] as $t) {
                    if ($fields === null) {
                        $rawFields = json_decode((string) $k['fields'], true);
                        $fields = is_array($rawFields) ? $rawFields : [];
                    }
                    $this->choiceConditions((string) $t['build'], $fields, t('Item template of “%s”', $k['name']) . ' (' . $t['language'] . ')',
                        'admin.php?module=collections&action=builder&id=' . $k['public_id'] . '&language=' . rawurlencode((string) $t['language']), ['collection' => (string) $k['slug']]);
                }
            }
        }
        foreach ($this->visibleItems() as $p) {
            $this->links((string) $p['data'], t('Item “%s” (%s)', $p['name'], $p['collection_name']), 'admin.php?module=collections&action=item&id=' . $p['collection_public_id'] . '&item=' . $p['public_id'], null,
                ['collection' => (string) $p['collection'], 'item' => (int) $p['item_id']]);
        }
    }

    private function menus(): void
    {
        $db = $this->app->db();
        $pages = [];
        foreach ($db->all('SELECT page_id, title, visible, deleted_at FROM {pages}') as $p) {
            $pages[(int) $p['page_id']] = $p;
        }
        foreach ($db->all('SELECT location, language, items FROM {menus}') as $m) {
            $where = t('Menu “%s”', t(Menu::LOCATIONS[$m['location']] ?? $m['location'])) . ($m['language'] !== '' ? ' (' . $m['language'] . ')' : '');
            $walk = function (array $items) use (&$walk, $pages, $where): void {
                foreach ($items as $i) {
                    if (($i['type'] ?? '') === 'page') {
                        $p = $pages[(int) ($i['page_id'] ?? 0)] ?? null;
                        $message = match (true) {
                            $p === null => t('An item points at a page that no longer exists.'),
                            $p['deleted_at'] !== null => t('The item “%s” points at a page in the trash.', $p['title']),
                            !$p['visible'] => t('The item “%s” points at a hidden page – visitors do not see it in the menu.', $p['title']),
                            default => null,
                        };
                        if ($message !== null) {
                            $this->add('menu', $where, $message, 'admin.php?module=menu', null, ['menu' => 'menu']);
                        }
                    } elseif (($i['type'] ?? '') === 'link') {
                        $this->checkUrl((string) ($i['url'] ?? ''), $where, 'admin.php?module=menu', null, ['menu' => 'menu']);
                    }
                    if (is_array($i['children'] ?? null)) {
                        $walk($i['children']);
                    }
                }
            };
            $walk(json_decode((string) $m['items'], true) ?: []);
        }
    }

    private function news(): void
    {
        if (!Extensions::isEnabled($this->app->settings(), 'news')) {
            return;
        }
        foreach ($this->visibleNews() as $c) {
            $where = t('News item “%s”', $c['title']);
            $edit = 'admin.php?module=news&action=edit&id=' . $c['public_id'];
            $url = $this->relative($this->app->newsItemUrl((string) $c['slug'], (string) $c['language']));
            $this->links($c['intro'] . ' ' . $c['text'], $where, $edit, $url, ['news' => (int) $c['news_id']]);
            if (($found = SampleContent::inText($c['intro'] . ' ' . $c['text'])) !== []) {
                $this->add('sample', $where, t('The text still has placeholders in square brackets (%s) – fill them in or delete them.', implode(', ', array_slice($found, 0, 3))), $edit, $url, ['news' => (int) $c['news_id']]);
            }
        }
    }

    /**
     * A short link that has ended (Core\ShortLinks::isExpired) or whose content target is gone (targetUrl) sends visitors to the home
     * page: the owner gives it a new date or points it somewhere new. One finding per link.
     */
    private function shortLinks(): void
    {
        if (!Extensions::isEnabled($this->app->settings(), 'short_links')) {
            return;
        }
        $db = $this->app->db();
        $links = $db->all('SELECT * FROM {short_links} ORDER BY short_link_id');
        if ($links === []) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $expired = [];
        $newsIds = [];
        $itemIds = [];
        foreach ($links as $i => $link) {
            if (ShortLinks::isExpired($link, $now)) {
                $expired[$i] = true;
                continue;
            }
            $id = (int) $link['target_id'];
            if ($id <= 0) {
                continue;
            }
            if ($link['target_type'] === 'news') {
                $newsIds[$id] = $id;
            } elseif ($link['target_type'] === 'item') {
                $itemIds[$id] = $id;
            }
        }
        $visiblePages = [];
        foreach ($this->activePages() as $p) {
            if ($p['visible']) {
                $visiblePages[(int) $p['page_id']] = true;
            }
        }
        $reachableNews = [];
        foreach (array_chunk(array_values($newsIds), 500) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            foreach ($db->all('SELECT news_id FROM {news} WHERE news_id IN (' . $placeholders . ') AND visible = TRUE AND published_at <= NOW() AND deleted_at IS NULL', $chunk) as $r) {
                $reachableNews[(int) $r['news_id']] = true;
            }
        }
        $reachableItems = [];
        foreach (array_chunk(array_values($itemIds), 500) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            foreach ($db->all('SELECT i.item_id FROM {collection_items} i JOIN {collections} c ON c.collection_id = i.collection_id WHERE i.item_id IN (' . $placeholders . ") AND c.detail = TRUE AND ((i.visible = TRUE AND i.deleted_at IS NULL) OR c.hidden_redirect <> '')", $chunk) as $r) {
                $reachableItems[(int) $r['item_id']] = true;
            }
        }
        foreach ($links as $i => $link) {
            $id = (int) $link['target_id'];
            $reachable = match ((string) $link['target_type']) {
                'url' => true,
                'page' => isset($visiblePages[$id]),
                'news' => isset($reachableNews[$id]),
                'item' => isset($reachableItems[$id]),
                default => false,
            };
            $problem = match (true) {
                isset($expired[$i]) => t('The short link has expired – visitors land on the home page. Set a new date, or delete the link if it is no longer needed.'),
                !$reachable => t('The short link leads to content that is no longer public – visitors land on the home page. Point it at something else.'),
                default => null,
            };
            if ($problem !== null) {
                $this->add('short_link', '/' . $link['path'], $problem, 'admin.php?module=short_links&edit=' . $link['public_id'], null, ['short_link' => (string) $link['public_id']]);
            }
        }
    }

    /** External links the background check found broken (Core\Links) – in news items, page builds and collection items. */
    private function brokenLinks(): void
    {
        $where = ['news' => 'News item “%s”', 'page' => 'Page “%s”', 'item' => 'Item “%s”'];
        foreach (Links::broken($this->app, 200) as $v) {
            $this->findings[] = ['kind' => 'link', 'where' => t($where[$v['kind']], $v['title']), 'message' => t('The link %s does not work (%s).', $v['url'], $v['status'] === 0 ? t('no response') : 'HTTP ' . $v['status']),
                'edit' => $v['edit'], 'url' => $v['page'] === '' ? '' : $this->app->request->origin() . $this->app->url($v['page']), 'target' => $v['target']] + ($v['element'] !== '' ? ['element' => $v['element']] : []);
        }
    }

    /** Orphans (2.14, Core\InternalLinks): published content nothing on the site links to. */
    private function orphans(): void
    {
        $where = ['news' => 'News item “%s”', 'page' => 'Page “%s”', 'item' => 'Item “%s”'];
        foreach (InternalLinks::orphans($this->app) as $o) {
            $this->add('orphan', t($where[$o['kind']], $o['title']), t('No published page, menu or text links here – visitors and search engines reach it only by its address. Add a link from a related page (Claude: suggest_internal_links).'),
                $o['edit'], $o['path'], $o['target']);
        }
    }

    /** Review by (2.10): every page, news item, collection item and pop-up whose review-by day has come, with where to edit it. */
    private function review(): void
    {
        $db = $this->app->db();
        $home = (int) $this->app->settings()->get('home_page');
        $today = date('Y-m-d');
        $message = fn (string $day): string => t('Asked for a review by %s.', format_date($day));
        foreach ($db->all('SELECT page_id, public_id, title, slug, language, review_by FROM {pages} WHERE review_by IS NOT NULL AND review_by <= ? AND deleted_at IS NULL ORDER BY review_by', [$today]) as $p) {
            $this->add('review', t('Page “%s”', $p['title']), $message((string) $p['review_by']), 'admin.php?module=pages&action=edit&id=' . $p['public_id'],
                (int) $p['page_id'] === $home ? '' : ($p['language'] !== '' ? $p['language'] . '/' : '') . $p['slug'], ['page' => (int) $p['page_id']]);
        }
        if (Extensions::isEnabled($this->app->settings(), 'news')) {
            foreach ($db->all('SELECT news_id, public_id, title, slug, language, review_by FROM {news} WHERE review_by IS NOT NULL AND review_by <= ? AND deleted_at IS NULL ORDER BY review_by', [$today]) as $c) {
                $this->add('review', t('News item “%s”', $c['title']), $message((string) $c['review_by']), 'admin.php?module=news&action=edit&id=' . $c['public_id'],
                    $this->relative($this->app->newsItemUrl((string) $c['slug'], (string) $c['language'])), ['news' => (int) $c['news_id']]);
            }
        }
        foreach ($db->all('SELECT p.item_id, p.public_id, p.collection_id, p.name, p.slug, p.language, p.review_by, k.public_id AS collection_public_id, k.slug AS collection, k.name AS collection_name, k.detail FROM {collection_items} p JOIN {collections} k ON k.collection_id = p.collection_id WHERE p.review_by IS NOT NULL AND p.review_by <= ? AND p.deleted_at IS NULL ORDER BY p.review_by', [$today]) as $p) {
            $this->add('review', t('Item “%s” (%s)', $p['name'], $p['collection_name']), $message((string) $p['review_by']), 'admin.php?module=collections&action=item&id=' . $p['collection_public_id'] . '&item=' . $p['public_id'],
                $p['detail'] ? ($p['language'] !== '' ? $p['language'] . '/' : '') . $p['collection'] . '/' . $p['slug'] : null, ['collection' => (string) $p['collection'], 'item' => (int) $p['item_id']]);
        }
        foreach ($db->all('SELECT popup_id, public_id, name, review_by FROM {popups} WHERE review_by IS NOT NULL AND review_by <= ? ORDER BY review_by', [$today]) as $c) {
            $this->add('review', t('Pop-up “%s”', $c['name']), $message((string) $c['review_by']), 'admin.php?module=popups&action=edit&id=' . $c['public_id'], null, ['popup' => (int) $c['popup_id']]);
        }
    }

    /**
     * Job openings (2.11): a visible job without a closing date ("true until") never hides itself, and its JobPosting has no
     * validThrough – Google then cannot tell it from an expired one (Builder\CollectionSchema). On a person's site no job has a
     * JobPosting at all: it needs a hiring organisation.
     */
    private function jobs(): void
    {
        $person = \Talea\Front\Company::type($this->app->settings()) === 'Person';
        foreach ($this->app->db()->all('SELECT p.item_id, p.public_id, p.collection_id, p.name, p.slug, p.language, p.valid_until, k.public_id AS collection_public_id, k.slug AS collection, k.name AS collection_name, k.detail FROM {collection_items} p JOIN {collections} k ON k.collection_id = p.collection_id'
            . ' WHERE k.preset = ? AND p.visible = TRUE AND p.deleted_at IS NULL ORDER BY p.name', [Jobs::PRESET]) as $p) {
            $messages = array_filter([
                $person ? t('Job opening on a personal site – search engines need a hiring organisation, so the job gets no job posting data. If you hire as a business, choose a business type in Settings → Business details.') : '',
                $p['valid_until'] === null ? t('Job opening without a closing date – set “true until” to the application deadline: the job then hides itself and search engines get validThrough, which they need to tell an open job from an expired one.') : '',
            ]);
            foreach ($messages as $message) {
                $this->add('job', t('Item “%s” (%s)', $p['name'], $p['collection_name']), $message,
                    'admin.php?module=collections&action=item&id=' . $p['collection_public_id'] . '&item=' . $p['public_id'],
                    $p['detail'] ? ($p['language'] !== '' ? $p['language'] . '/' : '') . $p['collection'] . '/' . $p['slug'] : null, ['collection' => (string) $p['collection'], 'item' => (int) $p['item_id']]);
            }
        }
    }

    /** Document library (2.11, Core\Documents): visible documents whose true-until day comes within 30 days – a new edition is due, or the date needs moving. */
    private function documents(): void
    {
        $today = date('Y-m-d');
        $horizon = date('Y-m-d', strtotime('+' . Documents::EXPIRY_WARNING_DAYS . ' days'));
        foreach ($this->app->db()->all('SELECT p.item_id, p.public_id, p.collection_id, p.name, p.slug, p.language, p.valid_until, k.public_id AS collection_public_id, k.slug AS collection, k.name AS collection_name, k.detail FROM {collection_items} p JOIN {collections} k ON k.collection_id = p.collection_id'
            . ' WHERE k.preset = ? AND p.visible = TRUE AND p.deleted_at IS NULL AND p.valid_until IS NOT NULL AND p.valid_until BETWEEN ? AND ? ORDER BY p.valid_until', [Documents::PRESET, $today, $horizon]) as $p) {
            $this->add('document', t('Item “%s” (%s)', $p['name'], $p['collection_name']), t('The document is valid until %s – upload the new edition or move the date; the day after, it hides itself and its download address stops working.', format_date((string) $p['valid_until'])),
                'admin.php?module=collections&action=item&id=' . $p['collection_public_id'] . '&item=' . $p['public_id'],
                $p['detail'] ? ($p['language'] !== '' ? $p['language'] . '/' : '') . $p['collection'] . '/' . $p['slug'] : null, ['collection' => (string) $p['collection'], 'item' => (int) $p['item_id']]);
        }
    }

    /** Link texts that do not say where the link leads (screen reader users often list the links of a page on their own). */
    private const string VAGUE_LINK = '/^(click here|here|read more|more|learn more|details|link|this|zde|sem|tady|klikněte sem|klikněte zde|více|číst dál|číst více|' // check-english: allow
        . 'hier|mehr|weiterlesen|mehr erfahren|ici|cliquez ici|plus|en savoir plus|aquí|haz clic aquí|más|leer más|qui|clicca qui|di più|leggi di più|' // check-english: allow
        . 'tutaj|kliknij tutaj|więcej|czytaj więcej|tu|kliknite sem|viac|čítať ďalej)[.!…]?$/iu'; // check-english: allow

    /** Page addresses of an accessibility statement in the site languages. */
    private const string STATEMENT = '/(accessibility|pristupnost|prístupnosť|pristupnost|barrierefreiheit|accessibilite|accesibilidad|accessibilita|dostepnosc)/i'; // check-english: allow

    private function accessibility(): void
    {
        $s = $this->app->settings();
        // the design system: text and buttons in light and (when the site has it) dark mode
        $ds = \Talea\Builder\DesignSystem::load($s);
        $looks = ['' => $ds] + ($s->get('dark_mode') !== 'off' ? [t(' (dark mode)') => ['colors' => $ds['colors_dark'] + $ds['colors']] + $ds] : []);
        foreach ($looks as $suffix => $look) {
            foreach (\Talea\Builder\DesignSystem::contrasts($look) as $c) {
                if (!$c['ok']) {
                    $this->add('accessibility', t('Site appearance') . $suffix, t('%s has a contrast of %s : 1 – text needs at least 4.5 : 1.', t($c['description']), number_format($c['ratio'], 1)),
                        'admin.php?module=appearance', null, ['look' => 'design_system']);
                }
            }
        }
        // a language version in a script the heading or text font has no letters for (Builder\FontScripts)
        foreach (\Talea\Builder\FontScripts::problems($ds, [Language::defaults($s), ...Language::additional($s)]) as $problem) {
            $this->add('accessibility', t('Site appearance'), \Talea\Builder\FontScripts::message($problem), 'admin.php?module=appearance#panel-font', null, ['look' => $problem['key'], 'script' => $problem['script']]);
        }
        $home = (int) $s->get('home_page');
        $statement = false;
        foreach ($this->activePages() as $p) {
            if (!$p['visible']) {
                continue;
            }
            $statement = $statement || preg_match(self::STATEMENT, (string) $p['slug']) === 1;
            /** @var array<string, mixed>|null $build */
            $build = $p['_build'];
            $edit = $build !== null ? 'admin.php?module=pages&action=builder&id=' . $p['public_id'] : 'admin.php?module=pages&action=edit&id=' . $p['public_id'];
            $this->accessibleContent($build, (string) $p['text'], t('Page “%s”', $p['title']), $edit, (int) $p['page_id'] === $home ? '' : (string) $p['slug'], ['page' => (int) $p['page_id']]);
        }
        if (Extensions::isEnabled($s, 'news')) {
            foreach ($this->visibleNews() as $c) {
                $this->accessibleContent(null, $c['intro'] . ' ' . $c['text'], t('News item “%s”', $c['title']), 'admin.php?module=news&action=edit&id=' . $c['public_id'],
                    $this->relative($this->app->newsItemUrl((string) $c['slug'], (string) $c['language'])), ['news' => (int) $c['news_id']]);
            }
        }
        if (!$statement) {
            $this->add('accessibility', t('The whole site'), t('No accessibility statement – the European Accessibility Act expects a service to say how accessible it is and whom to contact about barriers. Add a page such as /accessibility.'),
                'admin.php?module=pages', null, ['site' => 'accessibility_statement']);
        }
    }

    /**
     * Accessibility of one page or news item: the HTML of its text and of the text elements of its build, and the button
     * texts of the build.
     *
     * @param array<string, mixed>|null $build
     * @param array<string, int|string> $target
     */
    private function accessibleContent(?array $build, string $text, string $where, string $edit, ?string $url, array $target): void
    {
        $fragments = [[$text, null]];
        $walk = function (array $nodes) use (&$walk, &$fragments, $where, $edit, $url, $target): void {
            foreach ($nodes as $n) {
                if (!is_array($n)) {
                    continue;
                }
                $content = is_array($n['content'] ?? null) ? $n['content'] : [];
                foreach (['html', 'text'] as $key) {
                    if (is_string($content[$key] ?? null) && str_contains($content[$key], '<')) {
                        $fragments[] = [$content[$key], (string) ($n['id'] ?? '')];
                    }
                }
                if (($n['type'] ?? '') === 'button' && is_string($content['text'] ?? null) && preg_match(self::VAGUE_LINK, trim(strip_tags($content['text'])))) {
                    $this->add('accessibility', $where, t('The button “%s” does not say what it does – screen readers read buttons and links on their own.', trim(strip_tags($content['text']))), $edit, $url, $target, (string) ($n['id'] ?? ''));
                }
                if (is_array($n['children'] ?? null)) {
                    $walk($n['children']);
                }
            }
        };
        if ($build !== null) {
            $walk($build['children'] ?? []);
        }
        foreach ($fragments as [$html, $element]) {
            if ($html === '' || !str_contains($html, '<')) {
                continue;
            }
            $found = [];
            preg_match_all('#<img\b(?![^>]*\balt=)[^>]*>#i', $html, $m);
            if ($m[0] !== []) {
                $found[] = t('An image in the text has no description for blind visitors (alt).');
            }
            preg_match_all('#<a\b([^>]*)>(.*?)</a>#is', $html, $links, PREG_SET_ORDER);
            foreach ($links as [, $attributes, $inner]) {
                $label = trim(html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5));
                if ($label === '' && !preg_match('/aria-label=|title=/i', $attributes) && !preg_match('#<img\b[^>]*\balt="[^"]+#i', $inner)) {
                    $found[] = t('A link has no text – a screen reader has nothing to read.');
                } elseif ($label !== '' && preg_match(self::VAGUE_LINK, $label)) {
                    $found[] = t('The link “%s” does not say where it leads – screen readers read links on their own.', $label);
                }
            }
            if (preg_match('#<table\b#i', $html) && !preg_match('#<th\b#i', $html)) {
                $found[] = t('A table has no header cells (th) – screen readers cannot tell what the columns mean.');
            }
            if (preg_match('#<iframe\b(?![^>]*\btitle=)#i', $html)) {
                $found[] = t('An embedded frame (iframe) has no title.');
            }
            foreach (array_unique($found) as $message) {
                $this->add('accessibility', $where, $message, $edit, $url, $target, $element);
            }
        }
    }

    /** Before handing the site over to a client (2.4) – each item says what to set and where. */
    /** The checks of the applied industry blueprints (2.11, Core\Blueprint): facts, items, company details, pages, fresh prices. */
    private function blueprint(): void
    {
        foreach (Blueprint::findings($this->app) as $i => [$name, $message, $edit]) {
            $this->add('blueprint', $name, $message, $edit, null, ['blueprint' => $i]);
        }
    }

    private function handover(): void
    {
        $s = $this->app->settings();
        $db = $this->app->db();
        $site = t('The whole site');
        $check = function (bool $ok, string $message, string $edit, string $key) use ($site): void {
            if (!$ok) {
                $this->add('handover', $site, $message, $edit, null, ['handover' => $key]);
            }
        };
        $check($s->get('site_email') !== '', t('No site e-mail: enquiries and password resets have nowhere to go.'), 'admin.php?module=settings&tab=general', 'site_email');
        $check($s->get('mail_mode') === 'smtp', t('E-mail goes out through the host’s mail() – set an SMTP server so enquiries and newsletters do not end up in spam.'), 'admin.php?module=settings&tab=mail', 'smtp');
        $check($s->get('remote_backup') !== '' && $s->get('remote_backup') !== 'off', t('Backups stay on the same server – add an off-site copy (FTPS or S3) in case the hosting is lost.'), 'admin.php?module=settings&tab=backups', 'remote_backup');
        $check(trim($s->get('company_name')) !== '' && trim($s->get('company_street')) !== '', t('Company details are missing – the footer, the imprint and search engines use them.'), 'admin.php?module=business', 'company');
        $check($s->bool('indexing'), t('Search engines are blocked – switch indexing on when the site goes live.'), 'admin.php?module=settings&tab=seo', 'indexing');
        $check($s->get('favicon') !== '' || is_file(TALEA_ROOT . '/' . MediaFolder::icon(32)), t('No site icon (favicon) – browsers and phones show a blank one.'), 'admin.php?module=appearance', 'favicon');
        $tracking = trim($s->get('ga4_id') . $s->get('matomo_url') . $s->get('marketing_code') . \Talea\Front\Seo::pixels($s)) !== '';
        $check(!$tracking || $s->get('cookies_mode') !== 'none', t('Analytics or marketing codes run without a cookie bar – visitors in the EU must consent first.'), 'admin.php?module=settings&tab=cookies', 'cookies');
        $check($s->get('security_contact') !== '', t('No security contact – add who takes reports of security problems (published as security.txt).'), 'admin.php?module=settings&tab=seo', 'security_contact');
        // accounts and access (2.8): the same findings as System status, each with the user to fix
        $hygiene = SecurityHygiene::findings($this->app);
        $userPublicIds = $this->userPublicIds([
            ...array_column($hygiene['two_step'], 'user_id'),
            ...array_column($hygiene['unused_accounts'], 'user_id'),
            ...array_column($hygiene['unused_connections'], 'user_id'),
        ]);
        foreach ($hygiene['two_step'] as $u) {
            $this->add('handover', $site, t('The administrator %s signs in without two-step sign-in or a passkey.', SecurityHygiene::displayName($u)),
                'admin.php?module=users&action=edit&id=' . ($userPublicIds[(int) $u['user_id']] ?? ''), null, ['handover' => 'two_step', 'username' => (int) $u['user_id']]);
        }
        foreach ($hygiene['unused_accounts'] as $u) {
            $this->add('handover', $site, t('The account %s has not been used for %d days (last activity %s) – block it, or let the automatic suspension do it.', SecurityHygiene::displayName($u), SecurityHygiene::daysAgo((string) $u['last']), format_date((string) $u['last'])),
                'admin.php?module=users&action=edit&id=' . ($userPublicIds[(int) $u['user_id']] ?? ''), null, ['handover' => 'unused_account', 'username' => (int) $u['user_id']]);
        }
        foreach ($hygiene['unused_connections'] as $c) {
            $this->add('handover', $site, t('The AI connection “%s” of %s has not been used for %d days – revoke it, or let the automatic suspension do it.', (string) $c['name'], (string) $c['username'], SecurityHygiene::daysAgo((string) $c['last'])),
                'admin.php?module=users&action=edit&id=' . ($userPublicIds[(int) $c['user_id']] ?? '') . '#connections', null, ['handover' => 'unused_connection', 'username' => (int) $c['user_id'], 'connection' => (string) $c['name']]);
        }
        $check(SecurityHygiene::autoSuspend($s) !== [], t('Unused accounts and AI connections are only reported – switch on the automatic suspension (Settings → General) so that leftover access closes itself.'), 'admin.php?module=settings&tab=general', 'auto_suspend');
        $check((int) $db->value('SELECT COUNT(*) FROM {users} WHERE admin < 2 AND blocked = FALSE') > 0, t('The client has no account of their own yet – create one with the Client role (Users → Roles).'), 'admin.php?module=users', 'client_account');
        Agency::visible($s) && $check($s->get('agency_name') !== '' && ($s->get('agency_email') !== '' || $s->get('agency_phone') !== ''), t('Your contact is not set – the client will not see whom to ask (Settings → General → Built and looked after by).'), 'admin.php?module=settings&tab=general', 'agency');
        if (Extensions::isEnabled($s, 'newsletter_signup')) {
            $check($s->int('tasks_last_run') > 0, t('Background tasks have never run – newsletters are sent only while they do. Add the cron line from System status.'), 'admin.php?module=status', 'cron');
        }
        // findings of switched-on add-ons (API 2, Extension\Api::handoverFindings), e.g. the domain watch
        foreach (\Talea\Extension\Registry::handoverFindings($this->app) as $finding) {
            $this->add('handover', $site, $finding['message'], $finding['edit'], null, ['handover' => $finding['key']]);
        }
    }

    private function notFound(): void
    {
        foreach (NotFound::pending($this->app, 30, 25) as $n) {
            $path = trim($n['path'], '/');
            $this->add('not_found', '/' . $path, t('%d visits in the last 30 days ended with “page not found” – add a redirect to the right page.', (int) $n['count']),
                'admin.php?module=redirects&from=' . rawurlencode('/' . $path), null, ['redirect_from' => '/' . $path]);
        }
    }

    /**
     * Business facts (2.10): a {{fact.key}} token of a fact that does not exist and a computed token that cannot be
     * computed show nothing to visitors; a proof number typed in as digits (the counter) goes stale – it should be a fact.
     */
    private function facts(): void
    {
        $known = Facts::all($this->app);
        foreach (Facts::texts($this->app->db()) as $t) {
            preg_match_all(Facts::TOKEN_PATTERN, Facts::withoutCode($t['text']), $m);
            foreach (array_unique(array_diff($m[1], array_keys($known))) as $key) {
                $this->add('fact', $t['where'], t('The fact {{fact.%s}} does not exist – visitors see nothing in its place. Create it in Facts, or fix the key.', $key), $t['edit'], null, $t['target']);
            }
            preg_match_all(Facts::COMPUTED_PATTERN, Facts::withoutCode($t['text']), $m, PREG_SET_ORDER);
            foreach (array_unique(array_map(fn (array $c): string => $c[1] . ':' . $c[2], $m)) as $token) {
                [$kind, $argument] = explode(':', $token, 2);
                if (Facts::computed($this->app, $kind, $argument) === null) {
                    $this->add('fact', $t['where'], t('The token {{%s}} cannot be computed – visitors see nothing in its place. years_since takes a year, a date (YYYY-MM-DD) or a fact with one; count takes the address of a collection, or news.', $token), $t['edit'], null, $t['target']);
                }
            }
            foreach ($t['build'] !== null ? Facts::typedNumbers($t['build']) : [] as $n) {
                $this->add('fact', $t['where'], t('The number %s is typed in – make it a fact ({{fact.key}}) or a count, so it stays true.', $n['number']), $t['edit'], null, $t['target'], $n['id']);
            }
        }
    }

    /** Real-user speed (2.8): pages that got slower – p75 LCP of the last 30 days against the 30 days before, with enough measurements in both. */
    private function speed(): void
    {
        if (!Extensions::isEnabled($this->app->settings(), 'stats')) {
            return;
        }
        foreach (WebVitals::regressions($this->app->db()) as $r) {
            $this->add('speed', $r['path'], t('Loading got slower: visitors wait %s s for the main content (p75 LCP) in the last 30 days, %s s in the 30 days before (%d measurements) – check the images, fonts and embeds above the fold.',
                format_count($r['current'] / 1000, 1), format_count($r['previous'] / 1000, 1), $r['samples']), 'admin.php?module=stats', $this->relative($r['path']), ['path' => $r['path']]);
        }
    }

    /* ---------- links ---------- */

    /** Every link in a build (JSON) or HTML; internal ones must lead somewhere. */
    private function links(string $content, string $where, string $edit, ?string $url, array $target): void
    {
        preg_match_all('#"(?:link|url|href)":"((?:[^"\\\\]|\\\\.)*)"|href=\\\\?"([^"\\\\]*)\\\\?"#', $content, $m, PREG_SET_ORDER);
        $seen = [];
        foreach ($m as $match) {
            $link = stripslashes($match[1] !== '' ? $match[1] : ($match[2] ?? ''));
            if ($link === '' || isset($seen[$link])) {
                continue;
            }
            $seen[$link] = true;
            $this->checkUrl($link, $where, $edit, $url, $target);
        }
    }

    private function checkUrl(string $link, string $where, string $edit, ?string $url, array $target): void
    {
        if ($link === '' || str_contains($link, '{{') || preg_match('#^(\#|mailto:|tel:|javascript:)#i', $link)) {
            return;
        }
        $origin = $this->app->request->origin() . $this->app->request->basePath();
        if (preg_match('#^https?://#i', $link)) {
            if (!str_starts_with(strtolower($link), strtolower($origin) . '/') && strtolower(rtrim($link, '/')) !== strtolower($origin)) {
                return; // an external link – the background link check tests those
            }
            $link = substr($link, strlen($origin));
        }
        if (!str_starts_with($link, '/')) {
            return;
        }
        $path = (string) parse_url($link, PHP_URL_PATH);
        if (!$this->resolves($path)) {
            $this->add('link', $where, t('The link %s leads to a page that does not exist.', $path), $edit, $url, $target);
        }
    }

    /** Does an internal path lead to something on the site (a page, news, an item, a file or a system address)? */
    public function resolves(string $path): bool
    {
        $path = '/' . trim(rawurldecode($path), '/');
        if (isset($this->resolved[$path])) {
            return $this->resolved[$path];
        }
        $db = $this->app->db();
        $segments = $path === '/' ? [] : explode('/', ltrim($path, '/'));
        $language = '';
        if ($segments !== [] && in_array($segments[0], Language::additional($this->app->settings()), true)) {
            $language = array_shift($segments);
        }
        // /en/contact and /contact may be two pages: the lookup stays in the link's version, and a redirect may be stored
        // with the prefix (en/old) or, from before, without it (Front\Kernel looks up both)
        $rest = '/' . implode('/', $segments);
        $redirects = array_values(array_unique([trim($path, '/'), trim($rest, '/')]));
        [$internal] = Routes::internalPath($rest, $db);
        $s = $internal === '/' ? [] : explode('/', ltrim($internal, '/'));
        $ok = match (true) {
            $s === [] => true,
            // a file waiting for approval (MediaStaging) goes public with the content that links to it; never the disk for a probe
            // like /@fs/../../proc/self/environ
            Files::isFile(ltrim($path, '/')) || Files::isFile(ltrim($path, '/'), MediaStaging::root(true)) => true,
            in_array($s[0], ['search', 'rss.xml', 'feed.json', 'sitemap.xml', 'robots.txt', 'llms.txt', 'admin.php', 'admin', 'mcp'], true) => true,
            $s[0] === 'news' => $this->newsPathExists(array_slice($s, 1), $language),
            $this->hasVisiblePage($language, implode('/', $s)) => true,
            count($s) === 2 && $this->hasDetailItem($language, $s[0], $s[1]) => true,
            $this->hasExactRedirect($redirects) => true,
            default => false,
        };

        return $this->resolved[$path] = $ok;
    }

    /**
     * Whether existing content owns the address in ANY state (hidden, scheduled, trashed): such an address is the page of
     * the content, not a dead end, so nothing may redirect it away (Core\RedirectMatcher). `resolves()` is stricter: it asks
     * whether a visitor gets an answer now.
     */
    public function owns(string $path): bool
    {
        $db = $this->app->db();
        // `about.html` is matched by a redirect for /about too (Front\Kernel::redirectRule), so it is the address of /about
        [$language, $rest] = RedirectRules::address($this->app->settings(), $path);
        [$sameLanguage, $languageParams] = Slug::scope($language);
        [$sameItemLanguage] = Slug::scope($language, 'p.language');
        [$internal] = Routes::internalPath('/' . $rest, $db);
        $s = $internal === '/' ? [] : explode('/', ltrim($internal, '/'));

        return match (true) {
            $s === [] => false,
            $s[0] === 'news' => count($s) === 2 && $db->value('SELECT 1 FROM {news} WHERE slug = ?', [$s[1]]) !== null,
            default => $db->value('SELECT 1 FROM {pages} WHERE slug = ?' . $sameLanguage, [implode('/', $s), ...$languageParams]) !== null
                || (count($s) === 2 && $db->value('SELECT 1 FROM {collection_items} p JOIN {collections} k ON k.collection_id = p.collection_id WHERE k.slug = ? AND p.slug = ?' . $sameItemLanguage, [$s[0], $s[1], ...$languageParams]) !== null),
        };
    }

    /**
     * @param list<string> $s the path after /news
     */
    private function newsPathExists(array $s, string $language = ''): bool
    {
        return match (true) {
            $s === [] => true,
            count($s) === 1 => $this->hasVisibleNews($s[0]),
            count($s) === 2 && $s[0] === 'category' => $this->hasCategory($language, $s[1]),
            count($s) === 2 && $s[0] === 'tag' => $this->hasTag($s[1]),
            default => false,
        };
    }

    private function hasVisiblePage(string $language, string $slug): bool
    {
        if ($this->visiblePageSlugs === null) {
            $set = [];
            if ($this->cachedPages !== null) {
                foreach ($this->cachedPages as $row) {
                    if ((int) $row['visible'] === 1) {
                        $set[mb_strtolower((string) $row['language'], 'UTF-8') . '|' . mb_strtolower((string) $row['slug'], 'UTF-8')] = true;
                    }
                }
            } else {
                foreach ($this->app->db()->all('SELECT language, slug FROM {pages} WHERE visible = TRUE AND deleted_at IS NULL') as $row) {
                    $set[mb_strtolower((string) $row['language'], 'UTF-8') . '|' . mb_strtolower((string) $row['slug'], 'UTF-8')] = true;
                }
            }
            $this->visiblePageSlugs = $set;
        }

        return isset($this->visiblePageSlugs[mb_strtolower($language, 'UTF-8') . '|' . mb_strtolower($slug, 'UTF-8')]);
    }

    private function hasDetailItem(string $language, string $collection, string $slug): bool
    {
        if ($this->detailItemSlugs === null) {
            $set = [];
            if ($this->cachedItems !== null) {
                foreach ($this->cachedItems as $row) {
                    if (!empty($row['detail'])) {
                        $set[mb_strtolower((string) $row['language'], 'UTF-8') . '|' . mb_strtolower((string) $row['collection'], 'UTF-8') . '|' . mb_strtolower((string) $row['slug'], 'UTF-8')] = true;
                    }
                }
            } else {
                foreach ($this->app->db()->all('SELECT p.language, k.slug AS collection, p.slug FROM {collection_items} p JOIN {collections} k ON k.collection_id = p.collection_id WHERE k.detail = TRUE AND p.visible = TRUE AND p.deleted_at IS NULL') as $row) {
                    $set[mb_strtolower((string) $row['language'], 'UTF-8') . '|' . mb_strtolower((string) $row['collection'], 'UTF-8') . '|' . mb_strtolower((string) $row['slug'], 'UTF-8')] = true;
                }
            }
            $this->detailItemSlugs = $set;
        }

        return isset($this->detailItemSlugs[mb_strtolower($language, 'UTF-8') . '|' . mb_strtolower($collection, 'UTF-8') . '|' . mb_strtolower($slug, 'UTF-8')]);
    }

    private function hasVisibleNews(string $slug): bool
    {
        if ($this->visibleNewsSlugs === null) {
            $set = [];
            foreach ($this->app->db()->all('SELECT slug FROM {news} WHERE visible = TRUE AND deleted_at IS NULL') as $row) {
                $set[mb_strtolower((string) $row['slug'], 'UTF-8')] = true;
            }
            $this->visibleNewsSlugs = $set;
        }

        return isset($this->visibleNewsSlugs[mb_strtolower($slug, 'UTF-8')]);
    }

    private function hasCategory(string $language, string $slug): bool
    {
        if ($this->categorySlugs === null) {
            $set = [];
            foreach ($this->app->db()->all('SELECT language, slug FROM {categories}') as $row) {
                $set[mb_strtolower((string) $row['language'], 'UTF-8') . '|' . mb_strtolower((string) $row['slug'], 'UTF-8')] = true;
            }
            $this->categorySlugs = $set;
        }

        return isset($this->categorySlugs[mb_strtolower($language, 'UTF-8') . '|' . mb_strtolower($slug, 'UTF-8')]);
    }

    private function hasTag(string $slug): bool
    {
        if ($this->tagSlugs === null) {
            $set = [];
            foreach ($this->app->db()->all('SELECT slug FROM {tags}') as $row) {
                $set[mb_strtolower((string) $row['slug'], 'UTF-8')] = true;
            }
            $this->tagSlugs = $set;
        }

        return isset($this->tagSlugs[mb_strtolower($slug, 'UTF-8')]);
    }

    /**
     * @param list<string> $candidates
     */
    private function hasExactRedirect(array $candidates): bool
    {
        if ($this->exactRedirects === null) {
            $set = [];
            foreach ($this->app->db()->all("SELECT from_path FROM {redirects} WHERE active = TRUE AND match_type = 'exact'") as $row) {
                $set[mb_strtolower((string) $row['from_path'], 'UTF-8')] = true;
            }
            $this->exactRedirects = $set;
        }
        foreach ($candidates as $candidate) {
            if (isset($this->exactRedirects[mb_strtolower($candidate, 'UTF-8')])) {
                return true;
            }
        }

        return false;
    }

    /* ---------- helpers ---------- */

    /**
     * Non-deleted pages with their decoded build trees, loaded once per run and shared between pages(), shortLinks() and accessibility().
     *
     * @return list<array<string, mixed>>
     */
    private function activePages(): array
    {
        if ($this->cachedPages === null) {
            $rows = $this->app->db()->all('SELECT page_id, public_id, title, seo_title, slug, description, text, build, visible, noindex, language FROM {pages} WHERE deleted_at IS NULL');
            foreach ($rows as &$row) {
                $row['_build'] = $row['build'] !== null ? Build::fromJson((string) $row['build']) : null;
            }
            unset($row);
            $this->cachedPages = $rows;
        }

        return $this->cachedPages;
    }

    /**
     * Visible news items, loaded once per run and shared between news() and accessibility().
     *
     * @return list<array<string, mixed>>
     */
    private function visibleNews(): array
    {
        return $this->cachedNews ??= $this->app->db()->all('SELECT news_id, public_id, title, slug, language, intro, text FROM {news} WHERE visible = TRUE AND deleted_at IS NULL ORDER BY published_at DESC LIMIT 500');
    }

    /**
     * Visible collection items with their collection metadata, loaded once per run and shared between pages() and collections().
     *
     * @return list<array<string, mixed>>
     */
    private function visibleItems(): array
    {
        return $this->cachedItems ??= $this->app->db()->all('SELECT p.item_id, p.public_id, p.collection_id, p.name, p.slug, p.seo_title, p.description, p.data, p.language, p.noindex, k.public_id AS collection_public_id, k.slug AS collection, k.fields, k.name AS collection_name, k.detail FROM {collection_items} p JOIN {collections} k ON k.collection_id = p.collection_id WHERE p.visible = TRUE AND p.deleted_at IS NULL');
    }

    /**
     * Resolves user public ids in batches for handover findings.
     *
     * @param list<mixed> $ids
     * @return array<int, string>
     */
    private function userPublicIds(array $ids): array
    {
        $unique = [];
        foreach ($ids as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $unique[$intId] = $intId;
            }
        }
        $out = [];
        $db = $this->app->db();
        foreach (array_chunk(array_values($unique), 500) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            foreach ($db->all('SELECT user_id, public_id FROM {users} WHERE user_id IN (' . $placeholders . ')', $chunk) as $r) {
                $out[(int) $r['user_id']] = (string) $r['public_id'];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $values
     * @param list<array<string, mixed>> $fields
     */
    private function hasLongerText(array $values, array $fields): bool
    {
        foreach ($fields as $f) {
            if (in_array($f['type'] ?? '', ['lines', 'html'], true) && trim(strip_tags((string) ($values[$f['key']] ?? ''))) !== '') {
                return true;
            }
        }

        return false;
    }

    /** A public URL of the app (with the base path) as a path inside the site. */
    private function relative(string $url): string
    {
        return ltrim(substr($url, strlen($this->app->request->basePath())), '/');
    }

    /** slug => fields of every collection, loaded once per run. @return array<string, list<array<string, mixed>>> */
    private function collectionFields(): array
    {
        return $this->collectionFields ??= Check::collectionFields($this->app->db());
    }

    /**
     * Display conditions on a field's value that cannot work in a published build (Check::choiceConditions): a renamed or removed
     * option leaves them behind, and the element then never appears ("equals") or no longer hides ("not_equals").
     *
     * @param list<array<string, mixed>>|null $fields the fields of the item around the build; null = none
     * @param array<string, int|string> $target
     */
    private function choiceConditions(string $json, ?array $fields, string $where, string $edit, array $target): void
    {
        $build = Build::fromJson($json);
        foreach ($build === null ? [] : Check::choiceConditions($build, $fields, $this->collectionFields(...)) as $c) {
            $this->add('build', $where, $c['message'], $edit, null, $target, $c['id']);
        }
    }

    /**
     * @param ?string $url path of the page on the site ('' = the home page, null = no page of its own)
     * @param array<string, int|string> $target what to fix, for Claude
     */
    private function add(string $kind, string $where, string $message, string $edit, ?string $url, array $target, ?string $element = null): void
    {
        $this->findings[] = ['kind' => $kind, 'where' => $where, 'message' => $message, 'edit' => $this->app->url($edit),
            'url' => $url === null ? '' : $this->app->request->origin() . $this->app->url($url), 'target' => $target] + ($element !== null ? ['element' => $element] : []);
    }
}
