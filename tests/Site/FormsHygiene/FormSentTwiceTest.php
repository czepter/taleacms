<?php

declare(strict_types=1);

namespace Talea\Tests\Site\FormsHygiene;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\FormNames;
use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * A double click or a repeated POST must not store an enquiry twice or mail twice (Front\Forms): the same submission within ten minutes
 * gets the same answer as the first and does nothing else. What does not say who sent it (a choice, a short text) is never a repeat.
 */
#[Group('site')]
final class FormSentTwiceTest extends SiteTestCase
{
    use BehindCloudflare;
    use McpHelpers;

    private const string MESSAGE = 'I would like a quote for a fitted kitchen in oak.';

    /** @var array<string, string> the hidden fields of the enquiry form, signed once for the class */
    private static array $signed = [];

    protected static function siteOptions(): array
    {
        return ['env' => ['TALEA_TRUSTED_PROXIES' => '127.0.0.1', 'PHP_CLI_SERVER_WORKERS' => '8']];
    }

    public function testSetUpTheForms(): void
    {
        $site = $this->site();
        $site->setting('extensions', $site->settingValue('extensions') . ',newsletter_signup');
        // nothing listens: the mail stays in the queue, the webhook delivery stays in its table
        foreach (['mail_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => '9', 'smtp_encryption' => 'none', 'smtp_user' => '', 'site_email' => 'owner@example.test',
            'webhook_enquiries' => 'https://hooks.example.com/crm', 'webhook_test_url' => 'http://127.0.0.1:9'] as $name => $value) {
            $site->setting($name, $value);
        }
        $this->publish('twice', ['name' => 'Twice', 'confirmation' => true, 'fields' => [
            ['label' => 'Name', 'type' => 'text', 'name' => 'who'],
            ['label' => 'Email', 'type' => 'email', 'name' => 'mail'],
            ['label' => 'Phone', 'type' => 'tel', 'name' => 'phone'],
            ['label' => 'Topic', 'type' => 'select', 'options' => "Kitchen\nBathroom", 'name' => 'topic'],
            ['label' => 'Message', 'type' => 'textarea', 'name' => 'message'],
            ['label' => 'Document', 'type' => 'file', 'accept' => 'any', 'name' => 'document'],
            ['label' => 'Send me news', 'type' => 'news', 'name' => 'news'],
        ]]);
        self::$signed = $this->signed('/twice');
        $this->assertNotSame('', self::$signed['element']);
    }

    #[Depends('testSetUpTheForms')]
    public function testTheSameSubmissionTwiceIsStoredAndMailedOnce(): void
    {
        $this->reset();
        $file = $this->file('plan.txt', 'the plan');
        $answers = ['who' => 'Jane', 'mail' => 'jane@example.org', 'message' => self::MESSAGE, 'news' => '1'];
        $first = $this->upload($answers, $file);
        $second = $this->upload($answers, $file);

        $this->assertStringContainsString('result=ok', $first);
        $this->assertSame($first, $second, 'both answers go to the same place');
        $this->assertSame(['enquiries' => 1, 'notifications' => 1, 'replies' => 1, 'deliveries' => 1, 'news' => 1, 'files' => 1], $this->counts('jane@example.org'));

        // past the window the same content is stored again
        $this->site()->exec("UPDATE tl_ip_checks SET checked_at = '2000-01-01 00:00:00' WHERE type = 'form_sent'");
        $this->upload($answers, $file);
        $this->assertSame(2, $this->enquiries(), 'ten minutes later the same content is a new enquiry');
    }

