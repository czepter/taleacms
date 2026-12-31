<?php

declare(strict_types=1);

namespace Talea\Admin;

use Talea\Admin\Modules\News;
use Talea\Core\App;
use Talea\Core\Backup;
use Talea\Core\Booking;
use Talea\Core\BookingRequests;
use Talea\Core\ClaudeInstructions;
use Talea\Core\ErrorReport;
use Talea\Core\LookFamily;
use Talea\Core\NotFound;
use Talea\Core\Owners;
use Talea\Core\PendingReview;
use Talea\Core\Sites;
use Talea\Front\Seo;
use Talea\Front\Stats;

/**
 * Data and decision logic for the redesigned admin entry screen (Home, TALEA-206).
 *
 * Shows a single "Up next" card, followed only by remaining open items and what is new
 * for the signed-in user. Every row is derived from real database/settings state and
 * gated by the user's actual module permissions.
 *
 * Open items follow the fixed priority order in OPEN_ORDER, with legally required items
 * first. Partial load failures are isolated to the affected section so the website card
 * (and any healthy section) stays usable.
 */
final class Dashboard
{
    /**
     * Fixed priority order for open tasks on Home (legally required items first,
     * followed by governance, branding, search visibility and site operations).
     * The first matching item the user may resolve becomes "Up next"; the rest follow below.
     *
     * @var list<string>
     */
    public const array OPEN_ORDER = [
        'privacy_policy',
        'cookie_consent',
        'company_details',
        'database_backup',
        'claude_instructions',
        'site_appearance',
        'seo_descriptions',
        'missing_pages',
        'site_email',
    ];

    /** Slugs that identify a privacy policy page across supported site languages. */
    private const array PRIVACY_SLUGS = [
        'soukromi', 'osobni', 'osobnych', 'gdpr', 'dsgvo', 'privacy',
        'datenschutz', 'privacidad', 'confidentialite', 'riservatezza',
        'prywatnosc', 'prywatnosci',
    ];

    /** Number words for natural count headlines (1..10); higher counts use %d. */
    private const array OPEN_COUNT_HEADLINES = [
        1 => 'One thing is still missing.',
        2 => 'Two things are still missing.',
        3 => 'Three things are still missing.',
        4 => 'Four things are still missing.',
        5 => 'Five things are still missing.',
        6 => 'Six things are still missing.',
        7 => 'Seven things are still missing.',
        8 => 'Eight things are still missing.',
        9 => 'Nine things are still missing.',
        10 => 'Ten things are still missing.',
    ];

    /** Number words for natural "Describe N pages for Google" headings (1..10). */
    private const array SEO_PAGE_TITLES = [
        1 => 'Describe one page for Google',
        2 => 'Describe two pages for Google',
        3 => 'Describe three pages for Google',
        4 => 'Describe four pages for Google',
        5 => 'Describe five pages for Google',
        6 => 'Describe six pages for Google',
        7 => 'Describe seven pages for Google',
        8 => 'Describe eight pages for Google',
        9 => 'Describe nine pages for Google',
        10 => 'Describe ten pages for Google',
    ];

    /**
     * Loads live signals from the database and settings, isolating errors per section
     * (tasks, activity, site), and returns the composed view model for dashboard.php.
     *
     * @param array<string, class-string<Module>> $modules modules the signed-in user may open
     * @return array<string, mixed>
     */
    public static function load(App $app, array $modules): array
    {
        $db = $app->db();
        $settings = $app->settings();
        $auth = $app->auth();
        $moduleFlags = array_fill_keys(array_keys($modules), true);

        $errors = ['tasks' => false, 'activity' => false, 'site' => false];
        $visiblePages = null;
        $publishedNews = null;

        $tasks = [
            'privacy_state' => 'ok',
            'privacy_page_id' => null,
            'has_active_form' => false,
            'tracking_without_cookies' => false,
            'company_incomplete' => false,
            'backup_last_time' => null,
            'claude_instructions_pending' => false,
            'appearance_default' => false,
            'logo_missing' => false,
            'missing_descriptions' => 0,
            'missing_description_titles' => [],
            'missing_pages_count' => 0,
            'site_email_missing' => false,
        ];
        $lookFamilyChild = false;
        $isFirstOwner = true;

        try {
            $isFirstOwner = Owners::isFirst($db);
            $tasks = self::loadTasks($app, $moduleFlags, $isFirstOwner, $visiblePages, $lookFamilyChild);
        } catch (\Throwable $e) {
            self::reportFailure('tasks', $e);
            $errors['tasks'] = true;
        }

        $activity = [
            'unread_enquiries' => 0,
            'oldest_enquiry_days' => 0,
            'booking_requests' => 0,
            'pending_reservations' => 0,
            'news_awaiting' => 0,
            'pending_review' => [],
            'latest_news' => null,
        ];

        try {
            $activity = self::loadActivity($app, $modules, $publishedNews);
        } catch (\Throwable $e) {
            self::reportFailure('activity', $e);
            $errors['activity'] = true;
        }

        $siteUrl = rtrim($settings->get('site_url') ?: $app->request->origin(), '/') . rtrim($app->url(''), '/');
        $site = [
            'name' => $settings->get('site_name'),
            'url' => $siteUrl,
            'domain' => (string) preg_replace('#^https?://#i', '', $siteUrl),
            'site_status' => (string) ($app->site['status'] ?? 'live'),
            'maintenance' => $settings->bool('maintenance'),
            'visible_pages' => 1,
            'home_page' => $settings->int('home_page'),
            'published_news' => 0,
            'visits_30d' => null,
            'counting_since' => null,
        ];

        try {
            if ($visiblePages === null) {
                $visiblePages = (int) $db->value('SELECT COUNT(*) FROM {pages} WHERE deleted_at IS NULL AND visible = TRUE');
            }
            $site['visible_pages'] = $visiblePages;
            if ($visiblePages === 0 && $site['home_page'] === 0) {
                $publishedNews ??= (int) $db->value('SELECT COUNT(*) FROM {news} WHERE deleted_at IS NULL AND visible = TRUE AND published_at <= NOW()');
                $site['published_news'] = $publishedNews;
            }
            if (isset($modules['stats'])) {
                $since = date('Y-m-d', strtotime('-29 days'));
                $tomorrow = date('Y-m-d', strtotime('+1 day'));
                $site['visits_30d'] = (int) $db->value(
                    'SELECT COALESCE(SUM(visits), 0) FROM {stats_days} WHERE day >= ? AND day < ?',
                    [$since, $tomorrow],
                );
                $site['counting_since'] = Stats::countingChange($db, $settings);
            }
        } catch (\Throwable $e) {
            // Keep basic site metadata (status, domain, links) if only stats or page count fails.
            self::reportFailure('site', $e);
            $errors['site'] = true;
        }

        $signals = [
            'modules' => $moduleFlags,
            'can_publish' => $auth->canPublish(),
            'is_admin' => $auth->isAdmin(),
            'is_first_owner' => $isFirstOwner,
            'look_family_child' => $lookFamilyChild,
            'site' => $site,
            'tasks' => $tasks,
            'activity' => $activity,
            'errors' => $errors,
        ];

        return self::compose($signals, static fn (string $path): string => $app->url($path));
    }

