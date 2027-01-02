<?php

declare(strict_types=1);

namespace Talea\Admin\Modules;

use Talea\Admin\MessageSettings;
use Talea\Admin\SensitiveSettings;
use Talea\Admin\SettingValues;
use Talea\Admin\Module;
use Talea\Core\Response;
use Talea\Core\Extensions;
use Talea\Core\Health;
use Talea\Core\Messages;
use Talea\Admin\ChangeLog;
use Talea\Core\Backup;
use Talea\Core\RemoteBackup;

/**
 * Site settings (table tl_settings) split into tabs.
 * Each tab has a template views/admin/settings/<tab>.php and a list of fields with a type - the values are cleaned by it.
 */
class Settings extends Module
{
    use \Talea\Admin\ServerActions;
    use \Talea\Admin\HoursActions;
    use \Talea\Admin\SettingsKept;
    use \Talea\Admin\FleetActions;

    public const string IDENT = 'settings';
    public const string NAME = 'Settings';
    public const string GROUP = 'Settings';
    public const string ICON = 'settings';
    public const bool ADMIN_ONLY = true;
    public const array INSTALL_FILE_ACTIONS = ['backup', 'download_backup', 'delete_backup', 'restore_backup', 'media_backup', 'delete_log', 'protect_config'];

    /** Tabs that became screens of their own in 3.2: the old address leads there, a form posted to the old tab still saves. */
    public const array MOVED_TABS = ['company' => 'business', 'health' => 'status'];

    public const array TABS = [
        'general' => 'General', 'address' => 'Address and visibility', 'company' => 'Company', 'seo' => 'SEO and GEO',
        'analytics' => 'Analytics', 'cookies' => 'Privacy and cookies', 'enquiries' => 'Enquiries', 'messages' => 'Messages', 'ai' => 'AI', 'mail' => 'Mail', 'reports' => 'Reports', 'webhooks' => 'Webhooks', 'backups' => 'Backups', 'console' => 'Fleet console', 'health' => 'System status',
    ];

    /** Tabs that belong to a feature (Core\Extensions): with the feature off the tab is not offered. */
    public const array TAB_EXTENSIONS = ['enquiries' => 'enquiries'];

    /** Company types for the field company_type (choice:…). */
    private const string COMPANY_TYPES = 'Organization|LocalBusiness|HomeAndConstructionBusiness|ProfessionalService|LegalService|AccountingService|MedicalBusiness|AutomotiveBusiness|Store|FoodEstablishment|LodgingBusiness|SportsActivityLocation|EducationalOrganization|Person';

    public const array SOCIAL_NETWORKS = ['social_facebook' => 'Facebook', 'social_instagram' => 'Instagram', 'social_x' => 'X (Twitter)', 'social_youtube' => 'YouTube', 'social_linkedin' => 'LinkedIn'];

