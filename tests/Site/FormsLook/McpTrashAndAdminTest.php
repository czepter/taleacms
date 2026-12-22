<?php

declare(strict_types=1);

namespace Talea\Tests\Site\FormsLook;

use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * MCP: trash, deleting and the rest of the admin (was: section 17 of tools/test.sh).
 *
 * Note for the later sections (55/83/84/92 need a news category, 78 a PNG): the old section 17 created them as a side effect
 * (the first default-language category used by "Do kose", and the uploaded PNG). Those classes must create their own.
 */
#[Group('site')]
final class McpTrashAndAdminTest extends SiteTestCase
{
    use SiteHelpers;

    public function testToolsCarryAnnotationsAndSiteInfoListsExtensionsAndLanguages(): void
    {
        $answer = $this->site()->mcpRaw('{"jsonrpc":"2.0","id":1,"method":"tools/list"}');
        $tools = array_column($answer['result']['tools'], 'annotations', 'name');
        $this->assertTrue($tools['list_pages']['readOnlyHint'] === true, 'list_pages is read-only');
        $this->assertTrue($tools['trash_page']['destructiveHint'] === true, 'trash_page is destructive');
        $this->assertTrue($tools['create_page']['readOnlyHint'] === false, 'create_page is not read-only');
        $this->assertTrue($tools['delete_collection']['destructiveHint'] === true, 'delete_collection is destructive');

        $info = $this->call('site_info');
        $this->assertStringContainsString('news', $this->pick($info, 'extensions'), 'MCP: site_info lists extensions');
        $this->assertSame('en', $this->pick($info, 'languages', 'default'), 'MCP: site_info lists languages');
    }

    public function testAMalformedRequestIsAJsonRpcErrorNotAnErrorPage(): void
    {
        $site = $this->site();
        $answers = [
            $site->mcpRaw('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":["list_pages"],"arguments":{}}}'),
            $site->mcpRaw('{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"list_pages","arguments":"x"}}'),
            $site->mcpRaw('{"jsonrpc":"2.0","id":3,"method":"resources/read","params":{"uri":{"a":1}}}'),
            $site->mcpRaw('{"jsonrpc":"2.0","id":4,"method":"tools/call","params":"list_pages"}'),
        ];
        $this->assertSame([[1, -32602], [2, -32602], [3, -32602], [4, -32602]], array_map(fn (array $a): array => [$a['id'] ?? null, $a['error']['code'] ?? null], $answers),
            'MCP: a name, address, arguments or params of the wrong type is invalid params');
        $batch = $site->mcpRaw('[1, {"jsonrpc":"2.0","id":5,"method":"ping"}]');
        $this->assertSame([-32600, 5], [$batch[0]['error']['code'] ?? null, $batch[1]['id'] ?? null], 'MCP: a batch entry that is not an object is an invalid request; the others are answered');
    }

