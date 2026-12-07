<?php

declare(strict_types=1);

namespace Talea\Tests\Site\SiteMoveSecurity;

use Talea\Tests\Site\Support\Site;
use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;

/**
 * Was: section 38 of tools/test.sh – moving a site: the export of this site is imported into a NEW installation ("Start from an
 * export", a second Site booted inside the class). Needs from earlier sections: content with a collection, media, a redirect.
 */
#[Group('site')]
final class MoveSiteTest extends SiteTestCase
{
    use SiteFixtures;

    private const string N6_PAYLOAD = '<p class="n6" onclick="alert(1)">N6 check</p><script>alert(1)</script>';

    private static ?Site $moved = null;
    /** The name the uploaded export got on the new site. */
    private static string $file = '';

    public static function tearDownAfterClass(): void
    {
        self::$moved?->close();
        self::$moved = null;
        parent::tearDownAfterClass();
    }

    private function moved(): Site
    {
        return self::$moved ?? throw new \LogicException('The new site is not installed yet.');
    }

    private function counts(Site $site): string
    {
        return (string) $site->value("SELECT CONCAT_WS('/', (SELECT COUNT(*) FROM tl_pages WHERE deleted_at IS NULL), (SELECT COUNT(*) FROM tl_news WHERE deleted_at IS NULL), (SELECT COUNT(*) FROM tl_categories),
            (SELECT COUNT(*) FROM tl_collections), (SELECT COUNT(*) FROM tl_collection_items WHERE deleted_at IS NULL), (SELECT COUNT(*) FROM tl_components), (SELECT COUNT(*) FROM tl_classes), (SELECT COUNT(*) FROM tl_menus),
            (SELECT COUNT(*) FROM tl_popups), (SELECT COUNT(*) FROM tl_redirects), (SELECT COUNT(*) FROM tl_media), (SELECT COUNT(*) FROM tl_news_tags ns JOIN tl_news n ON n.news_id = ns.news_id WHERE n.deleted_at IS NULL))");
    }

    private function sameNumbers(Site $site): string
    {
        $home = (int) $site->value("SELECT value FROM tl_settings WHERE name = 'home_page'"); // setting values are text: no `page_id = (SELECT value …)` on PostgreSQL
        return (string) $site->value("SELECT CONCAT_WS('|', (SELECT public_id FROM tl_pages WHERE page_id = $home), (SELECT value FROM tl_settings WHERE name = 'site_name'), (SELECT JSON_EXTRACT(value, '$.colors.primary') FROM tl_settings WHERE name = 'design_system'))");
    }

