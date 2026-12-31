<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionMethod;
use ReflectionProperty;
use Talea\Admin\Kernel as AdminKernel;
use Talea\Admin\Modules\Newsletters as NewslettersModule;
use Talea\Builder\Presets;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Calendar;
use Talea\Core\MailingAudience;
use Talea\Core\Notices;
use Talea\Core\Request;
use Talea\Core\ReservationAreas;
use Talea\Core\ReservationDay;
use Talea\Core\Settings;
use Talea\Core\Suppression;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Verifies correctness and bounded DB query / payload budgets for:
 * - MailingAudience::kept() and MailingAudience::countsByAudience()
 * - Admin\Modules\Newsletters::form() batch chosen news loading & audience counts
 * - ReservationDay::summary() single-query aggregation across active and inactive areas
 * - Notices::run() and Calendar::run() reading collection metadata without build blobs
 */
#[CoversClass(MailingAudience::class)]
#[CoversClass(NewslettersModule::class)]
#[CoversClass(ReservationDay::class)]
#[CoversClass(Notices::class)]
#[CoversClass(Calendar::class)]
final class MailingAudienceAndReservationDayTest extends DatabaseTestCase
{
    private function app(): App
    {
        $app = new App(
            ['db' => $this->dbConfig()],
            new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin.php', 'HTTP_HOST' => 'test.example', 'SCRIPT_NAME' => '/admin.php']),
            null,
            $this->db(),
        );
        (new ReflectionProperty($app->session, 'started'))->setValue($app->session, true);
        $_SESSION['csrf'] = 'test-csrf';

        return $app;
    }

    private function addSubscriber(string $email, string $language = '', int $status = 1): int
    {
        $now = date('Y-m-d H:i:s');

        return $this->db()->insert('subscribers', [
            'email' => $email,
            'status' => $status,
            'language' => $language,
            'token' => bin2hex(random_bytes(16)),
            'created_at' => $now,
            'confirmed_at' => $status === 1 ? $now : null,
        ]);
    }

