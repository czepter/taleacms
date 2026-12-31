<?php

declare(strict_types=1);

namespace Talea\Admin\Modules;

use Talea\Admin\Module;
use Talea\Admin\BuilderActions;
use Talea\Core\Language;
use Talea\Core\Response;
use Talea\Core\Sites;
use Talea\Builder\Components as KomponentyStavby;
use Talea\Builder\Publisher;
use Talea\Builder\Build;

/**
 * Components – reusable blocks (service card, contact block, call to action…). They are created in the builder with the
 * button "Save as component" or here; they are edited in the builder and a change shows
 * everywhere they are used.
 */
final class Components extends Module
{
    use BuilderActions {
        actionBuilder as protected openBuilder;
    }

    public const string IDENT = 'components';
    public const string NAME = 'Components';
    public const string GROUP = 'Website';
    public const string ICON = 'component';
    public const bool ADMIN_ONLY = true;
    public const string TABLE = 'components';

    protected function actionList(): Response
    {
        $components = array_map(static function (array $r): array {
            $r['properties'] = json_decode((string) $r['properties'], true) ?: [];

            return $r;
        }, $this->db->all('SELECT component_id, public_id, site_id, name, properties, CASE WHEN build IS NOT NULL THEN 1 END AS build, CASE WHEN build_draft IS NOT NULL THEN 1 END AS build_draft FROM {components} WHERE ' . Sites::visible($this->db) . ' ORDER BY name'));
        $usages = $components !== [] ? $this->allUsages() : [];
        foreach ($components as &$k) {
            $k['places'] = $usages[(int) $k['component_id']] ?? [];
            $k['usage'] = count($k['places']);
        }
        unset($k);
        // tabs (docs/specs/admin-lists.md): unpublished changes and components nothing uses
        $changed = fn (array $k): bool => $k['build_draft'] !== null && $k['build'] !== null;
        $counts = ['total' => count($components), 'changes' => count(array_filter($components, $changed)), 'unused' => count(array_filter($components, fn (array $k): bool => $k['usage'] === 0))];
        $status = in_array($this->request->get('status'), ['changes', 'unused'], true) ? $this->request->get('status') : '';
        if ($status !== '') {
            $components = array_values(array_filter($components, $status === 'changes' ? $changed : fn (array $k): bool => $k['usage'] === 0));
        }

        return $this->view('list', 'Components', ['components' => $components, 'counts' => $counts, 'status' => $status]);
    }

    protected function actionNew(): Response
    {
        return $this->view('form', 'New component', ['k' => ['component_id' => 0, 'public_id' => '', 'name' => '', 'properties' => []]]);
    }

    protected function actionEdit(): Response
    {
        $k = KomponentyStavby::byId($this->db, $this->idParam());

        return $k === null ? $this->error('The component does not exist.', 404) : $this->view('form', $k['name'], ['k' => $k]);
    }

    protected function actionSave(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back();
        }
        if (($refusal = $this->refuseUnknownId('component_id', 'The component does not exist.')) !== null) {
            return $refusal;
        }
        $id = $this->idParam('component_id');
        $name = mb_substr(trim($this->request->post('name')), 0, 100);
        if ($name === '') {
            return $this->back('The component needs a name.', $id > 0 ? 'edit' : 'new', $id > 0 ? ['id' => $this->publicId($id)] : [], 'error');
        }
        $data = ['name' => $name, 'properties' => (string) json_encode(KomponentyStavby::sanitizeProperties(is_array($_POST['properties'] ?? null) ? $_POST['properties'] : []), JSON_UNESCAPED_UNICODE), 'updated_at' => date('Y-m-d H:i:s')];
        // "Share with all sites" is offered only with several sites, and a shared component stays shared (the box is then disabled)
        $shared = Sites::enabled() && $this->request->post('shared') === '1' ? true : null;
        $before = $id > 0 ? KomponentyStavby::byId($this->db, $id) : null;
        if ($id > 0 && $before === null) {
            return $this->error('The component does not exist.', 404); // also another site's own component
        }
        if ($shared === true && $before !== null && !KomponentyStavby::isShared($before) && ($refusal = KomponentyStavby::formRefusal($before['build'], $before['build_draft'])) !== null) {
            return $this->back($refusal, 'edit', ['id' => $this->publicId($id)], 'error');
        }
        if ($before !== null) {
            $this->db->update('components', $data, ['component_id' => $id]);
            if ($shared === true && !KomponentyStavby::isShared($before)) {
                KomponentyStavby::share($this->db, $id);
            }
        } else {
            $id = KomponentyStavby::create($this->db, $data + ['build_draft' => Build::toJson(['v' => Build::VERSION, 'children' => [Build::fresh('section')]])], $shared === true);
        }
        // a component that is or was shared shows on every site
        ($shared === true || ($before !== null && KomponentyStavby::isShared($before))) ? \Talea\Front\Cache::clearAll() : \Talea\Front\Cache::clear();

