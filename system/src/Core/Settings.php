<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Site settings from the table tl_settings (promenna => hodnota).
 */
final class Settings
{
    /** Default values; at the same time the list of all known settings. */
    public const array DEFAULTS = [
        'site_name' => 'My website',
        'site_url' => '',          // https://www.example.cz - links in e-mails, feeds and notifications are built from it (not from the Host header); TALEA_SITE_URL wins (Core\SiteUrl)
        'redirect_to_site_url' => '0', // a GET on another host (www, an old domain) gets a 301 to the same path on site_url (Front\Kernel::hostRedirect)
        'short_link_domain' => '', // a second host (go.example.com) on which short links also answer and are printed (Core\ShortLinks::domain)
        'site_description' => '',
        'keywords' => '',
        'site_email' => '',
        'logo' => '',
        'favicon' => '',
        'company_name' => '',          // registered business name (s.r.o., sole trader…) – "Settings → Business details"; on the site the Company details element, for search engines schema.org
        'company_type' => 'LocalBusiness',
        'company_id' => '',
        'company_vat_id' => '',
        'company_register' => '',       // entry in the commercial register (court and file number, Handelsregister…) – imprint
        'company_representative' => '',       // who represents the company (managing director, Geschäftsführer…) – imprint
        'company_street' => '',
        'company_city' => '',
        'company_postcode' => '',
        'company_country' => '',               // two-letter code of the company's country; empty = none (nothing is assumed, nothing is named in the structured data)
        'company_phone' => '',
        'company_email' => '',          // the company's public contact e-mail (Company details element, schema.org); the site e-mail is not published
        'company_hours' => '',         // opening hours by lines: "Mon–Fri 8:00–17:00" (Front\Company::openingHoursLines)
        'company_map' => '',
        'company_gps' => '',
        'enquiries_months' => '24',    // form enquiries older than this many months are deleted (personal data should not be kept forever); 0 = do not delete
        'triage_assistant' => '0',      // new enquiries are sorted by the AI assistant (2.12, Core\Triage) – off: the text goes to the AI provider
        'spam_assistant' => '0',        // the AI assistant checks a new enquiry for spam before anyone is notified (Core\Triage::spam) – off: the text goes to the AI provider
        'enquiry_kinds' => '',          // the kinds enquiries are sorted into (JSON, Core\Triage::kinds, Settings → Enquiries); empty = the built-in ones
        'job_applications_months' => '0', // applications to job openings (enquiries from a Job openings item page, Core\Jobs) are deleted after this many months; 0 = like other enquiries
        'stats_counting_since' => '',  // the day visits began to be counted by the browser's beacon (YYYY-MM-DD, internal; Front\Stats::countingChange)
        'look_draft' => '',           // draft of the look not published yet (JSON, Core\Look): design system, classes, menus
        'design_system' => '',        // colors, fonts, scale and dimensions of the site (JSON, Builder\DesignSystem); empty = default
        'dark_mode' => 'off',      // dark appearance of the site: off | auto (by the visitor's device) | dark (always dark)
        'theme_switcher' => '0',      // light / dark / by device switcher for visitors (in the header next to the languages)
        'footer_text' => '',
        'social_facebook' => '',
        'social_instagram' => '',
        'social_x' => '',
        'social_youtube' => '',
        'social_linkedin' => '',
        'time_zone' => 'Europe/Prague', // the site's time zone: news dates, scheduled publishing, statistics (App::applyTimezone)
        'site_language' => 'en',         // site language: template texts, <html lang>, structured data (Core\Language)
        'german_register' => 'informal',      // form of address in the German texts for visitors: informal (du) | formal (Sie); the administration has its own choice per user
        'additional_languages' => '',         // further language versions at /en/, /de/… (Language versions extension), comma-separated codes
        'starter_pages' => '',  // the installer's starter pages: JSON {page public id: fingerprint} (Core\StarterPages); '' = none recorded
        'home_page' => '0',     // page (tl_pages.ids) as the site's home page; 0 = news listing
        'news_per_page' => '9',        // news items per listing page
        'maintenance' => '0',              // maintenance mode: visitors see a notice, logged-in administrators see the site
        'maintenance_text' => 'We are working on the site right now. Please try again in a moment.',
        'member_signup' => 'invited',  // member login (Core\Members): invited = only people the owner invites | open = anyone may sign up with an e-mail link
        'screen_mode' => '0',          // screen mode (2.11, Front\Screen): the kiosk page /screen/<secret> for a TV in the reception
        'screen_seconds' => '10',      // seconds per slide (5–60)
        'screen_collections' => '',    // addresses of the collections shown, comma-separated
        'screen_news' => '1',          // the latest news with their images
        'screen_hours' => '1',         // today's opening hours with "Open now, until 17:00"
        'screen_clock' => '1',
        'screen_secret' => '',         // the secret part of the address; created when the mode is switched on, shown only in the administration
        'webhook_url' => '',          // where to send the data of a just-published news item (Make, Zapier...)
        'webhook_enquiries' => '',    // where to send a new enquiry from a form (CRM, Make, Zapier, n8n…)
        'webhook_secret' => '',       // created by itself; signs webhook calls (X-Talea-Signature), shown only to administrators
        'passkey_only' => '0',        // every account with a passkey for this site signs in only with it (#333, Auth::passkeyOnly); TALEA_PASSKEY_ONLY_OFF switches it off
        'require_2fa' => '',          // '' | admins (administrators) | everyone (everyone) – mandatory two-factor login
        'auto_suspend' => '',         // automatic suspension (2.8, Core\SecurityHygiene), a list: accounts = block accounts unused for 90 days, connections = revoke Claude connections unused for 60 days
        'page_cache' => '1',       // full-page cache for visitors who are not logged in (until a change or a new day, Front\Cache)
        'link_check' => '1',     // look for broken links in news, page builds and collection items in the background
        'link_check_time' => '0',
        'redirect_auto' => '0',  // create redirects for addresses visitors could not find by itself (2.14, Core\RedirectMatcher)
        'redirect_auto_threshold' => '90', // only candidates with at least this score (50–100)
        'share_buttons' => '1',             // share links under a news item
        'social_networks' => 'facebook,linkedin', // networks a published news item gets social post drafts for (2.13, Core\SocialDrafts)
        'article_outline' => '1',       // table of contents of a news item from subheadings (from three H2)
        'related_news_auto' => '1',    // related news by tags and category
        'tasks_token' => '',          // secret part of the /tasks URL for cron
        'stats' => '1',          // no longer read since 3.2: the Statistics feature (Core\Extensions 'stats') is the only switch; kept for MCP update_settings
        'suppression_key' => '',       // key of the fingerprints of erased, unsubscribed and bounced addresses (Core\Suppression): created by itself, sealed with TALEA_SECRET_KEY, kept over a restore
        'install_id' => '',            // which installation this database is (Core\InstallIdentity): made by itself, named in every backup's header, kept over a restore
        'secret_key' => '',           // created by itself; signs links, salts the statistics hashes and keys the connector credentials – cleared once TALEA_SECRET_KEY replaces it (Antispam::environmentSecret)
        // SEO and GEO
        'indexing' => '1',          // 0 = the whole site noindex + Disallow in robots.txt
        'schema_org' => '1',          // structured data JSON-LD
        'share_image' => '',           // default image for sharing
        'share_image_auto' => '1',     // a page without any share image gets one drawn by the site (2.12, Front\ShareImage)
        'verification_google' => '',
        'verification_bing' => '',
        'robots_extra' => '',
        'seo_separator' => '–',                          // %sep% in the title templates
        'seo_title_home' => '%sitename% %sep% %tagline%', // title templates (Core\SeoTitle); a page's own SEO title takes the place of %title%
        'seo_title_page' => '%title% %sep% %sitename%',
        'seo_title_news' => '%title% %sep% %sitename%',
        'seo_title_item' => '%title% %sep% %sitename%',
        'seo_title_category' => '%title% %sep% %sitename%',
        'seo_title_tag' => '%title% %sep% %sitename%',
        'seo_description_page' => '',                    // '' = the current fallback: the intro, then the first text field
        'seo_description_news' => '',
        'seo_description_item' => '',
        'seo_capitalize' => '0',                         // Title Case in generated titles
        'seo_robots' => '',                              // site-wide robots directives (Core\Robots::normalize)
        'seo_hide_empty_terms' => '1',                   // categories and tags without published news are noindex
        'seo_card' => 'large',                           // large | small: the twitter:card of pages with a share image
        'seo_audit_score' => '',                         // the last site audit score and the one before; written only by the admin Site audit screen (Audit::scored(true)); MCP never stores it
        'seo_audit_previous' => '',
        'ai_crawlers' => 'allow',   // allow | search_only (AI answers yes, training no) | block – the robots are in Front\Seo
        'url_slash' => 'none',         // none (/path) | slash (/path/) | html (/path.html) – the preferred form is canonical, the others redirect
        'llms_txt' => '1',
        'imported_recheck' => '',      // imported content checked again with today's sanitizers, JSON state (Core\ImportRecheck, 3.3.3)
        'agency_enabled' => '0',       // "Maintained by an agency": shows the card below on one or several websites; a user with an Agency role does it by itself (Core\Agency)
        'agency_name' => '',           // who built the site and looks after it – on the sign-in screen and in the admin (2.4)
        'agency_url' => '',
        'agency_email' => '',
        'agency_phone' => '',
        'agency_logo' => '',           // a path from Media (media/…) or the system (image/…)
        'lead_attribution' => '0',     // remember the first page, campaign and referring site of a visit for its leads – with consent to marketing (2.3)
        'claude_change_limit' => '0',    // guardrails for Claude (2.15, Core\Guardrails): changes per connection and hour, 0 = no limit
        'claude_destructive' => '1',     // 0 = no deleting, trashing or discarding through Claude
        'claude_protected_pages' => '',  // page ids Claude must not change
        'claude_instructions' => '',   // what the site owner wants Claude to keep to (brand voice, house rules) – every connection gets it (2.2)
        'claude_instructions_seen' => '', // sha256 of the instructions an administrator last checked (#149, Core\ClaudeInstructions); never over MCP or in an export
        'security_contact' => '',      // who takes reports of security problems (e-mail or https page) – /.well-known/security.txt (2.1)
        'news_slug' => '',          // first segment of the news URLs in every language (blog → /blog/x); empty = news (Core\Routes)
        'markdown_versions' => '1', // <page>.md, /news/<slug>.md, /<collection>/<item>.md
        'indexnow' => '0',            // report new, changed and removed addresses to the search engines that take IndexNow (Core\IndexNow, job indexnow)
        'indexnow_key' => '',
        'indexnow_state' => '',       // JSON written by Core\IndexNow: the last report, the last error, the failures in a row, the wait
        'google_hours_hash' => '',    // sha256 of the last hours payload delivered to Google Business Profile (Core\GoogleBusiness)
        // analytics
        'ga4_id' => '',
        'gtm_id' => '',                // Google Tag Manager container GTM-… (2.6): consent mode and conversion events in the data layer
        'matomo_url' => '',
        'matomo_id' => '0',
        'plausible_domain' => '',
        'plausible_url' => '',         // a self-hosted Plausible; empty = plausible.io
        'umami_id' => '',              // Umami website id (UUID)
        'umami_url' => '',             // a self-hosted Umami; empty = Umami Cloud
        'head_code' => '',
        // advertising pixels (Front\Seo::PIXELS): run only after consent to marketing, like marketing_code
        'meta_pixel_id' => '',
        'google_ads_id' => '',         // AW-…
        'linkedin_partner_id' => '',
        'tiktok_pixel_id' => '',
        'microsoft_uet_id' => '',
        'pinterest_tag_id' => '',
        // privacy and cookies
        'cookies_mode' => 'builtin', // none | builtin | external
        'cookies_external_code' => '',
        'cookies_text' => 'We use cookies to measure traffic. They help us improve the site.',
        'cookies_policy_url' => '',
        'marketing_code' => '',
        'cookies_log' => '1',    // record the consents given (evidence for a possible inspection)
        'captcha_provider' => '',      // an extra spam check for forms (2.6): hcaptcha | recaptcha | turnstile; empty = only the built-in protection
        'captcha_site_key' => '',
        'captcha_secret' => '',
        'captcha_fail_open' => '1',    // when the provider cannot be reached, accept the form on the built-in protection alone
        'cookies_log_months' => '36', // consent records older than this many months are deleted; 0 = do not delete
        'accessibility_toolbar' => '0', // the accessibility toolbar for visitors: larger text, contrast, underlined links, reduced motion (2.14, Core\Privacy)
        'enquiries_expiry' => 'delete', // what happens to an enquiry after enquiries_months: delete | anonymise (2.14, Core\Privacy)
        'booking_lead_hours' => '2',       // online booking (3.0, Core\Booking): the earliest time is this many hours ahead
        'booking_horizon_days' => '60',    // how far ahead a visitor may book
        'booking_cancel_hours' => '24',    // the customer's cancel link works until this many hours before the start
        'booking_reminder_hours' => '24',  // the reminder e-mail goes out this many hours before; 0 = none
        'booking_hold_hours' => '48',      // 3.3: a pending booking (a service that needs confirmation) holds its time this many hours
        'health_token' => '',
        'alerts_enabled' => '1',       // alert e-mails when something breaks (2.8, Core\Alerts)
        'alerts_email' => '',          // where to; empty = the site e-mail
        'alerts_kinds' => 'backups,mail,deliveries,jobs,content,notfound,security,fleet,other', // what is worth an alert, a list of Alerts::KINDS
        'alerts_interval' => '60',     // minutes between two alerts at least (Alerts::INTERVALS); 0 = right away
        'alerts_cursor' => '',         // the last event reported (internal)
        'alerts_last_sent' => '0',     // when the last alert went out (internal)
        'report_monthly' => '0',       // monthly report by e-mail (2.9, Core\MonthlyReport) – off, so an update never starts e-mailing by itself
        'report_all_sites' => '0',     // multisite, site 1 only: its monthly report carries a section for each further site (Core\AllSitesReport)
        'report_recipients' => '',     // where to, comma or line separated (at most 10); empty = the site e-mail
        'report_last_month' => '',     // the month (Y-m) whose report went out last (internal)
        'trusted_proxy' => '',         // '' | cloudflare – where the visitor's address comes from (Core\Antispam::visitorIp)
        'site_key_secret' => '',       // this site's Ed25519 key (2.9, Fleet\Keys) – internal, never exported or shown
        'fleet_console_url' => '',     // the fleet console this site reports to (2.9, Fleet\Link)
        'fleet_console_key' => '',     // its public key: the console's answers must be signed by it
        'fleet_console_name' => '',
        'fleet_site_id' => '',         // this site's public id on the console
        'fleet_last_sent' => '',
        'fleet_last_error' => '',
        'fleet_backoff' => '',         // JSON written by Fleet\Link: consecutive failures, cooldown timestamp and 404/410 pause state
        'fleet_kit' => '0',            // receive the console's shared design kit as drafts (2.16, Fleet\Kit) – off by default
        'fleet_kit_version' => '0',    // the kit version applied here
        'fleet_kit_applied_at' => '',
        'fleet_kit_error' => '',       // why the last kit was refused (English, translated where shown)
        'fleet_web_server' => '',      // the web server family a web request last saw (Fleet\Heartbeat) – the cron cannot see it
        'remote_backup' => 'off', // copy of the backup off the server: off | ftp | s3
        'backup_host' => '',          // FTP server, or the S3 storage URL (s3.eu-central-1.amazonaws.com)
        'backup_user' => '',      // FTP user name / S3 access key
        'backup_password' => '',         // FTP password / S3 secret key (type "tajne")
        'backup_folder' => '',        // folder on FTP / bucket name
        'backup_region' => '',        // region S3 (eu-central-1…)
        'remote_backup_status' => '', // "YYYY-MM-DD HH:MM|ok" or the error text
        'remote_backup_keep_days' => '90', // off-site copies this site uploaded are deleted after this many days (0 = keep them all), RemoteBackup::prune
        'auto_backups' => '1',         // automatic database backup: daily when something changed, otherwise weekly
        'backup_media' => '1',         // copy media/ to the off-site target too, incrementally (1.8)
        'remote_media_status' => '',   // "YYYY-MM-DD HH:MM|ok or error|files waiting"
        'media_sync_check' => '0',     // when the background media copy last ran
        'extensions' => '',            // enabled extensions (Core\Extensions); empty = default set
        'mail_mode' => 'mail',      // mail = the server's mail() function | smtp = own SMTP server
        'mail_from' => '',             // sender address; empty = the site e-mail
        'mail_from_name' => '',        // sender name; empty = the site name
        'mail_reply_to' => '',        // address for replies (Reply-To)
        'mail_reply_to_name' => '',   // name shown with the reply address
        'smtp_host' => '',
        'smtp_port' => '587',
        'smtp_encryption' => 'tls',    // tls (STARTTLS, port 587) | ssl (port 465) | none
        'smtp_user' => '',
        'smtp_password' => '',           // type "tajne": never written back into the form
        'smtp_provider' => '',         // the mail service chosen in Settings → Mail (Core\MailServices); '' = derived from smtp_host
        'notification_check' => '0',   // when the check for newly published news items last ran
        'tasks_last_run' => '0',       // when cron last called /tasks (newsletters are sent only while cron runs)
        'newsletter_previous' => '',   // JSON N => connection (service, key, list, webhook) of the waiting removals `remove:N` (Core\Newsletter), sealed
        'newsletter_last_target' => '', // what the subscribers' marks "transferred" are about while the mailing service is switched off
        'newsletter_hourly_limit' => '300', // newsletters: at most this many e-mails per hour (the SMTP relay's limit)
        'newsletter_footer' => 'You receive this e-mail because you subscribed to our newsletter.', // newsletters: why the e-mail arrived, in the footer next to the sender (a language version has its own: newsletter_footer_de…)
        'data_cleanup' => '0',         // when the daily cleanup of personal data last COMPLETED, every step without an error (Core\Notifications)
        'data_cleanup_started' => '0', // when its last run started: a run that began and never completed is not started again for 50 minutes
        'ai_provider' => 'anthropic', // anthropic | openai | google | mistral (Core\Assistant::PROVIDERS)
        'ai_key' => '',              // API key of the AI assistant (never written back into the form)
        'ai_model' => '',              // empty = the newest model the provider lists (Core\Assistant::model())
        'ai_models' => '',             // the provider's model list as JSON {provider, time, models}, loaded from its API (Assistant::loadModels)
        'first_steps_hidden' => '0',      // the administrator hid the first steps on the dashboard
        'first_steps_skipped' => '[]',    // first steps the administrator skipped (JSON list of step names)
        'appearance_saved' => '',        // the administrator has already saved the site appearance (first steps do not count the appearance from the starter site)
    ];

