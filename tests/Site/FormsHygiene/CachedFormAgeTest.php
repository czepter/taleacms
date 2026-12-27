<?php

declare(strict_types=1);

namespace Talea\Tests\Site\FormsHygiene;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\FormNames;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * A page with a signed form (Core\Antispam::fields) that a visitor gets from the page cache (Front\Cache) must still send on the first
 * try, however long ago the cache stored it. Ageing is simulated: the stored file is rewritten as the server would have drawn it
 * $seconds ago (every form's time and signature moved back, the file's time too), no real waiting.
 */
#[Group('site')]
final class CachedFormAgeTest extends SiteTestCase
{
    use McpHelpers;

    public function testSetUpThePage(): void
    {
        $site = $this->site();
        $site->setting('extensions', $site->settingValue('extensions') . ',newsletter_signup');
        foreach (['mail_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => '9', 'smtp_encryption' => 'none', 'smtp_user' => '', 'site_email' => 'owner@example.test'] as $name => $value) {
            $site->setting($name, $value);
        }
        $created = $site->mcpConfirmedResult('create_page', ['title' => 'Aged', 'slug' => 'aged', 'visible' => true]);
        $this->mcpText('save_build', ['id' => $created['id'], 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [
            ['type' => 'form', 'content' => ['name' => 'Aged', 'fields' => [
                ['label' => 'Email', 'type' => 'email', 'name' => 'mail'],
                ['label' => 'Message', 'type' => 'textarea', 'name' => 'message'],
                ['label' => 'Attachment', 'type' => 'file', 'name' => 'attachment'],
            ]]],
            ['type' => 'newsletter_signup'],
        ]]]]]);
        $site->clearPageCache();
        $page = $site->client()->get('/aged');
        $this->assertNotSame('', $page->field('element'), 'the page has the form');
        $this->assertStringContainsString('action="/subscribe"', $page->body, 'and the newsletter sign-up');
    }

    #[Depends('testSetUpThePage')]
    public function testAPageCachedAMinuteAgoSends(): void
    {
        $this->assertSent($this->cachedAged(60));
    }

    #[Depends('testSetUpThePage')]
    public function testAPageCachedFiftyMinutesAgoSendsFromTheCache(): void
    {
        $this->assertSent($this->cachedAged(50 * 60), 'talea');
    }

    #[Depends('testSetUpThePage')]
    public function testAPageCachedFiveHoursAgoStillSendsOnTheFirstTry(): void
    {
        $this->assertSent($this->cachedAged(5 * 3600), '');
    }

    #[Depends('testSetUpThePage')]
    public function testAPageCachedTwentyThreeHoursAgoStillSendsOnTheFirstTry(): void
    {
        $this->assertSent($this->cachedAged(23 * 3600), '');
    }

    #[Depends('testSetUpThePage')]
    public function testThePageCarriesTheLimitOfItsForms(): void
    {
        $this->cachedAged(0);
        $header = json_decode(explode("\n", (string) file_get_contents($this->storedForm()), 2)[0], true);
        $this->assertSame(\Talea\Core\Antispam::CACHED_AT_MOST, $header['lifetime'] ?? null, 'the stored page says how long it may be served');
    }

    #[Depends('testSetUpThePage')]
    public function testAPageWithoutAFormKeepsItsCacheTime(): void
    {
        $site = $this->site();
        $site->clearPageCache();
        $site->client()->get('/about-us');
        $file = '';
        foreach (glob($site->path('storage/cache/pages') . '/*.html') ?: [] as $candidate) {
            $file = str_contains((string) file_get_contents($candidate), 'About us') ? $candidate : $file;
        }
        $this->assertNotSame('', $file, 'the page is stored');
        $this->assertArrayNotHasKey('lifetime', json_decode(explode("\n", (string) file_get_contents($file), 2)[0], true), 'no limit of its own');
        touch($file, time() - 5 * 3600);
        $this->assertSame('talea', $site->client()->get('/about-us')->headers['x-cache'] ?? '', 'five hours old, still served from the cache');
    }

    #[Depends('testSetUpThePage')]
    public function testAnOutdatedCopyIsNotConfirmedWithA304(): void
    {
        $site = $this->site();
        $fresh = $this->cachedAged(0);
        $etag = $fresh->headers['etag'] ?? '';
        $this->assertNotSame('', $etag);
        $this->assertSame(304, $site->client()->get('/aged', ['If-None-Match: ' . $etag])->status, 'a copy within the limit is confirmed');

        $file = $this->storedForm();
        file_put_contents($file, $this->drawnEarlier((string) file_get_contents($file), 2 * 3600));
        touch($file, time() - 2 * 3600);
        $again = $site->client()->get('/aged', ['If-None-Match: ' . '"' . substr(md5($file . filemtime($file)), 0, 16) . '"']);
        $this->assertSame(200, $again->status, 'a copy past the limit is sent again, not confirmed');
        $this->assertGreaterThan(time() - 120, (int) $this->hidden($this->formOf($again, '/form'), 'as_time'), 'with a new signature');
    }

    #[Depends('testSetUpThePage')]
    public function testAForgedSignatureIsStillRefused(): void
    {
        $page = $this->cachedAged(60);
        $forged = new Response($page->status, (string) preg_replace('/name="as_signature" value="[0-9a-f]{8}/', 'name="as_signature" value="00000000', $page->body), $page->redirect, $page->headers);
        $this->assertSame('verification', preg_match('/result=(\w+)/', $this->sendForm($forged, 'forged@example.org'), $m) ? $m[1] : '?');
        $this->assertSame('verification', preg_match('/subscription=(\w+)/', $this->subscribe($forged, 'forged-news@example.org'), $m) ? $m[1] : '?', 'a wrong signature is not a wrong address');
        $this->assertSame(0, (int) $this->site()->value("SELECT COUNT(*) FROM tl_subscribers WHERE email = 'forged-news@example.org'"), 'no subscriber stored');
        $this->assertSame(0, (int) $this->site()->value("SELECT COUNT(*) FROM tl_enquiries WHERE email = 'forged@example.org'"), 'nothing stored');
    }

    #[Depends('testSetUpThePage')]
    public function testARefusedSendWithAFileAsksForTheFileAgain(): void
    {
        $site = $this->site();
        $page = $this->cachedAged(60);
        $forged = new Response($page->status, (string) preg_replace('/name="as_signature" value="[0-9a-f]{8}/', 'name="as_signature" value="00000000', $page->body), $page->redirect, $page->headers);
        $file = $site->path('storage/plan.txt');
        file_put_contents($file, 'A plan.');
        $form = $this->formOf($forged, '/form');
        $element = $this->hidden($form, 'element');
        $fields = ['source' => $this->hidden($form, 'source'), 'element' => $element, 'back' => '/aged', 'as_time' => $this->hidden($form, 'as_time'), 'as_signature' => $this->hidden($form, 'as_signature')]
            + FormNames::map(['p0' => 'file@example.org'], FormNames::of($forged->body, $element));
        $back = $site->client()->upload('/form?form=' . rawurlencode($element), $fields, [FormNames::of($forged->body, $element)[2] => [$file, 'text/plain', 'plan.txt']])->redirect;
        $this->assertStringContainsString('result=verification&file=1', $back, 'the refusal says a file came along');
        $this->assertStringContainsString('Please choose your file again too.', $site->client()->get(parse_url($back, PHP_URL_PATH) . '?' . parse_url($back, PHP_URL_QUERY))->body, 'and the message above the form asks for it');
        $this->assertStringNotContainsString('file=1', $this->sendForm($forged, 'nofile@example.org'), 'without a file nothing is asked');
        $this->assertStringNotContainsString('Please choose your file again too.', $site->client()->get('/aged?form=' . rawurlencode($element) . '&result=verification')->body);
    }

    #[Depends('testSetUpThePage')]
    public function testAnExpiredContactFormAsksOnlyToSendItAgain(): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_ip_checks');
        $site->clearPageCache();
        $page = $site->client()->get('/aged');
        $old = new Response($page->status, $this->drawnEarlier($page->body, 5 * 3600), $page->redirect, $page->headers);
        $back = $this->sendForm($old, 'late@example.org');
        $this->assertStringContainsString('result=expired', $back, 'a form open too long has its own code');
        $this->assertSame(0, (int) $site->value("SELECT COUNT(*) FROM tl_enquiries WHERE email = 'late@example.org'"), 'and is still refused');
        $shown = $site->client()->get(parse_url($back, PHP_URL_PATH) . '?' . parse_url($back, PHP_URL_QUERY))->body;
        $this->assertStringContainsString('The form was open too long. Your entries are still there, please send it again.', $shown);
        $this->assertStringNotContainsString('Reload the page', $shown, 'sending again is enough, no reload');
    }

    #[Depends('testSetUpThePage')]
    public function testAnExpiredNewsletterFormSaysSoInsteadOfBlamingTheAddress(): void
    {
        $site = $this->site();
        $site->clearPageCache();
        $page = $site->client()->get('/aged');
        $old = new Response($page->status, $this->drawnEarlier($page->body, 5 * 3600), $page->redirect, $page->headers);
        $back = $this->subscribe($old, 'late-news@example.org');
        $this->assertStringContainsString('subscription=expired', $back);
        $this->assertStringContainsString('The form has expired. Reload the page and try again.', $site->client()->get((string) preg_replace('/^https?:\/\/[^\/]+|#.*$/', '', $back))->body, 'at the sign-up that was sent');
    }

    /** The contact form and the newsletter of the page both go through on the first try. $cache: 'talea' from the cache, '' drawn anew. */
    private function assertSent(Response $page, ?string $cache = null): void
    {
        if ($cache !== null) {
            $this->assertSame($cache, $page->headers['x-cache'] ?? '', $cache === '' ? 'a copy past the limit is drawn anew' : 'the page came from the cache');
        }
        if (($page->headers['x-cache'] ?? '') === '') {
            sleep(2); // a new drawing: the visitor fills it in, past the shortest time the bot protection allows (TALEA_ANTISPAM_MIN=1)
        }
        $this->assertSame(['form' => 'ok', 'newsletter' => 'ok'], [
            'form' => preg_match('/result=(\w+)/', $this->sendForm($page, 'visitor@example.org'), $m) ? $m[1] : '?',
            'newsletter' => preg_match('/subscription=(\w+)/', $this->subscribe($page, 'news@example.org'), $m) ? $m[1] : '?',
        ]);
    }

    /** A first visit stores the page; then the stored file is made $seconds old and the page fetched again (from the cache when it is still served). */
    private function cachedAged(int $seconds): Response
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_ip_checks');
        $site->clearPageCache();
        $site->client()->get('/aged');
        $this->assertSame('talea', $site->client()->get('/aged')->headers['x-cache'] ?? '', 'the page is in the cache');
        $files = glob($site->path('storage/cache/pages') . '/*.html') ?: [];
        $aged = 0;
        foreach ($files as $file) {
            $content = (string) file_get_contents($file);
            if (!str_contains($content, 'name="as_signature"')) {
                continue;
            }
            file_put_contents($file, $this->drawnEarlier($content, $seconds));
            touch($file, time() - $seconds);
            $aged++;
        }
        $this->assertSame(1, $aged, 'one stored page with signed forms');

        return $site->client()->get('/aged');
    }

    /** The stored file of the page with the forms. */
    private function storedForm(): string
    {
        foreach (glob($this->site()->path('storage/cache/pages') . '/*.html') ?: [] as $file) {
            if (str_contains((string) file_get_contents($file), 'name="as_signature"')) {
                return $file;
            }
        }
        $this->fail('no stored page with a form');
    }

    /** Every form of the stored page as the server would have signed it $seconds earlier. */
    private function drawnEarlier(string $content, int $seconds): string
    {
        $key = $this->site()->settingValue('secret_key');

        return (string) preg_replace_callback('#<form\b[^>]*>.*?</form>#s', function (array $form) use ($key, $seconds): string {
            if (!preg_match('/name="as_time" value="(\d+)"/', $form[0], $time)) {
                return $form[0];
            }
            $source = preg_match('/name="source" value="([^"]*)"/', $form[0], $m) ? html_entity_decode($m[1]) : '';
            $element = preg_match('/name="element" value="([^"]*)"/', $form[0], $m) ? html_entity_decode($m[1]) : '';
            $purpose = str_contains($form[0], 'action="/subscribe"') ? 'subscribe' : 'form|' . $source . '|' . $element;
            $earlier = (string) ((int) $time[1] - $seconds);
            $signed = (string) preg_replace('/name="as_time" value="\d+"/', 'name="as_time" value="' . $earlier . '"', $form[0]);

            return (string) preg_replace('/name="as_signature" value="[0-9a-f]+"/', 'name="as_signature" value="' . hash_hmac('sha256', $purpose . '|' . $earlier, $key) . '"', $signed);
        }, $content);
    }

    private function formOf(Response $page, string $action): string
    {
        $this->assertSame(1, preg_match('#<form\b[^>]*action="' . preg_quote($action, '#') . '[^"]*"[^>]*>.*?</form>#s', $page->body, $m), "the page has a form to $action");

        return $m[0];
    }

    private function hidden(string $form, string $name): string
    {
        return preg_match('/name="' . preg_quote($name, '/') . '" value="([^"]*)"/', $form, $m) ? html_entity_decode($m[1]) : '';
    }

    private function sendForm(Response $page, string $email): string
    {
        $form = $this->formOf($page, '/form');
        $element = $this->hidden($form, 'element');
        $fields = ['source' => $this->hidden($form, 'source'), 'element' => $element, 'back' => '/aged', 'as_time' => $this->hidden($form, 'as_time'), 'as_signature' => $this->hidden($form, 'as_signature')];

        return $this->site()->client()->post('/form', $fields + FormNames::map(['p0' => $email, 'p1' => 'Hello from an old page.'], FormNames::of($page->body, $element)))->redirect;
    }

    private function subscribe(Response $page, string $email): string
    {
        $form = $this->formOf($page, '/subscribe');

        return $this->site()->client()->post('/subscribe', ['email' => $email, 'back' => '/aged', 'anchor' => $this->hidden($form, 'anchor'),
            'as_time' => $this->hidden($form, 'as_time'), 'as_signature' => $this->hidden($form, 'as_signature')])->redirect;
    }
}
