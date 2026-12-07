<?php

declare(strict_types=1);

namespace Talea\Core;

use Talea\Builder\Build;
use Talea\Builder\Collections;
use Talea\Builder\Components;
use Talea\Builder\Elements\Component;
use Talea\Builder\FormRecords;

/**
 * The migration parity report (2.7): before a moved site goes live, every address of the old site must still work on
 * the new one and nothing important may get lost on the way.
 *
 * How it works:
 *  - The old site's pages are found the same way as for the website import (Core\WebImport: sitemaps, else its links).
 *  - Each old address is looked up on this site without a request: a page, a news item or a collection item at the
 *    same path, or a redirect (one hop is fine, two are a warning). A page that exists but is not published yet is
 *    reported, because it will end in 404 for visitors.
 *  - The old page is downloaded once (Core\ImageDownloader: public addresses only, limits) and compared with the new
 *    one: a search engine description, a form, the number of images in the content.
 *  - At the end come the checks of the whole site from the site audit (Before handing over) and whether the Redirects
 *    extension is on – without it no redirect works.
 * The work runs in batches of SECONDS like the import; the state is a file in storage/import. Nothing is changed.
 */
final class MigrationReport
{
    private const float SECONDS = 15.0;

    /** Problems by code => severity (error = visitors or search engines lose something, warning = check it). */
    public const array PROBLEMS = [
        'missing' => 'error', 'form_missing' => 'error', 'hidden' => 'warning', 'chain' => 'warning',
        'no_description' => 'warning', 'fewer_images' => 'warning', 'not_read' => 'info', 'redirect_out' => 'info',
        'starter' => 'error', 'title_changed' => 'info',
    ];

    private float $end = 0.0;

    public function __construct(private readonly App $app, private readonly ImageDownloader $downloader)
    {
    }

    /** @return array<string, mixed> */
    public static function newState(string $url): array
    {
        $discovery = WebImport::newState($url);

        return ['id' => $discovery['id'], 'web' => $discovery['web'], 'phase' => 'finding', 'finding' => $discovery,
            'urls' => [], 'position' => 0, 'rows' => [], 'created' => date('Y-m-d H:i:s')];
    }

    /** @return array<string, mixed>|null */
    public static function load(string $id): ?array
    {
        if (!preg_match('/^[a-f0-9]{16}$/', $id) || !is_file(self::file($id))) {
            return null;
        }
        $state = json_decode((string) file_get_contents(self::file($id)), true);

        return is_array($state) ? $state : null;
    }

