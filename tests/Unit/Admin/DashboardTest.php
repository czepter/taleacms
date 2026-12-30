<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Talea\Admin\Dashboard;
use Talea\Core\App;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\View;
use Talea\Tests\Support\FakeSettings;

/**
 * Selection, fixed legal-first priority order, permissions, site publication status,
 * empty state and partial error states of the redesigned admin entry screen (TALEA-206).
 */
final class DashboardTest extends TestCase
{
    protected function setUp(): void
    {
        Language::set('en', 'admin-');
        Language::setAdminRegister('informal');
    }

    protected function tearDown(): void
    {
        Language::set('en');
        Language::setAdminRegister('');
    }

    /** @return array<string, mixed> */
    private function baseSignals(array $overrides = []): array
    {
        $modulesOverride = array_key_exists('modules', $overrides) ? $overrides['modules'] : null;
        unset($overrides['modules']);
        $signals = array_replace_recursive([
            'modules' => [
                'pages' => true,
                'appearance' => true,
                'business' => true,
                'settings' => true,
                'enquiries' => true,
                'news' => true,
                'stats' => true,
                'bookings' => true,
                'reservations' => true,
                'missing_pages' => true,
            ],
            'can_publish' => true,
            'is_admin' => true,
            'is_first_owner' => true,
            'look_family_child' => false,
            'site' => [
                'name' => 'Studio North',
                'url' => 'https://studio-north.example',
                'domain' => 'studio-north.example',
                'site_status' => 'live',
                'maintenance' => false,
                'visible_pages' => 4,
                'home_page' => 1,
                'published_news' => 1,
                'visits_30d' => 128,
                'counting_since' => null,
            ],
            'tasks' => [
                'privacy_state' => 'ok', // ok | hidden | placeholders | missing
                'privacy_page_id' => null,
                'has_active_form' => false,
                'tracking_without_cookies' => false,
                'company_incomplete' => false,
                'backup_last_time' => time(),
                'claude_instructions_pending' => false,
                'appearance_default' => false,
                'logo_missing' => false,
                'missing_descriptions' => 0,
                'missing_description_titles' => [],
                'missing_pages_count' => 0,
                'site_email_missing' => false,
            ],
            'activity' => [
                'unread_enquiries' => 0,
                'oldest_enquiry_days' => 0,
                'booking_requests' => 0,
                'pending_reservations' => 0,
                'news_awaiting' => 0,
                'pending_review' => [],
                'latest_news' => null,
            ],
            'errors' => [
                'tasks' => false,
                'activity' => false,
                'site' => false,
            ],
        ], $overrides);
        if ($modulesOverride !== null) {
            $signals['modules'] = $modulesOverride;
        }

        return $signals;
    }

    public function testPriorityOrderPlacesLegallyRequiredItemsFirst(): void
    {
        $this->assertSame([
            'privacy_policy',
            'cookie_consent',
            'company_details',
            'database_backup',
            'claude_instructions',
            'site_appearance',
            'seo_descriptions',
            'missing_pages',
            'site_email',
        ], Dashboard::OPEN_ORDER, 'documented fixed priority order puts legally required items first, then database backup');

        $view = Dashboard::compose($this->baseSignals([
            'tasks' => [
                'privacy_state' => 'hidden',
                'privacy_page_id' => 'priv-123',
                'has_active_form' => true,
                'tracking_without_cookies' => true,
                'company_incomplete' => true,
                'backup_last_time' => 0,
                'claude_instructions_pending' => true,
                'appearance_default' => true,
                'logo_missing' => true,
                'missing_descriptions' => 3,
                'missing_pages_count' => 2,
                'site_email_missing' => true,
            ],
        ]));

        $this->assertSame('privacy_policy', $view['up_next']['key']);
        $this->assertSame('Publish privacy policy', $view['up_next']['title']);
        $this->assertStringContainsString('id=priv-123', $view['up_next']['url']);
        $this->assertSame('Open draft', $view['up_next']['action']);

        $remainingKeys = array_column($view['open_items'], 'key');
        $this->assertSame([
            'cookie_consent',
            'company_details',
            'database_backup',
            'claude_instructions',
            'site_appearance',
            'seo_descriptions',
            'missing_pages',
            'site_email',
        ], $remainingKeys);
        $this->assertSame(9, $view['open_count']);
        $this->assertSame('Nine things are still missing.', $view['headline_detail']);
    }

