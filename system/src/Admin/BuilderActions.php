<?php

declare(strict_types=1);

namespace Talea\Admin;

use Talea\Core\Language;
use Talea\Core\Antispam;
use Talea\Core\Preview;
use Talea\Core\Response;
use Talea\Builder\DesignSystem;
use Talea\Builder\Library;
use Talea\Builder\Collections;
use Talea\Builder\Publisher;
use Talea\Builder\Build;
use Talea\Builder\ElementSchema;
use Talea\Builder\ElementClipboard;
use Talea\Builder\Style;

/**
 * Builder actions shared by pages (Modules\Pages) and site parts (Modules\SiteParts): editor, autosaving the draft,
 * publishing, discarding changes, versions, sections from the library and shared classes. The module supplies what the
 * build "target" is and how to save it.
 *
 * Target: ['row' => database row, 'build' => ?string, 'draft' => ?string, 'language' => content code, 'title' => string,
 *         'revisions' => ['page_id' => …] | ['part' => …], 'params' => parameters of action URLs (id, or type and language)]
 */
trait BuilderActions
{
    /** @return array<string, mixed>|null the target from the request parameters */
    abstract protected function loadBuildTarget(): ?array;

    /** Saves the work-in-progress draft (null = discard). */
    abstract protected function saveDraft(array $target, ?string $draft): void;

    abstract protected function publishTarget(array $target): void;

    /** Why this build may not be stored in this target (an error text for t()), or null. Components override it (no forms in a shared one). */
    protected function buildRefusal(array $target, ?string $json): ?string
    {
        return null;
    }

    /**
     * Details for the editor: url (public), preview (canvas), visible, parts (offer site part elements), headings (run the heading check),
     * back [url, text], settings (URL of the target's settings, or null), settings_text (its link label), signature (target of the signed
     * preview, e.g. "page:12" – Core\Preview), collection (the fields offered as {{placeholders}}).
     *
     * @return array<string, mixed>
     */
    abstract protected function describeTarget(array $target): array;

    /**
     * Opened from another builder's canvas ("Edit site header", a component's "Edit here" or "Open", #116): the way back leads to
     * that builder. Only an address of this administration's builder is taken – never another site.
     *
     * @return array{url: string, text: string}|null
     */
    protected function backToBuilder(): ?array
    {
        $back = $this->request->get('back');
        $admin = $this->app->url('admin.php') . '/';

        return str_starts_with($back, $admin) && preg_match('#^[a-z_]+/builder(?:/[A-Za-z0-9_.-]+)?(?:\?[^\s"<>]*)?$#', substr($back, strlen($admin))) === 1 ? ['url' => $back, 'text' => t('Back to the page')] : null;
    }

    /** What the target may hold of a sanitized build before it is saved; a form keeps its fields alone (Modules\Forms). @return array<string, mixed> */
    protected function shapeBuild(array $build): array
    {
        return $build;
    }

