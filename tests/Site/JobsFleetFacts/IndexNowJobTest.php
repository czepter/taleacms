<?php

declare(strict_types=1);

namespace Talea\Tests\Site\JobsFleetFacts;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * Instant indexing (Core\IndexNow, docs/specs/indexnow.md) against the fake receiver tools/fake/indexnow.php: the first run only records,
 * and after that publishing, changing, hiding and trashing (through the real MCP code), a scheduled page, a news item and a collection item
 * are reported by the job; a draft is not; the cooldown, the failures and the waits, switching off, the refusals and another host.
 */
#[Group('site')]
final class IndexNowJobTest extends SiteTestCase
{
    use Helpers;

    private static int $seen = 0;

    private function receiver(): string
    {
        return 'http://127.0.0.1:' . $this->site()->port('fake');
    }

    /** The requests the receiver got since the last call. @return list<array{body: array<string, mixed>, agent: string, type: string}> */
    private function requests(): array
    {
        $lines = array_values(array_filter(explode("\n", $this->site()->fakeLog('indexnow'))));
        $new = array_map(fn (string $l): array => json_decode($l, true), array_slice($lines, self::$seen));
        self::$seen = count($lines);

        return $new;
    }

    /** Runs the job now (the way cron does) and returns [the requests it made, what /tasks printed]. @return array{0: list<array<string, mixed>>, 1: string} */
    private function job(): array
    {
        $this->site()->exec("DELETE FROM tl_jobs WHERE name = 'indexnow'");
        $output = $this->site()->runTasks();

        return [$this->requests(), $output];
    }

    /** The same through the container's cron (docker.php cron), which maintenance mode does not stop as it stops /tasks. @return array{0: list<array<string, mixed>>, 1: string} */
    private function jobByCron(): array
    {
        $this->site()->exec("DELETE FROM tl_jobs WHERE name = 'indexnow'");
        $output = $this->site()->cli(['system/docker.php', 'cron']);

        return [$this->requests(), $output];
    }

    /** The addresses of the one request the job made. @return list<string> */
    private function sent(): array
    {
        [$requests] = $this->job();
        $this->assertLessThanOrEqual(1, count($requests), 'one request at most');

        return $requests === [] ? [] : $requests[0]['body']['urlList'];
    }

    /** Moves the time of every report back, past the cooldown of ten minutes. */
    private function ageReports(): void
    {
        $this->site()->exec('UPDATE tl_indexnow_urls SET sent_at = ? WHERE sent_at IS NOT NULL', [date('Y-m-d H:i:s', time() - 86400)]); // a day: the site's time zone is not the test's
    }

    private function inTable(string $path): int
    {
        return (int) $this->site()->value('SELECT COUNT(*) FROM tl_indexnow_urls WHERE address = ?', [$this->site()->base . $path]);
    }

    private function publicPage(string $slug, string $title = 'Indexed'): void
    {
        $this->site()->mcp('create_page', ['title' => $title, 'slug' => $slug, 'visible' => true, 'in_menu' => false, 'content' => '<p>Public.</p>']);
    }

    private function pageId(string $slug): string
    {
        return $this->site()->publicId('pages', (int) $this->site()->value('SELECT page_id FROM tl_pages WHERE slug = ?', [$slug]));
    }