    public function testNextItemPromotesInFixedOrderWhenEarlierItemsAreResolved(): void
    {
        $view = Dashboard::compose($this->baseSignals([
            'tasks' => [
                'privacy_state' => 'ok',
                'tracking_without_cookies' => true,
                'appearance_default' => true,
                'missing_descriptions' => 3,
            ],
        ]));

        $this->assertSame('cookie_consent', $view['up_next']['key']);
        $this->assertSame(['site_appearance', 'seo_descriptions'], array_column($view['open_items'], 'key'));
        $this->assertSame('Three things are still missing.', $view['headline_detail']);
    }

    public function testPermissionsFilterOpenItemsActivityAndSiteActions(): void
    {
        // News author: only has news permission, no pages/appearance/business/settings/enquiries/stats
        $authorView = Dashboard::compose($this->baseSignals([
            'modules' => ['news' => true],
            'can_publish' => false,
            'is_admin' => false,
            'tasks' => [
                'privacy_state' => 'hidden',
                'privacy_page_id' => 'priv-123',
                'has_active_form' => true,
                'tracking_without_cookies' => true,
                'company_incomplete' => true,
                'claude_instructions_pending' => true,
                'appearance_default' => true,
                'missing_descriptions' => 4,
                'missing_pages_count' => 3,
                'site_email_missing' => true,
            ],
            'activity' => [
                'unread_enquiries' => 2,
                'oldest_enquiry_days' => 2,
                'booking_requests' => 1,
                'pending_reservations' => 1,
                'news_awaiting' => 2,
                'latest_news' => ['public_id' => 'news-1', 'title' => 'Spring opening'],
            ],
        ]));

        $this->assertNull($authorView['up_next'], 'author sees no tasks they lack permissions to resolve');
        $this->assertSame([], $authorView['open_items']);
        $this->assertSame(0, $authorView['open_count']);
        $this->assertSame('Nothing is open right now.', $authorView['headline_detail']);
        $this->assertSame(['news_published'], array_column($authorView['activity'], 'key'), 'author only sees permitted activity');
        $this->assertNull($authorView['site']['visits_30d'], 'stats hidden without stats permission');
        $this->assertFalse($authorView['site']['can_edit'], 'Edit website hidden without pages permission');
        $this->assertNotNull($authorView['write_news'], 'author with news permission gets Write a news post in empty state');

        // Editor with pages + enquiries + business (not admin -> no appearance, no settings)
        $editorView = Dashboard::compose($this->baseSignals([
            'modules' => ['pages' => true, 'enquiries' => true, 'business' => true],
            'can_publish' => true,
            'is_admin' => false,
            'tasks' => [
                'privacy_state' => 'ok',
                'tracking_without_cookies' => true,
                'company_incomplete' => true,
                'appearance_default' => true,
                'missing_descriptions' => 1,
            ],
            'activity' => [
                'unread_enquiries' => 2,
                'oldest_enquiry_days' => 2,
            ],
        ]));

        $this->assertSame('company_details', $editorView['up_next']['key']);
        $this->assertSame(['seo_descriptions'], array_column($editorView['open_items'], 'key'));
        $this->assertSame(2, $editorView['open_count']);
        $this->assertSame('Two things are still missing.', $editorView['headline_detail']);
        $this->assertSame(['enquiries'], array_column($editorView['activity'], 'key'));
        $this->assertNull($editorView['write_news'], 'without news permission there is no Write a news post row');
    }

    public function testHeadlineCountsZeroOneTwoAndManyAccurately(): void
    {
        $zero = Dashboard::compose($this->baseSignals());
        $this->assertSame(0, $zero['open_count']);
        $this->assertSame('Nothing is open right now.', $zero['headline_detail']);

        $one = Dashboard::compose($this->baseSignals(['tasks' => ['missing_descriptions' => 1]]));
        $this->assertSame(1, $one['open_count']);
        $this->assertSame('One thing is still missing.', $one['headline_detail']);
        $this->assertSame('Describe one page for Google', $one['up_next']['title']);

        $three = Dashboard::compose($this->baseSignals([
            'tasks' => [
                'privacy_state' => 'hidden',
                'privacy_page_id' => 'p1',
                'has_active_form' => true,
                'appearance_default' => true,
                'missing_descriptions' => 3,
            ],
        ]));
        $this->assertSame(3, $three['open_count']);
        $this->assertSame('Three things are still missing.', $three['headline_detail']);
        $this->assertSame('Describe three pages for Google', $three['open_items'][1]['title']);
        $this->assertSame('3 pages without', $three['open_items'][1]['short_meta']);
    }