    /** Full-screen build editor: canvas with the real site page, tree, properties. */
    protected function actionBuilder(): Response
    {
        $target = $this->loadBuildTarget();
        if ($target === null) {
            return $this->error('Page does not exist.', 404);
        }
        $app = $this->app;
        $e = $this->describeTarget($target);
        $collections = array_map(fn (array $k): array => ['id' => (string) $k['public_id'], 'slug' => $k['slug'], 'name' => $k['name'], 'fields' => $k['fields'], 'detail' => (bool) $k['detail']], Collections::all($this->db));
        // the options of choice fields are stored as defined; a condition shows their translation (only where it differs)
        $optionLabels = [];
        foreach ([...array_column($collections, 'fields'), (array) ($e['collection']['fields'] ?? [])] as $fields) {
            foreach ($fields as $f) {
                foreach (($f['type'] ?? '') === 'radio' ? (array) ($f['options'] ?? []) : [] as $option) {
                    if (is_string($option) && t($option) !== $option) {
                        $optionLabels[$option] = t($option);
                    }
                }
            }
        }
        $extensions = \Talea\Core\Extensions::enabled($app->settings());
        $schema = ElementSchema::schema($app->auth()->canWriteCode(), $target['language'], $e['parts'], $extensions);
        $components = \Talea\Admin\Modules\Components::listForEditor($this->db);
        $forms = \Talea\Admin\Modules\Forms::listForEditor($this->db);
        $newsWrapper = str_starts_with((string) ($e['signature'] ?? ''), 'part:news_item:');
        foreach ($schema['elements'] as &$element) {
            if ($element['type'] === \Talea\Builder\Elements\PageContent::TYPE && !$newsWrapper) {
                unset($element['properties']['without_header']); // nothing to leave out of the news list and the 404 page
            }
            if ($element['type'] === 'component') {
                $element['properties']['component'] = ['type' => 'choice', 'label' => 'Component', 'default' => '',
                    'options' => ['' => '—'] + array_column(array_map(fn (array $k): array => ['id' => (string) $k['id'], 'name' => $k['name']], $components), 'name', 'id')];
            }
            if ($element['type'] === \Talea\Builder\Elements\FormEmbed::TYPE) {
                // in the editor, a choice of the site's forms (Enquiries → Forms); the validator keeps the public id as text
                $element['properties']['form'] = ['type' => 'choice', 'label' => 'Form', 'default' => '',
                    'options' => ['' => '—'] + array_column(array_map(fn (array $f): array => ['id' => $f['id'], 'name' => $f['name'] . ($f['published'] ? '' : ' (' . t('not published') . ')')], $forms), 'name', 'id')];
            }
            if ($element['type'] === 'gallery') {
                // in the editor, a choice of Media folders (the validator keeps the folder's public id as text)
                $element['properties']['folder']['type'] = 'choice';
                $element['properties']['folder']['options'] = ['' => '—'] + array_column($this->db->all('SELECT public_id, name FROM {media_folders} ORDER BY name'), 'name', 'public_id');
            }
            if ($element['type'] === 'collection_list') {
                // in the editor, a choice of the site's collections (the validator takes the collection slug as text)
                $element['properties']['collection'] = ['type' => 'choice', 'label' => 'Collections', 'default' => $collections[0]['slug'] ?? '',
                    'options' => ['' => '—'] + array_column($collections, 'name', 'slug')];
            }
        }
        unset($element);
        $schema = self::translateSchema($schema);
        Library::createClasses($this->db, ['card']); // card pattern in the Collection list
        $defaultLanguage = Language::defaults($app->settings());
        $loadedBuild = Build::fromJson(Publisher::withoutMarker($target['draft'] ?? $target['build']));
        $data = [
            'page' => ['id' => $e['id'] ?? null, 'title' => $target['title'], 'url' => $e['url'], 'visible' => $e['visible'], 'published' => $target['build'] !== null, 'can_publish' => $app->auth()->canPublish(),
                'headings' => (bool) ($e['headings'] ?? false), 'description' => (string) ($e['description'] ?? ''), 'image' => (string) ($e['image'] ?? ''), // check before publishing: the page should have one h1 and not skip levels
                'news_wrapper' => $newsWrapper, // check before publishing: the news item's title is the one main heading
                'form' => (bool) ($e['form'] ?? false)], // the form builder (Modules\Forms): the build is the form's fields alone
            'build' => $loadedBuild,
            'errors' => $this->buildErrors($target, $loadedBuild), // the findings of the display conditions, the editor shows them at the elements
            // a form with no notification address of its own falls back on the site e-mail – the pre-publish check needs to know there is one
            'site_email' => \Talea\Core\Mail::addresses($app->settings()->get('site_email')) !== [],
            'changed' => $target['draft'] !== null && $target['draft'] !== $target['build'],
            'version' => self::computeBuildVersion($target['draft'] ?? $target['build']),
            'account' => (string) ($app->auth()->user()['public_id'] ?? ''), // the token of another account signed in later is never taken
            'schema' => $schema,
            'structured' => \Talea\Builder\StructuredData::forEditor(),
            // rtl: the content fields follow the text of the page (the canvas has its own <html dir>), the editor itself stays left to right
            'direction' => Language::dir(Language::ofContent($app->settings(), (string) $target['language'])),
            'collections' => $collections,
            'components' => $components,
            'forms' => $forms, // the forms a Form element can place, with their fields for the widths (Elements\FormEmbed)
            'ai' => (new \Talea\Core\Assistant($app->settings()))->isReady(),
            'ai_provider' => \Talea\Core\Assistant::PROVIDERS[$app->settings()->get('ai_provider')][0] ?? \Talea\Core\Assistant::PROVIDERS['anthropic'][0], // named in the Ask box's notice about what is sent
            'detail_collection' => $e['collection'] ?? null,
            'option_labels' => (object) $optionLabels, // {stored option: translated text} for the display condition on a field's value
            'library' => Library::listAll($extensions),
            'library_categories' => array_map(fn (string $k): string => t($k), Library::CATEGORIES),
            // language versions of the site for the display condition ('' = the default language, as the "language" column has it)
            'languages' => [['code' => '', 'name' => t('%s (default language)', Language::AVAILABLE[$defaultLanguage][0])],
                ...array_map(fn (string $c): array => ['code' => $c, 'name' => Language::AVAILABLE[$c][0]], Language::additional($app->settings()))],
            'classes' => $this->loadBuilderClasses(),
            'my_sections' => self::listMySections($this->db),
            'colors' => DesignSystem::load($app->settings())['colors'],
            // options for the link field: site pages (with the language prefix) and news; the editor adds anchors on the page
            'links' => [...array_map(fn (array $s): array => ['/' . ($s['language'] !== '' ? $s['language'] . '/' : '') . ((int) $s['page_id'] === $app->settings()->int('home_page') ? '' : $s['slug']), $s['title'] . ($s['visible'] ? '' : ' (' . t('hidden') . ')')],
                $this->db->all('SELECT page_id, title, slug, language, visible FROM {pages} WHERE deleted_at IS NULL ORDER BY language, sort_order, title LIMIT 300')), ['/' . \Talea\Core\Routes::publicPath('news', $this->db), t('News')]],
            'preview' => $e['preview'],
            'comments' => $this->commentsForEditor((string) ($e['signature'] ?? '')), // comments from shared previews (2.15); null = this target has none (components have no signed preview)
            'settings_text' => $e['settings_text'] ?? null, // label of the link to the target's settings (otherwise "Page settings")
            'back' => $e['back'],
            'context' => $e['context'] ?? null, // a component opened from a page's canvas: the page and the places that share it
            'urls' => array_map(fn (string $action): string => $this->url($action, $target['params']), [
                'save' => 'build_save', 'publish' => 'build_publish', 'discard' => 'build_discard', 'section' => 'build_section', 'class' => 'build_class',
                'versions' => 'build_versions', 'compare' => 'build_compare', 'restore' => 'build_restore','ai_section' => 'build_ai_section', 'ai_text' => 'build_ai_text', 'ask' => 'build_ask', 'save_section' => 'build_save_section',
                'share' => 'build_share', 'package' => 'build_package', 'paste' => 'build_paste', 'comment_resolve' => 'build_comment_resolve', 'form_try' => 'build_form_try',
            ]) + ['delete_section' => $app->auth()->isAdmin() ? $this->url('build_delete_section', $target['params']) : null] + ['admin' => $app->url('admin.php'), 'settings' => $e['settings'],
                'component' => $app->auth()->isAdmin() ? $app->url('admin.php?module=components&action=from_element') : null,
                'form' => $app->auth()->hasModule('enquiries') ? $app->url('admin.php?module=forms&action=builder') : null, 'form_new' => $app->auth()->hasModule('enquiries') ? $app->url('admin.php?module=forms&action=new') : null,
                'section_preview' => $app->url('_section/'),
                'guide' => \Talea\Admin\Guide::forScreen(static::IDENT, 'builder', '', \Talea\Core\Language::code())],
        ];

        return Response::html($app->view->render('admin/pages/builder', ['app' => $app, 'data' => $data, 'title' => $target['title'], 'texts' => $e['texts'] ?? null])); // texts: the form for a phone (pages only)
    }

