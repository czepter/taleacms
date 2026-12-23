<?php

declare(strict_types=1);

namespace Talea\Builder;

use Talea\Admin\Modules\Redirects;
use Talea\Core\App;
use Talea\Core\Calendar;
use Talea\Core\Db;
use Talea\Core\Documents;
use Talea\Core\Events;
use Talea\Core\Language;
use Talea\Core\LinkHealing;
use Talea\Core\RedirectRules;
use Talea\Core\Sites;
use Talea\Core\Slug;

/**
 * The one way the address of an existing collection or item changes (admin and MCP). Everything that names the old slug follows
 * it, and what visitors could see at the old address redirects. Something that was not public never gets a redirect or a healed
 * link: that would tell its new address.
 */
final class CollectionAddresses
{
    /** Elements whose `collection` is the slug of the collection they show. */
    private const array SHOWING = ['collection_list', 'store_locator'];

    /**
     * @param array<string, mixed> $previous the collection before (Collections::byId)
     * @param array<string, mixed> $changes columns to write
     */
    public static function saveCollection(App $app, array $previous, array $changes): void
    {
        self::atOnce($app->db(), function (Db $db) use ($app, $previous, $changes): void {
            $db->update('collections', $changes, ['collection_id' => $previous['collection_id']]);
            if (isset($changes['slug']) && $changes['slug'] !== $previous['slug']) {
                self::collectionMoved($app, $previous, $changes);
                Collections::forgetLinked();
            }
        });
    }

    /**
     * @param array<string, mixed> $collection of the item (Collections::byId)
     * @param array<string, mixed> $previous the item's row before
     * @param array<string, mixed> $changes columns to write
     */
    public static function saveItem(App $app, array $collection, array $previous, array $changes): void
    {
        self::atOnce($app->db(), function (Db $db) use ($collection, $previous, $changes): void {
            $db->update('collection_items', $changes, ['item_id' => $previous['item_id']]);
            $slug = (string) ($changes['slug'] ?? $previous['slug']);
            $language = (string) ($changes['language'] ?? $previous['language']);
            if ($slug === $previous['slug'] && $language === $previous['language']) {
                return;
            }
            if ($slug !== $previous['slug']) {
                self::followItem($db, (string) $collection['slug'], (string) $previous['slug'], $slug);
            }
            $wasPublic = $collection['detail'] && $previous['visible'] && ($previous['deleted_at'] ?? null) === null;
            if ($wasPublic && ($changes['visible'] ?? $previous['visible'])) {
                self::redirectItem($db, $collection, $collection['slug'] . '/' . $previous['slug'], (string) $previous['language'], $collection['slug'] . '/' . $slug, $language, true);
            }
            Collections::forgetLinked();
        });
    }

    /** @param \Closure(Db): void $write */
    private static function atOnce(Db $db, \Closure $write): void
    {
        $db->pdo()->inTransaction() ? $write($db) : $db->transaction($write);
    }

    /** The redirects of one item: its page, and the stable addresses of its file or calendar entry. @param array<string, mixed> $collection */
    private static function redirectItem(Db $db, array $collection, string $from, string $fromLanguage, string $to, string $toLanguage, bool $heal): void
    {
        $from = Slug::redirectPath($from, $fromLanguage);
        $to = Slug::redirectPath($to, $toLanguage);
        if (Redirects::leadsToContent($db, $from, true)) {
            return; // another item or a page answers the old address now
        }
        $endings = [''];
        if (Documents::fileField($collection) !== null) {
            $endings[] = '/latest';
        }
        if (Calendar::fields($collection) !== null) {
            $endings[] = '.ics';
        }
        foreach ($endings as $ending) {
            Redirects::moved($db, $from . $ending, $to . $ending, $heal);
        }
    }

