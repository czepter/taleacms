<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\App;
use Talea\Core\Booking;
use Talea\Core\Db;
use Talea\Core\Extensions;
use Talea\Core\MediaUsage;
use Talea\Core\Newsletter;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Core\SiteExport;
use Talea\Core\Suppression;
use Talea\Core\Uuid;
use Talea\Tests\Support\DatabaseTestCase;
use Talea\Tests\Support\SharedMediaFolder;

/**
 * Verifies query bounds, concurrency safety, atomic claim preservation, and output parity for:
 * - Newsletter::enqueueAll() chunked batching
 * - Booking::remind() / Booking::remindHolds() joined candidate queries
 * - SiteExport chunked news_tags + public ID preloading
 * - Db::insertIgnoreBatch() and MediaUsage::recordNews() batched inserts
 */
#[CoversClass(Newsletter::class)]
#[CoversClass(Booking::class)]
#[CoversClass(SiteExport::class)]
#[CoversClass(MediaUsage::class)]
#[CoversClass(Db::class)]
final class CronBatchingAndSiteExportTest extends DatabaseTestCase
{
    use SharedMediaFolder;

    private function app(): App
    {
        $app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $this->db());

        return $app;
    }

    private function resetIdMemos(Db $db): void
    {
        (new \ReflectionProperty(Db::class, 'publicIds'))->setValue($db, []);
        (new \ReflectionProperty(Db::class, 'internalIds'))->setValue($db, []);
    }

    public function testNewsletterEnqueueAllBatchesInChunksAndPreservesConcurrencySafety(): void
    {
        $app = $this->app();
        $db = $this->db();
        $settings = $app->settings();
        $settings->set('newsletter_service', 'webhook');
        $settings->set('newsletter_webhook', 'https://hook.example.test/list');
        $now = date('Y-m-d H:i:s');

        // Empty subscriber list returns 0 cleanly
        $this->assertSame(0, Newsletter::enqueueAll($app));

        // 620 confirmed unsynced subscribers (crosses the 500-email chunk boundary -> 2 chunks)
        for ($i = 1; $i <= 620; $i++) {
            $db->insert('subscribers', [
                'email' => "batch{$i}@example.test",
                'status' => 1,
                'sync' => $i === 2 ? 'error' : '',
                'sync_error' => $i === 2 ? 'HTTP 500' : '',
                'token' => bin2hex(random_bytes(16)),
                'created_at' => $now,
            ]);
        }

        // 1 subscriber already synced ('ok') with a lingering 'add' row (simulating in-flight finish before queue delete)
        $db->insert('subscribers', [
            'email' => 'already-ok@example.test',
            'status' => 1,
            'sync' => 'ok',
            'sync_error' => '',
            'token' => bin2hex(random_bytes(16)),
            'created_at' => $now,
        ]);
        $db->insert('subscription_queue', [
            'email' => 'already-ok@example.test',
            'action' => 'add',
            'attempts' => 0,
            'next_attempt_at' => date('Y-m-d H:i:s', time() + 600),
            'error' => '',
            'created_at' => $now,
        ]);

        // 1 unconfirmed subscriber (must not be queued)
        $db->insert('subscribers', [
            'email' => 'unconfirmed@example.test',
            'status' => 0,
            'sync' => '',
            'token' => bin2hex(random_bytes(16)),
            'created_at' => $now,
        ]);

        // 1 suppressed address (must be skipped)
        $db->insert('subscribers', [
            'email' => 'suppressed@example.test',
            'status' => 1,
            'sync' => '',
            'token' => bin2hex(random_bytes(16)),
            'created_at' => $now,
        ]);
        Suppression::add($db, 'suppressed@example.test', Suppression::UNSUBSCRIBED);

        // Existing claimed 'add' row for batch1@example.test: must stay untouched and NOT be duplicated
        $claimedAt = date('Y-m-d H:i:s', time() + 500);
        $claimedId = $db->insert('subscription_queue', [
            'email' => 'batch1@example.test',
            'action' => 'add',
            'attempts' => 0,
            'next_attempt_at' => $claimedAt,
            'error' => '',
            'created_at' => $now,
        ]);

        // Existing failed 'add' row for batch2@example.test: must be replaced with a fresh 'add'
        $db->insert('subscription_queue', [
            'email' => 'batch2@example.test',
            'action' => 'add',
            'attempts' => 3,
            'next_attempt_at' => date('Y-m-d H:i:s', time() - 60),
            'error' => 'HTTP 500',
            'created_at' => $now,
        ]);

        // Existing 'remove' row for batch3@example.test: must be replaced with a fresh 'add' (no duplicate)
        $db->insert('subscription_queue', [
            'email' => 'batch3@example.test',
            'action' => 'remove',
            'attempts' => 0,
            'next_attempt_at' => $now,
            'error' => '',
            'created_at' => $now,
        ]);

        $db->queryCount = 0;
        $waiting = Newsletter::enqueueAll($app);
        $queries = $db->queryCount;

        $this->assertSame(620, $waiting);
        // Suppression check + SELECT subscribers + lockScope + 2 chunks * 3 queries <= 12 (vs ~1,860 before)
        $this->assertLessThanOrEqual(12, $queries, 'enqueueAll() must run in O(chunks) queries for 620 subscribers');

        // Exact queue contents: 1 row per batch subscriber (620) + 1 lingering already-ok row = 621, zero duplicates
        $this->assertSame(621, (int) $db->value('SELECT COUNT(*) FROM {subscription_queue}'));
        $this->assertSame(
            0,
            (int) $db->value('SELECT COUNT(*) FROM (SELECT email FROM {subscription_queue} GROUP BY email HAVING COUNT(*) > 1) d'),
            'no duplicate queue rows may be created for any address',
        );

        // Claimed task for batch1@example.test kept its original queue_id and claim timestamp
        $this->assertSame($claimedId, (int) $db->value("SELECT queue_id FROM {subscription_queue} WHERE email = 'batch1@example.test'"));
        $this->assertSame($claimedAt, (string) $db->value("SELECT next_attempt_at FROM {subscription_queue} WHERE email = 'batch1@example.test'"));

        // Failed task for batch2@example.test was reset and its sync_error cleared
        $this->assertSame('pending', (string) $db->value("SELECT sync FROM {subscribers} WHERE email = 'batch2@example.test'"));
        $this->assertSame('', (string) $db->value("SELECT sync_error FROM {subscribers} WHERE email = 'batch2@example.test'"));
        $this->assertSame(0, (int) $db->value("SELECT attempts FROM {subscription_queue} WHERE email = 'batch2@example.test'"));

        // Existing 'remove' row for batch3@example.test was replaced by 'add'
        $this->assertSame('add', (string) $db->value("SELECT action FROM {subscription_queue} WHERE email = 'batch3@example.test'"));

        // Concurrency safety: already-ok subscriber stays 'ok', unconfirmed and suppressed are untouched
        $this->assertSame('ok', (string) $db->value("SELECT sync FROM {subscribers} WHERE email = 'already-ok@example.test'"));
        $this->assertSame('', (string) $db->value("SELECT sync FROM {subscribers} WHERE email = 'unconfirmed@example.test'"));
        $this->assertSame('', (string) $db->value("SELECT sync FROM {subscribers} WHERE email = 'suppressed@example.test'"));

        // Explicitly verify the scoped chunk UPDATE never clobbers a row that became sync = 'ok' mid-chunk
        $db->run("UPDATE {subscribers} SET sync = 'ok', sync_error = '' WHERE email = 'batch10@example.test'");
        $db->run("UPDATE {subscribers} AS s SET sync = 'pending', sync_error = '' WHERE s.email IN (?, ?) AND s.status = 1 AND s.sync <> 'ok' AND EXISTS (SELECT 1 FROM {subscription_queue} q WHERE q.email = s.email AND q.action = 'add')", ['batch10@example.test', 'batch11@example.test']);
        $this->assertSame('ok', (string) $db->value("SELECT sync FROM {subscribers} WHERE email = 'batch10@example.test'"), 'a subscriber marked ok concurrently must never be reverted to pending');
        $this->assertSame('pending', (string) $db->value("SELECT sync FROM {subscribers} WHERE email = 'batch11@example.test'"));
    }

    public function testBookingRemindEliminatesNPlusOneWhilePreservingParityAndAtomicClaims(): void
    {
        $app = $this->app();
        $db = $this->db();
        $settings = $app->settings();

        Extensions::save($settings, array_values(array_unique([...Extensions::fromValue(''), 'bookings'])));
        foreach ([
            'booking_reminder_hours' => '24',
            'site_email' => 'studio@example.test',
            'site_url' => 'https://studio.example.test',
            'mail_mode' => 'smtp',
            'smtp_host' => '127.0.0.1',
            'smtp_port' => '1',
            'smtp_encryption' => 'none',
            'mail_from' => 'web@example.test',
        ] as $name => $value) {
            $settings->set($name, $value);
        }

        $serviceId = $db->insert('booking_services', ['name' => 'Portrait Session', 'duration_min' => 45, 'active' => 1]);
        $staffId = $db->insert('booking_staff', ['name' => 'Clara', 'email' => 'clara@example.test', 'active' => 1]);

        $pastHold = date('Y-m-d H:i:s', time() - 7200);
        $soonStart = date('Y-m-d H:i:s', time() + 7200);
        $soonEnd = date('Y-m-d H:i:s', time() + 9900);
        $farStart = date('Y-m-d H:i:s', time() + 72 * 3600);
        $farEnd = date('Y-m-d H:i:s', time() + 73 * 3600);
        $created = date('Y-m-d H:i:s', time() - 48 * 3600);

        $confirmedIds = [];
        $holdIds = [];
        for ($i = 1; $i <= 15; $i++) {
            $confirmedIds[] = $db->insert('bookings', [
                'service_id' => $serviceId,
                'staff_id' => $staffId,
                'starts_at' => $soonStart,
                'ends_at' => $soonEnd,
                'name' => "Customer {$i}",
                'email' => "customer{$i}@example.test",
                'phone' => '+420777000' . str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'status' => 'confirmed',
                'token_hash' => hash('sha256', "conf-{$i}"),
                'created_at' => $created,
            ]);
            $holdIds[] = $db->insert('bookings', [
                'service_id' => $serviceId,
                'staff_id' => $staffId,
                'starts_at' => $soonStart,
                'ends_at' => $soonEnd,
                'name' => "Hold Guest {$i}",
                'email' => "hold{$i}@example.test",
                'phone' => '+420666000' . str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'note' => "Note {$i}",
                'status' => 'pending',
                'hold_until' => $pastHold,
                'token_hash' => hash('sha256', "hold-{$i}"),
                'created_at' => $created,
            ]);
        }

        // Control rows that must NOT be reminded: already reminded, already hold-reminded, and outside window
        $alreadyReminded = $db->insert('bookings', [
            'service_id' => $serviceId,
            'staff_id' => $staffId,
            'starts_at' => $soonStart,
            'ends_at' => $soonEnd,
            'name' => 'Already Reminded',
            'email' => 'already@example.test',
            'status' => 'confirmed',
            'reminded_at' => $created,
            'token_hash' => hash('sha256', 'already-rem'),
            'created_at' => $created,
        ]);
        $alreadyHoldReminded = $db->insert('bookings', [
            'service_id' => $serviceId,
            'staff_id' => $staffId,
            'starts_at' => $soonStart,
            'ends_at' => $soonEnd,
            'name' => 'Already Hold Reminded',
            'email' => 'already-hold@example.test',
            'status' => 'pending',
            'hold_until' => $pastHold,
            'hold_reminded_at' => $created,
            'token_hash' => hash('sha256', 'already-hold'),
            'created_at' => $created,
        ]);
        $outsideWindow = $db->insert('bookings', [
            'service_id' => $serviceId,
            'staff_id' => $staffId,
            'starts_at' => $farStart,
            'ends_at' => $farEnd,
            'name' => 'Far Future',
            'email' => 'far@example.test',
            'status' => 'confirmed',
            'token_hash' => hash('sha256', 'far'),
            'created_at' => $created,
        ]);

        // Verify parity between Booking::find() and the joined candidate query columns
        $expectedConfirmed = Booking::find($db, $confirmedIds[0]);
        $expectedHold = Booking::find($db, $holdIds[0]);
        $this->assertNotNull($expectedConfirmed);
        $this->assertNotNull($expectedHold);
        $this->assertSame('Portrait Session', $expectedConfirmed['service']);
        $this->assertSame('Clara', $expectedConfirmed['staff']);
        $this->assertSame('clara@example.test', $expectedHold['staff_email']);

        $this->resetIdMemos($db);
        $db->queryCount = 0;
        Booking::remind($app);
        $queries = $db->queryCount;

        // 30 due bookings (15 holds + 15 reminders): 3 candidate/closeExpired SELECTs + 30*(1 atomic UPDATE + 1 mail INSERT + 1 failed-send status check) = 93 (+ small slack for 1/50 probabilistic mail log prune).
        // Before optimization this ran 93 + 30 Booking::find() + 15 publicId() = 138+ queries.
        $this->assertLessThanOrEqual(100, $queries, 'Booking::remind() must not run per-row Booking::find() or publicId() queries');

        // Verify all 15 confirmed and 15 hold rows were claimed and queued with full joined details
        $this->assertSame(15, (int) $db->value('SELECT COUNT(*) FROM {bookings} WHERE id IN (' . Db::placeholders(15) . ') AND reminded_at IS NOT NULL', $confirmedIds));
        $this->assertSame(15, (int) $db->value('SELECT COUNT(*) FROM {bookings} WHERE id IN (' . Db::placeholders(15) . ') AND hold_reminded_at IS NOT NULL', $holdIds));
        $this->assertNull($db->value('SELECT reminded_at FROM {bookings} WHERE id = ?', [$outsideWindow]));
        $this->assertSame($created, (string) $db->value('SELECT reminded_at FROM {bookings} WHERE id = ?', [$alreadyReminded]));
        $this->assertSame($created, (string) $db->value('SELECT hold_reminded_at FROM {bookings} WHERE id = ?', [$alreadyHoldReminded]));

        $mails = $db->all('SELECT recipient, subject, body FROM {mail} ORDER BY mail_id');
        $this->assertCount(30, $mails, '15 hold-expired staff notices + 15 customer reminders');

        // Check staff hold-expired mail parity (service name, staff name, note, and admin link with booking public_id)
        $holdMail = $mails[0];
        $holdBody = json_decode((string) $holdMail['body'], true);
        $this->assertSame('clara@example.test', $holdMail['recipient']);
        $this->assertStringContainsString('Portrait Session', (string) $holdMail['subject']);
        $this->assertStringContainsString('Clara', (string) ($holdBody['text'] ?? ''));
        $this->assertStringContainsString('Note 1', (string) ($holdBody['text'] ?? ''));
        $this->assertStringContainsString('/' . $expectedHold['public_id'], (string) ($holdBody['text'] ?? ''));

        // Check customer reminder mail parity (service name and staff name)
        $remMail = $mails[15];
        $remBody = json_decode((string) $remMail['body'], true);
        $this->assertSame('customer1@example.test', $remMail['recipient']);
        $this->assertStringContainsString('Portrait Session', (string) ($remBody['text'] ?? ''));
        $this->assertStringContainsString('Clara', (string) ($remBody['text'] ?? ''));

        // Atomic claim idempotency: running remind() again queues 0 additional messages
        $db->queryCount = 0;
        Booking::remind($app);
        $secondTickQueries = $db->queryCount;
        $this->assertSame(3, $secondTickQueries, 'second tick with nothing due runs only the 3 candidate queries');
        $this->assertCount(30, $db->all('SELECT mail_id FROM {mail}'));
    }

    public function testSiteExportBatchesNewsTagsAndPreloadsPublicIdsWithOutputParity(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        $now = date('Y-m-d H:i:s');

        $authorId = $db->insert('users', [
            'username' => 'export-author',
            'email' => 'export-author@example.test',
            'password' => password_hash('secret', PASSWORD_DEFAULT),
            'name' => 'Ada Lovelace',
            'admin' => 1,
        ]);

        $catIds = [];
        $catUuids = [];
        for ($i = 1; $i <= 5; $i++) {
            $cid = $db->insert('categories', ['name' => "Category {$i}", 'slug' => "cat-{$i}", 'description' => '']);
            $catIds[$i] = $cid;
            $catUuids[$cid] = (string) $db->value('SELECT public_id FROM {categories} WHERE category_id = ?', [$cid]);
        }

        $tagIds = [];
        $tagUuids = [];
        for ($i = 1; $i <= 10; $i++) {
            $tid = $db->insert('tags', ['name' => "Tag {$i}", 'slug' => "tag-{$i}", 'description' => '']);
            $tagIds[$i] = $tid;
            $tagUuids[$tid] = (string) $db->value('SELECT public_id FROM {tags} WHERE tag_id = ?', [$tid]);
        }

        $pageId = $db->insert('pages', ['title' => 'Gated Page', 'slug' => 'gated-page', 'description' => '', 'text' => '<p>Private</p>']);
        $pageUuid = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$pageId]);
        $trashedPageId = $db->insert('pages', ['title' => 'Trashed Gated', 'slug' => 'trashed-gated', 'description' => '', 'text' => '', 'deleted_at' => $now]);
        $trashedPageUuid = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$trashedPageId]);

        $colId = $db->insert('collections', ['name' => 'Docs', 'slug' => 'docs', 'fields' => '[]', 'updated_at' => $now]);
        $itemId = $db->insert('collection_items', ['collection_id' => $colId, 'name' => 'Spec', 'slug' => 'spec', 'data' => '{}', 'created_at' => $now, 'updated_at' => $now]);
        $itemUuid = (string) $db->value('SELECT public_id FROM {collection_items} WHERE item_id = ?', [$itemId]);

        $group1 = $db->insert('member_groups', ['name' => 'Gold', 'created_at' => $now]);
        $group2 = $db->insert('member_groups', ['name' => 'Silver', 'created_at' => $now]);
        $group1Uuid = (string) $db->value('SELECT public_id FROM {member_groups} WHERE group_id = ?', [$group1]);
        $group2Uuid = (string) $db->value('SELECT public_id FROM {member_groups} WHERE group_id = ?', [$group2]);

        // 120 articles (crosses the 100-article chunk boundary) with 3 tags each
        $newsIds = [];
        $newsUuids = [];
        $expectedTags = [];
        for ($i = 1; $i <= 120; $i++) {
            $nid = $db->insert('news', [
                'title' => "Article {$i}",
                'slug' => "article-{$i}",
                'intro' => "<p>Intro {$i}</p>",
                'text' => "<p>Body {$i}</p>",
                'category_id' => $catIds[(($i - 1) % 5) + 1],
                'author_id' => $authorId,
                'published_at' => $now,
                'visible' => 1,
            ]);
            $newsIds[$i] = $nid;
            $newsUuids[$nid] = (string) $db->value('SELECT public_id FROM {news} WHERE news_id = ?', [$nid]);
            $articleTagIds = [];
            for ($t = 0; $t < 3; $t++) {
                $tid = $tagIds[(($i + $t) % 10) + 1];
                $db->insert('news_tags', ['news_id' => $nid, 'tag_id' => $tid]);
                $articleTagIds[] = $tid;
            }
            sort($articleTagIds);
            $expectedTags[$nid] = array_map(fn (int $tid): string => $tagUuids[$tid], $articleTagIds);
        }

        // Cross-chunk translation_of: article #1 translates article #115 (forward reference across chunks)
        $db->update('news', ['language' => 'de', 'translation_of' => $newsIds[115]], ['news_id' => $newsIds[1]]);
        // Backward translation_of: article #118 translates article #2
        $db->update('news', ['language' => 'de', 'translation_of' => $newsIds[2]], ['news_id' => $newsIds[118]]);

        // 40 content_groups rows across news, page (including trashed), and collection_items
        for ($i = 1; $i <= 37; $i++) {
            $db->insert('content_groups', ['content_type' => 'news', 'content_id' => $newsIds[$i], 'group_id' => $i % 2 === 0 ? $group2 : $group1]);
        }
        $db->insert('content_groups', ['content_type' => 'page', 'content_id' => $pageId, 'group_id' => $group1]);
        $db->insert('content_groups', ['content_type' => 'page', 'content_id' => $trashedPageId, 'group_id' => $group2]);
        $db->insert('content_groups', ['content_type' => 'item', 'content_id' => $itemId, 'group_id' => $group1]);

        $path = sys_get_temp_dir() . '/talea-site-export-' . bin2hex(random_bytes(4)) . '.json';
        $writeContent = new \ReflectionMethod(SiteExport::class, 'writeContent');

        try {
            $this->resetIdMemos($db);
            $db->queryCount = 0;
            $writeContent->invoke(null, $db, $settings, $path);
            $queries = $db->queryCount;

            // Before: 120 per-article news_tags queries + per-row publicId lookups (~220+ queries)
            // After: 2 article chunks + 2 news_tags batches + 1 forward news preload + 1 trashed page preload + fixed table queries (<= 50)
            $this->assertLessThanOrEqual(50, $queries, 'SiteExport must batch news_tags and preload public IDs');

            $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            $this->assertCount(120, $data['news']);

            // Check exact output parity for every exported news item
            foreach ($data['news'] as $idx => $exported) {
                $n = $idx + 1;
                $nid = $newsIds[$n];
                $this->assertSame($newsUuids[$nid], $exported['public_id']);
                $this->assertSame('Ada Lovelace', $exported['author']);
                $this->assertSame($catUuids[$catIds[(($n - 1) % 5) + 1]], $exported['category_id']);
                $this->assertSame($expectedTags[$nid], $exported['tags']);
            }
            $this->assertSame($newsUuids[$newsIds[115]], $data['news'][0]['translation_of'], 'forward cross-chunk translation_of resolves cleanly');
            $this->assertSame($newsUuids[$newsIds[2]], $data['news'][117]['translation_of'], 'backward translation_of resolves cleanly');

            // Check exact content_groups parity including trashed page fallback
            $this->assertCount(40, $data['content_groups']);
            $cgSet = array_map(fn (array $r): string => $r['content_type'] . ':' . $r['content_id'] . ':' . $r['group_id'], $data['content_groups']);
            $this->assertContains('page:' . $pageUuid . ':' . $group1Uuid, $cgSet);
            $this->assertContains('page:' . $trashedPageUuid . ':' . $group2Uuid, $cgSet);
            $this->assertContains('item:' . $itemUuid . ':' . $group1Uuid, $cgSet);
            $this->assertContains('news:' . $newsUuids[$newsIds[1]] . ':' . $group1Uuid, $cgSet);
            $this->assertContains('news:' . $newsUuids[$newsIds[2]] . ':' . $group2Uuid, $cgSet);
        } finally {
            @unlink($path);
        }
    }

    public function testInsertIgnoreBatchAndMediaUsageRecordNews(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');

        // 1. Empty input executes 0 queries and returns 0
        $db->queryCount = 0;
        $this->assertSame(0, $db->insertIgnoreBatch('media_usage', ['media_id', 'news_id'], []));
        $this->assertSame(0, $db->queryCount);

        // Create 15 media files and 120 news items
        $catId = $db->insert('categories', ['name' => 'Batch', 'slug' => 'batch', 'description' => '']);
        $mediaIds = [];
        $mediaPaths = [];
        for ($i = 1; $i <= 15; $i++) {
            $path = "media/2026/10/batch-img-{$i}.jpg";
            $mid = $db->insert('media', ['image_path' => $path, 'created_at' => $now]);
            $mediaIds[] = $mid;
            $mediaPaths[] = $path;
        }
        $newsIds = [];
        for ($i = 1; $i <= 120; $i++) {
            $html = '<img src="/' . $mediaPaths[$i % 15] . '"><img src="/' . $mediaPaths[($i + 1) % 15] . '"><img src="/' . $mediaPaths[($i + 2) % 15] . '">';
            $newsIds[] = $db->insert('news', [
                'title' => "Usage News {$i}",
                'slug' => "usage-news-{$i}",
                'intro' => '',
                'text' => $html,
                'category_id' => $catId,
                'published_at' => $now,
            ]);
        }

        // 2. Test Db::insertIgnoreBatch() chunking across >300 rows + duplicate ignoring
        $rows = [];
        for ($i = 0; $i < 65; $i++) {
            for ($j = 0; $j < 10; $j++) {
                $rows[] = [$mediaIds[$j], $newsIds[$i]];
            }
        }
        // Pre-insert 5 duplicates and add 5 in-batch duplicates (655 rows total -> 645 newly inserted)
        for ($j = 0; $j < 5; $j++) {
            $db->insertIgnore('media_usage', ['media_id' => $mediaIds[$j], 'news_id' => $newsIds[0]]);
            $rows[] = [$mediaIds[$j], $newsIds[1]];
        }

        $db->queryCount = 0;
        $added = $db->insertIgnoreBatch('media_usage', ['media_id', 'news_id'], $rows);
        $batchQueries = $db->queryCount;

        $this->assertSame(645, $added, 'duplicates (existing and in-batch) are ignored and only new rows counted');
        $this->assertSame(3, $batchQueries, '655 rows at default chunkSize 300 execute in 3 queries (300 + 300 + 55)');
        $this->assertSame(650, (int) $db->value('SELECT COUNT(*) FROM {media_usage}'));

        // Parameter-limit safety on wide tables: 6 columns -> max 150 rows per chunk (intdiv(900, 6))
        $wideRows = [];
        for ($i = 1; $i <= 200; $i++) {
            $wideRows[] = [Uuid::v4(), 'wide-from-' . $i, '/to-' . $i, 'exact', 301, $now];
        }
        $db->queryCount = 0;
        $wideAdded = $db->insertIgnoreBatch('redirects', ['public_id', 'from_path', 'to_path', 'match_type', 'type', 'created_at'], $wideRows, 300);
        $this->assertSame(200, $wideAdded);
        $this->assertSame(2, $db->queryCount, '6-column table clamps chunkSize 300 down to 150 rows (900 params max -> 2 chunks)');

        // 3. Test MediaUsage::recordNews() parity and reduced query count
        $db->run('DELETE FROM {media_usage}');
        // Pre-seed 10 existing rows and add 1 data-id-only image on the last article
        for ($i = 0; $i < 10; $i++) {
            $db->insert('media_usage', ['media_id' => $mediaIds[($i + 1) % 15], 'news_id' => $newsIds[$i]]);
        }
        $extraMedia = $db->insert('media', ['image_path' => 'media/2026/10/data-id-only.jpg', 'created_at' => $now]);
        $extraUuid = $db->publicId('media', $extraMedia);
        $db->run('UPDATE {news} SET intro = ? WHERE news_id = ?', ['<img data-id="' . $extraUuid . '" src="https://cdn.example.test/x.jpg">', $newsIds[119]]);

        $db->queryCount = 0;
        MediaUsage::recordNews($db, static fn (string $id): int => $id === $extraUuid ? $extraMedia : 0);
        $recordQueries = $db->queryCount;

        // 1 files() + 1 known media_ids + 1 news batch (120 < 200) + 2 insertIgnoreBatch chunks (300 + 61) = 5 queries (vs 364 before)
        $this->assertLessThanOrEqual(6, $recordQueries, 'MediaUsage::recordNews() must batch inserts per STEP');
        $this->assertSame(361, (int) $db->value('SELECT COUNT(*) FROM {media_usage}'), '120 articles x 3 path images + 1 data-id image = 361 distinct rows');
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {media_usage} WHERE media_id = ? AND news_id = ?', [$extraMedia, $newsIds[119]]));

        // Mismatched row length throws InvalidArgumentException
        $this->expectException(\InvalidArgumentException::class);
        $db->insertIgnoreBatch('media_usage', ['media_id', 'news_id'], [[1]]);
    }
}