    /**
     * The messages of a build's display conditions that cannot work (Check::choiceConditions) added to the sanitizer's errors, as
     * the editor reads them: path => message, a message already at that path gets the new one after it. Always an object in JSON.
     *
     * @param array<string, mixed>|null $build
     * @param array<string, string> $errors
     */
    private function buildErrors(array $target, ?array $build, array $errors = []): array|\stdClass
    {
        // a display condition on a field's value that cannot work (no item, no choice field, no such option): the message sits at the element's conditions
        $json = $build === null ? '' : (string) json_encode($build);
        if (str_contains($json, '"equals"') || str_contains($json, '"not_equals"')) {
            $fields = $this->describeTarget($target)['collection']['fields'] ?? null;
            foreach (\Talea\Builder\Check::choiceConditions((array) $build, is_array($fields) ? $fields : null, fn (): array => \Talea\Builder\Check::collectionFields($this->db)) as $finding) {
                $errors[$finding['path']] = isset($errors[$finding['path']]) ? $errors[$finding['path']] . ' ' . $finding['message'] : $finding['message'];
            }
        }

        return $errors === [] ? new \stdClass() : $errors;
    }

    /** Autosaving the draft from the editor (JSON). Returns the sanitized build and the errors the editor shows. */
    protected function actionBuildSave(): Response
    {
        $target = $this->request->isPost() ? $this->loadBuildTarget() : null;
        if ($target === null) {
            return Response::json(['ok' => false, 'error' => t('Page does not exist.')], 404);
        }
        $input = json_decode((string) ($_POST['build'] ?? ''), true);
        if (!is_array($input)) {
            return Response::json(['ok' => false, 'error' => t('The build is not valid JSON.')], 400);
        }
        if (($conflict = $this->checkVersionConflict($target)) !== null) {
            return $conflict;
        }
        [$build, $errors] = Build::sanitize($input, $this->app->auth()->canWriteCode(), Build::fromJson($target['draft'] ?? $target['build']));
        $build = $this->shapeBuild($build);
        $json = Build::toJson($build);
        if (($refusal = $this->buildRefusal($target, $json) ?? \Talea\Builder\FormRecords::destinationRefusal($this->app, $json)) !== null) {
            return Response::json(['ok' => false, 'error' => t($refusal)], 422);
        }
        $this->saveDraft($target, $json);

        return Response::json(['ok' => true, 'build' => $build, 'errors' => $this->buildErrors($target, $build, $errors), 'changed' => $json !== $target['build'], 'version' => self::computeBuildVersion($json)]);
    }

    /** Publishing: the draft becomes the build; the previous published version goes to the history. */
    protected function actionBuildPublish(): Response
    {
        $target = $this->request->isPost() ? $this->loadBuildTarget() : null;
        if ($target === null || ($target['draft'] ?? $target['build']) === null) {
            return Response::json(['ok' => false, 'error' => t('There is nothing to publish.')], 400);
        }
        if (!$this->app->auth()->canPublish()) {
            return Response::json(['ok' => false, 'error' => t('Only an editor or administrator can publish. Your changes stay saved as a draft.')], 403);
        }
        // only what the editor saved last is published – not an older draft, nor someone else's work-in-progress changes
        if (($conflict = $this->checkVersionConflict($target)) !== null) {
            return $conflict;
        }
        if (($refusal = $this->publishBuild($target)) !== null) {
            return Response::json(['ok' => false, 'error' => t($refusal)], 422);
        }

        return Response::json(['ok' => true]);
    }

    /**
     * The guards and the publishing every "publish" of the admin shares (the caller has checked the right to publish and the
     * version). Returns why the build may not be published (an English text for t()), or null once it is.
     */
    private function publishBuild(array $target): ?string
    {
        $json = $target['draft'] ?? $target['build'];
        if (($refusal = $this->buildRefusal($target, $json) ?? \Talea\Builder\FormRecords::destinationRefusal($this->app, $json)) !== null) {
            return $refusal;
        }
        $this->publishTarget($target);
        ChangeLog::write($this->app, static::IDENT, 'build published', mb_substr($target['title'], 0, 80));

        return null;
    }