    /**
     * Pure composition of the dashboard view model from collected signals.
     * Separated from database access so selection, priority order, permissions,
     * headline counting, empty states and error isolation are unit-testable.
     *
     * @param array<string, mixed> $signals
     * @param callable(string): string|null $urlBuilder
     * @return array<string, mixed>
     */
    public static function compose(array $signals, ?callable $urlBuilder = null): array
    {
        $url = $urlBuilder ?? static fn (string $path): string => $path;
        $modules = (array) ($signals['modules'] ?? []);
        $canPublish = (bool) ($signals['can_publish'] ?? false);
        $isAdmin = (bool) ($signals['is_admin'] ?? false);
        $isFirstOwner = (bool) ($signals['is_first_owner'] ?? true);
        $lookFamilyChild = (bool) ($signals['look_family_child'] ?? false);
        $siteIn = (array) ($signals['site'] ?? []);
        $tasksIn = (array) ($signals['tasks'] ?? []);
        $activityIn = (array) ($signals['activity'] ?? []);
        $errors = [
            'tasks' => (bool) ($signals['errors']['tasks'] ?? false),
            'activity' => (bool) ($signals['errors']['activity'] ?? false),
            'site' => (bool) ($signals['errors']['site'] ?? false),
        ];

        $siteState = self::resolveSiteState($siteIn);
        $siteStatusLabel = match ($siteState) {
            'live' => t('Live'),
            'maintenance' => t('Maintenance mode'),
            'paused' => t('Paused'),
            'archived' => t('Archived'),
            default => t('Not online yet'),
        };

        $openAll = $errors['tasks'] ? [] : self::buildOpenItems($modules, $tasksIn, $isAdmin, $isFirstOwner, $lookFamilyChild, $url);
        $openCount = count($openAll);
        $upNext = $openAll[0] ?? null;
        $openItems = array_slice($openAll, 1);

        if ($errors['tasks']) {
            $headlineStatus = t('Your tasks could not be loaded.');
            $headlineDetail = '';
        } else {
            $headlineStatus = match ($siteState) {
                'live' => t('Your website is online.'),
                'maintenance' => t('Your website is in maintenance mode.'),
                'paused' => t('Your website is paused.'),
                'archived' => t('Your website is archived.'),
                default => t('Your website is not online yet.'),
            };
            $headlineDetail = self::openCountHeadline($openCount);
        }

        $activity = $errors['activity'] ? [] : self::buildActivityItems($modules, $canPublish, $activityIn, $url);
        $writeNews = !$errors['tasks'] && $openCount === 0 && !empty($modules['news']) ? [
            'key' => 'write_news',
            'title' => t('Write a news post'),
            'description' => t('Show what is happening right now.'),
            'short_title' => t('Write a news post'),
            'short_meta' => t('Show what is happening right now.'),
            'action' => t('Write'),
            'short_action' => t('Write'),
            'url' => $url('admin.php?module=news&action=new'),
        ] : null;

        // Mobile unified list: urgent incoming items first, then remaining open tasks, then other activity.
        $urgentKeys = ['enquiries', 'booking_requests', 'reservations', 'news_awaiting'];
        $urgentActivity = array_values(array_filter($activity, static fn (array $item): bool => in_array($item['key'], $urgentKeys, true)));
        $otherActivity = array_values(array_filter($activity, static fn (array $item): bool => !in_array($item['key'], $urgentKeys, true)));
        $mobileItems = [...$urgentActivity, ...$openItems, ...$otherActivity];

        $visits30d = !empty($modules['stats']) && isset($siteIn['visits_30d'])
            ? (int) $siteIn['visits_30d']
            : null;
        $countingSince = !empty($modules['stats']) && is_string($siteIn['counting_since'] ?? null) && $siteIn['counting_since'] !== ''
            ? $siteIn['counting_since']
            : null;
        $countingNote = $visits30d !== null && $countingSince !== null && $countingSince > date('Y-m-d', strtotime('-30 days'))
            ? Stats::countingNote(format_date($countingSince))
            : null;

        return [
            'headline_status' => $headlineStatus,
            'headline_detail' => $headlineDetail,
            'open_count' => $openCount,
            'is_empty' => !$errors['tasks'] && $openCount === 0,
            'up_next' => $upNext,
            'open_items' => $openItems,
            'activity' => $activity,
            'write_news' => $writeNews,
            'mobile_items' => $mobileItems,
            'errors' => $errors,
            'site' => [
                'name' => (string) ($siteIn['name'] ?? ''),
                'url' => (string) ($siteIn['url'] ?? ''),
                'domain' => (string) ($siteIn['domain'] ?? ''),
                'state' => $siteState,
                'status_label' => $siteStatusLabel,
                'visits_30d' => $visits30d,
                'counting_note' => $countingNote,
                'stats_url' => !empty($modules['stats']) ? $url('admin.php?module=stats&days=30') : null,
                'can_edit' => !empty($modules['pages']),
                'edit_url' => $url('admin.php?module=pages&action=website'),
                'view_url' => $url(''),
            ],
        ];
    }

