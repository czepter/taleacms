<?php

declare(strict_types=1);

namespace Talea\Core;

use Talea\Front\Kernel;

/**
 * Short links (docs/superpowers/specs/2026-10-31-short-links-design.md): a short address for print (`/flyer`, or `/s/k7f2qm`) that
 * leads to a page, news item, collection item or any address, with campaign parameters (UTM) that stay off the paper. The target
 * is looked up when the link is followed, so a short link follows a renamed page and can be pointed at new content any time.
 * A link may have an end (expires_at), and the site may have a second host for its short links (setting short_link_domain).
 *
 * The answering routes live in Front\Kernel; the writes of the admin module and of MCP go through save() and delete(), which
 * leave the change log to their callers. Refusals are English texts: callers wrap them in t().
 */
final class ShortLinks
{
    /** No 0/o, 1/l/i: a code that is read from paper and typed. */
    public const string ALPHABET = '23456789abcdefghjkmnpqrstuvwxyz';

    public const array UTM = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    public const array TYPES = ['page', 'news', 'item', 'url'];

    /** Same cap as Front\Forms::campaign. */
    private const int UTM_LENGTH = 80;

    /** A named short part: one lower-case segment. */
    private const string NAME = '/^[a-z0-9][a-z0-9-]{1,59}$/D';

    /** The refusal of a short-link domain that is not a host name, with or without a port. */
    public const string DOMAIN_FORMAT = 'Enter a host name such as go.example.com – no http://, no path.';

    /**
     * The setting short_link_domain in one shape: lower case, no trailing dot of the host, no port that is the default of the site
     * address's scheme. Anything that is not host[:port] stays as it is, so that domainFormatError() refuses it.
     */
    public static function normalizeDomain(string $value, string $siteUrl): string
    {
        $value = strtolower(trim($value));
        if (preg_match('/^([^:\/?#@]*?)\.?(?::(\d+))?$/D', $value, $m) !== 1) {
            return $value;
        }
        $default = str_starts_with(strtolower($siteUrl), 'http://') ? '80' : '443';

        return $m[1] . (isset($m[2]) && $m[2] !== $default ? ':' . $m[2] : '');
    }

    /** Why a normalised value cannot be the short-link domain of a site at $siteUrl (the English text); null = fine, '' is off. */
    public static function domainFormatError(string $domain, string $siteUrl): ?string
    {
        if ($domain === '') {
            return null;
        }
        if (preg_match('/^([^:]+)(?::([1-9]\d{0,4}))?$/D', $domain, $m) !== 1 || (int) ($m[2] ?? 0) > 65535 || Sites::normalizeHost($m[1]) !== $m[1]) {
            return self::DOMAIN_FORMAT;
        }
        $site = rtrim(strtolower((string) parse_url($siteUrl, PHP_URL_HOST)), '.');
        if ($site === '') {
            return 'Set the site address first.';
        }

        return $m[1] === $site ? 'The short-link domain must differ from the site address.' : null;
    }

    /**
     * Why a normalised value is refused, or why a stored one is not in use: the format, the site's own host, and with several
     * websites a host that this site does not answer on by itself (a verified host name of this site, not the primary one).
     */
    public static function domainError(App $app, string $domain): ?string
    {
        $error = self::domainFormatError($domain, $app->settings()->get('site_url'));
        if ($error !== null || $domain === '' || !Sites::enabled()) {
            return $error;
        }
        $db = $app->db();
        $host = (string) preg_replace('/:\d+$/', '', $domain);
        $row = $db->one("SELECT verified_at FROM {site_domains} WHERE site_id = ? AND host = ? AND kind = 'domain' AND is_primary = FALSE AND redirect_to_primary = FALSE", [Sites::currentId($db), $host]);
        $verified = $row !== null && ($row['verified_at'] !== null || ($db->ownerPrefix === $db->installPrefix && Domains::envVerified($host)));

        return $verified ? null : 'Add this host under Host names, verify it and let it answer on its own, then enter it here.';
    }

