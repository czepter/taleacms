<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Admin\Modules\Media;
use Talea\Core\AgentJournal;
use Talea\Core\App;
use Talea\Core\Db;
use Talea\Core\MediaHygiene;
use Talea\Core\MediaStaging;
use Talea\Core\MediaUsage;
use Talea\Core\Request;
use Talea\Core\Uuid;
use Talea\Tests\Support\DatabaseTestCase;
use Talea\Tests\Support\SharedMediaFolder;

/** Media has no trash: a file any stored content names is in use (Core\MediaUsage), so the clean-up never proposes it. */
#[CoversClass(MediaUsage::class)]
#[CoversClass(MediaHygiene::class)]
#[CoversClass(MediaStaging::class)]
final class MediaUsageTest extends DatabaseTestCase
{
    use SharedMediaFolder;

    /** @return array{id: int, path: string} */
    private function file(string $name, string $extension = 'jpg', ?int $folder = null): array
    {
        $path = 'media/2026/10/' . $name . '.' . $extension;

        return ['id' => $this->db()->insert('media', ['image_path' => $path, 'folder_id' => $folder, 'created_at' => date('Y-m-d H:i:s')]), 'path' => $path];
    }

    private function news(string $title, array $values = []): int
    {
        $category = (int) ($this->db()->value('SELECT category_id FROM {categories} WHERE slug = ?', ['usage'])
            ?? $this->db()->insert('categories', ['name' => 'Usage', 'slug' => 'usage', 'description' => '']));

        return $this->db()->insert('news', $values + ['title' => $title, 'slug' => strtolower(str_replace(' ', '-', $title)), 'intro' => '', 'text' => '', 'category_id' => $category, 'published_at' => date('Y-m-d H:i:s')]);
    }

    private function collection(): int
    {
        return $this->db()->insert('collections', ['name' => 'Things', 'slug' => 'things', 'fields' => '[]', 'updated_at' => date('Y-m-d H:i:s')]);
    }