    public function testUnpublishedOrNonLiveWebsiteNeverClaimsOnline(): void
    {
        $cases = [
            'maintenance' => [['site' => ['maintenance' => true]], 'maintenance', 'Your website is in maintenance mode.', 'Maintenance mode'],
            'paused' => [['site' => ['site_status' => 'paused']], 'paused', 'Your website is paused.', 'Paused'],
            'archived' => [['site' => ['site_status' => 'archived']], 'archived', 'Your website is archived.', 'Archived'],
            'unpublished' => [['site' => ['visible_pages' => 0, 'home_page' => 1]], 'unpublished', 'Your website is not online yet.', 'Not online yet'],
        ];

        foreach ($cases as $name => [$override, $expectedState, $expectedHeadline, $expectedBadge]) {
            $view = Dashboard::compose($this->baseSignals($override));
            $this->assertSame($expectedState, $view['site']['state'], "$name state");
            $this->assertSame($expectedHeadline, $view['headline_status'], "$name headline");
            $this->assertStringNotContainsString('is online', $view['headline_status'], "$name must not claim online");
            $this->assertSame($expectedBadge, $view['site']['status_label'], "$name status badge");
        }
    }

    public function testLookFamilyChildAdaptsAppearanceTask(): void
    {
        $lockedWithLogo = Dashboard::compose($this->baseSignals([
            'look_family_child' => true,
            'tasks' => ['appearance_default' => true, 'logo_missing' => false],
        ]));
        $this->assertNull($lockedWithLogo['up_next'], 'child site with logo does not ask to change inherited colors');

        $lockedWithoutLogo = Dashboard::compose($this->baseSignals([
            'look_family_child' => true,
            'tasks' => ['appearance_default' => true, 'logo_missing' => true],
        ]));
        $this->assertSame('site_appearance', $lockedWithoutLogo['up_next']['key']);
        $this->assertSame('Set your logo', $lockedWithoutLogo['up_next']['title']);
    }

    public function testActivityFormattingAvoidsMiddleDotAndFormatsMobileUnifiedList(): void
    {
        $view = Dashboard::compose($this->baseSignals([
            'tasks' => [
                'privacy_state' => 'hidden',
                'privacy_page_id' => 'priv-1',
                'has_active_form' => true,
                'appearance_default' => true,
                'missing_descriptions' => 3,
            ],
            'activity' => [
                'unread_enquiries' => 2,
                'oldest_enquiry_days' => 2,
                'pending_review' => [
                    ['kind' => 'proposed_hours', 'label' => 'Proposed exceptions to the opening hours', 'count' => 2, 'url' => 'admin.php?module=business#proposed-hours', 'examples' => ['24 Dec · closed', '31 Dec']],
                ],
                'latest_news' => ['public_id' => 'news-1', 'title' => 'Autumn release'],
            ],
        ]));

        $this->assertSame('2 new enquiries', $view['activity'][0]['title']);
        $this->assertSame('The oldest has been waiting for 2 days.', $view['activity'][0]['description']);
        $this->assertSame('Oldest waiting 2 days', $view['activity'][0]['short_meta']);

        // No middot separator anywhere in rendered descriptions
        foreach ($view['activity'] as $item) {
            $this->assertStringNotContainsString('·', $item['description'], 'no middot separator in activity description');
            $this->assertStringNotContainsString('·', $item['short_meta'], 'no middot separator in mobile meta');
        }

        // Mobile unified list puts urgent enquiries first, then remaining open tasks, then other activity
        $this->assertSame(
            ['enquiries', 'site_appearance', 'seo_descriptions', 'proposed_hours', 'news_published'],
            array_column($view['mobile_items'], 'key'),
        );
    }

    public function testErrorStatesIsolateFailuresAndKeepSiteCard(): void
    {
        // Tasks failed -> headline switches to tasks error, alert card on left, site card stays
        $tasksErr = Dashboard::compose($this->baseSignals([
            'errors' => ['tasks' => true, 'activity' => false, 'site' => false],
        ]));
        $this->assertTrue($tasksErr['errors']['tasks']);
        $this->assertSame('Your tasks could not be loaded.', $tasksErr['headline_status']);
        $this->assertSame('', $tasksErr['headline_detail']);
        $this->assertNull($tasksErr['up_next']);
        $this->assertFalse($tasksErr['errors']['site']);
        $this->assertSame('live', $tasksErr['site']['state']);

        // Only activity failed -> headline and tasks stay intact, alert only in activity
        $actErr = Dashboard::compose($this->baseSignals([
            'tasks' => ['appearance_default' => true],
            'errors' => ['tasks' => false, 'activity' => true, 'site' => false],
        ]));
        $this->assertFalse($actErr['errors']['tasks']);
        $this->assertTrue($actErr['errors']['activity']);
        $this->assertSame('Your website is online.', $actErr['headline_status']);
        $this->assertSame('One thing is still missing.', $actErr['headline_detail']);
        $this->assertSame('site_appearance', $actErr['up_next']['key']);
        $this->assertSame('live', $actErr['site']['state']);
    }