    /**
     * Fields of the individual tabs: key in tl_settings => type.
     * text | secret (secret key: not printed back, empty field = no change; secret:/regex/ also checks the format) | lines (multi-line text) | code (HTML/JS - entered only by the administrator) | url | email | emails (up to 10 addresses, comma or line separated) | flag (yes/no) | number:min:max | choice:a|b | list:a|b (checkboxes, saved as "a,b") | pattern:/regex/ | country (a two-letter code, saved in capitals)
     */
    private const array FIELDS = [
        'general' => [
            'site_name' => 'text', 'site_description' => 'lines', 'site_email' => 'email', 'footer_text' => 'text',
            'social_facebook' => 'url', 'social_instagram' => 'url', 'social_x' => 'url', 'social_youtube' => 'url', 'social_linkedin' => 'url',
            'home_page' => 'number:0:4294967295', 'news_per_page' => 'number:1:100', 'news_slug' => 'pattern:/^([a-z0-9]+(-[a-z0-9]+)*){0,40}$/', 'share_buttons' => 'flag', 'social_networks' => 'list:' . \Talea\Core\SocialDrafts::NETWORK_KEYS, 'link_check' => 'flag', 'article_outline' => 'flag', 'related_news_auto' => 'flag', 'page_cache' => 'flag', 'require_2fa' => 'choice:|admins|everyone', 'passkey_only' => 'flag', 'trusted_proxy' => 'choice:|cloudflare',
            // screen mode (2.11, Front\Screen); screen_collections is added by fields() from the site's collections, the secret is created by actionSave
            'screen_mode' => 'flag', 'screen_seconds' => 'number:' . \Talea\Front\Screen::MIN_SECONDS . ':' . \Talea\Front\Screen::MAX_SECONDS, 'screen_news' => 'flag', 'screen_hours' => 'flag', 'screen_clock' => 'flag',
            'auto_suspend' => 'list:' . \Talea\Core\SecurityHygiene::SUSPEND_ACCOUNTS . '|' . \Talea\Core\SecurityHygiene::SUSPEND_CONNECTIONS,
            'agency_enabled' => 'flag', 'agency_name' => 'text', 'agency_url' => 'url', 'agency_email' => 'email', 'agency_phone' => 'pattern:/^[+()\d\s\/.-]{0,30}$/',
            'agency_logo' => 'pattern:#^((media|image)/[A-Za-z0-9/_.-]{1,200}\.(svg|png|webp|jpe?g|avif))?$#',
            'time_zone' => 'timezone', 'site_language' => 'choice:' . \Talea\Core\Language::CODES, 'german_register' => 'choice:formal|informal', 'additional_languages' => 'list:' . \Talea\Core\Language::CODES,
        ],
        // the site appearance is saved by the Appearance module; here only types for checking values from the Claude connection (it is not a Settings tab)
        'vzhled' => ['dark_mode' => 'choice:off|auto|dark', 'theme_switcher' => 'flag'],
        // redirects for missing addresses are set on the Redirects screen (2.14); here only the types for values from the Claude connection
        'redirects' => ['redirect_auto' => 'flag', 'redirect_auto_threshold' => 'number:50:100'],
        'company' => [
            'company_name' => 'text', 'company_type' => 'choice:' . self::COMPANY_TYPES, 'company_id' => 'pattern:/^((?=.*\d)[A-Za-z0-9 .\/-]{1,24})?$/', 'company_register' => 'text', 'company_representative' => 'text', 'company_vat_id' => 'pattern:/^([A-Z]{2}[A-Z0-9]{6,12})?$/',
            'company_street' => 'text', 'company_city' => 'text', 'company_postcode' => 'pattern:/^[A-Z0-9 -]{0,10}$/i', 'company_country' => 'country',
            'company_phone' => 'pattern:/^[+()\d\s\/.-]{0,30}$/', 'company_email' => 'email', 'company_hours' => 'hours', 'company_map' => 'url', 'company_gps' => 'pattern:/^(-?\d{1,2}(\.\d+)?,\s*-?\d{1,3}(\.\d+)?)?$/',
        ],
        // who can see the site (docs/specs/settings-ux.md 5.1); the host names of a site are managed through Modules\Sites
        'address' => ['maintenance' => 'flag', 'maintenance_text' => 'text', 'indexing' => 'flag', 'redirect_to_site_url' => 'flag', 'short_link_domain' => 'text'],
        'seo' => [
            'schema_org' => 'flag', 'share_image' => 'text', 'share_image_auto' => 'flag', 'verification_google' => 'pattern:/^[A-Za-z0-9_-]{0,100}$/',
            'verification_bing' => 'pattern:/^[A-Za-z0-9]{0,64}$/', 'robots_extra' => 'lines', 'ai_crawlers' => 'choice:allow|search_only|block', 'url_slash' => 'choice:none|slash|html', 'llms_txt' => 'flag', 'markdown_versions' => 'flag', 'indexnow' => 'flag',
            'security_contact' => 'pattern:#^([^\s@<>]+@[^\s@<>]+\.[a-z]{2,}|https://[^\s<>]+)?$#i',
        ],
        // title templates and the like have no screen on the SEO tab yet; kept apart so saving that tab never switches their flags off. Types for checking values from the Claude connection
        'seo_titles' => [
            'seo_separator' => 'pattern:/^.{1,3}$/u', 'seo_title_home' => 'text', 'seo_title_page' => 'text', 'seo_title_news' => 'text', 'seo_title_item' => 'text', 'seo_title_category' => 'text', 'seo_title_tag' => 'text',
            'seo_description_page' => 'text', 'seo_description_news' => 'text', 'seo_description_item' => 'text', 'seo_capitalize' => 'flag', 'seo_robots' => 'text', 'seo_hide_empty_terms' => 'flag', 'seo_card' => 'choice:large|small',
        ],
        'analytics' => [
            'ga4_id' => 'pattern:/^(G-[A-Z0-9]{4,20})?$/', 'gtm_id' => 'pattern:/^(GTM-[A-Z0-9]{4,12})?$/', 'matomo_url' => 'url', 'matomo_id' => 'number:0:99999',
            'plausible_domain' => 'pattern:/^([a-z0-9.-]{3,100})?$/', 'plausible_url' => 'url', 'umami_url' => 'url',
            'umami_id' => 'pattern:/^([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})?$/', 'head_code' => 'code', // 'stats' is no longer here (3.2): the Statistics feature is the only switch
            'meta_pixel_id' => 'pattern:/^(\d{10,20})?$/', 'google_ads_id' => 'pattern:/^(AW-\d{6,15})?$/', 'linkedin_partner_id' => 'pattern:/^(\d{3,12})?$/',
            'tiktok_pixel_id' => 'pattern:/^([A-Z0-9]{15,25})?$/', 'microsoft_uet_id' => 'pattern:/^(\d{4,12})?$/', 'pinterest_tag_id' => 'pattern:/^(\d{10,16})?$/',
        ],
        'cookies' => ['cookies_mode' => 'choice:none|builtin|external', 'cookies_external_code' => 'code', 'cookies_text' => 'lines', 'cookies_policy_url' => 'pattern:#^((/(?![/\\\\])|https://)[^\s"<>\\\\]{0,250})?$#i', 'marketing_code' => 'code', 'cookies_log' => 'flag', 'lead_attribution' => 'flag', 'cookies_log_months' => 'number:0:120', 'accessibility_toolbar' => 'flag',
            'captcha_provider' => 'choice:|hcaptcha|recaptcha|turnstile', 'captcha_site_key' => 'pattern:/^[A-Za-z0-9_.-]{0,100}$/', 'captcha_secret' => 'secret', 'captcha_fail_open' => 'flag'],
        // how long enquiries and job applications are kept and whether the assistant sorts new ones (moved here from the Enquiries screen)
        'enquiries' => ['enquiries_months' => 'number:0:120', 'enquiries_expiry' => 'choice:delete|anonymise', 'job_applications_months' => 'number:0:120', 'triage_assistant' => 'flag', 'spam_assistant' => 'flag'],
        'mail' => ['mail_mode' => 'choice:mail|smtp', 'mail_from' => 'email', 'mail_from_name' => 'text', 'mail_reply_to' => 'email', 'mail_reply_to_name' => 'text', 'smtp_host' => 'pattern:/^[A-Za-z0-9.-]{0,120}$/', 'smtp_port' => 'number:1:65535',
            'smtp_encryption' => 'choice:tls|ssl|none', 'smtp_provider' => 'choice:' . \Talea\Core\MailServices::CHOICES, 'smtp_user' => 'text', 'smtp_password' => 'secret', 'newsletter_hourly_limit' => 'number:10:100000', 'newsletter_footer' => 'lines'],
        // the monthly report (2.9) and its archive (#161, Core\ReportArchive): the e-mail switch and the recipients moved here from Mail
        'reports' => ['report_monthly' => 'flag', 'report_recipients' => 'emails'],
        // AI (administrators): the writing assistant's provider, key and model, the instructions it and every Claude connection follow,
        // Claude's guardrails; connecting Claude is for everyone (Modules\Claude)
        'ai' => ['ai_provider' => 'choice:' . \Talea\Core\Assistant::PROVIDER_KEYS, 'ai_key' => 'secret', 'ai_model' => 'pattern:#^[A-Za-z0-9._:/-]{0,80}$#',
            'claude_instructions' => 'lines', 'claude_change_limit' => 'number:0:10000', 'claude_destructive' => 'flag', 'claude_protected_pages' => 'pattern:/^[0-9 ,;]{0,500}$/'],
        'extensions' => [], // the switches are saved by Extensions::save (actionSave)
        // the newsletter connection has its own screen (Modules\NewsletterSettings)
        'newsletter' => ['newsletter_service' => 'choice:|brevo|mailerlite|mailchimp|ecomail|smartemailing|webhook', 'newsletter_key' => 'secret',
            'newsletter_list' => 'pattern:#^[A-Za-z0-9_-]{0,64}$#', 'newsletter_webhook' => 'url'],
        'webhooks' => ['webhook_enquiries' => 'url', 'webhook_url' => 'url'],
        'backups' => ['remote_backup' => 'choice:off|ftp|s3', 'backup_host' => 'pattern:#^[A-Za-z0-9.:/-]{0,150}$#', 'backup_user' => 'text', 'backup_password' => 'secret',
            'backup_folder' => 'pattern:#^[A-Za-z0-9._/-]{0,150}$#', 'backup_region' => 'pattern:/^[a-z0-9-]{0,40}$/', 'auto_backups' => 'flag', 'backup_media' => 'flag', 'remote_backup_keep_days' => 'number:0:3650'],
        'console' => [], // paired and changed by its own buttons (Fleet\Link), nothing to save
        'health' => ['health_token' => 'pattern:/^[A-Za-z0-9]{0,64}$/', 'alerts_enabled' => 'flag', 'alerts_email' => 'email', 'alerts_kinds' => 'list:backups|mail|deliveries|jobs|content|notfound|security|fleet|other', 'alerts_interval' => 'choice:0|60|360|1440'], // Alerts::KINDS, INTERVALS
    ];

    /**
     * Fields of a tab. The general tab also has the site name and description for each additional language version
     * (site_name_en, site_description_de…) - an empty value means "the same as in the default language".
     *
     * @return array<string, string>
     */
    protected function fields(string $tab): array
    {
        if ($tab === 'messages') {
            return MessageSettings::fields($this->app->settings());
        }
        $field = self::FIELDS[$tab];
        if ($tab === 'general') {
            foreach (\Talea\Core\Language::additional($this->app->settings()) as $language) {
                $field += ['site_name_' . $language => 'text', 'site_description_' . $language => 'lines'];
            }
            $field['screen_collections'] = 'list:' . implode('|', array_keys($this->screenCollections())); // the screen shows only collections that exist
        }
        if ($tab === 'mail') {
            foreach (\Talea\Core\Language::additional($this->app->settings()) as $language) {
                $field += ['newsletter_footer_' . $language => $field['newsletter_footer']];
            }
        }
        if ($tab === 'cookies') {
            // the cookie bar text and the policy link for each further language version; empty = as in the default language
            foreach (\Talea\Core\Language::additional($this->app->settings()) as $language) {
                $field += ['cookies_text_' . $language => $field['cookies_text'], 'cookies_policy_url_' . $language => $field['cookies_policy_url']];
            }
        }

        return $tab === 'reports' && \Talea\Core\AllSitesReport::available($this->app) ? $field + ['report_all_sites' => 'flag'] : $field; // multisite: site 1 only
    }

    /** @return array<string, string> address => name of every collection, for the screen mode checkboxes */
    private function screenCollections(): array
    {
        return array_map('strval', $this->db->pairs('SELECT slug, name FROM {collections} ORDER BY name'));
    }