    /** The short-link domain in use (host, maybe with a port), '' = none or the stored one is not valid (any more). */
    public static function domain(App $app): string
    {
        $domain = self::normalizeDomain($app->settings()->get('short_link_domain'), $app->settings()->get('site_url'));

        return $domain !== '' && self::domainError($app, $domain) === null ? $domain : '';
    }

    /** Did the request come to the short-link domain? The Host header only chooses the mode, no address is ever built from it. */
    public static function onDomain(App $app): bool
    {
        $domain = self::normalizeDomain($app->settings()->get('short_link_domain'), $app->settings()->get('site_url'));
        if ($domain === '') {
            return false;
        }
        $host = (string) preg_replace('/:(80|443)$/D', '', strtolower((string) ($app->request->serverValues()['HTTP_HOST'] ?? '')));

        // the host is compared first: the database is asked (several websites) only on the short host itself
        return preg_replace('/\.(?=$|:\d+$)/D', '', $host) === $domain && self::domain($app) !== '';
    }

    /** Has the link ended? From expires_at on, in the site's time zone (the one dates are written and NOW() is in). @param array<string, mixed> $row */
    public static function isExpired(array $row, ?string $now = null): bool
    {
        return ($row['expires_at'] ?? null) !== null && substr((string) $row['expires_at'], 0, 19) <= ($now ?? date('Y-m-d H:i:s'));
    }

    /** "2027-03-31", "2027-03-31 18:00[:00]" or the form with a T as the stored value; a date alone = 23:59 of that day; null = not a date and time. */
    public static function expiry(string $value): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/D', $value, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        $hour = isset($m[4]) ? (int) $m[4] : 23;
        $minute = isset($m[5]) ? (int) $m[5] : 59;
        if ($hour > 23 || $minute > 59 || (int) ($m[6] ?? 0) > 59) {
            return null;
        }

