<?php

declare(strict_types=1);

namespace Talea\Core;

use Talea\Builder\Icons;

/**
 * Site menu ("Vzhled → Menu", Appearance → Menu): main navigation and footer menu, separately for each language version.
 * Items: page (with custom text or the page title), custom link, news, group (text only) – each with an optional icon
 * (Builder\Icons) and a short description (shown in a mega menu) – and under each of them one level of submenu. A group inside
 * a submenu may have its own items: in a mega menu (Navigation element) it is a column with the group text as its heading.
 * Until someone saves the main menu, it builds itself from pages "in menu" (in_menu).
 */
final class Menu
{
    /** @var array<string, string> location => label */
    public const array LOCATIONS = ['main' => 'Main menu', 'footer' => 'Footer menu'];

    public const array TYPES = ['page', 'link', 'news', 'group'];

    public const int MAX_ITEMS = 80;

    /** Characters of an item's description (under the label in a mega menu). */
    public const int MAX_DESCRIPTION = 120;

    /** @return list<array<string, mixed>>|null saved items, null = the menu is built automatically */
    public static function load(Db $db, string $location, string $language): ?array
    {
        [$inDraft, $items] = Look::activeMenu($location, $language); // a preview of the draft look shows the draft menu
        if ($inDraft) {
            return $items === null ? null : self::sanitize($items);
        }
        $json = $db->value('SELECT items FROM {menus} WHERE location = ? AND language = ?', [$location, $language]);

        return $json === null ? null : self::sanitize(json_decode((string) $json, true));
    }

