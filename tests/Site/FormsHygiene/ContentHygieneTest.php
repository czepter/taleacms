<?php

declare(strict_types=1);

namespace Talea\Tests\Site\FormsHygiene;

use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Group;

/** Content hygiene: media clean-up, alt texts over MCP, content check, translation overview, bulk actions (was: section 78,). */
#[Group('site')]
final class ContentHygieneTest extends SiteTestCase
{
    use McpHelpers;

    private static int $alt = 0;
    private static int $page = 0;
    private static int $bulkA = 0;
    private static int $bulkB = 0;

    private function upload(string $filename): int
    {
        $this->mcpText('upload_file', ['filename' => $filename, 'data' => $this->pngBase64()]);

        return (int) $this->site()->value('SELECT media_id FROM tl_media WHERE image_path LIKE ? ORDER BY media_id DESC LIMIT 1', ['%' . pathinfo($filename, PATHINFO_FILENAME) . '%']);
    }

    /** @return list<array<string, mixed>> */
    private function withoutAlt(): array
    {
        return $this->site()->mcpResult('list_media_without_alt', ['limit' => 200])['images'] ?? [];
    }

    /** "type|German status" of the page in translation_status (the old f16_status). */
    private function translationStatus(array $arguments): string
    {
        $out = '';
        foreach ($this->site()->mcpResult('translation_status', $arguments)['items'] ?? [] as $item) {
            if ($item['id'] === $this->site()->publicId('pages', self::$page)) {
                $out .= $item['type'] . '|' . $item['translations']['de']['status'];
            }
        }

        return $out;
    }

    public function testAnUnusedUploadIsListedAndDeletedFromTheCleanUp(): void
    {
        $id = $this->upload('unused-f16.png');
        $this->assertGreaterThan(0, $id, 'the upload exists');
        $this->assertPage('/admin.php?module=media&action=cleanup', 200, 'name="selected[]" value="' . $this->site()->publicId('media', $id) . '" form="cleanup"', message: 'clean-up: the unused upload is listed with a checkbox of the delete form');

        $this->adminPost('/admin.php?module=media&action=bulk', ['bulk' => 'delete', 'back' => 'cleanup', 'selected' => [$this->site()->publicId('media', $id)]], formPage: '/admin.php?module=media&action=cleanup');

        $this->assertSame('0', (string) $this->site()->value('SELECT COUNT(*) FROM tl_media WHERE media_id = ?', [$id]), 'clean-up: the unused file is deleted');
        $this->assertSame('1', (string) $this->site()->value("SELECT COUNT(*) FROM tl_change_log WHERE module = 'media' AND action = 'deleted'"), 'clean-up: the change is logged');
    }

    public function testTheCleanUpKeepsUsedFilesAndTellsAboutOlderVersions(): void
    {
        $byNews = $this->upload('news-text-f16.png');
        $inGallery = $this->upload('gallery-f16.png');
        $older = $this->upload('older-version-f16.png');
        $path = fn (int $id): string => (string) $this->site()->value('SELECT image_path FROM tl_media WHERE media_id = ?', [$id]);
        $public = fn (int $id): string => $this->site()->publicId('media', $id);
        $folder = (string) $this->site()->mcpResult('save_media_folder', ['name' => 'Shown in a gallery'])['id'];
        $this->mcpText('move_media', ['ids' => [$public($inGallery)], 'folder' => $folder]);
        $page = $this->createPage(['title' => 'Uses files F16']);
        $this->site()->exec('UPDATE tl_pages SET build = ? WHERE page_id = ?', ['{"v":1,"children":[{"type":"gallery","content":{"folder": "' . $folder . '"}}]}', $page]);
        $this->site()->exec('INSERT INTO tl_saved_replies (public_id, name, body, language, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())', [\Talea\Core\Uuid::v4(), 'Prices', 'See /' . $path($byNews), '']);
        $this->site()->exec('INSERT INTO tl_build_revisions (page_id, created_at, build) VALUES (?, NOW(), ?)', [$page, '{"src":"' . $path($older) . '"}']);

        $checkbox = static fn (int $id): string => 'name="selected[]" value="' . $public($id) . '" form="cleanup"';
        $screen = $this->assertPage('/admin.php?module=media&action=cleanup', 200, $checkbox($older), message: 'clean-up: a file only an older version names is offered');
        $this->assertFalse($screen->contains($checkbox($byNews)), 'clean-up: a file a saved reply links is not offered');
        $this->assertFalse($screen->contains($checkbox($inGallery)), 'clean-up: a photo of a gallery folder is not offered');
        $this->assertTrue($screen->contains('data-older-version'), 'clean-up: it says an older version still uses the file');

        $unused = $this->assertPage('/admin.php?module=media&unused=1', 200, pathinfo($path($older), PATHINFO_FILENAME), message: 'Media: the unused view lists the file only an older version names');
        $this->assertFalse($unused->contains(pathinfo($path($byNews), PATHINFO_FILENAME)), 'Media: the unused view leaves out a file a saved reply links');
        $this->assertFalse($unused->contains(pathinfo($path($inGallery), PATHINFO_FILENAME)), 'Media: the unused view leaves out a photo of a gallery folder');

        $this->adminPost('/admin.php?module=media&action=bulk', ['bulk' => 'delete', 'back' => 'cleanup', 'selected' => [$public($byNews), $public($inGallery)]], formPage: '/admin.php?module=media&action=cleanup');
        $this->assertSame('2', (string) $this->site()->value('SELECT COUNT(*) FROM tl_media WHERE media_id IN (?, ?)', [$byNews, $inGallery]), 'clean-up: a forged selection deletes no used file');

        $deleted = (string) ($this->site()->mcpConfirmed('delete_media', ['id' => $public($older)])['result']['content'][0]['text'] ?? '');
        $this->assertStringContainsString('"older_versions":true', str_replace([' ', "\n"], '', $deleted), 'MCP: delete_media says an older version used the file');
    }