    private function item(int $collection, string $name, array $values = []): int
    {
        return $this->db()->insert('collection_items', $values + ['collection_id' => $collection, 'name' => $name, 'slug' => strtolower($name), 'data' => '{}', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
    }

    private static function build(string $path): string
    {
        return '{"v":1,"children":[{"type":"image","content":{"src":"' . str_replace('/', '\\/', $path) . '"}}]}';
    }

    public function testEveryPlaceThatNamesAFileKeepsIt(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $user = $db->insert('users', ['username' => 'writer', 'password' => 'x', 'photo' => ($photo = $this->file('photo'))['path'], 'bio' => ($bio = $this->file('bio'))['path']]);
        $collection = $this->collection();
        $expected = ['photo' => [$photo, 'username writer'], 'bio' => [$bio, 'username writer']];
        /** @var array<string, array{0: string, 1: \Closure(string): mixed, 2?: string}> $places the place shown, how a file is stored there, its extension */
        $places = [
            'image of a news item' => ['news item One', fn (string $p) => $this->news('One', ['image' => $p])],
            'intro of a news item' => ['news item Two', fn (string $p) => $this->news('Two', ['intro' => '<img src="/' . $p . '">'])],
            'text of a news item' => ['news item Three', fn (string $p) => $this->news('Three', ['text' => '<a href="https://example.test/' . $p . '">PDF</a>']), 'pdf'],
            'faq of a news item' => ['news item Four', fn (string $p) => $this->news('Four', ['faq' => '[{"q":"Where?","a":"See https://example.test/' . $p . '."}]']), 'pdf'],
            'autosave' => ['news item Five', fn (string $p) => $db->insert('news_drafts', ['user_id' => $user, 'news_id' => $this->news('Five'), 'saved_at' => $now, 'data' => (string) json_encode(['image' => $p])])],
            'social draft' => ['social post Six', fn (string $p) => $db->insert('social_drafts', ['news_id' => $this->news('Six'), 'network' => 'x', 'text' => 'Look', 'image' => $p, 'created_at' => $now])],
            'page' => ['page Draft page', fn (string $p) => $db->insert('pages', ['title' => 'Draft page', 'slug' => 'draft-page', 'description' => '', 'text' => '', 'build_draft' => self::build($p)])],
            'code of a page' => ['page Head', fn (string $p) => $db->insert('pages', ['title' => 'Head', 'slug' => 'head', 'description' => '', 'text' => '', 'head_code' => '<link rel="preload" as="image" href="/' . $p . '">'])],
            'page template' => ['page template Landing', fn (string $p) => $db->insert('page_templates', ['name' => 'Landing', 'build' => self::build($p), 'created_at' => $now, 'updated_at' => $now])],
            'tag' => ['tag Garden', fn (string $p) => $db->insert('tags', ['name' => 'Garden', 'slug' => 'garden', 'description' => '', 'image' => $p])],
            'category' => ['category Stories', fn (string $p) => $db->insert('categories', ['name' => 'Stories', 'slug' => 'stories', 'description' => '<img src="/' . $p . '">'])],
            'saved section' => ['my section Hero', fn (string $p) => $db->insert('sections', ['name' => 'Hero', 'element' => self::build($p), 'updated_at' => $now])],
            'site part' => ['site part footer', fn (string $p) => $db->insert('site_parts', ['type' => 'footer', 'build' => self::build($p)])],
            'collection' => ['collection Things', fn (string $p) => $db->update('collections', ['build_draft' => self::build($p)], ['collection_id' => $collection])],
            'default of a collection field' => ['collection Things', fn (string $p) => $db->update('collections', ['fields' => (string) json_encode([['key' => 'photo', 'default' => $p]])], ['collection_id' => $collection])],
            'hidden collection redirect' => ['collection Things', fn (string $p) => $db->update('collections', ['hidden_redirect' => '/' . $p], ['collection_id' => $collection]), 'pdf'],
            'collection template' => ['collection Things', fn (string $p) => $db->insert('collection_templates', ['collection_id' => $collection, 'language' => 'de', 'build' => self::build($p)])],
            'collection item' => ['collection item Chair', fn (string $p) => $this->item($collection, 'Chair', ['image' => $p])],
            'description of an item' => ['collection item Desk', fn (string $p) => $this->item($collection, 'Desk', ['description' => 'Plan: /' . $p]), 'pdf'],
            'earlier document' => ['earlier document version Policy', fn (string $p) => $db->insert('document_versions', ['item_id' => $this->item($collection, 'Policy'), 'file' => $p, 'replaced_at' => $now]), 'pdf'],
            'component default' => ['component Card', fn (string $p) => $db->insert('components', ['name' => 'Card', 'properties' => (string) json_encode([['key' => 'photo', 'default' => $p]]), 'updated_at' => $now])],
            'class' => ['class card', fn (string $p) => $db->insert('classes', ['name' => 'card', 'style' => '{"base":{"background_image":"' . $p . '"}}', 'updated_at' => $now])],
            'setting' => ['settings logo', fn (string $p) => $db->upsert('settings', ['name' => 'logo', 'value' => $p], ['name'])],
            'pop-up' => ['pop-up Offer', fn (string $p) => $db->insert('popups', ['name' => 'Offer', 'slug' => 'offer', 'type' => 'slide_in', 'trigger_type' => 'scroll', 'rules' => '{}', 'build' => self::build($p), 'updated_at' => $now])],
            'form' => ['form Contact', fn (string $p) => $db->insert('forms', ['name' => 'Contact', 'build_draft' => self::build($p), 'created_at' => $now, 'updated_at' => $now])],
            'open form link' => ['personal form link For a friend', fn (string $p) => $db->insert('form_links', ['form_id' => 1, 'token_hash' => 'open', 'label' => 'For a friend', 'fixed' => (string) json_encode(['photo' => $p]), 'created_at' => $now, 'expires_at' => $now])],
            'newsletter text' => ['newsletter Spring', fn (string $p) => $db->insert('newsletters', ['subject' => 'Spring', 'intro' => '', 'text' => 'Price list: https://example.test/' . $p, 'created' => $now]), 'pdf'],
            'menu' => ['menu main', fn (string $p) => $db->insert('menus', ['location' => 'main', 'language' => '', 'items' => (string) json_encode([['icon' => $p]])]), 'svg'],
            'short link' => ['short link flyer', fn (string $p) => $db->insert('short_links', ['path' => 'flyer', 'target_type' => 'url', 'target_url' => '/' . $p, 'created_at' => $now]), 'pdf'],
            'redirect' => ['redirect old-list', fn (string $p) => $db->insert('redirects', ['from_path' => 'old-list', 'to_path' => $p, 'created_at' => $now]), 'pdf'],
            'booking service' => ['booking service Visit', fn (string $p) => $db->insert('booking_services', ['name' => 'Visit', 'duration_min' => 30, 'description' => '/' . $p])],
            'saved reply' => ['saved reply Prices', fn (string $p) => $db->insert('saved_replies', ['name' => 'Prices', 'body' => 'https://example.test/' . $p, 'created_at' => $now, 'updated_at' => $now]), 'pdf'],
            'fact' => ['fact Brochure', fn (string $p) => $db->insert('facts', ['fact_key' => 'brochure', 'label' => 'Brochure', 'value' => '/' . $p, 'updated_at' => $now]), 'pdf'],
            'hub card' => ['hub card Main', fn (string $p) => $db->update('sites', ['name' => 'Main', 'card_image' => $p], ['site_id' => 1])],
            'design kit' => ['design kit 2', fn (string $p) => $db->insert('fleet_kits', ['version' => 2, 'manifest' => self::build('https://console.test/' . $p), 'sha256' => str_repeat('0', 64), 'created_at' => $now])],
            'open request' => ['request Change the photo', fn (string $p) => $db->insert('requests', ['author_id' => $user, 'title' => 'Change the photo', 'text' => '', 'status' => 'in_progress', 'attachments' => (string) json_encode([(int) $db->value('SELECT media_id FROM {media} WHERE image_path = ?', [$p])]), 'created_at' => $now, 'updated_at' => $now])],
        ];
        foreach ($places as $key => $place) {
            $file = $this->file(str_replace(' ', '-', $key), $place[2] ?? 'jpg');
            $place[1]($file['path']);
            $expected[$key] = [$file, $place[0]];
        }
        $nowhere = $this->file('nowhere');

        $used = MediaUsage::find($db);
        $named = [];
        foreach ($expected as $key => [$file, $place]) {
            $named[$key] = in_array($place, $used[$file['id']] ?? [], true) ? $place : implode(', ', $used[$file['id']] ?? []);
        }
        $this->assertSame(array_map(fn (array $e): string => $e[1], $expected), $named, 'every file is in use and the place is named');
        $this->assertArrayNotHasKey($nowhere['id'], $used);
        $this->assertSame([$nowhere['id']], array_map(intval(...), array_column(MediaHygiene::report($db)['unused'], 'media_id')), 'the clean-up proposes only the file used nowhere');

        $read = [];
        foreach (MediaUsage::sources() as $source) {
            $read[$source[1]] = true;
        }
        $filled = array_filter(array_keys($read), fn (string $table): bool => $table === 'media_usage' || $db->value('SELECT COUNT(*) FROM {' . $table . '}') > 0);
        $this->assertSame(array_keys($read), array_values($filled), 'a new source gets its own file above');
    }

    public function testAGalleryOfAFolderUsesEveryImageInIt(): void
    {
        $db = $this->db();
        $shown = $db->insert('media_folders', ['name' => 'Gallery']);
        $images = [$this->file('one', 'jpg', $shown), $this->file('two', 'webp', $shown)];
        for ($i = 0; $i < 60; $i++) {
            $images[] = $this->file('more-' . $i, 'png', $shown); // past the number a gallery shows
        }
        $document = $this->file('in-the-folder', 'pdf', $shown);
        $elsewhere = $this->file('other-folder', 'jpg', $db->insert('media_folders', ['name' => 'Other']));
        $folder = (string) $db->value('SELECT public_id FROM {media_folders} WHERE folder_id = ?', [$shown]);
        $db->insert('pages', ['title' => 'Photos', 'slug' => 'photos', 'description' => '', 'text' => '', 'build' => '{"v":1,"children":[{"type":"gallery","content":{"photos":[], "folder" : "' . $folder . '"}}]}']);

        $used = MediaUsage::find($db);
        $this->assertSame(array_column($images, 'id'), array_values(array_intersect(array_column($images, 'id'), array_keys($used))));
        $this->assertSame(['page Photos'], $used[$images[0]['id']]);
        $this->assertArrayNotHasKey($document['id'], $used, 'a gallery shows images only');
        $this->assertArrayNotHasKey($elsewhere['id'], $used);
    }

    public function testOnlyWhatIsStillOpenHoldsAFile(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $files = [];
        foreach (['new', 'in_progress', 'done', 'declined'] as $status) {
            $files[$status] = $this->file('request-' . $status);
            $db->insert('requests', ['author_id' => 1, 'title' => $status, 'text' => '', 'status' => $status, 'attachments' => (string) json_encode([$files[$status]['id']]), 'created_at' => $now, 'updated_at' => $now]);
        }
        foreach (['used' => ['used_at' => $now], 'revoked' => ['state' => 'revoked']] as $name => $values) {
            $files[$name] = $this->file('link-' . $name);
            $db->insert('form_links', $values + ['form_id' => 1, 'token_hash' => $name, 'fixed' => (string) json_encode([$files[$name]['path']]), 'created_at' => $now, 'expires_at' => $now]);
        }
        $files['old kit'] = $this->file('old-kit');
        $files['new kit'] = $this->file('new-kit');
        foreach ([1 => 'old kit', 2 => 'new kit'] as $version => $name) {
            $db->insert('fleet_kits', ['version' => $version, 'manifest' => self::build($files[$name]['path']), 'sha256' => str_repeat('0', 64), 'created_at' => $now]);
        }

        $used = MediaUsage::find($db);
        $this->assertSame(['new', 'in_progress', 'new kit'], array_keys(array_filter($files, fn (array $f): bool => isset($used[$f['id']]))));
    }

    public function testANewsItemCountsOnceWithAndWithoutItsUsageRow(): void
    {
        $db = $this->db();
        $both = $this->file('both');
        $textOnly = $this->file('text-only');
        $byIdOnly = $this->file('by-id-only');
        $news = $this->news('Story', ['image' => $both['path']]);
        $this->news('Imported', ['text' => '<img src="/' . $textOnly['path'] . '">']);
        $db->insert('media_usage', ['media_id' => $both['id'], 'news_id' => $news]);
        $db->insert('media_usage', ['media_id' => $byIdOnly['id'], 'news_id' => $news]);

        $used = MediaUsage::find($db);
        $this->assertSame(['news item Story'], $used[$both['id']]);
        $this->assertSame(['news item Imported'], $used[$textOnly['id']]);
        $this->assertSame(['news item Story'], $used[$byIdOnly['id']]);
    }

    public function testTheNewsUsageIsRecordedInOnePass(): void
    {
        $db = $this->db();
        $byPublicId = $this->file('by-public-id');
        $byNumber = $this->file('by-number');
        $byOtherId = $this->file('beside-a-path');
        $byPath = $this->file('by-path');
        $this->file('not-used');
        $publicId = $db->publicId('media', $byPublicId['id']);
        [$other, $gone] = [$db->publicId('media', $byOtherId['id']), '00000000-0000-4000-8000-000000000000'];
        $map = [$publicId => $byPublicId['id'], $other => $byOtherId['id'], $gone => 999999]; // as a site import maps them
        for ($i = 0; $i < 205; $i++) {
            $this->news('Filler ' . $i);
        }
        $news = $this->news('Last', ['image' => $byPath['path'], 'text' => '<img data-id="' . $publicId . '" src="https://cdn.example.test/a.jpg"><img data-id="' . $byNumber['id'] . '">'
            . '<img data-id="' . $other . '" src="/' . $byPath['path'] . '"><img data-id="' . $gone . '"><img src="/media/2026/10/gone.jpg">']);
        $db->insert('media_usage', ['media_id' => $byPath['id'], 'news_id' => $news]);

        MediaUsage::recordNews($db, fn (string $id): int => $map[$id] ?? 0);

        $rows = $db->all('SELECT media_id, news_id FROM {media_usage} ORDER BY media_id');
        $this->assertSame([[$byPublicId['id'], $news], [$byPath['id'], $news]], array_map(fn (array $r): array => [(int) $r['media_id'], (int) $r['news_id']], $rows));
    }

    public function testAFileOnlyAnOlderVersionNamesIsUnusedAndSaidSo(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $page = $db->insert('pages', ['title' => 'Now', 'slug' => 'now', 'description' => '', 'text' => '']);
        $news = $this->news('Changed');
        $folder = $db->insert('media_folders', ['name' => 'Former gallery']);
        $files = [];
        foreach (['build', 'item', 'page', 'intro', 'text', 'look', 'experiment', 'nowhere'] as $name) {
            $files[$name] = $this->file('older-' . $name);
        }
        $files['folder'] = $this->file('older-folder', 'jpg', $folder);
        $db->insert('build_revisions', ['page_id' => $page, 'created_at' => $now, 'build' => self::build($files['build']['path'])]);
        $db->insert('build_revisions', ['page_id' => $page, 'created_at' => $now, 'build' => '{"folder":"' . $db->value('SELECT public_id FROM {media_folders} WHERE folder_id = ?', [$folder]) . '"}']);
        // an item version as Builder\Collections::saveVersion keeps it: the data column is JSON text inside the JSON
        $data = (string) json_encode(['photo' => $files['item']['path']], JSON_UNESCAPED_UNICODE);
        $db->insert('build_revisions', ['part' => 'item:' . $this->item($this->collection(), 'Lamp'), 'created_at' => $now, 'build' => (string) json_encode(['name' => 'Lamp', 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        $db->insert('page_revisions', ['page_id' => $page, 'created_at' => $now, 'title' => 'Then', 'text' => '<img src="/' . $files['page']['path'] . '">']);
        $db->insert('news_revisions', ['news_id' => $news, 'created_at' => $now, 'title' => 'Then', 'intro' => '<img src="/' . $files['intro']['path'] . '">', 'text' => '<img src="/' . $files['text']['path'] . '">']);
        $db->insert('look_versions', ['data' => (string) json_encode(['menus' => [$files['look']['path']]]), 'created' => $now]);
        $db->insert('experiments', ['name' => 'Test', 'kind' => 'element', 'goal_type' => 'form', 'page_id' => $page, 'previous_build' => self::build($files['experiment']['path']), 'created_at' => $now]);

        $ids = array_column($files, 'id');
        $this->assertSame([], array_intersect_key(MediaUsage::find($db), array_flip($ids)), 'an older version does not keep a file');
        $this->assertEqualsCanonicalizing(array_values(array_diff($ids, [$files['nowhere']['id']])), array_keys(MediaUsage::inOlderVersions($db, $ids)));
        $this->assertSame([], MediaUsage::inOlderVersions($db, [$files['nowhere']['id']]));
    }

    public function testAFileOnlyALaterStepNamesIsFound(): void
    {
        $db = $this->db();
        $last = $this->file('last-of-many');
        $old = $this->file('old-of-many');
        for ($i = 0; $i < 205; $i++) {
            $this->news('Many ' . $i, $i === 204 ? ['text' => '<img src="/' . $last['path'] . '">'] : []);
        }
        $page = $db->insert('pages', ['title' => 'Kept', 'slug' => 'kept', 'description' => '', 'text' => '']);
        for ($i = 0; $i < 55; $i++) {
            $db->insert('build_revisions', ['page_id' => $page, 'created_at' => date('Y-m-d H:i:s'), 'build' => $i === 54 ? self::build($old['path']) : '{}']);
        }

        $this->assertArrayHasKey($last['id'], MediaUsage::find($db), 'past the first step of a source');
        $this->assertSame([$old['id'] => true], MediaUsage::inOlderVersions($db, [$old['id']]), 'past the first step of the older versions');
    }

    public function testPlacesCountByTheirRowNotByTheirName(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $file = $this->file('counted');
        $html = '<img src="/' . $file['path'] . '">';
        $news = $this->news('Same', ['image' => $file['path'], 'text' => $html]);
        $this->news('Same', ['slug' => 'same-2', 'image' => $file['path']]);
        $db->insert('media_usage', ['media_id' => $file['id'], 'news_id' => $news]);
        $db->insert('news_drafts', ['user_id' => $db->insert('users', ['username' => 'counter', 'password' => 'x']), 'news_id' => $news, 'saved_at' => $now, 'data' => (string) json_encode(['text' => $html])]);
        foreach (['twin', 'twin-2'] as $slug) {
            $db->insert('pages', ['title' => 'Twin', 'slug' => $slug, 'description' => '', 'text' => $html, 'image' => $file['path']]);
        }
        $collection = $this->collection();
        $db->update('collections', ['build' => self::build($file['path'])], ['collection_id' => $collection]);
        $db->insert('collection_templates', ['collection_id' => $collection, 'language' => 'de', 'build' => self::build($file['path'])]);
        $item = $this->item($collection, 'Doc');
        foreach ([1, 2] as $ignored) {
            $db->insert('document_versions', ['item_id' => $item, 'file' => $file['path'], 'replaced_at' => $now]);
        }

        $this->assertSame(['news item Same', 'news item Same', 'page Twin', 'page Twin', 'collection Things', 'earlier document version Doc'], MediaUsage::find($db)[$file['id']]);
    }

    public function testAGifNamedByItsThumbnailIsUsed(): void
    {
        $db = $this->db();
        $gif = $db->insert('media', ['image_path' => 'media/2026/10/anim-ab12cd.gif', 'thumb_path' => 'media/2026/10/anim-ab12cd-nahled.png', 'created_at' => date('Y-m-d H:i:s')]);
        $news = $this->news('Moving', ['text' => '<img src="/media/2026/10/anim-ab12cd-nahled.png">']);

        $this->assertSame(['news item Moving'], MediaUsage::find($db)[$gif] ?? []);
        MediaUsage::recordNews($db, fn (): int => 0);
        $this->assertSame($news, (int) $db->value('SELECT news_id FROM {media_usage} WHERE media_id = ?', [$gif]));
    }

    public function testWhatTheUndoOfASessionBringsBackIsSaid(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        [$inCategory, $inBuild, $renamed] = [$this->file('journal-category'), $this->file('journal-build'), $this->file('journal-renamed')];
        $category = $db->insert('categories', ['name' => 'Then', 'slug' => 'then', 'description' => '<img src="/' . $inCategory['path'] . '">']);
        $page = $db->insert('pages', ['title' => 'Then', 'slug' => 'then', 'description' => '', 'text' => '', 'build_draft' => self::build($inBuild['path'])]);
        $db->journal = AgentJournal::start($db, 'Claude', 'update_page');
        try {
            $db->update('categories', ['description' => ''], ['category_id' => $category]);
            $db->update('pages', ['build_draft' => '{}'], ['page_id' => $page]);
            $db->update('media', ['name' => 'Described'], ['media_id' => $renamed['id']]);
        } finally {
            $db->journal = null;
        }
        $ids = [$inCategory['id'], $inBuild['id'], $renamed['id']];

        $this->assertSame([], array_intersect_key(MediaUsage::find($db), array_flip($ids)), 'the journal does not keep a file');
        $this->assertEqualsCanonicalizing([$inCategory['id'], $inBuild['id']], array_keys(MediaUsage::inOlderVersions($db, $ids)), 'the row of a file names only itself');
        $db->run('UPDATE {agent_sessions} SET undone_at = ?', [$now]);
        $this->assertSame([], MediaUsage::inOlderVersions($db, $ids), 'an undone session cannot be undone again');
    }

    public function testTheUndoOfARowLeftByAnUndoStillNamesItsFile(): void
    {
        $db = $this->db();
        $left = $this->file('left-row');
        $back = $this->file('put-back');
        $pages = [];
        foreach (['left' => $left, 'back' => $back] as $name => $file) {
            $pages[$name] = $db->insert('pages', ['title' => $name, 'slug' => 'undo-' . $name, 'description' => '', 'text' => '', 'build' => self::build($file['path'])]);
        }
        $db->journal = AgentJournal::start($db, 'Claude', 'update_page', true);
        try {
            foreach ($pages as $page) {
                $db->update('pages', ['build' => '{}'], ['page_id' => $page]);
            }
        } finally {
            $db->journal = null;
        }
        $db->update('pages', ['title' => 'Person'], ['page_id' => $pages['left']]);
        $db->pdo()->commit(); // undo has a transaction of its own
        $app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $db);
        try {
            AgentJournal::undo($app, (int) $db->value('SELECT MAX(id) FROM {agent_sessions}'));
            $db->update('pages', ['build' => null], ['page_id' => $pages['back']]);
            $this->assertSame([$left['id'] => true], MediaUsage::inOlderVersions($db, [$left['id'], $back['id']]), 'only the row still left can come back');
        } finally {
            $db->run('DELETE FROM {agent_sessions}');
            $db->run('DELETE FROM {pages} WHERE page_id IN (?, ?)', array_values($pages));
            $db->run('DELETE FROM {media} WHERE media_id IN (?, ?)', [$left['id'], $back['id']]);
            $db->pdo()->beginTransaction();
        }
    }

    public function testAWaitingFileAPublishedFormOrMenuUsesGoesPublic(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $files = [];
        $tag = bin2hex(random_bytes(3)); // the three engines share the staging folder
        foreach (['form', 'form-draft', 'menu', 'class'] as $name) {
            $files[$name] = $this->file('waiting-' . $name . '-' . $tag);
            @mkdir(TALEA_ROOT . '/' . MediaStaging::FOLDER . '/media/2026/10', 0775, true);
            file_put_contents(TALEA_ROOT . '/' . MediaStaging::FOLDER . '/' . $files[$name]['path'], 'x');
            $db->update('media', ['staged_at' => $now], ['media_id' => $files[$name]['id']]);
        }
        $db->insert('classes', ['name' => 'hero', 'style' => '{"base":{"background_image":"' . $files['class']['path'] . '"}}', 'updated_at' => $now]);
        $published = str_replace('{"type":"image",', '{"type":"image","classes":["hero"],', self::build($files['form']['path']));
        $db->insert('forms', ['name' => 'Published', 'build' => $published, 'build_draft' => self::build($files['form-draft']['path']), 'created_at' => $now, 'updated_at' => $now]);
        $db->insert('menus', ['location' => 'footer', 'language' => '', 'items' => (string) json_encode([['icon' => $files['menu']['path']]])]);

        try {
            $this->assertSame(3, MediaStaging::promotePublished($db));
            $waiting = array_map(intval(...), array_column($db->all('SELECT media_id FROM {media} WHERE staged_at IS NOT NULL'), 'media_id'));
            $this->assertSame([$files['form-draft']['id']], $waiting, 'what only a draft names keeps waiting');
        } finally {
            foreach ($files as $file) {
                @unlink(TALEA_ROOT . '/' . $file['path']);
                @unlink(TALEA_ROOT . '/' . MediaStaging::FOLDER . '/' . $file['path']);
            }
        }
    }

    public function testRecordUsageBatchesLookupsAndSafelyIgnoresStaleIds(): void
    {
        $db = $this->db();
        $news = $this->news('Gallery Story');
        $byUuid = [];
        $byPath = [];
        $byThumb = [];
        $htmlParts = [];
        for ($i = 1; $i <= 10; $i++) {
            $f = $this->file('rec-uuid-' . $i);
            $byUuid[] = $f['id'];
            $uuid = (string) $db->value('SELECT public_id FROM {media} WHERE media_id = ?', [$f['id']]);
            $htmlParts[] = '<img data-id="' . $uuid . '" src="https://cdn.example.test/ext-' . $i . '.jpg">';
        }
        for ($i = 1; $i <= 10; $i++) {
            $f = $this->file('rec-path-' . $i);
            $byPath[] = $f['id'];
            $htmlParts[] = '<img src="/' . $f['path'] . '">';
        }
        $thumbId = $db->insert('media', [
            'image_path' => 'media/2026/10/rec-gif.gif',
            'thumb_path' => 'media/2026/10/rec-gif-thumb.png',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $byThumb[] = $thumbId;
        $htmlParts[] = '<img src="/media/2026/10/rec-gif-thumb.png">';

        // Also reference a valid legacy numeric data-id, a deleted/stale numeric data-id, and a missing UUID (FK safe)
        $legacy = $this->file('rec-legacy');
        $deleted = $this->file('rec-deleted');
        $db->delete('media', ['media_id' => $deleted['id']]);
        $missingUuid = Uuid::v4();
        $htmlParts[] = '<img data-id="' . $legacy['id'] . '"><img data-id="' . $deleted['id'] . '"><img data-id="999999"><img data-id="' . $missingUuid . '">';

        (new \ReflectionProperty(Db::class, 'publicIds'))->setValue($db, []);
        (new \ReflectionProperty(Db::class, 'internalIds'))->setValue($db, []);
        $db->queryCount = 0;
        Media::recordUsage($db, $news, ...$htmlParts);
        $queries = $db->queryCount;

        // 1 preloadInternalIds + 1 internalId miss for $missingUuid + 1 batched path lookup + 1 delete + 1 insertIgnoreSelect = 5 queries
        $this->assertLessThanOrEqual(5, $queries, 'Media::recordUsage must stay O(1) queries for 20+ images');

        // Without missing UUID, strictly 4 queries (preloadInternalIds + path lookup + delete + insertIgnoreSelect)
        (new \ReflectionProperty(Db::class, 'publicIds'))->setValue($db, []);
        (new \ReflectionProperty(Db::class, 'internalIds'))->setValue($db, []);
        $validOnly = array_slice($htmlParts, 0, -1);
        $validOnly[] = '<img data-id="' . $legacy['id'] . '"><img data-id="' . $deleted['id'] . '"><img data-id="999999">';
        $db->queryCount = 0;
        Media::recordUsage($db, $news, ...$validOnly);
        $this->assertSame(4, $db->queryCount, 'Media::recordUsage with 20+ images and stale numeric IDs runs in 4 queries');

        $expected = [...$byUuid, ...$byPath, ...$byThumb, $legacy['id']];
        sort($expected);
        $actual = array_map(intval(...), array_column($db->all('SELECT media_id FROM {media_usage} WHERE news_id = ? ORDER BY media_id', [$news]), 'media_id'));
        $this->assertSame($expected, $actual);
    }
}