    public function testGermanInformalAndFormalTranslationsMatchRequirements(): void
    {
        $signals = $this->baseSignals([
            'tasks' => [
                'privacy_state' => 'hidden',
                'privacy_page_id' => 'priv-1',
                'has_active_form' => true,
                'appearance_default' => true,
                'missing_descriptions' => 3,
            ],
            'activity' => [
                'unread_enquiries' => 2,
                'oldest_enquiry_days' => 2,
            ],
        ]);

        $du = Language::runWith('de', fn (): array => Dashboard::compose($signals), 'admin-', 'informal');
        $this->assertSame('Deine Website ist online.', $du['headline_status']);
        $this->assertSame('Drei Dinge fehlen noch.', $du['headline_detail']);
        $this->assertSame('Datenschutzerklärung veröffentlichen', $du['up_next']['title']);
        $this->assertSame('Dein Anfrageformular sammelt schon Daten, die Erklärung ist noch verborgen.', $du['up_next']['description']);
        $this->assertSame('Entwurf öffnen', $du['up_next']['action']);
        $this->assertSame('Logo und Farben festlegen', $du['open_items'][0]['title']);
        $this->assertSame('Aussehen öffnen', $du['open_items'][0]['action']);
        $this->assertSame('Drei Seiten für Google beschreiben', $du['open_items'][1]['title']);
        $this->assertSame('Seiten ansehen', $du['open_items'][1]['action']);
        $this->assertSame('2 neue Anfragen', $du['activity'][0]['title']);
        $this->assertSame('Die älteste wartet seit 2 Tagen.', $du['activity'][0]['description']);
        $this->assertSame('Beantworten', $du['activity'][0]['action']);
        $this->assertSame('Älteste seit 2 Tagen', $du['activity'][0]['short_meta']);

        $sie = Language::runWith('de', fn (): array => Dashboard::compose($signals), 'admin-', 'formal');
        $this->assertSame('Ihre Website ist online.', $sie['headline_status']);
        $this->assertSame('Drei Dinge fehlen noch.', $sie['headline_detail']);
        $this->assertSame('Ihr Anfrageformular sammelt schon Daten, die Erklärung ist noch verborgen.', $sie['up_next']['description']);

        $errDu = Language::runWith('de', fn (): array => Dashboard::compose($this->baseSignals(['errors' => ['tasks' => true]])), 'admin-', 'informal');
        $this->assertSame('Deine Aufgaben konnten nicht geladen werden.', $errDu['headline_status']);

        $errSie = Language::runWith('de', fn (): array => Dashboard::compose($this->baseSignals(['errors' => ['tasks' => true]])), 'admin-', 'formal');
        $this->assertSame('Ihre Aufgaben konnten nicht geladen werden.', $errSie['headline_status']);
    }

    public function testDatabaseBackupConditionAndPermissions(): void
    {
        // Admin of first owner, no backup yet -> shown as Up next after legal items are clear
        $noBackup = Dashboard::compose($this->baseSignals([
            'is_admin' => true,
            'is_first_owner' => true,
            'tasks' => ['backup_last_time' => 0],
        ]));
        $this->assertSame('database_backup', $noBackup['up_next']['key']);
        $this->assertSame('Create a database backup', $noBackup['up_next']['title']);
        $this->assertSame('Your site has no database backup yet.', $noBackup['up_next']['description']);
        $this->assertSame('Open backups', $noBackup['up_next']['action']);
        $this->assertSame('admin.php?module=settings&tab=backups', $noBackup['up_next']['url']);

        // Admin of first owner, last backup older than 8 days (9 days ago) -> shown
        $oldTime = strtotime('-9 days');
        $staleBackup = Dashboard::compose($this->baseSignals([
            'is_admin' => true,
            'is_first_owner' => true,
            'tasks' => ['backup_last_time' => $oldTime],
        ]));
        $this->assertSame('database_backup', $staleBackup['up_next']['key']);
        $this->assertSame('Update database backup', $staleBackup['up_next']['title']);
        $this->assertStringContainsString(format_date(date('Y-m-d H:i:s', $oldTime)), $staleBackup['up_next']['description']);

        // Admin of first owner, backup exactly 8 days ago -> NOT shown (> 8 days condition)
        $freshBoundary = Dashboard::compose($this->baseSignals([
            'is_admin' => true,
            'is_first_owner' => true,
            'tasks' => ['backup_last_time' => strtotime('-8 days')],
        ]));
        $this->assertNull($freshBoundary['up_next'], 'backup 8 days ago is still within threshold');

        // Admin of further owner (multisite agency mode) -> NOT shown (backups belong to first owner only)
        $otherOwner = Dashboard::compose($this->baseSignals([
            'is_admin' => true,
            'is_first_owner' => false,
            'tasks' => ['backup_last_time' => 0],
        ]));
        $this->assertNull($otherOwner['up_next'], 'further owner admin never sees installation backup warning');

        // Editor (non-admin, even on first owner) -> NOT shown
        $editor = Dashboard::compose($this->baseSignals([
            'modules' => ['pages' => true, 'enquiries' => true, 'business' => true],
            'is_admin' => false,
            'is_first_owner' => true,
            'tasks' => ['backup_last_time' => 0],
        ]));
        $this->assertNull($editor['up_next'], 'editor never sees database backup warning');

        // German informal (du) and formal (Sie) texts
        $du = Language::runWith('de', fn (): array => Dashboard::compose($this->baseSignals([
            'is_admin' => true,
            'is_first_owner' => true,
            'tasks' => ['backup_last_time' => 0],
        ])), 'admin-', 'informal');
        $this->assertSame('Datenbank-Backup anlegen', $du['up_next']['title']);
        $this->assertSame('Deine Website hat noch kein Datenbank-Backup.', $du['up_next']['description']);
        $this->assertSame('Backups öffnen', $du['up_next']['action']);

        $sie = Language::runWith('de', fn (): array => Dashboard::compose($this->baseSignals([
            'is_admin' => true,
            'is_first_owner' => true,
            'tasks' => ['backup_last_time' => 0],
        ])), 'admin-', 'formal');
        $this->assertSame('Datenbank-Backup anlegen', $sie['up_next']['title']);
        $this->assertSame('Ihre Website hat noch kein Datenbank-Backup.', $sie['up_next']['description']);
    }