    /** The owner's account-level settings (AI, time zone, languages): a new site of the owner starts with a copy of them (Core\Sites::provision). Mail settings are never copied by default. */
    public const array ACCOUNT = ['ai_provider', 'ai_key', 'ai_model', 'ai_models', 'time_zone', 'site_language', 'german_register'];

    /** Mail transport settings that a new site may explicitly adopt from another site of the same owner; sender address, sender name and reply-to stay empty. */
    public const array MAIL_TRANSPORT = ['mail_mode', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_user', 'smtp_password', 'smtp_provider'];

    /**
     * Settings that can be filled in separately for each additional language version of the site (key_en, key_de…); the
     * visitor's version reads its own value, an empty one falls back to the default language's. The cookie bar text and
     * the privacy policy link too.
     */
    public const array PER_LANGUAGE = ['site_name', 'site_description', 'cookies_text', 'cookies_policy_url', 'newsletter_footer'];

    /** @var array<string, string>|null */
    private ?array $values = null;

    /** @var array<string, string> in-memory overrides for this request only (never written to the database) */
    private array $overrides = [];

    public function __construct(private readonly Db $db)
    {
    }

    /** The database the settings come from (the mail queue needs it). */
    public function db(): Db
    {
        return $this->db;
    }

    /** Default values that are text for visitors – they are translated into the site language until the administrator changes them. */
    private const array TRANSLATED_DEFAULTS = ['maintenance_text', 'cookies_text', 'newsletter_footer'];

    public function get(string $key): string
    {
        if (array_key_exists($key, $this->overrides)) {
            return $this->overrides[$key];
        }
        $this->values ??= $this->db->pairs('SELECT name, value FROM {settings}');
        // a language version (/en/, /de/…) may have its own site name and description; empty = as in the default language
        if (in_array($key, self::PER_LANGUAGE, true) && ($language = Language::siteColumn()) !== '' && ($this->values[$key . '_' . $language] ?? '') !== '') {
            return $this->values[$key . '_' . $language];
        }

        if (isset($this->values[$key])) {
            // a password or key of an outside service is stored sealed while TALEA_SECRET_KEY is set; one that cannot be opened reads as empty (Vault, System status)
            return in_array($key, Vault::SETTINGS, true) ? Vault::openValue($this, $this->values[$key]) ?? '' : $this->values[$key];
        }

        // default texts the visitor sees, in the site language (an English site must not show the Czech maintenance notice or cookie bar)
        return in_array($key, self::TRANSLATED_DEFAULTS, true) ? t(self::DEFAULTS[$key]) : (self::DEFAULTS[$key] ?? '');
    }

    public function int(string $key): int
    {
        return (int) $this->get($key);
    }

    public function bool(string $key): bool
    {
        return $this->get($key) === '1';
    }

    /** The value as stored, a sealed one still sealed (Core\Vault, System status); '' for none. */
    public function raw(string $key): string
    {
        $this->values ??= $this->db->pairs('SELECT name, value FROM {settings}');

        return $this->values[$key] ?? '';
    }

    /** The setting is stored sealed and cannot be opened with the key in use (the variable is gone or another one): it reads as empty. */
    public function unreadable(string $key): bool
    {
        $stored = $this->raw($key);

        return Vault::isSealed($stored) && Vault::openValue($this, $stored) === null;
    }

    /** Forgets what was read: the next get() reads the table again (a value was changed behind this object, Core\Vault). */
    public function reload(): void
    {
        $this->values = null;
    }

    /** Sets an in-memory value for this request only (e.g. admin onboarding preview). Never persisted. */
    public function override(string $key, string $value): void
    {
        $this->overrides[$key] = $value;
    }

    /** Drops all in-memory request overrides. */
    public function clearOverrides(): void
    {
        $this->overrides = [];
    }

    public function set(string $key, string $value): void
    {
        if (in_array($key, Vault::SETTINGS, true)) {
            $value = Vault::sealValue($this, $value);
        }
        $this->setStored($key, $value);
        if ($key === 'news_slug') {
            Routes::setNewsSlug($value);
        }
    }

    /** Writes a value exactly as it is to be stored (already sealed where it must be): putting back what raw() read. */
    public function setStored(string $key, string $stored): void
    {
        $this->db->upsert('settings', ['name' => $key, 'value' => $stored], ['name']);
        if ($this->values !== null) {
            $this->values[$key] = $stored;
        }
        if ($key === 'maintenance') {
            Sites::touchStatus();
        }
    }
}