    /**
     * Records a caught dashboard section failure to the local error log and optional tracker.
     */
    private static function reportFailure(string $section, \Throwable $e): void
    {
        ErrorReport::log($e, ErrorReport::capture($e, 'error', ['tags' => ['dashboard' => $section]]));
    }

    /**
     * Collects task signals from the database and settings.
     *
     * @param array<string, bool> $modules
     * @return array<string, mixed>
     */
    private static function loadTasks(App $app, array $modules, bool $isFirstOwner, ?int &$visiblePages, bool &$lookFamilyChild): array
    {
        $db = $app->db();
        $settings = $app->settings();

        $privacyState = 'ok';
        $privacyPageId = null;
        $missingDescriptions = 0;
        $missingDescriptionTitles = [];

        if (!empty($modules['pages'])) {
            $summary = $db->one(
                'SELECT COALESCE(SUM(CASE WHEN visible = TRUE THEN 1 ELSE 0 END), 0) AS visible_n,'
                . " COALESCE(SUM(CASE WHEN visible = TRUE AND noindex = FALSE AND TRIM(COALESCE(description, '')) = '' THEN 1 ELSE 0 END), 0) AS no_desc_n"
                . ' FROM {pages} WHERE deleted_at IS NULL',
            ) ?? [];
            $visiblePages = (int) ($summary['visible_n'] ?? 0);
            $missingDescriptions = (int) ($summary['no_desc_n'] ?? 0);
            if ($missingDescriptions > 0) {
                $missingDescriptionTitles = array_values(array_filter(
                    array_map(
                        static fn (array $r): string => trim((string) ($r['title'] ?? '')),
                        $db->all(
                            "SELECT title FROM {pages} WHERE deleted_at IS NULL AND visible = TRUE AND noindex = FALSE AND TRIM(COALESCE(description, '')) = ''"
                            . ' ORDER BY sort_order ASC, page_id ASC LIMIT 4',
                        ),
                    ),
                    static fn (string $title): bool => $title !== '',
                ));
            }

            $policyUrl = trim($settings->get('cookies_policy_url'));
            if (!preg_match('#^https?://#i', $policyUrl)) {
                [$privacyState, $privacyPageId] = self::inspectPrivacyPolicy($db);
            }
        }

        $siteEmailMissing = !empty($modules['settings']) && trim($settings->get('site_email')) === '';
        $hasActiveForm = false;
        if (($privacyState === 'hidden' || $siteEmailMissing) && (!empty($modules['pages']) || !empty($modules['settings']))) {
            $hasActiveForm = self::hasActiveForm($db);
        }

        $tracking = trim(
            $settings->get('ga4_id')
            . $settings->get('gtm_id')
            . $settings->get('matomo_url')
            . $settings->get('marketing_code')
            . Seo::pixels($settings),
        ) !== '';
        $trackingWithoutCookies = !empty($modules['settings']) && $tracking && $settings->get('cookies_mode') === 'none';

        $companyIncomplete = !empty($modules['business']) && (
            trim($settings->get('company_street')) === ''
            || (trim($settings->get('company_phone')) === '' && trim($settings->get('company_email')) === '' && trim($settings->get('site_email')) === '')
        );

        $backupLastTime = null;
        if ($app->auth()->isAdmin() && !empty($modules['settings']) && $isFirstOwner) {
            $backupLastTime = (int) (Backup::listAll()[0]['time'] ?? 0);
        }

        $claudePending = !empty($modules['settings']) && ClaudeInstructions::pending($app) !== null;

        $logoMissing = trim($settings->get('logo')) === '';
        $appearanceDefault = !empty($modules['appearance']) && $logoMissing && !$settings->bool('appearance_saved');
        if (!empty($modules['appearance']) && Sites::enabled()) {
            $lookFamilyChild = LookFamily::parent($db) !== null;
        }

        $missingPagesCount = !empty($modules['missing_pages']) ? count(NotFound::pending($app)) : 0;

        return [
            'privacy_state' => $privacyState,
            'privacy_page_id' => $privacyPageId,
            'has_active_form' => $hasActiveForm,
            'tracking_without_cookies' => $trackingWithoutCookies,
            'company_incomplete' => $companyIncomplete,
            'backup_last_time' => $backupLastTime,
            'claude_instructions_pending' => $claudePending,
            'appearance_default' => $appearanceDefault,
            'logo_missing' => $logoMissing,
            'missing_descriptions' => $missingDescriptions,
            'missing_description_titles' => $missingDescriptionTitles,
            'missing_pages_count' => $missingPagesCount,
            'site_email_missing' => $siteEmailMissing && $hasActiveForm,
        ];
    }

