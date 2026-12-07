<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\App;
use Talea\Core\Mailing;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Tests\Support\DatabaseTestCase;

/** The guards of the newsletter queue (Core\Mailing): the sender is checked when a scheduled one starts, a paused one stops at once. */
#[CoversClass(Mailing::class)]
final class MailingGuardsTest extends DatabaseTestCase
{
    /** A real App that shares the test's connection (and so its transaction). */
    private function app(): App
    {
        $app = new App($this->dbConfig(), Request::fromGlobals());
        (new \ReflectionProperty($app, 'db'))->setValue($app, $this->db());

        return $app;
    }

    private function smtp(array $more = []): void
    {
        $s = new Settings($this->db());
        foreach ($more + ['mail_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'company_name' => 'Example s.r.o.', 'company_street' => 'Main street 1', 'company_city' => 'Brno'] as $key => $value) {
            $s->set($key, $value);
        }
    }

    private function newsletter(string $status, array $more = []): int
    {
        return $this->db()->insert('newsletters', ['subject' => 'Guards', 'intro' => 'Hello', 'status' => $status, 'audience' => 'all', 'news_mode' => 'none', 'created' => date('Y-m-d H:i:s'), 'changed' => date('Y-m-d H:i:s')] + $more);
    }

    private function subscriber(string $email): int
    {
        return $this->db()->insert('subscribers', ['email' => $email, 'status' => 1, 'token' => bin2hex(random_bytes(16)), 'created_at' => date('Y-m-d H:i:s'), 'confirmed_at' => date('Y-m-d H:i:s')]);
    }

    public function testAScheduledNewsletterWhoseSenderWentMissingGoesBackToADraftAndNothingStarts(): void
    {
        $this->smtp(['company_street' => '']);
        $this->subscriber('anna@example.com');
        $id = $this->newsletter('scheduled', ['scheduled_at' => date('Y-m-d H:i:s', time() - 60)]);

        $this->assertSame(0, Mailing::processQueue($this->app()));
        $n = (array) $this->db()->one('SELECT status, notice, started_at FROM {newsletters} WHERE id = ?', [$id]);
        $this->assertSame('draft', $n['status'], 'the scheduled newsletter is not started without the company name and the postal address');
        $this->assertSame('company', $n['notice'], 'and it says why');
        $this->assertNull($n['started_at']);
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {newsletter_queue}'), 'nobody is queued');
    }

    public function testAScheduledNewsletterWithASenderStillStarts(): void
    {
        $this->smtp();
        $this->subscriber('anna@example.com');
        $id = $this->newsletter('scheduled', ['scheduled_at' => date('Y-m-d H:i:s', time() - 60)]);

        Mailing::processQueue($this->app());
        $this->assertSame('sending', $this->db()->value('SELECT status FROM {newsletters} WHERE id = ?', [$id]));
        $this->assertSame(1, (int) $this->db()->value('SELECT COUNT(*) FROM {newsletter_queue} WHERE newsletter_id = ?', [$id]));
    }

    public function testARowOfAPausedOrCancelledNewsletterIsNotClaimedAndOneOfASendingNewsletterIsClaimedOnce(): void
    {
        $sub = $this->subscriber('anna@example.com');
        $queue = fn (int $newsletter): int => $this->db()->insert('newsletter_queue', ['newsletter_id' => $newsletter, 'subscriber_id' => $sub, 'next_attempt' => date('Y-m-d H:i:s', time() - 60)]);
        $sending = $this->newsletter('sending');
        $paused = $this->newsletter('paused');
        $cancelled = $this->newsletter('cancelled');

        $this->assertFalse(Mailing::claim($this->db(), $queue($paused)), 'pausing during a run stops the rest of the batch');
        $this->assertFalse(Mailing::claim($this->db(), $queue($cancelled)));
        $row = $queue($sending);
        $this->assertTrue(Mailing::claim($this->db(), $row));
        $this->assertFalse(Mailing::claim($this->db(), $row), 'a second caller does not get the same e-mail');
        $this->assertSame(1, (int) $this->db()->value('SELECT attempts FROM {newsletter_queue} WHERE id = ?', [$row]));
    }
}