    /**
     * Draft preview link for a colleague or a client: anyone can open it without signing in, it is valid only for this
     * target and the given number of days (1–7). It shows the draft at the moment of opening, not the state when the link
     * was created; search engines do not index it.
     */
    protected function actionBuildShare(): Response
    {
        $target = $this->request->isPost() ? $this->loadBuildTarget() : null;
        if ($target === null) {
            return Response::json(['ok' => false, 'error' => t('Page does not exist.')], 404);
        }
        $e = $this->describeTarget($target);
        $days = max(1, min(7, $this->request->postInt('days', 7)));
        // "Allow comments" (2.15, Core\DraftComments): the flag is signed into the key; comments exist for page drafts
        $comments = $this->request->post('comments') === '1' && \Talea\Core\DraftComments::parseTarget((string) ($e['signature'] ?? '')) !== null;
        $key = Preview::key($this->db, $this->app->settings(), $e['signature'], $days * 24 * 60, $comments);
        $url = str_replace('&editor=1', '', $e['preview']);
        ChangeLog::write($this->app, static::IDENT, 'preview shared', mb_substr($target['title'], 0, 80) . ' (' . $days . ' d' . ($comments ? ', comments' : '') . ')');

        return Response::json(['ok' => true, 'link' => $this->request->origin() . $url . '&preview_key=' . $key, 'valid_until' => time() + $days * 86400, 'comments' => $comments]);
    }

    /**
     * One click resolves a comment from a shared preview (2.15, Core\DraftComments); the editor's panel gets the fresh list.
     * The comment must belong to this target – a comment id alone does not reach another page.
     */
    protected function actionBuildCommentResolve(): Response
    {
        $target = $this->request->isPost() ? $this->loadBuildTarget() : null;
        if ($target === null) {
            return Response::json(['ok' => false, 'error' => t('Page does not exist.')], 404);
        }
        $signature = (string) ($this->describeTarget($target)['signature'] ?? '');
        $comment = \Talea\Core\DraftComments::find($this->db, $this->request->postInt('id'));
        if ($comment === null || $comment['target'] !== $signature) {
            return Response::json(['ok' => false, 'error' => t('The comment does not exist.')], 404);
        }
        if (\Talea\Core\DraftComments::resolve($this->app, $comment['id'])) {
            ChangeLog::write($this->app, static::IDENT, 'comment resolved', mb_substr($target['title'], 0, 80));
        }

        return Response::json(['ok' => true, 'comments' => $this->commentsForEditor($signature)]);
    }

    /**
     * Comments of a page draft for the builder's panel (unresolved first), or null for targets that have no comments (site
     * parts, collection templates, pop-ups, components).
     *
     * @return list<array<string, mixed>>|null
     */
    private function commentsForEditor(string $signature): ?array
    {
        if (\Talea\Core\DraftComments::parseTarget($signature) === null) {
            return null;
        }

        return array_map(fn (array $c): array => ['id' => $c['id'], 'element' => $c['element'], 'quote' => $c['quote'], 'name' => $c['name'], 'text' => $c['text'],
            'when' => format_date($c['created_at'], true), 'resolved' => $c['resolved_at'] !== null], \Talea\Core\DraftComments::list($this->db, $signature, false, 200));
    }

    /**
     * The selected elements packed for the system clipboard (JSON): with the shared classes and the components they use, so
     * that the builder of another Talea site can paste them (Builder\ElementClipboard). Changes nothing. Only an administrator's
     * copy is signed: an editor's signature would let an administrator paste the editor's Custom HTML as their own.
     */
    protected function actionBuildPackage(): Response
    {
        $elements = json_decode((string) ($_POST['elements'] ?? ''), true);
        if (!$this->request->isPost() || !is_array($elements) || !array_is_list($elements) || $elements === []) {
            return Response::json(['ok' => false, 'error' => t('Nothing to copy.')], 400);
        }

        $envelope = ElementClipboard::pack($this->db, array_slice($elements, 0, ElementClipboard::MAX_ELEMENTS), $this->request->origin());
        if ($this->app->auth()->isAdmin()) {
            $envelope['sig'] = ElementClipboard::signature($envelope, (new Antispam($this->db, $this->app->settings()))->key());
        }

        return Response::json(['ok' => true, 'clipboard' => $envelope]);
    }

    /**
     * Elements pasted from the clipboard of another Talea site (JSON): the envelope is checked, missing classes and
     * components are created like on a page import (an administrator only, existing classes stay), the elements go through
     * the validator and come back with new ids – the editor inserts them at the selected position and saves the draft as
     * usual. Media of the other site are relinked or left out; the editor shows how many. The builder sends every paste here,
     * also one that claims this site: Custom HTML stays only in an envelope this site signed for an administrator – from any
     * other text it is left out with a note.
     */
    protected function actionBuildPaste(): Response
    {
        $target = $this->request->isPost() ? $this->loadBuildTarget() : null;
        if ($target === null) {
            return Response::json(['ok' => false, 'error' => t('Page does not exist.')], 404);
        }
        $raw = (string) ($_POST['clipboard'] ?? '');
        $decoded = strlen($raw) <= ElementClipboard::MAX_LENGTH ? json_decode($raw, true) : null;
        $package = ElementClipboard::parse($decoded);
        if ($package === null) {
            return Response::json(['ok' => false, 'error' => t('The clipboard does not contain Talea elements.')], 400);
        }
        $admin = $this->app->auth()->isAdmin();
        $canCode = $this->app->auth()->canWriteCode();
        // an editor's code elements (and the demo's) are left out by Build::sanitize, with its own note
        $code = !$canCode || ElementClipboard::isSigned($decoded, (new Antispam($this->db, $this->app->settings()))->key());
        [$elements, $created, $images, $droppedCode] = ElementClipboard::import($this->app->settings(), $package, $this->request->origin(), $admin, $code, $canCode);
        [$build, $errors] = Build::sanitize(['children' => $elements], $canCode);
        $messages = array_values($errors);
        if ($droppedCode > 0) {
            array_unshift($messages, t('Custom HTML elements left out: %d – code is pasted only from a copy an administrator made on this site.', $droppedCode));
        }
        if ($build['children'] === []) {
            return Response::json(['ok' => false, 'error' => t('None of the elements could be inserted.') . ($messages !== [] ? ' ' . implode(' ', array_slice($messages, 0, 3)) : '')], 400);
        }
        if ($created['classes'] > 0 || $created['components'] > 0) {
            $messages[] = t('New classes: %d, new components: %d (those the site already had were kept).', $created['classes'], $created['components']);
        } elseif (!$admin && ($package['classes'] !== [] || $package['components'] !== [])) {
            $messages[] = t('Its classes and components were not imported – only an administrator can add them.');
        }
        if ($images > 0) {
            $messages[] = str_starts_with($package['site'], 'https://')
                ? t('%d images still load from %s – replace them with files from this site’s Media.', $images, $package['site'])
                : t('%d images were left out – the media of the other site are not available here.', $images);
        }

        return Response::json(['ok' => true, 'elements' => $build['children'], 'notes' => $messages, 'classes' => $this->loadBuilderClasses(),
            'components' => \Talea\Admin\Modules\Components::listForEditor($this->db)]);
    }