    /**
     * Collects "New for you" activity signals from the database.
     *
     * @param array<string, class-string<Module>> $modules
     * @return array<string, mixed>
     */
    private static function loadActivity(App $app, array $modules, ?int &$publishedNews): array
    {
        $db = $app->db();
        $settings = $app->settings();
        $auth = $app->auth();

        $unreadEnquiries = 0;
        $oldestEnquiryDays = 0;
        if (isset($modules['enquiries'])) {
            $enq = $db->one(
                "SELECT COUNT(*) AS n, MIN(created_at) AS oldest FROM {enquiries} WHERE status = 0 AND category <> 'spam' AND deleted_at IS NULL",
            ) ?? [];
            $unreadEnquiries = (int) ($enq['n'] ?? 0);
            if ($unreadEnquiries > 0 && !empty($enq['oldest'])) {
                $oldestDay = substr((string) $enq['oldest'], 0, 10);
                $today = date('Y-m-d');
                $oldestEnquiryDays = max(0, (int) floor((strtotime($today . ' 00:00:00') - strtotime($oldestDay . ' 00:00:00')) / 86400));
            }
        }

        $bookingRequests = isset($modules['bookings']) && Booking::isOn($settings)
            ? BookingRequests::waitingCount($db)
            : 0;

        $pendingReservations = isset($modules['reservations'])
            ? (int) $db->value("SELECT COUNT(*) FROM {reservations} WHERE status = 'pending' AND hold_until > NOW() AND starts_at > NOW()")
            : 0;

        $newsAwaiting = isset($modules['news']) && $auth->canPublish()
            ? News::countAwaitingPublication($app)
            : 0;

        $latestNews = null;
        if (isset($modules['news'])) {
            $row = $db->one(
                'SELECT c.public_id, c.title, c.published_at FROM {news} c'
                . ' WHERE c.deleted_at IS NULL AND c.visible = TRUE AND c.published_at <= NOW()'
                . ' AND c.published_at >= NOW() - INTERVAL 30 DAY'
                . $auth->articleScope('c.')
                . ' ORDER BY c.published_at DESC, c.news_id DESC LIMIT 1',
            );
            if ($row !== null) {
                $latestNews = [
                    'public_id' => (string) $row['public_id'],
                    'title' => (string) $row['title'],
                    'published_at' => (string) ($row['published_at'] ?? ''),
                ];
                $publishedNews = 1;
            }
        }

        $pendingReview = [];
        foreach (PendingReview::all($app, $modules) as $entry) {
            if ($entry['kind'] === 'booking_requests') {
                continue;
            }
            // PendingReview's news_drafts includes News::AWAITING_PUBLICATION; keep only non-author drafts when news_awaiting is shown.
            if ($entry['kind'] === 'news_drafts' && $newsAwaiting > 0) {
                $whereOther = 'FROM {news} c WHERE c.visible = FALSE AND c.deleted_at IS NULL'
                    . $auth->articleScope('c.')
                    . ' AND COALESCE(c.edited_at, c.published_at) >= NOW() - INTERVAL ' . PendingReview::ITEM_DAYS . ' DAY'
                    . ' AND (c.author_id IS NULL OR c.author_id NOT IN (SELECT user_id FROM {users} WHERE admin = 0))';
                $otherRows = $db->all('SELECT c.title ' . $whereOther . ' ORDER BY COALESCE(c.edited_at, c.published_at) DESC LIMIT ' . (PendingReview::EXAMPLES + 1));
                if ($otherRows === []) {
                    continue;
                }
                $entry['count'] = count($otherRows) > PendingReview::EXAMPLES
                    ? (int) $db->value('SELECT COUNT(*) ' . $whereOther)
                    : count($otherRows);
                $entry['examples'] = array_map(
                    static fn (array $r): string => (string) $r['title'],
                    array_slice($otherRows, 0, PendingReview::EXAMPLES),
                );
            }
            $pendingReview[] = $entry;
        }

        return [
            'unread_enquiries' => $unreadEnquiries,
            'oldest_enquiry_days' => $oldestEnquiryDays,
            'booking_requests' => $bookingRequests,
            'pending_reservations' => $pendingReservations,
            'news_awaiting' => $newsAwaiting,
            'pending_review' => $pendingReview,
            'latest_news' => $latestNews,
        ];
    }