    public function testBulkMoveKeepsFilesAndAnUnknownActionDeletesNothing(): void
    {
        $id = $this->upload('bulk-move-f16.png');
        $media = $this->site()->publicId('media', $id);
        $folder = (string) $this->site()->mcpResult('save_media_folder', ['name' => 'Bulk move'])['id'];
        $this->assertPage('/admin.php?module=media', 200, 'name="bulk" value="move"', message: 'media list: the Move button sends "move"');
        $this->assertPage('/admin.php?module=media', 200, 'name="bulk" value="delete"', message: 'media list: the Delete button sends "delete"');

        $this->adminPost('/admin.php?module=media&action=bulk', ['bulk' => 'smaz', 'selected' => [$media]], formPage: '/admin.php?module=media');
        $this->adminPost('/admin.php?module=media&action=bulk', ['selected' => [$media]], formPage: '/admin.php?module=media');
        $this->assertSame('1', (string) $this->site()->value('SELECT COUNT(*) FROM tl_media WHERE media_id = ?', [$id]), 'bulk: an unknown or missing action deletes nothing');

        $this->adminPost('/admin.php?module=media&action=bulk', ['bulk' => 'move', 'to_folder' => $folder, 'selected' => [$media]], formPage: '/admin.php?module=media');
        $this->assertSame('1|' . $this->site()->internalId('media_folders', $folder), $this->site()->value('SELECT COUNT(*) FROM tl_media WHERE media_id = ?', [$id]) . '|' . $this->site()->value('SELECT folder_id FROM tl_media WHERE media_id = ?', [$id]), 'bulk: Move keeps the file and sets its folder');
    }

    public function testAltTextsOverMcpAndInBulk(): void
    {
        $this->site()->setting('additional_languages', 'de'); // the German version (section 5 switched it on)
        self::$alt = $this->upload('no-description-f16.png');
        $this->site()->exec("UPDATE tl_media SET name = '' WHERE media_id = ?", [self::$alt]);

        $alt = $this->site()->publicId('media', self::$alt);
        $listed = array_filter($this->withoutAlt(), static fn (array $image): bool => ($image['id'] ?? '') === $alt && str_starts_with((string) ($image['path'] ?? ''), 'media/'));
        $this->assertNotEmpty($listed, 'MCP: list_media_without_alt lists the image without a description');

        $this->mcpText('update_media', ['id' => $this->site()->publicId('media', self::$alt), 'alt' => 'Blue square']);
        $this->assertSame('Blue square', (string) $this->site()->value('SELECT name FROM tl_media WHERE media_id = ?', [self::$alt]), 'MCP: update_media writes the description (alt)');
        $this->assertSame([], array_filter($this->withoutAlt(), static fn (array $image): bool => ($image['id'] ?? '') === $alt), 'MCP: a described image leaves the list');

        $this->site()->exec("UPDATE tl_media SET name = '' WHERE media_id = ?", [self::$alt]);
        $this->assertPage('/admin.php?module=media&action=cleanup', 200, 'name="alt[' . $this->site()->publicId('media', self::$alt) . ']"', message: 'clean-up: the image without a description has an input');
        $this->adminPost('/admin.php?module=media&action=save_alts', ['alt' => [$this->site()->publicId('media', self::$alt) => 'Square from the form']], formPage: '/admin.php?module=media&action=cleanup');
        $this->assertSame('Square from the form', (string) $this->site()->value('SELECT name FROM tl_media WHERE media_id = ?', [self::$alt]), 'clean-up: descriptions saved in bulk');
    }

