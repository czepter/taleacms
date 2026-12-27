<?php

declare(strict_types=1);

namespace Talea\Tests\Site\FormsHygiene;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * A page with several newsletter sign-ups (above and below a contact form, and one in the footer): the answer of a sign-up (Front\Endpoints
 * /subscribe names the sent one in `signup`) shows only at that sign-up, for every result, and never goes into the page cache.
 */
#[Group('site')]
final class NewsletterMessagePlaceTest extends SiteTestCase
{
    private const array RESULTS = ['ok', 'error', 'expired', 'too_fast', 'verification', 'limit', 'captcha'];

    /** @var list<string> the anchors of the sign-ups: top, bottom, footer */
    private static array $anchors = [];

    public function testSetUpThePage(): void
    {
        $site = $this->site();
        $site->setting('extensions', $site->settingValue('extensions') . ',newsletter_signup');
        foreach (['mail_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => '9', 'smtp_encryption' => 'none', 'smtp_user' => '', 'page_cache' => '1'] as $name => $value) {
            $site->setting($name, $value);
        }
        $created = $site->mcpConfirmedResult('create_page', ['title' => 'Sign-ups', 'slug' => 'signups', 'visible' => true]);
        $site->mcpResult('save_build', ['id' => $created['id'], 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [
            ['type' => 'newsletter_signup'],
            ['type' => 'form', 'content' => ['name' => 'Contact', 'fields' => [['label' => 'Email', 'type' => 'email', 'name' => 'mail', 'required' => true]]]],
            ['type' => 'newsletter_signup'],
        ]]]]]);
        $site->mcpResult('save_build', ['part' => 'footer', 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'tag' => 'footer', 'children' => [['type' => 'newsletter_signup']]]]]]);
        $site->clearPageCache();
        $body = $site->client()->get('/signups')->body;
        preg_match_all('#<form[^>]*class="tl-newsletter"[^>]*>.*?name="anchor" value="([^"]*)"#s', $body, $m);
        self::$anchors = $m[1];
        $this->assertCount(3, self::$anchors, 'three sign-ups on the page');
        $this->assertCount(3, array_unique(self::$anchors), 'each with its own anchor');
        $this->assertStringContainsString('<footer', substr($body, (int) strpos($body, 'value="' . self::$anchors[2] . '"') - 4000, 4000), 'the third is in the footer');
    }

    #[Depends('testSetUpThePage')]
    public function testEveryResultShowsAtTheSentSignUpOnly(): void
    {
        foreach (self::RESULTS as $result) {
            foreach (self::$anchors as $anchor) {
                $this->assertSame([$anchor], $this->noticedAt('/signups?subscription=' . $result . '&signup=' . $anchor), "$result sent from $anchor");
            }
        }
    }

    #[Depends('testSetUpThePage')]
    public function testWithoutAKnownSignUpNoneShowsIt(): void
    {
        foreach (['', '&signup=nl-nothere', '&signup=' . rawurlencode('"><b>x</b>'), '&signup=' . str_repeat('a', 80)] as $signup) {
            $page = $this->site()->client()->get('/signups?subscription=error' . $signup)->body;
            $this->assertSame([], $this->noticedAt('/signups?subscription=error' . $signup), "no message for “{$signup}”");
            $this->assertStringNotContainsString('<b>x</b>', $page, 'the parameter is not printed');
        }
    }

    #[Depends('testSetUpThePage')]
    public function testASignUpLeadsBackToItself(): void
    {
        $site = $this->site();
        foreach (self::$anchors as $anchor) {
            $site->exec('DELETE FROM tl_ip_checks');
            $fields = $this->fieldsOf($anchor);
            sleep(1); // past the shortest time the bot protection allows (TALEA_ANTISPAM_MIN=1)
            $answer = $site->client()->post('/subscribe', $fields + ['email' => 'test@example', 'website' => '']);
            $this->assertStringEndsWith('/signups?subscription=error&signup=' . $anchor . '#' . $anchor, $answer->redirect, "the wrong address from $anchor");
            $this->assertSame([$anchor], $this->noticedAt((string) preg_replace('/^https?:\/\/[^\/]+|#.*$/', '', $answer->redirect)));
        }
        $answer = $site->client()->post('/subscribe', ['anchor' => '"><b>', 'back' => '/signups', 'email' => 'test@example']);
        $this->assertStringEndsWith('/signups?subscription=verification', $answer->redirect, 'a strange anchor is left out');
    }

    #[Depends('testSetUpThePage')]
    public function testTheMessageNeverGoesIntoThePageCache(): void
    {
        $site = $this->site();
        $site->clearPageCache();
        $this->assertSame([self::$anchors[1]], $this->noticedAt('/signups?subscription=ok&signup=' . self::$anchors[1]));
        $first = $site->client()->get('/signups');
        $second = $site->client()->get('/signups');
        $this->assertSame('talea', $second->headers['x-cache'] ?? '', 'the page itself is cached');
        foreach ([$first, $second] as $page) {
            $this->assertStringNotContainsString('class="tl-newsletter-notice"', $page->body, 'without a message');
        }
    }

    /** The anchors of the sign-ups that show a message on $path. @return list<string> */
    private function noticedAt(string $path): array
    {
        $body = $this->site()->client()->get($path)->body;
        preg_match_all('#<form[^>]*class="tl-newsletter"[^>]*>.*?</form>#s', $body, $forms);
        $noticed = [];
        foreach ($forms[0] as $form) {
            if (str_contains($form, 'tl-newsletter-notice')) {
                $noticed[] = preg_match('/name="anchor" value="([^"]*)"/', $form, $m) ? $m[1] : '?';
            }
        }
        $this->assertSame(substr_count($body, 'class="tl-newsletter-notice"'), count($noticed), 'no message outside a sign-up');

        return $noticed;
    }

    /** @return array<string, string> the hidden fields of the sign-up with this anchor */
    private function fieldsOf(string $anchor): array
    {
        $body = $this->site()->client()->get('/signups')->body;
        preg_match_all('#<form[^>]*class="tl-newsletter"[^>]*>.*?</form>#s', $body, $forms);
        foreach ($forms[0] as $form) {
            if (str_contains($form, 'name="anchor" value="' . $anchor . '"')) {
                preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $form, $hidden, PREG_SET_ORDER);
                $fields = [];
                foreach ($hidden as $h) {
                    $fields[$h[1]] = html_entity_decode($h[2]);
                }

                return $fields;
            }
        }
        $this->fail("no sign-up with the anchor $anchor");
    }
}