    /** Discards the work-in-progress changes: the editor returns to the published build. */
    protected function actionBuildDiscard(): Response
    {
        $target = $this->request->isPost() ? $this->loadBuildTarget() : null;
        if ($target === null || $target['build'] === null) {
            return Response::json(['ok' => false, 'error' => t('There is no published version yet – nothing to revert to.')], 400);
        }
        $this->saveDraft($target, null);

        $build = Build::fromJson($target['build']);

        return Response::json(['ok' => true, 'build' => $build, 'errors' => $this->buildErrors($target, $build), 'version' => self::computeBuildVersion($target['build'])]);
    }

    /** A section from the library as new elements (JSON) in the target's language; missing classes it uses are created. */
    protected function actionBuildSection(): Response
    {
        $target = $this->request->isPost() ? $this->loadBuildTarget() : null;
        $section = $target !== null ? Library::section($this->request->get('key'), $target['language']) : null;
        if ($section === null) {
            return Response::json(['ok' => false, 'error' => t('The section is not in the library.')], 404);
        }
        Library::createClasses($this->db, $section['classes']);

        return Response::json(['ok' => true, 'element' => $section['element'], 'classes' => $this->loadBuilderClasses()]);
    }

    /** @return list<array{id:string, name:string, element:array<string, mixed>}> the site's custom sections (panel Add → My sections) */
    public static function listMySections(\Talea\Core\Db $db): array
    {
        return array_values(array_filter(array_map(fn (array $r): ?array => is_array($p = json_decode((string) $r['element'], true)) ? ['id' => $r['public_id'], 'name' => $r['name'], 'element' => $p] : null,
            $db->all('SELECT section_id, public_id, name, element FROM {sections} ORDER BY name LIMIT 200'))));
    }