    /** Saves the items; null returns the menu to automatic mode. */
    public static function save(Db $db, string $location, string $language, ?array $items): void
    {
        if ($items === null) {
            $db->run('DELETE FROM {menus} WHERE location = ? AND language = ?', [$location, $language]);

            return;
        }
        $db->upsert('menus', ['location' => $location, 'language' => $language, 'items' => (string) json_encode(self::sanitize($items), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => date('Y-m-d H:i:s')], ['location', 'language']);
    }

    /**
     * The single item validator (admin and MCP): known types, valid URLs, icons from the set, one level of submenu – plus the
     * items of a group inside a submenu (a column of a mega menu).
     *
     * @return list<array<string, mixed>>
     */
    public static function sanitize(mixed $input, int $depth = 0, int &$count = 0): array
    {
        $result = [];
        foreach (is_array($input) ? $input : [] as $p) {
            if (!is_array($p) || $count >= self::MAX_ITEMS || !in_array($p['type'] ?? null, self::TYPES, true)) {
                continue;
            }
            $item = ['type' => $p['type'], 'text' => mb_substr(trim((string) ($p['text'] ?? '')), 0, 80)];
            if (is_string($p['icon'] ?? null) && $p['icon'] !== '' && (isset(Icons::SET[$p['icon']]) || self::isMediaIcon($p['icon']))) {
                $item['icon'] = $p['icon'];
            }
            $description = is_scalar($p['description'] ?? null) ? mb_substr(trim(strip_tags((string) $p['description'])), 0, self::MAX_DESCRIPTION) : '';
            if ($description !== '') {
                $item['description'] = $description;
            }
            if ($p['type'] === 'page') {
                $item['page_id'] = (int) ($p['page_id'] ?? 0);
                if ($item['page_id'] <= 0) {
                    continue;
                }
            } elseif ($p['type'] === 'link') {
                $item['url'] = trim((string) ($p['url'] ?? ''));
                $item['new_window'] = !empty($p['new_window']);
                if ($item['text'] === '' || !self::isValidUrl($item['url'])) {
                    continue;
                }
            } elseif ($p['type'] === 'group' && $item['text'] === '') {
                continue;
            }
            $count++;
            // one level of submenu; inside it only a group may have items of its own (a column in a mega menu), nothing deeper
            if ($depth === 0 || ($depth === 1 && $p['type'] === 'group')) {
                $children = self::sanitize($p['children'] ?? [], $depth + 1, $count);
                if ($children !== []) {
                    $item['children'] = $children;
                }
            }
            $result[] = $item;
        }

        return $result;
    }

    /** URL of a custom link: https, a path on the site (/…), an anchor, an e-mail or a phone number. */
    public static function isValidUrl(string $url): bool
    {
        return (bool) preg_match('#^(https?://[^\s<>"]{1,500}|/[^\s<>"]{0,500}|\#[A-Za-z0-9_-]{1,80}|mailto:[^\s<>"]{3,200}|tel:[+\d ()-]{3,40})$#', $url);
    }

    /**
     * Items to render; hidden and deleted pages (including their submenu) drop out, and so does a group without a submenu.
     *
     * @return list<array{text: string, url: string, new_window: bool, children: list<array<string, mixed>>, news?: bool, auto?: bool, icon?: string, description?: string}>  auto = link to news added by the automatic menu
     */
    public static function items(App $app, string $location, string $language, int $home): array
    {
        return self::itemsByLocations($app, [$location], $language, $home)[$location] ?? [];
    }

    /**
     * Items to render for several locations of one language, sharing a single {pages} query and at most one {menus} query.
     * Checks Look::activeMenu() independently per location before falling back to the preloaded database rows.
     *
     * @param list<string> $locations
     * @return array<string, list<array{text: string, url: string, new_window: bool, children: list<array<string, mixed>>, news?: bool, auto?: bool, icon?: string, description?: string}>>
     */
    public static function itemsByLocations(App $app, array $locations, string $language, int $home): array
    {
        if ($locations === []) {
            return [];
        }
        $db = $app->db();
        $pages = [];
        foreach ($db->all('SELECT page_id, title, slug, in_menu FROM {pages} WHERE visible = TRUE AND deleted_at IS NULL AND language = ? ORDER BY sort_order, title', [$language]) as $s) {
            $pages[(int) $s['page_id']] = $s;
        }
        /** @var array<string, array{0: bool, 1: ?array}> $drafts */
        $drafts = [];
        $needDb = [];
        foreach ($locations as $loc) {
            [$inDraft, $draftItems] = Look::activeMenu($loc, $language);
            $drafts[$loc] = [$inDraft, $draftItems];
            if (!$inDraft) {
                $needDb[] = $loc;
            }
        }
        /** @var array<string, string> $rawRows */
        $rawRows = [];
        if ($needDb !== []) {
            $placeholders = implode(', ', array_fill(0, count($needDb), '?'));
            foreach ($db->all('SELECT location, items FROM {menus} WHERE location IN (' . $placeholders . ') AND language = ?', [...$needDb, $language]) as $row) {
                $rawRows[(string) $row['location']] = (string) $row['items'];
            }
        }
        $result = [];
        foreach ($locations as $loc) {
            [$inDraft, $draftItems] = $drafts[$loc];
            $saved = match (true) {
                $inDraft => $draftItems === null ? null : self::sanitize($draftItems),
                array_key_exists($loc, $rawRows) => self::sanitize(json_decode($rawRows[$loc], true)),
                default => null,
            };
            $result[$loc] = self::resolveItems($app, $loc, $home, $pages, $saved);
        }

        return $result;
    }

    /**
     * @param array<int, array<string, mixed>> $pages
     * @param list<array<string, mixed>>|null $saved
     * @return list<array{text: string, url: string, new_window: bool, children: list<array<string, mixed>>, news?: bool, auto?: bool, icon?: string, description?: string}>
     */
    private static function resolveItems(App $app, string $location, int $home, array $pages, ?array $saved): array
    {
        $url = fn (array $s): string => $app->url((int) $s['page_id'] === $home ? '' : $s['slug']);
        if ($saved === null) {
            if ($location !== 'main') {
                return [];
            }
            // automatic: pages "in menu" by their order and news at the end (the Navigation element can turn it off)
            $auto = array_map(fn (array $s): array => ['text' => $s['title'], 'url' => $url($s), 'new_window' => false, 'children' => []],
                array_values(array_filter($pages, fn (array $s): bool => (bool) $s['in_menu'])));
            if (Extensions::isEnabled($app->settings(), 'news')) {
                $auto[] = ['text' => t('News'), 'url' => $app->url('news'), 'new_window' => false, 'children' => [], 'news' => true, 'auto' => true];
            }

            return $auto;
        }
        $withNews = Extensions::isEnabled($app->settings(), 'news');
        $convert = function (array $p) use (&$convert, $pages, $url, $app, $withNews): ?array {
            $children = array_values(array_filter(array_map($convert, $p['children'] ?? [])));
            $extra = array_intersect_key($p, ['icon' => 1, 'description' => 1]); // icon and description go along unchanged
            if (str_starts_with((string) ($extra['icon'] ?? ''), 'media/')) {
                // an SVG from Media: its address on the site, or nothing once the file is gone
                $extra['icon'] = self::isMediaIcon($extra['icon']) && is_file(TALEA_ROOT . '/' . $extra['icon']) ? $app->url($extra['icon']) : '';
            }
            $item = match ($p['type']) {
                'page' => isset($pages[$p['page_id']])
                    ? ['text' => $p['text'] !== '' ? $p['text'] : $pages[$p['page_id']]['title'], 'url' => $url($pages[$p['page_id']]), 'new_window' => false, 'children' => $children]
                    : null,
                'news' => !$withNews ? null : ['text' => $p['text'] !== '' ? $p['text'] : t('News'), 'url' => $app->url('news'), 'new_window' => false, 'children' => $children, 'news' => true],
                'link' => ['text' => $p['text'], 'url' => str_starts_with($p['url'], '/') ? $app->url($p['url']) : $p['url'], 'new_window' => $p['new_window'], 'children' => $children],
                'group' => $children === [] ? null : ['text' => $p['text'], 'url' => '', 'new_window' => false, 'children' => $children],
                default => null,
            };

            return $item === null ? null : $item + $extra;
        };

        return array_values(array_filter(array_map($convert, $saved)));
    }

    /**
     * May the icon be this SVG from Media? Only a path under media/: the file was cleaned at upload (Svg::sanitize) and is shown
     * as an <img>, so it never runs anything. Whether it exists is asked when the menu is shown (items()), so a site import can
     * bring the menu before its files. The built-in set (Builder\Icons) stays inline.
     */
    public static function isMediaIcon(string $icon): bool
    {
        return preg_match('#^media/[A-Za-z0-9_./-]{1,200}\.svg$#D', $icon) === 1 && !str_contains($icon, '..');
    }

    /**
     * List of <li> (without the wrapping <ul>) for the template and the Navigation element. An item with a submenu has the
     * class "submenu" and a nested <ul>; the active link gets aria-current, its parent item the class "active". An icon is an
     * inline SVG (class menu-icon) before the label, an SVG from Media an <img> with the same class. A group inside a submenu with items of its own is a column (class
     * menu-column): a heading (menu-heading) and its list.
     *
     * @param list<array<string, mixed>> $items from items()
     * @param string $path  path of the displayed page (e.g. /web/en/sluzby)
     * @param string $root  URL of the home page ($app->url('')) – the home page is active only on an exact match
     * @param bool   $mega  the submenu is a mega menu panel: submenu items show their description (menu-description) under the label
     */
    public static function html(array $items, string $path, string $root, bool $mega = false): string
    {
        $active = function (string $url) use ($path, $root): bool {
            // a link with a fragment (/#products, /services#prices) points into a page, it is never the current page itself
            if ($url === '' || preg_match('#^[a-z]+:|\##i', $url)) {
                return false;
            }
            $target = rtrim((string) parse_url($url, PHP_URL_PATH), '/');

            return $target === rtrim($path, '/') || ($target !== rtrim($root, '/') && $target !== '' && str_starts_with($path, $target . '/'));
        };
        $li = function (array $p, int $depth) use (&$li, $active, $mega): string {
            $icon = match (true) {
                ($p['icon'] ?? '') === '' => '',
                str_contains((string) $p['icon'], '/') => '<img class="menu-icon" src="' . e((string) $p['icon']) . '" alt="" width="20" height="20">', // an SVG from Media (its address from items())
                default => Icons::svg((string) $p['icon'], 'menu-icon'),
            };
            if ($p['children'] !== [] && $depth === 1 && $p['url'] === '') {
                // a group inside a submenu: a heading with its items under it – a column of the mega menu, a labelled part of a plain submenu
                return '<li class="menu-column"><span class="menu-heading">' . $icon . e($p['text']) . '</span><ul>' . implode('', array_map(fn (array $d): string => $li($d, 2), $p['children'])) . '</ul></li>';
            }
            $label = $icon . e($p['text']) . ($mega && $depth > 0 && ($p['description'] ?? '') !== '' ? '<small class="menu-description">' . e((string) $p['description']) . '</small>' : '');
            $isEnabled = $active($p['url']);
            $link = $p['url'] === ''
                ? '<button type="button" class="menu-group">' . $label . '</button>' // a group without a link: the button can be focused with the keyboard and opens the submenu
                : '<a href="' . e($p['url']) . '"' . ($isEnabled ? ' aria-current="page"' : '') . ($p['new_window'] ? ' target="_blank" rel="noopener"' : '') . '>' . $label . '</a>';
            if ($p['children'] === []) {
                return '<li>' . $link . '</li>';
            }
            $inner = implode('', array_map(fn (array $d): string => $li($d, $depth + 1), $p['children']));
            $branch = str_contains($inner, 'aria-current');

            return '<li class="submenu' . ($branch ? ' active' : '') . '">' . $link . '<ul>' . $inner . '</ul></li>';
        };

        return implode('', array_map(fn (array $p): string => $li($p, 0), $items));
    }

    /**
     * Adding a page to the menu from its form (checkbox "v navigaci", in navigation): in automatic mode the v_menu column is
     * enough, in a saved menu the page is added at the end or removed (its submenu moves one level up).
     */
    public static function setPage(Db $db, int $ids, string $language, bool $inMenu): void
    {
        $items = self::load($db, 'main', $language);
        if ($items === null) {
            return;
        }
        $isEnabled = false;
        // the page at any level (a submenu, a column of a group); the items under a removed page move one level up
        $strip = function (array $items) use (&$strip, &$isEnabled, $ids, $inMenu): array {
            $out = [];
            foreach ($items as $p) {
                if (isset($p['children'])) {
                    $p['children'] = $strip($p['children']);
                }
                if ($p['type'] === 'page' && $p['page_id'] === $ids) {
                    $isEnabled = true;
                    if (!$inMenu) {
                        array_push($out, ...($p['children'] ?? []));
                        continue;
                    }
                }
                $out[] = $p;
            }

            return $out;
        };
        $without = $strip($items);
        if ($inMenu && !$isEnabled) {
            $without[] = ['type' => 'page', 'page_id' => $ids, 'text' => ''];
        }
        if ($inMenu !== $isEnabled || !$inMenu) {
            self::save($db, 'main', $language, $without);
        }
    }

    /**
     * Is the page in the saved main menu – as a page, or as a link to its URL (/services, /de/leistungen)?
     * null = the menu is automatic (the in_menu column applies).
     */
    public static function hasPage(Db $db, int $ids, string $language, ?string $seo = null): ?bool
    {
        $items = self::load($db, 'main', $language);
        if ($items === null) {
            return null;
        }
        $seo ??= (string) $db->value('SELECT slug FROM {pages} WHERE page_id = ?', [$ids]);
        $path = '/' . ($language !== '' ? $language . '/' : '') . $seo;
        foreach (self::flatten($items) as $x) {
            if (($x['type'] === 'page' && $x['page_id'] === $ids) || ($x['type'] === 'link' && $seo !== '' && rtrim((string) $x['url'], '/') === $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Preloads every saved main menu in one query for checking many pages (Pages list, Website mode) without a query per row.
     * Returns `(int $pageId, string $language, string $slug): ?bool` with the same semantics as hasPage(), including draft
     * menus of an active Look.
     *
     * @return \Closure(int, string, string): ?bool
     */
    public static function mainMenuLookup(Db $db): \Closure
    {
        $raw = [];
        foreach ($db->all("SELECT language, items FROM {menus} WHERE location = 'main'") as $row) {
            $raw[(string) $row['language']] = (string) $row['items'];
        }
        /** @var array<string, array{pages: array<int, true>, urls: array<string, true>}|null> */
        $index = [];

        return static function (int $pageId, string $language, string $slug) use ($raw, &$index): ?bool {
            if (!array_key_exists($language, $index)) {
                [$inDraft, $draftItems] = Look::activeMenu('main', $language);
                $items = match (true) {
                    $inDraft => $draftItems === null ? null : self::sanitize($draftItems),
                    array_key_exists($language, $raw) => self::sanitize(json_decode($raw[$language], true)),
                    default => null,
                };
                if ($items === null) {
                    $index[$language] = null;
                } else {
                    $pages = [];
                    $urls = [];
                    foreach (self::flatten($items) as $item) {
                        if ($item['type'] === 'page') {
                            $pages[(int) $item['page_id']] = true;
                        } elseif ($item['type'] === 'link') {
                            $urls[rtrim((string) $item['url'], '/')] = true;
                        }
                    }
                    $index[$language] = ['pages' => $pages, 'urls' => $urls];
                }
            }
            $entry = $index[$language];
            if ($entry === null) {
                return null;
            }
            if (isset($entry['pages'][$pageId])) {
                return true;
            }

            return $slug !== '' && isset($entry['urls']['/' . ($language !== '' ? $language . '/' : '') . $slug]);
        };
    }

    /**
     * All items of a menu at every level (submenus and group columns) in order.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public static function flatten(array $items): array
    {
        $out = [];
        foreach ($items as $p) {
            $out[] = $p;
            array_push($out, ...self::flatten(is_array($p['children'] ?? null) ? $p['children'] : []));
        }

        return $out;
    }
}
