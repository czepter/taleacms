<?php

declare(strict_types=1);

namespace Talea\Tests\Site\ImportersBooking;

use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The booking form as the server renders it, without image/web.js: "Show free times" sends the form by GET, so no field that
 * identifies the visitor may be sent with it (they would end up in the address and the server logs). The tests build on each other.
 */
#[Group('site')]
final class BookingPlainFormTest extends SiteTestCase
{
    use BookingFixture;

    private const array PERSONAL = ['name', 'email', 'phone', 'note', 'consent'];

    public function testWithOneServiceTheContactFieldsAreOnFromTheStart(): void
    {
        $this->bookingFixture();
        $xpath = $this->form('/booking-test');
        $this->assertSame(0, $xpath->query('.//button[@formmethod="get"]')->length, 'one service: nothing to choose, no GET button');
        $this->assertContactFields($xpath, false);
    }

    public function testWithoutAChosenServiceTheGetButtonSendsNoContactField(): void
    {
        $this->bookingFixture();
        $staff = $this->site()->publicId('booking_staff', self::$staff);
        $this->bookingText('save_booking_service', ['name' => 'Colour test', 'duration_min' => 30, 'staff' => [$staff]]);
        $xpath = $this->form('/booking-test');
        $this->assertSame(1, $xpath->query('.//button[@formmethod="get"]')->length, 'two services, none chosen: "Show free times" is there');
        $this->assertContactFields($xpath, true);
    }

    public function testAChosenServiceSwitchesTheContactFieldsOn(): void
    {
        $this->bookingFixture();
        $this->assertSame(2, (int) $this->q('SELECT COUNT(*) FROM tl_booking_services'), 'the second service of the test before');
        $xpath = $this->form('/booking-test?booking=bk1&service=' . $this->site()->publicId('booking_services', self::$service));
        $this->assertSame(0, $xpath->query('.//button[@formmethod="get"]')->length, 'a service is chosen: no GET button');
        $this->assertContactFields($xpath, false);
    }

    /** The booking form of a page, queries relative to it. */
    private function form(string $path): \DOMXPath
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8">' . $this->site()->client()->get($path)->body);
        $form = (new \DOMXPath($document))->query('//form[@data-booking="bk1"]')->item(0);
        $this->assertNotNull($form, "$path: no booking form");
        $only = new \DOMDocument();
        $only->appendChild($only->importNode($form, true));

        return new \DOMXPath($only);
    }

    private function assertContactFields(\DOMXPath $xpath, bool $disabled): void
    {
        $this->assertSame($disabled ? 1 : 0, $xpath->query('//button[contains(@class, "tl-button--primary")][@disabled]')->length, 'the booking button goes with the contact fields');
        foreach (self::PERSONAL as $name) {
            $all = $xpath->query('//*[@name="' . $name . '"]')->length;
            $off = $xpath->query('//fieldset[@disabled]//*[@name="' . $name . '"]')->length;
            $this->assertSame(1, $all, "one control named $name");
            $this->assertSame($disabled ? 1 : 0, $off, "$name: " . ($disabled ? 'must be in a disabled fieldset (GET would send it)' : 'must not be disabled'));
        }
    }
}