    /**
     * Checks the state of the site's privacy policy page.
     *
     * @return array{0: string, 1: ?string} [state (ok|hidden|placeholders|missing), page public_id or null]
     */
    private static function inspectPrivacyPolicy(\Talea\Core\Db $db): array
    {
        $slugMatch = implode(' OR ', array_map(
            static fn (string $w): string => "LOWER(slug) LIKE '%" . $w . "%'",
            self::PRIVACY_SLUGS,
        ));
        $rows = $db->all(
            "SELECT public_id, visible, text FROM {pages} WHERE deleted_at IS NULL AND ({$slugMatch}) ORDER BY visible DESC, page_id ASC LIMIT 10",
        );

        $hiddenId = null;
        $placeholderId = null;
        foreach ($rows as $row) {
            $hasPlaceholders = preg_match('/\[[^\]\s][^\]]*\]/', (string) ($row['text'] ?? '')) === 1;
            if ((bool) $row['visible'] && !$hasPlaceholders) {
                return ['ok', null];
            }
            if (!(bool) $row['visible'] && $hiddenId === null) {
                $hiddenId = (string) $row['public_id'];
            } elseif ((bool) $row['visible'] && $hasPlaceholders && $placeholderId === null) {
                $placeholderId = (string) $row['public_id'];
            }
        }

        if ($hiddenId !== null) {
            return ['hidden', $hiddenId];
        }
        if ($placeholderId !== null) {
            return ['placeholders', $placeholderId];
        }

        return ['missing', null];
    }

    /** Whether the published site currently exposes an enquiry/contact form. */
    private static function hasActiveForm(\Talea\Core\Db $db): bool
    {
        if ($db->value('SELECT 1 FROM {forms} WHERE build IS NOT NULL LIMIT 1') !== null) {
            return true;
        }

        return $db->value(
            'SELECT 1 FROM {pages} WHERE deleted_at IS NULL AND visible = TRUE'
            . " AND (build LIKE '%\"type\":\"form\"%' OR build LIKE '%\"type\":\"form_embed\"%') LIMIT 1",
        ) !== null;
    }

    /**
     * Resolves the honest publication state of the site so the dashboard never
     * claims a paused, archived, maintenance or unpublished site is "online".
     *
     * @param array<string, mixed> $site
     */
    private static function resolveSiteState(array $site): string
    {
        $rawStatus = (string) ($site['site_status'] ?? 'live');
        if ($rawStatus === 'archived') {
            return 'archived';
        }
        if (!empty($site['maintenance'])) {
            return 'maintenance';
        }
        if ($rawStatus === 'paused') {
            return 'paused';
        }
        $effective = Sites::effectiveStatus($rawStatus, false);
        if ($effective !== 'live') {
            return $effective;
        }
        $visiblePages = (int) ($site['visible_pages'] ?? 0);
        $homePage = (int) ($site['home_page'] ?? 0);
        $publishedNews = (int) ($site['published_news'] ?? 0);
        if ($visiblePages === 0 && !($homePage === 0 && $publishedNews > 0)) {
            return 'unpublished';
        }

        return 'live';
    }

    private static function openCountHeadline(int $count): string
    {
        if ($count <= 0) {
            return t('Nothing is open right now.');
        }

        return isset(self::OPEN_COUNT_HEADLINES[$count])
            ? t(self::OPEN_COUNT_HEADLINES[$count])
            : t('%d things are still missing.', $count);
    }