    /**
     * Where a save returns to: the tab, and on the analytics tab the service's page (and the wizard step) it came from.
     *
     * @return array<string, string>
     */
    private function tabParams(string $tab): array
    {
        if (static::IDENT !== 'settings') {
            return [];
        }
        if ($tab === 'messages') {
            return MessageSettings::tabParams($this->request); // the same group and language again
        }
        $service = $tab === 'analytics' ? \Talea\Admin\AnalyticsServices::resolve($this->request->post('service')) : '';

        return ['tab' => $tab] + ($service !== '' ? ['service' => $service] : []) + ($service !== '' && $this->request->post('connect') === '1' ? ['connect' => '1'] : []);
    }

    /** Settings and the screens built on it (Features, Business details, System status) share the templates in admin/settings/. */
    protected function view(string $template, string $heading, array $data = []): Response
    {
        $data += ['app' => $this->app, 'module' => $this, 'csrf' => $this->app->session->csrfField()];

        return $this->kernel->page(static::IDENT === 'settings' ? $heading : static::NAME, $this->hubTabs() . $this->app->view->render('admin/settings/' . $template, $data));
    }

    protected function actionList(): Response
    {
        if (static::IDENT === 'settings' && $this->request->get('tab') === 'extensions') {
            return Response::redirect($this->app->url('admin.php?module=extensions')); // Extensions have their own menu item
        }
        if (static::IDENT === 'settings' && isset(self::MOVED_TABS[$this->request->get('tab')])) {
            return Response::redirect($this->app->url('admin.php?module=' . self::MOVED_TABS[$this->request->get('tab')]));
        }
        // the overview, also for a search sent without a tab (the search field in the Settings sidebar)
        if (static::IDENT === 'settings' && ($this->request->get('tab') === 'overview' || ($this->request->get('tab') === '' && $this->request->get('search') !== ''))) {
            return $this->view('overview', 'Settings', ['modules' => $this->kernel->modules()]); // the groups of Kernel::SETTINGS_MENU as tiles
        }
        $tab = $this->tab($this->request->get('tab'));
        $settings = $this->app->settings();
        $values = [];
        foreach ($this->fields($tab) as $key => $type) {
            $values[$key] = $settings->get($key);
            if (str_starts_with($type, 'secret') && $values[$key] !== '') {
                $values[$key] = '…' . substr($values[$key], -4); // only the end of the key goes to the page, for checking
            }
        }

        $invalid = $this->app->session->get('settings_invalid');
        $this->app->session->set('settings_invalid', null);
        $invalid = is_array($invalid) && ($invalid['tab'] ?? '') === $tab ? $invalid : ['fields' => [], 'values' => [], 'proof' => []];
        $models = $tab === 'ai' ? $this->assistantModels() : ['list' => [], 'time' => 0, 'error' => ''];

        return $this->view('list', static::IDENT === 'settings' ? (self::TABS[$tab] ?? 'Settings') : 'Settings', [
            'tab' => $tab,
            // the analytics tab (Admin\AnalyticsServices): the overview, a service's page, the wizard's steps
            'service' => $tab === 'analytics' ? \Talea\Admin\AnalyticsServices::resolve($this->request->get('service')) : '',
            'connecting' => $this->request->get('connect') === '1',
            'connected' => $this->request->get('connected') === '1',
            'invalidFields' => $invalid['fields'],
            'proofFields' => $invalid['proof'] ?? [], // refused for want of a proof: the confirmation asks again while they stand in the form
            'values' => $invalid['values'] + $values,
            'checks' => $tab === 'health' ? Health::checks($this->app, true) : [],
            'remoteStatus' => RemoteBackup::cleanStatus($settings, $settings->get('remote_backup_status')),
            'mediaStatus' => RemoteBackup::cleanStatus($settings, $settings->get('remote_media_status')),
            'tasksToken' => $settings->get('tasks_token'),
            'errorLog' => $tab === 'health' && \Talea\Core\Owners::isFirst($this->db) ? \Talea\Core\ErrorReport::entries(40) : [],
            'mail' => $tab === 'mail' ? $this->db->all('SELECT recipient, subject, created_at, sent_at, attempts, next_attempt_at, error FROM {mail} ORDER BY mail_id DESC LIMIT 30') : [],
            'webhookSecret' => $tab === 'webhooks' ? \Talea\Core\Webhook::secret($settings) : '',
            'deliveries' => $tab === 'webhooks' ? $this->db->all('SELECT id, event, url, attempts, status, error, created, next_attempt, delivered, body IS NOT NULL AS resendable FROM {webhook_deliveries} ORDER BY id DESC LIMIT 30') : [],
            'enabledExtensions' => Extensions::enabled($settings),
            'pages' => $tab === 'general' ? $this->db->pairs("SELECT public_id, title FROM {pages} WHERE visible = TRUE AND language = '' ORDER BY sort_order, title") : [],
            'screenCollections' => $tab === 'general' ? $this->screenCollections() : [],
            'messageGroups' => $tab === 'messages' ? Messages::groups($this->db, $settings) : [],
            'address' => $tab === 'address' ? \Talea\Admin\AddressHosts::of($this->app, $this->db, $this->request) : null,
            'canManageSites' => $tab === 'address' && isset($this->kernel->modules()['sites']),
            'screenUrl' => $tab === 'general' ? \Talea\Front\Screen::url($this->app) : '',
            'backups' => $tab === 'backups' && \Talea\Core\Owners::isFirst($this->db) ? Backup::listAll() : [], // the files of the whole install: the first owner's
            'siteUrl' => $this->app->request->origin() . $this->app->url(''),
            'shareImages' => \Talea\Front\ShareImage::available(), // the SEO tab says when the server cannot draw them (2.12)
            'hoursExceptions' => $tab === 'company' ? \Talea\Core\Hours::exceptions($this->db) : [],
            'hoursProposed' => $tab === 'company' ? \Talea\Core\Hours::proposed($this->db) : [], // by a drafts-only Claude connection (3.2)
            'fleet' => $tab === 'console' ? [
                'paired' => \Talea\Fleet\Link::isPaired($settings), 'url' => $settings->get('fleet_console_url'), 'name' => $settings->get('fleet_console_name'),
                'fingerprint' => \Talea\Fleet\Keys::fingerprint($settings->get('fleet_console_key')), 'own' => \Talea\Fleet\Keys::fingerprint(\Talea\Fleet\Keys::publicKey($settings)),
                'sent' => $settings->int('fleet_last_sent'), 'error' => $settings->get('fleet_last_error'),
                // the shared design kit (2.16, Fleet\Kit): opt-in, the version that arrived as drafts, and whether those drafts still wait
                'kit' => $settings->bool('fleet_kit'), 'kitVersion' => $settings->int('fleet_kit_version'), 'kitApplied' => $settings->int('fleet_kit_applied_at'),
                'kitError' => $settings->get('fleet_kit_error'), 'kitWaiting' => \Talea\Fleet\Kit::waiting($this->db, $settings),
            ] : [],
            'consents' => $tab === 'cookies' ? $this->db->all("SELECT categories, COUNT(*) AS count FROM {consents} WHERE created_at > NOW() - INTERVAL 30 DAY GROUP BY categories ORDER BY count DESC") : [],
            'cookieTable' => $tab === 'cookies' ? \Talea\Core\Privacy::cookieTable($this->app) : [],
            'cookieScan' => $tab === 'cookies' ? \Talea\Core\Privacy::lastScan($settings) : [],
            // #161: the archived monthly reports, the month the archive starts with and the month the job stores next
            'reports' => $tab === 'reports' ? [
                'months' => \Talea\Core\ReportArchive::months($this->db),
                'first' => \Talea\Core\ReportArchive::firstMonth($this->db),
                'previous' => $prevReportMonth = \Talea\Core\MonthlyReport::previousMonth(new \DateTimeImmutable())->format('Y-m'),
                'firstAvailable' => \Talea\Core\ReportArchive::firstAvailableMonth($this->db),
                'hasPrevious' => \Talea\Core\ReportArchive::existedInMonth($this->db, $prevReportMonth),
            ] : [],
            'mailCopiedFrom' => $tab === 'mail' ? \Talea\Core\Sites::mailSourceName($this->db) : null,
            'kinds' => $tab === 'enquiries' ? \Talea\Core\Triage::kinds($settings) : [],
            'instructionsChange' => $tab === 'ai' ? \Talea\Core\ClaudeInstructions::pending($this->app) : null, // the change Home points to, before and after (#149)
            'assistant' => Extensions::isEnabled($settings, 'assistant'),
            'models' => $models['list'], 'modelsTime' => $models['time'], 'modelsError' => $models['error'],
            'kindCounts' => $tab === 'enquiries' ? array_map('intval', $this->db->pairs("SELECT category, COUNT(*) FROM {enquiries} WHERE category <> '' AND deleted_at IS NULL GROUP BY category")) : [],
            'statementPage' => $tab === 'cookies' && $settings->int('accessibility_statement_page') > 0
                ? $this->db->one('SELECT page_id, public_id, title, slug, visible, updated_at FROM {pages} WHERE page_id = ? AND deleted_at IS NULL', [$settings->int('accessibility_statement_page')]) : null,
        ]);
    }