    /** Saves the selected element to the custom section library (it goes through the validator like every build). */
    protected function actionBuildSaveSection(): Response
    {
        $name = mb_substr(trim($this->request->post('name')), 0, 100);
        $element = json_decode((string) ($_POST['element'] ?? ''), true);
        if (!$this->request->isPost() || $name === '' || !is_array($element)) {
            return Response::json(['ok' => false, 'error' => t('The section needs a name.')], 400);
        }
        [$build] = Build::sanitize(['children' => [$element]], $this->app->auth()->canWriteCode());
        if (($build['children'][0] ?? null) === null) {
            return Response::json(['ok' => false, 'error' => t('The element could not be saved.')], 400);
        }
        $this->db->insert('sections', ['name' => $name, 'element' => (string) json_encode($build['children'][0], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => date('Y-m-d H:i:s')]);
        ChangeLog::write($this->app, static::IDENT, 'section saved to library', $name);

        return Response::json(['ok' => true, 'sections' => self::listMySections($this->db)]);
    }

    protected function actionBuildDeleteSection(): Response
    {
        if (!$this->request->isPost() || !$this->app->auth()->isAdmin()) {
            return Response::json(['ok' => false, 'error' => t('Only an administrator can remove sections.')], 403);
        }
        $this->db->delete('sections', ['section_id' => $this->idParam('section_id', 'sections')]);

        return Response::json(['ok' => true, 'sections' => self::listMySections($this->db)]);
    }

    /** Saving or deleting a shared class (JSON). */
    protected function actionBuildClass(): Response
    {
        if (!$this->request->isPost()) {
            return Response::json(['ok' => false], 405);
        }
        $name = $this->request->post('name');
        if (Build::isReservedClass($name)) {
            return Response::json(['ok' => false, 'error' => t('Class names starting with “tl-” are reserved for Talea.')], 400);
        }
        if (!preg_match(Build::CLASS_PATTERN, $name)) {
            return Response::json(['ok' => false, 'error' => t('Class name: lowercase letters without accents, digits and hyphens (e.g. card, card--highlighted).')], 400);
        }
        if ($this->request->post('usage') === '1') {
            return Response::json(['ok' => true, 'usage' => $this->findClassUsages($name)]);
        }
        if (!$this->app->auth()->isAdmin()) {
            // a shared class changes the look of all pages (through the draft look) – so only the administrator edits,
            // renames and deletes it
            return Response::json(['ok' => false, 'error' => t('Only an administrator edits a shared class – a change applies to the whole website at once. Set the look of a single element in its style.')], 403);
        }
        if (($lock = \Talea\Core\LookFamily::classRefusal($this->db, $name)) !== null) {
            return Response::json(['ok' => false, 'error' => $lock], 403); // a class the parent of a look family hands down
        }
        // saving, renaming and deleting start from the version the editor has (the same protection as the draft's)
        $current = \Talea\Core\Look::classes($this->db, $this->app->settings(), true)[$name] ?? null;
        if (($conflict = $this->versionConflict(self::computeClassVersion($current), fn (): array => ['classes' => $this->loadBuilderClasses(),
            'error' => t('Someone else has changed this class in the meantime (or you changed it in another window).')])) !== null) {
            return $conflict;
        }
        if (($new = $this->request->post('new_name')) !== '') {
            // renaming: the class row and all builds that use it (pages, site parts, collection item templates, components, my sections)
            if (Build::isReservedClass($new)) {
                return Response::json(['ok' => false, 'error' => t('Class names starting with “tl-” are reserved for Talea.')], 400);
            }
            if (!preg_match(Build::CLASS_PATTERN, $new) || $this->db->value('SELECT 1 FROM {classes} WHERE name = ?', [$new]) !== null) {
                return Response::json(['ok' => false, 'error' => t('The new name must be unused and written in lowercase without accents (e.g. card-large).')], 400);
            }
            $this->db->update('classes', ['name' => $new, 'updated_at' => date('Y-m-d H:i:s')], ['name' => $name]);
            \Talea\Core\Look::renameClass($this->app->settings(), $name, $new);
            // components are shared by the sites of an owner: only this site's own are rewritten
            foreach (self::BUILD_SOURCES as $table => [$key, $columns]) {
                $keys = (array) $key; // site_parts: one row per type, language and variant – never write by the type alone
                foreach ($this->db->all('SELECT ' . implode(', ', $keys) . ', ' . implode(', ', $columns) . ' FROM {' . $table . '} WHERE (' . implode(' OR ', array_map(fn (string $s): string => $s . ' LIKE ?', $columns)) . ')'
                    . ($table === 'components' ? ' AND site_id = ' . \Talea\Core\Sites::currentId($this->db) : ''), array_fill(0, count($columns), '%"' . $name . '"%')) as $r) {
                    $change = [];
                    foreach ($columns as $s) {
                        if ($r[$s] !== null && str_contains($r[$s], '"' . $name . '"')) {
                            $change[$s] = self::renameClass((string) $r[$s], $name, $new);
                        }
                    }
                    if ($change !== []) {
                        $this->db->update($table, $change, array_intersect_key($r, array_flip($keys)));
                    }
                }
            }
            \Talea\Front\Cache::clear();

            return Response::json(['ok' => true, 'classes' => $this->loadBuilderClasses(), 'name' => $new]);
        }
        // the class goes to the draft look (Core\Look): the builder shows it, visitors see it once the look is published
        if ($this->request->post('delete') === '1') {
            \Talea\Core\Look::setClass($this->app->settings(), $name, null);
        } else {
            $errors = [];
            $discarded = [];
            $style = Style::sanitize(json_decode((string) ($_POST['style'] ?? ''), true), $name, $errors, true);
            $css = Style::customCss($this->request->post('css'), $discarded);
            \Talea\Core\Look::setClass($this->app->settings(), $name, ['style' => $style, 'css' => $css]);
            if ($errors !== [] || $discarded !== []) {
                return Response::json(['ok' => true, 'draft' => true, 'classes' => $this->loadBuilderClasses(), 'errors' => $errors + array_map(fn (string $d): string => t('Declaration not allowed: %s', $d), $discarded)]);
            }
        }

        return Response::json(['ok' => true, 'draft' => true, 'classes' => $this->loadBuilderClasses()]);
    }

    /** Tables with builds: table => [key (a column or the columns of a composite key), columns with the build JSON]. */
    private const array BUILD_SOURCES = [
        'pages' => ['page_id', ['build', 'build_draft']], 'site_parts' => [['type', 'language', 'variant'], ['build', 'build_draft']], 'collections' => ['collection_id', ['build', 'build_draft']],
        'components' => ['component_id', ['build', 'build_draft']], 'sections' => ['section_id', ['element']],
    ];

    /** Renames the class in the "classes" array of all build elements (JSON) – other occurrences of the text stay. */
    private static function renameClass(string $json, string $old, string $new): string
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return $json;
        }
        $walk = function (array $x) use (&$walk, $old, $new): array {
            if (isset($x['classes']) && is_array($x['classes'])) {
                $x['classes'] = array_map(fn (mixed $t): mixed => $t === $old ? $new : $t, $x['classes']);
            }
            foreach ($x as $k => $v) {
                if (is_array($v)) {
                    $x[$k] = $walk($v);
                }
            }

            return $x;
        };

