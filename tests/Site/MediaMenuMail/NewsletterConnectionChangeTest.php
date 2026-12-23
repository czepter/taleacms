<?php

declare(strict_types=1);

namespace Talea\Tests\Site\MediaMenuMail;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * Another mailing service or list, saved in the administration: who is marked as transferred is marked for the list it happened to, a removal that
 * still waits goes to the service it was queued for, and nothing is sent by the save itself except what was already queued. Against a fake service.
 */
#[Group('site')]
final class NewsletterConnectionChangeTest extends SiteTestCase
{
    private const string FORM = '/admin.php?module=newsletter_settings';
    private const string WEBHOOK = 'https://hook.example.com/first';

    private static int $servicePort = 0;

    private function serviceDir(): string
    {
        return $this->site()->workDir('service');
    }

    /** The fake service: logs every request; answers 500 while the file `fail` exists. */
    private function startService(): void
    {
        if (self::$servicePort !== 0) {
            return;
        }
        file_put_contents($this->serviceDir() . '/router.php', <<<'PHP'
<?php
$h = array_change_key_case(getallheaders());
file_put_contents(__DIR__ . '/requests.log', $_SERVER['REQUEST_METHOD'] . ' ' . $_SERVER['REQUEST_URI'] . ' ' . ($h['api-key'] ?? $h['authorization'] ?? '-') . ' ' . file_get_contents('php://input') . "\n", FILE_APPEND);
if (is_file(__DIR__ . '/fail')) { http_response_code(500); echo '{"message":"Down"}'; return true; }
http_response_code(201); header('Content-Type: application/json'); echo '{}'; return true;
PHP);
        self::$servicePort = $this->site()->startPhp($this->serviceDir(), 'router.php');
    }

    /** A connected service (written directly), an empty queue, no subscribers. */
    private function connect(string $service = 'brevo', string $key = 'key-a', string $list = '7', string $webhook = ''): void
    {
        $this->startService();
        $site = $this->site();
        foreach (['newsletter_service' => $service, 'newsletter_key' => $key, 'newsletter_list' => $list, 'newsletter_webhook' => $webhook, 'newsletter_test_url' => 'http://127.0.0.1:' . self::$servicePort] as $name => $value) {
            $site->setting($name, $value);
        }
        $site->exec("DELETE FROM tl_settings WHERE name IN ('newsletter_previous', 'newsletter_last_target')");
        $site->exec('DELETE FROM tl_subscription_queue');
        $site->exec('DELETE FROM tl_subscribers');
        $site->exec('DELETE FROM tl_suppressions');
        @unlink($this->serviceDir() . '/fail');
        file_put_contents($this->serviceDir() . '/requests.log', '');
    }

    private function subscriber(string $email, int $status = 1, string $sync = 'ok'): void
    {
        $this->site()->exec('INSERT INTO tl_subscribers (email, status, sync, token, created_at, confirmed_at) VALUES (?, ?, ?, ?, NOW(), NOW())', [$email, $status, $sync, bin2hex(random_bytes(16))]);
    }

    /** A task that was given up: it stays put until the change or the Retry button. */
    private function task(string $email, string $action): void
    {
        $this->site()->exec("INSERT INTO tl_subscription_queue (email, action, attempts, error, next_attempt_at, created_at) VALUES (?, ?, 5, 'HTTP 500', NULL, NOW())", [$email, $action]);
    }

    /** The settings form of the administration, saved. @param array<string, string> $fields */
    private function save(array $fields, ?Http $as = null): void
    {
        $as ??= $this->site()->admin();
        $csrf = $as->get(self::FORM)->csrf();
        $current = [];
        foreach (['newsletter_service', 'newsletter_list', 'newsletter_webhook'] as $name) {
            $current[$name] = $this->site()->settingValue($name);
        }
        $as->post(self::FORM . '&action=save', ['_csrf' => $csrf, 'tab' => 'newsletter'] + $fields + ['newsletter_key' => ''] + $current);
    }

    private function button(string $action): void
    {
        $this->adminPost('/admin.php?module=subscribers&action=' . $action, [], '/admin.php?module=subscribers');
    }

    private function log(): string
    {
        return (string) file_get_contents($this->serviceDir() . '/requests.log');
    }