    /** Values of "item of another collection" fields and the list filters on them follow a renamed item. */
    private static function followItem(Db $db, string $slug, string $old, string $new): void
    {
        // a value of a linking item in language L means the item in L or in the default language (Collections::linked)
        $still = array_column($db->all('SELECT DISTINCT i.language FROM {collection_items} i JOIN {collections} c ON c.collection_id = i.collection_id WHERE c.slug = ? AND i.slug = ? AND i.deleted_at IS NULL', [$slug, $old]), 'language');
        $follows = fn (string $language): bool => array_intersect($still, ['', $language]) === [];
        $filters = []; // "linking collection/field"
        foreach (Collections::all($db) as $linking) {
            $keys = array_column(array_filter($linking['fields'], fn (array $f): bool => $f['type'] === 'item' && ($f['collection'] ?? '') === $slug), 'key');
            if ($keys === []) {
                continue;
            }
            foreach ($keys as $key) {
                $filters[] = $linking['slug'] . '/' . $key;
            }
            foreach ($db->all('SELECT item_id, language, data FROM {collection_items} WHERE collection_id = ?', [$linking['collection_id']]) as $item) {
                $data = json_decode((string) $item['data'], true) ?: [];
                $changed = $data;
                foreach ($keys as $key) {
                    if (($changed[$key] ?? null) === $old && $follows((string) $item['language'])) {
                        $changed[$key] = $new;
                    }
                }
                if ($changed !== $data) {
                    $db->update('collection_items', ['data' => (string) json_encode($changed, JSON_UNESCAPED_UNICODE)], ['item_id' => $item['item_id']]);
                }
            }
        }
        if ($filters === []) {
            return;
        }
        LinkHealing::inBuilds($db, $old, function (array $node, string $language) use ($filters, $follows, $old, $new): array {
            $content = $node['content'];
            if ($node['type'] === 'collection_list' && ($content['filter_value'] ?? null) === $old
                && in_array(($content['collection'] ?? '') . '/' . ($content['filter_field'] ?? ''), $filters, true) && $follows($language)) {
                $node['content']['filter_value'] = $new;
            }

            return $node;
        });
    }

    /** @param array<string, mixed> $previous @param array<string, mixed> $changes */
    private static function collectionMoved(App $app, array $previous, array $changes): void
    {
        $db = $app->db();
        $old = (string) $previous['slug'];
        $new = (string) $changes['slug'];
        self::rename($app, $previous, $old, $new);
        if (!$previous['detail'] || !($changes['detail'] ?? $previous['detail'])) {
            return;
        }
        $items = $db->all('SELECT slug, language, visible FROM {collection_items} WHERE collection_id = ? AND deleted_at IS NULL', [$previous['collection_id']]);
        $visible = array_filter($items, fn (array $i): bool => (bool) $i['visible']);
        if ($visible === []) {
            return;
        }
        $collection = ['fields' => isset($changes['fields']) ? (json_decode((string) $changes['fields'], true) ?: []) : $previous['fields']] + $previous;
        self::healLinks($db, $items, $old, $new);
        $wasBack = self::retarget($db, $old, $new);

        if ($db->value('SELECT 1 FROM {redirects} WHERE from_path = ?', [$old . '/']) === null) {
            // one rule answers every item and every language version (Front\Kernel also tries a path without its language prefix)
            $db->insert('redirects', ['from_path' => $old . '/', 'to_path' => $new . '/', 'match_type' => 'starts', 'type' => 301, 'active' => true, 'created_at' => date('Y-m-d H:i:s')]);
        } else {
            foreach ($visible as $item) {
                self::redirectItem($db, $collection, $old . '/' . $item['slug'], (string) $item['language'], $new . '/' . $item['slug'], (string) $item['language'], false);
            }
        }
        if (Calendar::fields($collection) !== null) {
            foreach (array_unique(['', ...array_column($visible, 'language')]) as $language) {
                Redirects::moved($db, Slug::redirectPath($old . '.ics', (string) $language), Slug::redirectPath($new . '.ics', (string) $language), false);
            }
        }
        if ($wasBack) {
            self::siblings($db, $old, $new);
        }
    }

    /** Everything that names the collection by its slug, public or not. History (revisions, look versions) stays as it was. @param array<string, mixed> $previous */
    private static function rename(App $app, array $previous, string $old, string $new): void
    {
        $db = $app->db();
        // a form may name its destination by public id, which survives the next rename and an undo (forms are not journaled)
        $publicId = (string) $previous['public_id'];
        LinkHealing::inBuilds($db, $old, function (array $node) use ($old, $new, $publicId): array {
            if (($node['content']['collection'] ?? null) === $old) {
                if (in_array($node['type'], self::SHOWING, true)) {
                    $node['content']['collection'] = $new;
                } elseif ($node['type'] === 'form') {
                    $node['content']['collection'] = $publicId;
                }
            }

            return $node;
        });
        foreach (Collections::all($db) as $linking) {
            $fields = array_map(fn (array $f): array => $f['type'] === 'item' && ($f['collection'] ?? '') === $old ? array_replace($f, ['collection' => $new]) : $f, $linking['fields']);
            if ($fields !== $linking['fields']) {
                $db->update('collections', ['fields' => (string) json_encode($fields, JSON_UNESCAPED_UNICODE)], ['collection_id' => $linking['collection_id']]);
            }
        }
        $renamed = fn (array $slugs): array => array_map(fn (mixed $s): mixed => $s === $old ? $new : $s, $slugs);
        foreach ($db->all('SELECT popup_id, rules FROM {popups}') as $popup) {
            $rules = json_decode((string) $popup['rules'], true);
            if (is_array($rules['collections'] ?? null) && in_array($old, $rules['collections'], true)) {
                $rules['collections'] = $renamed($rules['collections']);
                $db->update('popups', ['rules' => (string) json_encode($rules, JSON_UNESCAPED_UNICODE)], ['popup_id' => $popup['popup_id']]);
            }
        }
        $screen = array_map('trim', explode(',', $app->settings()->get('screen_collections')));
        if (in_array($old, $screen, true)) {
            $app->settings()->set('screen_collections', implode(',', $renamed($screen)));
        }
    }

