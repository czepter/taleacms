<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * The site's system URLs: /news, /news/category/…, /news/tag/… and /search. Code inside the system works with these words;
 * App::url() and Front\Kernel only swap the first segment of the news URLs when the setting news_slug (Settings → General)
 * replaces it in every language (/blog, /blog/category/x); the plain /news then redirects to it.
 */
final class Routes
{
    /** The custom news slug (setting news_slug), null = not read yet. */
    private static ?string $news = null;

    /** The custom first segment of the news URLs ('' = the default /news). */
    public static function newsSlug(?Db $db): string
    {
        // a failed read gives '' for this call only: nothing is remembered, so the next call asks again
        return self::$news ?? ($db !== null ? (string) \Talea\Front\Cache::readable(fn (): string => self::read($db), '') : '');
    }

    /** Reads and remembers the custom news slug; a database that cannot be read is an error, a missing table is not. */
    private static function read(Db $db): string
    {
        try {
            $stored = (string) ($db->value("SELECT value FROM {settings} WHERE name = 'news_slug'") ?? '');
        } catch (\PDOException $e) {
            if (!Db::isMissing($e)) {
                throw $e;
            }
            $stored = ''; // site before installation
        }

        return self::$news = self::systemSlugError($stored) === null ? $stored : ''; // an import or a direct write must not point /mcp or /api at the news
    }

    /** Settings::set keeps the value current; null forgets it (read again from the database). */
    public static function setNewsSlug(?string $slug): void
    {
        self::$news = $slug === null ? null : (self::systemSlugError($slug) === null ? $slug : '');
    }

    /** Does a page or collection slug collide with the custom news slug? An unreadable setting is an error, never "free". */
    public static function isNewsSlug(string $slug, ?Db $db): bool
    {
        return $slug !== '' && $slug === (self::$news ?? ($db !== null ? self::read($db) : ''));
    }

