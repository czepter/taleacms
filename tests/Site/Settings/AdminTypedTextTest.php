<?php

declare(strict_types=1);

namespace Talea\Tests\Site\Settings;

use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Group;

/** The PHP side of keeping typed admin text: the refused-form page, the account of a page, the marked forms and the saved signals. */
#[Group('site')]
final class AdminTypedTextTest extends SiteTestCase
{
    private const string ENQUIRY = '7a1e5c04-2222-4c11-8111-000000000001';
    private const string BOOKING = '7a1e5c04-2222-4c11-8111-000000000002';

    protected static function siteOptions(): array
    {
        return ['web' => 'business', 'extensions' => ['enquiries', 'bookings', 'claude'], 'enabledExtensions' => 'enquiries,bookings,claude'];
    }

    private function htmlTag(Response $page): string
    {
        $this->assertSame(1, preg_match('~<html[^>]*>~', $page->body, $m));

        return $m[0];
    }

    /** An enquiry and a pending booking, once for the class. */
    private function insertRows(): void
    {
        $site = $this->site();
        if ($site->value('SELECT COUNT(*) FROM tl_enquiries WHERE public_id = ?', [self::ENQUIRY]) != 0) {
            return;
        }
        $site->exec("INSERT INTO tl_enquiries (public_id, created_at, form, source, page, email, data, status) VALUES (?, NOW(), 'Contact', 'page:1', '/contact', 'a@example.com', '[[\"Message\",\"Hello\"]]', 1)", [self::ENQUIRY]);
        $site->exec("INSERT INTO tl_booking_services (id, name, duration_min) VALUES (900, 'Consultation', 60)");
        $site->exec("INSERT INTO tl_booking_staff (id, name) VALUES (900, 'Staff')");
        $site->exec("INSERT INTO tl_bookings (public_id, service_id, staff_id, starts_at, ends_at, name, email, status, token_hash, created_at) VALUES (?, 900, 900, ?, ?, 'Sam', 'sam@example.com', 'pending', 'x', NOW())",
            [self::BOOKING, date('Y-m-d H:i:s', time() + 7 * 86400), date('Y-m-d H:i:s', time() + 7 * 86400 + 3600)]);
    }

    public function testARefusedFormSaysNothingWasSaved(): void
    {
        $refused = $this->site()->admin()->post('/admin.php?module=settings&tab=company', ['_csrf' => 'wrong', 'company_name' => 'X']);
        $this->assertSame(400, $refused->status);
        $this->assertSame('form-token', $refused->headers['x-talea-refused'] ?? null);
        $this->assertStringContainsString('Nothing was saved. Go back and copy what you wrote before you reload the page.', $refused->text());
    }

    public function testOnlySignedInPagesNameTheAccount(): void
    {
        $account = (string) $this->site()->value("SELECT public_id FROM tl_users WHERE username = 'admin'");
        $this->assertStringContainsString('data-account="' . $account . '"', $this->htmlTag($this->assertPage('/admin.php', 200)));
        $this->assertStringNotContainsString('data-account', $this->htmlTag($this->assertPage('/admin.php', 200, as: $this->site()->client('visitor'))));
    }

    public function testTheFormsWithTypedTextAreMarked(): void
    {
        $this->insertRows();
        $this->assertStringContainsString('data-keep-text="enquiry:' . self::ENQUIRY . '" data-keep-fields="note suggested_reply"',
            $this->assertPage('/admin.php?module=enquiries&action=detail&id=' . self::ENQUIRY, 200)->body);

        $booking = $this->assertPage('/admin.php?module=bookings&action=detail&id=' . self::BOOKING, 200)->body;
        $this->assertStringContainsString('data-keep-text="booking-decline:' . self::BOOKING . '" data-keep-fields="message"', $booking);
    }

    public function testASavedFormIsNamedOnTheNextPageAndARefusedOneIsNot(): void
    {
        $this->insertRows();
        $id = (string) $this->adminPost('/admin.php?module=requests&action=save', ['title' => 'Hours', 'text' => 'Add the opening hours.'], '/admin.php?module=requests&action=new')->redirect;
        $this->assertSame(1, preg_match('~requests/detail/([0-9a-f-]{36})~', $id, $m), $id);
        $detail = '/admin.php?module=requests&action=detail&id=' . $m[1];
        $this->assertStringContainsString('data-keep-text="request:' . $m[1] . '" data-keep-fields="text"', $this->assertPage($detail, 200)->body);

        $this->adminPost('/admin.php?module=requests&action=reply', ['id' => $m[1], 'text' => '   '], $detail);
        $this->assertStringNotContainsString('data-kept-saved', $this->htmlTag($this->assertPage($detail, 200)), 'a refused reply stays kept');
        $this->adminPost('/admin.php?module=requests&action=reply', ['id' => $m[1], 'text' => 'Weekdays.'], $detail);
        $this->assertStringContainsString('data-kept-saved="request:' . $m[1] . '"', $this->htmlTag($this->assertPage($detail, 200)));
        $this->assertStringNotContainsString('data-kept-saved', $this->htmlTag($this->assertPage($detail, 200)), 'said once');

        $enquiry = '/admin.php?module=enquiries&action=detail&id=' . self::ENQUIRY;
        $this->adminPost('/admin.php?module=enquiries&action=triage', ['id' => self::ENQUIRY, 'category' => '', 'priority' => '1', 'assigned_to' => '0', 'note' => 'n'], $enquiry);
        $this->assertStringContainsString('data-kept-saved="enquiry:' . self::ENQUIRY . '"', $this->htmlTag($this->assertPage($enquiry, 200)));

        $this->site()->exec("INSERT INTO tl_saved_replies (public_id, language, name, body, position, created_at) VALUES ('7a1e5c04-2222-4c11-8111-000000000003', '', 'Thanks', 'Thank you.', 1, NOW())");
        $this->adminPost('/admin.php?module=enquiries&action=reply_use', ['id' => self::ENQUIRY, 'reply' => '7a1e5c04-2222-4c11-8111-000000000003'], $enquiry);
        $this->assertStringContainsString('data-kept-replaced="enquiry:' . self::ENQUIRY . ':suggested_reply"', $this->htmlTag($this->assertPage($enquiry, 200)));

        $booking = '/admin.php?module=bookings&action=detail&id=' . self::BOOKING;
        $this->adminPost('/admin.php?module=bookings&action=decline', ['id' => self::BOOKING, 'message' => 'Sorry.'], $booking);
        $this->assertStringContainsString('data-kept-saved="booking-decline:' . self::BOOKING . '"', $this->htmlTag($this->assertPage($booking, 200)));
    }
}