    public function testTheFirstRunOnlyRecordsWhatIsOnlineAndSendsNothing(): void
    {
        $site = $this->site();
        $site->setting('indexnow', '1');
        $site->setting('indexnow_test_url', $this->receiver());
        [$requests, $output] = $this->job();

        $this->assertSame([], $requests, 'nothing is reported on the first run');
        $this->assertStringContainsString('indexnow: recorded', $output);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $site->settingValue('indexnow_key'), 'the job made the key');
        $total = (int) $site->value('SELECT COUNT(*) FROM tl_indexnow_urls');
        $this->assertGreaterThan(0, $total);
        $this->assertSame($total, (int) $site->value('SELECT COUNT(*) FROM tl_indexnow_urls WHERE sent_at IS NULL'), 'recorded as known, never sent');
        $this->assertSame(1, $this->inTable('/'), 'the home page is among them');
        $this->assertStringContainsString('indexnow: nothing to report', $this->job()[1], 'and the next run has nothing to say');
    }

    public function testAPublishedPageIsReportedAndADraftIsNot(): void
    {
        $site = $this->site();
        $this->publicPage('fresh');
        $site->mcp('create_page', ['title' => 'Quiet', 'slug' => 'quiet', 'visible' => false, 'in_menu' => false, 'content' => '<p>Draft.</p>']);
        $site->mcp('save_build', ['id' => $this->pageId('quiet'), 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [['type' => 'heading', 'content' => ['text' => 'Draft']]]]]]]);
        [$requests] = $this->job();

        $this->assertCount(1, $requests);
        $this->assertSame([$site->base . '/fresh'], $requests[0]['body']['urlList'], 'the published page, not the hidden one with a draft build');
        $body = $requests[0]['body'];
        $this->assertSame(['127.0.0.1', $site->settingValue('indexnow_key'), $site->base . '/' . $site->settingValue('indexnow_key') . '.txt'], [$body['host'], $body['key'], $body['keyLocation']]);
        $this->assertStringStartsWith('Talea/', $requests[0]['agent']);
        $this->assertStringContainsString('application/json', $requests[0]['type']);
        $this->assertNotNull($site->value('SELECT sent_at FROM tl_indexnow_urls WHERE address = ?', [$site->base . '/fresh']), 'recorded with the time it was sent');
        $this->assertSame([], $this->sent(), 'a second run has nothing to report');
    }

    public function testAPublishedBuildOfAHiddenPageGoesOutWhenItBecomesPublic(): void
    {
        $site = $this->site();
        $site->mcp('save_build', ['id' => $this->pageId('quiet'), 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [['type' => 'heading', 'content' => ['text' => 'Now']]]]]]]);
        $this->assertSame([], $this->sent(), 'a hidden page stays out whatever is published into it');
        $site->mcp('update_page', ['id' => $this->pageId('quiet'), 'visible' => true]);
        $this->assertSame([$site->base . '/quiet'], $this->sent());
    }

    public function testAChangeWaitsForTheCooldownAndGoesOutWithItsLatestState(): void
    {
        $site = $this->site();
        sleep(1); // the change date is in whole seconds
        $site->mcp('update_page', ['id' => $this->pageId('fresh'), 'content' => '<p>Second text.</p>']);
        $this->assertSame([], $this->sent(), 'the page was reported a moment ago: it waits');
        $this->assertSame([], $this->sent(), 'and keeps waiting');
        $this->ageReports();
        $this->assertSame([$site->base . '/fresh'], $this->sent(), 'ten minutes later it goes out once');
        $this->assertSame([], $this->sent());
    }

    public function testAMovedHiddenAndTrashedPageIsReportedGone(): void
    {
        $site = $this->site();
        $this->publicPage('to-move');
        $this->publicPage('to-hide');
        $this->publicPage('to-trash');
        $this->assertCount(3, $this->sent());
        $this->ageReports();

        $site->mcp('update_page', ['id' => $this->pageId('to-move'), 'slug' => 'moved']);
        $site->mcp('update_page', ['id' => $this->pageId('to-hide'), 'visible' => false]);
        $site->mcp('trash_page', ['id' => $this->pageId('to-trash')]);
        $sent = $this->sent();
        sort($sent);
        $this->assertSame([$site->base . '/moved', $site->base . '/to-hide', $site->base . '/to-move', $site->base . '/to-trash'], $sent, 'the new address, and the three that are gone');
        $this->assertSame([1, 0, 0, 0], [$this->inTable('/moved'), $this->inTable('/to-move'), $this->inTable('/to-hide'), $this->inTable('/to-trash')], 'a gone address is reported once and forgotten');
    }

    public function testNewsAndCollectionItemsAndScheduledPagesAreReported(): void
    {
        $site = $this->site();
        $site->mcpResult('create_news', ['title' => 'Indexed news', 'content' => '<p>News.</p>', 'category' => 'News', 'publish' => true]);
        $site->mcp('create_collection', ['name' => 'Crew', 'fields' => [['label' => 'Role', 'type' => 'text']], 'item_pages' => true]);
        $site->mcp('save_collection_item', ['collection' => 'crew', 'name' => 'Ann Item', 'values' => ['role' => 'Lead'], 'visible' => true]);
        $site->mcp('create_page', ['title' => 'Scheduled', 'slug' => 'scheduled', 'visible' => false, 'in_menu' => false, 'content' => '<p>Soon.</p>']);
        $site->exec("UPDATE tl_pages SET publish_at = '2020-01-01 00:00:00' WHERE slug = 'scheduled'");
        $sent = implode(' ', $this->sent());

        $this->assertStringContainsString($site->base . '/news/indexed-news', $sent, 'a news item');
        $this->assertStringContainsString($site->base . '/crew/ann-item', $sent, 'a collection item');
        $this->assertStringContainsString($site->base . '/scheduled', $sent, 'a page whose time came: the notifications job published it just before');
        $this->ageReports();
        $site->mcp('delete_collection_item', ['collection' => 'crew', 'id' => $site->publicId('collection_items', (int) $site->value("SELECT item_id FROM tl_collection_items WHERE slug = 'ann-item'"))]);
        $this->assertSame([$site->base . '/crew/ann-item'], $this->sent(), 'a deleted item is reported gone');
    }

    public function testTheSitemapKeepsItsOrderAndTheHomePageGetsADate(): void
    {
        $site = $this->site();
        $home = $site->publicId('pages', (int) $site->settingValue('home_page'));
        $before = $site->client()->get('/sitemap.xml')->body;
        $this->assertMatchesRegularExpression('#<url><loc>' . preg_quote($site->base, '#') . '/</loc><priority>1\.0</priority></url>#', $before, 'a home page that was never saved has no date');
        $site->mcp('update_page', ['id' => $home, 'title' => 'Welcome home']);
        $after = $site->client()->get('/sitemap.xml')->body;
        $this->assertMatchesRegularExpression('#<url><loc>' . preg_quote($site->base, '#') . '/</loc><lastmod>[^<]+</lastmod><priority>1\.0</priority></url>#', $after, 'a saved home page has its date');
        $this->assertStringStartsWith('<?xml version="1.0" encoding="utf-8"?>' . "\n" . '<urlset', $after);
        $this->assertSame(1, preg_match_all('#<loc>[^<]+/fresh</loc><lastmod>[^<]+</lastmod><priority>0\.8</priority>#', $after), 'a page keeps its date and priority');
        $this->ageReports();
        $this->assertContains($site->base . '/', $this->sent(), 'a changed home page is noticed');
    }

    public function testAFailureKeepsTheTableAndTheJobWaits(): void
    {
        $site = $this->site();
        $flag = sys_get_temp_dir() . '/talea-fake-' . $site->port('fake') . '-indexnow-status';
        $retry = sys_get_temp_dir() . '/talea-fake-' . $site->port('fake') . '-indexnow-retry-after';
        $this->publicPage('later');
        file_put_contents($flag, '429');
        file_put_contents($retry, '1200');
        [$requests, $output] = $this->job();
        $this->assertCount(1, $requests);
        $this->assertStringContainsString('failed: HTTP 429', $output);
        $this->assertSame(0, $this->inTable('/later'), 'nothing is recorded: it goes out with the next successful run');
        $state = $this->state();
        $this->assertSame([429, 1], [$state['status'], $state['failures']]);
        $this->assertEqualsWithDelta(time() + 1200, $state['wait'], 30, 'the wait is the Retry-After');
        $this->assertStringNotContainsString('<b>', $state['error'], 'the receiver\'s text is plain text');
        $this->assertStringContainsString('refused on purpose', $state['error']);

        [$requests, $output] = $this->job();
        $this->assertSame([], $requests, 'while it waits nothing is sent');
        $this->assertStringContainsString('indexnow: waits until', $output);

        unlink($retry);
        file_put_contents($flag, '403');
        $waits = [];
        for ($failure = 2; $failure <= 4; $failure++) {
            $this->clearWait();
            $this->assertCount(1, $this->job()[0]);
            $state = $this->state();
            $waits[] = [$state['failures'], round(($state['wait'] - time()) / 60)];
        }
        $this->assertSame([[2, 60.0], [3, 360.0], [4, 1440.0]], $waits, 'one hour, six hours, a day');
        $this->assertSame(1, (int) $site->value("SELECT COUNT(*) FROM tl_events WHERE type = 'indexnow.failed'"), 'the third failure in a row is an event, once');

        unlink($flag);
        $this->clearWait();
        $this->assertContains($site->base . '/later', $this->sent(), 'when the receiver is back the page goes out');
        $this->assertSame([0, 0, ''], [$this->state()['failures'], $this->state()['wait'], $this->state()['error']]);
        $this->assertSame(1, $this->inTable('/later'));
    }

    public function testSwitchedOffTheTableIsEmptiedAndSwitchingOnStartsAfresh(): void
    {
        $site = $this->site();
        $site->setting('indexnow', '0');
        $this->assertStringContainsString('indexnow: off', $this->job()[1]);
        $this->assertSame([0, ''], [(int) $site->value('SELECT COUNT(*) FROM tl_indexnow_urls'), $site->settingValue('indexnow_state')]);
        $this->publicPage('while-off');
        $site->setting('indexnow', '1');
        [$requests, $output] = $this->job();
        $this->assertSame([], $requests, 'what changed while it was off is not reported: the sitemap covers it');
        $this->assertStringContainsString('indexnow: recorded', $output);
        $this->assertSame(1, $this->inTable('/while-off'));
    }

    public function testNothingIsSentWhereTheEnginesCannotCome(): void
    {
        $site = $this->site();
        $this->publicPage('held-back');
        $overview = fn (): string => $this->assertPage('/admin.php?module=seo', 200)->body;
        foreach ([
            ['indexing', '0', '1', 'Indexing of the site is turned off in Settings.'],
            ['maintenance', '1', '0', 'The site is in maintenance mode.'],
        ] as [$setting, $value, $normal, $line]) {
            $site->setting($setting, $value);
            [$requests, $output] = $this->jobByCron();
            $this->assertSame([], $requests, $setting);
            $this->assertStringContainsString('indexnow: waits: ' . $line, $output);
            $this->assertStringContainsString($line, $overview(), 'the card says why');
            $this->assertStringContainsString($line, $this->assertPage('/admin.php?module=status', 200)->body, 'and System status');
            $this->assertSame(0, $this->inTable('/held-back'), 'the table stays as it is');
            $site->setting($setting, $normal);
        }
        $site->setting('indexnow_test_url', '');
        [$requests, $output] = $this->jobByCron();
        $this->assertSame([], $requests, 'a local address cannot be reached by a search engine');
        $this->assertStringContainsString('The site address is local', $output);
        $site->setting('indexnow_test_url', $this->receiver());
        $this->assertContains($site->base . '/held-back', $this->sent(), 'afterwards the change is reported');
    }

    public function testTheCardAndSystemStatusShowTheState(): void
    {
        $site = $this->site();
        $site->setting('indexnow_state', '');
        $this->assertPage('/admin.php?module=seo', 200, 'Nothing reported yet. What is already online counts as known; changes from now on are reported.');
        $this->assertPage('/admin.php?module=status', 200, ['Instant indexing', 'Nothing reported yet']);
        $site->setting('indexnow_state', (string) json_encode(['at' => time(), 'count' => 7, 'status' => 200, 'error' => '', 'failures' => 0, 'wait' => 0]));
        $this->assertPage('/admin.php?module=seo', 200, '(addresses: 7)');
        $site->setting('indexnow_state', (string) json_encode(['at' => time(), 'count' => 7, 'status' => 403, 'error' => 'HTTP 403: <script>x</script>', 'failures' => 1, 'wait' => time() + 900]));
        $body = $this->assertPage('/admin.php?module=seo', 200, 'The last report failed: HTTP 403')->body;
        $this->assertStringNotContainsString('<script>x', $body, 'the receiver\'s text is escaped');
        $site->setting('indexnow', '0');
        $this->assertPageLacks('/admin.php?module=seo', 'Last report:');
        $this->assertPageLacks('/admin.php?module=status', 'Instant indexing');
        $site->setting('indexnow', '1');
    }

    public function testAnotherHostIsReportedAfreshAlsoAfterAFailedRequest(): void
    {
        $site = $this->site();
        $site->setting('indexnow_state', '');
        $total = (int) $site->value('SELECT COUNT(*) FROM tl_indexnow_urls');
        $flag = sys_get_temp_dir() . '/talea-fake-' . $site->port('fake') . '-indexnow-status';
        $site->setting('site_url', 'https://shop.example');

        file_put_contents($flag, '429');
        [$requests] = $this->jobByCron(); // the site answers to the new host only: the container's cron reads the address from the setting
        $this->assertCount(1, $requests, 'the request went out and was refused');
        $this->assertSame($total, (int) $site->value('SELECT COUNT(*) FROM tl_indexnow_urls'), 'the table is as it was: the old host stays until the new one is reported');
        $this->assertSame(0, (int) $site->value('SELECT COUNT(*) FROM tl_indexnow_urls WHERE address LIKE ?', ['https://shop.example%']));

        unlink($flag);
        $this->clearWait();
        [$requests, $output] = $this->jobByCron();
        $this->assertCount(1, $requests, $output);
        $request = $requests[0];
        $this->assertSame('shop.example', $request['body']['host']);
        $this->assertSame('https://shop.example/' . $site->settingValue('indexnow_key') . '.txt', $request['body']['keyLocation']);
        $this->assertCount($total, $request['body']['urlList'], 'every address is new under the new host, in one request');
        $this->assertStringStartsWith('https://shop.example/', $request['body']['urlList'][0]);
        $this->assertSame([0, $total], [(int) $site->value('SELECT COUNT(*) FROM tl_indexnow_urls WHERE address LIKE ?', [$site->base . '%']), (int) $site->value('SELECT COUNT(*) FROM tl_indexnow_urls')], 'the old host is forgotten with the report, never reported');
        $site->setting('site_url', $site->base);
    }

    public function testNothingIsReportedWithoutASiteAddress(): void
    {
        $site = $this->site();
        $site->setting('site_url', '');
        [$requests, $output] = $this->jobByCron();
        $this->assertSame([], $requests, 'the Host header of a visitor never decides which addresses are reported');
        $this->assertStringContainsString('indexnow: waits: The site address is not set in Settings.', $output);
        $site->setting('site_url', $site->base . '/sub');
        $this->assertStringContainsString('The site address is not set in Settings.', $this->jobByCron()[1], 'an address the origin cannot be made of');
        $site->setting('site_url', $site->base);
        $this->assertStringContainsString('indexnow: reported', $this->job()[1], 'with the address set the job works again (everything is new under the old host again)');
    }

    private function clearWait(): void
    {
        $state = $this->state();
        $this->site()->setting('indexnow_state', (string) json_encode(['wait' => 0] + $state));
    }

    /** @return array{at: int, count: int, status: int, error: string, failures: int, wait: int} */
    private function state(): array
    {
        return array_replace(['at' => 0, 'count' => 0, 'status' => 0, 'error' => '', 'failures' => 0, 'wait' => 0], (array) json_decode($this->site()->settingValue('indexnow_state'), true));
    }
}
