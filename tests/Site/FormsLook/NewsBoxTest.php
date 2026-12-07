<?php

declare(strict_types=1);

namespace Talea\Tests\Site\FormsLook;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * The news box of a form (Builder\FormNews, field type "news"): one optional box with the owner's wording, never pre-ticked, never required; a tick
 * only sends the confirmation e-mail (double opt-in), and the wording, the page and the form are kept as the proof of the consent and shown in
 * Subscribers, the CSV and the personal data export.
 */
#[Group('site')]
final class NewsBoxTest extends SiteTestCase
{
    use SiteHelpers;

    private const string WORDING = 'Yes, send me news from Example by e-mail.';

    private static string $form = '';

    /** Submits the form of the page like a browser (after the antispam minimum time). @param array<string, string> $answers */
    private function submit(array $answers): string
    {
        $site = $this->site();
        $site->exec("DELETE FROM tl_ip_checks WHERE type IN ('form', 'subscribe')");
        $site->clearPageCache();
        $visitor = $site->client();
        $page = $visitor->get('/contact-us');
        sleep(1);

        return $visitor->post('/form', ['source' => $page->field('source'), 'element' => $page->field('element'), 'back' => '/contact-us', 'as_time' => $page->field('as_time'), 'as_signature' => $page->field('as_signature')] + $answers)->redirect;
    }

    private function subscriber(string $email): string
    {
        return $this->sqlRow("SELECT status, consent_text, consent_page, consent_form FROM tl_subscribers WHERE email = '$email'");
    }

