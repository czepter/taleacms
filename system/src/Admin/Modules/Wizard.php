<?php

declare(strict_types=1);

namespace Talea\Admin\Modules;

use Talea\Admin\Module;
use Talea\Builder\DesignSystem;
use Talea\Builder\Looks;
use Talea\Core\Assistant;
use Talea\Core\Blueprint;
use Talea\Core\Extensions;
use Talea\Core\Guardrails;
use Talea\Core\Language;
use Talea\Core\LookFamily;
use Talea\Core\Onboarding;
use Talea\Core\OnboardingPreview;
use Talea\Core\Response;
use Talea\Core\SiteWizard;

/**
 * Split-screen site onboarding (TALEA-205): one question on the left, live preview on the right following every input.
 * Steps: (1) Name (required), Logo (optional, PNG/JPG/SVG/WebP), Topic; (2) Features; (3) Look with accent colour,
 * button corners, button style, font, "All 14 looks" gallery, and the AI path ("Choose a look / Let AI draft it").
 * Look-family child sites skip the Look step. Unsaved values live only in the admin session and are persisted on finish;
 * nothing is published automatically.
 */
final class Wizard extends Module
{
    public const string IDENT = 'wizard';
    public const string NAME = 'Site wizard';
    public const string GROUP = 'Settings';
    public const string ICON = 'templates';
    public const bool ADMIN_ONLY = true;
    public const string PARENT = 'business';
    public const string HUB = 'business';

    /** Main split-screen onboarding entry (step 1, 2 or 3). */
    protected function actionList(): Response
    {
        $isFamilyChild = LookFamily::parent($this->db) !== null;
        $totalSteps = $isFamilyChild ? 2 : 3;
        $step = max(1, min($totalSteps, $this->request->getInt('step', 1)));
        $state = $this->loadStateWithQuery();

        return $this->renderStep($step, $state, $isFamilyChild);
    }

    /** Backwards-compatible route for step 2 (Features). */
    protected function actionFeatures(): Response
    {
        $isFamilyChild = LookFamily::parent($this->db) !== null;

        return $this->renderStep(2, $this->loadStateWithQuery(), $isFamilyChild);
    }

    /** Backwards-compatible route for step 3 (Look / AI choice; step 2 for look-family children). */
    protected function actionStart(): Response
    {
        $isFamilyChild = LookFamily::parent($this->db) !== null;

        return $this->renderStep($isFamilyChild ? 2 : 3, $this->loadStateWithQuery(), $isFamilyChild);
    }

    /** Handles step navigation (Next / Back) via POST, storing unsaved values in the admin session only. */
    protected function actionStep(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back();
        }
        $isFamilyChild = LookFamily::parent($this->db) !== null;
        $totalSteps = $isFamilyChild ? 2 : 3;
        $fromStep = max(1, min($totalSteps, $this->request->postInt('step', 1)));
        $go = $this->request->post('go');
        $state = OnboardingPreview::save($this->app, $this->readStepInput($fromStep));

        if ($go === 'back') {
            return Response::redirect($this->url('', ['step' => max(1, $fromStep - 1)]));
        }
        if ($fromStep === 1 && $state['name'] === '') {
            return $this->renderStep(1, $state, $isFamilyChild, t('Enter a name for your website.'));
        }
        if ($fromStep >= $totalSteps) {
            return $this->finishManual($state);
        }