        return sprintf('%s-%s-%s %02d:%02d:00', $m[1], $m[2], $m[3], $hour, $minute);
    }

    /** `s/` and six characters of ALPHABET (31^6, about 887 million). */
    public static function randomCode(): string
    {
        $code = '';
        for ($i = 0; $i < 6; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return 's/' . $code;
    }

    /** Why a name cannot be a short address (the English text), null = it is free. */
    public static function nameError(Db $db, string $name): ?string
    {
        if (preg_match(self::NAME, $name) !== 1) {
            return 'Use 2 to 60 lower-case letters, digits or hyphens, starting with a letter or digit.';
        }
        if (in_array($name, Kernel::reservedSlugs(), true) || isset(Language::AVAILABLE[$name]) || Routes::isNewsSlug($name, $db)
            || \Talea\Extension\Registry::ownsPrefix($name)) {
            return 'This address is used by the system, choose another one.';
        }
        if ($db->value('SELECT 1 FROM {pages} WHERE slug = ?', [$name]) !== null || $db->value('SELECT 1 FROM {collections} WHERE slug = ?', [$name]) !== null) {
            return 'A page or a collection already uses this address.';
        }
        if ($db->value("SELECT 1 FROM {redirects} WHERE from_path = ? AND active = TRUE AND match_type = 'exact'", [$name]) !== null) {
            return 'A redirect already uses this address.';
        }
        if (self::takesName($db, $name)) {
            return 'Another short link already uses this address.';
        }

        return null;
    }

    /** Does a short link own this address? The check pages, collections and the news slug make before they take a slug; it ignores the extension switch on purpose. */
    public static function takesName(Db $db, string $slug): bool
    {
        return $db->value('SELECT 1 FROM {short_links} WHERE path = ?', [$slug]) !== null;
    }

    /** Appends the filled UTM fields to the query of $url; a stored field replaces the same key already in the query, the fragment stays last. @param array<string, string> $utm */
    public static function merge(string $url, array $utm): string
    {
        $add = array_filter(array_intersect_key($utm, array_flip(self::UTM)), fn (string $v): bool => $v !== '');
        if ($add === []) {
            return $url;
        }
        [$rest, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        [$base, $query] = array_pad(explode('?', $rest, 2), 2, '');
        $kept = array_filter(explode('&', $query), fn (string $pair): bool => $pair !== '' && !isset($add[urldecode(explode('=', $pair, 2)[0])]));

        return $base . '?' . implode('&', [...$kept, http_build_query($add, '', '&', PHP_QUERY_RFC3986)]) . ($fragment !== null ? '#' . $fragment : '');
    }

    /**
     * Where a visitor of the short link goes: an https:// address as stored, or a site path ready for App::url() ('' = the home page) –
     * with the campaign fields merged in. null = the content target is not reachable (trashed, hidden, the row is gone, a collection
     * without item pages): the caller sends the visitor to the home page and flags the link. Gated content and a hidden item whose
     * collection redirects hidden items keep their own address, where the gate or the collection's rule applies.
     *
     * @param array<string, mixed> $row
     */
    public static function targetUrl(App $app, array $row): ?string
    {
        $db = $app->db();
        $id = (int) $row['target_id'];
        $path = match ($row['target_type']) {
            'url' => (string) $row['target_url'],
            'page' => self::pagePath($app, $id),
            'news' => ($n = $db->one('SELECT slug, language FROM {news} WHERE news_id = ? AND visible = TRUE AND published_at <= NOW() AND deleted_at IS NULL', [$id])) === null
                ? null : self::inLanguage((string) $n['language'], Routes::publicPath('news/' . $n['slug'], $db)),
            'item' => self::itemPath($db, $id),
            default => null,
        };

        return $path === null ? null : self::merge($path, $row);
    }

    /**
     * Batch version of targetUrl(): resolves targets for all given short-link rows in at most one query per content type
     * (pages, news, collection items), returning a map from each input key to the resolved URL or null.
     *
     * @param array<int|string, array<string, mixed>> $rows
     * @return array<int|string, ?string>
     */
    public static function targetUrls(App $app, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $db = $app->db();
        $pageIds = [];
        $newsIds = [];
        $itemIds = [];
        foreach ($rows as $row) {
            $id = (int) ($row['target_id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            if ($row['target_type'] === 'page') {
                $pageIds[$id] = $id;
            } elseif ($row['target_type'] === 'news') {
                $newsIds[$id] = $id;
            } elseif ($row['target_type'] === 'item') {
                $itemIds[$id] = $id;
            }
        }
        $pagePaths = [];
        if ($pageIds !== []) {
            $home = $app->settings()->int('home_page');
            foreach (array_chunk(array_values($pageIds), 500) as $chunk) {
                $found = $db->all('SELECT page_id, slug, language, translation_of FROM {pages} WHERE page_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') AND visible = TRUE AND deleted_at IS NULL', $chunk);
                foreach ($found as $page) {
                    $id = (int) $page['page_id'];
                    $isHome = $home > 0 && ($id === $home || (int) $page['translation_of'] === $home);
                    $pagePaths[$id] = self::inLanguage((string) $page['language'], $isHome ? '' : (string) $page['slug']);
                }
            }
        }
        $newsPaths = [];
        foreach (array_chunk(array_values($newsIds), 500) as $chunk) {
            $found = $db->all('SELECT news_id, slug, language FROM {news} WHERE news_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') AND visible = TRUE AND published_at <= NOW() AND deleted_at IS NULL', $chunk);
            foreach ($found as $n) {
                $newsPaths[(int) $n['news_id']] = self::inLanguage((string) $n['language'], Routes::publicPath('news/' . $n['slug'], $db));
            }
        }
        $itemPaths = [];
        foreach (array_chunk(array_values($itemIds), 500) as $chunk) {
            $found = $db->all('SELECT i.item_id, i.slug, i.language, i.visible, i.deleted_at, c.slug AS collection, c.detail, c.hidden_redirect FROM {collection_items} i JOIN {collections} c ON c.collection_id = i.collection_id WHERE i.item_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk);
            foreach ($found as $item) {
                if (!$item['detail']) {
                    continue;
                }
                $public = $item['visible'] && $item['deleted_at'] === null;
                if (!$public && (string) $item['hidden_redirect'] === '') {
                    continue;
                }
                $itemPaths[(int) $item['item_id']] = self::inLanguage((string) $item['language'], $item['collection'] . '/' . $item['slug']);
            }
        }
        $out = [];
        foreach ($rows as $key => $row) {
            $id = (int) ($row['target_id'] ?? 0);
            $path = match ($row['target_type']) {
                'url' => (string) $row['target_url'],
                'page' => $pagePaths[$id] ?? null,
                'news' => $newsPaths[$id] ?? null,
                'item' => $itemPaths[$id] ?? null,
                default => null,
            };
            $out[$key] = $path === null ? null : self::merge($path, $row);
        }

        return $out;
    }

    /**
     * The validated columns of a short link (target, campaign fields, label, expiry), or the English refusal. The one rule set of the admin, MCP and the import.
     *
     * @param array<string, mixed> $input target_type, target_id (the row id), target_url, the UTM keys, label, expires_at
     * @param bool $keepMissing the import: a content target that cannot be mapped is kept as NULL (the link then leads home and is flagged) instead of refused
     * @return array<string, mixed>|string
     */
    public static function clean(Db $db, array $input, bool $keepMissing = false): array|string
    {
        $type = (string) ($input['target_type'] ?? '');
        if (!in_array($type, self::TYPES, true)) {
            return 'Choose where the short link leads.';
        }
        $data = ['target_type' => $type, 'target_id' => null, 'target_url' => null];
        if ($type === 'url') {
            $data['target_url'] = self::urlTarget((string) ($input['target_url'] ?? ''));
            if ($data['target_url'] === null) {
                return 'Enter an address on this site or one that starts with https://.';
            }
        } else {
            $data['target_id'] = (int) ($input['target_id'] ?? 0);
            if ($keepMissing) {
                $data['target_id'] = $data['target_id'] > 0 ? $data['target_id'] : null;
            } elseif (!self::contentExists($db, $type, $data['target_id'])) {
                return 'The chosen content does not exist.';
            }
        }
        foreach (self::UTM as $key) {
            $data[$key] = mb_substr((string) preg_replace('/[\x00-\x1f\x7f]/u', '', trim((string) ($input[$key] ?? ''))), 0, self::UTM_LENGTH);
        }
        $data['label'] = mb_substr((string) preg_replace('/[\x00-\x1f\x7f]/u', '', trim((string) ($input['label'] ?? ''))), 0, 120);
        $expires = $input['expires_at'] ?? '';
        $expires = is_string($expires) ? trim($expires) : null;
        $data['expires_at'] = $expires === null || $expires === '' ? null : self::expiry($expires);
        if ($expires === null || ($expires !== '' && $data['expires_at'] === null)) {
            return 'Enter the expiry as a date and time, such as 2027-03-31 18:00, or leave it empty.';
        }

        return $data;
    }

    /** Is this stored short part a valid one: a random code (`s/` + 6 characters) or a free name? The English refusal, null = fine. */
    public static function pathError(Db $db, string $path): ?string
    {
        return preg_match('#^s/[' . self::ALPHABET . ']{6}$#D', $path) === 1 ? null : self::nameError($db, $path);
    }

    /**
     * Validates and stores a short link. Create when $id is 0 (a name is optional: none = a random code), else update (target, campaign fields,
     * label and expiry; the short part never changes). Returns the stored row or the English refusal. target_id is the internal row id.
     *
     * @param array<string, mixed> $input name, target_type, target_id, target_url, the UTM keys, label, expires_at
     * @return array<string, mixed>|string
     */
    public static function save(App $app, array $input, int $id = 0): array|string
    {
        $db = $app->db();
        $data = self::clean($db, $input);
        if (is_string($data)) {
            return $data;
        }

        if ($id > 0) {
            $db->update('short_links', $data, ['short_link_id' => $id]);

            return $db->one('SELECT * FROM {short_links} WHERE short_link_id = ?', [$id]) ?? 'The short link does not exist.';
        }
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            do {
                $name = self::randomCode();
            } while (self::takesName($db, $name));
        } elseif (($error = self::nameError($db, $name)) !== null) {
            return $error;
        }
        $newId = $db->insert('short_links', $data + ['path' => $name, 'created_at' => date('Y-m-d H:i:s')]);

        return $db->one('SELECT * FROM {short_links} WHERE short_link_id = ?', [$newId]) ?? 'The short link could not be saved.';
    }

    public static function delete(App $app, int $id): void
    {
        $app->db()->delete('short_links', ['short_link_id' => $id]);
    }

    /**
     * The printed address (what the copy button hands over and the QR code holds), on the short-link domain when one is in use, else
     * on the site's origin; the plain path, so a trailing-slash setting never changes it.
     */
    public static function address(App $app, string $path, ?string $domain = null): string
    {
        $domain ??= self::domain($app);
        $origin = $domain === '' ? $app->request->origin() : strtolower((string) parse_url($app->settings()->get('site_url'), PHP_URL_SCHEME)) . '://' . $domain;

        return $origin . $app->request->basePath() . '/' . $path;
    }

    /** The short address as the admin shows it: "go.example.com/flyer" with a short-link domain, else "/flyer". */
    public static function shown(App $app, string $path): string
    {
        $domain = self::domain($app);

        return ($domain === '' ? '' : $domain . $app->request->basePath()) . '/' . $path;
    }

    /** The QR code of the printed address. */
    public static function qrSvg(App $app, string $path): string
    {
        $address = self::address($app, $path);

        return Qr::svg($address, $address);
    }

    private static function pagePath(App $app, int $id): ?string
    {
        $page = $app->db()->one('SELECT slug, language, translation_of FROM {pages} WHERE page_id = ? AND visible = TRUE AND deleted_at IS NULL', [$id]);
        if ($page === null) {
            return null;
        }
        $home = $app->settings()->int('home_page');
        $isHome = $home > 0 && ($id === $home || (int) $page['translation_of'] === $home);

        return self::inLanguage((string) $page['language'], $isHome ? '' : (string) $page['slug']);
    }

    private static function itemPath(Db $db, int $id): ?string
    {
        $item = $db->one('SELECT i.slug, i.language, i.visible, i.deleted_at, c.slug AS collection, c.detail, c.hidden_redirect FROM {collection_items} i JOIN {collections} c ON c.collection_id = i.collection_id WHERE i.item_id = ?', [$id]);
        if ($item === null || !$item['detail']) {
            return null;
        }
        $public = $item['visible'] && $item['deleted_at'] === null;
        if (!$public && (string) $item['hidden_redirect'] === '') {
            return null;
        }

        return self::inLanguage((string) $item['language'], $item['collection'] . '/' . $item['slug']);
    }

    /** The path in a language version of the site ('' = the default language). */
    public static function inLanguage(string $language, string $path): string
    {
        return $language === '' ? $path : trim($language . '/' . $path, '/');
    }

    private static function contentExists(Db $db, string $type, int $id): bool
    {
        return $id > 0 && match ($type) {
            'page' => $db->value('SELECT 1 FROM {pages} WHERE page_id = ? AND deleted_at IS NULL', [$id]) !== null,
            'news' => $db->value('SELECT 1 FROM {news} WHERE news_id = ? AND deleted_at IS NULL', [$id]) !== null,
            'item' => $db->value('SELECT 1 FROM {collection_items} i JOIN {collections} c ON c.collection_id = i.collection_id WHERE i.item_id = ? AND i.deleted_at IS NULL AND c.detail = TRUE', [$id]) !== null,
            default => false,
        };
    }

    /** An https?:// address or a site path (stored without the leading slash, for App::url()); null = refused. */
    private static function urlTarget(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2000 || preg_match('/[\s\x00-\x1f\x7f\\\\]/', $url) === 1) {
            return null;
        }
        if (preg_match('#^https?://[^/?\#]+#i', $url) === 1) {
            return $url;
        }
        // a site path: the leading slash goes first, then no scheme is left (javascript:, data:, mailto:, /https://x) and no protocol-relative //host
        $path = ltrim($url, '/');
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $path) === 1 || str_starts_with($url, '//')) {
            return null;
        }

        return $path;
    }
}
