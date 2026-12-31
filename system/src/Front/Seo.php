<?php

declare(strict_types=1);

namespace Talea\Front;

use Talea\Core\App;

/**
 * SEO, GEO, analytics and consent: robots.txt, sitemap.xml, llms.txt, Markdown version of a news item,
 * tags for <head> (verification, structured data, tracking codes) and the cookie bar before </body>.
 * Everything is driven by Settings; layouts only print the variables $hlava and $pata.
 */
final class Seo
{
    /**
     * Robots of AI companies whose pages go into training – asked to stay away by "answers only" and by "disallow" of the
     * setting ai_crawlers. Checked against the companies' own pages in December 2026. One name for training and answers
     * together (Google-Extended = the Gemini app, meta-externalagent, Amazonbot) or without a clear statement (CCBot = an open
     * archive anybody may train on, Bytespider, cohere-ai, anthropic-ai) belongs here: the promise is "no training".
     * __usage_ai-training is no robot but a proposed shared "no training" signal (an IETF draft): Google and Microsoft plan to
     * read it in 2027 – plans, so no text for people promises it. Ordinary search (Googlebot, Bingbot, Applebot) must never be
     * in either list.
     */
    public const array AI_TRAINING_BOTS = ['GPTBot', 'ClaudeBot', 'anthropic-ai', 'Google-Extended', 'Applebot-Extended', 'CCBot', 'Bytespider', 'Amazonbot', 'meta-externalagent', 'cohere-ai',
        'MistralAI-Training', '__usage_ai-training'];

    /** Robots that index pages for AI answers with a link, or open a page because a person asked – only "disallow" asks them to stay away. */
    public const array AI_SEARCH_BOTS = ['OAI-SearchBot', 'ChatGPT-User', 'Claude-SearchBot', 'Claude-User', 'PerplexityBot', 'Perplexity-User', 'meta-webindexer', 'meta-externalfetcher',
        'Amzn-SearchBot', 'Amzn-User', 'MistralAI-Index', 'MistralAI-User', 'DuckAssistBot'];

    private readonly string $siteSettings;

    /** Site root without the language version prefix. */
    private readonly string $root;

    public function __construct(private readonly App $app)
    {
        $this->siteSettings = $app->request->origin() . $app->url('');
        $this->root = $app->request->origin() . $app->request->basePath() . '/';
    }

    /** System path with the custom news address applied – Core\Routes. */
    private function path(string $path): string
    {
        return \Talea\Core\Routes::publicPath($path, $this->app->db());
    }

    /**
     * security.txt (RFC 9116, 2.1): whom to tell about a security problem of this site. Expires half a year ahead – the
     * file is generated, so it never goes stale.
     *
     * @param list<string> $languages
     */
    public static function securityTxt(string $contact, string $siteUrl, array $languages, int $now): string
    {
        $isEmail = str_contains($contact, '@') && !str_starts_with($contact, 'https://');
        $contactValue = $isEmail ? (($encoded = \Talea\Core\Mail::mailtoAddress($contact)) !== '' ? 'mailto:' . $encoded : '') : $contact;

        return ($contactValue !== '' ? 'Contact: ' . $contactValue . "\n" : '')
            . 'Expires: ' . gmdate('Y-m-d\T00:00:00\Z', $now + 183 * 86400) . "\n"
            . ($languages !== [] ? 'Preferred-Languages: ' . implode(', ', $languages) . "\n" : '')
            . 'Canonical: ' . rtrim($siteUrl, '/') . "/.well-known/security.txt\n";
    }

    /** Is this the install's preview subdomain of a site (TALEA_PREVIEW_DOMAIN)? Never indexed, whatever the site's own setting says. */
    private function isPreview(): bool
    {
        return ($this->app->site['kind'] ?? '') === 'preview';
    }

    /**
     * The AI robots that get "Disallow: /" for a value of ai_crawlers. The others get no group of their own: a robot with its
     * own group stops reading the rules of "User-agent: *" (the administration, search results, previews).
     *
     * @return list<string>
     */
    public static function blockedAiBots(string $setting): array
    {
        return match ($setting) {
            'block' => [...self::AI_TRAINING_BOTS, ...self::AI_SEARCH_BOTS],
            'search_only' => self::AI_TRAINING_BOTS,
            default => [],
        };
    }

    public function robotsTxt(): string
    {
        $s = $this->app->settings();
        if (\Talea\Core\Demo::active()) {
            return "# The public demo of Talea is not indexed.\nUser-agent: *\nDisallow: /\n";
        }
        if ($this->isPreview()) {
            return "# A preview address is never indexed.\nUser-agent: *\nDisallow: /\n";
        }
        if (!$s->bool('indexing')) {
            return "# Indexing of the site is turned off in Settings.\nUser-agent: *\nDisallow: /\n";
        }
        $rows = ['User-agent: *', 'Disallow: /admin.php', 'Disallow: /admin/', 'Disallow: /admin$', 'Disallow: /search', 'Disallow: /*?preview=', ''];
        $blocked = self::blockedAiBots($s->get('ai_crawlers'));
        if ($blocked !== []) {
            array_push($rows, ...array_map(fn (string $bot): string => 'User-agent: ' . $bot, $blocked), ...['Disallow: /', '']);
        }
        if (trim($s->get('robots_extra')) !== '') {
            array_push($rows, trim($s->get('robots_extra')), '');
        }
        $rows[] = 'Sitemap: ' . $this->siteSettings . 'sitemap.xml';

        return implode("\n", $rows) . "\n";
    }

    /** Absolute URL of a page-like path in the form of the url_slash setting; $after goes behind it (a news item's ".md"). */
    private function page(string $path, string $after = ''): string
    {
        $suffix = \Talea\Core\Routes::pageLike('/' . $path) && $after === '' ? \Talea\Core\Routes::suffix($this->app->settings()->get('url_slash')) : '';

        return $this->siteSettings . $path . $suffix . $after;
    }

    /**
     * The address of a site path under the site root, as the sitemap and the links give it: the custom news address, the
     * language prefix and the url_slash ending ('services.html', 'de/kontakt', 'de/' for a language's home page).
     */
    public function address(string $path, string $language = ''): string
    {
        $public = \Talea\Core\Routes::publicPath($path, $this->app->db());

        return ($language !== '' ? $language . '/' : '') . $public . (\Talea\Core\Routes::pageLike('/' . $public) ? \Talea\Core\Routes::suffix($this->app->settings()->get('url_slash')) : '');
    }

