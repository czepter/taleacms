<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\App;
use Talea\Core\Events;
use Talea\Core\Health;
use Talea\Core\Mail;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Tests\Support\DatabaseTestCase;

/** System status → Mail delivery warns about messages of the last 7 days that did not leave; the server's answer stays on the site. */
#[CoversClass(Health::class)]
#[CoversClass(Mail::class)]
final class MailDeliveryHealthTest extends DatabaseTestCase
{
    /** @return array{status: string, info: string} */
    private function row(bool $details): array
    {
        $app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $this->db());

        return array_values(array_filter(Health::checks($app, $details), static fn (array $c): bool => $c['name'] === 'Mail delivery'))[0];
    }

    private function givenUp(string $error): void
    {
        $id = $this->db()->insert('mail', ['recipient' => 'jana@example.com', 'subject' => 'Hello', 'created_at' => date('Y-m-d H:i:s'), 'attempts' => 5, 'error' => $error]);
        Events::record($this->db(), 'mail.failed', 'error', 'E-mail “Hello” could not be sent', ['mail' => $id]);
    }

    public function testTheRowWarnsWithTheNumberAndTheLastAnswer(): void
    {
        $settings = new Settings($this->db());
        $settings->set('mail_mode', 'smtp');
        $settings->set('smtp_host', 'mail.example.com');
        $this->assertSame('ok', $this->row(true)['status']);

        $this->givenUp('SMTP server reply to MAIL: 530 authentication required');
        $this->givenUp('SMTP server reply to RCPT: 550 <jana@example.com> no such user');
        $this->assertSame(2, Mail::failedSince($this->db(), date('Y-m-d H:i:s', time() - 3600))['count']);

        $row = $this->row(true);
        $this->assertSame('warning', $row['status']);
        $this->assertStringContainsString('2 message(s) of the last 7 days could not be sent', $row['info']);
        $this->assertStringContainsString('550', $row['info'], 'the newest answer');
        $this->assertStringNotContainsString('jana@example.com', $row['info'], 'without the address');

        $outside = $this->row(false);
        $this->assertStringContainsString('2 message(s)', $outside['info']);
        $this->assertStringNotContainsString('550', $outside['info'], 'what leaves the site has the count only');
    }

    public function testFailuresOlderThanAWeekAreForgotten(): void
    {
        $this->givenUp('old');
        $this->db()->run('UPDATE {events} SET created_at = ?', [date('Y-m-d H:i:s', time() - 8 * 86400)]);
        $this->assertStringNotContainsString('could not be sent', $this->row(true)['info']);
    }
}