    /**
     * Stores the fields of a tab from the posted form: what is valid is saved, what is not stays as it was and is kept for the form, and a
     * change that needs a fresh proof is held back. Save does it, and so do the buttons of a form that save something else beside it
     * (the opening-hours exceptions, Admin\HoursActions), so the other fields are never lost and the same rights and proofs apply.
     *
     * @return array{errors: list<string>, given: array<string, string>, refused: list<string>, zoneBefore: string, instructionsBefore: string}
     */
    private function storeFields(string $tab): array
    {
        $settings = $this->app->settings();
        $errors = [];
        $given = [];
        $zoneBefore = $settings->get('time_zone');
        $twoFactorBefore = $settings->get('require_2fa');
        $passkeyOnlyBefore = $settings->bool('passkey_only');
        $instructionsBefore = $settings->get('claude_instructions'); // a change goes to the change log with both texts (#149)
        $override = []; // values saved instead of what the form sent
        $domainRefusal = null; // why the short-link domain was not saved
        $proofBefore = SensitiveSettings::snapshot($settings, array_keys($this->fields($tab))); // code, connections, webhooks and backups need a fresh proof (SensitiveSettings)
        $pending = []; // what the save writes: collected first, written only after the proof is decided, so a refused value is never stored
        if ($tab === 'analytics' && $this->request->postBool('disconnect')) {
            // "Disconnect" on a service's page empties its fields
            foreach (\Talea\Admin\AnalyticsServices::services(\Talea\Admin\AnalyticsServices::resolve($this->request->post('service'))) as $service) {
                foreach (array_keys(\Talea\Admin\AnalyticsServices::SERVICES[$service][3]) as $key) {
                    $override[$key] = $key === 'matomo_id' ? '0' : '';
                }
            }
        }
        if ($tab === 'analytics' && $this->request->post('hosting') === 'cloud') {
            // Plausible or Umami at the provider: the address of an own installation goes
            $override += array_fill_keys(array_intersect(['plausible_url', 'umami_url'], array_keys($_POST)), '');
        }
        $override += $tab === 'messages' ? MessageSettings::reset($this->request) : []; // "Back to the template" empties the own text
        foreach ($this->fields($tab) as $key => $type) {
            if (\Talea\Core\Demo::active() && \Talea\Core\Demo::blocksSetting($key, $type)) {
                continue; // the public demo keeps code fields, secret keys and the site e-mail as they are
            }
            // the agency card is not saved while hidden or read-only; the switch is not posted while a role (or agency mode) decides
            if ($key === 'agency_enabled' ? \Talea\Core\Deployment::level() === \Talea\Core\Deployment::AGENCY || \Talea\Core\Agency::roleExists($this->db)
                : str_starts_with($key, 'agency_') && (!\Talea\Core\Agency::visible($settings, isset($pending['agency_enabled']) ? $pending['agency_enabled'] === '1' : null) || !\Talea\Core\Agency::editable($this->db, $this->app->auth()->user()))) {
                continue;
            }
            // a field the form did not show (e.g. the instructions for Claude while the extension is off) keeps its value;
            // a missing checkbox or list still means "off" / "none"
            if ($type !== 'flag' && !str_starts_with($type, 'list:') && !array_key_exists($key, $_POST) && !array_key_exists($key, $override)) {
                continue;
            }
            // "code" is not trimmed or modified in any other way - it is HTML/JS inserted by the administrator
            // a secret may be a password: only the ASCII blanks around it go, as before
            $value = $override[$key] ?? match (true) {
                $type === 'code' => (string) ($_POST[$key] ?? ''),
                str_starts_with($type, 'secret') => trim($this->request->postRaw($key)),
                default => $this->request->post($key),
            };
            if (str_starts_with($type, 'list:')) {
                $pending[$key] = implode(',', array_intersect($this->request->postList($key), explode('|', substr($type, 5))));
                continue;
            }
            if (str_starts_with($type, 'secret')) {
                if ($this->request->postBool($key . '_delete')) {
                    $pending[$key] = '';
                } elseif ($value !== '' && $type !== 'secret' && !preg_match(substr($type, 7), $value)) {
                    $errors[] = $key; // the value is never printed in the message, only the field name
                } elseif (\Talea\Core\Vault::isSealed($value) && \Talea\Core\Vault::installKey($settings) === null && in_array($key, \Talea\Core\Vault::SETTINGS, true)) {
                    $errors[] = $key; // without an install key it would be stored plain, read as a sealed value and come back empty
                } elseif ($value !== '') {
                    $pending[$key] = mb_substr($value, 0, 300);
                }
                continue;
            }
            if ($key === 'short_link_domain') {
                // its own reason instead of "invalid format": the old value stays and the typed one goes back into the field
                $siteUrl = $settings->get('site_url');
                $domain = \Talea\Core\ShortLinks::normalizeDomain($value, $siteUrl);
                if ($domain === \Talea\Core\ShortLinks::normalizeDomain($settings->get($key), $siteUrl)) {
                    continue; // untouched: a stored domain that is no longer in force is the notice under the field, not a refused save
                }
                if (($domainRefusal = \Talea\Core\ShortLinks::domainError($this->app, $domain)) !== null) {
                    $this->retain($tab, [$key], [$key => mb_substr($value, 0, 300)]);
                } else {
                    $pending[$key] = $domain;
                }
                continue;
            }
            if ($key === 'home_page') {
                $value = (string) $this->db->internalId('pages', $value); // the form carries the public id of the page (0 = news listing)
            }
            $value = str_starts_with($type, 'message:') && Messages::isTemplate($settings, $key, $value) ? '' : $value; // still the template: no own text
            $clean = SettingValues::sanitize($type, $value, $this->request->postBool($key), \Talea\Core\Language::defaults($settings));
            if ($clean !== null && $key === 'news_slug' && \Talea\Core\Routes::slugError($clean, $this->db) !== null) {
                $clean = null; // the hint under the field lists what is not allowed
            }
            if ($clean === null) {
                $errors[] = $key;
                $given[$key] = mb_substr($value, 0, 2000); // returned to the form for correction (secret keys not)
                continue;
            }
            $pending[$key] = $clean;
        }
        // the refusals of this save are decided by one proof: a wrong password counts once, and one refusal must not let the other's change through
        $refused = $domainRefusal !== null ? [t('The other settings are saved, but the short-link domain was not changed: %s', t($domainRefusal))] : [];
        $weakens = $tab === 'general' && (self::weakensTwoFactor($twoFactorBefore, $pending['require_2fa'] ?? $twoFactorBefore) || ($passkeyOnlyBefore && ($pending['passkey_only'] ?? '1') !== '1'));
        $changed = SensitiveSettings::changed($proofBefore, $pending);
        if (($weakens || $changed !== []) && ($refusal = $this->app->auth()->requireFresh($this->request)) !== null) {
            if ($weakens) {
                // making two-factor sign-in optional for more people, or turning passkey-only off for the site, needs a fresh proof (#332, #333)
                unset($pending['require_2fa'], $pending['passkey_only']);
                $refused[] = t('The other settings are saved, but sign-in was not weakened: %s', t($refusal));
            }
            if ($changed !== []) {
                $this->keepRefused($tab, $changed, $pending);
                $pending = array_diff_key($pending, array_flip($changed));
                $refused[] = t('The other settings are saved, but these were not changed (%s): %s', SensitiveSettings::describe($changed), t($refusal));
            }
        }
        foreach ($pending as $key => $value) {
            $settings->set($key, (string) $value);
        }
        if ($tab === 'mail' && array_intersect($changed, \Talea\Core\Settings::MAIL_TRANSPORT, array_keys($pending)) !== []) {
            \Talea\Core\Sites::clearMailSource($this->db);
        }

        return ['errors' => $errors, 'given' => $given, 'refused' => $refused, 'zoneBefore' => $zoneBefore, 'instructionsBefore' => $instructionsBefore];
    }

