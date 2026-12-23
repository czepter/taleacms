<?php

declare(strict_types=1);

namespace Talea\Tests\Site\FormsHygiene;

use Talea\Tests\Site\ImportersBooking\BookingFixture;
use Talea\Tests\Site\Support\FormNames;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Group;

/** The limits of the public site count the visitor, not Cloudflare's address, when the setting trusted_proxy says Cloudflare (TALEA-103). */
#[Group('site')]
final class PublicLimitsBehindCloudflareTest extends SiteTestCase
{
    use BehindCloudflare;
    use BookingFixture;

    public function testForms(): void
    {
        $this->cloudflare();
        $html = $this->formPage();
        $fields = ['source' => $html->field('source'), 'element' => $html->field('element'), 'back' => '/limits'];
        $fields += $this->signedFields('form|' . $fields['source'] . '|' . $fields['element']) + FormNames::map(['p2' => 'guest@example.com'], FormNames::of($html->body, $fields['element']));

        $this->usedUp('form', self::VISITOR_A, 5);
        $this->assertStringContainsString('result=limit', $this->from(self::VISITOR_A, '/form', $fields)->redirect, 'A has used up the limit');
        $this->assertStringContainsString('result=ok', $this->from(self::VISITOR_B, '/form', $fields)->redirect, 'B comes through the same Cloudflare address');
        $this->assertCountedUnder(self::VISITOR_B, 'form', 'B is counted under B');
    }

    public function testFormStep(): void
    {
        $this->cloudflare();
        $html = $this->formPage();
        $beacon = ['source' => $html->field('source'), 'element' => $html->field('element'), 'step' => '1'];
        $reached = fn (): int => (int) $this->site()->value('SELECT COALESCE(SUM(reached), 0) FROM tl_form_steps');

        $this->usedUp('form_step', self::VISITOR_A, 120);
        $before = $reached();
        $this->from(self::VISITOR_A, '/form-step', $beacon);
        $this->assertSame($before, $reached(), 'A has used up the limit');
        $this->from(self::VISITOR_B, '/form-step', $beacon);
        $this->assertSame($before + 1, $reached(), 'B is counted');
        $this->assertCountedUnder(self::VISITOR_B, 'form_step', 'B is counted under B');
    }

    public function testNewsletter(): void
    {
        $this->cloudflare();
        $fields = ['email' => 'reader@example.com', 'back' => '/'] + $this->signedFields('subscribe');

        $this->usedUp('subscribe', self::VISITOR_A, 5);
        $this->assertStringContainsString('subscription=limit', $this->from(self::VISITOR_A, '/subscribe', $fields)->redirect, 'A has used up the limit');
        $this->assertStringContainsString('subscription=ok', $this->from(self::VISITOR_B, '/subscribe', $fields)->redirect, 'B signs up');
        $this->assertCountedUnder(self::VISITOR_B, 'subscribe', 'B is counted under B');
    }

    public function testBookingQuery(): void
    {
        $this->cloudflare();
        $this->bookingFixture();
        $slots = '/_booking/slots?service=' . $this->site()->publicId('booking_services', self::$service) . '&staff=0&day=' . self::$day;

        $this->usedUp('booking_query', self::VISITOR_A, 120);
        $this->assertSame(429, $this->site()->client()->get($slots, $this->through(self::VISITOR_A))->status, 'A has used up the query limit');
        $this->assertSame(200, $this->site()->client()->get($slots, $this->through(self::VISITOR_B))->status, 'B asks for the free times');
        $this->assertCountedUnder(self::VISITOR_B, 'booking_query', 'the query of B is counted under B');
    }

    public function testBooking(): void
    {
        $this->cloudflare();
        $this->bookingFixture();
        $fields = ['source' => self::$source, 'element' => 'bk1', 'back' => '/booking-test', 'as_time' => self::$formTime, 'as_signature' => self::$signature,
            'service' => $this->site()->publicId('booking_services', self::$service), 'staff' => 0, 'slot' => self::$day . ' 10:00', 'name' => 'Guest', 'email' => 'guest@example.com', 'consent' => '1'];
        $this->usedUp('booking', self::VISITOR_A, 5);
        $this->assertStringContainsString('result=limit', $this->from(self::VISITOR_A, '/_booking', $fields)->redirect, 'A has used up the booking limit');
        $this->assertStringContainsString('result=ok', $this->from(self::VISITOR_B, '/_booking', $fields)->redirect, 'B books');
        $this->assertCountedUnder(self::VISITOR_B, 'booking', 'the booking of B is counted under B');
    }

    /** End to end, nothing prefilled: thirty searches of A are A's own. */
    public function testSearch(): void
    {
        $this->cloudflare();
        $this->site()->exec('DELETE FROM tl_ip_checks');
        for ($i = 1; $i <= 30; $i++) {
            $this->assertSame(200, $this->search(self::VISITOR_A), "search $i of A");
        }
        $this->assertSame(429, $this->search(self::VISITOR_A), 'A has used up the limit');
        $this->assertSame(200, $this->search(self::VISITOR_B), 'B searches through the same Cloudflare address');
        $this->assertSame(1, (int) $this->site()->value("SELECT COUNT(*) FROM tl_ip_checks WHERE type = 'search' AND ip = ?", [\Talea\Core\Antispam::hash(self::VISITOR_B)]), 'B is counted under B');
    }