    private function marks(): string
    {
        return implode(' ', array_map(fn (array $r): string => $r['email'] . '=' . $r['sync'], $this->site()->rows('SELECT email, sync FROM tl_subscribers ORDER BY email')));
    }

    private function queue(): string
    {
        return implode(' ', array_map(fn (array $r): string => $r['action'] . ':' . $r['email'], $this->site()->rows('SELECT email, action FROM tl_subscription_queue ORDER BY email, action')));
    }

    /** The only task: attempts, the start of the error, and whether it waits for another attempt. */
    private function onlyTask(): string
    {
        $row = $this->site()->rows('SELECT attempts, error, next_attempt_at FROM tl_subscription_queue')[0];

        return $row['attempts'] . '|' . substr((string) $row['error'], 0, 8) . '|' . ($row['next_attempt_at'] === null ? 'given up' : 'waits');
    }

    public function testAnotherServiceListOrWebhookAddressForgetsWhoWasTransferred(): void
    {
        $this->connect();
        $this->subscriber('a@example.cz');
        $this->save(['newsletter_service' => 'mailerlite', 'newsletter_list' => '99']);
        $this->assertSame('a@example.cz=', $this->marks(), 'another service');
        $this->assertSame('', $this->log(), 'the save sends nothing by itself');
        $this->button('sync');
        $this->assertStringContainsString('POST /mailerlite/api/subscribers Bearer key-a {"email":"a@example.cz","groups":["99"]', $this->log(), 'the button sends everybody to the new service');

        $this->connect();
        $this->subscriber('a@example.cz');
        $this->save(['newsletter_list' => '8']);
        $this->assertSame('a@example.cz=', $this->marks(), 'another list');

        $this->connect('webhook', '', '', self::WEBHOOK);
        $this->subscriber('a@example.cz');
        $this->save(['newsletter_webhook' => 'https://hook.example.com/second']);
        $this->assertSame('a@example.cz=', $this->marks(), 'another webhook address');
    }

    public function testAPlainSaveANewKeyOrAnUnusedWebhookAddressChangeNothing(): void
    {
        $this->connect();
        $this->subscriber('a@example.cz');
        $this->task('b@example.cz', 'remove');
        foreach ([[], ['newsletter_key' => 'key-new'], ['newsletter_webhook' => 'https://hook.example.com/unused']] as $fields) {
            $this->save($fields);
            $this->assertSame(['a@example.cz=ok', 'remove:b@example.cz'], [$this->marks(), $this->queue()]);
        }
        $this->assertSame('key-new', $this->site()->settingValue('newsletter_key'));
    }

    public function testSwitchedOffAndOnAgainWithTheSameListSendsNothingAgain(): void
    {
        $this->connect();
        $this->subscriber('a@example.cz');
        $this->save(['newsletter_service' => '']);
        $this->save(['newsletter_service' => 'brevo']);
        $this->assertSame('a@example.cz=ok', $this->marks());
        $this->button('sync');
        $this->assertSame('', $this->log(), 'nobody is sent again');

        $this->save(['newsletter_service' => '']);
        $this->save(['newsletter_service' => 'mailerlite']);
        $this->assertSame('a@example.cz=', $this->marks(), 'switched off and then on with another service');
    }

    public function testASaveRefusedForWantOfAProofChangesNothing(): void
    {
        $this->connect();
        $this->subscriber('a@example.cz');
        $this->task('b@example.cz', 'remove');
        $browser = $this->site()->client('stale');
        $csrf = $browser->get('/admin.php')->csrf();
        $browser->post('/admin.php', ['_csrf' => $csrf, 'username' => 'admin', 'password' => $this->site()->password, 'remember' => '1']);
        $browser->dropCookie('talea'); // restored from "stay signed in": signed in, but nothing proven
        $this->save(['newsletter_service' => 'mailerlite', 'newsletter_list' => '99'], $browser);

        $this->assertSame('brevo', $this->site()->settingValue('newsletter_service'), 'the save was refused');
        $this->assertSame(['a@example.cz=ok', 'remove:b@example.cz'], [$this->marks(), $this->queue()]);
    }