    public function testBuilderSchemaAndBuildsUseTheEnglishVocabulary(): void
    {
        $schema = $this->call('builder_schema');
        $this->assertStringContainsString('content: text', $this->pick($schema, 'elements', 'heading'), 'MCP: heading element in the English vocabulary');
        $this->assertStringContainsString('gap', $this->pick($schema, 'style', 'gap'), 'MCP: style property gap');
        $this->assertSame('mobile', $this->pick($schema, 'states', 2), 'MCP: states in English');

        $form = $this->call('builder_schema', ['elements' => ['form']]);
        $this->assertSame('form', $this->pick($form, 'elements', 0, 'type'), 'MCP: full definition of an element by its English type');
        $this->assertSame('radio', $this->pick($form, 'elements', 0, 'fields', 'fields', 'item_fields', 'type', 'options', 5), 'MCP: field option list of the form element');

        $page = (int) $this->sql('SELECT page_id FROM tl_pages WHERE deleted_at IS NULL ORDER BY page_id LIMIT 1');
        $this->call('save_build', ['id' => $this->site()->publicId('pages', $page), 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [[
            'type' => 'button', 'content' => ['text' => 'Go', 'variant' => 'outline', 'icon' => 'arrow'], 'style' => ['mobile' => ['gap' => 's', 'background' => 'primary-soft']],
        ]]]]]]);
        $this->assertSame('button|outline|primary-soft', $this->sqlRow("SELECT JSON_UNQUOTE(JSON_EXTRACT(build_draft, '$.children[0].children[0].type')) AS a, JSON_UNQUOTE(JSON_EXTRACT(build_draft, '$.children[0].children[0].content.variant')) AS b, JSON_UNQUOTE(JSON_EXTRACT(build_draft, '$.children[0].children[0].style.mobile.background')) AS c FROM tl_pages WHERE page_id = $page"), 'MCP: an English build is stored as it is');

        $build = $this->call('get_build', ['id' => $this->site()->publicId('pages', $page)]);
        $this->assertSame('button|outline|primary-soft', $this->pick($build, 'build', 'children', 0, 'children', 0, 'type') . '|' . $this->pick($build, 'build', 'children', 0, 'children', 0, 'content', 'variant') . '|' . $this->pick($build, 'build', 'children', 0, 'children', 0, 'style', 'mobile', 'background'), 'MCP: get_build answers in English');
        $button = $this->pick($build, 'build', 'children', 0, 'children', 0, 'id');

        $this->call('edit_build', ['id' => $this->site()->publicId('pages', $page), 'operations' => [['op' => 'update', 'id' => $button, 'content' => ['new_window' => true], 'style' => ['base' => ['radius' => 'full']]]]]);
        $this->assertSame('true|full', $this->sqlRow("SELECT CONCAT(JSON_EXTRACT(build_draft, '$.children[0].children[0].content.new_window'), '|', JSON_UNQUOTE(JSON_EXTRACT(build_draft, '$.children[0].children[0].style.base.radius'))) FROM tl_pages WHERE page_id = $page"), 'MCP: edit_build takes English content and style');
        $this->call('discard_draft', ['id' => $this->site()->publicId('pages', $page)]);
    }

    public function testCollectionItemsAndCollectionsGoThroughTheTrash(): void
    {
        $this->call('create_collection', ['name' => 'Trash test', 'fields' => [['label' => 'Description', 'type' => 'text']]]);
        $item = $this->site()->rowId((string) $this->pick($this->call('save_collection_item', ['collection' => 'trash-test', 'name' => 'Item', 'visible' => true]), 'id'));
        $this->call('delete_collection_item', ['collection' => 'trash-test', 'id' => $this->site()->publicId('collection_items', $item)]);
        $this->assertSame('10', $this->sql("SELECT CONCAT(deleted_at IS NOT NULL, visible) FROM tl_collection_items WHERE item_id = $item"), 'MCP: a collection item goes to the trash, hidden');

        $collection = $this->sql("SELECT public_id FROM tl_collections WHERE slug = 'trash-test'");
        $this->assertPage("/admin.php?module=collections&action=items&id=$collection&status=trash", 200, 'Item', message: 'collection trash in the admin');
        $this->assertSame('Item', $this->pick($this->call('list_trash'), 'collection_items', 0, 'name'), 'MCP: list_trash shows the item');

        $this->assertStringContainsString('is in the trash', $this->raw('save_collection_item', ['collection' => 'trash-test', 'id' => $this->site()->publicId('collection_items', $item), 'visible' => true]), 'MCP: saving an item from the trash is refused');
        $this->assertSame('0', $this->sql("SELECT visible FROM tl_collection_items WHERE item_id = $item"), 'MCP: an item in the trash cannot be published by saving it (1.9)');
        $this->assertStringNotContainsString('Item', $this->raw('list_collection_items', ['collection' => 'trash-test']), 'list_collection_items leaves the trash out');

        $this->call('restore_from_trash', ['type' => 'collection_item', 'id' => $this->site()->publicId('collection_items', $item)]);
        $this->assertSame('10', $this->sql("SELECT CONCAT(deleted_at IS NULL, visible) FROM tl_collection_items WHERE item_id = $item"), 'MCP: restored from the trash as hidden');

        $this->call('delete_collection', ['collection' => 'trash-test']);
        $this->assertSame('0|0', $this->sql("SELECT COUNT(*) FROM tl_collections WHERE slug = 'trash-test'") . '|' . $this->sql("SELECT COUNT(*) FROM tl_collection_items WHERE item_id = $item"), 'MCP: delete_collection removes it with its items');
    }

    public function testNewsAndCategoriesTrashAndDelete(): void
    {
        $category = $this->sql("SELECT name FROM tl_categories WHERE language = '' ORDER BY category_id LIMIT 1");
        $this->call('create_news', ['title' => 'Do kose', 'category' => $category]);
        $news = (int) $this->sql("SELECT news_id FROM tl_news WHERE title = 'Do kose'");
        $this->assertGreaterThan(0, $news, 'the news item was created');

        $this->call('trash_news', ['id' => $this->site()->publicId('news', $news)]);
        $this->assertSame('1', $this->sql("SELECT deleted_at IS NOT NULL FROM tl_news WHERE news_id = $news"), 'MCP: trash_news');
        $this->call('restore_from_trash', ['type' => 'news', 'id' => $this->site()->publicId('news', $news)]);
        $this->assertSame('10', $this->sql("SELECT CONCAT(deleted_at IS NULL, visible) FROM tl_news WHERE news_id = $news"), 'MCP: a news item back from the trash as a draft');

        $this->call('create_category', ['name' => 'Docasna']);
        $cat = (int) $this->sql("SELECT category_id FROM tl_categories WHERE name = 'Docasna'");
        $this->call('update_category', ['id' => $this->site()->publicId('categories', $cat), 'name' => 'Docasna 2', 'slug' => 'docasna-2']);
        $this->assertSame('Docasna 2|docasna-2|1', $this->sql("SELECT CONCAT(name, '|', slug) FROM tl_categories WHERE category_id = $cat") . '|' . $this->sql("SELECT COUNT(*) FROM tl_redirects WHERE from_path LIKE '%category/docasna'"), 'MCP: update_category renames and redirects the old address');

        $this->assertStringContainsString('still has news items', $this->raw('delete_category', ['id' => $this->site()->publicId('categories', (int) $this->sql("SELECT category_id FROM tl_news WHERE news_id = $news"))]), 'MCP: a category with news items is not deleted');
        $this->call('delete_category', ['id' => $this->site()->publicId('categories', $cat)]);
        $this->assertSame('0', $this->sql("SELECT COUNT(*) FROM tl_categories WHERE category_id = $cat"), 'MCP: delete_category');
    }

    public function testComponentsAreBuiltPublishedListedAndDeleted(): void
    {
        $comp = $this->site()->rowId((string) $this->pick($this->call('save_component', ['name' => 'Card', 'properties' => [['key' => 'title', 'label' => 'Title', 'type' => 'text', 'default' => 'Hello']]]), 'id'));
        $this->call('save_build', ['component' => $this->site()->publicId('components', $comp), 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [['type' => 'heading', 'content' => ['text' => '{{title}}']]]]]]]);
        $this->call('publish_build', ['component' => $this->site()->publicId('components', $comp)]);
        $this->assertSame('1', $this->sql("SELECT build LIKE '%{{title}}%' AND build_draft IS NULL FROM tl_components WHERE component_id = $comp"), 'MCP: a component built and published through the component target');
        $list = $this->call('list_components');
        $this->assertSame('Card|1', $this->pick($list, 0, 'name') . '|' . $this->pick($list, 0, 'published'), 'MCP: list_components');
        $this->call('delete_component', ['id' => $this->site()->publicId('components', $comp)]);
        $this->assertSame('0', $this->sql("SELECT COUNT(*) FROM tl_components WHERE component_id = $comp"), 'MCP: delete_component');
    }

    public function testSavedSectionsAndPopups(): void
    {
        $page = (int) $this->sql('SELECT page_id FROM tl_pages WHERE build IS NOT NULL AND deleted_at IS NULL ORDER BY page_id LIMIT 1');
        $first = json_decode($this->sql("SELECT COALESCE(build_draft, build) FROM tl_pages WHERE page_id = $page"), true)['children'][0]['id'];
        $section = $this->site()->rowId((string) $this->pick($this->call('save_section', ['id' => $this->site()->publicId('pages', $page), 'element' => $first, 'name' => 'My section from MCP']), 'id'));
        $this->assertStringContainsString('My section from MCP', $this->raw('builder_schema'), 'MCP: saved sections in builder_schema');

        $before = (int) $this->sql("SELECT JSON_LENGTH(COALESCE(build_draft, build), '$.children') FROM tl_pages WHERE page_id = $page");
        $this->call('insert_section', ['id' => $this->site()->publicId('pages', $page), 'saved_section' => $this->site()->publicId('sections', $section)]);
        $children = json_decode($this->sql("SELECT build_draft FROM tl_pages WHERE page_id = $page"), true)['children']; // read in PHP: a JSON path built with CONCAT is MySQL-only
        $this->assertSame((string) ($before + 1) . '|1', (string) count($children) . '|' . (int) (end($children)['id'] !== $first), 'MCP: insert_section with a saved section adds it with new ids');
        $this->call('discard_draft', ['id' => $this->site()->publicId('pages', $page)]);
        $this->call('delete_section', ['id' => $this->site()->publicId('sections', $section)]);
        $this->assertSame('0', $this->sql("SELECT COUNT(*) FROM tl_sections WHERE section_id = $section"), 'MCP: delete_section');

        $this->call('save_popup', ['template' => 'announcement_bar', 'name' => 'Na smazani']);
        $popup = (int) $this->sql("SELECT popup_id FROM tl_popups WHERE name = 'Na smazani'");
        $this->call('delete_popup', ['id' => $this->site()->publicId('popups', $popup)]);
        $this->assertSame('0', $this->sql("SELECT COUNT(*) FROM tl_popups WHERE popup_id = $popup"), 'MCP: delete_popup');
    }

    public function testMediaUpdateDeleteAndProtectionOfFilesInUse(): void
    {
        $png = $this->png();
        $this->call('upload_file', ['filename' => 'mcp-smazat.png', 'data' => $png]);
        $media = (int) $this->sql('SELECT media_id FROM tl_media ORDER BY media_id DESC LIMIT 1');
        $this->call('update_media', ['id' => $this->site()->publicId('media', $media), 'alt' => 'Black square', 'caption' => 'Caption']);
        $this->assertSame('Black square|Caption', $this->sql("SELECT CONCAT(name, '|', description) FROM tl_media WHERE media_id = $media"), 'MCP: update_media');
        $file = $this->sql("SELECT image_path FROM tl_media WHERE media_id = $media");
        $this->call('delete_media', ['id' => $this->site()->publicId('media', $media)]);
        $this->assertSame('0|gone', $this->sql("SELECT COUNT(*) FROM tl_media WHERE media_id = $media") . '|' . (file_exists($this->site()->path($file)) ? 'file' : 'gone'), 'MCP: delete_media removes the record and the file');

        // the old run only tested this when some page already used a file; a fresh site has none, so make one
        $this->call('upload_file', ['filename' => 'mcp-used.png', 'data' => $png]);
        $mediaUsed = (int) $this->sql('SELECT media_id FROM tl_media ORDER BY media_id DESC LIMIT 1');
        $this->site()->exec("UPDATE tl_pages SET text = CONCAT(COALESCE(text, ''), ' <img src=\"/', ?, '\">') WHERE slug = 'about-us'", [$this->sql("SELECT image_path FROM tl_media WHERE media_id = $mediaUsed")]);
        $used = $this->sql("SELECT media_id FROM tl_media m WHERE EXISTS (SELECT 1 FROM tl_pages s WHERE CONCAT_WS(' ', s.build, s.build_draft, s.text) LIKE CONCAT('%', REPLACE(m.image_path, '/', '%'), '%')) LIMIT 1");
        $this->assertNotSame('', $used, 'a file in use exists');
        $this->assertStringContainsString('still used on the site', $this->raw('delete_media', ['id' => $this->site()->publicId('media', (int) $used)]), 'MCP: a file in use is not deleted');
    }

    public function testMediaFoldersCanBeCreatedFilledMovedAndDeleted(): void
    {
        $folder = $this->call('save_media_folder', ['name' => 'Team'])['id'];
        $other = $this->call('save_media_folder', ['name' => 'Alpha'])['id'];
        $this->call('save_media_folder', ['id' => $other, 'name' => 'Archive']);

        $file = $this->call('upload_file', ['filename' => 'mcp-folder.png', 'data' => $this->png(), 'folder' => $folder]);
        $this->assertSame($folder, $file['folder'], 'MCP: upload_file puts the file into the folder');
        $this->assertSame([$file['id']], array_column($this->call('list_media', ['folder' => $folder]), 'id'), 'MCP: list_media filters by folder');

        $folders = array_column($this->call('list_media_folders'), null, 'name');
        $this->assertSame(['Archive', 'Team'], array_keys($folders), 'MCP: folders by name, renamed');
        $this->assertSame(1, $folders['Team']['files']);

        $this->call('move_media', ['ids' => [$file['id']], 'folder' => $other]);
        $this->assertSame([$file['id']], array_column($this->call('list_media', ['folder' => $other]), 'id'), 'MCP: move_media into another folder');
        $this->call('move_media', ['ids' => [$file['id']]]);
        $this->assertContains($file['id'], array_column($this->call('list_media', ['unsorted' => true]), 'id'), 'MCP: move_media out of every folder');

        $this->call('move_media', ['ids' => [$file['id']], 'folder' => $other]);
        $this->call('delete_media_folder', ['id' => $other]);
        $this->assertSame(['Team'], array_column($this->call('list_media_folders'), 'name'), 'MCP: delete_media_folder');
        $this->assertSame('1', $this->sql('SELECT COUNT(*) FROM tl_media WHERE media_id = ? AND folder_id IS NULL', [$this->site()->internalId('media', $file['id'])]), 'the files of a deleted folder stay, in no folder');
        $this->assertStringContainsString('not valid', $this->raw('move_media', ['ids' => ['12']]), 'a row number is refused');

        $batch = $this->call('upload_files', ['folder_name' => 'Team', 'files' => [
            ['filename' => 'batch-1.png', 'data' => $this->png()], ['filename' => 'batch-2.png', 'data' => $this->png()], ['filename' => 'broken', 'data' => $this->png()]]]);
        $this->assertSame($folder, $batch['folder'], 'MCP: upload_files reuses the folder of that name');
        $this->assertSame([$folder, $folder], array_column($batch['files'], 'folder'), 'MCP: upload_files puts every file into it');
        $this->assertSame(['broken'], array_column($batch['failed'], 'filename'), 'MCP: a failed file is reported, the rest uploaded');
        $created = $this->call('upload_files', ['folder_name' => 'Holiday 2026', 'files' => [['filename' => 'beach.png', 'data' => $this->png()]]]);
        $this->assertSame(['Holiday 2026', 'Team'], array_column($this->call('list_media_folders'), 'name'), 'MCP: upload_files creates a missing folder');
        $this->assertSame([$created['files'][0]['id']], array_column($this->call('list_media', ['folder' => $created['folder']]), 'id'));
    }

    public function testReplaceMediaKeepsTheAddress(): void
    {
        $file = $this->call('upload_file', ['filename' => 'replace-me.png', 'data' => $this->png()]);
        $new = $this->call('replace_media', ['id' => $file['id'], 'data' => $this->png(20, 10)]);
        $this->assertSame([$file['id'], $file['path'], '20×10'], [$new['id'], $new['path'], $new['size']], 'MCP: replace_media writes the new image behind the same address');
        $this->assertSame('20', $this->sql('SELECT image_width FROM tl_media WHERE media_id = ?', [$this->site()->internalId('media', $file['id'])]));
        $stored = $this->site()->path($file['path']);
        $before = [sha1_file($stored), $this->sql('SELECT image_width FROM tl_media WHERE media_id = ?', [$this->site()->internalId('media', $file['id'])])];
        $damaged = base64_encode(substr((string) base64_decode($this->png(30, 30)), 0, 40));
        $this->assertStringContainsString('damaged', $this->raw('replace_media', ['id' => $file['id'], 'data' => $damaged]), 'MCP: a damaged file is refused');
        clearstatcache();
        $this->assertSame($before, [sha1_file($stored), $this->sql('SELECT image_width FROM tl_media WHERE media_id = ?', [$this->site()->internalId('media', $file['id'])])], 'MCP: and the old image stays');
        $this->assertStringContainsString('Only a JPG, PNG or WebP image', $this->raw('replace_media', ['id' => $this->call('upload_file', ['filename' => 'logo.svg', 'data' => base64_encode('<svg xmlns="http://www.w3.org/2000/svg"/>')])['id'], 'data' => $this->png()]), 'an SVG is not replaced');
    }

    public function testUploadLinksTakeARealFileOnce(): void
    {
        $answer = $this->call('request_upload', ['folder_name' => 'From disk', 'files' => [['filename' => 'photo.png', 'alt' => 'A black square'], ['filename' => 'virus.exe']]]);
        [$photo, $exe] = array_map(fn (array $u): string => (string) parse_url($u['upload_url'], PHP_URL_PATH), $answer['uploads']);
        $this->assertMatchesRegularExpression('#^/mcp/upload/[a-f0-9]{48}$#', $photo);
        $http = $this->site()->client('curl');
        $bytes = (string) base64_decode($this->png(30, 20));

        $this->assertSame(400, $http->put($photo, '')->status, 'an empty body is refused and keeps the link');
        $saved = $http->put($photo, $bytes);
        $this->assertSame(201, $saved->status, $saved->body);
        $file = json_decode($saved->body, true);
        $this->assertSame(['A black square', '30×20', $answer['folder']], [$file['name'], $file['size'], $file['folder']], 'the file gets its description, real size and folder');
        $this->assertSame('1', $this->sql("SELECT COUNT(*) FROM tl_change_log WHERE module = 'claude' AND action = 'upload_file' AND description = 'photo.png'"), 'logged as an upload');
        $this->assertSame(404, $http->put($photo, $bytes)->status, 'a link takes one file');

        $this->assertSame(422, $http->put($exe, 'MZ')->status, 'a file type Media does not take is refused');
        $this->site()->exec("UPDATE tl_mcp_uploads SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE used_at IS NULL");
        $this->assertSame(404, $http->post($exe, $bytes)->status, 'an expired link takes nothing');
        $this->assertSame(404, $http->put('/mcp/upload/' . str_repeat('a', 48), $bytes)->status, 'an unknown link takes nothing');

        $token = 'talea_' . bin2hex(random_bytes(24));
        $this->site()->exec("INSERT INTO tl_api_tokens (user_id, name, token_hash, created_at) SELECT user_id, 'removable', ?, NOW() FROM tl_users WHERE username = 'admin'", [hash('sha256', $token)]);
        $next = (string) parse_url($this->site()->mcpResult('request_upload', ['files' => [['filename' => 'late.png']]], $token)['uploads'][0]['upload_url'], PHP_URL_PATH);
        $this->site()->exec("UPDATE tl_api_tokens SET access = 'read' WHERE name = 'removable'");
        $this->assertSame(403, $http->put($next, $bytes)->status, 'a connection made read-only since uploads nothing');
        $this->site()->exec("DELETE FROM tl_api_tokens WHERE name = 'removable'");
        $this->assertSame(404, $http->put($next, $bytes)->status, 'the link of a removed connection is gone');
    }

    public function testEnquiryReadsAreLoggedAndEnquiriesCanBeUpdatedAndDeleted(): void
    {
        $reads = (int) $this->sql("SELECT COUNT(*) FROM tl_change_log WHERE module = 'claude' AND action = 'list_enquiries'");
        $this->call('list_enquiries');
        $this->assertSame((string) ($reads + 1), $this->sql("SELECT COUNT(*) FROM tl_change_log WHERE module = 'claude' AND action = 'list_enquiries'"), 'MCP: every enquiry read is in the change log');

        $this->site()->exec("INSERT INTO tl_enquiries (created_at, email, data) VALUES (NOW(), 'mcp@example.cz', '[]')");
        $enquiry = (int) $this->sql('SELECT MAX(enquiry_id) FROM tl_enquiries');
                $this->call('update_enquiry', ['id' => $this->site()->publicId('enquiries', $enquiry), 'status' => 'resolved', 'note' => 'Vyrizeno pres Clauda']);
        $this->assertSame('2|Vyrizeno pres Clauda', $this->sql("SELECT CONCAT(status, '|', note) FROM tl_enquiries WHERE enquiry_id = $enquiry"), 'MCP: update_enquiry');
        $publicId = $this->site()->publicId('enquiries', $enquiry);
        $this->call('delete_enquiry', ['id' => $publicId]);
        $this->assertSame('1', $this->sql("SELECT COUNT(*) FROM tl_enquiries WHERE enquiry_id = $enquiry AND deleted_at IS NOT NULL"), 'MCP: delete_enquiry moves it to the trash');
        $this->assertStringNotContainsString('mcp@example.cz', json_encode($this->call('list_enquiries')), 'MCP: list_enquiries leaves the trash out');
        $this->assertStringContainsString($publicId, json_encode($this->call('list_trash')), 'MCP: list_trash lists the enquiry');
        $this->call('restore_from_trash', ['type' => 'enquiry', 'id' => $publicId]);
        $this->assertSame('1', $this->sql("SELECT COUNT(*) FROM tl_enquiries WHERE enquiry_id = $enquiry AND deleted_at IS NULL"), 'MCP: restore_from_trash brings the enquiry back');
    }

    private function png(int $width = 8, int $height = 8): string
    {
        ob_start();
        imagepng(imagecreatetruecolor($width, $height));

        return base64_encode((string) ob_get_clean());
    }
}