    /** @param array<string, mixed> $state */
    public static function save(array $state): void
    {
        // an old sitemap may hold an address that is not valid UTF-8 (a cut escape of an emoji): it is substituted, otherwise
        // json_encode() returns false and the report is saved as an empty file the next batch cannot find
        file_put_contents(self::file((string) $state['id']), (string) json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
    }

    public static function delete(string $id): void
    {
        if (preg_match('/^[a-f0-9]{16}$/', $id)) {
            @unlink(self::file($id));
        }
    }

    /** @return list<array<string, mixed>> saved reports, newest first */
    public static function listAll(): array
    {
        $all = array_values(array_filter(array_map(fn (string $f): ?array => self::load(substr(basename($f, '.json'), 7)), glob(WpFile::folder() . '/parity-*.json') ?: [])));
        usort($all, fn (array $a, array $b): int => strcmp((string) $b['created'], (string) $a['created']));

        return $all;
    }

    private static function file(string $id): string
    {
        return WpFile::folder() . '/parity-' . $id . '.json';
    }

    /* ---------- one batch ---------- */

    /** @param array<string, mixed> $state */
    public function step(array &$state): void
    {
        $this->end = microtime(true) + self::SECONDS;
        if ($state['phase'] === 'finding') {
            $discovery = $state['finding'];
            (new WebImport($this->app->db(), $this->app->settings(), 0, $this->downloader))->step($discovery);
            $state['finding'] = $discovery;
            if ($discovery['phase'] !== 'finding') {
                $state['urls'] = array_keys($discovery['urls']);
                $state['finding'] = ['urls' => count($state['urls'])];
                $state['phase'] = 'check';
            }
        }
        while ($state['phase'] === 'check' && $state['position'] < count($state['urls']) && microtime(true) < $this->end) {
            $url = $state['urls'][$state['position']];
            $state['rows'][] = $this->check($url);
            $state['position']++;
        }
        if ($state['phase'] === 'check' && $state['position'] >= count($state['urls'])) {
            $state['phase'] = 'done';
            $state['completed'] = date('Y-m-d H:i:s');
            $state['summary'] = $this->result($state)['summary']; // kept for Core\MoveStatus, which must not go to the network
        }
    }

    /**
     * One old address: where it leads on this site and what got lost.
     *
     * @return array{old: string, new: string, status: string, problems: list<string>, old_title: string, new_title: string, old_form: bool, read: bool}
     */
    private function check(string $url): array
    {
        $path = WebImport::path($url);
        $target = $this->resolve($path);
        $problems = [];
        $status = $target['status'];
        if (in_array($status, ['missing', 'hidden', 'chain', 'redirect_out'], true)) {
            $problems[] = $status;
        }
        if ($target['type'] === 'page' && isset($this->starters()[$target['page_id'] ?? 0])) {
            $problems[] = 'starter'; // the old address lands on a starter page nobody has touched
        }
        $old = null;
        $html = $this->fetch($url);
        if ($html !== null) {
            $old = self::analyse($html, $url);
        } else {
            $problems[] = 'not_read';
        }
        if ($old !== null) {
            array_push($problems, ...self::compare($old, $target));
        }

        return ['old' => '/' . $path, 'new' => $target['url'], 'status' => $status, 'problems' => $problems,
            'old_title' => $old['title'] ?? '', 'new_title' => $target['title'], 'old_form' => (bool) ($old['form'] ?? false), 'read' => $old !== null];
    }

    /**
     * What got lost between an old page and where its address leads now. A news list (the list itself, a category or a tag page) has no
     * images and no form of its own to compare: the old list showed its entries' pictures, this one is drawn from the news.
     *
     * @param array{title: string, description: string, form: bool, images: int} $old
     * @param array<string, mixed> $target a resolve() answer
     * @return list<string> problem codes
     */
    public static function compare(array $old, array $target): array
    {
        if ($target['type'] === '') {
            return [];
        }
        $problems = [];
        $list = $target['type'] === 'news_list';
        if ($old['description'] !== '' && $target['description'] === '') {
            $problems[] = 'no_description';
        }
        if ($old['form'] && !$target['form'] && !$list && $target['type'] !== 'news') {
            $problems[] = 'form_missing';
        }
        if (!$list && $old['images'] >= 3 && $target['images'] * 2 < $old['images']) {
            $problems[] = 'fewer_images';
        }
        if (self::titleChanged($old['title'], $target['title'])) {
            $problems[] = 'title_changed';
        }

        return $problems;
    }

    /** @var array<int, array<string, mixed>>|null the untouched starter pages (one query per batch) */
    private ?array $starterPages = null;

    /** @return array<int, array<string, mixed>> */
    private function starters(): array
    {
        return $this->starterPages ??= StarterPages::untouched($this->app->db(), $this->app->settings());
    }

    /**
     * Did the page's title change in the move? The old <title> is often "Page | Site": it counts as unchanged when the page
     * name before the separator, or the whole title, is the new one (the check is not case sensitive).
     */
    public static function titleChanged(string $oldTitle, string $newTitle): bool
    {
        $fold = fn (string $t): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $t)));
        $new = $fold($newTitle);
        if ($new === '' || trim($oldTitle) === '') {
            return false;
        }

        return $fold($oldTitle) !== $new && $fold((string) preg_split('/\s+[|–—-]\s+/u', $oldTitle)[0]) !== $new;
    }

    /**
     * Where a path leads on this site: ok (published content), redirect (one hop to published content), chain (more hops),
     * redirect_out (to another site), hidden (content that is not published) or missing.
     *
     * @return array{status: string, url: string, type: string, title: string, description: string, form: bool, images: int, visible?: bool, page_id?: int} page_id only for a page
     */
    public function resolve(string $path, int $hops = 0): array
    {
        $none = ['status' => 'missing', 'url' => '', 'type' => '', 'title' => '', 'description' => '', 'form' => false, 'images' => 0, 'page_id' => 0];
        $path = trim(rawurldecode($path), '/');
        $db = $this->app->db();
        $content = $this->content($path);
        if ($content !== null) {
            return $content + ['url' => '/' . $path, 'status' => $content['visible'] ? ($hops === 0 ? 'ok' : ($hops === 1 ? 'redirect' : 'chain')) : 'hidden'];
        }
        $to = $db->value('SELECT to_path FROM {redirects} WHERE from_path = ?', [$path]);
        if ($to === null || $hops >= 3) {
            return $none;
        }
        $to = (string) $to;
        if (preg_match('#^https?://#i', $to)) {
            $origin = $this->app->request->origin();
            if (!str_starts_with($to, $origin . '/') && $to !== $origin) {
                return ['status' => 'redirect_out', 'url' => $to] + $none;
            }
            $to = substr($to, strlen($origin));
        }
        $next = $this->resolve((string) parse_url(WpImport::encodeNonAscii($to), PHP_URL_PATH), $hops + 1);

        return $next['status'] === 'missing' ? ['url' => $to] + $next : $next;
    }

    /**
     * Published or hidden content at a path, without redirects.
     *
     * @return array{type: string, title: string, description: string, form: bool, images: int, visible: bool}|null
     */
    private function content(string $path): ?array
    {
        $db = $this->app->db();
        $settings = $this->app->settings();
        $segments = $path === '' ? [] : explode('/', $path);
        if ($segments !== [] && in_array($segments[0], Language::additional($settings), true)) {
            array_shift($segments);
        }
        [$internal] = Routes::internalPath('/' . implode('/', $segments), $db);
        $s = $internal === '/' ? [] : explode('/', ltrim((string) $internal, '/'));
        if ($s === []) {
            $home = (int) $settings->get('home_page');
            $page = $home > 0 ? $db->one('SELECT page_id, title, seo_title, description, visible, build, build_draft, text FROM {pages} WHERE page_id = ? AND deleted_at IS NULL', [$home]) : null;

            return $page !== null ? self::page($page, $db) : ['type' => 'home', 'title' => (string) $settings->get('site_name'), 'description' => (string) $settings->get('site_description'), 'form' => false, 'images' => 0, 'visible' => true];
        }
        if ($s[0] === 'news' && count($s) === 2) {
            $n = $db->one('SELECT title, seo_title, seo_description, intro, text, image, visible FROM {news} WHERE slug = ? AND deleted_at IS NULL', [$s[1]]);

            // the lead image is a picture of the item, though it stands beside the text, not in it
            return $n === null ? null : ['type' => 'news', 'title' => (string) ($n['seo_title'] ?: $n['title']),
                'description' => trim((string) ($n['seo_description'] ?: strip_tags((string) $n['intro']))), 'form' => false,
                'images' => substr_count(strtolower((string) $n['text']), '<img') + (trim((string) $n['image']) !== '' && !str_contains((string) $n['text'], (string) $n['image']) ? 1 : 0), 'visible' => (bool) $n['visible']];
        }
        if ($s[0] === 'news' && Extensions::isEnabled($settings, 'news')) {
            // the news list, a category page and a tag page are drawn from the news: they exist as long as the category or tag does
            $list = ['type' => 'news_list', 'title' => t('News'), 'description' => '', 'form' => false, 'images' => 0, 'visible' => true];
            $named = fn (string $table, string $slug): ?string => ($name = $db->value('SELECT name FROM {' . $table . '} WHERE slug = ?', [$slug])) === null ? null : (string) $name;
            if (count($s) === 1) {
                return $list;
            }
            if (count($s) === 3 && in_array($s[1], ['category', 'tag'], true) && ($name = $named($s[1] === 'tag' ? 'tags' : 'categories', $s[2])) !== null) {
                return ['title' => $name] + $list;
            }
        }
        $page = $db->one('SELECT page_id, title, seo_title, description, visible, build, build_draft, text FROM {pages} WHERE slug = ? AND deleted_at IS NULL', [implode('/', $s)]);
        if ($page !== null) {
            return self::page($page, $db);
        }
        if (count($s) === 2) {
            $item = $db->one('SELECT p.name, p.seo_title, p.description, p.visible, p.data, p.language, k.collection_id, k.build FROM {collection_items} p JOIN {collections} k ON k.collection_id = p.collection_id WHERE k.slug = ? AND k.detail = TRUE AND p.slug = ? AND p.deleted_at IS NULL', [$s[0], $s[1]]);
            if ($item !== null) {
                // the item page is drawn by the collection's published template (the item's language, else the default one): its forms and images count
                $template = Build::fromJson(Collections::inLanguage($db, $item, (string) $item['language'])['build']) ?? Build::fromJson($item['build']);
                [$forms, $images] = self::countElements($template['children'] ?? [], self::componentBuilds($db));

                return ['type' => 'item', 'title' => (string) ($item['seo_title'] ?: $item['name']), 'description' => trim((string) $item['description']), 'form' => $forms > 0,
                    'images' => $images + preg_match_all('#\.(jpe?g|png|webp|gif|avif)"#i', (string) $item['data']), 'visible' => (bool) $item['visible']];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $p a row of tl_pages
     * @return array{type: string, title: string, description: string, form: bool, images: int, visible: bool, page_id: int}
     */
    private static function page(array $p, Db $db): array
    {
        // a hidden imported page is still being worked on: count its draft
        $json = $p['visible'] ? ($p['build'] ?? null) : ($p['build_draft'] ?? $p['build'] ?? null);
        [$forms, $images] = [0, substr_count(strtolower((string) $p['text']), '<img')];
        if ($json !== null) {
            $build = Build::fromJson((string) $json);
            [$forms, $images] = self::countElements($build['children'] ?? [], self::componentBuilds($db));
        }

        return ['type' => 'page', 'title' => (string) ($p['seo_title'] ?: $p['title']), 'description' => trim((string) $p['description']),
            'form' => $forms > 0, 'images' => $images, 'visible' => (bool) $p['visible'], 'page_id' => (int) $p['page_id']];
    }

    /**
     * Forms and images in a build: the Form element, and the Image element plus the photos of galleries and carousels.
     * With $component (the build of a component by its id, componentBuilds()), a Component element counts what the site
     * renders in its place – a contact form shared as a component is still a form. Like the renderer, a component inside
     * itself or nested deeper than Components::MAX_NESTING counts nothing.
     *
     * @param list<array<string, mixed>> $children
     * @param (\Closure(int): ?array<string, mixed>)|null $component
     * @param list<int> $nesting the components the build lies in
     * @return array{0: int, 1: int}
     */
    public static function countElements(array $children, ?\Closure $component = null, array $nesting = []): array
    {
        $forms = 0;
        $images = 0;
        foreach ($children as $el) {
            $type = (string) ($el['type'] ?? '');
            if ($type === 'form') {
                $forms++;
            } elseif ($type === 'image') {
                $images++;
            } elseif ($type === 'gallery') {
                $images += count((array) ($el['content']['photos'] ?? []));
            } elseif ($type === 'text') {
                $images += substr_count(strtolower((string) ($el['content']['html'] ?? '')), '<img');
            } elseif ($type === Component::TYPE && $component !== null) {
                $id = (int) ($el['content']['component'] ?? 0);
                if ($id > 0 && !in_array($id, $nesting, true) && count($nesting) < Components::MAX_NESTING) {
                    [$f, $i] = self::countElements($component($id)['children'] ?? [], $component, [...$nesting, $id]);
                    $forms += $f;
                    $images += $i;
                }
            }
            [$f, $i] = self::countElements(is_array($el['children'] ?? null) ? $el['children'] : [], $component, $nesting);
            $forms += $f;
            $images += $i;
        }

        return [$forms, $images];
    }

    /** @return \Closure(int): ?array<string, mixed> the build a Component element shows: the component's published one (its draft until it has none) */
    private static function componentBuilds(Db $db): \Closure
    {
        return static function (int $id) use ($db): ?array {
            $component = Components::byId($db, $id);

            return $component === null ? null : Build::fromJson($component['build'] ?? $component['build_draft']);
        };
    }

    /**
     * Is this a form people fill in (a contact form, a booking, a sign-up), not a search box and not the wrapper of a list? Some systems
     * wrap a whole news list in a form (Joomla's adminForm, a WebForms page) that holds the entries and only list controls – a page
     * size, a filter, a sort order – and nothing a person writes into.
     */
    public static function isContactForm(\Dom\Element $form): bool
    {
        if (\Talea\Builder\HtmlWidgets::isSearchForm($form) || $form->querySelectorAll('input:not([type="hidden"]):not([type="submit"]):not([type="search"]), textarea, select')->length === 0) {
            return false;
        }
        if ($form->querySelector('textarea, input[type="email"], input[type="tel"], input[type="file"], input[type="password"], input[name*="mail"]') !== null) {
            return true;
        }

        return $form->querySelectorAll('article')->length < 2 && $form->querySelectorAll('h2 a, h3 a, h4 a')->length < 3;
    }

    /**
     * What the old page had: its full title, the search engine description, a form (not just a search box) and the
     * number of images in the main content.
     *
     * @return array{title: string, description: string, form: bool, images: int}
     */
    public static function analyse(string $html, string $url): array
    {
        $doc = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $title = trim((string) preg_replace('/\s+/u', ' ', (string) $doc->querySelector('title')?->textContent));
        $description = trim((string) $doc->querySelector('meta[name="description"]')?->getAttribute('content'));
        $form = false;
        foreach ($doc->querySelectorAll('form') as $f) {
            if (self::isContactForm($f)) {
                $form = true;
                break;
            }
        }
        $main = WebImport::extract($html, $url);

        return ['title' => mb_substr($title, 0, 200), 'description' => mb_substr($description, 0, 320), 'form' => $form,
            'images' => substr_count(strtolower($main['content']), '<img')];
    }

    /* ---------- the result ---------- */

    /**
     * A form on every page of the old site sits in its header, footer or sidebar: it is one thing to rebuild for the whole site, not
     * one missing form per page. With at least three pages read and a form on each, the per-page problem goes.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{rows: list<array<string, mixed>>, siteForm: bool}
     */
    public static function siteWideForm(array $rows): array
    {
        $read = array_filter($rows, fn (array $r): bool => !empty($r['read']));
        if (count($read) < 3 || count(array_filter($read, fn (array $r): bool => empty($r['old_form']))) > 0) {
            return ['rows' => $rows, 'siteForm' => false];
        }
        foreach ($rows as &$r) {
            $r['problems'] = array_values(array_diff($r['problems'], ['form_missing']));
        }

        return ['rows' => $rows, 'siteForm' => true];
    }

    /**
     * The counts of a report; unreachable = not one old page could be read, only the addresses were checked.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, int|bool>
     */
    public static function summary(array $rows, int $urls): array
    {
        $summary = ['urls' => $urls, 'checked' => count($rows), 'ok' => 0, 'redirected' => 0, 'hidden' => 0, 'missing' => 0, 'failed' => 0, 'warnings' => 0,
            'unreachable' => $rows !== [] && array_filter($rows, fn (array $r): bool => !empty($r['read'])) === []];
        foreach ($rows as $r) {
            match ($r['status']) {
                'ok' => $summary['ok']++,
                'redirect', 'chain', 'redirect_out' => $summary['redirected']++,
                'hidden' => $summary['hidden']++,
                default => $summary['missing']++,
            };
            foreach ($r['problems'] as $p) {
                match (self::PROBLEMS[$p] ?? 'info') {
                    'error' => $summary['failed']++,
                    'warning' => $summary['warnings']++,
                    default => null,
                };
            }
        }

        return $summary;
    }

    /**
     * Counts, the rows with a problem first, and the checks of the whole site.
     *
     * @param array<string, mixed> $state
     * @return array{summary: array<string, int|bool>, rows: list<array<string, mixed>>, web: list<array{message: string, fix: string}>}
     */
    public function result(array $state): array
    {
        ['rows' => $state['rows'], 'siteForm' => $siteForm] = self::siteWideForm($state['rows']);
        $summary = self::summary($state['rows'], count($state['urls']));
        $rank = fn (array $r): int => min(array_map(fn (string $p): int => ['error' => 0, 'warning' => 1, 'info' => 2][self::PROBLEMS[$p] ?? 'info'], $r['problems'] ?: ['ok'])) + ($r['problems'] === [] ? 3 : 0);
        $rows = $state['rows'];
        usort($rows, fn (array $a, array $b): int => $rank($a) <=> $rank($b));

        $site = [];
        if ($summary['unreachable']) {
            $site[] = ['message' => t('The old site could not be reached from this server – none of its pages could be read, only the addresses were checked. Check the address, or whether the old site blocks this server.'), 'fix' => 'admin.php?module=transfer'];
        }
        if ($siteForm) {
            $site[] = ['message' => t('The old site had a form on every page – probably in its header, footer or sidebar. Add it once (a site part or the contact page) instead of to every page.'), 'fix' => 'admin.php?module=forms'];
            if (FormRecords::all($this->app->db()) === []) {
                $summary['failed']++; // the site has no form at all
            }
        }
        if (!Extensions::isEnabled($this->app->settings(), 'redirects')) {
            $site[] = ['message' => t('The Redirects feature is off: no redirect from an old address works.'), 'fix' => 'admin.php?module=extensions'];
        }
        if ($state['phase'] === 'done') {
            foreach ((new Audit($this->app))->handoverFindings() as $f) {
                $site[] = ['message' => (string) $f['message'], 'fix' => (string) $f['edit']];
            }
        }

        return ['summary' => $summary, 'rows' => $rows, 'web' => $site];
    }

    /** A problem code in words, for the admin and for Claude. */
    public static function describe(string $code): string
    {
        return match ($code) {
            'missing' => t('Nothing at this address and no redirect – it will end in 404.'),
            'hidden' => t('The page is here but not published yet.'),
            'chain' => t('Redirected more than once – point the redirect straight at the final page.'),
            'redirect_out' => t('Redirected to another site.'),
            'no_description' => t('The old page had a search engine description, the new one has none.'),
            'form_missing' => t('The old page had a form, the new one has none.'),
            'fewer_images' => t('The new page has less than half of the old page’s images.'),
            'not_read' => t('The old page could not be read, so only the address was checked.'),
            'starter' => t('The old address lands on a starter page of the installation – import or rebuild the old page, or redirect the address.'),
            'title_changed' => t('The page title changed (search results will show the new one).'),
            default => $code,
        };
    }

    private function fetch(string $url): ?string
    {
        try {
            $data = $this->downloader->download($url, false);
        } catch (\RuntimeException) {
            return null;
        }

        return $data !== '' && strlen($data) < 5_000_000 ? $data : null;
    }
}