    /**
     * The pages the sitemap lists, by address(): the home page, its published language versions, and every visible,
     * indexable page without a password and not for members only, of a published language, whose canonical address is
     * its own. Search engines → Performance counts the same pages.
     *
     * @param list<string>|null $languages preloaded published language columns (['', ...Language::published()]); null = load here
     * @return array<string, array{changed: ?string, priority: string}>
     */
    public function sitemapPages(?array $languages = null): array
    {
        $db = $this->app->db();
        // only enabled and published language versions; content of a disabled or unfinished language is not in the sitemap
        $languages ??= ['', ...\Talea\Core\Language::published($this->app->settings(), $db)];
        $home = $this->app->settings()->int('home_page');
        // the home pages carry the change date of their page too: without it a changed home page would go unnoticed (Core\IndexNow)
        $homeChanged = [];
        if ($home > 0) {
            foreach ($db->all('SELECT page_id, language, updated_at FROM {pages} WHERE (page_id = ? OR translation_of = ?) AND deleted_at IS NULL ORDER BY page_id', [$home, $home]) as $row) {
                $col = (int) $row['page_id'] === $home ? '' : (string) $row['language'];
                if ($col === '' && (int) $row['page_id'] !== $home) {
                    continue;
                }
                if (!array_key_exists($col, $homeChanged)) {
                    $homeChanged[$col] = $row['updated_at'];
                }
            }
        }
        $pages = ['' => ['changed' => ($homeChanged[''] ?? null) ?: null, 'priority' => '1.0']];
        foreach (array_slice($languages, 1) as $language) {
            $pages[$this->address('', $language)] = ['changed' => ($homeChanged[$language] ?? null) ?: null, 'priority' => '0.9'];
        }
        foreach ($db->all('SELECT slug, updated_at, language, canonical_url FROM {pages} WHERE visible = TRUE AND noindex = FALSE AND password_hash IS NULL AND deleted_at IS NULL AND ' . \Talea\Core\Members::notGated('page', 'page_id') . ' AND page_id <> ? AND (translation_of IS NULL OR translation_of <> ?) AND language IN (' . implode(',', array_fill(0, count($languages), '?')) . ')', [$home, $home, ...$languages]) as $r) {
            $address = $this->address($r['slug'], $r['language']);
            // a row whose canonical address is another one is not listed (like noindex rows)
            if ((string) $r['canonical_url'] === '' || \Talea\Core\Robots::sameAddress($r['canonical_url'], $this->root . $address)) {
                $pages[$address] = ['changed' => $r['updated_at'], 'priority' => '0.8'];
            }
        }

        return $pages;
    }

    /**
     * Every address the sitemap lists, in its order: absolute address, change date (null = none) and priority. One list for the
     * sitemap (sitemapXml()) and for Core\IndexNow, which compares it with what it reported last.
     *
     * @return list<array{0: string, 1: ?string, 2: string}>
     */
    public function sitemapEntries(): array
    {
        $db = $this->app->db();
        // there is one sitemap for all language versions: the URL gets a prefix by the language of the record
        // a row whose canonical address is another one is not listed (like noindex rows)
        $entries = [];
        $add = function (string $path, ?string $change, string $priority, string $language = '', string $canonical = '') use (&$entries): void {
            $loc = $this->root . $this->address($path, $language);
            if ($canonical === '' || \Talea\Core\Robots::sameAddress($canonical, $loc)) {
                $entries[] = [$loc, $change, $priority];
            }
        };

        $languages = ['', ...\Talea\Core\Language::published($this->app->settings(), $db)];
        $inLanguages = ' AND language IN (' . implode(',', array_fill(0, count($languages), '?')) . ')';
        foreach ($this->sitemapPages($languages) as $address => $page) {
            $entries[] = [$this->root . $address, $page['changed'], $page['priority']];
        }
        foreach ($db->all('SELECT k.slug AS collection, p.slug, p.language, COALESCE(p.updated_at, p.created_at) AS changed, p.canonical_url FROM {collection_items} p JOIN {collections} k ON k.collection_id = p.collection_id WHERE k.detail = TRUE AND p.visible = TRUE AND p.noindex = FALSE AND p.deleted_at IS NULL AND ' . \Talea\Core\Members::notGated('item', 'p.item_id') . ' AND p.language IN (' . implode(',', array_fill(0, count($languages), '?')) . ') ORDER BY p.item_id LIMIT 5000', $languages) as $r) {
            $add($r['collection'] . '/' . $r['slug'], $r['changed'], '0.5', $r['language'], $r['canonical_url']);
        }
        if (!\Talea\Core\Extensions::isEnabled($this->app->settings(), 'news')) {
            return $entries;
        }
        // news listing, categories and tags only where there is some published news item
        $published = 'visible = TRUE AND published_at <= NOW() AND deleted_at IS NULL AND ' . \Talea\Core\Members::notGated('news', 'news_id'); // gated news is never in the sitemap
        foreach ($db->all("SELECT language, MAX(COALESCE(edited_at, published_at)) AS changed FROM {news} WHERE {$published}{$inLanguages} GROUP BY language", $languages) as $r) {
            $add('news', $r['changed'], '0.6', $r['language']);
        }
        foreach ($db->all("SELECT k.slug, k.language FROM {categories} k WHERE EXISTS (SELECT 1 FROM {news} n WHERE n.category_id = k.category_id AND n.{$published}) AND k.language IN (" . implode(',', array_fill(0, count($languages), '?')) . ')', $languages) as $r) {
            $add('news/category/' . $r['slug'], null, '0.4', $r['language']);
        }
        foreach ($db->all("SELECT slug, language, COALESCE(edited_at, published_at) AS changed, canonical_url FROM {news} WHERE {$published} AND noindex = FALSE{$inLanguages} ORDER BY published_at DESC LIMIT 45000", $languages) as $r) {
            $add('news/' . $r['slug'], $r['changed'], '0.5', $r['language'], $r['canonical_url']);
        }

        return $entries;
    }

    public function sitemapXml(): string
    {
        $xml = array_map(fn (array $e): string => '<url><loc>' . e($e[0]) . '</loc>'
            . ($e[1] !== null ? '<lastmod>' . date('c', strtotime($e[1])) . '</lastmod>' : '') . '<priority>' . $e[2] . '</priority></url>', $this->sitemapEntries());

        return '<?xml version="1.0" encoding="utf-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n" . implode("\n", $xml) . "\n</urlset>\n";
    }

    /**
     * JSON Feed 1.1 (https://jsonfeed.org) - a modern counterpart of RSS with full text.
     *
     * @param list<array<string, mixed>> $news
     * @return array<string, mixed>
     */
    public function jsonFeed(array $news): array
    {
        $s = $this->app->settings();

        return [
            'version' => 'https://jsonfeed.org/version/1.1', 'title' => $s->get('site_name'), 'description' => $s->get('site_description'),
            'home_page_url' => $this->siteSettings, 'feed_url' => $this->siteSettings . 'feed.json', 'language' => \Talea\Core\Language::tag(\Talea\Core\Language::code()),
            'items' => array_map(fn (array $c): array => array_filter([
                'id' => 'news-' . $c['public_id'], 'url' => $this->page($this->path('news/') . $c['slug']), 'title' => $c['title'],
                'summary' => \Talea\Core\Html::plain($c['intro']), 'content_html' => $c['intro'] . $c['text'],
                'image' => $c['image'] !== '' ? $this->absoluteUrl($c['image']) : null,
                'date_published' => date('c', strtotime($c['published_at'])), 'date_modified' => $c['edited_at'] ? date('c', strtotime($c['edited_at'])) : null,
                'authors' => $c['author_name'] !== null ? [['name' => $c['author_name']]] : null, 'tags' => [$c['category_name']],
            ]), $news),
        ];
    }