    protected function actionSave(): Response
    {
        $tab = $this->tab($this->request->post('tab'));
        if (!$this->request->isPost()) {
            return $this->back();
        }
        $settings = $this->app->settings();
        ['errors' => $errors, 'given' => $given, 'refused' => $refused, 'zoneBefore' => $zoneBefore, 'instructionsBefore' => $instructionsBefore] = $this->storeFields($tab);
        if ($refused !== []) {
            return $this->back(implode(' ', $refused), '', $this->tabParams($tab), 'error');
        }
        \Talea\Core\ClaudeInstructions::changed($this->app, $instructionsBefore, $settings->get('claude_instructions'), typed: true);
        // a mail service chosen without JavaScript (or switched from another one) gets its server, port and encryption;
        // a server that already is the service's stays as it is – the user name and the password are never touched
        if ($tab === 'mail' && array_key_exists('smtp_provider', $_POST) && array_intersect(['smtp_host', 'smtp_provider'], $errors) === [] && !\Talea\Core\Demo::active()) {
            if (\Talea\Core\MailServices::settle($settings, $this->request->post('smtp_ses_region'))) {
                \Talea\Core\Sites::clearMailSource($this->db);
            }
        }
        if ($tab === 'seo') {
            \Talea\Core\IndexNow::ensureKey($settings);
        }
        if ($tab === 'enquiries' && $this->request->hasPost('kind_name')) {
            // the kinds: renamed, described, moved or removed; enquiries of a removed kind count as not sorted again
            $settings->set('enquiry_kinds', \Talea\Core\Triage::storeKinds($this->request->postList('kind_key'), $this->request->postList('kind_name'),
                $this->request->postList('kind_description'), $this->request->post('kind_move'), $this->request->hasPost('kind_delete') ? $this->request->postInt('kind_delete') : null));
            $keys = array_keys(\Talea\Core\Triage::kinds($settings));
            $this->db->run("UPDATE {enquiries} SET category = '' WHERE category <> '' AND category NOT IN (" . implode(', ', array_fill(0, count($keys), '?')) . ')', $keys);
        }
        if ($tab === 'extensions') {
            Extensions::save($settings, $this->request->postList('extensions'));
            if (Extensions::isEnabled($settings, 'news')) {
                Categories::createDefault($this->db, $settings); // news enabled after installation: right away with a category, as from the installation
            }
        }
        if ($tab === 'ai' && array_key_exists('ai_provider', $_POST)) { // the key fields are shown only while the writing assistant is on
            $providerChanged = $this->request->post('ai_provider') !== $this->request->post('ai_provider_previous');
            if ($settings->get('ai_key') === '') {
                $settings->set('ai_models', ''); // a removed key: the list it loaded goes too
            } elseif ($this->request->post('ai_key') !== '' || $providerChanged || $this->request->postBool('reload_models')) {
                // a new key, another provider or the reload button: the provider's model list, which also checks the key
                $assistant = new \Talea\Core\Assistant($settings);
                try {
                    $models = array_column($assistant->loadModels(), 'id');
                } catch (\RuntimeException $e) {
                    return $this->back(t('The settings are saved, but the assistant key does not work: %s', t($e->getMessage())), '', [], 'error');
                }
                if (!in_array($settings->get('ai_model'), $models, true)) {
                    $settings->set('ai_model', $models[0]); // the model of the previous provider (or none yet): the newest of this one
                }
            }
        }
        if ($tab === 'company') {
            \Talea\Core\GoogleBusiness::hoursChanged($this->app); // the regular week goes to the Business Profile (2.13)
        }
        // the cron and monitoring tokens are replaced only from System status by an administrator (3.3.2, N41): Business
        // details shares this action with editors, and a new token silently breaks the hosting's cron and the monitoring
        $tokens = $tab === 'health' && $this->app->auth()->isAdmin();
        if ($tokens && $this->request->postBool('new_tasks_token')) {
            $settings->set('tasks_token', bin2hex(random_bytes(16)));
        }
        if ($tokens && $this->request->postBool('new_token')) {
            $settings->set('health_token', bin2hex(random_bytes(16)));
        }
        if ($tab === 'general' && ($settings->bool('screen_mode') || $this->request->postBool('new_screen_token'))) {
            // the screen address exists as soon as the mode is on; the button replaces it (the old one stops working)
            \Talea\Front\Screen::ensureSecret($settings, $this->request->postBool('new_screen_token'));
        }

        if ($errors === [] && $settings->get('time_zone') !== $zoneBefore) {
            // stored dates are wall time and are not converted – a scheduled item keeps its clock time
            return $this->back(t('Settings saved. The time zone changed from %s to %s: dates already saved keep their clock time and are not converted, so check scheduled pages and news.', $zoneBefore, $settings->get('time_zone')), '', static::IDENT === 'settings' ? ['tab' => $tab] : [], 'info');
        }

        if ($tab === 'analytics' && $errors === [] && $this->request->post('connect') === '1') {
            return $this->back('', '', $this->tabParams($tab) + ['connected' => '1']); // the wizard's last step says what changed
        }

        return $errors === []
            ? $this->back('Settings saved.', '', $this->tabParams($tab))
            : $this->rejectInvalid($tab, $errors, $given);
    }