        return (string) json_encode($walk($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return list<string> where the class is used (names of pages, site parts, collections, components, my sections) */
    private function findClassUsages(string $name): array
    {
        $pattern = '%"classes":[%"' . addcslashes($name, '%_\\') . '"%';
        $whereParts = [];
        foreach ($this->db->all('SELECT title FROM {pages} WHERE deleted_at IS NULL AND (build LIKE ? OR build_draft LIKE ?)', [$pattern, $pattern]) as $r) {
            $whereParts[] = t('page') . ' ' . $r['title'];
        }
        foreach ($this->db->all('SELECT type, name FROM {site_parts} WHERE build LIKE ? OR build_draft LIKE ?', [$pattern, $pattern]) as $r) {
            $whereParts[] = t('site part') . ' ' . ($r['name'] !== '' ? $r['name'] : $r['type']);
        }
        foreach ([['collections', 'name', 'collection'], ['components', 'name', 'component']] as [$table, $column, $kind]) {
            $visible = $table === 'components' ? ' AND ' . \Talea\Core\Sites::visible($this->db) : '';
            foreach ($this->db->all('SELECT ' . $column . ' AS n FROM {' . $table . '} WHERE (build LIKE ? OR build_draft LIKE ?)' . $visible, [$pattern, $pattern]) as $r) {
                $whereParts[] = t($kind) . ' ' . $r['n'];
            }
        }

        return array_values(array_unique($whereParts));
    }

    /** Published versions (JSON for the Versions dialog). */
    protected function actionBuildVersions(): Response
    {
        $target = $this->loadBuildTarget();

        // date in the admin format (format_date()), not the browser's – in English it otherwise came out as the American 9/25/2026, 9:43:45 AM
        return Response::json(['revisions' => $target === null ? [] : array_map(fn (array $r): array => ['revision_id' => (int) $r['revision_id'], 'when' => format_date($r['created_at'], true), 'who' => $r['user_name']], Publisher::listAll($this->db, $target['revisions']))]);
    }

    /** What changed since a published version: its text against the current draft (JSON for the Versions dialog). */
    protected function actionBuildCompare(): Response
    {
        $target = $this->loadBuildTarget();
        $diff = $target !== null ? Publisher::compare($this->db, $target['revisions'], $this->request->getInt('revision_id'), $target['draft'] ?? $target['build']) : null;
        if ($diff === null) {
            return Response::json(['ok' => false, 'error' => t('The version does not exist.')], 404);
        }

        return Response::json(['ok' => true] + $diff);
    }

    /** Runs the logic of a form element of the draft with answers by field key (JSON): the same answer as MCP try_form. */
    protected function actionBuildFormTry(): Response
    {
        $target = $this->loadBuildTarget();
        $answers = json_decode($this->request->get('answers'), true);
        try {
            $build = $target === null ? throw new \InvalidArgumentException(t('Page does not exist.')) : (Build::fromJson($target['draft'] ?? $target['build']) ?? ['v' => Build::VERSION, 'children' => []]);

            return Response::json(\Talea\Builder\Elements\Form::tryOut($build, $this->request->get('element'), is_array($answers) ? $answers : []));
        } catch (\InvalidArgumentException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], 404);
        }
    }

    /** An older version is loaded into the draft; it is published only with the Publish button. */
    protected function actionBuildRestore(): Response
    {
        $target = $this->request->isPost() ? $this->loadBuildTarget() : null;
        $build = $target !== null ? Publisher::load($this->db, $target['revisions'], $this->request->postInt('revision_id')) : null;
        if ($build === null) {
            return Response::json(['ok' => false, 'error' => t('The version does not exist.')], 404);
        }
        $this->saveDraft($target, $build);

        $loaded = Build::fromJson($build);

        return Response::json(['ok' => true, 'build' => $loaded, 'errors' => $this->buildErrors($target, $loaded), 'version' => self::computeBuildVersion($build)]);
    }

    /** Hash of the content the editor last saw on the server (the draft, otherwise the published build). */
    private static function computeBuildVersion(?string $json): string
    {
        return substr(md5((string) $json), 0, 16);
    }

    /** The same for a shared class: its style and CSS, in whatever key order the database gives them; 'new' = there is no such class. */
    private static function computeClassVersion(?array $class): string
    {
        if ($class === null) {
            return 'new';
        }
        $sorted = function (mixed $value) use (&$sorted): mixed {
            if (!is_array($value) && !$value instanceof \stdClass) {
                return $value;
            }
            $value = (array) $value;
            ksort($value);

            return array_map($sorted, $value);
        };

        return self::computeBuildVersion((string) json_encode([$sorted($class['style']), $class['css']]));
    }

    /**
     * Protection against overwriting someone else's changes: the editor sends the hash of the version it is based on. When
     * the content has changed in the meantime (another editor, Claude via MCP, a second tab), it is rejected and the editor
     * offers to load the newer one, or to overwrite.
     *
     * @param \Closure(): array<string, mixed> $newer the message and what "load newer" needs
     */
    private function versionConflict(string $current, \Closure $newer): ?Response
    {
        $version = $this->request->post('version');
        if ($version === '' || $this->request->post('overwrite') === '1' || hash_equals($current, $version)) {
            return null;
        }

        return Response::json(['ok' => false, 'conflict' => true, 'version' => $current] + $newer(), 409);
    }

    private function checkVersionConflict(array $target): ?Response
    {
        return $this->versionConflict(self::computeBuildVersion($target['draft'] ?? $target['build']), function () use ($target): array {
            // the marker of a page text only opened (from_text) stays on the server; the version is that of the stored JSON, marker included
            $newer = Build::fromJson(Publisher::withoutMarker($target['draft'] ?? $target['build']));

            return ['build' => $newer, 'errors' => $this->buildErrors($target, $newer),
                'error' => t('Someone else has edited this page in the meantime (or you opened it in another window).')];
        });
    }

    /**
     * Schema labels (names of elements, fields, style properties and their options) into the admin language. The default
     * content of elements is not translated – it is in the page language (ElementSchema::schema).
     */
    private static function translateSchema(array $schema): array
    {
        $field = function (array $properties) use (&$field): array {
            foreach ($properties as $key => $d) {
                $properties[$key]['label'] = t((string) ($d['label'] ?? ''));
                if (isset($d['note'])) {
                    $properties[$key]['note'] = t((string) $d['note']);
                }
                if (isset($d['options'])) {
                    $properties[$key]['options'] = array_map(fn (string $m): string => t($m), $d['options']);
                }
                if (isset($d['fields'])) {
                    $properties[$key]['fields'] = $field($d['fields']);
                }
            }

            return $properties;
        };
        foreach ($schema['elements'] as $i => $p) {
            $schema['elements'][$i] = ['name' => t($p['name']), 'description' => t($p['description']), 'group' => t($p['group']), 'properties' => $field($p['properties'])] + $p;
        }
        $schema['style'] = $field($schema['style']);
        $schema['style_groups'] = array_map(fn (string $s): string => t($s), $schema['style_groups']);

        return $schema;
    }