    /** llms.txt - a guide to the site for language models (https://llmstxt.org). */
    public function llmsTxt(): string
    {
        $s = $this->app->settings();
        $db = $this->app->db();
        $md = $s->bool('markdown_versions') ? '.md' : '';
        $rows = ['# ' . $s->get('site_name'), ''];
        if ($s->get('site_description') !== '') {
            array_push($rows, '> ' . str_replace("\n", ' ', $s->get('site_description')), '');
        }
        // business facts (2.10): what the company states about itself, kept in one place
        $facts = array_filter(\Talea\Core\Facts::forPage($this->app, \Talea\Core\Language::siteColumn()), fn (array $f): bool => !$f['builtIn'] && $f['display'] !== '');
        if ($facts !== []) {
            $rows[] = '## ' . t('Facts');
            foreach ($facts as $f) {
                $rows[] = '- ' . $f['label'] . ': ' . $f['display'];
            }
            $rows[] = '';
        }
        $rows[] = '## ' . t('Pages');
        $home = $s->int('home_page');
        foreach ($db->all('SELECT page_id, title, slug, description FROM {pages} WHERE visible = TRUE AND noindex = FALSE AND password_hash IS NULL AND deleted_at IS NULL AND ' . \Talea\Core\Members::notGated('page', 'page_id') . ' AND language = ? ORDER BY sort_order, title', [\Talea\Core\Language::siteColumn()]) as $r) {
            // the home page's Markdown version lives at its own slug (/home.md): the root has no name to add ".md" to
            $rows[] = '- [' . $r['title'] . '](' . ($md !== '' ? $this->page($r['slug'], $md) : $this->page((int) $r['page_id'] === $home ? '' : $r['slug'])) . ')' . ($r['description'] !== '' ? ': ' . $r['description'] : '');
        }
        // collections with their own item pages (guide, team, products…): item with the first longer text as its description
        foreach ($db->all('SELECT collection_id, name, slug, fields FROM {collections} WHERE detail = TRUE ORDER BY name') as $k) {
            $field = json_decode((string) $k['fields'], true) ?: [];
            $descriptiveFields = array_column(array_filter($field, fn (array $f): bool => in_array($f['type'] ?? '', ['lines', 'html', 'text'], true)), 'key');
            $items = $db->all('SELECT name, slug, data, description FROM {collection_items} WHERE collection_id = ? AND visible = TRUE AND noindex = FALSE AND ' . \Talea\Core\Members::notGated('item', 'item_id') . ' AND language = ? ORDER BY sort_order, name LIMIT 200', [$k['collection_id'], \Talea\Core\Language::siteColumn()]);
            if ($items === []) {
                continue;
            }
            array_push($rows, '', '## ' . $k['name']);
            foreach ($items as $p) {
                $data = json_decode((string) $p['data'], true) ?: [];
                $description = (string) $p['description']; // the item's own description (1.9) first
                foreach ($description === '' ? $descriptiveFields : [] as $key) {
                    if (is_string($data[$key] ?? null) && trim(strip_tags($data[$key])) !== '') {
                        $description = \Talea\Core\Html::plain($data[$key], 200);
                        break;
                    }
                }
                $rows[] = '- [' . $p['name'] . '](' . $this->page($k['slug'] . '/' . $p['slug'], $md) . ')' . ($description !== '' ? ': ' . $description : '');
            }
        }
        if (!\Talea\Core\Extensions::isEnabled($s, 'news')) {
            return \Talea\Core\Facts::fillText(implode("\n", $rows) . "\n", $this->app);
        }
        array_push($rows, '', '## ' . t('News'));
        foreach ($db->all('SELECT title, slug, intro FROM {news} WHERE visible = TRUE AND published_at <= NOW() AND noindex = FALSE AND deleted_at IS NULL AND ' . \Talea\Core\Members::notGated('news', 'news_id') . ' AND language = ? ORDER BY published_at DESC LIMIT 30', [\Talea\Core\Language::siteColumn()]) as $c) {
            $rows[] = '- [' . $c['title'] . '](' . $this->page($this->path('news/') . $c['slug'], $md) . '): ' . \Talea\Core\Html::plain($c['intro'], 200);
        }

        return \Talea\Core\Facts::fillText(implode("\n", $rows) . "\n", $this->app);
    }

    /** @param array<string, mixed> $newsItem */
    public function newsItemMarkdown(array $newsItem): string
    {
        $head = ['# ' . $newsItem['title'], ''];
        $head[] = '- ' . t('Author') . ': ' . ($newsItem['author_name'] ?? $this->app->settings()->get('site_name'));
        $head[] = '- ' . t('Published') . ': ' . date('Y-m-d', strtotime($newsItem['published_at'])) . ($newsItem['edited_at'] ? ', ' . t('updated') . ': ' . date('Y-m-d', strtotime($newsItem['edited_at'])) : '');
        $head[] = '- ' . t('Categories') . ': ' . $newsItem['category_name'];
        $head[] = '- ' . t('Source') . ': ' . $this->page($this->path('news/') . $newsItem['slug']);

        return implode("\n", $head) . "\n\n" . $this->markdown($newsItem['intro']) . "\n\n" . $this->markdown($newsItem['text']) . "\n";
    }

    /** @param array<string, mixed> $page */
    public function pageMarkdown(array $page, bool $home): string
    {
        $head = ['# ' . $page['title'], ''];
        if ($page['description'] !== '') {
            array_push($head, '> ' . str_replace("\n", ' ', (string) $page['description']), '');
        }
        $head[] = '- ' . t('Source') . ': ' . $this->page($home ? '' : (string) $page['slug']);

        return \Talea\Core\Facts::fillText(implode("\n", $head) . "\n\n" . $this->markdown((string) $page['text']) . "\n", $this->app);
    }

    /**
     * A collection item's fields as Markdown: longer texts and lists under their label as headings, images as pictures, the
     * rest as "label: value" under the title.
     *
     * @param array<string, mixed> $collection with decoded fields
     * @param array<string, mixed> $item
     */
    public function itemMarkdown(array $collection, array $item): string
    {
        $data = json_decode((string) $item['data'], true) ?: [];
        $head = ['# ' . $item['name'], ''];
        if ($item['description'] !== '') {
            array_push($head, '> ' . str_replace("\n", ' ', (string) $item['description']), '');
        }
        $head[] = '- ' . t('Source') . ': ' . $this->page($collection['slug'] . '/' . $item['slug']);
        $body = [];
        foreach ($collection['fields'] as $field) {
            $value = $data[$field['key']] ?? '';
            if (!is_scalar($value) || trim((string) $value) === '') {
                continue;
            }
            $value = trim((string) $value);
            $label = (string) $field['label'];
            $text = match ($field['type']) {
                'html' => $this->markdown($value),
                'lines' => $value,
                'parameters', 'variants' => implode("\n", array_map(fn (string $line): string => '- ' . trim($line), array_filter(preg_split('/\R/u', $value) ?: [], fn (string $line): bool => trim($line) !== ''))),
                default => null,
            };
            if ($text !== null) {
                $body[] = '## ' . $label . "\n\n" . $text;
            } elseif ($field['type'] === 'image') {
                $body[] = '![' . $label . '](' . $this->absoluteUrl($value) . ')';
            } elseif ($field['type'] === 'gallery') {
                $body[] = '## ' . $label . "\n\n" . implode("\n", array_map(fn (array $photo): string => '![' . str_replace(['[', ']'], '', $photo['alt']) . '](' . $this->absoluteUrl($photo['src']) . ')', \Talea\Builder\Collections::galleryPhotos($value)));
            } else {
                $head[] = '- ' . $label . ': ' . (match ($field['type']) {
                    'file' => $this->absoluteUrl($value),
                    'radio' => t($value), // a preset's options are English keys with site translations
                    default => str_replace("\n", ' ', $value),
                });
            }
        }

        return \Talea\Core\Facts::fillText(implode("\n", $head) . "\n\n" . implode("\n\n", $body) . "\n", $this->app);
    }