    public function testMobileViewKeepsOpenItemsVisibleWhenOnlyActivityFails(): void
    {
        $dashboard = Dashboard::compose($this->baseSignals([
            'tasks' => [
                'privacy_state' => 'hidden',
                'privacy_page_id' => 'priv-1',
                'has_active_form' => true,
                'appearance_default' => true,
                'missing_descriptions' => 3,
            ],
            'errors' => [
                'tasks' => false,
                'activity' => true,
                'site' => false,
            ],
        ]));

        $request = new Request([], [], ['HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/admin.php']);
        $view = new View([TALEA_SYSTEM . '/views']);
        $ref = new \ReflectionClass(App::class);
        $app = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('config')->setValue($app, ['db' => ['prefix' => 'tl_']]);
        $ref->getProperty('request')->setValue($app, $request);
        $ref->getProperty('view')->setValue($app, $view);
        $ref->getProperty('settings')->setValue($app, FakeSettings::site(['site_url' => 'https://example.test', 'site_language' => 'en']));

        $html = $view->render('admin/dashboard', [
            'app' => $app,
            'modules' => [],
            'dashboard' => $dashboard,
        ]);

        // Extract the mobile block (.home-mobile-only ... up to <aside class="home-site")
        $this->assertSame(1, preg_match('#<div class="home-mobile-only">(.*?)</div>\s*</div>\s*<aside class="home-site"#s', $html, $matches));
        $mobile = $matches[1];

        $this->assertStringContainsString('class="home-mobile-list"', $mobile, 'mobile block keeps the list of remaining open items');
        $this->assertStringContainsString('Logo and colors', $mobile, 'mobile list still shows first remaining open item');
        $this->assertStringContainsString('Google descriptions', $mobile, 'mobile list still shows second remaining open item');
        $this->assertStringContainsString('role="alert"', $mobile, 'mobile block still shows the activity error card');
        $this->assertStringContainsString('Reload', $mobile, 'mobile error card offers reload');
    }

    /** Renders views/admin/dashboard.php with a minimal App stub. */
    private function renderDashboardHtml(array $dashboard, string $lang = 'en', string $register = 'informal'): string
    {
        $request = new Request([], [], ['HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/admin.php']);
        $view = new View([TALEA_SYSTEM . '/views']);
        $ref = new \ReflectionClass(App::class);
        $app = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('config')->setValue($app, ['db' => ['prefix' => 'tl_']]);
        $ref->getProperty('request')->setValue($app, $request);
        $ref->getProperty('view')->setValue($app, $view);
        $ref->getProperty('settings')->setValue($app, FakeSettings::site(['site_url' => 'https://example.test', 'site_language' => $lang]));

        return Language::runWith($lang, static fn (): string => $view->render('admin/dashboard', [
            'app' => $app,
            'modules' => [],
            'dashboard' => $dashboard,
        ]), 'admin-', $register);
    }

