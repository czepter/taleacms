<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\App;
use Talea\Core\Newsletter;
use Talea\Core\Request;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Removals kept for an earlier connection (`remove:N`) that were given up for good: they go 30 days after the last of them gave up, and the
 * kept connection with them; a removal that waits or is tried again is never touched.
 */
#[CoversClass(Newsletter::class)]
final class NewsletterKeptRemovalsTest extends DatabaseTestCase
{
    private const array CONNECTION = ['service' => 'brevo', 'key' => 'key-old', 'list' => '7', 'webhook' => ''];

    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db()->pdo()->commit(); // the app works on a connection of its own
        $this->app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
    }

    protected function tearDown(): void
    {
        $db = $this->app->db();
        $db->run('DELETE FROM {subscription_queue}');
        $db->run('DELETE FROM {subscribers}');
        $db->run("DELETE FROM {events} WHERE type LIKE 'newsletter.%'");
        $db->run("DELETE FROM {settings} WHERE name IN ('newsletter_previous', 'newsletter_service', 'newsletter_key', 'newsletter_list')");
        parent::tearDown();
    }

    /** @param array<string, string> $extra */
    private function kept(array $extra = []): void
    {
        $this->app->settings()->set('newsletter_previous', (string) json_encode([1 => self::CONNECTION + $extra], JSON_FORCE_OBJECT));
    }

    /** @return array<string, mixed>|null */
    private function stored(): ?array
    {
        $this->app->settings()->reload();
        $previous = json_decode($this->app->settings()->get('newsletter_previous'), true);

        return is_array($previous) ? $previous[1] ?? null : null;
    }

    private function task(string $email, ?string $next): void
    {
        $this->app->db()->insert('subscription_queue', ['email' => $email, 'action' => 'remove:1', 'attempts' => 5, 'error' => 'HTTP 500', 'next_attempt_at' => $next, 'created_at' => date('Y-m-d H:i:s')]);
    }

    private function daysAgo(int $days): string
    {
        return date('Y-m-d H:i:s', time() - $days * 86400);
    }

    private function queue(): string
    {
        return implode(' ', array_column($this->app->db()->all('SELECT email FROM {subscription_queue} ORDER BY email'), 'email'));
    }

    public function testTheClockStartsOnlyWhenEveryKeptRemovalIsGivenUpAndStopsWhenOneWaitsAgain(): void
    {
        $this->kept();
        $this->task('a@example.com', null);
        $this->task('b@example.com', date('Y-m-d H:i:s', time() + 3600));
        Newsletter::processQueue($this->app);
        $this->assertArrayNotHasKey('given_up_at', (array) $this->stored(), 'one still waits');

        $this->app->db()->run('UPDATE {subscription_queue} SET next_attempt_at = NULL');
        Newsletter::processQueue($this->app);
        $this->assertEqualsWithDelta(time(), strtotime((string) ($this->stored()['given_up_at'] ?? '')), 5, 'every one given up');

        Newsletter::retry($this->app);
        $this->app->db()->run('UPDATE {subscription_queue} SET next_attempt_at = ?', [date('Y-m-d H:i:s', time() + 3600)]); // tried again, waiting
        Newsletter::processQueue($this->app);
        $this->assertArrayNotHasKey('given_up_at', (array) $this->stored(), 'waiting again');
        $this->assertSame(self::CONNECTION, $this->stored());
    }

    public function testGivenUpRemovalsGoThirtyDaysLaterWithTheKeptConnection(): void
    {
        $this->kept(['given_up_at' => $this->daysAgo(29)]);
        $this->task('a@example.com', null);
        $this->task('b@example.com', null);
        Newsletter::processQueue($this->app);
        $this->assertSame('a@example.com b@example.com', $this->queue(), 'not before 30 days');

        $this->kept(['given_up_at' => $this->daysAgo(31)]);
        Newsletter::processQueue($this->app);
        $this->assertSame(['', ''], [$this->queue(), $this->app->settings()->get('newsletter_previous')]);
        $event = $this->app->db()->one("SELECT message, data FROM {events} WHERE type = 'newsletter.removals_dropped'");
        $this->assertNotNull($event);
        $this->assertStringContainsString('2', (string) $event['message']);
        $this->assertSame(['count' => 2, 'connection' => 1], json_decode((string) $event['data'], true));
        foreach (['example.com', 'key-old'] as $private) {
            $this->assertStringNotContainsString($private, $event['message'] . $event['data']);
        }
    }

    public function testAWaitingRemovalIsNeverDropped(): void
    {
        $this->kept(['given_up_at' => $this->daysAgo(40)]);
        $this->task('a@example.com', null);
        $this->task('b@example.com', date('Y-m-d H:i:s', time() + 3600));
        Newsletter::processQueue($this->app);
        $this->assertSame('a@example.com b@example.com', $this->queue());
        $this->assertSame(self::CONNECTION, $this->stored(), 'the clock stopped, the connection is kept');
        $this->assertSame(0, (int) $this->app->db()->value("SELECT COUNT(*) FROM {events} WHERE type = 'newsletter.removals_dropped'"));
    }

    public function testTheDateDoesNotStandInTheWayOfTheSameConnection(): void
    {
        $this->kept(['given_up_at' => $this->daysAgo(3)]);
        $this->task('a@example.com', null);
        $settings = $this->app->settings();
        foreach (['newsletter_service' => 'mailerlite', 'newsletter_key' => 'key-new', 'newsletter_list' => '99'] as $name => $value) {
            $settings->set($name, $value);
        }
        $before = Newsletter::connection($settings);
        foreach (self::CONNECTION as $name => $value) {
            $settings->set('newsletter_' . $name, $value);
        }
        Newsletter::connectionChanged($this->app, $before);
        $this->assertSame('remove', $this->app->db()->value('SELECT action FROM {subscription_queue}'), 'back on the kept connection: a plain removal again');
        $this->assertNull($this->stored());
    }
}