        return Response::redirect($this->url('', ['step' => $fromStep + 1]));
    }

    /** Updates unsaved onboarding values in the admin session and returns token CSS for instant live preview (JSON). */
    protected function actionPreviewState(): Response
    {
        if (!$this->request->isPost()) {
            return Response::json(['ok' => false], 405);
        }
        $step = $this->request->postInt('step', 0);
        $input = $step > 0 ? $this->readStepInput($step) : $this->readAllPreviewInput();
        $state = OnboardingPreview::save($this->app, $input);
        $isFamilyChild = LookFamily::parent($this->db) !== null;
        $look = Looks::get((string) $state['look']);
        $ds = OnboardingPreview::designSystem($state);

        return Response::json([
            'ok' => true,
            'state' => $state,
            'css' => $isFamilyChild ? '' : DesignSystem::css($ds, $this->app->request->basePath()),
            'look' => $look === null ? null : [
                'key' => $look['key'],
                'name' => $look['name'],
                'palettes' => array_map(fn (array $p): string => (string) $p['colors']['primary'], $look['palettes']),
            ],
        ]);
    }

    /** Uploads a temporary onboarding logo (PNG/JPG/SVG/WebP) into private storage bound to the admin session. */
    protected function actionUploadLogo(): Response
    {
        $json = $this->wantsJson();
        if (!$this->request->isPost()) {
            return $json ? Response::json(['ok' => false], 405) : $this->back();
        }
        try {
            $logo = OnboardingPreview::uploadLogo($this->app, $_FILES['logo'] ?? []);
        } catch (\PDOException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            $message = t($e->getMessage());

            return $json ? Response::json(['ok' => false, 'error' => $message], 400) : $this->back($message, '', ['step' => 1], 'error');
        }

        return $json ? Response::json(['ok' => true, 'logo' => $logo]) : Response::redirect($this->url('', ['step' => 1]));
    }

    /** Removes the temporary (or marks existing) logo in the onboarding session. */
    protected function actionRemoveLogo(): Response
    {
        $json = $this->wantsJson();
        if (!$this->request->isPost()) {
            return $json ? Response::json(['ok' => false], 405) : $this->back();
        }
        OnboardingPreview::removeLogo($this->app);

        return $json ? Response::json(['ok' => true]) : Response::redirect($this->url('', ['step' => 1]));
    }

    /** Serves the temporary onboarding logo only to the admin who uploaded it on this site. */
    protected function actionLogo(): Response
    {
        $file = OnboardingPreview::logoFile($this->app, $this->request->get('token'));
        if ($file === null) {
            return new Response('Not found', 404, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex']);
        }
        $headers = [
            'Content-Type' => $file['content_type'],
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
        ];
        if ($file['ext'] === 'svg') {
            $headers['Content-Security-Policy'] = "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox";
        }

        return new Response((string) file_get_contents($file['path']), 200, $headers);
    }

    /** All 14 looks gallery (also no-JS fallback for "View all 14 looks"). */
    protected function actionLooks(): Response
    {
        if (LookFamily::parent($this->db) !== null) {
            return Response::redirect($this->url('', ['step' => 2]));
        }
        $state = $this->loadStateWithQuery();
        $looks = Looks::ranked((string) $state['topic']);

        return $this->shell('looks', 'All looks', [
            'state' => $state,
            'looks' => $looks,
            'library' => DesignSystem::libraryFonts(),
            'step' => 3,
            'totalSteps' => 3,
            'previewUrl' => $this->previewUrl(),
        ]);
    }

    /** Picks a look from the gallery (GET fallback) and returns to step 3 with that look active. */
    protected function actionLook(): Response
    {
        if (LookFamily::parent($this->db) !== null) {
            return Response::redirect($this->url('', ['step' => 2]));
        }
        $key = $this->request->get('key');
        if (Looks::get($key) === null) {
            return $this->back('The look does not exist.', 'looks', [], 'error');
        }
        OnboardingPreview::save($this->app, ['look' => $key, 'palette' => $this->request->getInt('palette', 0)]);

        return Response::redirect($this->url('', ['step' => 3]));
    }

    /** Saves the onboarding result as drafts (name, optional logo, features, draft look, hidden starter pages). Never publishes. */
    protected function actionUse(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back();
        }
        $isFamilyChild = LookFamily::parent($this->db) !== null;
        $totalSteps = $isFamilyChild ? 2 : 3;
        $current = OnboardingPreview::state($this->app);
        $posted = [];
        if ($this->request->hasPost('name')) {
            $posted['name'] = $this->request->post('name');
        }
        if ($this->request->hasPost('topic')) {
            $posted['topic'] = $this->request->post('topic');
        }
        if (isset($_POST['features_present']) || isset($_POST['features'])) {
            $posted['features'] = $_POST['features'] ?? [];
        }
        if (!$isFamilyChild) {
            if ($this->request->post('key') !== '') {
                $posted['look'] = $this->request->post('key');
            } elseif ($this->request->post('look') !== '') {
                $posted['look'] = $this->request->post('look');
            }
            if ($this->request->hasPost('palette')) {
                $posted['palette'] = $this->request->postInt('palette', 0);
            }
            if ($this->request->hasPost('button_radius')) {
                $posted['button_radius'] = $this->request->post('button_radius');
            }
            if ($this->request->hasPost('button_style')) {
                $posted['button_style'] = $this->request->post('button_style');
            }
            if ($this->request->hasPost('font_choice')) {
                $posted['font_choice'] = $this->request->post('font_choice');
            }
        }
        $state = OnboardingPreview::save($this->app, $posted + $current);
        if ($this->request->post('go') === 'back') {
            $fromStep = max(1, min($totalSteps, $this->request->postInt('step', $totalSteps)));

            return Response::redirect($this->url('', ['step' => max(1, $fromStep - 1)]));
        }
        if ($state['name'] === '') {
            return $this->renderStep(1, $state, $isFamilyChild, t('Enter a name for your website.'));
        }

        return $this->finishManual($state);
    }

    /** AI path questions inside the split-screen shell. Nothing is sent to any provider here. */
    protected function actionAi(): Response
    {
        $state = $this->loadStateWithQuery();
        $s = $this->app->settings();
        $assistant = new Assistant($s);
        $isFamilyChild = LookFamily::parent($this->db) !== null;
        $values = $this->aiValues($state);

        return $this->shell('ai', 'Let AI draft it', [
            'ready' => $assistant->isReady(),
            'assistantEnabled' => Extensions::isEnabled($s, 'assistant'),
            'provider' => Assistant::PROVIDERS[$s->get('ai_provider')][0] ?? Assistant::PROVIDERS['anthropic'][0],
            'blueprints' => Blueprint::available(),
            'languages' => $this->languages(),
            'values' => $values,
            'answers' => ['topic' => (string) $state['topic'], 'features' => (array) $state['features']],
            'state' => $state,
            'step' => $isFamilyChild ? 2 : 3,
            'totalSteps' => $isFamilyChild ? 2 : 3,
            'isFamilyChild' => $isFamilyChild,
            'previewUrl' => $this->previewUrl(),
            'error' => '',
        ]);
    }

    /** Sends the answers to the AI provider on click only; returns a plan to review or an inline error with return path. */
    protected function actionPlan(): Response
    {
        $json = $this->wantsJson();
        if (!$this->request->isPost()) {
            return $json ? Response::json(['ok' => false], 405) : $this->back();
        }
        $answers = SiteWizard::answers($this->request, $this->app->settings());
        $onboarding = $this->answers();
        if ($answers['name'] === '') {
            return $this->aiError(t('Enter the name of your business.'), $answers, $onboarding, $json);
        }
        if (($refusal = Guardrails::assistantRefusal($this->app)) !== null) {
            return $this->aiError($refusal, $answers, $onboarding, $json);
        }
        set_time_limit(180);
        try {
            $plan = SiteWizard::plan($this->app, $answers);
        } catch (\PDOException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            return $this->aiError(t($e->getMessage()), $answers, $onboarding, $json);
        }

        return $this->review($answers, $plan, $onboarding, $json);
    }

    /** Applies the reviewed AI plan as drafts. Keeps created pages on partial failure so only missing pages are retried. */
    protected function actionApply(): Response
    {
        $json = $this->wantsJson();
        if (!$this->request->isPost()) {
            return $json ? Response::json(['ok' => false], 405) : $this->back();
        }
        $answers = SiteWizard::answers($this->request, $this->app->settings());
        $onboarding = $this->answers();
        $pages = [];
        foreach ((array) ($_POST['pages'] ?? []) as $page) {
            if (is_array($page) && !empty($page['use'])) {
                $pages[] = ['title' => (string) ($page['title'] ?? ''), 'brief' => (string) ($page['brief'] ?? '')];
            }
        }
        $isFamilyChild = LookFamily::parent($this->db) !== null;
        $plan = [
            'blueprint' => isset(Blueprint::available()[$this->request->post('plan_blueprint')]) ? $this->request->post('plan_blueprint') : '',
            'look' => !$isFamilyChild && isset(Looks::all()[$this->request->post('plan_look')]) ? $this->request->post('plan_look') : '',
            'pages' => SiteWizard::pages($pages),
        ];
        if ($answers['name'] === '') {
            return $this->aiError(t('Enter the name of your business.'), $answers, $onboarding, $json);
        }
        if (($refusal = Guardrails::assistantRefusal($this->app)) !== null) {
            return $this->aiError($refusal, $answers, $onboarding, $json);
        }
        set_time_limit(600);
        $previewState = OnboardingPreview::read($this->app);
        $result = SiteWizard::apply($this->app, $answers, $plan, $previewState);
        $features = Onboarding::features($_POST['features'] ?? []);
        if ($features !== []) {
            Extensions::save($this->app->settings(), array_values(array_unique([
                ...Extensions::enabled($this->app->settings()),
                ...array_filter(array_map(fn (string $f): string => Onboarding::FEATURES[$f][1], $features)),
            ])));
        }
        OnboardingPreview::clear($this->app);

        return $this->renderDone($result, $answers, $onboarding, $json);
    }

    /** Retries only the missing/failed pages from a partial AI run; already created draft pages remain untouched. */
    protected function actionRetryPages(): Response
    {
        $json = $this->wantsJson();
        if (!$this->request->isPost()) {
            return $json ? Response::json(['ok' => false], 405) : $this->back();
        }
        $answers = SiteWizard::answers($this->request, $this->app->settings());
        $onboarding = $this->answers();
        if (($refusal = Guardrails::assistantRefusal($this->app)) !== null) {
            return $this->aiError($refusal, $answers, $onboarding, $json);
        }
        $missing = [];
        foreach ((array) ($_POST['pages'] ?? []) as $page) {
            if (is_array($page)) {
                $missing[] = ['title' => (string) ($page['title'] ?? ''), 'brief' => (string) ($page['brief'] ?? '')];
            }
        }
        $missing = SiteWizard::pages($missing);
        set_time_limit(600);
        $retry = SiteWizard::applyPages($this->app, $answers, $missing);

        // Keep previously created pages visible alongside newly created ones
        $existingPages = [];
        foreach ((array) ($_POST['created_pages'] ?? []) as $item) {
            if (!is_array($item) || !is_string($item['id'] ?? null) || !\Talea\Core\Uuid::valid($item['id'])) {
                continue;
            }
            $row = $this->db->byPublicId('pages', $item['id']);
            if ($row !== null && $row['deleted_at'] === null) {
                $existingPages[] = [
                    'id' => (string) $row['public_id'],
                    'title' => (string) $row['title'],
                    'url' => $this->app->url('admin.php?module=pages&action=builder&id=' . $row['public_id']),
                    'placeholders' => max(0, (int) ($item['placeholders'] ?? 0)),
                    'unknown_facts' => [],
                ];
            }
        }

        $result = [
            'session' => $retry['session'],
            'blueprint' => mb_substr($this->request->post('done_blueprint'), 0, 100),
            'look' => mb_substr($this->request->post('done_look'), 0, 100),
            'pages' => [...$existingPages, ...$retry['pages']],
            'failed_pages' => $retry['failed_pages'],
            'text' => true,
            'saved' => [],
        ];

        return $this->renderDone($result, $answers, $onboarding, $json);
    }

    /** Hidden fields carrying onboarding topic and features across forms. */
    public function carry(array $answers): string
    {
        $html = '<input type="hidden" name="topic" value="' . e((string) ($answers['topic'] ?? '')) . '">';
        foreach ((array) ($answers['features'] ?? []) as $feature) {
            $html .= '<input type="hidden" name="features[]" value="' . e((string) $feature) . '">';
        }

        return $html;
    }

    /** @param array<string, mixed> $state */
    private function finishManual(array $state): Response
    {
        $result = Onboarding::apply(
            $this->app,
            (string) $state['look'],
            (int) $state['palette'],
            0,
            (array) $state['features'],
            OnboardingPreview::designOverrides($state),
            (string) $state['name'],
            $state,
        );
        if ($result === null) {
            return $this->back('The look does not exist.', '', ['step' => 3], 'error');
        }
        OnboardingPreview::clear($this->app);

        return $this->shell('ready', 'Your drafts are ready.', [
            'result' => $result,
            'preview' => Appearance::sitePreviewUrl($this->app, 24 * 60),
            'previewUrl' => Appearance::sitePreviewUrl($this->app, 60),
            'extensions' => Extensions::CATALOG,
            'step' => 4,
            'totalSteps' => LookFamily::parent($this->db) !== null ? 2 : 3,
            'isDone' => true,
        ]);
    }

    /** @param array<string, mixed> $state */
    private function renderStep(int $step, array $state, bool $isFamilyChild, string $error = ''): Response
    {
        $allLooks = Looks::ranked((string) $state['topic']);
        $featured = array_slice($allLooks, 0, 3, true);
        $selectedKey = (string) $state['look'];
        if (!isset($featured[$selectedKey]) && isset($allLooks[$selectedKey])) {
            $featured = array_slice($featured, 0, 2, true) + [$selectedKey => $allLooks[$selectedKey]];
        }
        $selectedLook = $allLooks[$selectedKey] ?? reset($allLooks);
        $s = $this->app->settings();

        return $this->shell('step', 'Set up your site', [
            'step' => $step,
            'totalSteps' => $isFamilyChild ? 2 : 3,
            'isFamilyChild' => $isFamilyChild,
            'state' => $state,
            'allLooks' => $allLooks,
            'featuredLooks' => $featured,
            'selectedLook' => $selectedLook,
            'library' => DesignSystem::libraryFonts(),
            'ready' => (new Assistant($s))->isReady(),
            'existingLogo' => $s->get('logo'),
            'logoUrl' => $this->activeLogoUrl($state, $s->get('logo')),
            'logoName' => $this->activeLogoName($state, $s->get('logo')),
            'previewUrl' => $this->previewUrl(),
            'error' => $error,
        ]);
    }

    /** @param array<string, string> $answers @param array<string, mixed> $plan @param array{topic: string, features: list<string>} $onboarding */
    private function review(array $answers, array $plan, array $onboarding, bool $json): Response
    {
        $isFamilyChild = LookFamily::parent($this->db) !== null;
        $data = [
            'answers' => $answers,
            'plan' => $plan,
            'blueprints' => Blueprint::available(),
            'looks' => Looks::all(),
            'onboarding' => $onboarding,
            'ready' => (bool) $plan['generated'],
            'isFamilyChild' => $isFamilyChild,
            'provider' => Assistant::PROVIDERS[$this->app->settings()->get('ai_provider')][0] ?? Assistant::PROVIDERS['anthropic'][0],
            'step' => $isFamilyChild ? 2 : 3,
            'totalSteps' => $isFamilyChild ? 2 : 3,
            'previewUrl' => $this->previewUrl(),
        ];
        if ($json) {
            return Response::json(['ok' => true, 'html' => $this->renderPartial('review', $data)]);
        }

        return $this->shell('review', 'Review the plan', $data);
    }

    /** @param array<string, mixed> $result @param array<string, string> $answers @param array{topic: string, features: list<string>} $onboarding */
    private function renderDone(array $result, array $answers, array $onboarding, bool $json): Response
    {
        $isFamilyChild = LookFamily::parent($this->db) !== null;
        $previewSite = Appearance::sitePreviewUrl($this->app, 60);
        $data = [
            'result' => $result,
            'answers' => $answers,
            'onboarding' => $onboarding,
            'undo' => $this->app->url('admin.php?module=changelog&action=sessions'),
            'previewUrl' => $previewSite,
            'step' => 4,
            'totalSteps' => $isFamilyChild ? 2 : 3,
            'isDone' => true,
        ];
        if ($json) {
            return Response::json(['ok' => true, 'html' => $this->renderPartial('done', $data), 'preview_url' => $previewSite]);
        }

        return $this->shell('done', 'Your drafts are ready.', $data);
    }

    /** @param array<string, string> $answers @param array{topic: string, features: list<string>} $onboarding */
    private function aiError(string $message, array $answers, array $onboarding, bool $json): Response
    {
        if ($json) {
            return Response::json(['ok' => false, 'error' => $message], 422);
        }
        $s = $this->app->settings();
        $isFamilyChild = LookFamily::parent($this->db) !== null;

        return $this->shell('ai', 'Let AI draft it', [
            'ready' => (new Assistant($s))->isReady(),
            'assistantEnabled' => Extensions::isEnabled($s, 'assistant'),
            'provider' => Assistant::PROVIDERS[$s->get('ai_provider')][0] ?? Assistant::PROVIDERS['anthropic'][0],
            'blueprints' => Blueprint::available(),
            'languages' => $this->languages(),
            'values' => $answers + $this->values(),
            'answers' => $onboarding,
            'state' => OnboardingPreview::state($this->app),
            'step' => $isFamilyChild ? 2 : 3,
            'totalSteps' => $isFamilyChild ? 2 : 3,
            'isFamilyChild' => $isFamilyChild,
            'previewUrl' => $this->previewUrl(),
            'error' => $message,
        ], 422);
    }

    /** Renders a wizard view inside the standalone split-screen onboarding shell. @param array<string, mixed> $data */
    private function shell(string $template, string $heading, array $data, int $status = 200): Response
    {
        $pane = $this->renderPartial($template, $data);

        return new Response($this->app->view->render('admin/wizard/shell', $data + [
            'app' => $this->app,
            'module' => $this,
            'csrf' => $this->app->session->csrfField(),
            'heading' => t($heading),
            'pane' => $pane,
            'flashes' => $this->app->session->takeFlashes(),
            'isDone' => !empty($data['isDone']),
            'previewUrl' => (string) ($data['previewUrl'] ?? $this->previewUrl()),
        ]), $status);
    }

    /** @param array<string, mixed> $data */
    private function renderPartial(string $template, array $data): string
    {
        return $this->app->view->render('admin/wizard/' . $template, $data + [
            'app' => $this->app,
            'module' => $this,
            'csrf' => $this->app->session->csrfField(),
        ]);
    }

    /** @return array<string, mixed> */
    private function loadStateWithQuery(): array
    {
        $state = OnboardingPreview::state($this->app);
        $patch = [];
        if ($this->request->get('topic') !== '') {
            $patch['topic'] = $this->request->get('topic');
        }
        if (isset($_GET['features']) && is_array($_GET['features'])) {
            $patch['features'] = $_GET['features'];
        }
        if ($patch !== []) {
            $state = OnboardingPreview::save($this->app, $patch);
        }

        return $state;
    }

    /** @return array<string, mixed> */
    private function readStepInput(int $step): array
    {
        if ($step === 1) {
            return [
                'name' => $this->request->post('name'),
                'topic' => $this->request->post('topic'),
            ];
        }
        if ($step === 2) {
            return ['features' => $_POST['features'] ?? []];
        }
        $out = [];
        foreach (['look', 'button_radius', 'button_style', 'font_choice'] as $key) {
            if ($this->request->hasPost($key)) {
                $out[$key] = $this->request->post($key);
            }
        }
        if ($this->request->hasPost('palette')) {
            $out['palette'] = $this->request->postInt('palette', 0);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function readAllPreviewInput(): array
    {
        $out = [];
        foreach (['name', 'topic', 'look', 'button_radius', 'button_style', 'font_choice'] as $key) {
            if ($this->request->hasPost($key)) {
                $out[$key] = $this->request->post($key);
            }
        }
        if ($this->request->hasPost('palette')) {
            $out['palette'] = $this->request->postInt('palette', 0);
        }
        if (isset($_POST['features_present']) || isset($_POST['features'])) {
            $out['features'] = $_POST['features'] ?? [];
        }

        return $out;
    }

    private function previewUrl(): string
    {
        return $this->app->url('') . '?onboarding_preview=1';
    }

    private function wantsJson(): bool
    {
        return $this->request->get('format') === 'json'
            || str_contains(strtolower((string) ($this->request->serverValues()['HTTP_ACCEPT'] ?? '')), 'application/json');
    }

    /** @param array<string, mixed> $state */
    private function activeLogoUrl(array $state, string $storedLogo): string
    {
        if ($state['logo_token'] !== '' && OnboardingPreview::logoFile($this->app, (string) $state['logo_token']) !== null) {
            return OnboardingPreview::logoUrl($this->app, (string) $state['logo_token']);
        }
        if (!empty($state['logo_removed']) || $storedLogo === '') {
            return '';
        }

        return preg_match('#^(https?:)?/#', $storedLogo) === 1 ? $storedLogo : $this->app->url($storedLogo);
    }

    /** @param array<string, mixed> $state */
    private function activeLogoName(array $state, string $storedLogo): string
    {
        if ($state['logo_token'] !== '' && $state['logo_name'] !== '') {
            return (string) $state['logo_name'];
        }
        if (!empty($state['logo_removed']) || $storedLogo === '') {
            return '';
        }

        return basename($storedLogo);
    }

    /** @return array{topic: string, features: list<string>} */
    private function answers(): array
    {
        $from = $this->request->isPost() ? $_POST : $_GET;
        $topic = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags(is_string($from['topic'] ?? null) ? $from['topic'] : ''))), 0, 100);

        return ['topic' => Looks::topic($topic) ?: $topic, 'features' => Onboarding::features($from['features'] ?? [])];
    }

    /** @param array<string, mixed> $state @return array<string, string> */
    private function aiValues(array $state): array
    {
        $topic = (string) ($state['topic'] ?? '');
        $features = (array) ($state['features'] ?? []);
        $base = $this->values();

        return [
            'name' => (string) ($state['name'] !== '' ? $state['name'] : $base['name']),
            'type' => isset(Looks::TOPICS[$topic]) && $topic !== 'other' ? t(Looks::TOPICS[$topic]) : $topic,
            'services' => implode(', ', array_map(fn (string $f): string => t(Onboarding::FEATURES[$f][0]), $features)),
        ] + $base;
    }

    /** @return array<string, string> */
    private function values(): array
    {
        $s = $this->app->settings();

        return [
            'name' => $s->get('company_name') ?: $s->get('site_name'),
            'company_email' => $s->get('company_email'),
            'company_phone' => $s->get('company_phone'),
            'company_street' => $s->get('company_street'),
            'company_postcode' => $s->get('company_postcode'),
            'company_city' => $s->get('company_city'),
            'language' => Language::defaults($s),
        ];
    }

    /** @return array<string, string> */
    private function languages(): array
    {
        $s = $this->app->settings();

        return array_combine(
            [Language::defaults($s), ...Language::additional($s)],
            array_map(fn (string $c): string => Language::AVAILABLE[$c][0], [Language::defaults($s), ...Language::additional($s)]),
        );
    }
}