    /** TALEA-215: mobile rows below "Up next" have real right-aligned buttons instead of whole-row chevron links. */
    public function testMobileRowsRenderRealButtonsWithoutChevron(): void
    {
        $signals = $this->baseSignals([
            'tasks' => [
                'privacy_state' => 'hidden',
                'privacy_page_id' => 'priv-1',
                'has_active_form' => true,
                'appearance_default' => true,
                'missing_descriptions' => 3,
                'missing_description_titles' => ['Home', 'Leistungen', 'Kontakt'],
            ],
            'activity' => [
                'unread_enquiries' => 2,
                'oldest_enquiry_days' => 2,
            ],
        ]);

        $dashboard = Language::runWith('de', fn (): array => Dashboard::compose($signals), 'admin-', 'informal');
        $html = $this->renderDashboardHtml($dashboard, 'de', 'informal');

        $this->assertSame(1, preg_match('#<div class="home-mobile-only">(.*?)</div>\s*</div>\s*<aside class="home-site"#s', $html, $matches));
        $mobile = $matches[1];

        $this->assertStringNotContainsString('home-mobile-chevron', $mobile, 'mobile rows must not render chevron arrows');
        $this->assertStringNotContainsString('<a class="home-mobile-row"', $mobile, 'mobile rows must not wrap the entire row in a link');
        $this->assertStringContainsString('<li class="home-mobile-row">', $mobile, 'each mobile row is an li with body and button');
        $this->assertStringContainsString('class="navigation home-mobile-action" href="admin.php?module=enquiries&amp;status=open">Ansehen</a>', $mobile);
        $this->assertStringContainsString('class="navigation home-mobile-action" href="admin.php?module=appearance">Öffnen</a>', $mobile);
        $this->assertStringContainsString('class="navigation home-mobile-action" href="admin.php?module=pages&amp;status=gaps">Ansehen</a>', $mobile);
    }

    /** TALEA-216 & TALEA-219b: below 860 px hide .home-guide and let the headline wrap naturally without forced line break. */
    public function testMobileCssHidesGuideButtonAndWrapsHeadlineNaturally(): void
    {
        $css = (string) file_get_contents(TALEA_ROOT . '/image/admin.css');
        $this->assertSame(1, preg_match('#@media\s*\(max-width:\s*860px\)\s*\{\s*\.home-header\b(.*?)\n\}#s', $css, $m), 'Home mobile media query exists');
        $mobileCss = $m[1];

        $this->assertMatchesRegularExpression('#a\.navigation\.home-guide\s*\{[^}]*display:\s*none#s', $mobileCss, 'TALEA-216: .home-guide hidden below 860 px');
        $this->assertMatchesRegularExpression('#\.home-header\s+h1\s+span\s*\{[^}]*display:\s*inline#s', $mobileCss, 'TALEA-219b: headline spans flow inline below 860 px');

        $html = $this->renderDashboardHtml(Dashboard::compose($this->baseSignals([
            'tasks' => ['appearance_default' => true],
        ])));
        $this->assertMatchesRegularExpression('#<span>Your website is online\.</span>\s+<span>One thing is still missing\.</span>#', $html, 'headline keeps whitespace between sentences when inline');
    }

    /** TALEA-218: "View site" links on desktop website card and mobile announce opening in a new tab. */
    public function testViewSiteLinksAnnounceNewTabOnDesktopAndMobile(): void
    {
        $enHtml = $this->renderDashboardHtml(Dashboard::compose($this->baseSignals()), 'en');
        $this->assertSame(2, substr_count($enHtml, 'View site<span class="visually-hidden"> – opens in a new tab</span>'), 'both desktop and mobile View site links announce new tab in EN');

        $deDash = Language::runWith('de', fn (): array => Dashboard::compose($this->baseSignals()), 'admin-', 'informal');
        $deHtml = $this->renderDashboardHtml($deDash, 'de', 'informal');
        $this->assertSame(2, substr_count($deHtml, 'Website ansehen<span class="visually-hidden"> – öffnet sich in einem neuen Tab</span>'), 'both desktop and mobile Website ansehen links announce new tab in DE');
    }

