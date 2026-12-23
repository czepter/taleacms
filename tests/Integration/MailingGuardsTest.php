<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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
        foreach ($more + ['extensions' => 'news,newsletter_signup', 'mail_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'company_name' => 'Example s.r.o.', 'company_street' => 'Main street 1', 'company_city' => 'Brno'] as $key => $value) {
            $s->set($key, $value);
        }
    }

    private function newsletter(string $status, array $more = []): int
    {
        return $this->db()->insert('newsletters', $more + ['subject' => 'Guards', 'intro' => 'Hello', 'status' => $status, 'audience' => 'all', 'news_mode' => 'none', 'created' => date('Y-m-d H:i:s'), 'changed' => date('Y-m-d H:i:s')]);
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

    private function extensions(string $on): void
    {
        (new Settings($this->db()))->set('extensions', $on);
    }

    private function row(int $id): string
    {
        return (string) $this->db()->value("SELECT CONCAT(status, '/', notice) FROM {newsletters} WHERE id = ?", [$id]);
    }

    private function events(string $type): int
    {
        return (int) $this->db()->value('SELECT COUNT(*) FROM {events} WHERE type = ?', [$type]);
    }

    public function testWithTheNewsletterFeatureSwitchedOffNothingStartsAndNothingGoesOn(): void
    {
        foreach (['127.0.0.1', ''] as $host) { // the feature is checked first: also while SMTP is not set up
            $this->db()->run('DELETE FROM {newsletters}');
            $this->db()->run('DELETE FROM {newsletter_queue}');
            $this->db()->run('DELETE FROM {events}');
            $this->smtp(['smtp_host' => $host, 'tasks_last_run' => (string) time()]);
            $this->extensions('news');
            $due = $this->newsletter('scheduled', ['scheduled_at' => date('Y-m-d H:i:s', time() - 60)]);
            $future = $this->newsletter('scheduled', ['scheduled_at' => date('Y-m-d H:i:s', time() + 3600)]);
            $sending = $this->newsletter('sending', ['recipients' => 1, 'started_at' => date('Y-m-d H:i:s')]);
            $queued = $this->db()->insert('newsletter_queue', ['newsletter_id' => $sending, 'subscriber_id' => $this->subscriber('anna' . $host . '@example.com'), 'next_attempt' => date('Y-m-d H:i:s', time() - 60)]);

            $this->assertSame(0, Mailing::processQueue($this->app()), $host);
            $this->assertSame('draft/feature', $this->row($due));
            $this->assertSame('scheduled/', $this->row($future), 'one whose time has not come is left alone');
            $this->assertSame('paused/feature_paused', $this->row($sending));
            $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {newsletter_queue} WHERE newsletter_id = ?', [$due]), 'nobody is queued');
            $this->assertSame(1, (int) $this->db()->value('SELECT COUNT(*) FROM {newsletter_queue} WHERE id = ? AND sent_at IS NULL AND next_attempt IS NOT NULL AND attempts = 0', [$queued]), 'the queue row is kept and unsent');
            $this->assertSame([1, 1], [$this->events('mail.newsletter_refused'), $this->events('mail.newsletter_paused')]);
            $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {mail}'), 'no e-mail to the author: the feature was switched off on purpose');

            $this->extensions('news,newsletter_signup');
            Mailing::processQueue($this->app());
            $this->assertSame(['draft/feature', 'paused/feature_paused'], [$this->row($due), $this->row($sending)], 'switching it on again starts nothing by itself');
        }
    }

    /** @return array<string, array{string, string, array<string, mixed>, array<string, string>}> */
    public static function refusals(): array
    {
        return [
            'the chosen news are gone' => ['news', 'news', ['news_mode' => 'chosen', 'news_ids' => '999999'], []],
            'no latest news to carry' => ['news', 'news', ['news_mode' => 'latest'], []],
            'the sender is missing' => ['company', 'company', [], ['company_street' => '']],
            'the audience is gone' => ['audience', 'audience', ['audience' => 'xx'], []],
        ];
    }

    /**
     * @param array<string, mixed> $more
     * @param array<string, string> $settings
     */
    #[DataProvider('refusals')]
    public function testARefusedScheduledNewsletterGoesBackToADraftAndTheAuthorIsTold(string $case, string $notice, array $more, array $settings): void
    {
        $this->smtp($settings + ['site_email' => 'site@example.com']);
        $this->subscriber('anna@example.com');
        $author = (int) $this->db()->insert('users', ['username' => 'author', 'password' => 'x', 'name' => 'Author', 'email' => 'author@example.com', 'role' => 2]);
        $mine = $this->newsletter('scheduled', ['scheduled_at' => date('Y-m-d H:i:s', time() - 60), 'author' => $author] + $more);
        $orphan = $this->newsletter('scheduled', ['scheduled_at' => date('Y-m-d H:i:s', time() - 60)] + $more);

        $this->assertSame(0, Mailing::processQueue($this->app()));
        $this->assertSame(['draft/' . $notice, 'draft/' . $notice], [$this->row($mine), $this->row($orphan)], $case);
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {newsletter_queue}'), 'nobody is queued');
        $this->assertSame(2, $this->events('mail.newsletter_refused'));
        $this->assertSame(['author@example.com', 'site@example.com'], array_column($this->db()->all("SELECT recipient FROM {mail} ORDER BY mail_id"), 'recipient'), 'the author is told, else the site e-mail');
    }

    public function testUnschedulingSaysWhetherThereWasAScheduleToCancel(): void
    {
        $scheduled = $this->newsletter('scheduled', ['scheduled_at' => date('Y-m-d H:i:s', time() + 3600)]);
        $this->assertTrue(Mailing::unschedule($this->app(), $scheduled));
        $this->assertSame('draft/', $this->row($scheduled));
        $sending = $this->newsletter('sending');
        $this->assertFalse(Mailing::unschedule($this->app(), $sending));
        $this->assertSame('sending/', $this->row($sending));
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