    /** Single-site installation (TALEA_MULTISITE off): changes the primary host name and derives site_url from it. */
    protected function actionPrimaryHost(): Response
    {
        if (!$this->request->isPost() || \Talea\Core\Sites::enabled()) {
            return $this->back('', '', ['tab' => 'address']);
        }
        if (\Talea\Core\SiteUrl::locked($this->db)) {
            return $this->back(\Talea\Core\SiteUrl::LOCKED_MESSAGE, '', ['tab' => 'address'], 'error');
        }
        $raw = trim($this->request->post('primary_host'));
        $host = \Talea\Core\Sites::normalizeHost($raw);
        if ($host === null) {
            $this->retain('address', ['primary_host'], ['primary_host' => mb_substr($raw, 0, 253)]);

            return $this->back('Enter a host name such as www.example.com – no http://, no port, no path.', '', ['tab' => 'address'], 'error');
        }
        $storedUrl = $this->app->settings()->get('site_url');
        $urlHost = \Talea\Core\SiteUrl::hostOf($storedUrl);
        $domainHost = \Talea\Core\Sites::primaryDomainHost($this->db, 1);
        if ($host === $urlHost && ($domainHost === null || $host === $domainHost)) {
            return $this->back(t('The primary host name is already %s.', $host), '', ['tab' => 'address'], 'info');
        }
        if (($refusal = $this->app->auth()->requireFresh($this->request)) !== null) {
            $keepFields = ['primary_host'];
            $keepValues = ['primary_host' => $host];
            if ($this->request->postBool('primary_host_confirm') || $this->request->postBool('primary_host_confirm_shown')) {
                $keepFields[] = 'primary_host_confirm';
                if ($this->request->postBool('primary_host_confirm')) {
                    $keepValues['primary_host_confirm'] = '1';
                }
            }
            $this->retain('address', $keepFields, $keepValues, forProof: true);

            return $this->back(t('The primary host name was not changed: %s', t($refusal)), '', ['tab' => 'address'], 'error');
        }
        $oldHosts = array_values(array_filter([$domainHost ?? '', $urlHost]));
        if (($fallbacks = \Talea\Core\SiteUrl::passkeyFallbacksForHosts($this->db, $oldHosts, $host)) > 0 && !$this->request->postBool('primary_host_confirm')) {
            $this->retain('address', ['primary_host', 'primary_host_confirm'], ['primary_host' => $host], forProof: true);

            return $this->back(t('The new primary host name differs from the current one. Passkeys work only on the host name they were registered for: %d account(s) would sign in with the password and the second step until they add a passkey again. Tick “Change the primary host name anyway” and save again.', $fallbacks), '', ['tab' => 'address'], 'error');
        }
        $error = \Talea\Core\Sites::setSinglePrimaryHost($this->db, $host, $this->app);
        if ($error !== null) {
            $this->retain('address', ['primary_host'], ['primary_host' => $host]);

            return $this->back($error, '', ['tab' => 'address'], 'error');
        }

        return $this->back(t('The primary host name is changed to %s. The site address is now %s.', $host, $this->app->settings()->get('site_url')), '', ['tab' => 'address']);
    }

    /** Does the change make two-factor sign-in required for fewer people? Ranks: optional < administrators < everyone. */
    public static function weakensTwoFactor(string $before, string $after): bool
    {
        $rank = ['' => 0, 'admins' => 1, 'everyone' => 2];

        return ($rank[$after] ?? 0) < ($rank[$before] ?? 0);
    }

    protected function actionBackup(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back();
        }
        try {
            $file = Backup::create($this->db);
        } catch (\Throwable $e) {
            return $this->back(t('The backup could not be created: %s', t($e->getMessage())), '', ['tab' => 'backups'], 'error');
        }
        $remote = \Talea\Core\RemoteBackup::upload($this->app->settings(), (string) Backup::path($file));
        if ($remote !== null) {
            return $this->back(t('Backup %s is ready, but the off-site copy could not be uploaded: %s', $file, t($remote)), '', ['tab' => 'backups'], 'error');
        }
        // the media go along (only new and changed files); what does not fit in this request continues in the background
        $media = \Talea\Core\RemoteBackup::syncMedia($this->app->settings(), 20, true); // files left out before are tried again
        if ($media !== null) {
            return $this->back(t('Backup %s is ready, but the media could not be copied: %s', $file, t($media)), '', ['tab' => 'backups'], 'error');
        }