    /** TALEA-219a: mobile empty state shows "New for you" heading, empty copy, write-news row with button, and View site. */
    public function testMobileEmptyStateShowsNewForYouHeadingEmptyTextWriteNewsAndViewSite(): void
    {
        $deDash = Language::runWith('de', fn (): array => Dashboard::compose($this->baseSignals()), 'admin-', 'informal');
        $html = $this->renderDashboardHtml($deDash, 'de', 'informal');

        $this->assertSame(1, preg_match('#<div class="home-mobile-only">(.*?)</div>\s*</div>\s*<aside class="home-site"#s', $html, $matches));
        $mobile = $matches[1];

        $headingPos = strpos($mobile, '>Neu für dich</h2>');
        $emptyPos = strpos($mobile, 'Noch nichts Neues. Anfragen und Veröffentlichungen erscheinen hier.');
        $writePos = strpos($mobile, 'Neue News schreiben');
        $writeBtnPos = strpos($mobile, '>Schreiben</a>');
        $viewSitePos = strpos($mobile, 'class="navigation home-mobile-site"');

        $this->assertNotFalse($headingPos, 'mobile empty state renders "Neu für dich" heading');
        $this->assertNotFalse($emptyPos, 'mobile empty state renders empty note');
        $this->assertNotFalse($writePos, 'mobile empty state renders write-news row');
        $this->assertNotFalse($writeBtnPos, 'mobile empty state renders real Schreiben button');
        $this->assertNotFalse($viewSitePos, 'mobile empty state renders full-width View site button');
        $this->assertTrue($headingPos < $emptyPos && $emptyPos < $writePos && $writePos < $writeBtnPos && $writeBtnPos < $viewSitePos, 'mobile empty state elements follow expected order');
    }

    /** TALEA-219c: desktop Google descriptions row names affected pages and caps long lists sensibly. */
    public function testSeoDescriptionsRowNamesAffectedPagesAndCapsList(): void
    {
        $one = Dashboard::compose($this->baseSignals([
            'tasks' => ['missing_descriptions' => 1, 'missing_description_titles' => ['Contact']],
        ]));
        $this->assertSame('Contact has no description.', $one['up_next']['description']);

        $two = Dashboard::compose($this->baseSignals([
            'tasks' => ['missing_descriptions' => 2, 'missing_description_titles' => ['Home', 'Contact']],
        ]));
        $this->assertSame('Home and Contact have no description.', $two['up_next']['description']);

        $threeDe = Language::runWith('de', fn (): array => Dashboard::compose($this->baseSignals([
            'tasks' => ['missing_descriptions' => 3, 'missing_description_titles' => ['Home', 'Leistungen', 'Kontakt']],
        ])), 'admin-', 'informal');
        $this->assertSame('Home, Leistungen und Kontakt haben keine Beschreibung.', $threeDe['up_next']['description']);

        $fourDe = Language::runWith('de', fn (): array => Dashboard::compose($this->baseSignals([
            'tasks' => ['missing_descriptions' => 4, 'missing_description_titles' => ['Home', 'Leistungen', 'Kontakt', 'Über uns']],
        ])), 'admin-', 'informal');
        $this->assertSame('Home, Leistungen, Kontakt und 1 weitere Seite haben keine Beschreibung.', $fourDe['up_next']['description']);

        $sixEn = Dashboard::compose($this->baseSignals([
            'tasks' => ['missing_descriptions' => 6, 'missing_description_titles' => ['Home', 'Services', 'Contact', 'About']],
        ]));
        $this->assertSame('Home, Services, Contact and 3 more pages have no description.', $sixEn['up_next']['description']);
    }

    /** TALEA-219d: desktop "News published" row shows title and formatted publication time. */
    public function testPublishedNewsRowShowsTitleAndFormattedTime(): void
    {
        $todayAt = date('Y-m-d') . ' 19:35:00';
        $yesterdayAt = date('Y-m-d', strtotime('-1 day')) . ' 08:15:00';
        $olderAt = date('Y-m-d', strtotime('-5 days')) . ' 14:20:00';

        $todayDe = Language::runWith('de', fn (): array => Dashboard::compose($this->baseSignals([
            'activity' => ['latest_news' => ['public_id' => 'n1', 'title' => 'Neue Werkstatt', 'published_at' => $todayAt]],
        ])), 'admin-', 'informal');
        $this->assertSame('„Neue Werkstatt“, heute 19:35', $todayDe['activity'][0]['description']);

        $todayEn = Dashboard::compose($this->baseSignals([
            'activity' => ['latest_news' => ['public_id' => 'n1', 'title' => 'Spring opening', 'published_at' => $todayAt]],
        ]));
        $this->assertSame('“Spring opening”, today 19:35', $todayEn['activity'][0]['description']);

        $yesterdayDe = Language::runWith('de', fn (): array => Dashboard::compose($this->baseSignals([
            'activity' => ['latest_news' => ['public_id' => 'n2', 'title' => 'Update', 'published_at' => $yesterdayAt]],
        ])), 'admin-', 'informal');
        $this->assertSame('„Update“, gestern 08:15', $yesterdayDe['activity'][0]['description']);

        $olderDe = Language::runWith('de', fn (): array => Dashboard::compose($this->baseSignals([
            'activity' => ['latest_news' => ['public_id' => 'n3', 'title' => 'Rückblick', 'published_at' => $olderAt]],
        ])), 'admin-', 'informal');
        $this->assertSame('„Rückblick“, ' . date('d.m.Y', strtotime($olderAt)) . ' 14:20', $olderDe['activity'][0]['description']);
    }

