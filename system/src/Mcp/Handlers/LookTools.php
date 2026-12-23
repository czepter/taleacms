<?php

declare(strict_types=1);

namespace Talea\Mcp\Handlers;

use Talea\Admin\Modules\Media;
use Talea\Admin\Modules\Categories;
use Talea\Admin\Modules\Pages;
use Talea\Core\App;
use Talea\Core\Language;
use Talea\Front\SiteIdentity;
use Talea\Builder\SiteParts;
use Talea\Builder\DesignSystem;
use Talea\Builder\Library;
use Talea\Builder\Collections;
use Talea\Builder\Publisher;
use Talea\Builder\Build;
use Talea\Builder\HtmlConverter;

/**
 * MCP tools: look (one method per tool, see Mcp\Catalog). Part of Mcp\Tools.
 *
 * @phpstan-ignore trait.unused
 */
trait LookTools
{
    /** list_classes */
    private function toolListClasses(string $name, array $a): mixed
    {
        $db = $this->app->db();
        $siteSettings = $this->app->settings();

        // with the draft look: Claude works on what will be published (draft = changed in the draft look)
        $classes = \Talea\Core\Look::classes($db, $siteSettings, true);
        if (isset($a['name'])) {
            $classes = array_intersect_key($classes, [(string) $a['name'] => true]);
        }

        return array_values(array_map(fn (string $name, array $c): array => ['name' => $name, 'style' => $c['style'] ?: new \stdClass(), 'css' => $c['css']]
            + ($c['draft'] ? ['draft' => true] : []), array_keys($classes), $classes));
    }

    /** save_classes */
    private function toolSaveClasses(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();
        $siteSettings = $this->app->settings();
        $adminOnly = function () use ($auth): void {
            if (!$auth->isAdmin()) {
                throw new \DomainException('Only the site administrator can use this tool.');
            }
        };

        $adminOnly();
        $conversion = HtmlConverter::convert('<style>' . str_ireplace('</style', '', (string) ($a['css'] ?? '')) . '</style>', true);
        $stored = [];
        $inDraft = [];
        $named = array_unique(array_merge(array_keys($conversion['classes']), array_keys($conversion['class_styles']), array_filter(is_array($a['delete'] ?? null) ? $a['delete'] : [], 'is_string')));
        foreach ($named as $className) {
            if (($lock = \Talea\Core\LookFamily::classRefusal($db, (string) $className, false)) !== null) {
                throw new \DomainException($lock); // before anything is written: the classes of a look family's parent are read-only here
            }
        }
        foreach (array_unique(array_merge(array_keys($conversion['classes']), array_keys($conversion['class_styles']))) as $className) {
            // merged: a rule only for :hover or @media keeps the class base and the other states (replace: true = the whole class anew)
            $previous = empty($a['replace']) ? (\Talea\Core\Look::classes($db, $siteSettings, true)[$className] ?? null) : null; // the draft, when there is one
            $style = \Talea\Builder\Style::mergeStates($conversion['class_styles'][$className] ?? [], (array) ($previous['style'] ?? []));
            $css = $conversion['classes'][$className] ?? (string) ($previous['css'] ?? '');
            // a change of an existing class goes to the draft look, a new class is live at once (it changes nothing published)
            \Talea\Core\Look::setClass($siteSettings, $className, ['style' => $style, 'css' => $css]) ? $inDraft[] = $className : $stored[] = $className;
        }
        $deleted = [];
        $dropped = []; // what was asked for and did not happen (the CSS left out is in notes)
        foreach (is_array($a['delete'] ?? null) ? $a['delete'] : [] as $className) {
            if (is_string($className) && isset(\Talea\Core\Look::classes($db, $siteSettings, true)[$className])) {
                \Talea\Core\Look::setClass($siteSettings, $className, null);
                $deleted[] = $className;
            } else {
                $dropped[] = ['class' => is_string($className) ? $className : null, 'message' => 'There is no such class – nothing was deleted (list_classes).'];
            }
        }

        return ['saved' => $stored, 'look_draft' => $inDraft, 'deleted' => $deleted, 'notes' => $conversion['notes']]
            + ($dropped !== [] ? ['dropped' => $dropped] : [])
            + ($inDraft !== [] || $deleted !== [] ? ['note' => 'Changes of existing classes and deletions are in the draft look – check them with preview_link site: true, publish with publish_look.'] : []);
    }

