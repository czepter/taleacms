<?php

declare(strict_types=1);

namespace Talea\Tests\Site\JobsFleetFacts;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\ImportersBooking\BookingFixture;
use Talea\Tests\Site\LinksConnectors\FakeServices;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * A read that fails is never "nothing there": a table of exceptions that cannot be read must not delete the holidays on Google,
 * show a holiday as a normal open day, offer a time to book or be kept in the page cache.
 */
#[Group('site')]
final class UnreadableDataTest extends SiteTestCase
{
    use BookingFixture;
    use FakeServices;

    private const string CONNECTORS = '/admin.php?module=connectors';

    /** Runs the test code while a column has another name, so the queries on the table fail. */
    private function whileUnreadable(string $table, string $column, callable $test): void
    {
        $this->site()->exec("ALTER TABLE $table RENAME COLUMN $column TO {$column}_x");
        try {
            $test();
        } finally {
            $this->site()->exec("ALTER TABLE $table RENAME COLUMN {$column}_x TO $column");
        }
    }

    private function visit(string $path): Response
    {
        return $this->site()->client()->get($path);
    }

    private function assertNotStored(string $path, string $message): void
    {
        $this->assertArrayNotHasKey('x-cache', $this->visit($path)->headers, "$message: the page is not kept in the cache");
    }

    private function assertStored(string $path, string $message): Response
    {
        $this->site()->clearPageCache();
        $this->visit($path);
        $again = $this->visit($path);
        $this->assertArrayHasKey('x-cache', $again->headers, "$message: the page is cached");

        return $again;
    }

    private function errorLog(): string
    {
        return (string) @file_get_contents($this->site()->path('storage/log/errors.log'));
    }

