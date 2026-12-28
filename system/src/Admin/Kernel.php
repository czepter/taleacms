<?php

declare(strict_types=1);

namespace Talea\Admin;

use Talea\Core\App;
use Talea\Core\Migrator;
use Talea\Core\Response;
use Talea\Core\Extensions;

/**
 * Administration. URLs: /admin/<module>/<action>/<id> (index.php hands them to admin.php, which reads them as
 * ?module=&action=&id=); actions of the administration itself are /admin/<action> (OWN_ACTIONS).
 */
final class Kernel
{
    /** Actions that belong to no module: /admin/account, /admin/oauth … (no module ident may take these names). */
    public const array OWN_ACTIONS = ['account', 'oauth', 'token', 'logout', 'password', 'hide_first_steps', 'skip_first_step', 'waiting', 'site_counts', 'handoff', 'local', 'proof', 'passkey_setup'];

    /**
     * The editors' ongoing requests (unsaved state, assistant, build draft, the SEO tab's live check): they do not change the site, so they neither clear the
     * page cache (it would be cold all the time during work) nor publish files waiting for approval (Core\MediaStaging).
     */
    public const array DRAFT_ACTIONS = ['draft', 'assistant', 'build_save', 'preview', 'build_ai_text', 'build_ask', 'seo_check', 'proof', 'handoff', 'passkey_setup'];

    /** Session key caching that no migrations are pending for the current prefix, version and migrations directory mtime. */
    public const string MIGRATIONS_CLEAN_SESSION_KEY = '_migrations_clean';

    /** Non-HTML GET/AJAX actions that do not render the admin layout or flash banner. */
    private const array MIGRATION_CHECK_SKIP_ACTIONS = ['token', 'waiting', 'site_counts', ...self::DRAFT_ACTIONS];

    /** Clears the cached "no pending migrations" mark from the session (e.g. after restoring a backup). */
    public static function forgetMigrationsCheck(\Talea\Core\Session $session): void
    {
        $session->remove(self::MIGRATIONS_CLEAN_SESSION_KEY);
    }

    /** A path segment that may stand for a module, an action or an id (anything else stays in the query). */
    private const string SEGMENT = '[A-Za-z0-9_.-]+';

    /**
     * The clean address of an admin query: "module=news&action=edit&id=X&page=2#top" -> "admin/news/edit/X?page=2#top".
     * App::url() calls it for every "admin.php?…", so links, forms and redirects never show admin.php or ?module=.
     */
    public static function path(string $query): string
    {
        [$query, $fragment] = array_pad(explode('#', $query, 2), 2, null);
        $named = [];
        $rest = [];
        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (in_array($key, ['module', 'action', 'id'], true) && !isset($named[$key]) && preg_match('#^' . self::SEGMENT . '$#', rawurldecode($value)) === 1) {
                $named[$key] = rawurldecode($value);
            } else {
                $rest[] = $pair;
            }
        }
        $module = $named['module'] ?? null;
        $action = $named['action'] ?? null;
        $id = $named['id'] ?? null;
        // an action without a module that is not the administration's own would read as a module: it stays in the query
        if ($module === null && $action !== null && !in_array($action, self::OWN_ACTIONS, true)) {
            $rest[] = 'action=' . rawurlencode($action);
            $action = null;
        }
        // an id goes into the path only after a module and its action
        if ($id !== null && ($module === null || $action === null)) {
            $rest[] = 'id=' . rawurlencode($id);
            $id = null;
        }
        $segments = array_filter([$module, $action, $id], fn (?string $s): bool => $s !== null);