    /** update_design_system */
    private function toolUpdateDesignSystem(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $siteSettings = $this->app->settings();
        $adminOnly = function () use ($auth): void {
            if (!$auth->isAdmin()) {
                throw new \DomainException('Only the site administrator can use this tool.');
            }
        };

        $adminOnly();
        if (($lock = \Talea\Core\LookFamily::refusal($this->app->db(), false)) !== null) {
            throw new \DomainException($lock);
        }
        $ds = isset($a['preset']) ? (DesignSystem::preset((string) $a['preset']) ?? throw new \InvalidArgumentException('The preset does not exist: ' . implode(', ', array_keys(DesignSystem::PRESETS)) . '.')) : \Talea\Core\Look::designSystem($siteSettings);
        $changes = is_array($a['design'] ?? null) ? $a['design'] : [];
        foreach (['colors', 'colors_dark'] as $group) {
            if (is_array($changes[$group] ?? null)) {
                $changes[$group] += $ds[$group];
            }
        }
        $ds = DesignSystem::sanitize($changes + $ds);
        foreach (['font_heading', 'font_body'] as $key) {
            // a typo must not silently fall back to the default font
            if (is_string($changes[$key] ?? null) && $changes[$key] !== 'default' && $ds[$key] !== $changes[$key] && DesignSystem::libraryKey($changes[$key]) !== $ds[$key]) {
                throw new \InvalidArgumentException($key . ' "' . $changes[$key] . '" is not available. Library fonts: ' . implode(', ', array_column(DesignSystem::libraryFonts(), 'name')) . '; system fonts: ' . implode(', ', array_diff(array_keys(SiteIdentity::TITLE_FONTS), ['default'])) . '; custom-1…3 once the font is in custom_fonts.');
            }
        }
        \Talea\Core\Look::setDesignSystem($siteSettings, $ds); // to the draft look – publish_look publishes it

        return ['design_system' => $ds, 'readability' => DesignSystem::contrasts($ds), 'status' => 'draft look – visitors see it after publish_look',
            'preview' => \Talea\Admin\Modules\Appearance::sitePreviewUrl($this->app, 60)];
    }

    /** publish_look and discard_look and restore_look_version */
    private function toolPublishLook(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();
        $id = (int) ($a['id'] ?? 0);
        $need = function (bool $allowed, string $message): void {
            if (!$allowed) {
                throw new \DomainException($message);
            }
        };

        $need($auth->isAdmin(), 'The look of the site can be published only by an administrator.');
        if ($name === 'discard_look') {
            \Talea\Core\Look::discard($this->app->settings());

            return ['discarded' => true];
        }
        if ($name === 'restore_look_version') {
            \Talea\Core\Look::restoreVersion($this->app, $id);

            return ['draft' => \Talea\Core\Language::runWith('en', fn (): array => \Talea\Core\Look::summary($db, $this->app->settings()), 'admin-'), 'preview' => \Talea\Admin\Modules\Appearance::sitePreviewUrl($this->app, 60)];
        }
        if (($lock = \Talea\Core\LookFamily::draftRefusal($db, $this->app->settings(), false)) !== null) {
            throw new \DomainException($lock);
        }
        $summary = \Talea\Core\Language::runWith('en', fn (): array => \Talea\Core\Look::publish($this->app), 'admin-');
        if ($summary === []) {
            throw new \DomainException('There is no draft look to publish.');
        }

        return ['published' => $summary];
    }

    /** discard_look: the same as publish_look */
    private function toolDiscardLook(string $name, array $a): mixed
    {
        return $this->toolPublishLook($name, $a);
    }

    /** list_looks */
    private function toolListLooks(string $name, array $a): mixed
    {
        return ['looks' => array_values(array_map(fn (array $l): array => ['key' => $l['key'], 'name' => $l['name'], 'description' => $l['description'], 'colors' => $l['design_system']['colors'],
            'colors_dark' => $l['design_system']['colors_dark'], 'font_heading' => $l['design_system']['font_heading'], 'font_body' => $l['design_system']['font_body'],
            'header' => $l['header'], 'footer' => $l['footer'], 'sections' => $l['sections'], 'topics' => $l['topics'], 'palettes' => $l['palettes'], 'fonts' => $l['fonts']],
            \Talea\Builder\Looks::ranked((string) ($a['topic'] ?? '')))),
            'note' => 'apply_look puts one into the draft look (palette and fonts: an index in its palettes and fonts, 0 = its own); the sections are ready-made sections for insert_section.'];
    }