    public function testAWaitingRemovalGoesToTheOldServiceWithItsKey(): void
    {
        $this->connect();
        $this->task('gone@example.cz', 'remove');
        touch($this->serviceDir() . '/fail');
        $this->save(['newsletter_service' => 'mailerlite', 'newsletter_key' => 'key-b', 'newsletter_list' => '99']);
        $this->button('retry');

        $this->assertStringContainsString('POST /brevo/v3/contacts/lists/7/contacts/remove key-a {"emails":["gone@example.cz"]}', $this->log(), 'the old service, list and key');
        $this->assertStringNotContainsString('/mailerlite/', $this->log(), 'the new service never hears of it');
        $this->assertSame('1|HTTP 500|waits', $this->onlyTask(), 'the usual retry');

        $this->site()->exec("UPDATE tl_subscription_queue SET attempts = 4, next_attempt_at = NOW() - INTERVAL 1 MINUTE");
        $this->button('sync'); // runs the queue
        $this->assertSame('5|HTTP 500|given up', $this->onlyTask(), 'given up after the last attempt');
        $this->assertNotSame('', $this->site()->settingValue('newsletter_previous'), 'the old connection is still needed');

        unlink($this->serviceDir() . '/fail');
        file_put_contents($this->serviceDir() . '/requests.log', '');
        $this->button('retry');
        $this->assertStringContainsString('POST /brevo/v3/contacts/lists/7/contacts/remove key-a', $this->log());
        $this->assertSame('', $this->queue());
        $this->assertSame('', $this->site()->settingValue('newsletter_previous'), 'the old key is kept no longer than needed');
    }

    public function testARemovalStillGoesOutAfterTheServiceWasSwitchedOff(): void
    {
        $this->connect();
        $this->task('gone@example.cz', 'remove');
        $this->save(['newsletter_service' => '']);
        $this->assertPage('/admin.php?module=subscribers', 200, ['Failed: 1.', 'Try the failed ones again'], message: 'visible with the service off');
        $this->button('retry');
        $this->assertStringContainsString('POST /brevo/v3/contacts/lists/7/contacts/remove key-a', $this->log());
        $this->assertSame('', $this->queue());
    }

    public function testBackOnTheOldServiceTheKeptRemovalsReturnButNotOfThoseWhoSubscribedAgain(): void
    {
        $this->connect();
        $this->task('again@example.cz', 'remove');
        $this->task('gone@example.cz', 'remove');
        $this->save(['newsletter_service' => 'mailerlite', 'newsletter_list' => '99']);
        $this->subscriber('again@example.cz', 1, '');
        $this->save(['newsletter_service' => 'brevo', 'newsletter_list' => '7']);
        $this->assertSame(['remove:gone@example.cz', ''], [$this->queue(), $this->site()->settingValue('newsletter_previous')]);
    }

    public function testWaitingAdditionsGoToTheNewServiceAndNobodyUnconfirmedOrUnsubscribedGoesAnywhere(): void
    {
        $this->connect();
        $this->subscriber('ok@example.cz', 1, 'error');
        $this->subscriber('unconfirmed@example.cz', 0, 'pending');
        $this->subscriber('left@example.cz', 1, 'pending');
        $this->subscriber('erased@example.cz', 1, 'pending');
        $this->site()->php('$app = new Talea\Core\App(require "config.php"); Talea\Core\Suppression::add($app->db(), "left@example.cz", "unsubscribed"); Talea\Core\Suppression::add($app->db(), "erased@example.cz", "erased");');
        foreach (['ok@example.cz', 'unconfirmed@example.cz', 'left@example.cz', 'erased@example.cz', 'nobody@example.cz'] as $email) {
            $this->task($email, 'add');
        }
        $this->save(['newsletter_service' => 'mailerlite', 'newsletter_list' => '99']);
        $this->button('sync');
        $this->button('retry');

        $this->assertSame(['ok@example.cz'], array_values(array_unique(preg_match_all('/"email":"([^"]+)"/', $this->log(), $m) ? $m[1] : [])), 'only the confirmed subscriber');
        $this->assertStringNotContainsString('/brevo/', $this->log());
        $this->assertSame('', $this->queue());
        $this->assertSame('erased@example.cz= left@example.cz= ok@example.cz=ok unconfirmed@example.cz=', $this->marks());
    }
}