    #[Depends('testSetUpTheForms')]
    public function testSimultaneousSubmissionsAreStoredOnce(): void
    {
        $this->reset();
        $fields = $this->fields(['who' => 'Sim', 'mail' => 'sim@example.org', 'message' => self::MESSAGE]);
        $multi = curl_multi_init();
        $handles = [];
        for ($i = 0; $i < 5; $i++) {
            $handle = curl_init($this->site()->base . '/form');
            curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields)]);
            curl_multi_add_handle($multi, $handle);
            $handles[] = $handle;
        }
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi);
        } while ($running > 0);
        $locations = array_map(static fn (\CurlHandle $handle): string => (string) curl_getinfo($handle, CURLINFO_REDIRECT_URL), $handles);
        curl_multi_close($multi);

        $this->assertSame([$locations[0]], array_values(array_unique($locations)), 'every click gets the same answer');
        $this->assertStringContainsString('result=ok', $locations[0]);
        $this->assertSame(1, $this->enquiries(), 'five parallel requests, one enquiry');
        $this->assertSame(1, $this->counts('sim@example.org')['notifications']);
    }

    /** A lock nobody releases: rather twice than lost. */
    #[Depends('testSetUpTheForms')]
    public function testALockThatCannotBeTakenDoesNotLoseTheEnquiry(): void
    {
        $this->reset();
        $fields = $this->fields(['who' => 'Lou', 'mail' => 'lou@example.org', 'message' => self::MESSAGE]);
        $marker = $this->site()->workDir('lock') . '/locked';
        // another process takes the lock of exactly this submission, computed as the request will compute it
        $code = 'chdir($argv[1]); require "system/bootstrap.php"; $_SERVER["REQUEST_METHOD"] = "POST"; $_SERVER["REMOTE_ADDR"] = "127.0.0.1";'
            . '$_POST = json_decode($argv[2], true); $app = new Talea\Core\App(require "config.php"); $forms = new Talea\Front\Forms($app);'
            . 'if (!method_exists($forms, "fingerprint")) { exit; }'
            . '$source = Talea\Front\Forms::internalSource($app->db(), $_POST["source"]); $element = Talea\Front\Forms::findElement($app->db(), $source, $_POST["element"], "form");'
            . '$print = (new ReflectionMethod($forms, "fingerprint"))->invoke($forms, new Talea\Core\Antispam($app->db(), $app->settings()), $element, $source, $_POST["back"]);'
            . 'if ($app->db()->lock($app->db()->prefix . "form-" . $print)) { touch($argv[3]); sleep(20); }';
        $this->site()->startProcess([PHP_BINARY, '-r', $code, $this->site()->root, (string) json_encode($fields), $marker]);
        for ($i = 0; $i < 60 && !is_file($marker); $i++) {
            usleep(50_000);
        }
        $locked = is_file($marker);
        $started = microtime(true);
        $this->assertStringContainsString('result=ok', $this->site()->client()->post('/form', $fields)->redirect);
        $this->assertGreaterThan(8, microtime(true) - $started, 'the request waited for the lock of this submission');
        $this->assertTrue($locked, 'the lock was held while the form was sent');
        $this->assertSame(1, $this->enquiries(), 'the enquiry is stored anyway');
    }

    #[Depends('testSetUpTheForms')]
    public function testDifferentContentIsStoredSeparately(): void
    {
        $this->reset();
        $answers = ['who' => 'Jane', 'mail' => 'jane@example.org', 'message' => self::MESSAGE];
        $this->upload($answers, $this->file('plan.txt', 'the plan'));
        $this->upload(['message' => str_replace('oak', 'ash', self::MESSAGE)] + $answers, $this->file('plan.txt', 'the plan'));
        $this->upload($answers, $this->file('plan.txt', 'another plan')); // the same name, other content
        $this->assertSame(3, $this->enquiries());
    }

    #[Depends('testSetUpTheForms')]
    public function testAnswersThatDoNotSayWhoSentThemAreNeverRepeats(): void
    {
        $this->reset();
        foreach ([['topic' => 'Kitchen'], ['who' => 'Jan', 'message' => 'Yes please.']] as $answers) {
            $this->assertStringContainsString('result=ok', $this->send($answers));
            $this->assertStringContainsString('result=ok', $this->send($answers));
        }
        $this->assertSame(4, $this->enquiries(), 'two people behind one address may answer the same');
    }

    #[Depends('testSetUpTheForms')]
    public function testARepeatDoesNotUseUpTheLimit(): void
    {
        $this->reset();
        for ($i = 0; $i < 8; $i++) {
            $this->assertStringContainsString('result=ok', $this->send(['mail' => 'eight@example.org', 'message' => self::MESSAGE]), "send $i");
        }
        $this->assertSame(1, $this->enquiries());
        $this->assertSame(1, (int) $this->site()->value("SELECT COUNT(*) FROM tl_ip_checks WHERE type = 'form'"));
    }

    #[Depends('testSetUpTheForms')]
    public function testTheChecksHoldNoPersonalData(): void
    {
        $this->reset();
        $this->send(['mail' => 'secret@example.org', 'message' => self::MESSAGE]);
        $rows = (string) json_encode($this->site()->rows('SELECT * FROM tl_ip_checks'));
        $this->assertStringNotContainsString('secret@example.org', $rows);
        $this->assertStringNotContainsString('kitchen', $rows);
    }

    #[Depends('testSetUpTheForms')]
    public function testBehindCloudflareTwoVisitorsAreTwoEnquiries(): void
    {
        $this->reset();
        $this->cloudflare();
        $fields = $this->fields(['mail' => 'office@example.org', 'message' => self::MESSAGE]);
        try {
            foreach ([self::VISITOR_A, self::VISITOR_B, self::VISITOR_A] as $visitor) {
                $this->assertStringContainsString('result=ok', $this->site()->client()->post('/form', $fields, $this->through($visitor))->redirect);
            }
        } finally {
            $this->cloudflare(false);
        }
        $this->assertSame(2, $this->enquiries());
    }

    /** An error page after the enquiry was stored: the retry is processed again, so that the notification goes out. */
    #[Depends('testSetUpTheForms')]
    public function testARetryAfterAnErrorIsProcessed(): void
    {
        $this->reset();
        $answers = ['mail' => 'retry@example.org', 'message' => self::MESSAGE, 'news' => '1'];
        $this->site()->exec('ALTER TABLE tl_subscribers RENAME TO tl_subscribers_away'); // the news box fails after the enquiry is stored
        try {
            $this->assertSame(500, $this->site()->client()->post('/form', $this->fields($answers))->status);
        } finally {
            $this->site()->exec('ALTER TABLE tl_subscribers_away RENAME TO tl_subscribers');
        }
        $this->site()->exec('DELETE FROM tl_mail');
        $this->assertStringContainsString('result=ok', $this->send($answers));
        $this->assertSame(2, $this->enquiries());
        $this->assertSame(1, $this->counts('retry@example.org')['deliveries']);
    }

    #[Depends('testSetUpTheForms')]
    public function testTheRepeatGoesToTheThankYouPage(): void
    {
        $this->publish('thanks-form', ['name' => 'Thanks', 'thank_you_page' => '/thanks', 'fields' => [['label' => 'Email', 'type' => 'email', 'name' => 'mail']]]);
        $this->reset();
        $fields = $this->signed('/thanks-form') + ['mail' => 'thanks@example.org'];
        $first = $this->site()->client()->post('/form', $fields)->redirect;
        $this->assertStringContainsString('/thanks?sent=Thanks', $first);
        $this->assertSame($first, $this->site()->client()->post('/form', $fields)->redirect);
        $this->assertSame(1, $this->enquiries());
    }

    #[Depends('testSetUpTheForms')]
    public function testTheRepeatShowsTheSameCalculatorResult(): void
    {
        $this->publish('quote', ['name' => 'Quote', 'calculation' => 'after_contact', 'fields' => [
            ['label' => 'Count', 'type' => 'number', 'unit_price' => '100', 'name' => 'amount'],
            ['label' => 'Email', 'type' => 'email', 'name' => 'mail'],
            ['label' => 'Estimate', 'type' => 'estimate', 'base_price' => '50', 'currency' => '$'],
        ]]);
        $this->reset();
        $fields = $this->signed('/quote') + ['amount' => '3', 'mail' => 'quote@example.org'];
        $first = $this->site()->client()->post('/form', $fields)->redirect;
        $second = $this->site()->client()->post('/form', $fields)->redirect;
        $this->assertStringContainsString('enquiry=', $first);
        $strip = static fn (string $url): string => (string) preg_replace('/&key=[^#&]*/', '', $url); // the key carries the time
        $this->assertSame($strip($first), $strip($second), 'the same result of the same enquiry');
        $this->assertSame(1, $this->enquiries());
        $this->assertStringContainsString('350', $this->site()->client()->get((string) preg_replace('/#.*/', '', $second))->body);
    }

    #[Depends('testSetUpTheForms')]
    public function testAFormThatAddsToACollectionAddsOnce(): void
    {
        $collection = $this->voices();
        $this->publish('say-it', ['name' => 'Voice', 'destination' => 'collection', 'collection' => $collection, 'item_name' => '{Your name}',
            'mapping' => [['target' => 'quote', 'template' => '{Your words}']],
            'fields' => [['label' => 'Your name', 'type' => 'text', 'name' => 'who'], ['label' => 'Your words', 'type' => 'textarea', 'name' => 'words']]]);
        $this->reset();
        $fields = $this->signed('/say-it') + ['who' => 'Anna', 'words' => 'Lovely work, we will come back again.'];
        $items = $this->items();
        $first = $this->site()->client()->post('/form', $fields)->redirect;
        $second = $this->site()->client()->post('/form', $fields)->redirect;
        $this->assertStringContainsString('result=ok', $first);
        $this->assertSame($first, $second);
        $this->assertSame($items + 1, $this->items());
        $this->assertSame(1, (int) $this->site()->value('SELECT COUNT(*) FROM tl_mail'));
    }

    #[Depends('testSetUpTheForms')]
    public function testASecondClickOnAPersonalLinkFormIsTheThankYou(): void
    {
        $collection = $this->voices();
        $this->publish('personal-item', ['name' => 'Personal item', 'access' => 'link', 'destination' => 'collection', 'collection' => $collection, 'item_name' => '{Your name}',
            'mapping' => [['target' => 'quote', 'template' => '{Your name}']], 'fields' => [['label' => 'Your name', 'type' => 'text', 'name' => 'who']]]);
        $this->publish('personal-enquiry', ['name' => 'Personal enquiry', 'access' => 'link', 'fields' => [['label' => 'Your name', 'type' => 'text', 'name' => 'who']]]);
        $this->reset();
        $items = $this->items();
        foreach (['Personal item', 'Personal enquiry'] as $name) {
            $form = (int) $this->site()->value('SELECT form_id FROM tl_forms WHERE name = ?', [$name]);
            $token = bin2hex(random_bytes(16));
            $this->site()->exec('INSERT INTO tl_form_links (form_id, token_hash, email, label, created_at, expires_at) VALUES (?, ?, ?, ?, NOW(), ?)', [$form, hash('sha256', $token), '', 'Eva', '2037-01-01 00:00:00']);
            $fields = $this->signed('/_f/' . $token) + ['link' => $token, 'who' => 'Eva'];
            $first = $this->site()->client()->post('/form', $fields)->redirect;
            $second = $this->site()->client()->post('/form', $fields)->redirect;
            $this->assertStringContainsString('result=ok', $first, $name);
            $this->assertSame($first, $second, "$name: the second click is the thank-you, not a refusal");
        }
        $this->assertSame($items + 1, $this->items());
        $this->assertSame(1, $this->enquiries());
    }

    #[Depends('testSetUpTheForms')]
    public function testACourseRegistration(): void
    {
        $site = $this->site();
        $this->mcpText('create_collection', ['name' => 'Courses test', 'preset' => 'courses']);
        $start = date('Y-m-d', strtotime('+30 days'));
        $this->mcpText('save_collection_item', ['collection' => 'courses-test', 'name' => 'Salsa', 'slug' => 'salsa',
            'values' => ['start' => "$start 18:00", 'end' => "$start 19:30", 'capacity' => '20', 'registration' => 'instant'], 'visible' => true]);
        $find = static function (array $children) use (&$find): ?array {
            foreach ($children as $p) {
                if ($p['type'] === 'form') {
                    return $p;
                }
                if (($found = $find($p['children'] ?? [])) !== null) {
                    return $found;
                }
            }

            return null;
        };
        $form = $find((array) $this->site()->mcpResult('get_build', ['collection' => 'courses-test'])['build']['children']);
        $this->assertNotNull($form, 'the template has its registration form');
        $record = isset($form['content']['form']) ? ['form' => $form['content']['form']] : ['collection' => 'courses-test'];
        if (isset($record['form'])) {
            $form = $find((array) $this->site()->mcpResult('get_build', $record)['build']['children']);
        }
        $fields = $form['content']['fields'];
        foreach ($fields as &$field) {
            if ($field['type'] === 'email') {
                $field['required'] = false;
            }
        }
        unset($field);
        $fields[] = ['label' => 'Document', 'type' => 'file', 'accept' => 'any', 'name' => 'document'];
        $this->mcpText('edit_build', $record + ['publish' => true, 'operations' => [['op' => 'update', 'id' => $form['id'], 'content' => ['fields' => $fields]]]]);
        $site->clearPageCache();
        $this->reset();

        $page = $site->client()->get('/courses-test/salsa');
        $names = FormNames::of($page->body, $page->field('element'));
        $this->assertContains('document', $names);
        $signed = $this->signed('/courses-test/salsa');
        $send = function (array $answers, ?string $file = null) use ($signed, $names): string {
            $fields = $signed + FormNames::map($answers, $names);

            return $this->site()->client()->upload('/form', $fields, $file === null ? [] : ['document' => $file])->redirect;
        };

        // with an e-mail the course knows the person itself: one registration, the second answer as a new one and the "already" mail
        $file = $this->file('medical.txt', 'note');
        $answers = ['p0' => 'Anna', 'p1' => 'anna@example.com', 'p3' => '1'];
        $this->assertStringContainsString('result=registered', $send($answers, $file));
        $this->assertStringContainsString('result=registered', $send($answers, $file));
        $this->assertSame(1, $this->enquiries());
        $this->assertSame(1, (int) $site->value("SELECT COUNT(*) FROM tl_mail WHERE subject LIKE 'Already registered%'"), 'the address is told, as before');
        $this->assertSame(1, $this->storedFiles(), 'a registration that stores nothing keeps no file');

        // without an e-mail only the memory of the submission stands between a double click and two seats
        $this->reset();
        $answers = ['p0' => 'Bob', 'p2' => '+44 20 7946 0958', 'p3' => '1'];
        $first = $send($answers);
        $this->assertStringContainsString('result=registered', $first);
        $this->assertSame($first, $send($answers));
        $this->assertSame(1, $this->enquiries());
    }

    // ---- helpers

    /** @param array<string, mixed> $content the content of the form element of a new page */
    private function publish(string $slug, array $content): void
    {
        $created = $this->site()->mcpConfirmedResult('create_page', ['title' => ucfirst($slug), 'slug' => $slug, 'visible' => true]);
        $this->mcpText('save_build', ['id' => $created['id'], 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [['type' => 'form', 'content' => $content]]]]]]);
        $this->site()->clearPageCache();
    }

    private function voices(): string
    {
        if ($this->site()->value('SELECT COUNT(*) FROM tl_collections WHERE slug = ?', ['voices']) == 0) {
            $this->mcpText('create_collection', ['name' => 'Voices', 'preset' => 'references']);
        }

        return $this->site()->publicId('collections', (int) $this->site()->value("SELECT collection_id FROM tl_collections WHERE slug = 'voices'"));
    }

    /** The hidden fields a form on the page carries, signed as if it had been drawn ten seconds ago. @return array<string, string> */
    private function signed(string $path): array
    {
        $this->site()->clearPageCache();
        $page = $this->site()->client()->get($path);
        $fields = ['source' => $page->field('source'), 'element' => $page->field('element'), 'back' => $path];
        $this->assertNotSame('', $fields['element'], "$path has a form");

        return $fields + $this->signedFields('form|' . $fields['source'] . '|' . $fields['element']);
    }

    /** No enquiries, mail, deliveries, files or counters of an earlier test. */
    private function reset(): void
    {
        foreach (['tl_enquiries', 'tl_mail', 'tl_webhook_deliveries', 'tl_subscribers', 'tl_ip_checks'] as $table) {
            $this->site()->exec("DELETE FROM $table");
        }
        foreach ($this->attachments() as $file) {
            unlink($file);
        }
    }

    /** @param array<string, string> $answers @return array<string, string> */
    private function fields(array $answers): array
    {
        return self::$signed + $answers;
    }

    /** @param array<string, string> $answers */
    private function send(array $answers): string
    {
        return $this->site()->client()->post('/form', $this->fields($answers))->redirect;
    }

    /** @param array<string, string> $answers */
    private function upload(array $answers, string $file): string
    {
        return $this->site()->client()->upload('/form', $this->fields($answers), ['document' => $file])->redirect;
    }

    private function file(string $name, string $content): string
    {
        $path = $this->site()->workDir('uploads') . '/' . $name;
        file_put_contents($path, $content);

        return $path;
    }

    private function enquiries(): int
    {
        return (int) $this->site()->value('SELECT COUNT(*) FROM tl_enquiries');
    }

    private function items(): int
    {
        return (int) $this->site()->value('SELECT COUNT(*) FROM tl_collection_items');
    }

    /** @return list<string> */
    private function attachments(): array
    {
        return glob($this->site()->path('storage/attachments') . '/*/*/*') ?: [];
    }

    private function storedFiles(): int
    {
        return count($this->attachments());
    }

    /** @return array<string, int> what one submission of $email left behind */
    private function counts(string $email): array
    {
        $mail = fn (string $recipient, string $subject): int => (int) $this->site()->value('SELECT COUNT(*) FROM tl_mail WHERE recipient = ? AND subject LIKE ?', [$recipient, $subject]);

        return [
            'enquiries' => $this->enquiries(),
            'notifications' => $mail('owner@example.test', '%'),
            'replies' => $mail($email, 'Confirmation%'),
            'deliveries' => (int) $this->site()->value('SELECT COUNT(*) FROM tl_webhook_deliveries'),
            'news' => $mail($email, 'Confirm your subscription%'),
            'files' => $this->storedFiles(),
        ];
    }
}