    /**
     * Builds the ordered list of open items in OPEN_ORDER, filtered by permissions.
     *
     * @param array<string, bool> $modules
     * @param array<string, mixed> $tasks
     * @param callable(string): string $url
     * @return list<array{key: string, title: string, description: string, short_title: string, short_meta: string, action: string, short_action: string, url: string}>
     */
    private static function buildOpenItems(array $modules, array $tasks, bool $isAdmin, bool $isFirstOwner, bool $lookFamilyChild, callable $url): array
    {
        $items = [];
        foreach (self::OPEN_ORDER as $key) {
            $item = match ($key) {
                'privacy_policy' => self::buildPrivacyTask($modules, $tasks, $url),
                'cookie_consent' => !empty($modules['settings']) && !empty($tasks['tracking_without_cookies']) ? [
                    'key' => 'cookie_consent',
                    'title' => t('Enable cookie banner'),
                    'description' => t('Analytics or marketing scripts load without visitor consent.'),
                    'short_title' => t('Cookie banner'),
                    'short_meta' => t('Tracking without consent'),
                    'action' => t('Open settings'),
                    'short_action' => t('Open'),
                    'url' => $url('admin.php?module=settings&tab=cookies'),
                ] : null,
                'company_details' => !empty($modules['business']) && !empty($tasks['company_incomplete']) ? [
                    'key' => 'company_details',
                    'title' => t('Add company details'),
                    'description' => t('Address and contact details appear in the footer and imprint.'),
                    'short_title' => t('Company details'),
                    'short_meta' => t('Address missing'),
                    'action' => t('Open details'),
                    'short_action' => t('Open'),
                    'url' => $url('admin.php?module=business'),
                ] : null,
                'database_backup' => self::buildBackupTask($modules, $tasks, $isAdmin, $isFirstOwner, $url),
                'claude_instructions' => !empty($modules['settings']) && !empty($tasks['claude_instructions_pending']) ? [
                    'key' => 'claude_instructions',
                    'title' => t('Check AI instructions'),
                    'description' => t('The instructions for connected AI tools were changed and need review.'),
                    'short_title' => t('AI instructions'),
                    'short_meta' => t('Review changes'),
                    'action' => t('Check instructions'),
                    'short_action' => t('Review'),
                    'url' => $url('admin.php?module=settings&tab=ai#instructions-change'),
                ] : null,
                'site_appearance' => self::buildAppearanceTask($modules, $tasks, $lookFamilyChild, $url),
                'seo_descriptions' => self::buildSeoDescriptionsTask($modules, $tasks, $url),
                'missing_pages' => self::buildMissingPagesTask($modules, $tasks, $url),
                'site_email' => !empty($modules['settings']) && !empty($tasks['site_email_missing']) ? [
                    'key' => 'site_email',
                    'title' => t('Add site email'),
                    'description' => t('Enquiries and password resets need a recipient address.'),
                    'short_title' => t('Site email'),
                    'short_meta' => t('Missing'),
                    'action' => t('Open settings'),
                    'short_action' => t('Open'),
                    'url' => $url('admin.php?module=settings&tab=general#site_email'),
                ] : null,
            };
            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * Database backup warning: shown only to administrators of the first owner when no backup exists
     * or the latest backup is older than 8 days.
     *
     * @param array<string, bool> $modules
     * @param array<string, mixed> $tasks
     * @param callable(string): string $url
     * @return array{key: string, title: string, description: string, short_title: string, short_meta: string, action: string, short_action: string, url: string}|null
     */
    private static function buildBackupTask(array $modules, array $tasks, bool $isAdmin, bool $isFirstOwner, callable $url): ?array
    {
        if (!$isAdmin || !$isFirstOwner || empty($modules['settings'])) {
            return null;
        }
        $lastBackup = $tasks['backup_last_time'] ?? null;
        if (!is_int($lastBackup)) {
            return null;
        }
        if ($lastBackup > 0 && days_ago($lastBackup) <= 8) {
            return null;
        }
        if ($lastBackup === 0) {
            return [
                'key' => 'database_backup',
                'title' => t('Create a database backup'),
                'description' => t('Your site has no database backup yet.'),
                'short_title' => t('Database backup'),
                'short_meta' => t('No backup yet'),
                'action' => t('Open backups'),
                'short_action' => t('Open'),
                'url' => $url('admin.php?module=settings&tab=backups'),
            ];
        }
        $formatted = format_date(date('Y-m-d H:i:s', $lastBackup));

        return [
            'key' => 'database_backup',
            'title' => t('Update database backup'),
            'description' => t('The last database backup is from %s.', $formatted),
            'short_title' => t('Database backup'),
            'short_meta' => t('Last from %s', $formatted),
            'action' => t('Open backups'),
            'short_action' => t('Open'),
            'url' => $url('admin.php?module=settings&tab=backups'),
        ];
    }

    /**
     * @param array<string, bool> $modules
     * @param array<string, mixed> $tasks
     * @param callable(string): string $url
     * @return array{key: string, title: string, description: string, short_title: string, short_meta: string, action: string, short_action: string, url: string}|null
     */
    private static function buildPrivacyTask(array $modules, array $tasks, callable $url): ?array
    {
        $state = (string) ($tasks['privacy_state'] ?? 'ok');
        if (empty($modules['pages']) || $state === 'ok') {
            return null;
        }
        $pageId = is_string($tasks['privacy_page_id'] ?? null) && $tasks['privacy_page_id'] !== ''
            ? $tasks['privacy_page_id']
            : null;
        $editUrl = $pageId !== null
            ? $url('admin.php?module=pages&action=edit&id=' . $pageId)
            : $url('admin.php?module=pages&action=new');

        if ($state === 'hidden') {
            $desc = !empty($tasks['has_active_form'])
                ? t('Your enquiry form already collects data, while the policy is still hidden.')
                : t('The privacy policy is prepared as a hidden draft.');

            return [
                'key' => 'privacy_policy',
                'title' => t('Publish privacy policy'),
                'description' => $desc,
                'short_title' => t('Privacy policy'),
                'short_meta' => t('Still hidden'),
                'action' => t('Open draft'),
                'short_action' => t('Open'),
                'url' => $editUrl,
            ];
        }
        if ($state === 'placeholders') {
            return [
                'key' => 'privacy_policy',
                'title' => t('Complete privacy policy'),
                'description' => t('The page still contains placeholders in square brackets.'),
                'short_title' => t('Privacy policy'),
                'short_meta' => t('Placeholders left'),
                'action' => t('Open page'),
                'short_action' => t('Open'),
                'url' => $editUrl,
            ];
        }

        return [
            'key' => 'privacy_policy',
            'title' => t('Add privacy policy'),
            'description' => t('Visitors need to know how you handle personal data.'),
            'short_title' => t('Privacy policy'),
            'short_meta' => t('Missing'),
            'action' => t('Create page'),
            'short_action' => t('Open'),
            'url' => $url('admin.php?module=pages&action=new'),
        ];
    }

    /**
     * @param array<string, bool> $modules
     * @param array<string, mixed> $tasks
     * @param callable(string): string $url
     * @return array{key: string, title: string, description: string, short_title: string, short_meta: string, action: string, short_action: string, url: string}|null
     */
    private static function buildAppearanceTask(array $modules, array $tasks, bool $lookFamilyChild, callable $url): ?array
    {
        if (empty($modules['appearance']) || empty($tasks['appearance_default'])) {
            return null;
        }
        if ($lookFamilyChild) {
            if (empty($tasks['logo_missing'])) {
                return null;
            }

            return [
                'key' => 'site_appearance',
                'title' => t('Set your logo'),
                'description' => t('Colors come from the parent site; your logo is still missing.'),
                'short_title' => t('Logo'),
                'short_meta' => t('Not set yet'),
                'action' => t('Open appearance'),
                'short_action' => t('Open'),
                'url' => $url('admin.php?module=appearance'),
            ];
        }

        return [
            'key' => 'site_appearance',
            'title' => t('Set logo and colors'),
            'description' => t('Your website still uses the default look.'),
            'short_title' => t('Logo and colors'),
            'short_meta' => t('Still default'),
            'action' => t('Open appearance'),
            'short_action' => t('Open'),
            'url' => $url('admin.php?module=appearance'),
        ];
    }

    /**
     * @param array<string, bool> $modules
     * @param array<string, mixed> $tasks
     * @param callable(string): string $url
     * @return array{key: string, title: string, description: string, short_title: string, short_meta: string, action: string, short_action: string, url: string}|null
     */
    private static function buildSeoDescriptionsTask(array $modules, array $tasks, callable $url): ?array
    {
        $count = (int) ($tasks['missing_descriptions'] ?? 0);
        if (empty($modules['pages']) || $count <= 0) {
            return null;
        }
        $titles = array_values(array_filter(
            array_map(static fn (mixed $v): string => is_string($v) ? trim($v) : '', (array) ($tasks['missing_description_titles'] ?? [])),
            static fn (string $v): bool => $v !== '',
        ));
        $description = self::formatMissingDescriptionPages($count, $titles);

        return [
            'key' => 'seo_descriptions',
            'title' => isset(self::SEO_PAGE_TITLES[$count])
                ? t(self::SEO_PAGE_TITLES[$count])
                : t('Describe %d pages for Google', $count),
            'description' => $description,
            'short_title' => t('Google descriptions'),
            'short_meta' => $count === 1 ? t('1 page without') : t('%d pages without', $count),
            'action' => t('View pages'),
            'short_action' => t('View'),
            'url' => $url('admin.php?module=pages&status=gaps'),
        ];
    }

    /**
     * Names up to three pages missing a Google description; caps longer lists with "+ N more".
     *
     * @param list<string> $titles
     */
    private static function formatMissingDescriptionPages(int $count, array $titles): string
    {
        if ($titles === []) {
            return $count === 1
                ? t('Without a description, Google picks a snippet from the page text.')
                : t('Without descriptions, Google picks snippets from the page text.');
        }
        $shown = array_slice($titles, 0, 3);
        $shownCount = count($shown);
        if ($count <= $shownCount) {
            return match ($shownCount) {
                1 => t('%s has no description.', $shown[0]),
                2 => t('%s and %s have no description.', $shown[0], $shown[1]),
                default => t('%s, %s and %s have no description.', $shown[0], $shown[1], $shown[2]),
            };
        }
        $rest = $count - $shownCount;
        $list = implode(', ', $shown);

        return $rest === 1
            ? t('%s and 1 more page have no description.', $list)
            : t('%s and %d more pages have no description.', $list, $rest);
    }

    /**
     * @param array<string, bool> $modules
     * @param array<string, mixed> $tasks
     * @param callable(string): string $url
     * @return array{key: string, title: string, description: string, short_title: string, short_meta: string, action: string, short_action: string, url: string}|null
     */
    private static function buildMissingPagesTask(array $modules, array $tasks, callable $url): ?array
    {
        $count = (int) ($tasks['missing_pages_count'] ?? 0);
        if (empty($modules['missing_pages']) || $count <= 0) {
            return null;
        }

        return [
            'key' => 'missing_pages',
            'title' => $count === 1
                ? t('Redirect one missing address')
                : t('Redirect %d missing addresses', $count),
            'description' => t('Visitors repeatedly reached addresses that no longer exist.'),
            'short_title' => t('Missing pages'),
            'short_meta' => $count === 1 ? t('1 address') : t('%d addresses', $count),
            'action' => t('Review addresses'),
            'short_action' => t('Review'),
            'url' => $url('admin.php?module=missing_pages'),
        ];
    }

    /**
     * Builds the "New for you" activity list, strictly filtered by permissions and real data.
     *
     * @param array<string, bool> $modules
     * @param array<string, mixed> $activity
     * @param callable(string): string $url
     * @return list<array{key: string, kind: string, title: string, description: string, short_title: string, short_meta: string, action: string, short_action: string, url: string}>
     */
    private static function buildActivityItems(array $modules, bool $canPublish, array $activity, callable $url): array
    {
        $items = [];

        $unread = (int) ($activity['unread_enquiries'] ?? 0);
        if (!empty($modules['enquiries']) && $unread > 0) {
            $days = max(0, (int) ($activity['oldest_enquiry_days'] ?? 0));
            if ($unread === 1) {
                $title = t('1 new enquiry');
                $desc = $days === 0 ? t('Arrived today.') : ($days === 1 ? t('Waiting since yesterday.') : t('Waiting for %d days.', $days));
                $meta = $days === 0 ? t('Arrived today') : ($days === 1 ? t('Since yesterday') : t('Waiting %d days', $days));
            } else {
                $title = t('%s new enquiries', format_count($unread));
                $desc = $days === 0 ? t('The oldest arrived today.') : ($days === 1 ? t('The oldest has been waiting since yesterday.') : t('The oldest has been waiting for %d days.', $days));
                $meta = $days === 0 ? t('Oldest from today') : ($days === 1 ? t('Oldest since yesterday') : t('Oldest waiting %d days', $days));
            }
            $items[] = [
                'key' => 'enquiries',
                'kind' => 'enquiries',
                'title' => $title,
                'description' => $desc,
                'short_title' => $title,
                'short_meta' => $meta,
                'action' => t('Respond'),
                'short_action' => t('View'),
                'url' => $url('admin.php?module=enquiries&status=open'),
            ];
        }

        $bookings = (int) ($activity['booking_requests'] ?? 0);
        if (!empty($modules['bookings']) && $bookings > 0) {
            $title = $bookings === 1 ? t('1 new booking request') : t('%s new booking requests', format_count($bookings));
            $items[] = [
                'key' => 'booking_requests',
                'kind' => 'booking_requests',
                'title' => $title,
                'description' => t('Waiting for your confirmation.'),
                'short_title' => t('Booking requests'),
                'short_meta' => $bookings === 1 ? t('1 waiting') : t('%s waiting', format_count($bookings)),
                'action' => t('Review'),
                'short_action' => t('View'),
                'url' => $url('admin.php?module=bookings&status=pending&view=all'),
            ];
        }

        $reservations = (int) ($activity['pending_reservations'] ?? 0);
        if (!empty($modules['reservations']) && $reservations > 0) {
            $title = $reservations === 1 ? t('1 new reservation') : t('%s new reservations', format_count($reservations));
            $items[] = [
                'key' => 'reservations',
                'kind' => 'reservations',
                'title' => $title,
                'description' => t('Waiting for your confirmation.'),
                'short_title' => t('Reservations'),
                'short_meta' => $reservations === 1 ? t('1 waiting') : t('%s waiting', format_count($reservations)),
                'action' => t('Review'),
                'short_action' => t('View'),
                'url' => $url('admin.php?module=reservations'),
            ];
        }

        $newsAwaiting = (int) ($activity['news_awaiting'] ?? 0);
        if (!empty($modules['news']) && $canPublish && $newsAwaiting > 0) {
            $title = $newsAwaiting === 1
                ? t('1 news post awaiting publication')
                : t('%s news posts awaiting publication', format_count($newsAwaiting));
            $items[] = [
                'key' => 'news_awaiting',
                'kind' => 'news_awaiting',
                'title' => $title,
                'description' => t('Written by an author and ready for review.'),
                'short_title' => t('News awaiting review'),
                'short_meta' => $newsAwaiting === 1 ? t('1 draft') : t('%s drafts', format_count($newsAwaiting)),
                'action' => t('Review'),
                'short_action' => t('View'),
                'url' => $url('admin.php?module=news&status=awaiting_publication'),
            ];
        }

        foreach ((array) ($activity['pending_review'] ?? []) as $pending) {
            if (!is_array($pending) || (int) ($pending['count'] ?? 0) <= 0) {
                continue;
            }
            $kind = (string) ($pending['kind'] ?? '');
            if ($kind === '' || $kind === 'booking_requests') {
                continue;
            }
            $examples = array_map(
                static fn (string $example): string => trim(str_replace(' · ', ', ', $example)),
                array_values(array_filter((array) ($pending['examples'] ?? []), 'is_string')),
            );
            $count = (int) $pending['count'];
            $label = t((string) ($pending['label'] ?? ''));
            $summary = $examples !== []
                ? implode(', ', array_slice($examples, 0, 3))
                : ($count === 1 ? t('1 item waiting for review.') : t('%s items waiting for review.', format_count($count)));
            $items[] = [
                'key' => $kind,
                'kind' => $kind,
                'title' => $label,
                'description' => $summary,
                'short_title' => $label,
                'short_meta' => $count === 1 ? t('1 waiting') : t('%s waiting', format_count($count)),
                'action' => t('Review'),
                'short_action' => t('View'),
                'url' => $url((string) ($pending['url'] ?? 'admin.php')),
            ];
        }

        $latestNews = $activity['latest_news'] ?? null;
        if (!empty($modules['news']) && is_array($latestNews) && !empty($latestNews['public_id']) && !empty($latestNews['title'])) {
            $newsTitle = (string) $latestNews['title'];
            $publishedAt = is_string($latestNews['published_at'] ?? null) ? trim($latestNews['published_at']) : '';
            $when = $publishedAt !== '' ? self::formatPublishedWhen($publishedAt) : '';
            $description = $when !== ''
                ? t('“%s”, %s', $newsTitle, $when)
                : t('“%s”', $newsTitle);
            $items[] = [
                'key' => 'news_published',
                'kind' => 'news_published',
                'title' => t('News post published'),
                'description' => $description,
                'short_title' => t('News post published'),
                'short_meta' => $newsTitle,
                'action' => t('View'),
                'short_action' => t('View'),
                'url' => $url('admin.php?module=news&action=edit&id=' . (string) $latestNews['public_id']),
            ];
        }

        return $items;
    }

    /** Formats a publication timestamp for the "News published" row ("today 19:35", "yesterday 08:15", or localized date + time). */
    private static function formatPublishedWhen(string $publishedAt): string
    {
        try {
            $dt = new \DateTimeImmutable($publishedAt);
        } catch (\Throwable) {
            return '';
        }
        $days = days_ago($dt->getTimestamp());
        $time = $dt->format('H:i');
        if ($days === 0) {
            return t('today %s', $time);
        }
        if ($days === 1) {
            return t('yesterday %s', $time);
        }

        return format_date($dt, true);
    }
}
