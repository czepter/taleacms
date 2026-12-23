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

    public const int TEXT_VERSIONS_KEPT = 30;

    /**
     * Root key of a page draft that only came into being by opening the builder: "<page public id>:<hash of title and text>:<hash
     * of the elements>". Build::sanitize() drops it, so every save by the editor or MCP removes it.
     */
    private const string OPENED = 'from_text';

    /** The draft made when a text page is opened in the builder, marked as untouched. @param array<string, mixed> $page */
    public static function openedDraft(array $page): string
    {
        $build = Build::fromText((string) $page['title'], (string) $page['text']);

        return Build::toJson($build + [self::OPENED => $page['public_id'] . ':' . self::textHash($page) . ':' . self::elementsHash($build)]);
    }

    /**
     * Nobody has touched the draft since it was made by opening this page: the marker is this page's (a copy carries it to another
     * one) and the elements are still the same (code that changes a draft in place does not renew it).
     *
     * @param array<string, mixed> $page
     */
    public static function untouched(array $page): bool
    {
        $build = Build::fromJson($page['build_draft'] ?? null);
        $mark = explode(':', (string) ($build[self::OPENED] ?? ''));

        return count($mark) === 3 && $mark[0] === ($page['public_id'] ?? null) && $mark[2] === self::elementsHash($build);
    }

    /**
     * The draft of a page as its current content: an untouched draft of a text the page no longer has (or of its old title) is made
     * again from the present one; any other draft is returned as it is. Writes nothing.
     *
     * @param array<string, mixed> $page
     */
    public static function currentDraft(array $page): ?string
    {
        $draft = $page['build_draft'] ?? null;
        if (($page['build'] ?? null) !== null || !self::untouched($page)
            || explode(':', (string) Build::fromJson($draft)[self::OPENED])[1] === self::textHash($page)) {
            return $draft;
        }

        return self::openedDraft($page);
    }

    /**
     * currentDraft() written to the database, wherever the draft is taken up to be edited or published.
     *
     * @param array<string, mixed> $page full row of the page
     * @return array<string, mixed> the row with the draft that is in the database now
     */
    public static function followText(Db $db, array $page): array
    {
        $draft = self::currentDraft($page);
        if ($draft === ($page['build_draft'] ?? null)) {
            return $page;
        }
        // only over the draft that was judged: somebody may be saving right now
        $db->update('pages', ['build_draft' => $draft], ['page_id' => $page['page_id'], 'build_draft' => $page['build_draft']]);

        return ['build_draft' => $db->value('SELECT build_draft FROM {pages} WHERE page_id = ?', [$page['page_id']])] + $page;
    }

    /** A draft or build without the marker of openedDraft(). */
    public static function withoutMarker(?string $json): ?string
    {
        $build = Build::fromJson($json);
        if (!isset($build[self::OPENED])) {
            return $json;
        }
        unset($build[self::OPENED]);

        return Build::toJson($build);
    }

    /** @param array<string, mixed> $page */
    private static function textHash(array $page): string
    {
        return hash('sha256', $page['title'] . "\0" . $page['text']);
    }

    /** @param array<string, mixed> $build */
    private static function elementsHash(array $build): string
    {
        return hash('sha256', Build::toJson($build['children'] ?? []));
    }

    /** The previous form of a page's title and text to the history (the last 30 versions). User 0 = nobody signed in. */
    public static function textVersion(Db $db, int $pageId, int $userId, string $title, string $text): void
    {
        $db->insert('page_revisions', ['page_id' => $pageId, 'created_at' => date('Y-m-d H:i:s'), 'user_id' => $userId ?: null, 'title' => $title, 'text' => $text]);
        // not one statement with a subquery: the Claude session journal can follow only this form (Core\AgentJournal)
        $boundary = $db->value('SELECT revision_id FROM {page_revisions} WHERE page_id = ? ORDER BY revision_id DESC LIMIT 1 OFFSET ' . self::TEXT_VERSIONS_KEPT, [$pageId]);
        if ($boundary !== null) {
            $db->run('DELETE FROM {page_revisions} WHERE page_id = ? AND revision_id <= ?', [$pageId, $boundary]);
        }
    }

    /**
     * Page: the content without the layout is saved into the text – search, llms.txt, the API and the return to text draw on it. A build
     * whose elements are hidden by conditions saves an empty text too (everything it said was for a condition), not the earlier one.
     */
    public static function page(App $app, array $page): void
    {
        $new = (string) self::withoutMarker(FormRecords::adopt($app, 'page:' . (int) $page['page_id'], 'page:' . (int) $page['page_id'], $page['build_draft'] ?? $page['build']));
        self::version($app, ['page_id' => $page['page_id']], $page['build'], $new, $page['updated_at'] ?? null);
        $text = Build::asText(Build::fromJson($new) ?? []);
        $replaces = $text !== '' || str_contains($new, '"conditions"');
        // the row as it is now ($page may carry another draft): a text that is not just the one of the previous build is kept
        $stored = $app->db()->one('SELECT title, text, build FROM {pages} WHERE page_id = ?', [$page['page_id']]);
        if ($replaces && $stored !== null && trim((string) $stored['text']) !== '' && $stored['text'] !== $text
            && $stored['text'] !== Build::asText(Build::fromJson($stored['build']) ?? [])) {
            self::textVersion($app->db(), (int) $page['page_id'], $app->auth()->id(), (string) $stored['title'], (string) $stored['text']);
        }
        $app->db()->update('pages', ['build' => $new, 'build_draft' => null, 'updated_at' => date('Y-m-d H:i:s')] + ($replaces ? ['text' => $text] : []), ['page_id' => $page['page_id']]);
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
        if ($old !== null && $old !== $newVersion) {
            self::keepBuild($app, $target, $old, $date);
        }
    }

    /** A build that is about to be replaced or dropped goes to the history. @param array{page_id?: int|string, part?: string} $target */
    public static function keepBuild(App $app, array $target, string $old, ?string $date = null): void
    {
        $old = (string) self::withoutMarker($old);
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