    /** apply_look */
    private function toolApplyLook(string $name, array $a): mixed
    {
        if (!$this->app->auth()->isAdmin()) {
            throw new \DomainException('Only the site administrator can use this tool.');
        }
        if (($lock = \Talea\Core\LookFamily::refusal($this->app->db(), false)) !== null) {
            throw new \DomainException($lock);
        }
        if (\Talea\Builder\Looks::get((string) ($a['look'] ?? '')) === null) {
            throw new \InvalidArgumentException('The look does not exist: ' . implode(', ', array_keys(\Talea\Builder\Looks::all())) . '.');
        }
        if (!\Talea\Builder\Looks::apply($this->app, (string) $a['look'], (int) ($a['palette'] ?? 0), (int) ($a['fonts'] ?? 0))) {
            throw new \InvalidArgumentException('The look has no such palette or font pair – see palettes and fonts in list_looks.');
        }
        $this->app->settings()->set('appearance_saved', '1');
        \Talea\Front\Cache::clear();

        return ['status' => 'draft look – visitors see it after publish_look', 'draft' => \Talea\Core\Language::runWith('en', fn (): array => \Talea\Core\Look::summary($this->app->db(), $this->app->settings()), 'admin-'),
            'readability' => \Talea\Builder\DesignSystem::contrasts(\Talea\Core\Look::designSystem($this->app->settings())), 'preview' => \Talea\Admin\Modules\Appearance::sitePreviewUrl($this->app, 60)];
    }

    /** list_site_templates */
    private function toolListSiteTemplates(string $name, array $a): mixed
    {
        return ['templates' => \Talea\Builder\SiteTemplates::all(), 'note' => 'apply_site_template puts the look and the pages into drafts; nothing public changes until they are published.'];
    }

    /** apply_site_template */
    private function toolApplySiteTemplate(string $name, array $a): mixed
    {
        if (!$this->app->auth()->isAdmin()) {
            throw new \DomainException('Only the site administrator can use this tool.');
        }
        if (($lock = \Talea\Core\LookFamily::refusal($this->app->db(), false)) !== null) {
            throw new \DomainException($lock);
        }
        if (!\Talea\Builder\SiteTemplates::exists((string) ($a['template'] ?? ''))) {
            throw new \InvalidArgumentException('The template does not exist: ' . implode(', ', array_column(\Talea\Builder\SiteTemplates::all(), 'key')) . '.');
        }
        $pages = \Talea\Builder\SiteTemplates::apply($this->app, (string) $a['template']);
        $this->app->settings()->set('appearance_saved', '1');
        \Talea\Front\Cache::clear();

        return ['status' => 'drafts – visitors see nothing until the pages and the look are published', 'pages' => $pages,
            'preview' => \Talea\Admin\Modules\Appearance::sitePreviewUrl($this->app, 60)];
    }

    /** list_page_templates */
    private function toolListPageTemplates(string $name, array $a): mixed
    {
        return ['templates' => \Talea\Builder\PageTemplates::all($this->app->db()), 'note' => 'create_page with page_template starts a new page from one.'];
    }

    /** save_page_template */
    private function toolSavePageTemplate(string $name, array $a): mixed
    {
        if (!$this->app->auth()->hasModule('pages')) {
            throw new \DomainException('Only editors and administrators can save page templates.');
        }
        $db = $this->app->db();
        $page = $db->byPublicId('pages', (string) ($a['page'] ?? ''));
        $json = $page === null || $page['deleted_at'] !== null ? null : (\Talea\Builder\Publisher::currentDraft($page) ?? $page['build']);
        if ($json === null) {
            throw new \InvalidArgumentException('No such builder page – only a page built in the builder can be saved as a template.');
        }
        $saved = \Talea\Builder\PageTemplates::save($db, (string) (($a['name'] ?? '') !== '' ? $a['name'] : $page['title']), \Talea\Builder\Build::fromJson((string) $json) ?? [], $this->app->auth()->isAdmin());
        if (is_array($saved)) {
            throw new \InvalidArgumentException($saved['error']);
        }

        return ['id' => $saved, 'status' => 'saved – New page and create_page (page_template) offer it'];
    }

    /** delete_page_template */
    private function toolDeletePageTemplate(string $name, array $a): mixed
    {
        if (!$this->app->auth()->hasModule('pages')) {
            throw new \DomainException('Only editors and administrators can delete page templates.');
        }
        if (!\Talea\Builder\PageTemplates::delete($this->app->db(), (string) ($a['id'] ?? ''))) {
            throw new \InvalidArgumentException('No such page template – list_page_templates lists them.');
        }

        return ['status' => 'deleted – pages started from it stay as they are'];
    }

    /** list_look_versions */
    private function toolListLookVersions(string $name, array $a): mixed
    {
        $db = $this->app->db();

        return ['versions' => \Talea\Core\Look::versions($db), 'draft' => \Talea\Core\Language::runWith('en', fn (): array => \Talea\Core\Look::summary($db, $this->app->settings()), 'admin-')];
    }

    /** restore_look_version: the same as publish_look */
    private function toolRestoreLookVersion(string $name, array $a): mixed
    {
        return $this->toolPublishLook($name, $a);
    }
}