    /** TALEA-219e: website card counting note uses localized date format, never raw ISO YYYY-MM-DD. */
    public function testWebsiteCardFormatsCountingNoteDateWithoutRawIso(): void
    {
        $recentIso = date('Y-m-d', strtotime('-2 days'));
        $enView = Dashboard::compose($this->baseSignals([
            'site' => ['visits_30d' => 15, 'counting_since' => $recentIso],
        ]));
        $this->assertNotNull($enView['site']['counting_note']);
        $this->assertStringNotContainsString($recentIso, $enView['site']['counting_note'], 'EN website card must not show raw ISO date');
        $this->assertStringContainsString(date('j M Y', strtotime($recentIso)), $enView['site']['counting_note']);

        $deView = Language::runWith('de', fn (): array => Dashboard::compose($this->baseSignals([
            'site' => ['visits_30d' => 15, 'counting_since' => $recentIso],
        ])), 'admin-', 'informal');
        $this->assertNotNull($deView['site']['counting_note']);
        $this->assertStringNotContainsString($recentIso, $deView['site']['counting_note'], 'DE website card must not show raw ISO date');
        $this->assertStringContainsString(date('d.m.Y', strtotime($recentIso)), $deView['site']['counting_note']);
    }

    /** TALEA-219f: admin-de.php includes Logo and every single-quoted t() key used by Dashboard. */
    public function testDashboardHasNoMissingGermanTranslations(): void
    {
        $known = [];
        foreach (['de.php', 'admin-de.php', 'install-de.php'] as $dict) {
            $known += array_fill_keys(array_map('strval', array_keys(require TALEA_SYSTEM . '/languages/' . $dict)), true);
        }
        $missing = [];
        foreach ([TALEA_SYSTEM . '/src/Admin/Dashboard.php', TALEA_SYSTEM . '/views/admin/dashboard.php'] as $file) {
            $prev = '';
            foreach (\PhpToken::tokenize((string) file_get_contents($file)) as $tok) {
                if ($tok->id === T_CONSTANT_ENCAPSED_STRING && $prev === 't(' && $tok->text[0] === "'") {
                    $key = stripslashes(substr($tok->text, 1, -1));
                    if (!isset($known[$key]) && preg_match('/\p{L}{2}/u', $key) === 1 && preg_match('/^[a-z_]+$/', $key) !== 1) {
                        $missing[] = basename($file) . ': ' . $key;
                    }
                }
                if (!$tok->isIgnorable()) {
                    $prev = $tok->text === '(' && $prev === 't' ? 't(' : $tok->text;
                }
            }
        }
        $this->assertSame([], array_values(array_unique($missing)), 'every Dashboard t() key must exist in German dictionaries');
    }

    /** TALEA-221: mobile write-news subtext, black/white error card border, and lowercase unbolded zero visits. */
    public function testEntryRefinementsForWriteNewsErrorBorderAndZeroVisits(): void
    {
        $du = Language::runWith('de', fn (): array => Dashboard::compose($this->baseSignals()), 'admin-', 'informal');
        $this->assertSame('Zeig, was gerade bei dir passiert.', $du['write_news']['short_meta']);

        $sie = Language::runWith('de', fn (): array => Dashboard::compose($this->baseSignals()), 'admin-', 'formal');
        $this->assertSame('Zeigen Sie, was gerade bei Ihnen passiert.', $sie['write_news']['short_meta']);

        $en = Dashboard::compose($this->baseSignals());
        $this->assertSame('Show what is happening right now.', $en['write_news']['short_meta']);

        $css = (string) file_get_contents(TALEA_ROOT . '/image/admin.css');
        $this->assertSame(1, preg_match('/\.home-error\s*\{([^}]+)\}/', $css, $m), '.home-error rule exists');
        $this->assertStringContainsString('var(--home-text)', $m[1], 'error card border uses black/white text color');
        $this->assertStringNotContainsString('var(--error)', $m[1], 'error card border must not be red');

        $htmlDe = $this->renderDashboardHtml(Dashboard::compose($this->baseSignals([
            'site' => ['visits_30d' => 0],
        ])), 'de', 'informal');
        $this->assertStringContainsString('noch keine', $htmlDe);
        $this->assertStringNotContainsString('<strong>Noch keine</strong>', $htmlDe);
        $this->assertStringNotContainsString('<strong>noch keine</strong>', $htmlDe);
    }
}
