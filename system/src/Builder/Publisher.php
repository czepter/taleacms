<?php

declare(strict_types=1);

namespace Talea\Builder;

use Talea\Core\App;
use Talea\Core\Db;

/**
 * Publishing a build draft (page, site part, collection, component, popup or form) – from the editor and from MCP. The previous published version goes to the history
 * (tl_build_revisions, the last 20 for each target), the site cache is cleared.
 */
final class Publisher
{
    public const int VERSIONS_KEPT = 20;

    /**
     * Page: the content without the layout is saved into the text – search, llms.txt, the API and the return to text draw on it. A build
     * whose elements are hidden by conditions saves an empty text too (everything it said was for a condition), not the earlier one.
     */
    public static function page(App $app, array $page): void
    {
        $new = FormRecords::adopt($app, 'page:' . (int) $page['page_id'], 'page:' . (int) $page['page_id'], $page['build_draft'] ?? $page['build']);
        self::version($app, ['page_id' => $page['page_id']], $page['build'], $new, $page['updated_at'] ?? null);
        $text = Build::asText(Build::fromJson($new) ?? []);
        $app->db()->update('pages', ['build' => $new, 'build_draft' => null, 'updated_at' => date('Y-m-d H:i:s')] + ($text !== '' || str_contains($new, '"conditions"') ? ['text' => $text] : []), ['page_id' => $page['page_id']]);
        \Talea\Core\SeoScore::refresh($app, 'page', (int) $page['page_id']);
        \Talea\Core\Search::indexPage($app->db(), (int) $page['page_id']); // found at once, not after the next fill
        \Talea\Front\Cache::clear();
    }

    public static function part(App $app, array $row): void
    {
        $variant = (string) ($row['variant'] ?? '');
        $source = 'part:' . $row['type'] . ':' . $row['language'] . ($variant !== '' ? ':' . $variant : '');
        $new = FormRecords::adopt($app, $source, $source, $row['build_draft'] ?? $row['build']);
        self::version($app, ['part' => SiteParts::versionKey($row['type'], $row['language'], $variant)], $row['build'], $new, $row['updated_at'] ?? null);
        $app->db()->update('site_parts', ['build' => $new, 'build_draft' => null, 'updated_at' => date('Y-m-d H:i:s')], ['type' => $row['type'], 'language' => $row['language'], 'variant' => $variant]);
        \Talea\Front\Cache::clear();
        if (in_array($row['type'], ['header', 'footer'], true)) {
            \Talea\Core\LookFamily::push($app->db(), $app->settings(), $app->auth()->user()['user_id'] ?? null); // a look family's children take the new header or footer
        }
    }

    /**
     * Item template of a collection in the language from Collections::inLanguage (versions under the key „collection:<idk>“,
     * for another language „collection:<idk>:<jazyk>“).
     */
    public static function collection(App $app, array $collection): void
    {
        $new = FormRecords::adopt($app, Collections::templateKey($collection), 'collection:' . (int) $collection['collection_id'], $collection['build_draft'] ?? $collection['build']);
        self::version($app, ['part' => Collections::templateKey($collection)], $collection['build'], $new, $collection['updated_at'] ?? null);
        Collections::writeTemplate($app->db(), $collection, ['build' => $new, 'build_draft' => null, 'updated_at' => date('Y-m-d H:i:s')]);
        \Talea\Front\Cache::clear();
    }

    /** Popup (versions under the key „popup:<idpp>“). */
    public static function popup(App $app, array $popup): void
    {
        $new = FormRecords::adopt($app, 'popup:' . (int) $popup['popup_id'], 'popup:' . (int) $popup['popup_id'], $popup['build_draft'] ?? $popup['build']);
        self::version($app, ['part' => 'popup:' . (int) $popup['popup_id']], $popup['build'], $new, $popup['updated_at'] ?? null);
        $app->db()->update('popups', ['build' => $new, 'build_draft' => null, 'updated_at' => date('Y-m-d H:i:s')], ['popup_id' => $popup['popup_id']]);
        \Talea\Front\Cache::clear();
    }

    /** Component (versions under the key „component:<idm>“) – the change shows on all pages where it is used. */
    public static function component(App $app, array $component): void
    {
        if (array_key_exists('site_id', $component) && $component['site_id'] === null && ($refusal = Components::formRefusal($component['build_draft'] ?? $component['build'])) !== null) {
            throw new \DomainException($refusal);
        }
        // a form inside a component sends as the page it is on: its enquiries are not reassigned here
        $new = FormRecords::adopt($app, 'component:' . (int) $component['component_id'], '', $component['build_draft'] ?? $component['build']);
        self::version($app, ['part' => 'component:' . (int) $component['component_id']], $component['build'], $new, $component['updated_at'] ?? null);
        $app->db()->update('components', ['build' => $new, 'build_draft' => null, 'updated_at' => date('Y-m-d H:i:s')], ['component_id' => $component['component_id']]);
        array_key_exists('site_id', $component) && $component['site_id'] === null ? \Talea\Front\Cache::clearAll() : \Talea\Front\Cache::clear(); // shared: every site shows it
    }