    /** Builds the content of the old site and downloads its export; returns the export file. */
    public function testTheOldSiteExportsItsContentWithMedia(): string
    {
        $site = $this->site();
        $this->createTeam($site);
        $this->uploadPhoto($site);
        $site->admin()->post('/admin.php?module=redirects&action=save', ['_csrf' => $site->csrf(), 'from_path' => '/akce-leto', 'to_path' => '/kontakty', 'type' => 302]);
        $site->exec('INSERT INTO tl_redirects (public_id, from_path, to_path, match_type, type, active, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', ['0f5c1d52-6a53-4c8f-9a52-7d1f3c1b9e01', '^gallery/(\\d+)$', 'projects/$1', 'regex', 307, 0, date('Y-m-d H:i:s')]); // a rule beyond the exact address, switched off
        $site->mcp('write_notebook', ['topic' => 'history', 'title' => 'Redesign history', 'text' => 'The site moved to Talea in October 2026.']); // 2.15: the notebook moves with the site
        $site->exec("INSERT INTO tl_booking_services (name) VALUES ('Move test')"); // 3.2: a booking set-up travels with the site
        $site->exec('UPDATE tl_news SET text = CONCAT(text, ?) WHERE news_id IN (SELECT news_id FROM (SELECT MIN(news_id) AS news_id FROM tl_news WHERE deleted_at IS NULL) AS first_news)', [self::N6_PAYLOAD]); // 3.3.2: an archive from anywhere brings no script

        // 3.3.3 (N55, N50): company_map, a social link and a text fact "javascript:…" – the import drops them, a valid link and an ordinary fact stay
        $saved = $site->rows("SELECT name, value FROM tl_settings WHERE name IN ('company_map', 'social_facebook', 'social_linkedin')");
        $site->setting('company_map', 'javascript:alert(1)');
        $site->setting('social_facebook', ' JavaScript:alert(2)');
        $site->setting('social_linkedin', 'https://www.linkedin.com/company/n55');
        $site->exec("INSERT INTO tl_facts (fact_key, language, label, type, value, updated_at) VALUES ('n55promo', '', 'N55', 'text', 'javascript:alert(3)', NOW()), ('n55note', '', 'N55', 'text', 'Note: open daily', NOW())");

        $site->setting('seo_title_page', '%title% / %sitename%'); // the "Search engines" templates travel with the site

        $this->adminPost('/admin.php?module=transfer&action=export', [], '/admin.php?module=transfer');

        $site->exec("DELETE FROM tl_settings WHERE name IN ('company_map', 'social_facebook', 'social_linkedin')");
        foreach ($saved as $row) {
            $site->setting($row['name'], $row['value']);
        }
        $site->exec("DELETE FROM tl_facts WHERE fact_key IN ('n55promo', 'n55note')");

        $page = $site->admin()->get('/admin.php?module=transfer');
        preg_match('/export-[0-9a-z-]+\.zip/', $page->body, $m);
        $export = $m[0] ?? '';
        $this->assertNotSame('', $export, 'the export is listed');
        $zipFile = $site->workDir('move') . '/presun.zip';
        file_put_contents($zipFile, $site->admin()->postAdmin('/admin.php?module=transfer&action=download', ['file' => $export])->body);
        $site->exec("DELETE FROM tl_booking_services WHERE name = 'Move test'");

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipFile) === true, 'the export is a ZIP');
        $media = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $media += preg_match('#^media/.#', (string) $zip->getNameIndex($i)) === 1 ? 1 : 0;
        }
        $this->assertGreaterThan(0, $media, "the export carries the media ($media files)");

        return $zipFile;
    }

    #[Depends('testTheOldSiteExportsItsContentWithMedia')]
    public function testStartFromAnExportInstallsAnEmptySite(): void
    {
        self::$moved = Site::boot(['web' => 'export', 'siteName' => 'New site', 'extensions' => ['news']]); // the installer's "Done" page is the answer or boot() throws

        $site = $this->moved();
        $site->setting('tasks_token', 'own-' . bin2hex(random_bytes(8))); // the harness gives every site the same token; the old installer made each site's own
        $this->assertStringContainsString('Continue with the import', $site->installerResponse->body, 'installer: Start from an export leads to the import (the installer\'s own answer)');
        $this->assertSame('0/0/1', (string) $site->value("SELECT CONCAT((SELECT COUNT(*) FROM tl_pages), '/', (SELECT COUNT(*) FROM tl_news), '/', (SELECT COUNT(*) FROM tl_users))"), 'installer: Start from an export leaves the site empty');
        $this->assertStringContainsString('id="file-talea"', $site->admin()->get('/admin.php?module=transfer')->body, 'an empty site offers Import from Talea');
    }

    #[Depends('testStartFromAnExportInstallsAnEmptySite')]
    public function testThePreviewOfTheExportNeedsAConfirmation(): void
    {
        $new = $this->moved();
        $zipFile = $this->site()->workDir('move') . '/presun.zip';
        $admin = $new->admin();
        $upload = $admin->upload('/admin.php?module=transfer&action=upload', ['_csrf' => $new->csrf()], ['file' => $zipFile]);
        $preview = $admin->get(str_replace($new->base, '', $upload->redirect));

        $this->assertStringContainsString('Export of the site “Test Company”', $preview->body, 'preview of the export with counts');
        $this->assertStringContainsString('name="confirmation"', $preview->body, 'preview of the export has a confirmation');
        $file = self::$file = substr($upload->redirect, (int) strrpos($upload->redirect, 'file=') + 5);

        $admin->post('/admin.php?module=transfer&action=talea_run', ['_csrf' => $new->csrf(), 'file' => $file]);
        $this->assertSame('0', (string) $new->value('SELECT COUNT(*) FROM tl_pages'), 'without the confirmation nothing starts');
    }

    #[Depends('testThePreviewOfTheExportNeedsAConfirmation')]
    public function testTheImportRunsInBatchesAndTheNewSiteHasTheSameContent(): void
    {
        $old = $this->site();
        $new = $this->moved();
        $admin = $new->admin();
        $file = self::$file;
        // the test holds the import lock, so the background job cannot start yet and the locked site can be looked at
        $lock = fopen($new->path('storage/import/import.lock'), 'c');
        $this->assertTrue($lock !== false && flock($lock, LOCK_EX), 'the test holds the import lock');
        $csrf = $new->csrf();
        $admin->post('/admin.php?module=transfer&action=talea_run', ['_csrf' => $csrf, 'file' => $file, 'confirmation' => 1]);
        $this->assertSame(503, $new->client('import-visitor')->get('/')->status, 'a running import puts the site into maintenance');
        $this->assertSame(503, $admin->get('/')->status, 'signed-in people see the maintenance notice too');
        $this->assertSame(200, $new->client('import-probe')->get('/health')->status, 'the orchestrator probe still answers');
        $cron = $new->client('import-cron')->get('/tasks?token=' . rawurlencode($new->settingValue('tasks_token')));
        $this->assertSame(200, $cron->status, 'cron (/tasks) still answers while the import runs');
        $this->assertStringContainsString('site_import: busy', $cron->body, 'cron carries the import forward and finds it busy while the test holds its lock');
        $this->assertStringContainsString('transfer/talea?file=' . rawurlencode($file), $admin->get('/admin.php?module=pages')->redirect, 'the administration is locked: every page leads to the progress');
        $this->assertStringContainsString('data-auto-submit', $admin->get('/admin.php?module=transfer&action=talea&file=' . rawurlencode($file))->body, 'the progress reloads itself');
        flock($lock, LOCK_UN);
        fclose($lock);

        $result = null;
        for ($i = 0; $i < 80; $i++) {
            $result = $admin->get('/admin.php?module=transfer&action=talea&file=' . rawurlencode($file)); // each request carries the import forward after its response
            if ($result->contains('The site has been imported') || $result->contains('The import has stopped')) {
                break;
            }
        }
        $this->assertStringContainsString('The site has been imported', $result->body, 'the import went through in batches: ' . mb_substr($result->text(), 0, 300));
        $this->assertStringNotContainsString('data-auto-submit', $result->body, 'the result no longer reloads itself');
        $this->assertSame(200, $new->client('import-done')->get('/')->status, 'after the import the site is open again');
        $this->assertSame('', $admin->get('/admin.php?module=pages')->redirect, 'after the import the administration is open again');

        $this->assertSame($this->counts($old), $this->counts($new), 'the new site has the same content (pages/news/categories/collections/items/components/classes/menus/pop-ups/redirects/media/tags)');
        $this->assertSame('regex|307|projects/$1|0', (string) $new->value("SELECT CONCAT_WS('|', match_type, type, to_path, (SELECT COUNT(*) FROM tl_redirects WHERE match_type = 'regex' AND active = TRUE)) FROM tl_redirects WHERE match_type = 'regex'"), 'a redirect rule keeps its match type, type and switch');
        $this->assertSame($this->sameNumbers($old), $this->sameNumbers($new), 'same public ids and values: home page, site name and the design system came along');
        $this->assertSame('%title% / %sitename%', (string) $new->value("SELECT value FROM tl_settings WHERE name = 'seo_title_page'"), 'the SEO title templates came along');
        $this->assertSame('1/0', (string) $new->value("SELECT CONCAT(SUM(text LIKE '%<p class=\"n6\">N6 check</p>%'), '/', SUM(text LIKE '%onclick%' OR text LIKE '%<script%')) FROM tl_news WHERE text LIKE '%N6 check%'"),
            '3.3.2: news HTML from the export is sanitized, its structure and classes kept');
        $old->exec('UPDATE tl_news SET text = REPLACE(text, ?, \'\')', [self::N6_PAYLOAD]);
        $this->assertSame('0|https://www.linkedin.com/company/n55|n55note', (string) $new->value("SELECT CONCAT_WS('|', (SELECT COUNT(*) FROM tl_settings WHERE value LIKE '%javascript:%'), (SELECT value FROM tl_settings WHERE name = 'social_linkedin'), (SELECT GROUP_CONCAT(fact_key ORDER BY fact_key) FROM tl_facts WHERE fact_key LIKE 'n55%'))"),
            '3.3.3 (N55, N50): the import drops javascript: in company_map, a social link and a text fact; a valid link and ordinary text came along');
        $this->assertSame('1/' . $new->base . '/0/1', (string) $new->value("SELECT CONCAT_WS('/', (SELECT COUNT(*) FROM tl_users), (SELECT value FROM tl_settings WHERE name = 'site_url'), (SELECT COUNT(*) FROM tl_settings WHERE name IN ('webhook_secret', 'smtp_password') AND value <> ''), (SELECT COUNT(DISTINCT author_id) FROM tl_news))"),
            'accounts and secrets stay on the new site (users, site address, tokens)');
    }

    #[Depends('testTheImportRunsInBatchesAndTheNewSiteHasTheSameContent')]
    public function testTheMovedSiteRunsWithItsMediaNotebookAndBookings(): void
    {
        $old = $this->site();
        $new = $this->moved();

        $bookingsFromExport = $old->php('echo version_compare(TALEA_VERSION, "3.2.0", "<") ? 1 : 0;');
        $this->assertSame("1|$bookingsFromExport", (string) $new->value("SELECT CONCAT((SELECT COUNT(*) FROM tl_booking_services WHERE name = 'Move test'), '|', (SELECT FIND_IN_SET('bookings', value) > 0 FROM tl_settings WHERE name = 'extensions'))"),
            "3.2: the booking set-up came along; Bookings follow the export's version (an export from before 3.2 switches them on)");
        $this->assertNotSame($old->settingValue('tasks_token'), $new->settingValue('tasks_token'), 'the new site keeps its own cron address');
        $this->assertStringStartsWith('own-', $new->settingValue('tasks_token'), 'the cron address did not come from the old site');

        $media = (string) $new->value('SELECT image_path FROM tl_media ORDER BY media_id LIMIT 1');
        $this->assertTrue($media !== '' && is_file($new->path($media)), "the media files are on the new site ($media)");
        $php = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($new->path('media'), \FilesystemIterator::SKIP_DOTS)) as $f) {
            if (str_ends_with((string) $f, '.php')) {
                $php[] = (string) $f;
            }
        }
        $this->assertSame([], $php, 'no PHP came into media/');

        $home = $new->client()->get('/');
        $this->assertSame(200, $home->status, 'the moved site runs');
        $this->assertStringContainsString('Test Company', $home->body, 'the moved site shows the old name');
        $this->assertSame('1|history|Redesign history|test', (string) $new->value("SELECT CONCAT(COUNT(*), '|', MAX(topic), '|', MAX(title), '|', MAX(author)) FROM tl_notebook"), '2.15: the notebook moved with the site (the note, its topic and author)');

        $slug = (string) $new->value("SELECT slug FROM tl_pages WHERE visible = 1 AND deleted_at IS NULL AND page_id <> (SELECT value FROM tl_settings WHERE name = 'home_page') ORDER BY page_id LIMIT 1");
        $h1 = static function (Site $s) use ($slug): string {
            preg_match('/<h1[^>]*>[^<]*/', $s->client()->get('/' . $slug)->body, $m);

            return $m[0] ?? '';
        };
        $this->assertNotSame('', $h1($old), 'the page has a heading');
        $this->assertSame($h1($old), $h1($new), 'a moved page looks the same');
    }

    #[Depends('testTheImportRunsInBatchesAndTheNewSiteHasTheSameContent')]
    public function testASiteWithContentRefusesAnotherImport(): void
    {
        $new = $this->moved();
        $admin = $new->admin();
        $file = self::$file;

        $this->assertStringNotContainsString('id="file-talea"', $admin->get('/admin.php?module=transfer')->body, 'a site with content no longer offers the import form');
        $redirect = $admin->post('/admin.php?module=transfer&action=talea_select', ['_csrf' => $new->csrf(), 'file' => $file])->redirect;
        $this->assertStringContainsString('talea', $redirect, 'a site with content refuses another import: it sends away');
        $this->assertStringNotContainsString('name="confirmation"', $admin->get('/admin.php?module=transfer&action=talea&file=' . $file)->body, 'a site with content offers no confirmation');

        $log = $new->path('storage/log/errors.log');
        $this->assertTrue(!is_file($log) || filesize($log) === 0, 'no errors on the new site: ' . (is_file($log) ? (string) file_get_contents($log) : ''));
    }
}