    public function testTheContentCheckOfAPage(): void
    {
        self::$page = $this->createPage(['title' => 'Content check F16', 'content' => '<h2>What we offer</h2><p>Text about kitchens.</p><h4>Jump</h4><img src="/media/x.jpg">']);

        $checks = $this->site()->mcpResult('get_page', ['id' => $this->site()->publicId('pages', self::$page)])['content_check'] ?? [];
        $ok = array_column($checks, 'ok', 'check');

        $this->assertSame('10000', (int) $ok['single_h1'] . (int) $ok['heading_order'] . (int) $ok['images_alt'] . (int) $ok['title_length'] . (int) $ok['description_length'],
            'MCP: get_page content_check – one H1 (the title), a skipped level, an image without alt, a short title, no description');
        $this->assertPage('/admin.php?module=pages&action=website&tab=seo&id=' . $this->site()->publicId('pages', self::$page), 200, 'data-check="heading_order"', message: 'the SEO tab of Website mode shows the content check of the saved version');
    }

    public function testTheTranslationOverview(): void
    {
        $matrix = $this->assertPage('/admin.php?module=pages&action=translations', 200, 'translation_of=' . $this->site()->publicId('pages', self::$page), message: 'translations: the overview offers to create the missing German version');
        $this->assertTrue($matrix->contains('data-status="missing"'), 'translations: the cell says missing');
        $this->assertSame('page|missing', $this->translationStatus(['type' => 'page']), 'MCP: translation_status reports the missing German version');

        $this->mcpText('create_page', ['title' => 'Content check F16 DE', 'language' => 'de', 'translation_of' => $this->site()->publicId('pages', self::$page)]);
        $this->assertSame('', $this->translationStatus(['type' => 'page']), 'MCP: a translated page is not reported');

        sleep(1);
        $this->mcpText('update_page', ['id' => $this->site()->publicId('pages', self::$page), 'description' => 'The original changed after the translation.']);
        $this->assertSame('page|outdated', $this->translationStatus(['status' => 'outdated']), 'MCP: the original changed after the translation – outdated');
        $this->assertPage('/admin.php?module=pages&action=translations', 200, 'data-status="outdated"', message: 'translations: the matrix marks the older translation');
    }

    public function testBulkActionsInThePagesList(): void
    {
        $this->mcpText('create_page', ['title' => 'Bulk A', 'visible' => true]);
        $this->mcpText('create_page', ['title' => 'Bulk B', 'visible' => true]);
        self::$bulkA = $this->pageIdBySlug('bulk-a');
        self::$bulkB = $this->pageIdBySlug('bulk-b');
        $list = '/admin.php?module=pages';

        $this->assertPage($list, 200, 'name="selected[]" value="' . $this->site()->publicId('pages', self::$bulkA) . '" form="bulk"', message: 'pages list: row checkboxes belong to the bulk form'); // check-english: allow

        $this->adminPost($list . '&action=bulk', ['bulk' => 'hide', 'selected' => [$this->site()->publicId('pages', self::$bulkA), $this->site()->publicId('pages', self::$bulkB)]], formPage: $list);
        $this->assertSame('0,0|2', $this->site()->value('SELECT GROUP_CONCAT(visible ORDER BY page_id) FROM tl_pages WHERE page_id IN (?, ?)', [self::$bulkA, self::$bulkB]) . '|' . $this->site()->value("SELECT COUNT(*) FROM tl_change_log WHERE module = 'pages' AND action = 'bulk hidden'"),
            'bulk: two pages hidden at once, a change log entry each');

        $this->adminPost($list . '&action=bulk', ['bulk' => 'language', 'language' => 'de', 'selected' => [$this->site()->publicId('pages', self::$bulkA)]], formPage: $list);
        $this->adminPost($list . '&action=bulk', ['bulk' => 'trash', 'selected' => [$this->site()->publicId('pages', self::$bulkB)]], formPage: $list);
        $this->assertSame('de|1', $this->site()->value('SELECT language FROM tl_pages WHERE page_id = ?', [self::$bulkA]) . '|' . $this->site()->value('SELECT deleted_at IS NOT NULL FROM tl_pages WHERE page_id = ?', [self::$bulkB]),
            'bulk: a page moved to the German version, another to the trash');

        $this->assertSame(400, $this->site()->admin()->post($list . '&action=bulk', ['bulk' => 'trash', 'selected' => [$this->site()->publicId('pages', self::$bulkA)]])->status, 'bulk: a POST without CSRF is refused');

        $this->site()->exec('UPDATE tl_pages SET deleted_at = NOW() WHERE page_id IN (?, ?) OR translation_of = ?', [self::$bulkA, self::$page, self::$page]);
    }
}