    /**
     * Links to the item pages, in one pass over the content: /old/<item>, in a language version /<language>/old/<item>.
     *
     * @param list<array<string, mixed>> $items of the collection
     */
    private static function healLinks(Db $db, array $items, string $old, string $new): void
    {
        $known = [];
        foreach ($items as $item) {
            $known[$item['language'] . '/' . $item['slug']] = true;
        }
        // a page of its own at old/<item> keeps its links
        foreach ($db->all('SELECT slug, language FROM {pages} WHERE slug LIKE ? AND visible = TRUE AND deleted_at IS NULL', [$old . '/%']) as $page) {
            unset($known[$page['language'] . '/' . substr((string) $page['slug'], strlen($old) + 1)]);
        }
        $origin = rtrim((string) ($db->value("SELECT value FROM {settings} WHERE name = 'site_url'") ?? ''), '/');
        $pattern = '#^/((?:' . Language::TAG . ')/)?' . preg_quote($old, '#') . '/([a-z0-9-]+)((?:/latest|\.ics|\.md|\.html)?/?(?:[?\#].*)?)$#sD';
        $changed = LinkHealing::replace($db, $old, function (string $url) use ($origin, $pattern, $known, $new): ?string {
            $host = $origin !== '' && str_starts_with($url, $origin . '/') ? $origin : '';
            if (preg_match($pattern, substr($url, strlen($host)), $m) !== 1 || !isset($known[rtrim($m[1], '/') . '/' . $m[2]])) {
                return null;
            }

            return $host . '/' . $m[1] . $new . '/' . $m[2] . $m[3];
        });
        if ($changed > 0) {
            Events::record($db, 'links.healed', 'info', t('Links to /%s now lead to %s (%d places).', $old, $new, $changed), ['from' => $old, 'to' => $new, 'count' => $changed]);
        }
    }

    /**
     * Redirects that lead into the collection point at its new address, so there are no chains; one that would point at itself
     * goes. True when that was the rule new/ -> old/: the collection is back at an earlier address.
     */
    private static function retarget(Db $db, string $old, string $new): bool
    {
        $wasBack = false;
        $pattern = '#^((?:(?:' . Language::TAG . ')/)?)' . preg_quote($old, '#') . '/(.*)$#sD';
        foreach ($db->all("SELECT * FROM {redirects} WHERE match_type <> 'regex' AND to_path LIKE ?", ['%' . $old . '/%']) as $row) {
            if (preg_match($pattern, (string) $row['to_path'], $m) !== 1) {
                continue;
            }
            $to = $m[1] . $new . '/' . $m[2];
            if (mb_strlen($to) > 255) {
                continue; // longer than the column: the rule stays and leads on in one more step
            }
            if ($to === $row['from_path']) {
                $db->delete('redirects', ['redirect_id' => $row['redirect_id']]);
                $wasBack = $wasBack || ($row['match_type'] === 'starts' && $to === $new . '/');
            } elseif ($row['match_type'] === 'exact' || (int) $row['type'] >= 400 || RedirectRules::validate((string) $row['from_path'], $to, (string) $row['match_type'], (int) $row['type']) === null) {
                $db->update('redirects', ['to_path' => $to], ['redirect_id' => $row['redirect_id']]);
            }
        }

        return $wasBack;
    }

    /** Back at an earlier address: what redirected from old/<x> (an item renamed meanwhile) also has to answer at new/<x>. */
    private static function siblings(Db $db, string $old, string $new): void
    {
        $pattern = '#^((?:(?:' . Language::TAG . ')/)?)' . preg_quote($old, '#') . '/(.+)$#sD';
        foreach ($db->all("SELECT * FROM {redirects} WHERE match_type = 'exact' AND from_path LIKE ?", ['%' . $old . '/%']) as $row) {
            if (preg_match($pattern, (string) $row['from_path'], $m) !== 1) {
                continue;
            }
            $from = $m[1] . $new . '/' . $m[2];
            if ($from !== $row['to_path'] && mb_strlen($from) <= 255 && !Redirects::leadsToContent($db, $from, true)
                && $db->value('SELECT 1 FROM {redirects} WHERE from_path = ?', [$from]) === null) {
                $db->insert('redirects', ['from_path' => $from, 'to_path' => $row['to_path'], 'match_type' => 'exact', 'type' => $row['type'], 'active' => (bool) $row['active'], 'created_at' => date('Y-m-d H:i:s')]);
            }
        }
    }
}