    public function testNoExceptionsAndNoFactsIsAnOrdinaryPageThatIsCached(): void
    {
        $site = $this->site();
        foreach (['company_type' => 'LocalBusiness', 'company_hours' => 'Mo-Su 0-24', 'page_cache' => '1'] as $name => $value) {
            $site->setting($name, $value);
        }
        $site->mcp('create_page', ['title' => 'Hours', 'slug' => 'hours-test', 'visible' => true]);
        $page = (int) $site->value("SELECT page_id FROM tl_pages WHERE slug = 'hours-test'");
        $site->mcp('save_build', ['id' => $site->publicId('pages', $page), 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [
            ['type' => 'company_details', 'content' => ['detail' => 'hours']],
            ['type' => 'company_details', 'content' => ['detail' => 'open_now']],
            ['type' => 'heading', 'tag' => 'p', 'content' => ['text' => 'Now[{{hours.status}}] Today[{{hours.today}}] Motto[{{fact.motto}}] Things[{{count:things}}]']],
        ]]]]]);
        $plain = $this->assertStored('/hours-test', 'no exceptions, no facts');
        $this->assertStringContainsString('class="tl-hours"', $plain->body);
        $this->assertStringContainsString('Now[Open now, until 24:00]', $plain->body);
        $this->assertStringContainsString('"openingHoursSpecification"', $plain->body);
        $this->assertStringNotContainsString('tl-notice-hours', $plain->body);
    }

    #[Depends('testNoExceptionsAndNoFactsIsAnOrdinaryPageThatIsCached')]
    public function testUnreadableExceptionsSendNothingToGoogle(): void
    {
        $site = $this->site();
        $this->connectFake('google');
        $this->adminPost('/admin.php?module=connectors&action=save', ['service' => 'google', 'client_id' => 'test-client', 'secret' => '', 'config' => ['location' => 'accounts/100/locations/2001']], self::CONNECTORS);
        $queue = "SELECT CONCAT(attempts, '|', CASE WHEN next_attempt IS NULL THEN 0 ELSE 1 END, '|', CASE WHEN delivered_at IS NULL THEN 0 ELSE 1 END) FROM tl_connector_queue WHERE action = 'gbp.hours'";
        $pending = function () use ($site): void {
            $site->exec('DELETE FROM tl_connector_queue');
            $site->exec("INSERT INTO tl_connector_queue (action, payload, created_at, next_attempt) VALUES ('gbp.hours', '{}', NOW(), NOW())");
            @unlink($this->fakeLog('google-business.log'));
        };

        $this->whileUnreadable('tl_hours_exceptions', 'proposed', function () use ($site, $queue, $pending): void {
            $pending();
            $this->runJob('connectors');
            $this->assertSame('', $this->fakeLogContents('google-business.log'), 'nothing is sent to Google');
            $this->assertSame('1|1|0', $site->value($queue), 'the delivery waits for another try');
            $this->assertStringContainsString('could not be read', (string) $site->value("SELECT last_error FROM tl_connector_queue WHERE action = 'gbp.hours'"));
        });

        // repaired, the waiting delivery goes out: with no exception at all the empty list removes those on Google
        $site->exec("UPDATE tl_connector_queue SET next_attempt = NOW() WHERE action = 'gbp.hours'");
        $this->runJob('connectors');
        $this->assertStringContainsString('"specialHourPeriods":[]', $this->fakeLogContents('google-business.log'), 'a readable empty list is sent');
        $this->assertSame('2|0|1', $site->value($queue));
    }

    #[Depends('testUnreadableExceptionsSendNothingToGoogle')]
    public function testAnUnreadableHolidayIsNeverShownAsAnOpenDay(): void
    {
        $site = $this->site();
        $site->mcp('save_hours_exception', ['from' => $this->siteDate('today'), 'note' => 'Holiday Zed', 'notice_days' => 7]);
        $site->clearPageCache();
        @unlink($site->path('storage/log/errors.log'));

        $this->whileUnreadable('tl_hours_exceptions', 'proposed', function (): void {
            $page = $this->visit('/hours-test');
            $this->assertSame(200, $page->status);
            $this->assertStringNotContainsString('Open now', $page->body);
            $this->assertStringNotContainsString('class="tl-hours"', $page->body, 'no list of the regular week');
            $this->assertStringNotContainsString('openingHoursSpecification', $page->body);
            $this->assertStringNotContainsString('OpeningHoursSpecification', $page->body);
            $this->assertStringContainsString('Now[] Today[]', $page->body);
            $this->assertSame(1, substr_count($this->errorLog(), 'PDOException'), 'one entry in the error log');
            $this->assertNotStored('/hours-test', 'unreadable exceptions');
            $this->assertStringContainsString('"isError":true', (string) json_encode($this->site()->mcp('list_hours')), 'list_hours reports the error');
        });

        $page = $this->assertStored('/hours-test', 'repaired');
        $this->assertStringContainsString('Holiday Zed', $page->body);
        $this->assertStringContainsString('Today[closed]', $page->body);
        $this->assertStringContainsString('specialOpeningHoursSpecification', $page->body);
    }

    #[Depends('testAnUnreadableHolidayIsNeverShownAsAnOpenDay')]
    public function testUnreadableFactsAndCountsShowNothing(): void
    {
        $site = $this->site();
        $site->mcp('save_fact', ['key' => 'motto', 'label' => 'Motto', 'value' => 'Measure twice']);
        $site->mcp('create_collection', ['name' => 'Things']);
        $site->mcp('save_collection_item', ['collection' => 'things', 'name' => 'One', 'visible' => true]);
        $this->assertStringContainsString('Motto[Measure twice] Things[1]', $this->assertStored('/hours-test', 'readable facts')->body);

        foreach (['tl_facts' => 'fact_key', 'tl_collection_items' => 'visible'] as $table => $column) {
            $site->clearPageCache();
            $this->whileUnreadable($table, $column, function () use ($table): void {
                $page = $this->visit('/hours-test');
                $this->assertSame(200, $page->status, $table);
                $this->assertStringContainsString($table === 'tl_facts' ? 'Motto[] Things[1]' : 'Motto[Measure twice] Things[]', $page->body);
                $this->assertNotStored('/hours-test', $table);
                $this->assertStringContainsString('"isError":true', (string) json_encode($this->site()->mcp('list_facts')), "$table: list_facts reports the error");
                if ($table === 'tl_facts') {
                    $this->assertSame(200, $this->visit('/llms.txt')->status);
                }
            });
        }
    }

    #[Depends('testUnreadableFactsAndCountsShowNothing')]
    public function testUnreadableExceptionsOfferAndAcceptNoBooking(): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_hours_exceptions');
        $this->bookingFixture();
        $this->assertNotEmpty($this->slots()->json()['slots'] ?? [], 'times are offered while everything is readable');

        $this->whileUnreadable('tl_hours_exceptions', 'proposed', function () use ($site): void {
            $slots = $this->slots();
            $this->assertSame(503, $slots->status);
            $this->assertSame(['error' => 'unavailable'], $slots->json());
            $this->book(['slot' => self::$day . ' 10:00', 'name' => 'Petr', 'email' => 'petr-bk@example.cz', 'phone' => '+420 601 000 000', 'consent' => '1']);
            $this->assertSame(0, (int) $site->value('SELECT COUNT(*) FROM tl_bookings'), 'nothing is booked');
            $page = $this->visit('/booking-test');
            $this->assertSame(200, $page->status);
            $this->assertStringNotContainsString('name="slot"', $page->body, 'no booking form');
            $this->assertNotStored('/booking-test', 'unreadable exceptions');
        });

        $this->whileUnreadable('tl_booking_services', 'active', function (): void {
            $page = $this->visit('/booking-test');
            $this->assertSame(200, $page->status);
            $this->assertStringNotContainsString('name="slot"', $page->body);
            $this->assertNotStored('/booking-test', 'unreadable services');
        });
        $this->assertStringContainsString('name="slot"', $this->visit('/booking-test')->body);
    }
}
