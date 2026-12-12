<?php

declare(strict_types=1);

namespace Talea\Admin;

use Talea\Builder\Build;
use Talea\Builder\FormRecords;
use Talea\Builder\PageTexts;
use Talea\Core\Language;
use Talea\Core\Response;

/**
 * "Change the texts" of Modules\Pages (Builder\PageTexts): the texts of the builder's draft as a plain form, on a phone, where
 * the builder has no room; without JavaScript too. Saving and publishing is what the builder does (BuilderActions): the same
 * rights, version check, sanitizer and publish guards. Only an edited field is written.
 */
trait PageTextsActions
{
    protected function actionTexts(): Response
    {
        $target = $this->loadBuildTarget();
        if ($target === null) {
            return $this->error('Page does not exist.', 404);
        }
        $json = $target['draft'] ?? $target['build'];
        $build = Build::fromJson($json);
        if ($build === null) {
            // a text page has its text in the page form
            return $this->back($this->request->isPost() ? 'This page is no longer built in the builder, nothing was saved.' : '', 'edit', $target['params'], 'error');
        }
        $sections = PageTexts::sections($build);
        $left = PageTexts::limit();
        $all = count(array_merge([], ...array_column($sections, 'fields'))) <= $left;
        foreach ($sections as $i => $section) {
            $sections[$i]['fields'] = array_slice($section['fields'], 0, $left);
            $left -= count($sections[$i]['fields']);
        }
        $sections = array_values(array_filter($sections, fn (array $section): bool => $section['fields'] !== []));
        $edited = $errors = $seen = [];
        $conflict = false;
        if ($this->request->isPost()) {
            $seen = json_decode($this->request->post('seen'), true);
            $edited = PageTexts::edited($_POST['texts'] ?? null, $seen);
            $conflict = !hash_equals(self::computeBuildVersion($json), $this->request->post('version'));
            $errors = $conflict ? [] : $this->saveTexts($target, $build, $sections, $edited);
            if (!$conflict && $errors === []) {
                return $this->textsSaved($target, $edited !== []);
            }
        }
        $now = []; // after a conflict: what the other person wrote into a text edited here too
        $known = [];
        foreach ($sections as &$section) {
            foreach ($section['fields'] as &$field) {
                $field['mark'] = PageTexts::mark($field['kind'], $field['value']);
                if ($field['kind'] === 'locked') {
                    continue;
                }
                $known[$field['key']] = true;
                if (!isset($edited[$field['key']])) {
                    continue;
                }
                [$kind, $typed] = $edited[$field['key']];
                if ($conflict && $seen[$field['key']] !== $field['mark']) {
                    $now[$field['key']] = $field['kind'] === 'rich' ? self::typedAsText($field['value']) : $field['value'];
                }
                // the other person added or removed formatting: what was typed goes to the editor, as formatted text
                if ($kind !== $field['kind']) {
                    $typed = $kind === 'plain' ? PageTexts::toStored($field['type'], $kind, $typed, '') : $typed;
                    $field['mark'] = PageTexts::mark('rich', $field['value']);
                    $field['kind'] = 'rich';
                }
                $field['value'] = $typed;
            }
        }
        unset($section, $field);
        $lost = array_filter($edited, fn (string $key): bool => !isset($known[$key]), ARRAY_FILTER_USE_KEY); // the other person removed the element
        $page = $target['row'];
        $published = $target['draft'] === null || $target['draft'] === $target['build'];
        $original = (int) ($page['translation_of'] ?? 0) ?: (int) $page['page_id'];

        return $this->view('texts', 'Change the texts', [
            'id' => (string) $page['public_id'], 'title' => $target['title'], 'sections' => $sections, 'all' => $all, 'version' => self::computeBuildVersion($json), 'errors' => $errors, 'conflict' => $conflict,
            'now' => $now, 'lost' => array_map(fn (array $f): string => $f[0] === 'rich' ? self::typedAsText($f[1]) : $f[1], array_values($lost)),
            'changed' => $edited !== [], 'waiting' => !$published, 'canPublish' => $this->app->auth()->canPublish(),
            'preview' => self::address($this->app, $page) . ($page['visible'] && $published ? '' : '?build=draft'),
            'dir' => Language::dirAttribute($target['language']),
            // the other language versions of this page that are built in the builder
            'versions' => array_map(fn (array $v): array => ['id' => (string) $v['public_id'], 'name' => Language::AVAILABLE[$this->contentLanguage((string) $v['language'])][0]],
                $this->db->all('SELECT public_id, language FROM {pages} WHERE (page_id = ? OR translation_of = ?) AND deleted_at IS NULL AND (build IS NOT NULL OR build_draft IS NOT NULL) ORDER BY language', [$original, $original])),
        ]);
    }

    /**
     * Writes the edited texts to the draft; a text the sanitizer would cut is an error and nothing is saved.
     *
     * @param array<string, mixed> $target
     * @param array<string, mixed> $build
     * @param list<array<string, mixed>> $sections
     * @param array<string, array{0: string, 1: string}> $edited
     * @return array<string, string> key of the field => what is wrong
     */
    private function saveTexts(array $target, array $build, array $sections, array $edited): array
    {
        $types = [];
        foreach ($sections as $section) {
            $types += array_column(array_filter($section['fields'], fn (array $f): bool => $f['kind'] !== 'locked'), 'type', 'key');
        }
        $edited = array_intersect_key($edited, $types);
        if ($edited === []) {
            return [];
        }
        $values = [];
        foreach ($edited as $key => [$kind, $typed]) {
            $values[$key] = PageTexts::toStored($types[$key], $kind, $typed, PageTexts::stored($build, $key));
        }
        [$new] = Build::sanitize(PageTexts::withValues($build, $values), $this->app->auth()->canWriteCode(), $build);
        $errors = [];
        foreach ($edited as $key => [$kind, $typed]) {
            if (!PageTexts::survived($kind, $types[$key], $typed, PageTexts::stored($new, $key))) {
                $errors[$key] = t('This text is too long or holds something that cannot be here, such as the character <. Shorten it or write it differently.');
            }
        }
        $json = Build::toJson($new);
        if ($errors === [] && $json !== ($target['draft'] ?? $target['build'])) {
            if (($refusal = $this->buildRefusal($target, $json) ?? FormRecords::destinationRefusal($this->app, $json)) !== null) {
                return [array_key_first($edited) => t($refusal)];
            }
            $this->saveDraft($target, $json);
        }

        return $errors;
    }

    /**
     * The answer to a saved form: the draft is stored, "Save and publish" publishes it.
     *
     * @param array<string, mixed> $target
     */
    private function textsSaved(array $target, bool $edited): Response
    {
        $params = $target['params'];
        if ($this->request->post('publish') !== '1') {
            return $this->back($edited ? 'The texts are saved as a draft. The site shows them after publishing.' : 'No text was changed.', 'texts', $params);
        }
        if (!$this->app->auth()->canPublish()) {
            return $this->back('Only an editor or administrator can publish. Your changes stay saved as a draft.', 'texts', $params, 'error');
        }
        $target = $this->loadBuildTarget() ?? $target; // with the draft saved a moment ago
        if ($target['draft'] === null) {
            return $this->back('There is nothing to publish.', 'texts', $params);
        }
        if (($refusal = $this->publishBuild($target)) !== null) {
            return $this->back($refusal, 'texts', $params, 'error');
        }

        return $this->back($target['row']['visible'] ? 'Published – changes are live' : 'Published (the page is still hidden – make it public in the page settings)', 'texts', $params);
    }

    private static function typedAsText(string $html): string
    {
        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