    public function testOAuthRegistration(): void
    {
        $this->cloudflare();
        $register = fn (string $visitor): int => $this->site()->client()->post('/oauth/register', (string) json_encode(['client_name' => 'Test', 'redirect_uris' => ['https://example.com/cb']]),
            ['Content-Type: application/json', ...$this->through($visitor)])->status;

        $this->usedUp('oauth-registrace', self::VISITOR_A, 20);
        $this->assertSame(429, $register(self::VISITOR_A), 'A has used up the limit');
        $this->assertSame(201, $register(self::VISITOR_B), 'B registers');
        $this->assertCountedUnder(self::VISITOR_B, 'oauth-registrace', 'B is counted under B');
    }

    public function testConsent(): void
    {
        $this->cloudflare();
        $consent = fn (string $visitor, string $id): int => $this->from($visitor, '/consent', ['id' => $id, 'category' => 'analytics'])->status;
        $logged = fn (string $id): int => (int) $this->site()->value('SELECT COUNT(*) FROM tl_consents WHERE visitor_token = ?', [$id]);

        $this->usedUp('consent', self::VISITOR_A, 20);
        $consent(self::VISITOR_A, str_repeat('a', 32));
        $consent(self::VISITOR_B, str_repeat('b', 32));
        $this->assertSame([0, 1], [$logged(str_repeat('a', 32)), $logged(str_repeat('b', 32))], 'A has used up the limit, B has not');
        $this->assertCountedUnder(self::VISITOR_B, 'consent', 'B is counted under B');
    }

    public function testPopup(): void
    {
        $this->cloudflare();
        $this->site()->mcp('save_popup', ['template' => 'blank', 'name' => 'Limits']);
        $this->site()->exec('UPDATE tl_popups SET active = TRUE');
        $popup = (string) $this->site()->value('SELECT public_id FROM tl_popups ORDER BY popup_id DESC LIMIT 1');
        $views = fn (): int => (int) $this->site()->value('SELECT impressions FROM tl_popups WHERE public_id = ?', [$popup]);

        $this->usedUp('popup', self::VISITOR_A, 60);
        $this->from(self::VISITOR_A, '/popup', ['popup' => $popup, 'event' => 'view']);
        $this->assertSame(0, $views(), 'A has used up the limit');
        $this->from(self::VISITOR_B, '/popup', ['popup' => $popup, 'event' => 'view']);
        $this->assertSame(1, $views(), 'B is counted');
        $this->assertCountedUnder(self::VISITOR_B, 'popup', 'B is counted under B');
    }

    /** The peer is not Cloudflare: its CF-Connecting-IP headers buy it nothing. */
    public function testForgedHeaderIsCountedUnderThePeer(): void
    {
        $this->cloudflare();
        $this->usedUp('search', '203.0.113.50', 29);
        $this->assertSame(200, $this->search('198.51.100.1', '203.0.113.50'));
        $this->assertSame(429, $this->search('198.51.100.2', '203.0.113.50'), 'a new header is not a new visitor');
        $this->assertCountedUnder('203.0.113.50', 'search', 'counted under the address that connects');
    }

    /** Without the setting nothing changes: the header is ignored and the exact address counts, an IPv6 one in full. */
    public function testWithoutTheSettingTheExactAddressCounts(): void
    {
        $this->cloudflare(false);
        $this->usedUp('search', self::CLOUDFLARE_PEER, 30);
        $this->assertSame(429, $this->search(self::VISITOR_A), 'the header is ignored');
        $this->usedUp('search', '2001:db8:1:2::1', 30);
        $this->assertSame(429, $this->search(self::VISITOR_A, '2001:db8:1:2::1'), 'the same address');
        $this->assertSame(200, $this->search(self::VISITOR_A, '2001:db8:1:2::2'), 'its neighbour in the /64 has a limit of its own');
        $this->assertCountedUnder('2001:db8:1:2::2', 'search', 'counted under the full address');
    }

    public function testIpv6(): void
    {
        $this->cloudflare();
        $this->usedUp('search', '2001:db8:1:2::/64', 30);
        $this->assertSame(429, $this->search('2001:db8:1:2::9'), 'behind Cloudflare the /64 counts');

        $this->usedUp('search', '2001:db8:1:2::1', 30);
        $this->assertSame(429, $this->search(self::VISITOR_A, '2001:db8:1:2::1'), 'direct: the same address');
        $this->assertSame(200, $this->search(self::VISITOR_A, '2001:db8:1:2::2'), 'direct: the full address counts, not the /64');
        $this->assertCountedUnder('2001:db8:1:2::2', 'search', 'counted under the full address');
    }

    /** A published page with a form of two steps, made once. */
    private function formPage(): Response
    {
        if ($this->site()->value("SELECT page_id FROM tl_pages WHERE slug = 'limits'") === null) {
            $this->site()->mcp('create_page', ['title' => 'Limits', 'slug' => 'limits', 'visible' => true]);
            $page = (int) $this->site()->value("SELECT page_id FROM tl_pages WHERE slug = 'limits'");
            $this->site()->mcp('save_build', ['id' => $this->site()->publicId('pages', $page), 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [['type' => 'form', 'content' => [
                'name' => 'Limits', 'fields' => [['label' => 'Note', 'type' => 'text'], ['label' => 'Contact', 'type' => 'step'], ['label' => 'Email', 'type' => 'email', 'required' => true]]]]]]]]]);
            $this->site()->clearPageCache();
        }

        return $this->site()->client()->get('/limits');
    }

    private function search(string $visitor, string $peer = self::CLOUDFLARE_PEER): int
    {
        return $this->site()->client()->get('/search?q=testing', $this->through($visitor, $peer))->status;
    }

    /** @param array<string, mixed> $fields */
    private function from(string $visitor, string $path, array $fields): Response
    {
        return $this->site()->client()->post($path, $fields, $this->through($visitor));
    }
}