        return rtrim('admin/' . implode('/', $segments), '/') . ($rest !== [] ? '?' . implode('&', $rest) : '') . ($fragment !== null ? '#' . $fragment : '');
    }

    /**
     * A request for /admin/… (from index.php): its segments become the query admin.php reads. A GET that still names the
     * module or action in its query (a GET form, an old link) is sent to the clean address. False = not an admin address.
     */
    public static function route(): bool
    {
        $base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (preg_match('#^' . preg_quote($base, '#') . '/admin(?:/(.*))?$#', $path, $m) !== 1) {
            return false;
        }
        $_SERVER['SCRIPT_NAME'] = $base . '/admin.php';
        $target = self::path(http_build_query($_GET, '', '&', PHP_QUERY_RFC3986));
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && (isset($_GET['module']) || isset($_GET['action'])) && preg_match('#^admin(?:[?\#]|$)#', $target) !== 1) {
            header('Location: ' . $base . '/' . $target, true, 302);
            exit;
        }
        $segments = array_values(array_filter(explode('/', rawurldecode($m[1] ?? '')), fn (string $s): bool => $s !== ''));
        $_GET = (isset($segments[0]) && in_array($segments[0], self::OWN_ACTIONS, true) ? ['action' => $segments[0]]
            : array_filter(['module' => $segments[0] ?? null, 'action' => $segments[1] ?? null, 'id' => $segments[2] ?? null], fn (?string $v): bool => $v !== null)) + $_GET;

        return true;
    }

    /**
     * Modules in the order they appear in the menu, section by section (Module::GROUP); the first module of a section the
     * person may open is where the section's link goes.
     *
     * @var list<class-string<Module>>
     */
    public const array MODULES = [
        Modules\Pages::class,
        Modules\PageTemplates::class,
        Modules\Appearance::class,
        Modules\SiteParts::class,
        Modules\Menu::class,
        Modules\Components::class,
        Modules\Popups::class,
        Modules\Seo::class,
        Modules\SearchPerformance::class,
        Modules\SeoTitles::class,
        Modules\Redirects::class,
        Modules\ShortLinks::class,
        Modules\MissingPages::class,
        Modules\Audit::class,
        Modules\News::class,
        Modules\Categories::class,
        Modules\Tags::class,
        Modules\Collections::class,
        Modules\Media::class,
        Modules\Enquiries::class,
        Modules\Forms::class,
        Modules\Bookings::class,
        Modules\Reservations::class,
        Modules\Members::class,
        Modules\Newsletters::class,
        Modules\Subscribers::class,
        Modules\Stats::class,
        Modules\Experiments::class,
        Modules\Requests::class,
        Modules\Claude::class,
        Modules\Schedules::class,
        Modules\Notebook::class,
        Modules\Settings::class,
        Modules\Business::class,
        Modules\Facts::class,
        Modules\Blueprints::class,
        Modules\Wizard::class,
        Modules\Users::class,
        Modules\Roles::class,
        Modules\Connectors::class,
        Modules\Extensions::class,
        Modules\NewsletterSettings::class,
        Modules\Addons::class,
        Modules\Transfer::class,
        Modules\Sites::class,
        Modules\Owners::class,
        Modules\ChangeLog::class,
        Modules\Status::class,
        Modules\Fleet::class,
    ];

    /** Sections of the sidebar in their order (Module::GROUP); Settings is the gear at the bottom, not a section of the list. */
    public const array SECTIONS = ['Website', 'Search engines', 'Content', 'Enquiries', 'Customers', 'E-mail', 'Analytics', 'AI'];

    /** The periods "At a glance" on Home offers (days; Core\Report::PERIODS has a year too, Analytics shows that). */
    public const array GLANCE_PERIODS = [7, 30, 90];

    /**
     * The sidebar of the Settings area (the gear), grouped (docs/specs/settings-ux.md section 4): group => list of
     * [module ident, settings tab ('' = the module's own screen), label, optional minimum Deployment level]. Adding a screen to
     * a group is one line here. An entry shows only when the person may open its module; the overview page shows the same groups as tiles.
     */
    public const array SETTINGS_MENU = [
        'This website' => [['settings', 'general', 'Basics'], ['settings', 'address', 'Address and visibility'], ['business', '', 'Company'], ['settings', 'seo', 'SEO and GEO'], ['settings', 'cookies', 'Privacy and cookies'], ['settings', 'messages', 'Messages'], ['settings', 'enquiries', 'Enquiries'], ['settings', 'analytics', 'Analytics'], ['transfer', '', 'Import and export']],
        'News and communication' => [['settings', 'mail', 'Mail'], ['newsletter_settings', '', 'Newsletter'], ['settings', 'webhooks', 'Webhooks'], ['settings', 'reports', 'Reports'], ['connectors', '', 'Integrations']],
        'Data' => [['settings', 'backups', 'Backups'], ['redirects', '', 'Redirects'], ['changelog', '', 'Change log']],
        'Features and system' => [['extensions', '', 'Features and add-ons'], ['settings', 'ai', 'AI'], ['users', '', 'Users and roles'], ['fleet', '', 'Fleet'], ['settings', 'console', 'Fleet console'], ['status', '', 'System status']],
        'Installation' => [['sites', '', 'Websites', 'multisite'], ['owners', '', 'Owners', 'agency']],
    ];

    /**
     * Single settings the command palette finds by name, the way people look for them ("time zone", "sender address"):
     * [module ident, settings tab ('' = the module's own screen), id of the field on that screen, the label the form shows].
     * The label is the form's own text, so it is translated already; the link jumps to the field (#id).
     */
    public const array SETTINGS_SEARCH = [
        ['settings', 'general', 'site_name', 'Site name'], ['settings', 'general', 'site_url', 'Site address'], ['settings', 'general', 'site_email', 'Site email'],
        ['settings', 'general', 'site_description', 'Site description'], ['settings', 'general', 'time_zone', 'Time zone'], ['settings', 'general', 'site_language', 'Site language'],
        ['settings', 'general', 'home_page', 'Site home page'], ['settings', 'general', 'footer_text', 'Footer text'], ['settings', 'general', 'require_2fa', 'Two-factor sign-in'], ['settings', 'general', 'passkey_only', 'Passkey-only sign-in'],
        ['settings', 'general', 'news_per_page', 'News items per page'], ['settings', 'general', 'page_cache', 'Page cache'],
        ['settings', 'address', 'indexing', 'Allow the site in search engines'], ['settings', 'address', 'redirect_to_site_url', 'Redirect other addresses to the site address'], ['settings', 'address', 'short_link_domain', 'Short-link domain'],
        ['settings', 'seo', 'share_image', 'Sharing image'], ['settings', 'seo', 'robots_extra', 'Custom robots.txt rules'], ['settings', 'seo', 'ai_crawlers', 'AI search engines and assistants'],
        ['settings', 'seo', 'llms_txt', 'llms.txt file'],
        ['settings', 'cookies', 'cookies_text', 'Banner text'], ['settings', 'cookies', 'captcha_provider', 'Extra spam check'], ['settings', 'cookies', 'accessibility_toolbar', 'Accessibility toolbar for visitors'],
        ['settings', 'enquiries', 'enquiries_months', 'Delete enquiries older than'],
        ['settings', 'mail', 'mail_from', 'Sender address'], ['settings', 'mail', 'mail_from_name', 'Sender name'], ['settings', 'mail', 'mail_reply_to', 'Send replies to'],
        ['settings', 'mail', 'smtp_host', 'Server address'],
        ['settings', 'reports', 'report_recipients', 'Recipients'], ['settings', 'backups', 'auto_backups', 'Automatic backups'],
        ['business', '', 'company_phone', 'Phone'], ['business', '', 'company_email', 'Public email'], ['business', '', 'company_street', 'Street and number'],
    ];

    /**
     * The palette entries of SETTINGS_SEARCH the person may open: name, address with the field, and where it lives
     * ("Settings → Mail"). Tabs of a feature that is off are left out, like in the sidebar.
     *
     * @param array<string, class-string<Module>> $modules the modules the person may open
     * @param callable(string): string $url admin query => address
     * @return list<array{n: string, u: string, s: string}>
     */
    public static function settingsSearch(array $modules, \Talea\Core\Settings $settings, callable $url): array
    {
        $screens = []; // "module:tab" => the label of its entry in the Settings sidebar
        foreach (self::SETTINGS_MENU as $entries) {
            foreach ($entries as $entry) {
                $screens[$entry[0] . ':' . $entry[1]] = $entry[2];
            }
        }
        $found = [];
        foreach (self::SETTINGS_SEARCH as [$ident, $tab, $id, $label]) {
            if (!isset($modules[$ident]) || ($ident === 'settings' && !Modules\Settings::tabAvailable($tab, $settings))
                || ($id === 'short_link_domain' && !\Talea\Core\Extensions::isEnabled($settings, 'short_links'))) { // the field is not shown then
                continue;
            }
            $found[] = ['n' => t($label), 'u' => $url('module=' . $ident . ($tab !== '' ? '&tab=' . $tab : '') . '#' . $id),
                's' => t('Settings') . ' → ' . t($screens[$ident . ':' . $tab] ?? $modules[$ident]::NAME)];
        }

        return $found;
    }

    /** Does a text hold every word of a search, the way people type it (any case, with or without diacritics)? An empty search matches nothing. */
    public static function textMatches(string $search, string $text): bool
    {
        $words = array_filter(explode(' ', \Talea\Core\Search::normalize($search)));
        $haystack = \Talea\Core\Search::normalize($text);
        foreach ($words as $word) {
            if (!str_contains($haystack, $word)) {
                return false;
            }
        }

        return $words !== [];
    }

    /** SETTINGS_MENU without the entries the deployment does not have (several websites, agency mode). */
    public static function settingsMenu(): array
    {
        $menu = [];
        foreach (self::SETTINGS_MENU as $group => $entries) {
            $entries = array_values(array_filter($entries, static fn (array $entry): bool => !isset($entry[3]) || \Talea\Core\Deployment::atLeast($entry[3])));
            if ($entries !== []) {
                $menu[$group] = $entries;
            }
        }

        return $menu;
    }

    /** Home: the first steps in collapsible groups (step name => group); every step of firstSteps() is listed. */
    private const array FIRST_STEP_GROUPS = [
        'Set up your site' => 'Build your website', 'Give your site a face' => 'Build your website', 'Prepare your pages' => 'Build your website',
        'Complete the privacy policy' => 'Build your website', 'Fill in company details' => 'Describe your business', 'Your kind of business' => 'Describe your business',
        'Connect Claude' => 'Connect Claude and e-mail', 'Set up e-mail' => 'Connect Claude and e-mail',
    ];

    /**
     * The menu entries of each section: section => [ident => class], without the modules that sit under a parent.
     *
     * @param array<string, class-string<Module>> $modules the modules the person may open (modules())
     * @return array<string, array<string, class-string<Module>>>
     */
    public static function sections(array $modules): array
    {
        $sections = [];
        foreach ($modules as $ident => $class) {
            if ($class::PARENT === '' || !isset($modules[$class::PARENT])) {
                $sections[$class::GROUP][$ident] = $class;
            }
        }

        return $sections;
    }

    /**
     * What waits for someone, shown next to its menu item: new enquiries (spam left out, as in their list) and booking requests
     * that can still be accepted (Core\BookingRequests::WAITING). One query per page through indexes, only for the modules the person may open.
     *
     * @param array<string, class-string<Module>> $modules the modules the person may open (modules())
     * @return array<string, int> ident => count, only counts above 0
     */
    public static function waiting(App $app, array $modules): array
    {
        $counts = array_intersect_key([
            'enquiries' => "(SELECT COUNT(*) FROM {enquiries} WHERE status = 0 AND category <> 'spam' AND deleted_at IS NULL)",
            'bookings' => '(SELECT COUNT(*) FROM {bookings} WHERE ' . \Talea\Core\BookingRequests::WAITING . ')',
            'reservations' => "(SELECT COUNT(*) FROM {reservations} WHERE status = 'pending' AND hold_until > NOW() AND starts_at > NOW())", // the same as ReservationDay::openRequests()
        ], $modules);
        if ($counts === []) {
            return [];
        }
        $row = (array) $app->db()->one('SELECT ' . implode(', ', array_map(fn (string $ident, string $count): string => $count . ' AS ' . $ident, array_keys($counts), $counts)));

        return array_filter(array_map(intval(...), $row));
    }

    /** HTML a screen puts into the sidebar instead of the menu (Website mode: the page tree); '' = the menu. */
    public string $sidebar = '';

    public function __construct(public readonly App $app)
    {
    }

    /** The request changes things: the page cache is cleared a second time once it is done. */
    private bool $changes = false;

    /** @var array<string, int>|null memo of waiting() for this request, shared between desktop() and page() */
    private ?array $waiting = null;

    public function handle(): Response
    {
        try {
            return $this->respond();
        } finally {
            // a visitor may have cached the old page while the module was still saving (also when it failed halfway)
            if ($this->changes) {
                \Talea\Front\Cache::clear();
            }
        }
    }

    private function respond(): Response
    {
        $app = $this->app;
        $request = $app->request;
        \Talea\Extension\Registry::boot($app); // add-ons (3.0): their admin pages and tools

        // admin language: the user's choice (My account); the sign-in page follows the site language. It is set first so that even the message about an expired form is translated
        // (a regional site language such as de-at gives the administration of its language)
        \Talea\Core\Language::setAdminRegister((string) ($app->auth()->user()['register'] ?? ''));
        \Talea\Core\Language::setSiteRegister($app->settings()->get('german_register'));
        \Talea\Core\Language::set(\Talea\Core\Language::adminCode($app->auth()->user(), $app->settings()), 'admin-');
        $action = $request->get('action');
        if (\Talea\Core\Files::bodyTooLarge($request)) {
            return $this->page('Invalid request', $app->view->render('admin/error', ['app' => $app,
                'text' => t('The upload is larger than the server allows (at most %s), so nothing arrived. Upload a smaller file or raise post_max_size on the server.', \Talea\Core\Files::size(\Talea\Core\Files::iniBytes((string) ini_get('post_max_size')))),
            ]), 413);
        }
        // cross-site POST /admin/handoff (and initial token-only POST to /admin/passkey_setup or /admin/proof) carries only
        // a one-time handoff token in the POST body (never URLs) and sets a short-lived SameSite=Lax claim cookie without
        // mutating state; subsequent same-origin GET/POST steps remain fully CSRF-protected and browser-bound via flow_hash
        $isHandoffPost = $request->isPost() && $request->get('module') === '' && (
            $action === 'handoff'
            || (in_array($action, ['passkey_setup', 'proof'], true) && $request->post('token') !== '' && $request->post('step') === '')
        );
        if ($request->isPost() && !$isHandoffPost && !$app->session->csrfValid($request)) {
            return $this->page('Invalid request', $app->view->render('admin/error', ['app' => $app,
                'text' => 'Nothing was saved. Go back and copy what you wrote before you reload the page. Then send it again.',
            ]), 400)->withHeader('X-Talea-Refused', 'form-token'); // nothing was done: a script may send it again with a new token
        }

        // every change in the admin invalidates the site page cache, except the editors' ongoing requests (DRAFT_ACTIONS)
        if ($request->isPost() && !in_array($action, self::DRAFT_ACTIONS, true)) {
            \Talea\Front\Cache::clear();
            $this->changes = true;
        }
        $app->auth()->ageRefusal($request); // a refused proof is shown by the next page only
        // site URL: older installs do not have it yet - it is written from the URL the signed-in administrator works on
        if ($app->settings()->get('site_url') === '' && $app->auth()->isAdmin()) {
            $app->settings()->set('site_url', $request->origin());
        }
        $request->setOrigin($app->settings()->get('site_url'));
        $app->applyTimezone();
        $central = new CentralAuth($this);
        if ($action === 'handoff' && $request->get('module') === '') {
            return $central->handleHandoff();
        }
        // primary website: remote passkey proof and primary passkey registration initiated from a non-primary site (browser-bound POST handoff, no primary login required)
        if ($action === 'proof' && $request->get('module') === '' && (!$request->isPost() || $request->post('central_proof') === '1' || ($request->post('token') !== '' && $request->post('step') === ''))) {
            return $central->handlePrimaryProof();
        }
        if ($action === 'passkey_setup' && $request->get('module') === '') {
            return $central->handlePrimaryPasskeySetup();
        }
        // a password link opened in a browser that is signed in: the page ends that sign-in when the link is for another account
        $passwordLink = $action === 'password' && ($request->isPost() ? $request->post('token') : $request->get('token')) !== '';
        // centralized sign-in request arriving on the primary website (target + flow)
        $centralTarget = $action === '' && $request->get('module') === '' ? $central->centralTarget() : null;
        if ($centralTarget === 'invalid') {
            return $central->invalidRequest();
        }
        if ($app->auth()->user() === null || $passwordLink) {
            if ($action === 'password') {
                return (new PasswordReset($app))->handle();
            }
            if (\Talea\Core\Sites::enabled() && $app->site !== null && !\Talea\Core\Sites::isPrimaryLoginHost($app)) {
                $local = $action === 'local' || $request->get('local') === '1' || $request->post('local_login') === '1';
                if ($local) {
                    return $this->login(local: true)->withHeader('X-Talea-Refused', 'signed-out');
                }
                if ($request->get('signed_out') === '1' && !$request->isPost()) {
                    return $central->signedOutPage()->withHeader('X-Talea-Refused', 'signed-out');
                }
                $dest = strtolower((string) ($request->serverValues()['HTTP_SEC_FETCH_DEST'] ?? ''));
                $accept = strtolower((string) ($request->serverValues()['HTTP_ACCEPT'] ?? ''));
                $isBackground = $action === 'token' || $request->isPost()
                    || ($dest !== '' && !in_array($dest, ['document', 'iframe', 'frame'], true))
                    || (str_contains($accept, 'application/json') && !str_contains($accept, 'text/html'));
                if ($isBackground) {
                    return Response::json(['error' => t('The sign-in has expired, please start again.')], 401)->withHeader('X-Talea-Refused', 'signed-out');
                }

                return $central->redirectToPrimary();
            }

            return $this->login(centralTarget: is_array($centralTarget) ? $centralTarget : null)->withHeader('X-Talea-Refused', 'signed-out');
        }
        if (is_array($centralTarget)) {
            return $central->handleSignedInConfirm($centralTarget);
        }
        if ($action === 'logout' && $request->isPost()) {
            $app->auth()->logout();
            $redirect = \Talea\Core\Sites::enabled() && $app->site !== null && !\Talea\Core\Sites::isPrimaryLoginHost($app)
                ? 'admin.php?signed_out=1'
                : 'admin.php';

            return Response::redirect($app->url($redirect));
        }
        // a running Talea import owns the site: until it is done the administration shows only its progress (Core\SiteImport::work)
        if (($import = \Talea\Core\SiteImport::running()) !== null && !($request->get('module') === 'transfer' && $action === 'talea')) {
            return $app->auth()->isAdmin()
                ? Response::redirect($app->url('admin.php?' . http_build_query(['module' => 'transfer', 'action' => 'talea', 'file' => $import])))
                : $this->page('Import in progress', $app->view->render('admin/error', ['app' => $app, 'text' => 'The site is being imported. The administration is locked until the import is done – try again in a few minutes.']), 503);
        }

        // migrations never run on a page request (bin/migrate does, e.g. in the Docker entrypoint); the administrator is told when some wait.
        // Skipped on POST and non-HTML/AJAX actions; on HTML GETs, only an empty pending list is cached in the session so running bin/migrate clears the warning on the very next refresh.
        if ($app->auth()->isAdmin() && !$request->isPost() && !in_array($action, self::MIGRATION_CHECK_SKIP_ACTIONS, true)) {
            $migrationsStamp = [$app->db()->prefix, TALEA_VERSION, (int) @filemtime(Migrator::FOLDER)];
            if ($app->session->get(self::MIGRATIONS_CLEAN_SESSION_KEY) !== $migrationsStamp) {
                if (Migrator::pending($app->db()) !== []) {
                    $app->session->flash('error', t('The database is behind the code: run "php bin/migrate" on the server.'));
                } else {
                    $app->session->set(self::MIGRATIONS_CLEAN_SESSION_KEY, $migrationsStamp);
                }
            }
        }

        if ($app->auth()->isAdmin() && !\Talea\Core\Demo::active() && !$request->isPost()) {
            \Talea\Core\Vault::sealStored($app->db(), $app->settings()); // passwords and keys kept in plain text before TALEA_SECRET_KEY was set (#335)
        }
        // Backups (job backup) and the trash (job trash) are background jobs (Core\Scheduler), never the work of an admin page view.

        $ident = $request->get('module');
        \Talea\Core\ErrorReport::tag('module', $ident !== '' ? $ident : 'dashboard');
        \Talea\Core\ErrorReport::tag('action', $action);
        \Talea\Core\ErrorReport::tag('role', \Talea\Core\Auth::TYPES[(int) ($app->auth()->user()['admin'] ?? -1)] ?? 'custom');
        if (\Talea\Core\Demo::active() && \Talea\Core\Demo::blocksAdmin($ident, $action, $request->post('tab') ?: $request->get('tab'), $request->isPost())) {
            $app->session->flash('error', \Talea\Core\Demo::refusal());

            return Response::redirect($app->url('admin.php' . ($ident !== '' ? '?module=' . rawurlencode($ident) : '')));
        }
        // mandatory two-factor sign-in: whoever does not have it yet can only go to My account (and sign out) until they enable it
        if ($app->auth()->isMissingRequired2fa($app->settings()) && !in_array($action, ['account', 'token', 'proof'], true)) {
            $app->session->flash('error', t('This site requires two-factor sign-in. Please turn it on below – until then the administration is locked.'));

            return Response::redirect($app->url('admin.php?action=account&tab=sign-in'));
        }
        // multisite: a new site created from a site template gets it as drafts the first time an administrator opens it (Modules\Sites::actionCreate)
        if ($app->site !== null && (string) ($app->site['template'] ?? '') !== '' && $app->auth()->isAdmin() && !$request->isPost()) {
            $template = (string) $app->site['template'];
            $app->db()->update('sites', ['template' => null], ['site_id' => (int) $app->site['site_id']]); // once, even if applying fails
            if (\Talea\Builder\SiteTemplates::exists($template) && \Talea\Core\LookFamily::refusal($app->db()) === null) {
                $pages = \Talea\Builder\SiteTemplates::apply($app, $template);
                ChangeLog::write($app, 'appearance', 'apply template', $template);
                $app->session->flash('ok', t('This site starts from the template %s: its look and %d pages are waiting as drafts. Check them in the builder and publish them when they are ready.', t(\Talea\Builder\SiteTemplates::TEMPLATES[$template][0]), count($pages)));
            }
        }
        if ($action === 'token') {
            // after a new sign-in in another tab, the editor takes the valid form token here and continues saving
            // with the account, so that an editor never goes on under somebody else's sign-in
            return Response::json(['csrf' => $app->session->csrfToken(), 'user' => (string) $app->auth()->user()['public_id']]);
        }
        if ($action === 'proof' && $request->isPost()) {
            return $this->proof();
        }
        if ($action === 'account') {
            return (new Account($this))->handle();
        }
        if ($action === 'waiting') {
            // the list under the bell, fetched when it opens: everything that waits, not only what the menu counts (Core\PendingReview)
            return Response::html($app->view->render('admin/waiting_list', ['app' => $app, 'items' => $this->waitingList()]));
        }
        if ($action === 'site_counts') {
            // the badges of the site picker, fetched when it opens: public id => what waits there (Kernel::otherSitesWaiting)
            $counts = [];
            foreach ($this->otherSitesWaiting($this->modules()) as $site) {
                $counts[$site['public_id']] = $site['enquiries'] + $site['bookings'];
            }

            return Response::json($counts);
        }
        if ($action === 'oauth') {
            return $this->handleOAuthConsent();
        }
        if ($action === 'hide_first_steps' && $request->isPost() && $app->auth()->isAdmin()) {
            $app->settings()->set('first_steps_hidden', '1');

            return Response::redirect($app->url('admin.php'));
        }
        // one step skipped (not wanted, or done elsewhere) or brought back
        if ($action === 'skip_first_step' && $request->isPost() && $app->auth()->isAdmin() && array_key_exists($request->post('step'), self::FIRST_STEP_GROUPS)) {
            $step = $request->post('step');
            $skipped = $this->skippedFirstSteps();
            $skipped = in_array($step, $skipped, true) ? array_diff($skipped, [$step]) : [...$skipped, $step];
            $app->settings()->set('first_steps_skipped', (string) json_encode(array_values($skipped)));

            return Response::redirect($app->url('admin.php'));
        }
        if ($ident === '') {
            return $this->page('', $app->view->render('admin/dashboard', $this->desktop()));
        }
        $class = $this->modules()[$ident] ?? null;
        if ($class === null) {
            // a mistyped section is not a matter of access
            $known = array_filter(self::MODULES, fn (string $c): bool => $c::IDENT === $ident) !== [];

            return $known ? $this->page('Error', $app->view->render('admin/error', ['app' => $app, 'text' => 'You do not have access to this module.']), 403)
                : $this->page('Error', $app->view->render('admin/error', ['app' => $app, 'text' => 'This page does not exist.']), 404);
        }

        $response = (new $class($this))->handle($action === '' ? 'list' : $action);
        if ($request->isPost() && !in_array($action, self::DRAFT_ACTIONS, true)) {
            \Talea\Core\MediaStaging::promotePublished($app->db()); // files waiting for approval that published content now uses (#150)
        }
        if ($request->isPost() && $response->status === 302) {
            // every change made in the admin goes to the change log
            $description = $request->post('title') ?: ($request->post('name') ?: ($request->post('username') ?: $request->post('tab')));
            ChangeLog::write($app, $ident, $action, $description);
        }

        return $response;
    }

    /**
     * Modules available to the signed-in user.
     *
     * @return array<string, class-string<Module>> ident => class
     */
    public function modules(): array
    {
        $auth = $this->app->auth();
        $modules = [];
        foreach (self::MODULES as $class) {
            if (!Extensions::isEnabled($this->app->settings(), $class::EXTENSION)) {
                continue;
            }
            $allowed = $class::ADMIN_ONLY ? $auth->isAdmin() : $auth->hasModule($class::SHARES_PERMISSION_OF !== '' ? $class::SHARES_PERMISSION_OF : $class::IDENT, $class::FOR_ALL_USERS);
            if ($allowed && $class::availableTo($this->app)) {
                $modules[$class::IDENT] = $class;
            }
        }

        return $modules;
    }

    /** @var list<string> origins a module adds for its forms that lead to another host (the Owners area opens another owner's sites) */
    public array $formOrigins = [];

    /** Wraps the content in the common admin frame (menu, sign-in bar, messages). */
    public function page(string $heading, string $content, int $status = 200): Response
    {
        $app = $this->app;
        $modules = $app->auth()->user() !== null ? $this->modules() : [];
        // switching to another site posts a form that ends on that site's host: the CSP form-action must allow it (admin.php)
        $origins = [...$this->formOrigins, ...(isset($modules['sites']) ? Modules\Sites::formOrigins($app) : [])];
        $headers = $origins !== [] ? ['X-Talea-Form-Action' => implode(' ', array_unique($origins))] : [];

        return new Response($app->view->render('admin/layout', [
            'app' => $app,
            'heading' => t($heading),
            'content' => $content,
            'modules' => $modules,
            'active' => $app->request->get('module'),
            'username' => $app->auth()->user(),
            'flashes' => $app->session->takeFlashes(),
            'sidebar' => $this->sidebar,
            'waiting' => $app->auth()->user() !== null ? ($this->waiting ??= self::waiting($app, $modules)) : [],
        ]), $status, $headers);
    }

    /**
     * Everything that waits for the signed-in person, for the bell: new enquiries, bookings to confirm, news from authors and
     * the drafts and proposals of Core\PendingReview – only what the person may open.
     *
     * @return list<array{label: string, url: string, count: int, examples: list<string>, site?: string, site_name?: string, to?: string}> url is an address of the
     *         admin; a row of another site has its public id, name and the screen to open there instead (a handoff, Modules\Sites::actionHandoff)
     */
    public function waitingList(): array
    {
        $modules = $this->modules();
        $counts = self::waiting($this->app, $modules);
        $items = [];
        foreach (['enquiries' => ['New enquiries', 'admin.php?module=enquiries'], 'bookings' => ['Bookings to confirm', 'admin.php?module=bookings']] as $ident => [$label, $url]) {
            if (($counts[$ident] ?? 0) > 0) {
                $items[] = ['label' => $label, 'url' => $this->app->url($url), 'count' => $counts[$ident], 'examples' => []];
            }
        }
        if (isset($modules['news']) && ($awaiting = Modules\News::countAwaitingPublication($this->app)) > 0) {
            $items[] = ['label' => 'News from authors awaiting publication', 'url' => $this->app->url('admin.php?module=news&status=awaiting_publication'), 'count' => $awaiting, 'examples' => []];
        }
        foreach (\Talea\Core\PendingReview::all($this->app, $modules) as $p) {
            if ($p['kind'] === 'booking_requests') {
                continue; // listed above, with the menu's count
            }
            $items[] = ['label' => $p['label'], 'url' => $this->app->url($p['url']), 'count' => $p['count'], 'examples' => $p['examples']];
        }
        // multisite: what waits on the other sites (administrators, as the "all sites" inboxes); a row opens that site's list there
        foreach ($this->otherSitesWaiting($modules) as $site) {
            foreach (['enquiries' => 'New enquiries', 'bookings' => 'Bookings to confirm'] as $ident => $label) {
                if ($site[$ident] > 0) {
                    $items[] = ['label' => $label, 'url' => '', 'count' => $site[$ident], 'examples' => [], 'site' => $site['public_id'], 'site_name' => $site['name'], 'to' => 'module=' . $ident];
                }
            }
        }

        return $items;
    }

    /**
     * New enquiries and bookings to confirm on each other site this person may open (administrators with several sites, as the
     * "all sites" inboxes): for the bell and the badges of the site picker. One query per site, asked only when a list is opened.
     *
     * @param array<string, class-string<Module>> $modules
     * @return list<array{public_id: string, name: string, enquiries: int, bookings: int}>
     */
    public function otherSitesWaiting(array $modules): array
    {
        $out = [];
        foreach (isset($modules['sites']) ? Modules\Sites::inboxSites($this->app) : [] as $site) {
            if ($site['current'] || !$site['can_open']) {
                continue;
            }
            try {
                $row = $this->app->db()->forSite($site['prefix'])->one("SELECT (SELECT COUNT(*) FROM {enquiries} WHERE status = 0 AND category <> 'spam' AND deleted_at IS NULL) AS enquiries,"
                    . ' (SELECT COUNT(*) FROM {bookings} WHERE ' . \Talea\Core\BookingRequests::WAITING . ') AS bookings') ?? [];
            } catch (\Throwable) {
                continue; // a site whose tables are behind must not break the list
            }
            $out[] = ['public_id' => $site['public_id'], 'name' => $site['name'], 'enquiries' => (int) ($row['enquiries'] ?? 0), 'bookings' => (int) ($row['bookings'] ?? 0)];
        }

        return $out;
    }

    /**
     * Data of the start screen: site overview.
     *
     * @return array<string, mixed>
     */
    private function desktop(): array
    {
        $modules = $this->modules();
        $data = ['app' => $this->app, 'modules' => $modules];
        $db = $this->app->db();
        $aliasedScope = ' AND c.deleted_at IS NULL' . $this->app->auth()->articleScope('c.');  // for queries with the alias c

        $warnings = [];
        if (isset($modules['missing_pages'])) {
            // only addresses that still end in 404 and nobody ignored (Core\NotFound cleans the rest up)
            $missing = count(\Talea\Core\NotFound::pending($this->app));
            if ($missing > 0) {
                $warnings[] = [t('Addresses on your site that repeatedly ended with “page not found” this week: %d. Visitors came from an old link or a typo – send each one to the right page with a redirect, or ignore it.', $missing),
                    $this->app->url('admin.php?module=missing_pages'), t('Review the addresses'), $this->app->url('admin.php?module=missing_pages&action=ignore_all')];
            }
        }
        if ($this->app->auth()->isAdmin()) {
            $backup = \Talea\Core\Backup::listAll()[0]['time'] ?? 0;
            if (($backup === 0 || days_ago($backup) > 8) && \Talea\Core\Owners::isFirst($this->app->db())) { // the backups are the install's, not a further owner's
                $warnings[] = [$backup === 0 ? t('The site has no database backup yet.') : t('The last database backup is from %s.', format_date(date('Y-m-d H:i:s', $backup))), $this->app->url('admin.php?module=settings&tab=backups')];
            }
            // the instructions steer every Claude connection and a connection may rewrite them: shown until an administrator checked them (#149)
            if (($change = \Talea\Core\ClaudeInstructions::pending($this->app)) !== null) {
                $warnings[] = [\Talea\Core\ClaudeInstructions::who($change) . ' ' . t('Check them.'), $this->app->url('admin.php?module=settings&tab=ai#instructions-change'), t('Check the instructions')];
            }
        }
        // recently edited content: pages and news together
        $edited = [];
        if (isset($modules['pages'])) {
            foreach ($db->all('SELECT public_id, title, updated_at, visible, build_draft IS NOT NULL AS has_draft FROM {pages} WHERE deleted_at IS NULL AND updated_at IS NOT NULL ORDER BY updated_at DESC LIMIT 6') as $r) {
                $edited[] = ['kind' => t('Page'), 'title' => $r['title'], 'edited' => (string) $r['updated_at'], 'url' => $this->app->url('admin.php?module=pages&action=edit&id=' . $r['public_id']),
                    'status' => !$r['visible'] ? t('hidden') : ($r['has_draft'] ? t('unpublished changes') : '')];
            }
        }
        if (isset($modules['news'])) {
            foreach ($db->all('SELECT c.public_id, c.title, COALESCE(c.edited_at, c.published_at) AS edited, c.visible, c.published_at > NOW() AS plan FROM {news} c WHERE 1 = 1' . $aliasedScope . ' ORDER BY COALESCE(c.edited_at, c.published_at) DESC LIMIT 6') as $r) {
                $edited[] = ['kind' => t('News item'), 'title' => $r['title'], 'edited' => (string) $r['edited'], 'url' => $this->app->url('admin.php?module=news&action=edit&id=' . $r['public_id']),
                    'status' => !$r['visible'] ? t('draft') : ($r['plan'] ? t('scheduled') : '')];
            }
        }
        usort($edited, fn (array $a, array $b): int => strcmp($b['edited'], $a['edited']));

        // Home shows the box only once Claude is connected; until then it stays above the requests with the note how to connect
        $ask = $this->askClaude();
        $waiting = $this->waiting ??= self::waiting($this->app, $modules);
        $glance = $this->glance($modules, $waiting);

        return $data + [
            'ask' => $ask !== null && $ask['connected'] ? $ask : null,
            // "Waiting for you" (3.2): drafts and proposals that wait for a person – only what this person may open
            'pending' => [
                // drafts of news authors wait for an editor – a row only when there are some
                ...(isset($modules['news']) && ($awaiting = Modules\News::countAwaitingPublication($this->app)) > 0
                    ? [['kind' => 'news_awaiting', 'label' => 'News from authors awaiting publication', 'count' => $awaiting, 'url' => 'admin.php?module=news&status=awaiting_publication', 'examples' => []]] : []),
                ...\Talea\Core\PendingReview::all($this->app, $modules),
            ],
            'firstSteps' => $this->firstSteps(),
            'warnings' => $warnings,
            // the site card: what the site is called, where it lives and what waits for publishing
            'site' => [
                'name' => $this->app->settings()->get('site_name'),
                'url' => rtrim($this->app->settings()->get('site_url') ?: $this->app->request->origin(), '/') . rtrim($this->app->url(''), '/'),
                'drafts' => isset($modules['pages']) && $glance !== null ? (int) ($glance['pages']['drafts'] ?? 0) : 0,
                'look' => $this->app->auth()->isAdmin() && \Talea\Core\Look::hasDraft($this->app->settings()),
            ],
            'edited' => array_slice($edited, 0, 6),
            'glance' => $glance,
        ];
    }

    /**
     * "At a glance" on Home: visits, enquiries, bookings and pages of a period (?days=7|30|90) – each part only for whoever
     * may open its section; null when there is none of them.
     *
     * @param array<string, class-string<Module>> $modules
     * @param array<string, int>|null $waiting sidebar counts already queried for this request
     * @return array<string, mixed>|null
     */
    private function glance(array $modules, ?array $waiting = null): ?array
    {
        $parts = array_intersect_key($modules, array_flip(['stats', 'enquiries', 'bookings', 'pages']));
        if ($parts === []) {
            return null;
        }
        $db = $this->app->db();
        $days = in_array($this->app->request->getInt('days'), self::GLANCE_PERIODS, true) ? $this->app->request->getInt('days') : 30;
        $report = \Talea\Core\Report::glance($db, $days, $this->app->settings());
        $since = date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));
        $before = date('Y-m-d 00:00:00', strtotime('-' . (2 * $days - 1) . ' days'));

        $bookings = [];
        if (isset($parts['bookings'])) {
            $b = $db->one(
                'SELECT COALESCE(SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END), 0) AS current_n,'
                . ' COALESCE(SUM(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END), 0) AS prev_n,'
                . " COALESCE(SUM(CASE WHEN status IN ('pending', 'confirmed') AND starts_at >= NOW() THEN 1 ELSE 0 END), 0) AS upcoming_n,"
                . " MIN(CASE WHEN status IN ('pending', 'confirmed') AND starts_at >= NOW() THEN starts_at END) AS next_at"
                . " FROM {bookings} WHERE created_at >= ? OR (status IN ('pending', 'confirmed') AND starts_at >= NOW())",
                [$since, $before, $since, $before],
            ) ?? [];
            $bookings = ['bookings' => [
                'count' => (int) ($b['current_n'] ?? 0),
                'previous' => (int) ($b['prev_n'] ?? 0),
                'upcoming' => (int) ($b['upcoming_n'] ?? 0),
                'next' => (string) ($b['next_at'] ?? ''),
            ]];
        }

        return ['days' => $days, 'parts' => array_keys($parts), 'report' => $report]
            + (isset($parts['enquiries']) ? ['unread' => $waiting !== null ? (int) ($waiting['enquiries'] ?? 0) : (int) $db->value('SELECT COUNT(*) FROM {enquiries} WHERE status = 0 AND category <> \'spam\' AND deleted_at IS NULL')] : [])
            + $bookings
            + (isset($parts['pages']) ? ['pages' => array_map(intval(...), $db->one('SELECT COALESCE(SUM(CASE WHEN visible = TRUE THEN 1 ELSE 0 END), 0) AS published, COALESCE(SUM(CASE WHEN visible = FALSE THEN 1 ELSE 0 END), 0) AS hidden,
                COALESCE(SUM(CASE WHEN build_draft IS NOT NULL THEN 1 ELSE 0 END), 0) AS drafts FROM {pages} WHERE deleted_at IS NULL') ?? [])] : []);
    }

    /**
     * "Ask Claude" (3.1): a front door to the requests inbox, on Home and above the requests (#113) – only with the section and the
     * Claude connection on (not in the public demo, where the Claude connection is refused); it knows whether Claude was
     * connected at all (3.1.1). null = no box.
     *
     * @return array<string, mixed>|null
     */
    public function askClaude(): ?array
    {
        $modules = $this->modules();
        $db = $this->app->db();

        return isset($modules['requests']) && Extensions::isEnabled($this->app->settings(), 'claude') && !\Talea\Core\Demo::active() ? [
            'connected' => \Talea\Core\AskClaude::connected($db, $this->app->settings()),
            'status' => \Talea\Core\ClaudeConnection::status($db, $this->app->settings()), // #154: whether a request reaches Claude and how
            'examples' => \Talea\Core\AskClaude::examples($modules),
            'recent' => \Talea\Core\AskClaude::recent($db, $this->app->auth()->id()),
            'routine' => \Talea\Core\AskClaude::routine($db),
            'prompt' => \Talea\Core\AskClaude::prompt(rtrim($this->app->settings()->get('site_url') ?: $this->app->request->origin(), '/') . rtrim($this->app->url(''), '/'), \Talea\Core\Language::visitorAddress($this->app->settings())),
            'admin' => $this->app->auth()->isAdmin(),
        ] : null;
    }

    /**
     * First steps after installation: what is already done is recognized from the data, a step the administrator skipped
     * counts as done. Only the administrator sees them, until they hide or complete them.
     *
     * @return array<int, array{name: string, description: string, url: string, done: bool, skipped: bool, group: string}>
     */
    private function firstSteps(): array
    {
        $app = $this->app;
        $s = $app->settings();
        if (!$app->auth()->isAdmin() || $s->bool('first_steps_hidden')) {
            return [];
        }
        $db = $app->db();
        $steps = [
            // done only after the user's own choice: appearance and pages from the starter site do not count
            ['Give your site a face', 'Logo, main colour and fonts.', 'admin.php?module=appearance', $s->get('logo') !== '' || $s->bool('appearance_saved')],
            ['Fill in company details', 'Address, phone and opening hours appear on the contact page, in the footer and to search engines.', 'admin.php?module=business', $s->get('company_street') !== '' && ($s->get('company_phone') !== '' || $s->get('company_email') !== '' || $s->get('site_email') !== '')],
            ['Prepare your pages', 'About us, Services, Contact – and pick the home page in Settings.', 'admin.php?module=pages', (int) $db->value('SELECT COUNT(*) FROM {pages} WHERE deleted_at IS NULL AND visible = TRUE') >= 3 && $s->int('home_page') > 0
                && $db->value('SELECT 1 FROM {pages} WHERE deleted_at IS NULL AND visible = TRUE AND updated_at IS NOT NULL LIMIT 1') !== null],
            ['Complete the privacy policy', 'The enquiry form collects personal data – visitors must know how you handle it. The page is prepared as a hidden draft: fill in the details in square brackets and publish it.', 'admin.php?module=pages',
                // done once the page exists and no longer contains the square brackets of the skeleton from the installation ([COMPANY NAME]…)
                $db->value("SELECT 1 FROM {pages} WHERE deleted_at IS NULL AND visible = TRUE AND (" . implode(' OR ', array_map(fn (string $w): string => "slug LIKE '%" . $w . "%'", ['soukromi', 'osobni', 'osobnych', 'gdpr', 'dsgvo', 'privacy', 'datenschutz', 'privacidad', 'confidentialite', 'riservatezza', 'prywatnosc', 'prywatnosci'])) . ") AND text NOT LIKE '%[%]%' LIMIT 1") !== null],
            ['Set up e-mail', 'Where the site sends e-mail from (forms, password reset).', 'admin.php?module=settings&tab=mail', $s->get('mail_mode') === 'smtp' || $s->get('mail_from') !== ''],
            // 3.2: a suggestion, not an installer question – done once a blueprint is applied
            ['Your kind of business', 'Twenty blueprints – from a software company or a restaurant to a clinic or a trade – add the collections, facts and checks such a business needs; Claude can make one for any other.', 'admin.php?module=blueprints',
                $db->value('SELECT 1 FROM {blueprints} LIMIT 1') !== null],
        ];
        // #31, #46: setting up the site – three questions, then a look or the AI wizard, all as drafts; done once either has run
        array_unshift($steps, ['Set up your site', 'Three questions, then a look tried on your own site, the features and first pages you need – all as drafts. With your own AI key the assistant can write the texts.', 'admin.php?module=wizard',
            $db->value("SELECT 1 FROM {change_log} WHERE (module = 'assistant' AND action = 'wizard') OR (module = 'wizard' AND action = 'onboarding') LIMIT 1") !== null]);
        // 2.2: Claude is the main way to build and edit a Talea site – done once any user has connected it; the first step
        // since 3.1.1, because "Ask Claude" on the dashboard and the scheduled runs depend on it
        if (\Talea\Core\Extensions::isEnabled($s, 'claude')) {
            array_unshift($steps, ['Connect Claude', 'Build and edit the site by talking to Claude. In the Claude app, add a custom connector with your site address followed by /mcp – My account shows the exact address.',
                'admin.php?action=account&tab=claude', \Talea\Core\AskClaude::connected($db, $s)]);
        }
        $skipped = $this->skippedFirstSteps();
        $result = array_map(fn (array $k): array => ['name' => $k[0], 'description' => $k[1], 'url' => $app->url($k[2]), 'done' => (bool) $k[3] || in_array($k[0], $skipped, true),
            'skipped' => !$k[3] && in_array($k[0], $skipped, true), 'group' => self::FIRST_STEP_GROUPS[$k[0]]], $steps);
        // Home shows the groups in the order of FIRST_STEP_GROUPS, the steps keep their order within a group
        $order = array_flip(array_values(array_unique(self::FIRST_STEP_GROUPS)));
        usort($result, fn (array $a, array $b): int => $order[$a['group']] <=> $order[$b['group']]);

        return array_filter($result, fn (array $k): bool => !$k['done']) === [] ? [] : $result;
    }

    /** @return list<string> names of the first steps the administrator skipped */
    private function skippedFirstSteps(): array
    {
        $skipped = json_decode($this->app->settings()->get('first_steps_skipped'), true);

        return is_array($skipped) ? array_values(array_filter($skipped, 'is_string')) : [];
    }

    /** Where to go after sign-in: if an app connection via OAuth (the Claude connector) is waiting, straight to the consent, otherwise to the overview. */
    private function resolveAfterSignIn(): string
    {
        return $this->app->url(is_array($this->app->session->get('pending_oauth')) ? 'admin.php?action=oauth' : 'admin.php');
    }

    /**
     * @param bool $local true when explicitly signing in locally on a non-primary site (/admin/local emergency or legacy passkey)
     * @param array{site_id: int, public_id: string, name: string, prefix: string, host: string, origin: string, flow: string, to: ?string, local_url: string}|null $centralTarget
     */
    private function login(bool $local = false, ?array $centralTarget = null): Response
    {
        $app = $this->app;
        $error = null;
        $forSiteId = $centralTarget['site_id'] ?? null;
        $central = new CentralAuth($this);
        // the sign-in limits count the visitor's address behind the configured proxy, an IPv6 address by its /64 (3.3.3, N54)
        $address = \Talea\Core\Antispam::visitorKey($app->request, $app->settings());
        // passkey origin/rpId: on the primary website in multisite, bind to the confirmed primary host; elsewhere site_url / origin
        $primaryHost = \Talea\Core\Sites::enabled() ? \Talea\Core\Sites::primaryLoginHost($app->db()) : null;
        $passkeyUrl = $primaryHost !== null && \Talea\Core\Sites::isPrimaryLoginHost($app)
            ? \Talea\Core\Sites::confirmedOrigin($app->db(), 1, $primaryHost)
            : ($app->settings()->get('site_url') ?: $app->request->origin());
        // a passkey (fingerprint, Face ID) on the first step or as the second: the script image/passkeys.js asks for a challenge and sends the device signature
        if ($app->request->isPost() && in_array($app->request->post('step'), ['passkey_options', 'key'], true)) {
            if ($app->request->post('step') === 'passkey_options') {
                $options = $app->auth()->keyChallenge($passkeyUrl);

                return Response::json($options ?? ['error' => t('The sign-in has expired, please start again.')], $options === null ? 400 : 200);
            }
            $error = $app->auth()->verifyKey((array) json_decode((string) ($_POST['answer'] ?? ''), true), $passkeyUrl, $address, $app->request->postBool('remember'), $forSiteId);
            if ($error === null) {
                if ($centralTarget !== null && ($authResult = $app->auth()->takeCentralAuth()) !== null) {
                    return $central->completeCentralPasskeyJson($centralTarget, $authResult);
                }
                ChangeLog::write($app, 'signed_in', 'login', 'passkey');
                if ($local && $primaryHost !== null && \Talea\Core\Passkey::rpId($passkeyUrl) !== $primaryHost) {
                    $app->session->flash('info', t('You signed in with a passkey registered only for this website. Register a passkey on the primary website (%s) in My account so it works for all websites.', $primaryHost));
                }
            }

            return Response::json($error === null ? ['ok' => true, 'redirect' => $this->resolveAfterSignIn()] : ['error' => $error], $error === null ? 200 : 401);
        }
        if ($app->request->isPost()) {
            $secondStep = $app->request->post('code') !== '' || $app->request->post('step') === 'code';
            $error = $secondStep
                ? $app->auth()->verifyCode($app->request->post('code'), $address, $forSiteId)
                // the password as typed, not trimmed – as every place that sets one reads it (3.3.3, N61)
                : $app->auth()->login($app->request->post('username'), is_string($_POST['password'] ?? null) ? $_POST['password'] : '', $address, $app->request->postBool('remember'), $forSiteId);
            if ($error === null && $centralTarget !== null && ($authResult = $app->auth()->takeCentralAuth()) !== null) {
                return $central->completeCentralLogin($centralTarget, $authResult);
            }
            if ($error === null && $app->auth()->user() !== null) {
                // the escape (TALEA_PASSKEY_ONLY_OFF) let an account with two-factor sign-in in with the password alone: the log says so
                ChangeLog::write($app, 'signed_in', 'login', $secondStep ? 'two-step' : (\Talea\Core\Auth::passkeyOnlyOff() && $app->auth()->hasTwoStep((array) $app->auth()->user()) ? 'TALEA_PASSKEY_ONLY_OFF' : ''));

                return Response::redirect($this->resolveAfterSignIn());
            }
            // never what was typed: a password put into the name field, or a code, must not stay in the log
            if ($error !== null && !$secondStep) {
                ChangeLog::write($app, 'signed_in', 'failed_attempt', 'password');
            } elseif ($error === t('The code is not correct.')) {
                ChangeLog::write($app, 'signed_in', 'failed_attempt', 'second step: wrong code');
            }
        }

        $rpId = \Talea\Core\Passkey::rpId($passkeyUrl);
        $hasKeys = $app->auth()->isAwaitingCode()
            ? $app->auth()->isAwaitingKey($rpId)
            : ($rpId !== '' && \Talea\Core\Sites::enabled()
                ? (int) $app->db()->value("SELECT COUNT(*) FROM {user_passkeys} WHERE rp_id = ? OR rp_id = ''", [$rpId]) > 0
                : (int) $app->db()->value('SELECT COUNT(*) FROM {user_passkeys}') > 0);
        $legacyTargetKey = $app->auth()->isAwaitingCode()
            && $centralTarget !== null
            && !$hasKeys
            && $app->auth()->awaitingKeysForHost($centralTarget['host']);

        $response = Response::html($app->view->render('admin/login', [
            'app' => $app,
            'error' => $error,
            'login' => $app->request->post('username'),
            'remember' => $app->request->postBool('remember'),
            'code' => $app->auth()->isAwaitingCode(),
            'appCode' => !$app->auth()->isAwaitingCode() || $app->auth()->awaitingApp(),
            // the passkey button: after the password when the account has keys for this host, on the first step when any matching key exists
            'keys' => $hasKeys,
            'legacyTargetKey' => $legacyTargetKey,
            'local' => $local,
            'primaryHost' => $primaryHost,
            'centralTarget' => $centralTarget,
        ]), $error === null ? 200 : 401);

        return $centralTarget !== null
            ? $response->withHeader('X-Talea-Form-Action', $centralTarget['origin'])->withHeader('Referrer-Policy', 'no-referrer')
            : $response;
    }

    /**
     * "Confirm with your passkey" (image/passkeys.js, button[data-passkey-confirm] / [data-passkey-confirm-remote]):
     * local WebAuthn verification (step=options|verify) or remote primary-website proof (step=remote_start|remote_status).
     */
    private function proof(): Response
    {
        $app = $this->app;
        $step = $app->request->post('step');
        if ($step === 'remote_start') {
            return (new CentralAuth($this))->startRemoteProof();
        }
        if ($step === 'remote_status') {
            return Response::json(['fresh' => $app->auth()->ownFreshSeconds() > 0]);
        }
        $primaryHost = \Talea\Core\Sites::enabled() ? \Talea\Core\Sites::primaryLoginHost($app->db()) : null;
        $url = $primaryHost !== null && \Talea\Core\Sites::isPrimaryLoginHost($app)
            ? \Talea\Core\Sites::confirmedOrigin($app->db(), 1, $primaryHost)
            : ($app->settings()->get('site_url') ?: $app->request->origin());
        if ($step === 'options') {
            $options = $app->auth()->proofChallenge($url);

            return Response::json($options ?? ['error' => t('This account has no passkey for this site.')], $options === null ? 400 : 200);
        }
        $error = $app->auth()->verifyProof((array) json_decode((string) ($_POST['answer'] ?? ''), true), $url);

        return Response::json($error === null ? ['ok' => true] : ['error' => t($error)], $error === null ? 200 : 401);
    }

    /**
     * Consent to connecting an app via OAuth (the Claude connector): shows who is asking and with which permissions, and
     * after confirmation returns a one-time code to the app. The request waits in the session (Front\OAuth::authorize) for
     * at most 15 minutes.
     */
    private function handleOAuthConsent(): Response
    {
        $app = $this->app;
        $pending = $app->session->get('pending_oauth');
        if (!is_array($pending) || time() - (int) ($pending['time'] ?? 0) > 900) {
            $app->session->set('pending_oauth', null);

            return $this->page('Connect an application', $app->view->render('admin/error', ['app' => $app, 'text' => 'The request to connect the application has expired or does not exist. Start connecting again in the application.']), 400);
        }
        $oauth = new \Talea\Front\OAuth($app);
        $user = (array) $app->auth()->user();
        $multisite = \Talea\Core\Sites::enabled();
        $selectableSites = \Talea\Core\ClaudeConnection::selectableSites($app->db(), $user);
        $selectedSites = array_values(array_map(static fn (array $s): string => $s['public_id'], array_filter($selectableSites, static fn (array $s): bool => $s['current'])));
        $selectedAccess = 'drafts';
        $selectedToolSet = 'essentials';
        $allowedSiteIds = null;
        $error = null;
        if ($app->request->isPost()) {
            // a page shown for an earlier request (another application authorized in between) is refused; the pending request stays so the current page still works
            // a pending request without a nonce (a session from before it existed) matches nothing
            if (($pending['nonce'] ?? '') === '' || !hash_equals((string) $pending['nonce'], $app->request->post('request'))) {
                return $this->page('Connect an application', $app->view->render('admin/error', ['app' => $app, 'text' => 'The request to connect the application has expired or does not exist. Start connecting again in the application.']), 400);
            }
            if (!$app->request->postBool('allow')) {
                $app->session->set('pending_oauth', null);

                return Response::redirect($oauth->deny($pending));
            }
            $selectedAccess = \Talea\Front\OAuth::access($app->request->post('access') ?: 'drafts');
            $postedToolSet = \Talea\Mcp\Catalog::toolSet($app->request->post('tool_set') ?: 'all');
            $selectedToolSet = in_array($postedToolSet, \Talea\Mcp\Catalog::offered($app->settings()), true) ? $postedToolSet : 'all';
            if ($multisite) {
                $selectedSites = $app->request->postList('sites');
                [$allowedSiteIds, $error] = \Talea\Core\ClaudeConnection::validateSiteSelection($app->db(), $user, $selectedSites);
            }
            // a connection keeps working without the person present (refresh tokens): like a personal token, it needs the current password (N56)
            // the pending request stays and the form is shown again; a wrong password counts like a wrong sign-in
            if ($error === null) {
                $error = $app->auth()->confirmOwn($app->request);
            }
        }
        if ($error === null && $app->request->isPost()) {
            $app->session->set('pending_oauth', null);
            $allowedSites = $multisite ? \Talea\Core\ClaudeConnection::encodeAllowedSites($allowedSiteIds) : null;
            ChangeLog::write($app, 'claude', 'connect_app', mb_substr((string) $pending['name'] . ' (' . $selectedAccess . ($selectedToolSet !== 'all' ? ', ' . $selectedToolSet : '') . ')', 0, 100));

            return Response::redirect($oauth->issueCode($pending, $app->auth()->id(), $selectedAccess, $selectedToolSet, $allowedSites));
        }

        // a focused frame without the admin menu and the draft-look bar – a stray Publish has no place here
        $page = Response::html($app->view->render('admin/bare', ['app' => $app, 'heading' => t('Connect an application'), 'content' => $app->view->render('admin/oauth', [
            'app' => $app, 'csrf' => $app->session->csrfField(), 'pending' => $pending, 'nonce' => (string) ($pending['nonce'] ?? ''), 'error' => $error, 'username' => $user,
            'url' => (string) parse_url((string) $pending['redirect_uri'], PHP_URL_HOST), 'connected' => $oauth->isConnectedClient((string) $pending['client_id']),
            'selectableSites' => $selectableSites, 'selectedSites' => $selectedSites, 'selectedAccess' => $selectedAccess, 'selectedToolSet' => $selectedToolSet,
        ])]));
        // sending the consent ends with a redirect to the app – CSP form-action must allow it (admin.php)
        $target = parse_url((string) $pending['redirect_uri']);
        $origin = ($target['scheme'] ?? '') . '://' . ($target['host'] ?? '') . (isset($target['port']) ? ':' . $target['port'] : '');

        return new Response($page->body, $page->status, $page->headers + ['X-Talea-Form-Action' => $origin]);
    }
}