    /**
     * Tags before </head>.
     *
     * @param array<string, mixed> $meta     page meta data (type, description, image, noindex...)
     * @param array<string, mixed>|null $newsItem the full news item, if this is a news item page
     */
    public function head(string $title, array $meta, ?array $newsItem): string
    {
        $s = $this->app->settings();
        $h = [];
        $private = !empty($meta['private']); // a customer's-key page: nothing third-party or written by the operator (PageFrame::page)
        if (!$private && $s->get('cookies_mode') === 'external' && trim($s->get('cookies_external_code')) !== '') {
            $h[] = $s->get('cookies_external_code');
        }
        if (!$s->bool('indexing') || $this->isPreview()) {
            $h[] = '<meta name="robots" content="noindex, nofollow">';
        } // noindex of an individual page or news item is printed by the template from $meta['noindex'] (and it omits the canonical URL)
        if ($s->get('verification_google') !== '') {
            $h[] = '<meta name="google-site-verification" content="' . e($s->get('verification_google')) . '">';
        }
        if ($s->get('verification_bing') !== '') {
            $h[] = '<meta name="msvalidate.01" content="' . e($s->get('verification_bing')) . '">';
        }
        $generated = null;
        if (($meta['image'] ?? '') === '' && $s->get('share_image') !== '') {
            $h[] = '<meta property="og:image" content="' . e($this->absoluteUrl($s->get('share_image'))) . '">';
        } elseif (($meta['image'] ?? '') === '' && empty($meta['noindex']) && !$private && ($generated = ShareImage::url($this->app, $title)) !== null) {
            // nothing to share at all: a picture with the title in the site's colours, drawn by the site (2.12)
            $h[] = '<meta property="og:image" content="' . e($generated) . '">';
            $h[] = '<meta property="og:image:width" content="' . ShareImage::WIDTH . '">';
            $h[] = '<meta property="og:image:height" content="' . ShareImage::HEIGHT . '">';
        }
        // language versions: hreflang only to existing translations that search engines may index (PageFrame::languages), on
        // the home page to the home page of each version. The set is mutual: a page that is not in it itself (noindex, a
        // password, an unfinished language) prints none, and neither does a further page of a list (?page=2 has no counterpart)
        $defaults = \Talea\Core\Language::defaults($s);
        $hreflang = array_filter($meta['languages'] ?? [], fn (array $j): bool => $j['hreflang']);
        if (!empty($meta['noindex']) || ($meta['page_number'] ?? 1) > 1 || !in_array(true, array_column($hreflang, 'active'), true)) {
            $hreflang = [];
        }
        foreach ($hreflang as $code => $j) {
            $h[] = '<link rel="alternate" hreflang="' . e(\Talea\Core\Language::tag($code)) . '" href="' . e($this->app->request->origin() . $j['url']) . '">';
            if ($code === $defaults) {
                // a visitor in a language the site does not have gets the default version
                $h[] = '<link rel="alternate" hreflang="x-default" href="' . e($this->app->request->origin() . $j['url']) . '">';
            }
        }
        // image/language.js sends a first-time visitor to the version in the browser's language: also from and to pages search engines
        // do not get – there the script reads the versions here, not from the hreflang set
        $versions = array_filter($meta['languages'] ?? [], fn (array $j): bool => $j['translated'] || ($meta['main'] ?? false));
        if (count($versions) > 1 && array_diff_key($versions, $hreflang) !== []) {
            $urls = [];
            foreach ($versions as $code => $j) {
                $urls[\Talea\Core\Language::tag($code)] = $j['url'];
            }
            $h[] = '<meta name="tl-versions" content="' . e((string) json_encode($urls, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '">';
        }
        $h[] = '<meta property="og:locale" content="' . \Talea\Core\Language::AVAILABLE[\Talea\Core\Language::code()][1] . '">';
        if (($meta['description'] ?? '') !== '' || ($meta['share_description'] ?? '') !== '') {
            $h[] = '<meta property="og:description" content="' . e(($meta['share_description'] ?? '') !== '' ? $meta['share_description'] : $meta['description'] ?? '') . '">';
        }
        $h[] = '<meta name="twitter:card" content="' . ($s->get('seo_card') !== 'small' && (($meta['image'] ?? '') !== '' || $s->get('share_image') !== '' || $generated !== null) ? 'summary_large_image' : 'summary') . '">';
        // the Markdown version: a news item, or the path a page or collection item hands over in $meta['markdown']
        $markdown = $meta['markdown'] ?? ($newsItem !== null ? $this->path('news/') . $newsItem['slug'] : null);
        if ($markdown !== null && $s->bool('markdown_versions')) {
            $h[] = '<link rel="alternate" type="text/markdown" href="' . e($this->siteSettings . $markdown . '.md') . '">';
        }
        if ($s->bool('schema_org')) {
            $h[] = '<script type="application/ld+json">' . json_encode($this->structuredData($title, $meta, $newsItem), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . '</script>';
        }
        // the site's own fonts that render text above the fold (the body and the heading face) start downloading right away
        $designSystem = \Talea\Builder\DesignSystem::load($s);
        $h[] = \Talea\Builder\DesignSystem::fontPreloads($designSystem, $this->app->request->basePath());
        // design system (tokens and cascade layer order) and the style of the page build, if it is a page from the builder
        $h[] = '<style>' . \Talea\Builder\DesignSystem::css($designSystem, $this->app->request->basePath()) . ($meta['css'] ?? '') . '</style>';
        $h[] = SiteIdentity::head($s, $this->app->request->basePath());
        // A/B tests (Builder\Experiments): the chooser runs before the first paint; the beacon endpoint only where counting is allowed (like the speed beacon)
        $h[] = \Talea\Builder\Experiments::head($meta['experiments'] ?? ['x' => [], 'g' => []], !empty($meta['vitals']) ? $this->app->url('experiment') : '');
        // shared site elements (photo gallery, photo viewer, video, sharing…) for all templates
        $version = rawurlencode(TALEA_VERSION);
        $h[] = '<link rel="stylesheet" href="' . e($this->app->url('image/web.css')) . '?v=' . $version . '">';
        if (!empty($meta['seo_marks'])) { // "SEO on the page" in Website mode (Front\Kernel::showPage)
            $h[] = '<link rel="stylesheet" href="' . e($this->app->url('image/seo-marks.css')) . '?v=' . $version . '">';
        }
        // blocking="render": the page is first rendered only with the script loaded (it loads in parallel with the styles, which
        // block rendering anyway). Without it Chrome aborts the transition between pages (View Transitions) while the deferred
        // script is downloading, and prints the unhandled error „Transition was aborted because of invalid state“ to the console.
        // contact clicks (2.12, Core\Conversions) follow the same switch as the speed beacon below: the script counts a click on a
        // phone number, an e-mail address or a WhatsApp link only when the tag names the endpoint in data-conversion
        $clicks = !empty($meta['vitals']) ? ' data-conversion="' . e($this->app->url('conversion')) . '"' : '';
        $h[] = '<script src="' . e($this->app->url('image/web.js')) . '?v=' . $version . '" defer blocking="render"' . self::scriptTextsAttribute(self::SCRIPT_TEXTS) . $clicks . '></script>';
        $h[] = '<script src="' . e($this->app->url('image/answer.js')) . '?v=' . $version . '" defer blocking="render"></script>'; // kept with web.js (Front\PageFrame)
        // the bot protection of forms (a CAPTCHA widget that loads when its form comes near and holds a send until its token is there; what a
        // refused send brings back): a script of its own, kept by Front\PageFrame only on a page with a signed form or a widget
        // TALEA_CAPTCHA_SCRIPT: a local test site's stand-in for the provider's script (tests/Fixtures/captcha), read by captcha.js from its own tag only
        $standIn = (string) getenv('TALEA_CAPTCHA_SCRIPT');
        $h[] = '<script src="' . e($this->app->url('image/captcha.js')) . '?v=' . $version . '" defer blocking="render"' . self::scriptTextsAttribute(self::CAPTCHA_SCRIPT_TEXTS)
            . ($standIn !== '' ? ' data-captcha-script="' . e($standIn) . '"' : '') . '></script>';
        // the browser's language on the first visit: only where there is a version to go to
        if (count($versions) > 1 || count($hreflang) > 1) {
            $h[] = '<script src="' . e($this->app->url('image/language.js')) . '?v=' . $version . '" defer blocking="render"></script>';
        }
        // sliders (carousel arrows and dots, automatic change, gallery slideshow): a script of their own, kept by Front\PageFrame only on a page with a slider
        $h[] = '<script src="' . e($this->app->url('image/slider.js')) . '?v=' . $version . '" defer blocking="render"' . self::scriptTextsAttribute(self::SLIDER_SCRIPT_TEXTS) . '></script>';
        // forms (steps, conditions, the estimate): a script of their own, kept by Front\PageFrame only on a page with a form
        $h[] = '<script src="' . e($this->app->url('image/forms.js')) . '?v=' . $version . '" defer blocking="render"' . self::scriptTextsAttribute(self::FORM_SCRIPT_TEXTS) . '></script>';
        // table reservation (times that follow the party and the day, sending without leaving the page): a script of its own, kept by Front\PageFrame only on a page with the form
        $h[] = '<script src="' . e($this->app->url('image/reservation.js')) . '?v=' . $version . '" defer blocking="render"' . self::scriptTextsAttribute(self::RESERVATION_SCRIPT_TEXTS) . '></script>';
        // collection lists (filters and pages swapped without a reload): a script of their own, kept by Front\PageFrame only on a page with a list
        $h[] = '<script src="' . e($this->app->url('image/lists.js')) . '?v=' . $version . '" defer blocking="render"></script>';
        if (!empty($meta['vitals'])) {
            // real-user speed (2.8, Core\WebVitals) and the visit beacon (Front\Stats::view): a small deferred script of its own, so pages
            // without image/web.js stay without it; the beacons go to POST /vitals and POST /_view without cookies or identifiers
            $h[] = '<script src="' . e($this->app->url('image/vitals.js')) . '?v=' . $version . '" defer data-vitals="' . e($this->app->url('vitals')) . '"' . Stats::viewAttributes($this->app, (string) ($meta['count_news'] ?? '')) . '></script>';
        }
        if (!$private && \Talea\Core\ErrorReport::browserOnSite()) { // the report names the page's path
            // browser errors of the site's own scripts to the error tracking, only when the operator switched it on
            // (TALEA_ERROR_BROWSER=1): no cookies, no identifiers, the beacon goes to POST /js-error
            $h[] = '<script src="' . e($this->app->url('image/errors.js')) . '?v=' . $version . '" data-errors="' . e($this->app->url('js-error')) . '"></script>';
        }
        if (!$private) {
            $h[] = $this->analyticsCode();
            if (trim($s->get('head_code')) !== '') {
                $h[] = $s->get('head_code');
            }
            if (trim((string) ($meta['head_code'] ?? '')) !== '') {
                $h[] = (string) $meta['head_code']; // this page only, after the code for the whole site (2.3)
            }
        }

        return implode("\n", array_filter($h)) . "\n";
    }

    /**
     * Texts that image/web.js shows to the visitor (wrapped in T() or A() there); the site dictionary translates
     * them like any other text.
     */
    public const array SCRIPT_TEXTS = ['Previous photo', 'Next photo', 'Close', 'Enlarge photo', 'Enlarge photo: %s',
        'Added to the enquiry.', 'Show the enquiry', 'Enquiry', 'Compare', 'Clear', 'Quantity', 'Remove', 'You can compare up to four products.',
        'Previous month', 'Next month', 'No free times on this day.', 'Choose a service first.', 'Loading…', 'Chosen time: %s',
        'Sorry, this time has just been taken. Please choose another one.'];

    /** Texts that image/captcha.js shows to the visitor. */
    public const array CAPTCHA_SCRIPT_TEXTS = ['Checking… The form is sent as soon as the spam check is done.', 'Please complete the spam check above. The form is sent as soon as it is done.',
        'The spam check did not answer. Please check your connection and press the button again. Your entries are kept.',
        'The spam check could not be loaded – perhaps a browser extension or a network filter blocks it. Allow it or try another connection, then press the button again. Your entries are kept.',
        'Please choose the file again.'];

    /** Texts that image/slider.js shows to the visitor. */
    public const array SLIDER_SCRIPT_TEXTS = ['Slide %s of %s', 'Pause slideshow', 'Resume slideshow'];

    /** Texts that image/reservation.js shows to the visitor (what the server knows is sent with its answers). */
    public const array RESERVATION_SCRIPT_TEXTS = ['1 person', '%d people', 'Loading the free times…', 'Please choose the time again.', 'Please choose a time.', 'The free times could not be loaded.', 'Try again',
        'You are offline. As soon as you are connected again, you can reserve.', 'Show next free day', 'full', 'Please enter your name.', 'That does not look like an e-mail address. Please check it again.',
        'Please enter a phone number.', 'Phone number, for example +44 20 7946 0958.', 'That did not work. Your entries are still there. Please try again.'];

    /** Texts that image/forms.js shows to the visitor. */
    public const array FORM_SCRIPT_TEXTS = ['Back', 'Next', 'Step', 'about %s', 'from %s'];

    /**
     * The data-texts attribute for the <script> tag with image/web.js, image/slider.js or image/forms.js: translations of the script texts (source =>
     * translation) as JSON. No extra request and no inline script; the English version needs nothing – the script has English built in.
     *
     * @param list<string> $texts
     */
    private static function scriptTextsAttribute(array $texts): string
    {
        $translations = [];
        foreach ($texts as $source) {
            if (t($source) !== $source) {
                $translations[$source] = t($source);
            }
        }

        return $translations === [] ? '' : ' data-texts="' . e((string) json_encode($translations, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"';
    }

    /** Cookie bar of the built-in solution and marketing codes; inserted before </body>. A private page gets neither. */
    public function foot(bool $private = false): string
    {
        $s = $this->app->settings();
        $mode = $s->get('cookies_mode');
        $marketing = $private ? '' : trim(self::pixels($s) . $s->get('marketing_code'));
        $html = $marketing === '' ? '' : self::deferUntilConsent($marketing, $mode);
        if (\Talea\Core\Demo::active()) {
            // the public demo (2.6): a badge that leads to the admin; inline styles, so no site class can hide it
            $html .= '<a href="' . e($this->app->url('admin.php')) . '" style="position:fixed;inset-inline-start:12px;bottom:12px;z-index:2147483000;padding:8px 12px;border-radius:999px;background:#121212;color:#fff;font:600 13px/1.2 system-ui,sans-serif;text-decoration:none;box-shadow:0 2px 8px rgba(0,0,0,.25)">'
                . e(t('Talea demo – try the admin')) . '</a>';
        }
        // remembering where leads came from needs the visitor's consent to marketing (2.3)
        $hasMarketing = $marketing !== '' || $s->bool('lead_attribution') || $s->get('gtm_id') !== ''; // GTM usually also runs ad tags
        if ($private || $mode !== 'builtin' || (!$this->usesAnalyticsCookies() && !$hasMarketing)) {
            return $html;
        }
        $view = new \Talea\Core\View([TALEA_SYSTEM . '/views/front']);

        return $html . $view->render('cookies', [
            'text' => $s->get('cookies_text'),
            'policy' => \Talea\Core\Privacy::policyUrl($s),
            'analytics' => $this->usesAnalyticsCookies(),
            'marketing' => $hasMarketing,
            'evidence' => $s->bool('cookies_log') ? $this->app->url('consent') : '',
        ]);
    }

    /**
     * Marketing code by cookie mode: without a bar it is printed directly; the built-in bar unpacks it from the <template>
     * tag after consent; with an external service the scripts get markup understood by Cookiebot and services compatible
     * with it (the same as for tracking codes) – only that service runs them.
     */
    public static function deferUntilConsent(string $code, string $mode): string
    {
        return match ($mode) {
            'none' => $code,
            'external' => (string) preg_replace('/<script(?![^>]*\btype\s*=)/i', '<script type="text/plain" data-cookieconsent="marketing"', $code),
            default => '<template data-consent="marketing">' . $code . '</template>',
        };
    }

    /**
     * Advertising pixels: setting => [name, loader with {id}]. The official loaders, shortened to the page view; they go out
     * with marketing_code, so they wait for consent to marketing in the same way.
     */
    public const array PIXELS = [
        'meta_pixel_id' => ['Meta Pixel', "!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');fbq('init',{id});fbq('track','PageView');"],
        'google_ads_id' => ['Google Ads', "(function(d){var s=d.createElement('script');s.async=true;s.src='https://www.googletagmanager.com/gtag/js?id='+{id};d.head.appendChild(s);})(document);window.dataLayer=window.dataLayer||[];window.gtag=window.gtag||function(){dataLayer.push(arguments);};gtag('js',new Date());gtag('config',{id});"],
        'linkedin_partner_id' => ['LinkedIn Insight Tag', "window._linkedin_data_partner_ids=window._linkedin_data_partner_ids||[];window._linkedin_data_partner_ids.push({id});(function(l){if(!l){window.lintrk=function(a,b){window.lintrk.q.push([a,b])};window.lintrk.q=[]}var s=document.createElement('script');s.async=true;s.src='https://snap.licdn.com/li.lms-analytics/insight.min.js';document.head.appendChild(s);})(window.lintrk);"],
        'tiktok_pixel_id' => ['TikTok Pixel', "!function(w,d,t){w.TiktokAnalyticsObject=t;var ttq=w[t]=w[t]||[];ttq.methods=['page','track','identify','instances','debug','on','off','once','ready','alias','group','enableCookie','disableCookie','holdConsent','revokeConsent','grantConsent'],ttq.setAndDefer=function(t,e){t[e]=function(){t.push([e].concat(Array.prototype.slice.call(arguments,0)))}};for(var i=0;i<ttq.methods.length;i++)ttq.setAndDefer(ttq,ttq.methods[i]);ttq.instance=function(t){for(var e=ttq._i[t]||[],n=0;n<ttq.methods.length;n++)ttq.setAndDefer(e,ttq.methods[n]);return e},ttq.load=function(e,n){var r='https://analytics.tiktok.com/i18n/pixel/events.js';ttq._i=ttq._i||{},ttq._i[e]=[],ttq._i[e]._u=r,ttq._t=ttq._t||{},ttq._t[e]=+new Date,ttq._o=ttq._o||{},ttq._o[e]=n||{};n=d.createElement('script');n.async=!0,n.src=r+'?sdkid='+e+'&lib='+t;d.head.appendChild(n)};ttq.load({id});ttq.page();}(window,document,'ttq');"],
        'microsoft_uet_id' => ['Microsoft Advertising (UET)', "(function(w,d,u){var n=d.createElement('script');w[u]=w[u]||[];n.async=true;n.src='https://bat.bing.com/bat.js';n.onload=function(){var o={ti:{id},enableAutoSpaTracking:true};o.q=w[u];w[u]=new UET(o);w[u].push('pageLoad');};d.head.appendChild(n);})(window,document,'uetq');"],
        'pinterest_tag_id' => ['Pinterest Tag', "!function(e){if(!window.pintrk){window.pintrk=function(){window.pintrk.queue.push(Array.prototype.slice.call(arguments))};var n=window.pintrk;n.queue=[],n.version='3.0';var t=document.createElement('script');t.async=!0,t.src=e;document.head.appendChild(t)}}('https://s.pinimg.com/ct/core.js');pintrk('load',{id});pintrk('page');"],
    ];

    /** The advertising pixels that have an id, one <script> each; empty when none has. */
    public static function pixels(\Talea\Core\Settings $s): string
    {
        $code = '';
        foreach (self::PIXELS as $key => [, $loader]) {
            if ($s->get($key) !== '') {
                $code .= '<script>' . str_replace('{id}', (string) json_encode($s->get($key), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT), $loader) . "</script>\n";
            }
        }

        return $code;
    }

    private function usesAnalyticsCookies(): bool
    {
        $s = $this->app->settings();

        return $s->get('ga4_id') !== '' || $s->get('gtm_id') !== '' || ($s->get('matomo_url') !== '' && $s->int('matomo_id') > 0);
    }

    private function analyticsCode(): string
    {
        $s = $this->app->settings();
        // with consent: the script is "text/plain" until the bar (built-in or Cookiebot) enables it
        $pending = $s->get('cookies_mode') !== 'none';
        $attributes = $pending ? ' type="text/plain" data-consent="analytics" data-cookieconsent="statistics"' : '';
        $code = '';
        if ($s->get('ga4_id') !== '') {
            $id = $s->get('ga4_id');
            $code .= "<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}"
                . ($pending ? "gtag('consent','default',{ad_storage:'denied',ad_user_data:'denied',ad_personalization:'denied',analytics_storage:'denied',wait_for_update:500});" : '')
                . "gtag('js',new Date());gtag('config','{$id}');</script>\n"
                . "<script async{$attributes} src=\"https://www.googletagmanager.com/gtag/js?id={$id}\"></script>\n";
        }
        if ($s->get('gtm_id') !== '') {
            $code .= self::tagManager($s->get('gtm_id'), $s->get('cookies_mode'), $s->get('ga4_id') === '');
        }
        if ($s->get('matomo_url') !== '' && $s->int('matomo_id') > 0) {
            $url = json_encode(rtrim($s->get('matomo_url'), '/') . '/', JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
            $code .= "<script{$attributes}>var _paq=window._paq=window._paq||[];_paq.push(['trackPageView']);_paq.push(['enableLinkTracking']);(function(){var u={$url};_paq.push(['setTrackerUrl',u+'matomo.php']);_paq.push(['setSiteId','{$s->int('matomo_id')}']);var d=document,g=d.createElement('script'),s=d.getElementsByTagName('script')[0];g.async=true;g.src=u+'matomo.js';s.parentNode.insertBefore(g,s);})();</script>\n";
        }
        // Plausible and Umami count without cookies, so they load without consent; a self-hosted one from its own address
        if ($s->get('plausible_domain') !== '') {
            $host = $s->get('plausible_url') !== '' ? rtrim($s->get('plausible_url'), '/') : 'https://plausible.io';
            $code .= '<script defer data-domain="' . e($s->get('plausible_domain')) . '" src="' . e($host . '/js/script.js') . '"></script>' . "\n";
        }
        if ($s->get('umami_id') !== '') {
            $host = $s->get('umami_url') !== '' ? rtrim($s->get('umami_url'), '/') : 'https://cloud.umami.is';
            $code .= '<script defer data-website-id="' . e($s->get('umami_id')) . '" src="' . e($host . '/script.js') . '"></script>' . "\n";
        }

        return $code;
    }

    /**
     * Google Tag Manager (2.6). Consent mode starts with everything denied; with the built-in cookie bar the container
     * loads after the first consent to analytics or marketing (the bar enables scripts marked data-gtm), with an external
     * consent service right away – that service updates the consent itself – and without a bar right away.
     */
    public static function tagManager(string $id, string $cookiesMode, bool $defineGtag = true): string
    {
        $id = preg_match('/^GTM-[A-Z0-9]{4,12}$/', $id) ? $id : '';
        if ($id === '') {
            return '';
        }
        $consent = $cookiesMode !== 'none'
            ? "gtag('consent','default',{ad_storage:'denied',ad_user_data:'denied',ad_personalization:'denied',analytics_storage:'denied',wait_for_update:500});" : '';
        $loader = "(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s);j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer','{$id}');";

        return '<script>window.dataLayer=window.dataLayer||[];' . ($defineGtag ? 'function gtag(){dataLayer.push(arguments);}' . $consent : '') . "</script>\n"
            . ($cookiesMode === 'builtin' ? '<script type="text/plain" data-gtm>' . $loader . '</script>' : '<script>' . $loader . '</script>') . "\n";
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed>|null $newsItem
     * @return array<string, mixed>
     */
    private function structuredData(string $title, array $meta, ?array $newsItem): array
    {
        $s = $this->app->settings();
        // company from "Settings → Business details" (Organization or LocalBusiness with address, opening hours and map; Person on a personal site)
        $issuer = Company::schema($s, $this->siteSettings, $this->absoluteUrl(...), \Talea\Core\Facts::schema($this->app)); // + facts with a schema property (2.10)
        if (!in_array($issuer['@type'], ['Organization', 'Person'], true)) {
            $exceptions = \Talea\Core\Hours::exceptionsForPage($this->app->db());
            if ($exceptions === null) {
                unset($issuer['openingHoursSpecification']); // unreadable: the regular week alone would claim a holiday is open
            } elseif (($special = \Talea\Core\Hours::schema($exceptions)) !== []) {
                $issuer['specialOpeningHoursSpecification'] = $special; // holidays and other exceptions to the opening hours (2.10)
            }
        }
        if ($newsItem === null) {
            $chart = [
                ['@type' => 'WebSite', '@id' => $this->siteSettings . '#web', 'name' => $s->get('site_name'), 'url' => $this->siteSettings,
                    'description' => $s->get('site_description'), 'inLanguage' => \Talea\Core\Language::code(), 'publisher' => ['@id' => $issuer['@id']],
                    'potentialAction' => ['@type' => 'SearchAction', 'target' => $this->siteSettings . $this->path('search?q={q}'), 'query-input' => 'required name=q']],
                $issuer,
            ];
            if (!empty($meta['faq'])) {
                // a builder page with questions and answers – next to the site and company details, not instead of them
                $chart[] = ['@type' => 'FAQPage', 'mainEntity' => array_map(fn (array $d): array => [
                    '@type' => 'Question', 'name' => $d[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $d[1]],
                ], $meta['faq'])];
            }
            foreach ($meta['structured'] ?? [] as $i => $node) {
                // typed structured data of the page (the Structured data element): joins the same graph, linked to the company and website nodes;
                // a manual FAQPage replaces the automatic one so the page never carries two
                $rendered = \Talea\Builder\StructuredData::render($node, $this->absoluteUrl(...), ['company' => (string) $issuer['@id'], 'web' => $this->siteSettings . '#web']
                    + ($issuer['@type'] !== 'Person' ? ['organization' => (string) $issuer['@id']] : [])); // a job needs an organisation, never a person
                if (($rendered['@type'] ?? '') === 'FAQPage') {
                    $chart = array_values(array_filter($chart, fn (array $c): bool => ($c['@type'] ?? '') !== 'FAQPage'));
                }
                $chart[] = ['@id' => $this->app->request->origin() . $this->app->url(ltrim($this->app->request->path(), '/')) . '#data-' . ($i + 1)] + $rendered;
            }
            if (!empty($meta['item'])) {
                // a collection item page: its schema.org type from the collection (service, person, product, event, question); a job's place takes
                // the company's country also when the company itself has no address to show (Company::hasAddress)
                $node = \Talea\Builder\CollectionSchema::forItem($meta['item']['collection'], $meta['item']['item'], $this->app->request->origin() . $this->app->url(ltrim($this->app->request->path(), '/')),
                    (string) ($meta['description'] ?? ''), (string) ($meta['image'] ?? ''), (string) $issuer['@id'], $issuer + ['address' => ['addressCountry' => $this->app->settings()->get('company_country')]], (bool) ($meta['item']['form'] ?? false), \Talea\Core\Language::defaults($this->app->settings())); // the whole company node: the hiring organization of a job posting (2.11); a page with a form is a direct application
                if ($node !== null) {
                    $chart[] = $node;
                }
            }
            // only the last level may go without an address: Google rejects a trail whose earlier ListItem has no "item"
            // (a collection without a page of the same slug), so such a level stays in the visible trail but not in the markup
            $crumbs = array_values($meta['breadcrumbs'] ?? []);
            $crumbs = array_values(array_filter($crumbs, fn (array $d, int $i): bool => $d[1] !== '' || $i === count($crumbs) - 1, ARRAY_FILTER_USE_BOTH));
            if (count($crumbs) > 1) {
                $chart[] = ['@type' => 'BreadcrumbList', 'itemListElement' => array_map(fn (array $d, int $i): array => array_filter([
                    '@type' => 'ListItem', 'position' => $i + 1, 'name' => $d[0], 'item' => $d[1] !== '' ? $this->app->request->origin() . $d[1] : null,
                ]), $crumbs, array_keys($crumbs))];
            }

            return ['@context' => 'https://schema.org', '@graph' => $chart];
        }

        return ['@context' => 'https://schema.org', '@graph' => [
            array_filter([
                '@type' => 'BlogPosting',
                'headline' => mb_substr($newsItem['title'], 0, 110),
                'description' => $meta['description'] ?? '',
                'image' => $newsItem['image'] !== '' ? [$this->absoluteUrl($newsItem['image'])] : null,
                'datePublished' => date('c', strtotime($newsItem['published_at'])),
                'dateModified' => date('c', strtotime($newsItem['updated_at'] ?? $newsItem['edited_at'] ?? $newsItem['published_at'])),
                'author' => $newsItem['author_name'] !== null ? array_filter(['@type' => 'Person', 'name' => $newsItem['author_name'],
                    'jobTitle' => $newsItem['author_position'] ?? '', 'description' => trim((string) ($newsItem['author_bio'] ?? '')), 'image' => ($newsItem['author_photo'] ?? '') !== '' ? $this->absoluteUrl($newsItem['author_photo']) : '',
                    'sameAs' => ($newsItem['author_url'] ?? '') !== '' ? $newsItem['author_url'] : '']) : $issuer,
                'publisher' => $issuer,
                'articleSection' => $newsItem['category_name'],
                'keywords' => implode(', ', array_column($newsItem['tags'] ?? [], 'name')) ?: null,
                'mainEntityOfPage' => $this->page($this->path('news/') . $newsItem['slug']),
                'inLanguage' => \Talea\Core\Language::code(),
            ]),
            ...($this->faqData($newsItem)),
            ['@type' => 'BreadcrumbList', 'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => $s->get('site_name'), 'item' => $this->siteSettings],
                ['@type' => 'ListItem', 'position' => 2, 'name' => t('News'), 'item' => $this->page($this->path('news'))],
                ['@type' => 'ListItem', 'position' => 3, 'name' => $newsItem['category_name'], 'item' => $this->page($this->path('news/category/') . $newsItem['category_slug'])],
                ['@type' => 'ListItem', 'position' => 4, 'name' => ($newsItem['breadcrumb_title'] ?? '') !== '' ? $newsItem['breadcrumb_title'] : $newsItem['title']],
            ]],
        ]];
    }

    /**
     * Questions and answers of a news item: text "question \n answer \n\n ..." -> pairs.
     *
     * @return list<array{0:string, 1:string}>
     */
    public static function faq(?string $text): array
    {
        $pairs = [];
        foreach (preg_split('/\R\s*\R/u', trim((string) $text)) ?: [] as $block) {
            $rows = preg_split('/\R/u', trim($block), 2) ?: [];
            if (count($rows) === 2 && trim($rows[0]) !== '' && trim($rows[1]) !== '') {
                $pairs[] = [trim($rows[0]), trim($rows[1])];
            }
        }

        return $pairs;
    }

    /** @return list<array<string, mixed>> */
    private function faqData(array $newsItem): array
    {
        $faq = self::faq($newsItem['faq'] ?? '');

        return $faq === [] ? [] : [['@type' => 'FAQPage', 'mainEntity' => array_map(fn (array $d): array => [
            '@type' => 'Question', 'name' => $d[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $d[1]],
        ], $faq)]];
    }

    private function absoluteUrl(string $url): string
    {
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }

        return str_starts_with($url, '/') ? $this->app->request->origin() . $url : $this->root . $url;
    }

    /** HTML as Markdown with absolute links and pictures: a language model reads the text away from the site. */
    private function markdown(string $html): string
    {
        return (string) preg_replace('#\]\((/(?!/)[^)]*)\)#', '](' . $this->app->request->origin() . '$1)', self::htmlToMarkdown($html));
    }

    /** Simple conversion of HTML to Markdown - headings, paragraphs, lists, links, quotes, images. */
    private static function htmlToMarkdown(string $html): string
    {
        $md = preg_replace('/\s+/', ' ', $html) ?? $html;
        $replacements = [
            '#<h1[^>]*>(.*?)</h1>#i' => "\n\n# $1\n\n", '#<h2[^>]*>(.*?)</h2>#i' => "\n\n## $1\n\n", '#<h3[^>]*>(.*?)</h3>#i' => "\n\n### $1\n\n", '#<h4[^>]*>(.*?)</h4>#i' => "\n\n#### $1\n\n",
            '#<(strong|b)>(.*?)</\1>#i' => '**$2**', '#<(em|i)>(.*?)</\1>#i' => '*$2*',
            '#<a [^>]*href="([^"]*)"[^>]*>(.*?)</a>#i' => '[$2]($1)',
            '#<img [^>]*src="([^"]*)"[^>]*alt="([^"]*)"[^>]*>#i' => '![$2]($1)', '#<img [^>]*src="([^"]*)"[^>]*>#i' => '![]($1)',
            '#<figcaption[^>]*>(.*?)</figcaption>#i' => "\n*$1*\n",
            '#<li[^>]*>(.*?)</li>#i' => "\n- $1", '#</(ul|ol)>#i' => "\n\n",
            '#<blockquote[^>]*>(.*?)</blockquote>#i' => "\n\n> $1\n\n",
            '#<br\s*/?>#i' => "\n", '#</p>#i' => "\n\n", '#<hr[^>]*>#i' => "\n\n---\n\n",
        ];
        $md = preg_replace(array_keys($replacements), array_values($replacements), $md) ?? $md;
        $md = html_entity_decode(strip_tags($md), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $md = preg_replace(['/[ \t]+\n/', '/\n{3,}/', '/^[ \t]+/m'], ["\n", "\n\n", ''], $md) ?? $md;

        return trim($md);
    }
}