        return $this->back('The component was saved.');
    }

    protected function actionDelete(): Response
    {
        $k = $this->request->isPost() ? KomponentyStavby::byId($this->db, $this->idParam('component_id')) : null;
        if ($k !== null) {
            $this->db->delete('components', ['component_id' => (int) $k['component_id']]);
            KomponentyStavby::isShared($k) ? \Talea\Front\Cache::clearAll() : \Talea\Front\Cache::clear();
        }

        return $this->back('The component was deleted. Places where it was used will be empty.');
    }

    /** From the builder: the selected element becomes a component (JSON). The editor then replaces it with a use of the component. */
    protected function actionFromElement(): Response
    {
        $element = $this->request->isPost() ? json_decode((string) ($_POST['element'] ?? ''), true) : null;
        $name = mb_substr(trim($this->request->post('name')), 0, 100);
        if (!is_array($element) || $name === '') {
            return Response::json(['ok' => false, 'error' => t('Name or element is missing.')], 400);
        }
        [$build] = Build::sanitize(['v' => Build::VERSION, 'children' => [$element]], $this->app->auth()->canWriteCode());
        if ($build['children'] === []) {
            return Response::json(['ok' => false, 'error' => t('A component cannot be created from this element.')], 400);
        }
        $id = KomponentyStavby::create($this->db, ['name' => $name, 'properties' => '[]', 'build' => Build::toJson($build), 'updated_at' => date('Y-m-d H:i:s')]);

        return Response::json(['ok' => true, 'id' => $id, 'components' => self::listForEditor($this->db)]);
    }

    /** @return list<array{id: int, public_id: string, name: string, properties: list<array<string, mixed>>, outline: list<array{0: int, 1: string}>}> */
    public static function listForEditor(\Talea\Core\Db $db): array
    {
        // outline: the component's headings as [level, text] for the builder's heading check (image/builder/panels.js, check())
        $builds = KomponentyStavby::builds($db);

        return array_map(fn (array $k): array => ['id' => (int) $k['component_id'], 'public_id' => (string) $k['public_id'], 'name' => $k['name'], 'properties' => $k['properties'],
            'outline' => array_map(fn (array $n): array => [$n[1], $n[2]], \Talea\Builder\Check::outline($builds[(int) $k['component_id']] ?? [], $builds, null, [(int) $k['component_id']]))], KomponentyStavby::all($db));
    }

    /* ---------- editing in the builder ---------- */

    protected function actionBuilder(): Response
    {
        return $this->openBuilder();
    }

    protected function loadBuildTarget(): ?array
    {
        $k = KomponentyStavby::byId($this->db, $this->idParam('id', null, true));

        return $k === null ? null : [
            'row' => $k, 'build' => $k['build'], 'draft' => $k['build_draft'], 'language' => Language::defaults($this->app->settings()),
            'title' => t('Component: %s', $k['name']), 'revisions' => ['part' => 'component:' . (int) $k['component_id']], 'params' => ['id' => $k['public_id']],
        ];
    }

    protected function buildRefusal(array $target, ?string $json): ?string
    {
        return KomponentyStavby::isShared($target['row']) ? KomponentyStavby::formRefusal($json) : null;
    }

    protected function saveDraft(array $target, ?string $draft): void
    {
        $this->db->update('components', ['build_draft' => $draft], ['component_id' => $target['row']['component_id']]); // loadBuildTarget() found it among the visible ones
    }

    protected function publishTarget(array $target): void
    {
        Publisher::component($this->app, $target['row']);
    }

    protected function describeTarget(array $target): array
    {
        $k = $target['row'];
        $url = $this->app->url('_component/' . $k['public_id']);
        $back = $this->backToBuilder();
        // "Edit here" on a page's canvas: the canvas is that page, the chosen use shows the draft and the rest is dimmed (Front\Kernel)
        $page = $back !== null ? $this->db->byPublicId('pages', $this->request->get('page')) : null;
        $use = $this->request->get('use');
        $here = $page !== null && $page['deleted_at'] === null && preg_match('/^[a-z0-9]{3,16}$/', $use) === 1;

        return [
            'url' => $url . '?build=draft', 'visible' => true, 'parts' => false,
            'preview' => $here ? Pages::address($this->app, $page) . '?build=draft&editor=1&component=' . $k['public_id'] . '&use=' . $use : $url . '?build=draft&editor=1',
            'back' => $back ?? ['url' => $this->url(), 'text' => t('Components')], 'settings' => $this->url('edit', ['id' => $k['public_id']]),
            'context' => $back === null ? null : ['page' => $here ? (string) $page['title'] : null, 'places' => $this->usages((int) $k['component_id'])],
            // hint of the {{properties}} in the editor (the same as for a collection, only without built-in values)
            'collection' => ['slug' => '', 'name' => $k['name'], 'fields' => $k['properties'], 'detail' => false, 'builtin' => false, 'keys' => \Talea\Builder\Check::itemKeys($k['properties'], false)],
        ];
    }

    /**
     * Where the component is used (pages, site parts, collections, other components) – names for the list and the delete confirmation.
     *
     * @return list<string>
     */
    private function usages(int $idm): array
    {
        $pattern = '%"type":"component"%"component":"' . $idm . '"%';
        $whereParts = ' WHERE (build LIKE ? OR build_draft LIKE ?)';
        $usages = [];
        foreach ($this->db->all('SELECT title, deleted_at IS NOT NULL AS trashed, build, build_draft FROM {pages}' . $whereParts . ' ORDER BY deleted_at IS NOT NULL, title', [$pattern, $pattern]) as $r) {
            if (in_array($idm, self::usedComponentIds($r['build'], $r['build_draft']), true)) {
                $usages[] = t('page “%s”', $r['title']) . ($r['trashed'] ? ' (' . t('in trash') . ')' : '');
            }
        }
        foreach ($this->db->all('SELECT type, language, name, build, build_draft FROM {site_parts}' . $whereParts . ' ORDER BY type, language, variant', [$pattern, $pattern]) as $r) {
            if (in_array($idm, self::usedComponentIds($r['build'], $r['build_draft']), true)) {
                $usages[] = mb_strtolower(t(\Talea\Builder\SiteParts::TYPES[$r['type']][0] ?? $r['type'])) . ($r['name'] !== '' ? ' „' . $r['name'] . '“' : '') . ($r['language'] !== '' ? ' (' . $r['language'] . ')' : '');
            }
        }
        foreach ($this->db->all('SELECT name, build, build_draft FROM {collections}' . $whereParts . ' ORDER BY name', [$pattern, $pattern]) as $r) {
            if (in_array($idm, self::usedComponentIds($r['build'], $r['build_draft']), true)) {
                $usages[] = t('collection detail “%s”', $r['name']);
            }
        }
        // a component inside itself does not count (and is not even rendered on the site)
        foreach ($this->db->all('SELECT name, build, build_draft FROM {components}' . $whereParts . ' AND component_id <> ? AND ' . Sites::visible($this->db) . ' ORDER BY name', [$pattern, $pattern, $idm]) as $r) {
            if (in_array($idm, self::usedComponentIds($r['build'], $r['build_draft']), true)) {
                $usages[] = t('component “%s”', $r['name']);
            }
        }

        return $usages;
    }

    /**
     * Where every component is used (pages, site parts, collections, other components) in one 4-query pass, grouped by component id.
     * Walks decoded build trees so component id 1 never matches 10 or plain text.
     *
     * @return array<int, list<string>>
     */
    private function allUsages(): array
    {
        $pattern = '%"type":"' . \Talea\Builder\Elements\Component::TYPE . '"%';
        $whereParts = ' WHERE (build LIKE ? OR build_draft LIKE ?)';
        $usages = [];
        $record = static function (array $ids, string $label, int $selfId = 0) use (&$usages): void {
            foreach ($ids as $id) {
                if ($id !== $selfId) {
                    $usages[$id][] = $label;
                }
            }
        };
        foreach ($this->db->all('SELECT title, deleted_at IS NOT NULL AS trashed, build, build_draft FROM {pages}' . $whereParts . ' ORDER BY deleted_at IS NOT NULL, title', [$pattern, $pattern]) as $r) {
            $record(self::usedComponentIds($r['build'], $r['build_draft']), t('page “%s”', $r['title']) . ($r['trashed'] ? ' (' . t('in trash') . ')' : ''));
        }
        foreach ($this->db->all('SELECT type, language, name, build, build_draft FROM {site_parts}' . $whereParts . ' ORDER BY type, language, variant', [$pattern, $pattern]) as $r) {
            $record(self::usedComponentIds($r['build'], $r['build_draft']), mb_strtolower(t(\Talea\Builder\SiteParts::TYPES[$r['type']][0] ?? $r['type'])) . ($r['name'] !== '' ? ' „' . $r['name'] . '“' : '') . ($r['language'] !== '' ? ' (' . $r['language'] . ')' : ''));
        }
        foreach ($this->db->all('SELECT name, build, build_draft FROM {collections}' . $whereParts . ' ORDER BY name', [$pattern, $pattern]) as $r) {
            $record(self::usedComponentIds($r['build'], $r['build_draft']), t('collection detail “%s”', $r['name']));
        }
        // a component inside itself does not count (and is not even rendered on the site)
        foreach ($this->db->all('SELECT component_id, name, build, build_draft FROM {components}' . $whereParts . ' AND ' . Sites::visible($this->db) . ' ORDER BY name', [$pattern, $pattern]) as $r) {
            $record(self::usedComponentIds($r['build'], $r['build_draft']), t('component “%s”', $r['name']), (int) $r['component_id']);
        }

        return $usages;
    }

    /**
     * Distinct positive component ids referenced by Component elements in any of the given build JSONs.
     *
     * @return list<int>
     */
    private static function usedComponentIds(?string ...$builds): array
    {
        $ids = [];
        $needle = '"type":"' . \Talea\Builder\Elements\Component::TYPE . '"';
        $walk = static function (array $children) use (&$walk, &$ids): void {
            foreach ($children as $node) {
                if (!is_array($node)) {
                    continue;
                }
                if (($node['type'] ?? '') === \Talea\Builder\Elements\Component::TYPE) {
                    $id = (int) ($node['content']['component'] ?? 0);
                    if ($id > 0) {
                        $ids[$id] = true;
                    }
                }
                if (!empty($node['children']) && is_array($node['children'])) {
                    $walk($node['children']);
                }
            }
        };
        foreach ($builds as $json) {
            if ($json === null || !str_contains($json, $needle)) {
                continue;
            }
            $build = Build::fromJson($json);
            if ($build !== null) {
                $walk((array) ($build['children'] ?? []));
            }
        }

        return array_keys($ids);
    }
}