    /** Form (versions under the key „form:<id>“, docs/specs/form-builder.md) – the change shows wherever the form is placed. */
    public static function form(App $app, array $form): void
    {
        $definition = FormRecords::definitionBuild(Build::fromJson($form['build_draft'] ?? $form['build']));
        if (isset($definition['children'][0]['content'])) {
            // the fields without a technical name get one now and keep it (FormFieldNames::fromLabels)
            $definition['children'][0]['content'] = FormFieldNames::fromLabels($definition['children'][0]['content'], (array) (FormRecords::definition(Build::fromJson($form['build'] ?? null))['content'] ?? []));
        }
        $new = Build::toJson($definition);
        if (($refusal = FormRecords::destinationRefusal($app, $new)) !== null) {
            throw new \DomainException($refusal);
        }
        self::version($app, ['part' => 'form:' . (int) $form['form_id']], $form['build'], $new, $form['updated_at'] ?? null);
        $name = trim((string) (FormRecords::definition(Build::fromJson($new))['content']['name'] ?? ''));
        $app->db()->update('forms', ['build' => $new, 'build_draft' => null, 'updated_at' => date('Y-m-d H:i:s')] + ($name !== '' ? ['name' => mb_substr($name, 0, 120)] : []), ['form_id' => $form['form_id']]);
        FormRecords::forget();
        \Talea\Front\Cache::clear();
    }

    /** Saves the previous published version to the history. @param array{page_id?: int|string, part?: string} $target */
    public static function version(App $app, array $target, ?string $old, ?string $newVersion, ?string $date): void
    {
        // 2.8: every publishing is an event (who: a user id and whether it came through a Claude connection)
        \Talea\Core\Events::record($app->db(), 'build.published', 'info', t('Published: %s', isset($target['page_id']) ? 'page ' . (int) $target['page_id'] : (string) ($target['part'] ?? '')),
            $target + ['username' => $app->auth()->id() ?: null, 'claude' => $app->auth()->connection() !== null]);
        if ($old === null || $old === $newVersion) {
            return;
        }
        $db = $app->db();
        $db->insert('build_revisions', $target + ['created_at' => $date ?? date('Y-m-d H:i:s'), 'user_id' => $app->auth()->id() ?: null, 'build' => $old]);
        [$whereParts, $value] = self::whereClause($target);
        $boundary = $db->value('SELECT revision_id FROM {build_revisions} WHERE ' . $whereParts . ' ORDER BY revision_id DESC LIMIT 1 OFFSET ' . self::VERSIONS_KEPT, [$value]);
        if ($boundary !== null) {
            $db->run('DELETE FROM {build_revisions} WHERE ' . $whereParts . ' AND revision_id <= ?', [$value, $boundary]);
        }
    }

    /** @param array{page_id?: int|string, part?: string} $target @return list<array<string, mixed>> */
    public static function listAll(Db $db, array $target): array
    {
        [$whereParts, $value] = self::whereClause($target);

        return $db->all("SELECT r.revision_id, r.created_at, CASE WHEN u.name = '' OR u.name IS NULL THEN u.username ELSE u.name END AS user_name FROM {build_revisions} r LEFT JOIN {users} u ON u.user_id = r.user_id WHERE r." . $whereParts . ' ORDER BY r.revision_id DESC', [$value]);
    }

    /** @param array{page_id?: int|string, part?: string} $target */
    public static function load(Db $db, array $target, int $idr): ?string
    {
        [$whereParts, $value] = self::whereClause($target);
        $build = $db->value('SELECT build FROM {build_revisions} WHERE revision_id = ? AND ' . $whereParts, [$idr, $value]);

        return $build === null ? null : (string) $build;
    }

    /**
     * What changed since an older version: its content against $current (the draft or the published build), compared as text –
     * layout, styles and images are not compared. Null when the version does not exist.
     *
     * @param array{page_id?: int|string, part?: string} $target
     * @return array{html:string, added:int, deleted:int}|null
     */
    public static function compare(Db $db, array $target, int $idr, ?string $current): ?array
    {
        $old = self::load($db, $target, $idr);

        return $old === null ? null : \Talea\Core\Diff::html(Build::asText(Build::fromJson($old) ?? []), Build::asText(Build::fromJson($current) ?? []));
    }

    /** @return array{0: string, 1: int|string} */
    private static function whereClause(array $target): array
    {
        return isset($target['page_id']) ? ['page_id = ?', (int) $target['page_id']] : ['part = ?', (string) $target['part']];
    }
}