    /** Format and system addresses only (no database): the slug is one lowercase segment and not a path of the system. */
    public static function systemSlugError(string $slug): ?string
    {
        if ($slug === '') {
            return null;
        }
        $system = array_diff(\Talea\Front\Kernel::reservedSlugs(), ['news']);
        if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug) !== 1 || strlen($slug) > 40 || in_array($slug, $system, true) || isset(Language::AVAILABLE[$slug])) {
            return 'This URL is used by the system, choose another one.';
        }

        return null;
    }

    /** Why a news slug cannot be used (the message for the administrator), null = it is free. */
    public static function slugError(string $slug, Db $db): ?string
    {
        if (($error = self::systemSlugError($slug)) !== null || $slug === '') {
            return $error;
        }
        if ($db->value('SELECT 1 FROM {pages} WHERE slug = ? AND deleted_at IS NULL', [$slug]) !== null
            || $db->value('SELECT 1 FROM {collections} WHERE slug = ?', [$slug]) !== null) {
            return 'A page or a collection already uses this URL.';
        }
        if (ShortLinks::takesName($db, $slug)) {
            return 'A short link already uses this URL.';
        }

        return null;
    }

    /** Internal path (without the leading slash, including a ?query) to the public one: only the custom news slug differs. */
    public static function publicPath(string $path, ?Db $db): string
    {
        $custom = self::newsSlug($db);
        if ($custom === '' || !preg_match('#^news(?=$|[/?.])#', $path)) {
            return $path;
        }

        return $custom . substr($path, 4);
    }

    /**
     * Public request path (with the leading slash, without the language prefix) to the internal one. Returns [internal, canonical]:
     * canonical is the form the URL should have; when it differs from the requested one, Front\Kernel redirects.
     *
     * @return array{0: string, 1: string}
     */
    public static function internalPath(string $path, ?Db $db): array
    {
        $custom = self::newsSlug($db);
        if (!preg_match('#^/(news' . ($custom !== '' ? '|' . preg_quote($custom, '#') : '') . ')(?=$|[/.])#', $path, $m)) {
            return [$path, $path];
        }
        $internal = '/news' . substr($path, strlen($m[0]));

        return [$internal, '/' . self::publicPath(ltrim($internal, '/'), $db)];
    }

    /** Is it a page-like URL (no file extension other than .html, not api/mcp/oauth/.well-known/system)? Only those follow the url_slash setting. */
    public static function pageLike(string $path): bool
    {
        $path = (string) preg_replace('#\.html$#', '', $path);

        return $path !== '' && $path !== '/' && !str_contains(basename($path), '.') && !preg_match('#^/(api|mcp|oauth|\.well-known|popup|form|vitals|js-error|tasks|_[^/]*)(/|$)#', $path);
    }

    /** Ending of a page URL by the url_slash setting: none | slash | html. */
    public static function suffix(string $mode): string
    {
        return ['slash' => '/', 'html' => '.html'][$mode] ?? '';
    }

    /** First path segments that are never pages (the administration, uploaded and shipped files): a link to them is left as it is. */
    private const string NOT_PAGES = '#^/(admin|media|image|storage|extensions)(/|$)#';

    /**
     * An internal link in the form of the url_slash setting (the same ending the site redirects to), so that following it costs no
     * 301. Only the path changes: the query and the fragment stay behind it. Left as written: external addresses, mailto: and
     * tel:, anchors, files (a path with an extension other than .html), the home page and a language's home page, system
     * addresses (api, mcp, forms …) and the administration. An absolute address on the site's own origin is handled like its path.
     *
     * @param string       $origin    the site's origin (https://example.com), '' = no absolute address is internal
     * @param string       $basePath  the folder the site runs in ('' = the root)
     * @param list<string> $languages the language versions that have a prefix (/de/…)
     */
    public static function normalizeLink(string $href, string $mode, string $origin = '', string $basePath = '', array $languages = []): string
    {
        $prefix = '';
        $rest = $href;
        if ($origin !== '' && preg_match('#^' . preg_quote($origin, '#') . '(?=/)#i', $href, $m) === 1) {
            $prefix = $m[0];
            $rest = substr($href, strlen($prefix));
        } elseif (!str_starts_with($href, '/') || str_starts_with($href, '//')) {
            return $href;
        }
        preg_match('~^([^?#]*)(.*)$~s', $rest, $parts);
        [$path, $tail] = [$parts[1], $parts[2]];
        if ($basePath !== '') {
            if (!str_starts_with($path, $basePath . '/')) {
                return $href;
            }
            $prefix .= $basePath;
            $path = substr($path, strlen($basePath));
        }
        $internal = $path;
        if (preg_match('#^/(' . Language::TAG . ')(/.*)?$#', $path, $m) === 1 && in_array($m[1], $languages, true)) {
            $internal = $m[2] ?? '';
            if ($internal === '' || $internal === '/') {
                return $href; // the language's home page is /de/ in every form
            }
        }
        if (!self::pageLike($internal) || str_ends_with($path, '//') || preg_match(self::NOT_PAGES, $internal) === 1) {
            return $href;
        }

        return $prefix . preg_replace('#(\.html|/)$#', '', $path) . self::suffix($mode) . $tail;
    }

    /** Redirect target (path + query) when the request URI is not in the preferred form, else null. $internal = path without language prefix. */
    public static function slashRedirect(string $internal, string $requestUri, string $mode): ?string
    {
        $path = (string) parse_url($requestUri, PHP_URL_PATH);
        if (!self::pageLike($internal) || $path === '/' || str_ends_with($path, '//')) {
            return null;
        }
        $target = preg_replace('#(\.html|/)$#', '', $path) . self::suffix($mode);
        if ($target === $path) {
            return null;
        }
        $query = (string) parse_url($requestUri, PHP_URL_QUERY);

        return $target . ($query !== '' ? '?' . $query : '');
    }
}