        return $this->back(t('Backup %s is ready.', $file), '', ['tab' => 'backups']);
    }

    /** A button, not a link: a backup holds the whole site, so it is downloaded only on purpose (POST). */
    protected function actionDownloadBackup(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back('', '', ['tab' => 'backups']);
        }
        if (Backup::refusedInDemo()) {
            return $this->error(\Talea\Core\Demo::refusal(), 403);
        }
        if (($refusal = $this->app->auth()->requireFresh($this->request)) !== null) {
            return $this->back(t('Nothing was downloaded: %s', t($refusal)), '', ['tab' => 'backups'], 'error'); // a backup holds every account and setting
        }
        $path = Backup::path($this->request->post('file'), $this->db); // also refused here for a further owner
        if ($path === null) {
            return $this->error('Backup does not exist.', 404);
        }
        $this->sendFile($path, basename($path)); // streamed: a large backup does not have to fit in memory
    }

    protected function actionDeleteBackup(): Response
    {
        $path = Backup::path($this->request->post('file'), $this->db);
        if ($this->request->isPost() && $path !== null && !Backup::refusedInDemo()) {
            unlink($path);
            ChangeLog::backup($this->app, 'settings', 'backup_delete', $path);
        }

        return $this->back('Backup deleted.', '', ['tab' => 'backups']);
    }

    /** Restoring the database from a backup; right before it, a safety backup of the current state is created. */
    protected function actionRestoreBackup(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back('', '', ['tab' => 'backups']);
        }
        if (($refusal = $this->app->auth()->requireFresh($this->request)) !== null) {
            return $this->back(t('Nothing was restored: %s', t($refusal)), '', ['tab' => 'backups'], 'error'); // the whole database is replaced
        }
        $file = $this->request->post('file');
        try {
            // the safety backup must not rotate away the file it is about to restore
            $safetyBackup = Backup::create($this->db, 'before_restore', $file);
            $report = Backup::restoreWithReport($this->db, $file);
        } catch (\Throwable $e) {
            $reverted = false;
            if (isset($safetyBackup)) {
                // failure in the middle of the restore: the database returns by itself to the state before the restore
                try {
                    Backup::restore($this->db, $safetyBackup, false); // exactly the state before: nothing of today to keep
                    $reverted = true;
                } catch (\Throwable) {
                    // the revert failed – the administrator runs it manually from the backup $safetyBackup
                }
            }
            \Talea\Front\Cache::clear();
            \Talea\Admin\Kernel::forgetMigrationsCheck($this->app->session);

            return $this->back(t('Restore failed: %s', t($e->getMessage())) . ' ' . ($reverted ? t('The database is back in its state before the restore.') : (isset($safetyBackup) ? t('The state before the restore is in backup %s – please restore it.', $safetyBackup) : '')), '', ['tab' => 'backups'], 'error');
        }
        \Talea\Front\Cache::clear();
        \Talea\Admin\Kernel::forgetMigrationsCheck($this->app->session);
        ChangeLog::backup($this->app, 'settings', 'backup_restore', $file);

        return $this->back(t('The database has been restored from the backup (statements: %d). The state before the restore is saved in backup %s.', $report['statements'], $safetyBackup) . \Talea\Core\RestoreGuard::summary($report), '', ['tab' => 'backups']);
    }

    /**
     * Backup of uploaded media: a ZIP of the media/ folder for download. Files are only stored, not compressed (images
     * are compressed already), so even a large library is packed quickly; the ZIP is sent in chunks and deleted after.
     * A library too large for one request belongs to the off-site copy (RemoteBackup::syncMedia) or FTP.
     */
    protected function actionMediaBackup(): Response
    {
        if (!$this->request->isPost() || !\Talea\Core\Owners::isFirst($this->db)) {
            return $this->back('', '', ['tab' => 'backups']);
        }
        if (($refusal = $this->app->auth()->requireFresh($this->request)) !== null) {
            return $this->back(t('Nothing was downloaded: %s', t($refusal)), '', ['tab' => 'backups'], 'error'); // decided before anything is packed
        }
        if (!class_exists(\ZipArchive::class) || !is_dir(TALEA_ROOT . '/media')) {
            return $this->back('The zip extension is missing on the server – download the media via FTP.', '', ['tab' => 'backups'], 'error');
        }
        $files = [];
        foreach (\Talea\Core\SiteExport::mediaFiles() as $path => $size) {
            // variants for srcset and the WebP/AVIF siblings (foto.jpg.webp) can be recreated at any time - only originals go to the backup,
            // including an original uploaded as WebP (foto.webp, one extension)
            if (!preg_match('/(-1200|-nahled)\.[a-z]+$|\.[a-z0-9]+\.(webp|avif)$/i', basename($path))) {
                $files[$path] = $size;
            }
        }
        if ($files === []) {
            return $this->back('There is nothing in the media/ folder yet.', '', ['tab' => 'backups'], 'error');
        }
        $free = @disk_free_space(TALEA_ROOT . '/storage/cache');
        if (array_sum($files) > \Talea\Core\SiteExport::MAX_MEDIA || ($free !== false && array_sum($files) * 1.1 > $free)) {
            return $this->back('The media are too large to pack in one go. Turn on the off-site copy (it copies the media bit by bit) or download the media/ folder over FTP.', '', ['tab' => 'backups'], 'error');
        }
        @set_time_limit(300);
        $file = TALEA_ROOT . '/storage/cache/media-' . bin2hex(random_bytes(6)) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE);
        foreach (array_keys($files) as $path) {
            $zip->addFile(TALEA_ROOT . '/' . $path, $path);
            $zip->setCompressionName($path, \ZipArchive::CM_STORE);
        }
        if (!$zip->close() || !is_file($file)) {
            @unlink($file);

            return $this->back('The archive could not be finished – the disk is probably full.', '', ['tab' => 'backups'], 'error');
        }
        register_shutdown_function(static fn () => @unlink($file));
        $this->sendFile($file, 'media-' . date('Ymd') . '.zip', 'application/zip');
    }

    /** Test e-mail to the site e-mail - verifies that the server can send mail. */
    protected function actionTestMail(): Response
    {
        $recipient = $this->app->settings()->get('site_email');
        if (!$this->request->isPost() || $recipient === '') {
            return $this->back('First fill in the Site e-mail on the General tab.', '', ['tab' => $this->request->post('tab') === 'mail' ? 'mail' : 'health'], 'error');
        }
        $siteSettings = $this->app->settings()->get('site_name');
        // the site e-mail has no account with a language: the message goes in the site's default language (like the rest of the site's mail)
        [$subject, $text] = \Talea\Core\Language::runWith(\Talea\Core\Language::defaults($this->app->settings()), fn (): array => [
            t('Test message from %s', $siteSettings),
            t('Hello,') . "\n\n" . t('this message confirms that the website %s can send e-mail.', $siteSettings) . "\n\nTalea " . TALEA_VERSION,
        ], 'admin-');
        $ok = \Talea\Core\Mail::send($this->app->settings(), $recipient, $subject, $text, queueOnFailure: false);
        $back = $this->request->post('tab') === 'mail' ? 'mail' : 'health';
        $service = \Talea\Core\MailServices::current($this->app->settings()); // a failed sign-in says what this service wants as the password

        return $this->back(
            match (true) {
                !$ok && $service !== null => t('Sending failed: %s', t(\Talea\Core\Mail::$error)) . ' ' . t('%s – password: %s', \Talea\Core\MailServices::PROVIDERS[$service]['name'], t(\Talea\Core\MailServices::PROVIDERS[$service]['password'])),
                !$ok => t('Sending failed: %s', t(\Talea\Core\Mail::$error)),
                $this->app->settings()->get('mail_mode') === 'smtp' => t('The message has been handed over for delivery to %s. If it does not arrive, check your spam folder.', $recipient),
                default => t('The message has been handed over for delivery to %s. If it does not arrive, check your spam folder – or set up sending via SMTP (Settings → Mail).', $recipient),
            },
            '',
            ['tab' => $back],
            $ok ? 'ok' : 'error',
        );
    }

    /** "Send me a test" on the Messages tab: the saved text of one e-mail, with bracketed example values, to the signed-in person. */
    protected function actionMessageTest(): Response
    {
        [$text, $type, $params] = MessageSettings::test($this->app, $this->request);

        return $this->back($text, '', $params, $type);
    }

    /** The previous month's report as the e-mail shows it, in a new tab (2.9, Core\MonthlyReport) – the owner sees what the recipients get. */
    protected function actionReportPreview(): Response
    {
        $previous = \Talea\Core\MonthlyReport::previousMonth(new \DateTimeImmutable());
        if (!\Talea\Core\ReportArchive::existedInMonth($this->db, $previous->format('Y-m'))) {
            $first = \Talea\Core\ReportArchive::firstAvailableMonth($this->db);

            return $this->back($first !== null
                ? t('The first report will appear in early %s.', \Talea\Core\ReportPage::monthName($first))
                : 'No report is available for last month yet.', '', ['tab' => 'reports'], 'error');
        }
        $mail = \Talea\Core\MonthlyReport::compose($this->app, $previous);

        // the e-mail's own inline styles, nothing else may run – like the newsletter preview
        return new Response($mail['html'], 200, ['Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src * data:; frame-ancestors 'self'; base-uri 'self' https: http:"]);
    }

    /**
     * Sends a month's report to the recipients right away (the public demo never gets here – Demo::blocksAdmin): the previous
     * month, or an archived one chosen in Settings → Reports (#161).
     */
    protected function actionReportSend(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back('', '', ['tab' => 'reports']);
        }
        $month = $this->request->post('month');
        if ($month !== '' && \Talea\Core\ReportArchive::get($this->db, $month) === null) {
            return $this->back('This month is not in the archive.', '', ['tab' => 'reports'], 'error');
        }
        $start = $month !== '' ? new \DateTimeImmutable($month . '-01') : \Talea\Core\MonthlyReport::previousMonth(new \DateTimeImmutable());
        if ($month === '' && !\Talea\Core\ReportArchive::existedInMonth($this->db, $start->format('Y-m'))) {
            $first = \Talea\Core\ReportArchive::firstAvailableMonth($this->db);

            return $this->back($first !== null
                ? t('No report can be sent yet – the first report will appear in early %s.', \Talea\Core\ReportPage::monthName($first))
                : 'No report is available for last month yet.', '', ['tab' => 'reports'], 'error');
        }
        $sent = \Talea\Core\MonthlyReport::sendAndRecord($this->app, $start);

        return $sent === 0
            ? $this->back('There is nobody to send the report to – fill in the recipients, or the site e-mail on the General tab.', '', ['tab' => 'reports'], 'error')
            : $this->back(t('The report for %s has been handed over for delivery to %d recipient(s).', \Talea\Core\ReportPage::monthName($start->format('Y-m')), $sent), '', ['tab' => 'reports']);
    }

    /** One archived month as the printable A4 page (#161, Core\ReportPage) with its Print button. */
    protected function actionReportView(): Response
    {
        $stored = \Talea\Core\ReportArchive::get($this->db, $this->request->get('month'));
        if ($stored === null) {
            return $this->error('This month is not in the archive.', 404);
        }

        // its own inline styles and the Print button script, nothing else may run – like the door sign
        return new Response(\Talea\Core\ReportPage::render($this->app, $stored, $this->app->url('image/print.js') . '?v=' . TALEA_VERSION), 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store, private',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data: https: http:; script-src 'self'; frame-ancestors 'self'; base-uri 'none'"]);
    }

    /** The same page as an HTML file to keep or attach (#161): no Print button, no script, the logo by its full address. */
    protected function actionReportDownload(): Response
    {
        $stored = \Talea\Core\ReportArchive::get($this->db, $this->request->get('month'));
        if ($stored === null) {
            return $this->error('This month is not in the archive.', 404);
        }
        $host = (string) preg_replace('/[^a-z0-9.-]+/', '-', strtolower((string) (parse_url($this->app->settings()->get('site_url') ?: $this->app->request->origin(), PHP_URL_HOST) ?: 'site')));

        return new Response(\Talea\Core\ReportPage::render($this->app, $stored), 200, ['Content-Type' => 'text/html; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="website-report-' . $host . '-' . $stored['month'] . '.html"', 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data: https: http:; frame-ancestors 'none'; base-uri 'none'"]);
    }

    /** A test call to the webhook addresses, sent right away – the result is in the delivery log below. */
    protected function actionTestWebhook(): Response
    {
        $ids = $this->request->isPost() ? \Talea\Core\Webhook::test($this->app) : [];
        if ($ids === []) {
            return $this->back('First fill in and save at least one webhook address (https://).', '', ['tab' => 'webhooks'], 'error');
        }
        \Talea\Core\Webhook::processQueue($this->app->settings());
        $failed = (int) $this->db->value('SELECT COUNT(*) FROM {webhook_deliveries} WHERE id IN (' . implode(',', $ids) . ') AND delivered IS NULL');

        return $failed === 0
            ? $this->back('The test call has been delivered.', '', ['tab' => 'webhooks'])
            : $this->back('The test call was not delivered – the reason is in the delivery log. It will be retried automatically.', '', ['tab' => 'webhooks'], 'error');
    }

    /** Sends a failed webhook call once more. */
    protected function actionRetryWebhook(): Response
    {
        if ($this->request->isPost() && \Talea\Core\Webhook::retry($this->db, $this->request->postInt('id'))) {
            \Talea\Core\Webhook::processQueue($this->app->settings(), 1);
        }

        return $this->back('', '', ['tab' => 'webhooks']);
    }

    /** A new signing secret – the receivers must get it too, calls signed with the old one stop being accepted. */
    protected function actionNewWebhookSecret(): Response
    {
        if ($this->request->isPost() && ($refusal = $this->app->auth()->requireFresh($this->request)) !== null) {
            return $this->back(t('The secret was not changed: %s', t($refusal)), '', ['tab' => 'webhooks'], 'error');
        }
        if ($this->request->isPost()) {
            $this->app->settings()->set('webhook_secret', '');
            \Talea\Core\Webhook::secret($this->app->settings());
            \Talea\Admin\ChangeLog::write($this->app, 'settings', 'new webhook secret');
        }

        return $this->back('A new secret has been created. Paste it into every receiver that checks the signature.', '', ['tab' => 'webhooks']);
    }

    /** Asks the site's own pages what cookies they set (2.14, Core\Privacy::scan) – on demand; cron repeats it daily. */
    protected function actionCookieScan(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back('', '', ['tab' => 'cookies']);
        }
        $scan = \Talea\Core\Privacy::scan($this->app);

        return $this->back($scan['error'] !== '' ? t('The scan could not reach the site from the server (%s). The table shows what Talea and the known embeds set.', \Talea\Core\Privacy::scanErrorText($scan['error']))
            : t('Scanned %d pages: %d cookies set by the server.', $scan['pages'], count($scan['cookies'])), '', ['tab' => 'cookies'], $scan['error'] !== '' ? 'error' : 'ok');
    }

    /** The record of processing assembled from the configuration (2.14, Core\Privacy) – a printable page, a template to review. */
    protected function actionProcessingRecord(): Response
    {
        return $this->view('record', 'Record of processing', ['sections' => \Talea\Core\Privacy::processingRecord($this->app)]);
    }

    /** Creates or updates the accessibility statement as a hidden draft page from the site audit (2.14, Core\Privacy). */
    protected function actionAccessibilityStatement(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back('', '', ['tab' => 'cookies']);
        }
        $id = \Talea\Core\Privacy::saveStatementDraft($this->app);

        return $this->back(t('The accessibility statement is ready as a hidden page – review it, then publish it: %s', $this->app->url('admin.php?module=pages&action=builder&id=' . $this->db->publicId('pages', (int) $id))), '', ['tab' => 'cookies']);
    }

    /**
     * The writing assistant's models for the AI tab, from the provider's own list (Core\Assistant::loadModels): the list, when it
     * was loaded and why it could not be.
     *
     * @return array{list: list<array{id: string, name: string}>, time: int, error: string}
     */
    private function assistantModels(): array
    {
        $settings = $this->app->settings();
        if (!Extensions::isEnabled($settings, 'assistant')) {
            return ['list' => [], 'time' => 0, 'error' => ''];
        }
        $assistant = new \Talea\Core\Assistant($settings);
        // a key saved before the list came from the provider (or under another provider): load it once
        $error = $settings->get('ai_key') !== '' && $assistant->models() === [] ? (string) $assistant->verifyKey() : '';

        return ['list' => $assistant->models(), 'time' => $assistant->modelsTime(), 'error' => $error];
    }

    /**
     * An administrator checked the changed instructions (#149): Home stops pointing to them until the next change. The form
     * carries the fingerprint of the text shown, so a change made in the meantime is not acknowledged unseen.
     */
    protected function actionAcknowledgeInstructions(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back();
        }

        return \Talea\Core\ClaudeInstructions::acknowledge($this->app, $this->request->post('instructions_seen'))
            ? $this->back('Thank you. Home no longer points to the instructions until they change again.', '', ['tab' => 'ai'])
            : $this->back('The instructions changed again in the meantime – check them once more.', '', ['tab' => 'ai'], 'error');
    }

    protected function tab(string $tab): string
    {
        return isset(self::TABS[$tab]) && self::tabAvailable($tab, $this->app->settings(), $this->db) ? $tab : 'general';
    }

    /** Is the tab offered: a tab of a feature only while the feature is on. */
    public static function tabAvailable(string $tab, \Talea\Core\Settings $settings, ?\Talea\Core\Db $db = null): bool
    {
        return $tab === 'messages' ? $db === null || Messages::hasAny($db, $settings) : !isset(self::TAB_EXTENSIONS[$tab]) || Extensions::isEnabled($settings, self::TAB_EXTENSIONS[$tab]);
    }

    /**
     * Does the key have a type verifyValue() checks – a field of the admin form that is neither a secret nor a list? The
     * import of a Talea archive validates such settings like the form and MCP do (3.3.3, N55).
     */
    public static function checkable(string $key): bool
    {
        $type = self::fieldType($key);

        return $type !== null && !str_starts_with($type, 'secret') && !str_starts_with($type, 'list');
    }

    /**
     * The type of a settings field; a language variant of a per-language setting (Settings::PER_LANGUAGE: site_name_de,
     * cookies_text_de, cookies_policy_url_de) has the type of its base. null = not a field of the admin form.
     */
    public static function fieldType(string $key): ?string
    {
        if (($message = Messages::parseKey($key)) !== null) {
            return 'message:' . $message['id'];
        }
        foreach (self::FIELDS as $field) {
            if (isset($field[$key])) {
                return $field[$key];
            }
        }
        if (preg_match('/^(.+)_(' . \Talea\Core\Language::TAG . ')$/D', $key, $m) === 1 && in_array($m[1], \Talea\Core\Settings::PER_LANGUAGE, true)) {
            return self::fieldType($m[1]);
        }

        return null;
    }

    /**
     * A settings value validated the same way as in the admin form (for MCP). null = unknown key or invalid value.
     * Switches take yes/no, on/off, true/false, 1/0 (SettingValues::flag); any other word is invalid, never "off".
     * $language: the site's default language, for the day names of opening hours.
     */
    public static function verifyValue(string $key, string $value, string $language = ''): ?string
    {
        $type = self::fieldType($key);
        if ($type === null || str_starts_with($type, 'secret') || str_starts_with($type, 'list')) {
            return null;
        }

        if ($type === 'flag') {
            return SettingValues::flag($value);
        }

        return SettingValues::sanitize($type, trim($value), false, $language);
    }
}