    /**
     * Counts fetched payload bytes on MySQL and SQLite (null on PostgreSQL where PgStatement is used).
     *
     * @template T
     * @param callable(): T $fn
     * @return array{0: T, 1: ?int}
     */
    private function measureBytes(callable $fn): array
    {
        if ($this->isPostgres()) {
            return [$fn(), null];
        }
        $pdo = $this->db()->pdo();
        $stmtClass = new class extends PDOStatement {
            public static int $bytes = 0;

            public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
            {
                $row = parent::fetch($mode, $cursorOrientation, $cursorOffset);
                if (is_array($row)) {
                    foreach ($row as $v) {
                        if (is_scalar($v)) {
                            self::$bytes += strlen((string) $v);
                        }
                    }
                }

                return $row;
            }

            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
            {
                $rows = parent::fetchAll($mode, ...$args);
                foreach ($rows as $row) {
                    if (is_array($row)) {
                        foreach ($row as $v) {
                            if (is_scalar($v)) {
                                self::$bytes += strlen((string) $v);
                            }
                        }
                    } elseif (is_scalar($row)) {
                        self::$bytes += strlen((string) $row);
                    }
                }

                return $rows;
            }

            public function fetchColumn(int $column = 0): mixed
            {
                $val = parent::fetchColumn($column);
                if (is_scalar($val)) {
                    self::$bytes += strlen((string) $val);
                }

                return $val;
            }
        };
        $stmtClass::$bytes = 0;
        $prev = $pdo->getAttribute(PDO::ATTR_STATEMENT_CLASS);
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [$stmtClass::class]);
        try {
            $result = $fn();

            return [$result, $stmtClass::$bytes];
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, is_array($prev) ? $prev : [PDOStatement::class]);
        }
    }

    public function testMailingAudienceCountsByAudienceMatchesCountAcrossAllEdgeCases(): void
    {
        $db = $this->db();
        $s = new Settings($db);
        $s->set('site_language', 'en');
        $s->set('additional_languages', 'de,fr');
        $s->set('extensions', 'news,newsletter_signup,languages');

        // Default language (stored as '')
        $this->addSubscriber('default1@example.test', '');
        $this->addSubscriber('default2@example.test', '');
        // Explicit default code 'en' (matches 'all', NOT default audience 'en' which queries language = '')
        $this->addSubscriber('explicit-default@example.test', 'en');
        // Additional languages
        $this->addSubscriber('de1@example.test', 'de');
        $this->addSubscriber('de2@example.test', 'de');
        $this->addSubscriber('fr1@example.test', 'fr');
        // Unknown language (matches 'all' only)
        $this->addSubscriber('unknown@example.test', 'es');
        // Literal 'all' in language column must never double-count the 'all' bucket
        $this->addSubscriber('literal-all@example.test', 'all');
        // Unconfirmed subscriber (excluded everywhere)
        $this->addSubscriber('pending@example.test', '', 0);

        // Warm settings cache as in a real request
        $s->get('site_language');

        // Empty suppression list: 2 queries total (1 suppressions + 1 subscribers)
        $db->queryCount = 0;
        $emptyCounts = MailingAudience::countsByAudience($db, $s);
        $this->assertSame(2, $db->queryCount, 'countsByAudience() with no suppressions must run 2 queries');
        $this->assertSame(['all' => 8, 'en' => 2, 'de' => 2, 'fr' => 1], $emptyCounts);

        // Add suppressed subscribers across all 3 reasons (including one address with two reasons)
        $this->addSubscriber('erased@example.test', '');
        $this->addSubscriber('unsub@example.test', 'de');
        $this->addSubscriber('bounced@example.test', 'fr');
        $this->addSubscriber('both@example.test', 'de');
        Suppression::add($db, 'erased@example.test', Suppression::ERASED);
        Suppression::add($db, 'unsub@example.test', Suppression::UNSUBSCRIBED);
        Suppression::add($db, 'bounced@example.test', Suppression::BOUNCED);
        Suppression::add($db, 'both@example.test', Suppression::UNSUBSCRIBED);
        Suppression::add($db, 'both@example.test', Suppression::BOUNCED);

        // kept() runs 1 query and returns all distinct suppressed fingerprints across all 3 reasons
        $db->queryCount = 0;
        $kept = MailingAudience::kept($db);
        $this->assertSame(1, $db->queryCount, 'kept() must run a single query');
        $this->assertCount(4, $kept);

        // countsByAudience() runs 3 queries (1 suppressions + 1 settings key lookup + 1 subscribers)
        $db->queryCount = 0;
        $batched = MailingAudience::countsByAudience($db, $s);
        $this->assertSame(3, $db->queryCount, 'countsByAudience() with suppressions must run 3 queries regardless of language count');

        // Exact parity with MailingAudience::count() for every allowed audience
        $expected = [];
        foreach (MailingAudience::allowed($s) as $audience) {
            $expected[$audience] = MailingAudience::count($db, $s, $audience)['mailable'];
        }
        $this->assertSame($expected, $batched);
        $this->assertSame(['all' => 8, 'en' => 2, 'de' => 2, 'fr' => 1], $batched);

        // Single-language site parity: only 'all' key returned
        $s->set('additional_languages', '');
        $singleCounts = MailingAudience::countsByAudience($db, $s);
        $this->assertSame(['all' => MailingAudience::count($db, $s, MailingAudience::ALL)['mailable']], $singleCounts);
        $this->assertSame(['all' => 8], $singleCounts);
    }

    public function testNewslettersFormPreservesChosenNewsOrderInOneQuery(): void
    {
        $db = $this->db();
        $app = $this->app();
        $s = $app->settings();
        $s->set('site_language', 'en');
        $s->set('additional_languages', 'de,fr');
        $s->set('extensions', 'news,newsletter_signup,languages');
        $s->set('mail_mode', 'smtp');
        $s->set('smtp_host', '127.0.0.1');
        $s->set('company_name', 'Example Co');
        $s->set('company_street', 'Main 1');
        $s->set('company_city', 'Berlin');
        $s->set('tasks_last_run', (string) time());

        $adminId = $db->insert('users', ['username' => 'editor', 'password' => 'x', 'name' => 'Editor', 'email' => 'editor@example.test', 'role' => 2]);
        (new ReflectionProperty(Auth::class, 'user'))->setValue($app->auth(), $db->one('SELECT * FROM {users} WHERE user_id = ?', [$adminId]));

        $this->addSubscriber('a@example.test', '');
        $this->addSubscriber('b@example.test', 'de');
        $this->addSubscriber('c@example.test', 'fr');
        Suppression::add($db, 'c@example.test', Suppression::BOUNCED);

        $catId = $db->insert('categories', ['name' => 'News', 'slug' => 'news', 'description' => '', 'language' => '']);
        $ids = [];
        for ($i = 1; $i <= 10; $i++) {
            $ids[$i] = $db->insert('news', [
                'title' => sprintf('Article %02d', $i),
                'slug' => 'article-' . $i,
                'intro' => 'Intro ' . $i,
                'text' => 'Body ' . $i,
                'image' => '',
                'category_id' => $catId,
                'visible' => $i !== 4, // Article 04 is unpublished
                'language' => '',
                'published_at' => date('Y-m-d H:i:s', time() - (11 - $i) * 3600),
                'deleted_at' => $i === 6 ? date('Y-m-d H:i:s') : null, // Article 06 is soft-deleted
            ]);
        }

        // Custom order with 8 chosen IDs (including unpublished #4, deleted #6, and duplicate #9)
        $chosenOrder = [$ids[9], $ids[2], $ids[4], $ids[7], $ids[1], $ids[6], $ids[10], $ids[3], $ids[9]];
        $now = date('Y-m-d H:i:s');
        $newsletterId = $db->insert('newsletters', [
            'subject' => 'Custom order test',
            'intro' => 'Hello',
            'status' => 'draft',
            'audience' => 'all',
            'news_mode' => 'chosen',
            'news_ids' => implode(',', $chosenOrder),
            'created' => $now,
            'changed' => $now,
        ]);
        $newsletterRow = (array) $db->one('SELECT * FROM {newsletters} WHERE id = ?', [$newsletterId]);

        $kernel = new AdminKernel($app);
        $module = new NewslettersModule($kernel);
        $formMethod = new ReflectionMethod(NewslettersModule::class, 'form');

        // Warm settings, auth, and admin chrome caches as in a real request
        $app->auth()->canPublish();
        $s->get('site_name');
        $formMethod->invoke($module, ['news_ids' => ''] + $newsletterRow);

        $db->queryCount = 0;
        $response = $formMethod->invoke($module, $newsletterRow);
        $queriesWithChosen = $db->queryCount;

        // 1 recent news + 1 batch chosen news + 3 countsByAudience (suppressions, settings key, subscribers) = 5 queries
        $this->assertSame(5, $queriesWithChosen, 'Newsletters::form() with 8 chosen articles and 3 languages must run 5 queries total');

        $html = $response->body;
        // Extract the rendered order of chosen + remaining article titles from the checkbox list
        $expectedFirstSeven = ['Article 09', 'Article 02', 'Article 04', 'Article 07', 'Article 01', 'Article 10', 'Article 03'];
        $positions = [];
        foreach ($expectedFirstSeven as $title) {
            $pos = strpos($html, $title);
            $this->assertNotFalse($pos, $title . ' must be rendered in the form');
            $positions[] = $pos;
        }
        $sortedPositions = $positions;
        sort($sortedPositions);
        $this->assertSame($sortedPositions, $positions, 'chosen news items must appear in the exact user-chosen order');
        $this->assertStringNotContainsString('Article 06', $html, 'deleted news item must not appear');

        // Empty news_ids must skip the chosen-news query altogether (4 queries instead of 5)
        $emptyRow = ['news_ids' => ''] + $newsletterRow;
        $db->queryCount = 0;
        $formMethod->invoke($module, $emptyRow);
        $this->assertSame(4, $db->queryCount, 'Newsletters::form() with empty news_ids must skip the chosen-news query');
    }

    public function testReservationDaySummaryIncludesInactiveAreaWithOnlyCancelledReservationInOneQuery(): void
    {
        $db = $this->db();
        $app = $this->app();
        $s = $app->settings();
        $s->set('extensions', 'reservations');

        $day = '2030-06-20';
        $now = new \DateTimeImmutable('2030-06-15 12:00:00');
        $created = '2030-06-15 10:00:00';
        $hours = [1 => '17:00-23:00', 2 => '17:00-23:00', 3 => '17:00-23:00', 4 => '17:00-23:00', 5 => '17:00-23:00', 6 => '17:00-23:00', 7 => '17:00-23:00'];

        $makeArea = static function (string $name, bool $active, int $capacity = 30) use ($app, $hours): array {
            $res = ReservationAreas::saveArea($app, [
                'name' => $name,
                'active' => $active,
                'capacity' => $capacity,
                'duration_min' => 60,
                'min_party' => 1,
                'horizon_days' => 365,
                'hours' => $hours,
            ]);

            return $res['area'];
        };

        // 6 areas: 3 active + 3 inactive
        $activeMain = $makeArea('A1 Main', true, 40);
        $activePatio = $makeArea('A2 Patio', true, 20);
        $activeBar = $makeArea('A3 Bar', true, 12);
        $inactiveCancelledOnly = $makeArea('A4 Old Room', false, 24);
        $inactiveDeclinedOnly = $makeArea('A5 Annex', false, 16);
        $inactiveEmpty = $makeArea('A6 Closed Loft', false, 18);

        $insertRes = static function (int $areaId, string $start, string $end, int $party, string $status, ?string $holdUntil = null) use ($db, $created): void {
            $db->insert('reservations', [
                'area_id' => $areaId,
                'starts_at' => $start,
                'ends_at' => $end,
                'party_size' => $party,
                'name' => 'Guest ' . $status,
                'email' => 'guest@example.test',
                'status' => $status,
                'hold_until' => $holdUntil,
                'token_hash' => hash('sha256', bin2hex(random_bytes(8))),
                'created_at' => $created,
            ]);
        };

        // Active Main: 2 overlapping confirmed (4 + 6 = 10 peak), 1 still-held pending at 20:00 (5), 1 expired pending (8, ignored), 1 cancelled (3, ignored)
        $insertRes((int) $activeMain['id'], "$day 18:00:00", "$day 19:00:00", 4, 'confirmed');
        $insertRes((int) $activeMain['id'], "$day 18:30:00", "$day 19:30:00", 6, 'done');
        $insertRes((int) $activeMain['id'], "$day 20:00:00", "$day 21:00:00", 5, 'pending', '2030-06-17 12:00:00');
        $insertRes((int) $activeMain['id'], "$day 18:00:00", "$day 19:00:00", 8, 'pending', '2030-06-14 12:00:00');
        $insertRes((int) $activeMain['id'], "$day 18:00:00", "$day 19:00:00", 3, 'cancelled');

        // Active Patio: 1 confirmed (4)
        $insertRes((int) $activePatio['id'], "$day 19:00:00", "$day 20:00:00", 4, 'confirmed');

        // Active Bar: no reservations (still included because active)
        // Inactive Old Room: ONLY a cancelled reservation on $day -> MUST appear with 0 active/guests/taken
        $insertRes((int) $inactiveCancelledOnly['id'], "$day 19:00:00", "$day 20:00:00", 6, 'cancelled');

        // Inactive Annex: ONLY a declined + a no_show reservation on $day -> MUST appear with 0 active/guests/taken
        $insertRes((int) $inactiveDeclinedOnly['id'], "$day 19:00:00", "$day 20:00:00", 4, 'declined');
        $insertRes((int) $inactiveDeclinedOnly['id'], "$day 20:00:00", "$day 21:00:00", 2, 'no_show');

        // Inactive Closed Loft: reservation on a DIFFERENT day only -> MUST NOT appear on $day
        $insertRes((int) $inactiveEmpty['id'], '2030-06-21 19:00:00', '2030-06-21 20:00:00', 4, 'confirmed');

        $db->queryCount = 0;
        $summary = ReservationDay::summary($db, $day, null, $now);
        $this->assertSame(2, $db->queryCount, 'summary() across 6 areas must run 2 queries total (1 areas + 1 reservations)');

        $byName = array_column($summary, null, 'name');
        $this->assertSame(['A1 Main', 'A2 Patio', 'A3 Bar', 'A4 Old Room', 'A5 Annex'], array_column($summary, 'name'));
        $this->assertArrayNotHasKey('A6 Closed Loft', $byName, 'inactive area without reservations on the day is excluded');

        $this->assertSame(['reservations' => 3, 'guests' => 15, 'taken' => 10], [
            'reservations' => $byName['A1 Main']['reservations'],
            'guests' => $byName['A1 Main']['guests'],
            'taken' => $byName['A1 Main']['taken'],
        ]);
        $this->assertSame(['reservations' => 1, 'guests' => 4, 'taken' => 4], [
            'reservations' => $byName['A2 Patio']['reservations'],
            'guests' => $byName['A2 Patio']['guests'],
            'taken' => $byName['A2 Patio']['taken'],
        ]);
        $this->assertSame(['reservations' => 0, 'guests' => 0, 'taken' => 0], [
            'reservations' => $byName['A3 Bar']['reservations'],
            'guests' => $byName['A3 Bar']['guests'],
            'taken' => $byName['A3 Bar']['taken'],
        ]);
        $this->assertSame(['reservations' => 0, 'guests' => 0, 'taken' => 0], [
            'reservations' => $byName['A4 Old Room']['reservations'],
            'guests' => $byName['A4 Old Room']['guests'],
            'taken' => $byName['A4 Old Room']['taken'],
        ]);
        $this->assertSame(['reservations' => 0, 'guests' => 0, 'taken' => 0], [
            'reservations' => $byName['A5 Annex']['reservations'],
            'guests' => $byName['A5 Annex']['guests'],
            'taken' => $byName['A5 Annex']['taken'],
        ]);

        // Single-area filter on inactive area with only cancelled reservation
        $db->queryCount = 0;
        $single = ReservationDay::summary($db, $day, (string) $inactiveCancelledOnly['public_id'], $now);
        $this->assertSame(2, $db->queryCount);
        $this->assertCount(1, $single);
        $this->assertSame('A4 Old Room', $single[0]['name']);
        $this->assertSame(0, $single[0]['reservations']);

        // Unknown area filter skips the reservations query completely
        $db->queryCount = 0;
        $this->assertSame([], ReservationDay::summary($db, $day, '00000000-0000-4000-8000-000000000000', $now));
        $this->assertSame(1, $db->queryCount);
    }

    public function testNoticesAndCalendarRunUseCollectionMetaWithoutFetchingBuildBlobs(): void
    {
        $db = $this->db();
        $app = $this->app();
        $nowStr = date('Y-m-d H:i:s');
        $largeBlob = str_repeat('B', 90000);

        // Create a notices board collection and an events calendar collection, both with large build/build_draft blobs
        $noticePreset = Presets::get('notices');
        $eventPreset = Presets::get('events');
        $this->assertNotNull($noticePreset);
        $this->assertNotNull($eventPreset);

        $toFields = static fn (array $raw): string => (string) json_encode(array_map(
            static fn (array $f): array => ['key' => $f[0], 'label' => $f[1], 'type' => $f[2]],
            $raw,
        ));

        $noticeColId = $db->insert('collections', [
            'name' => 'Notice Board',
            'slug' => 'notices',
            'fields' => $toFields($noticePreset['fields']),
            'detail' => true,
            'admin_menu' => true,
            'hidden_redirect' => '',
            'preset' => 'notices',
            'build' => $largeBlob,
            'build_draft' => $largeBlob,
            'updated_at' => $nowStr,
        ]);
        $db->insert('collection_items', [
            'collection_id' => $noticeColId,
            'name' => 'Budget 2026',
            'slug' => 'budget-2026',
            'data' => json_encode(['posted' => date('Y-m-d', time() - 86400), 'taken_down' => date('Y-m-d', time() + 86400)]),
            'visible' => true,
            'language' => '',
            'created_at' => $nowStr,
            'updated_at' => $nowStr,
        ]);

        $eventColId = $db->insert('collections', [
            'name' => 'Events',
            'slug' => 'events',
            'fields' => $toFields($eventPreset['fields']),
            'detail' => true,
            'admin_menu' => true,
            'hidden_redirect' => '',
            'preset' => 'events',
            'build' => $largeBlob,
            'build_draft' => $largeBlob,
            'updated_at' => $nowStr,
        ]);
        $pastStart = date('Y-m-d H:i', time() - 3 * 86400);
        $pastEnd = date('Y-m-d H:i', time() - 3 * 86400 + 3600);
        $db->insert('collection_items', [
            'collection_id' => $eventColId,
            'name' => 'Weekly Meetup',
            'slug' => 'weekly-meetup',
            'data' => json_encode(['start' => $pastStart, 'end' => $pastEnd, 'repeat' => 'weekly', 'repeat_until' => '']),
            'visible' => true,
            'language' => '',
            'created_at' => $nowStr,
            'updated_at' => $nowStr,
        ]);

        [$noticeResult, $noticeBytes] = $this->measureBytes(fn (): string => Notices::run($app));
        $this->assertSame('posted 1, taken down 0', $noticeResult);
        if ($noticeBytes !== null) {
            $this->assertLessThan(20000, $noticeBytes, 'Notices::run() must not fetch collection build/build_draft blobs');
        }

        [$calendarResult, $calendarBytes] = $this->measureBytes(fn (): string => Calendar::run($app));
        $this->assertSame('moved 1', $calendarResult);
        if ($calendarBytes !== null) {
            $this->assertLessThan(20000, $calendarBytes, 'Calendar::run() must not fetch collection build/build_draft blobs');
        }
    }
}
