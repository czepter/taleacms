<?php

declare(strict_types=1);

namespace Talea\Tests\Site\LinksConnectors;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Site;

/** Short links in the site export (content targets as public ids, back to row ids on import) and in the site audit (kind short_link). */
#[Group('site')]
final class ShortLinksExportAuditTest extends \Talea\Tests\Site\Support\SiteTestCase
{
    private static ?Site $moved = null;

    /** @var array<string, string> */
    private static array $ids = [];

    public static function tearDownAfterClass(): void
    {
        self::$moved?->close();
        self::$moved = null;
        parent::tearDownAfterClass();
    }

    private function link(string $path, string $type, int|string|null $target, string $source = ''): string
    {
        $id = \Talea\Core\Uuid::v4();
        $this->site()->exec(
            'INSERT INTO tl_short_links (public_id, path, target_type, target_id, target_url, utm_source, hits, created_at) VALUES (?, ?, ?, ?, ?, ?, 7, ?)',
            [$id, $path, $type, is_int($target) ? $target : null, is_string($target) ? $target : null, $source, date('Y-m-d H:i:s')],
        );

        return $id;
    }

    public function testExportCarriesContentTargetsAsPublicIds(): string
    {
        $site = $this->site();
        $site->setting('extensions', implode(',', array_unique([...\Talea\Core\Extensions::fromValue($site->settingValue('extensions')), 'short_links'])));
        $site->exec('DELETE FROM tl_short_links');
        $this->assertStringContainsString('"id"', $site->mcpText('create_page', ['title' => 'Aboutus', 'slug' => 'aboutus', 'visible' => true]));
        $page = (int) $site->value("SELECT page_id FROM tl_pages WHERE slug = 'aboutus'");
        self::$ids = ['page' => $site->publicId('pages', $page), 'flyer' => $this->link('flyer', 'page', $page, 'flyer'),
            'code' => $this->link('s/k7f2qm', 'url', 'https://example.org/x'), 'gone' => $this->link('gone', 'page', $page + 9000)];
        $this->assertStringContainsString('"id"', $site->mcpText('create_page', ['title' => 'Oldpage', 'slug' => 'oldpage', 'visible' => true]));
        $old = (int) $site->value("SELECT page_id FROM tl_pages WHERE slug = 'oldpage'");
        self::$ids['old'] = $this->link('old', 'page', $old);
        $site->exec("UPDATE tl_short_links SET expires_at = '2099-03-31 18:00:00' WHERE path = 'flyer'");
        $site->exec('UPDATE tl_pages SET deleted_at = NOW() WHERE page_id = ?', [$old]);

        $site->admin()->post('/admin.php?module=transfer&action=export', ['_csrf' => $site->csrf()]);
        preg_match_all('/export-[0-9a-z-]+\.zip/', $site->admin()->get('/admin.php?module=transfer')->body, $m);
        $file = max($m[0]);
        $zipFile = $site->workDir('links') . '/' . $file;
        file_put_contents($zipFile, $site->admin()->postAdmin('/admin.php?module=transfer&action=download', ['file' => $file])->body);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipFile) === true);
        $content = json_decode((string) $zip->getFromName('content.json'), true);
        $zip->close();

        $rows = array_column($content['short_links'] ?? [], null, 'path');
        $this->assertSame(self::$ids['page'], $rows['flyer']['target_id'] ?? null, 'a content target is the public id of the page');
        $this->assertSame('flyer', $rows['flyer']['utm_source'] ?? null);
        $this->assertSame(self::$ids['flyer'], $rows['flyer']['public_id'] ?? null);
        $this->assertSame('https://example.org/x', $rows['s/k7f2qm']['target_url'] ?? null);
        $this->assertArrayNotHasKey('short_link_id', $rows['flyer']);
        $this->assertSame(['2099-03-31 18:00:00', null], [substr((string) $rows['flyer']['expires_at'], 0, 19), $rows['gone']['expires_at']]);
        $this->assertArrayNotHasKey('hits', $rows['flyer'], 'the counter is only this site statistics');

        return $zipFile;
    }

    #[Depends('testExportCarriesContentTargetsAsPublicIds')]
    public function testImportKeepsPublicIdAndPathAndFollowsTheNewPage(string $zipFile): void
    {
        self::$moved = Site::boot(['web' => 'export', 'siteName' => 'Links new', 'extensions' => ['news']]);
        $new = self::$moved;
        $new->setting('tasks_token', 'own-' . bin2hex(random_bytes(8)));
        $admin = $new->admin();
        $upload = $admin->upload('/admin.php?module=transfer&action=upload', ['_csrf' => $new->csrf()], ['file' => $zipFile]);
        $file = substr($upload->redirect, (int) strrpos($upload->redirect, 'file=') + 5);
        $admin->post('/admin.php?module=transfer&action=talea_run', ['_csrf' => $new->csrf(), 'file' => $file, 'confirmation' => 1]);
        $result = null;
        for ($i = 0; $i < 80; $i++) {
            $result = $admin->post('/admin.php?module=transfer&action=talea', ['_csrf' => $new->csrf(), 'file' => $file]);
            if ($result->contains('The site has been imported') || $result->contains('The import has stopped')) {
                break;
            }
        }
        $this->assertStringContainsString('The site has been imported', (string) $result?->body);

        $paths = array_column($new->rows('SELECT path, public_id FROM tl_short_links ORDER BY path'), 'public_id', 'path');
        $this->assertSame(['flyer' => self::$ids['flyer'], 'gone' => self::$ids['gone'], 'old' => self::$ids['old'], 's/k7f2qm' => self::$ids['code']], $paths, 'public ids and paths are kept; a link to trashed or purged content is kept too');
        $this->assertSame(
            (string) $new->internalId('pages', self::$ids['page']),
            (string) $new->value("SELECT target_id FROM tl_short_links WHERE path = 'flyer'"),
            'the content target points at the new page row',
        );
        $this->assertSame('2099-03-31 18:00:00', substr((string) $new->value("SELECT expires_at FROM tl_short_links WHERE path = 'flyer'"), 0, 19), 'the expiry travels');
        $this->assertNull($new->value("SELECT expires_at FROM tl_short_links WHERE path = 'gone'"));
        $r = $new->client()->get('/flyer');
        $this->assertSame([302, $new->base . '/aboutus?utm_source=flyer'], [$r->status, $r->redirect], 'the imported short link works');
        foreach (['gone', 'old'] as $path) {
            $r = $new->client()->get('/' . $path);
            $this->assertSame([302, $new->base . '/'], [$r->status, $r->redirect], 'a link whose content cannot be reached leads to the home page');
        }
    }

    #[Depends('testExportCarriesContentTargetsAsPublicIds')]
    public function testAuditFlagsALinkWhoseTargetIsGone(): void
    {
        $site = $this->site();
        $site->exec("DELETE FROM tl_short_links WHERE path IN ('gone', 'old')");
        $this->assertArrayNotHasKey('short_link', (array) json_decode($site->mcpText('site_audit'), true)['by_kind']);
        $site->exec("UPDATE tl_pages SET deleted_at = NOW() WHERE slug = 'aboutus'");
        $text = $site->mcpText('site_audit');
        $found = array_values(array_filter(json_decode($text, true)['findings'], fn (array $f): bool => $f['kind'] === 'short_link'));
        $this->assertCount(1, $found);
        $this->assertSame(['short_link' => self::$ids['flyer']], $found[0]['target']);
        $this->assertMatchesRegularExpression('#short_links.*' . self::$ids['flyer'] . '#', $found[0]['edit'], 'the finding links to the edit form');
        $site->exec("UPDATE tl_pages SET deleted_at = NULL WHERE slug = 'aboutus'");

        $site->exec("UPDATE tl_short_links SET expires_at = '2020-01-01 00:00:00' WHERE path = 'flyer'");
        $expired = array_values(array_filter(json_decode($site->mcpText('site_audit'), true)['findings'], fn (array $f): bool => $f['kind'] === 'short_link'));
        $this->assertCount(1, $expired, 'one finding per link');
        $this->assertStringContainsString('The short link has expired', $expired[0]['message']);
        $this->assertSame(['short_link' => self::$ids['flyer']], $expired[0]['target']);
        $this->assertPage('/admin.php?module=audit', 200, 'The short link has expired');
        $site->exec("UPDATE tl_short_links SET expires_at = NULL WHERE path = 'flyer'");
    }
}
