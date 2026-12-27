<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Front;

use PHPUnit\Framework\TestCase;
use Talea\Front\Seo;

final class SeoTest extends TestCase
{
    /** FAQ */
    public function testFaq(): void
    {
        $this->assertSame([['Kdy to začne?', 'V pondělí.'], ['Kolik to stojí?', 'Nic.']], Seo::faq("Kdy to začne?\nV pondělí.\n\nKolik to stojí?\nNic."), 'Seo::faq: question and answer pairs'); // check-english: allow
        $this->assertSame([], Seo::faq(null), 'Seo::faq: empty input');
    }

    /** marketing codes and consent */
    public function testMarketingCodesAndConsent(): void
    {
        $this->assertSame('<script src="x.js"></script>', \Talea\Front\Seo::deferUntilConsent('<script src="x.js"></script>', 'none'), 'Seo::deferUntilConsent: without a bar unchanged');
        $this->assertSame('<template data-consent="marketing"><ins></ins><script>a()</script></template>', \Talea\Front\Seo::deferUntilConsent('<ins></ins><script>a()</script>', 'builtin'), 'Seo::deferUntilConsent: the built-in bar wraps in <template>');
        $this->assertSame('<ins></ins><script type="text/plain" data-cookieconsent="marketing" async src="x.js"></script><script type="application/json">{}</script>', \Talea\Front\Seo::deferUntilConsent('<ins></ins><SCRIPT async src="x.js"></script><script type="application/json">{}</script>', 'external'), 'Seo::deferUntilConsent: an external service gets marked scripts');
    }

    public function testDescriptionAndSecurityTxt(): void
    {
        // 2.1: a page without its own description gets the start of its first longer paragraph
        $this->assertSame(['We build kitchens & bathrooms in Zlín and around it since 1998.', '', 160], [\Talea\Front\Kernel::descriptionFrom('<h1>Hi</h1><p>Short.</p><p class="x">We build <strong>kitchens</strong> &amp; bathrooms in Zlín   and around it since 1998.</p><p>Later text that is long enough to be picked but comes second.</p>'), // check-english: allow
            \Talea\Front\Kernel::descriptionFrom('<p>tiny</p>'), mb_strlen(\Talea\Front\Kernel::descriptionFrom('<p>' . str_repeat('word ', 80) . '</p>'))], '2.1: description from the first longer paragraph'); // check-english: allow
        // 2.1: security.txt (RFC 9116) from the Security contact setting
        $this->assertSame(["Contact: mailto:security@example.com\nExpires: 2027-03-23T00:00:00Z\nPreferred-Languages: en, de\nCanonical: https://example.com/.well-known/security.txt\n",
            "Contact: https://example.com/security\nExpires: 2027-03-23T00:00:00Z\nCanonical: https://example.com/web/.well-known/security.txt\n"], [\Talea\Front\Seo::securityTxt('security@example.com', 'https://example.com/', ['en', 'de'], 1790000000),
            \Talea\Front\Seo::securityTxt('https://example.com/security', 'https://example.com/web', [], 1790000000)], '2.1: security.txt');
    }

    public function testHeadSkipsShareImageGenerationOnNoindexAndPrivatePages(): void
    {
        if (!\Talea\Front\ShareImage::available()) {
            $this->markTestSkipped('GD with FreeType is required for ShareImage');
        }
        $db = (new \ReflectionClass(\Talea\Core\Db::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(\Talea\Core\Db::class, 'prefix'))->setValue($db, 'tl_');
        (new \ReflectionProperty(\Talea\Core\Db::class, 'installPrefix'))->setValue($db, 'tl_');
        $settings = (new \ReflectionClass(\Talea\Core\Settings::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(\Talea\Core\Settings::class, 'values'))->setValue($settings, [
            'site_name' => 'Share Image Test',
            'secret_key' => str_repeat('cd', 32),
            'share_image_auto' => '1',
            'share_image' => '',
            'schema_org' => '0',
            'indexing' => '1',
            'cookies_mode' => 'none',
            'seo_card' => 'large',
        ]);
        $request = new \Talea\Core\Request([], [], ['HTTP_HOST' => 'example.test', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php']);
        $app = new \Talea\Core\App(['db' => ['prefix' => 'tl_']], $request, null, $db);
        (new \ReflectionProperty(\Talea\Core\App::class, 'settings'))->setValue($app, $settings);

        $ogDir = TALEA_ROOT . '/storage/cache/og';
        $before = glob($ogDir . '/*.json') ?: [];
        $seo = new Seo($app);
        $tag = bin2hex(random_bytes(4));
        try {
            $noindexHead = $seo->head('Not found ' . $tag, ['noindex' => true], null);
            $this->assertStringNotContainsString('property="og:image"', $noindexHead, 'noindex page skips generated ShareImage');
            $this->assertStringContainsString('<meta name="twitter:card" content="summary">', $noindexHead);
            $this->assertSame([], array_values(array_diff(glob($ogDir . '/*.json') ?: [], $before)), 'noindex page writes no og brief file');

            $privateHead = $seo->head('Private booking ' . $tag, ['private' => true], null);
            $this->assertStringNotContainsString('property="og:image"', $privateHead, 'private page skips generated ShareImage');
            $this->assertSame([], array_values(array_diff(glob($ogDir . '/*.json') ?: [], $before)), 'private page writes no og brief file');

            $publicHead = $seo->head('Public page ' . $tag, [], null);
            $this->assertStringContainsString('property="og:image"', $publicHead, 'public indexable page still generates ShareImage');
            $this->assertStringContainsString('<meta name="twitter:card" content="summary_large_image">', $publicHead);
            $this->assertCount(1, array_values(array_diff(glob($ogDir . '/*.json') ?: [], $before)), 'public indexable page writes one og brief file');
        } finally {
            foreach (array_diff(glob($ogDir . '/*.json') ?: [], $before) as $created) {
                @unlink($created);
            }
        }
    }
}