    public function testTheBoxIsOptionalAndNeverTickedAndNeverRequired(): void
    {
        $site = $this->site();
        $site->setting('extensions', $site->settingValue('extensions') . ',newsletter_signup');
        foreach (['mail_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => '9', 'smtp_encryption' => 'none', 'smtp_user' => ''] as $key => $value) {
            $site->setting($key, $value); // nothing listens: the mail stays in the queue with its text, which the test reads
        }
        $created = $this->call('create_page', ['title' => 'Contact us', 'slug' => 'contact-us', 'visible' => true]);
        $saved = $this->call('save_build', ['id' => $created['id'], 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [['type' => 'form', 'content' => [
            'name' => 'Contact', 'fields' => [
                ['label' => 'Name', 'type' => 'text', 'required' => true, 'name' => 'name'],
                ['label' => 'Email', 'type' => 'email', 'required' => true, 'name' => 'email'],
                ['label' => self::WORDING, 'type' => 'news', 'required' => true, 'name' => 'news'],
                ['label' => 'Also this', 'type' => 'news', 'name' => 'news2'],
            ],
        ]]]]]]]);
        $errors = implode(' ', (array) ($saved['errors'] ?? []));
        $this->assertStringContainsString('always optional', $errors, 'a required news box is made optional and the author is told');
        $this->assertStringContainsString('one news box', $errors, 'a second one is removed');
        self::$form = $this->sql('SELECT public_id FROM tl_forms');

        $html = $site->client()->get('/contact-us')->body;
        $this->assertSame(1, preg_match('/<input type="checkbox" name="news"([^>]*)>/', $html, $m), 'the box is on the page');
        $this->assertStringNotContainsString('checked', $m[1], 'never pre-ticked');
        $this->assertStringNotContainsString('required', $m[1], 'never required');
        $this->assertStringContainsString(self::WORDING, $html, 'with the owner\'s wording');
        $this->assertStringNotContainsString('name="news2"', $html);
    }

    #[Depends('testTheBoxIsOptionalAndNeverTickedAndNeverRequired')]
    public function testWithoutATickNobodyIsSignedUp(): void
    {
        $site = $this->site();
        $sent = $this->submit(['name' => 'Anna', 'email' => 'anna@example.org']);
        $this->assertStringContainsString('result=ok', $sent);
        $this->assertSame('', $this->subscriber('anna@example.org'));
        $this->assertSame(0, (int) $site->value("SELECT COUNT(*) FROM tl_mail WHERE recipient = 'anna@example.org' AND subject LIKE 'Confirm your subscription%'"));
    }

    #[Depends('testWithoutATickNobodyIsSignedUp')]
    public function testATickSendsTheConfirmationAndKeepsTheProof(): void
    {
        $site = $this->site();
        $sent = $this->submit(['name' => 'Ben', 'email' => 'Ben@Example.org', 'news' => '1']);
        $this->assertStringContainsString('result=ok', $sent, 'the enquiry is accepted as always');
        $this->assertSame(1, (int) $site->value("SELECT COUNT(*) FROM tl_enquiries WHERE email = 'Ben@Example.org'"));
        $this->assertSame('0|' . self::WORDING . '|/contact-us|Contact', $this->subscriber('ben@example.org'), 'an unconfirmed subscriber, with the wording, the page and the form as the proof');
        $mail = (string) $site->value("SELECT body FROM tl_mail WHERE recipient = 'Ben@Example.org' AND subject LIKE 'Confirm your subscription%'");
        $this->assertStringContainsString('subscribe?confirm=', $mail, 'the confirmation link is sent');
    }

    #[Depends('testATickSendsTheConfirmationAndKeepsTheProof')]
    public function testTheTickIsNotASubscriptionUntilTheLinkIsFollowed(): void
    {
        $site = $this->site();
        $this->assertSame(0, (int) $site->value('SELECT COUNT(*) FROM tl_subscribers WHERE status = 1'), 'not confirmed: not a subscriber, no newsletter');
        $token = (string) $site->value("SELECT token FROM tl_subscribers WHERE email = 'ben@example.org'");
        $site->client()->post('/subscribe?confirm=' . $token, []);
        $this->assertSame('1|' . self::WORDING . '|/contact-us|Contact', $this->subscriber('ben@example.org'), 'confirmed, the proof stays');
    }

    #[Depends('testTheTickIsNotASubscriptionUntilTheLinkIsFollowed')]
    public function testTheProofIsShownInSubscribersTheCsvAndThePersonalDataExport(): void
    {
        $site = $this->site();
        $list = $site->admin()->get('/admin.php?module=subscribers')->body;
        $this->assertStringContainsString('Ticked at the form “Contact”', $list);
        $this->assertStringContainsString(self::WORDING, $list);
        $csv = $site->admin()->get('/admin.php?module=subscribers&action=csv')->body;
        $this->assertStringContainsString('Consent: wording', $csv);
        $this->assertStringContainsString('"' . self::WORDING . '";/contact-us;Contact', $csv);
        $export = $site->php('$app = new Talea\\Core\\App(require "config.php"); echo Talea\\Core\\PersonalData::export($app, "ben@example.org");');
        $this->assertSame([self::WORDING, '/contact-us', 'Contact'], array_values(array_intersect_key((array) json_decode($export, true)['subscriber'], array_flip(['consent_text', 'consent_page', 'consent_form']))), 'the personal data export carries it');
    }

    #[Depends('testTheProofIsShownInSubscribersTheCsvAndThePersonalDataExport')]
    public function testAnErasedAddressIsNotWrittenToEvenWithATick(): void
    {
        $site = $this->site();
        $site->php('$app = new Talea\Core\App(require "config.php"); Talea\Core\Suppression::add($app->db(), "erased@example.org", Talea\Core\Suppression::ERASED);');
        $this->submit(['name' => 'Eve', 'email' => 'erased@example.org', 'news' => '1']);
        $this->assertSame('', $this->subscriber('erased@example.org'));
        $this->assertSame(0, (int) $site->value("SELECT COUNT(*) FROM tl_mail WHERE recipient = 'erased@example.org' AND subject LIKE 'Confirm your subscription%'"));
    }

    public function testTheBoxIsRemovedFromAFormWithoutAnEmailField(): void
    {
        $result = $this->call('edit_build', ['form' => self::$form, 'publish' => true, 'operations' => [['op' => 'update',
            'id' => $this->call('get_build', ['form' => self::$form])['build']['children'][0]['id'], 'content' => ['fields' => [
                ['label' => 'Name', 'type' => 'text'], ['label' => self::WORDING, 'type' => 'news']]]]]]);
        $this->assertStringContainsString('needs an e-mail field', json_encode($result, JSON_UNESCAPED_UNICODE) ?: '');
    }
}