    /** AI assistant: a new section from a description (JSON with elements to insert). */
    protected function actionBuildAiSection(): Response
    {
        $target = $this->request->isPost() ? $this->loadBuildTarget() : null;
        $assistant = new \Talea\Core\Assistant($this->app->settings());
        if ($target === null || !$assistant->isReady()) {
            return Response::json(['ok' => false, 'error' => t('The writing assistant is not enabled (Features).')], 400);
        }
        try {
            $html = \Talea\Core\Language::runWith($target['language'], fn (): string => $assistant->suggestSection($this->request->post('prompt'), $target['language'], $target['title']));
        } catch (\RuntimeException $e) {
            return Response::json(['ok' => false, 'error' => t($e->getMessage())], 502);
        }
        ['build' => $build, 'notes' => $messages] = \Talea\Builder\HtmlConverter::saveToSite($this->db, $html, false);
        [$clean] = Build::sanitize($build, $this->app->auth()->canWriteCode());
        if ($clean['children'] === []) {
            return Response::json(['ok' => false, 'error' => t('The assistant did not return a usable section. Try refining the description.')], 502);
        }

        return Response::json(['ok' => true, 'elements' => $clean['children'], 'classes' => $this->loadBuilderClasses(), 'notes' => $messages]);
    }

    /**
     * The Ask box (#31, Builder\AskBox): a short request edits the DRAFT of the target; nothing is published. Only on the click, the
     * structure and texts of the target go to the provider. Guardrails of the site owner apply (protected pages, change limit),
     * the change is journaled as a session of its own (undo in Change log → sessions) and logged as made by the assistant with
     * the request as the reason.
     */
    protected function actionBuildAsk(): Response
    {
        $target = $this->request->isPost() ? $this->loadBuildTarget() : null;
        $assistant = new \Talea\Core\Assistant($this->app->settings());
        if ($target === null || !$assistant->isReady()) {
            return Response::json(['ok' => false, 'error' => t('The writing assistant is not enabled (Features).')], 400);
        }
        if (($conflict = $this->checkVersionConflict($target)) !== null) {
            return $conflict;
        }
        $refusal = \Talea\Core\Guardrails::assistantRefusal($this->app, isset($target['row']['page_id']) ? (int) $target['row']['page_id'] : null);
        if ($refusal !== null) {
            return Response::json(['ok' => false, 'error' => $refusal], 403);
        }
        $request = \Talea\Core\Guardrails::reason($this->request->post('request'));
        try {
            $result = \Talea\Builder\AskBox::run($this->app, $assistant, Build::fromJson($target['draft'] ?? $target['build']), $request, $this->request->post('selected'), $target['title'], $target['language']);
        } catch (\RuntimeException $e) {
            return Response::json(['ok' => false, 'error' => t($e->getMessage())], 502);
        }
        if (!$result['changed']) {
            return Response::json(['ok' => false, 'error' => $result['summary'] !== '' ? $result['summary'] : t('The assistant found nothing to change. Try asking in other words.')], 422);
        }
        $json = Build::toJson($result['build']);
        $user = $this->app->auth()->user();
        $this->db->journal = \Talea\Core\AgentJournal::start($this->db, mb_substr('Assistant: ' . ((string) ($user['name'] ?? '') ?: (string) ($user['username'] ?? '')) . ' – ' . $request, 0, 100), 'ask', true, (int) $this->app->auth()->id());
        try {
            $this->saveDraft($target, $json);
        } finally {
            $session = $this->db->journal?->session;
            $this->db->journal = null;
        }
        // only messages at an element's path go to the editor; skipped operations (keys `op`, `op[1]`) have no element to point at
        $pathErrors = array_filter($result['errors'], fn (string $key): bool => str_starts_with($key, 'children['), ARRAY_FILTER_USE_KEY);
        ChangeLog::write($this->app, 'assistant', 'ask', mb_substr($target['title'], 0, 120) . ': ' . $result['summary'], $request);

        return Response::json(['ok' => true, 'build' => $result['build'], 'summary' => $result['summary'], 'errors' => $this->buildErrors($target, $result['build'], $pathErrors), 'version' => self::computeBuildVersion($json), 'session' => $session ?? 0]);
    }

    /** AI assistant: rewrite of an element's text (shorter, longer, more formal…). Saves nothing – the editor inserts the text as a regular change. */
    protected function actionBuildAiText(): Response
    {
        $assistant = new \Talea\Core\Assistant($this->app->settings());
        if (!$this->request->isPost() || !$assistant->isReady()) {
            return Response::json(['ok' => false, 'error' => t('The writing assistant is not enabled (Features).')], 400);
        }
        try {
            $text = $assistant->rewrite((string) ($_POST['text'] ?? ''), $this->request->post('instruction'), $this->request->post('html') === '1');
        } catch (\RuntimeException $e) {
            return Response::json(['ok' => false, 'error' => t($e->getMessage())], 502);
        }

        return Response::json(['ok' => true, 'text' => $text]);
    }

    /** @return array<string, array{style: array<string, mixed>|\stdClass, css: string, version: string}> */
    protected function loadBuilderClasses(): array
    {
        // with the draft look: the builder works on what will be published
        return array_map(fn (array $c): array => ['style' => $c['style'] ?: new \stdClass(), 'css' => $c['css'], 'version' => self::computeClassVersion($c)], \Talea\Core\Look::classes($this->db, $this->app->settings(), true));
    }

    protected function contentLanguage(string $column): string
    {
        return Language::ofContent($this->app->settings(), $column);
    }
}
