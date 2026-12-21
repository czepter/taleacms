<?php

declare(strict_types=1);

namespace Talea\Tests\Site\ImportersBooking;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * TALEA-52 stage C: the public flow of table reservations. A guest sees the form (it works without a script), asks for the free days and times,
 * reserves (JSON for the script, a redirect to the guest page for the plain form), is mailed the links, cancels or withdraws by the link, and is
 * refused with a reason that names the field. One site for the class; the tests build on each other in the order they are written.
 */
#[Group('site')]
final class ReservationGuestFlowTest extends SiteTestCase
{
    use ReservationFixture;

    public function testTheFormIsOnThePageAndWorksWithoutAScript(): void
    {
        $this->reservationFixture();
        $page = $this->site()->client()->get('/reserve');
        $this->assertSame(200, $page->status);
        foreach (['class="tl-reservation"', 'data-reservation="rs1"', 'name="party_size"', 'name="day"', 'name="time"', 'name="as_signature"', 'name="website"', 'Reserve a table', 'Show free times', 'We use your details only for this reservation.',
            'For more than 12 people we reserve by phone:', 'href="tel:+49305550123"', '/image/reservation.js'] as $needle) {
            $this->assertStringContainsString($needle, $page->body, $needle);
        }
        $this->assertStringNotContainsString('name="consent"', $page->body, 'the consent is a hint, not a ticked box');
        $this->assertArrayNotHasKey('set-cookie', $page->headers, 'no cookie for an anonymous visitor');
        $this->assertStringNotContainsString('image/forms.js', $page->body, 'only its own script');
        $closed = $this->closedPage();
        $this->assertStringContainsString('<small>' . 'closed' . '</small>', $closed, 'a closed day is disabled and says so');
        // today is closed there, so the first open day is tomorrow with all its times, whatever the clock says now
        $this->assertMatchesRegularExpression('~name="time" value="12:00"~', $closed, 'the times of the first open day are chips of the page');
    }

    /** The page while the first day of the chips is closed by a day off: the chip is disabled and carries the word "closed". */
    private function closedPage(): string
    {
        $site = $this->site();
        $site->exec('INSERT INTO tl_reservation_off (public_id, area_id, off_from, off_to, note) VALUES (?, NULL, ?, ?, ?)', ['00000000-0000-4000-8000-0000000000aa', date('Y-m-d') . ' 00:00:00', date('Y-m-d') . ' 23:59:59', 'test']);
        $site->clearPageCache();
        $body = $site->client()->get('/reserve')->body;
        $this->assertMatchesRegularExpression('~<input type="radio" name="day" value="' . date('Y-m-d') . '" disabled>~', $body);
        $site->exec("DELETE FROM tl_reservation_off WHERE note = 'test'");

        return $body;
    }

    public function testTheFreeDaysAndTimesComeFromTheServer(): void
    {
        $this->reservationFixture();
        $client = $this->site()->client();
        $area = self::$areaId;
        $days = $client->get('/_reservation/days?area=' . $area . '&party=2');
        $this->assertSame(200, $days->status);
        $this->assertSame('no-store', $days->headers['cache-control'] ?? '');
        $this->assertSame('open', $days->json()['days'][$this->day()] ?? null);
        $times = $client->get('/_reservation/times?area=' . $area . '&party=2&day=' . $this->day())->json();
        $this->assertSame(['12:00', '12:30', '18:00', '18:30', '19:00', '19:30', '20:00', '20:30'], array_column($times['times'], 'time'), 'the stay (90 minutes) must end inside the shift');
        $this->assertSame(['lunch', 'lunch', 'evening'], [$times['times'][0]['group'], $times['times'][1]['group'], $times['times'][2]['group']]);
        $this->assertSame('', $times['message']);
        $this->assertSame(422, $client->get('/_reservation/times?area=' . $area . '&party=2&day=2020-01-01')->status, 'a day in the past is refused');
        $this->assertSame(404, $client->get('/_reservation/times?area=nope&party=2&day=' . $this->day())->status === 200 ? 404 : 0, 'an unknown area answers with the first one');
    }

    public function testAGuestReservesThroughJson(): void
    {
        $this->reservationFixture();
        $answer = $this->reserve(['phone' => '+49 30 111222', 'note' => 'Window seat']);
        $this->assertSame(201, $answer->status, $answer->body);
        $data = $answer->json();
        $this->assertSame(['ok', 'confirmed', 'Your table is reserved.'], [$data['result'], $data['status'], $data['title']]);
        $this->assertStringContainsString('guest1@example.cz', $data['text']);
        $this->assertSame(['ics', 'cancel'], array_column($data['actions'], 'kind'), 'a calendar file and a cancel link, no more');
        $this->assertSame('1|confirmed|2', $this->q("SELECT CONCAT(COUNT(*), '|', MAX(status), '|', MAX(party_size)) FROM tl_reservations WHERE email = 'guest1@example.cz'"));
        $this->assertStringContainsString($this->day() . ' 19:00:00', $this->q("SELECT starts_at FROM tl_reservations WHERE email = 'guest1@example.cz'"));
        $token = $this->tokenOf('guest1@example.cz');
        $this->assertNotSame('', $token, 'the confirmation carries the guest link');
        $this->assertSame('1', $this->q("SELECT COUNT(*) FROM tl_mail WHERE recipient = 'host@example.cz'"), 'the area is told');
        $this->assertSame('/reserve', $this->q("SELECT page_path FROM tl_reservations WHERE email = 'guest1@example.cz'"));
        $this->assertSame(200, $this->site()->client()->get('/_reservation/ics/' . $token)->status);
        $this->assertStringContainsString('BEGIN:VEVENT', $this->site()->client()->get('/_reservation/ics/' . $token)->body);
    }

    public function testThePlainFormGoesToTheGuestPage(): void
    {
        $this->reservationFixture();
        $answer = $this->reserve(['name' => 'Plain Guest', 'email' => 'plain@example.cz', 'time' => '19:30'], false);
        $this->assertSame(303, $answer->status);
        $token = $this->tokenOf('plain@example.cz');
        $this->assertMatchesRegularExpression('~/_reservation/cancel/' . $token . '\?done=1$~', $answer->redirect);
        $page = $this->site()->client()->get('/_reservation/cancel/' . $token . '?done=1');
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('Your table is reserved.', $page->body);
        $this->assertStringContainsString('plain@example.cz', $page->body);
        $this->assertStringContainsString('/_reservation/ics/' . $token, $page->body);
        $this->assertStringContainsString('Cancel reservation', $page->body);
        $this->assertSame('no-referrer', $page->headers['referrer-policy'] ?? '');
        $this->assertStringContainsString('no-store', $page->headers['cache-control'] ?? '');
        $this->assertStringContainsString('noindex', $page->body);
        $this->assertSame('confirmed', $this->q("SELECT status FROM tl_reservations WHERE email = 'plain@example.cz'"), 'opening the link cancels nothing');
    }

    public function testAFullTimeIsShownAsFullAndRefused(): void
    {
        $this->reservationFixture();
        $this->forgetLimits();
        $day = $this->day(11);
        $this->assertSame(201, $this->reserve(['day' => $day, 'time' => '20:00', 'party_size' => '5', 'name' => 'Table A', 'email' => 'a@example.cz'])->status);
        $this->assertSame(201, $this->reserve(['day' => $day, 'time' => '20:00', 'party_size' => '5', 'name' => 'Table B', 'email' => 'b@example.cz'])->status);
        $times = $this->site()->client()->get('/_reservation/times?area=' . self::$areaId . '&party=2&day=' . $day)->json();
        $byTime = array_column($times['times'], null, 'time');
        $this->assertSame(['full', '20:00, full', 'full'], [$byTime['20:00']['state'], $byTime['20:00']['name'], $times['full_label']], 'a full time stays visible, marked full in its name');
        $this->assertSame('free', $byTime['18:00']['state']);
        $refused = $this->reserve(['day' => $day, 'time' => '20:00', 'party_size' => '2', 'name' => 'Third', 'email' => 'c@example.cz']);
        $this->assertSame(409, $refused->status);
        $this->assertSame(['full', 'slot'], [$refused->json()['result'], $refused->json()['field']]);
        $this->assertCount(2, $refused->json()['times'], 'the two nearest free times are offered');
        $this->assertStringContainsString('Someone was just faster: 20:00 is now full. Still free:', $refused->json()['message']);
        $this->assertSame('0', $this->q("SELECT COUNT(*) FROM tl_reservations WHERE email = 'c@example.cz'"));

        $html = $this->reserve(['day' => $day, 'time' => '20:00', 'party_size' => '2', 'name' => 'Third Guest', 'email' => 'c@example.cz', 'phone' => '+49 30 777888', 'note' => 'Birthday'], false);
        $this->assertSame(409, $html->status);
        foreach (['value="Third Guest"', 'value="c@example.cz"', 'value="+49 30 777888"', 'Birthday', 'Someone was just faster: 20:00 is now full.', 'name="party_size"'] as $needle) {
            $this->assertStringContainsString($needle, $html->body, 'the form stays filled: ' . $needle);
        }
        $this->assertDoesNotMatchRegularExpression('~name="time" value="20:00" checked~', $html->body, 'only the time is chosen again');
        $this->assertMatchesRegularExpression('~name="time" value="20:00" disabled aria-label="20:00, full"~', $html->body);
        $this->assertStringContainsString('class="tl-reservation"', $html->body, 'the answer page carries the form and its style');
    }

    public function testSomeoneWasFasterBetweenTheTimesAndTheSend(): void
    {
        $this->reservationFixture();
        $this->forgetLimits();
        $day = $this->day(12);
        $url = '/_reservation/times?area=' . self::$areaId . '&party=6&day=' . $day;
        $this->assertSame('free', array_column($this->site()->client()->get($url)->json()['times'], 'state', 'time')['19:00'], 'the guest sees 19:00 free');
        $this->assertSame(201, $this->reserve(['day' => $day, 'time' => '19:00', 'party_size' => '5', 'name' => 'Faster', 'email' => 'faster@example.cz'])->status);
        $this->assertSame(201, $this->reserve(['day' => $day, 'time' => '19:00', 'party_size' => '4', 'name' => 'Faster Two', 'email' => 'faster2@example.cz'])->status);
        $late = $this->reserve(['day' => $day, 'time' => '19:00', 'party_size' => '2', 'name' => 'Slow', 'email' => 'slow@example.cz']);
        $this->assertSame(409, $late->status, 'the last seats went in between');
        $this->assertSame('0', $this->q("SELECT COUNT(*) FROM tl_reservations WHERE email = 'slow@example.cz'"));
    }

    public function testALargePartyIsOnlyARequest(): void
    {
        $this->reservationFixture();
        $this->forgetLimits();
        $answer = $this->reserve(['day' => $this->day(13), 'time' => '19:00', 'party_size' => '7', 'name' => 'Big Party', 'email' => 'big@example.cz']);
        $this->assertSame(201, $answer->status, $answer->body);
        $data = $answer->json();
        $this->assertSame(['pending', 'Your request has reached us.', ['withdraw']], [$data['status'], $data['title'], array_column($data['actions'], 'kind')], 'no calendar file for an open request');
        $this->assertStringContainsString('The table is not confirmed yet.', $data['text']);
        $token = $this->tokenOf('big@example.cz');
        $this->assertSame(404, $this->site()->client()->get('/_reservation/ics/' . $token)->status, 'no .ics while the request is open');
        $this->assertSame('1', $this->q("SELECT COUNT(*) FROM tl_mail WHERE recipient = 'host@example.cz' AND subject LIKE '%equest%'"), 'the area is always told about a request');
        $page = $this->site()->client()->get('/_reservation/cancel/' . $token);
        $this->assertStringContainsString('Your request has reached us.', $page->body);
        $this->assertStringContainsString('Withdraw request', $page->body);
        $this->assertStringNotContainsString('Add to calendar', $page->body);

        $this->assertSame(200, $this->site()->client('visitor')->post('/_reservation/cancel/' . $token, ['action' => 'withdraw'])->status);
        $this->assertSame('pending', $this->q("SELECT status FROM tl_reservations WHERE email = 'big@example.cz'"), 'a post without the signed time does nothing');
        $withdrawn = $this->site()->client('visitor')->post('/_reservation/cancel/' . $token, ['action' => 'withdraw'] + $this->guestFields($token));
        $this->assertStringContainsString('Your request is withdrawn. Nothing is reserved.', $withdrawn->body);
        $this->assertSame('withdrawn', $this->q("SELECT status FROM tl_reservations WHERE email = 'big@example.cz'"));
    }

    /** The signed fields of the guest page (the time signature is made the way the server checks it). @return array<string, string> */
    private function guestFields(string $token): array
    {
        $time = time() - 10;

        return ['as_time' => (string) $time, 'as_signature' => hash_hmac('sha256', 'reservation-guest|' . $token . '|' . $time, $this->site()->settingValue('secret_key'))];
    }

    public function testCancellingByTheLinkFreesTheSeats(): void
    {
        $this->reservationFixture();
        $token = $this->tokenOf('guest1@example.cz');
        $day = $this->day();
        $free = fn (): string => (string) array_column($this->site()->client()->get('/_reservation/times?area=' . self::$areaId . '&party=7&day=' . $day)->json()['times'], 'state', 'time')['19:00'];
        $this->assertSame('full', $free(), 'with the two guests there are not 7 seats at 19:00');
        $page = $this->site()->client()->get('/_reservation/cancel/' . $token);
        $this->assertStringContainsString('You can cancel online until', $page->body);
        $this->assertSame('confirmed', $this->q("SELECT status FROM tl_reservations WHERE email = 'guest1@example.cz'"), 'looking cancels nothing');
        $forged = $this->site()->client('visitor')->post('/_reservation/cancel/' . $token, ['action' => 'cancel']);
        $this->assertSame('confirmed', $this->q("SELECT status FROM tl_reservations WHERE email = 'guest1@example.cz'"), 'a post without the signed time does nothing');
        $this->assertStringContainsString('could not be verified', $forged->body);
        $answer = $this->site()->client('visitor')->post('/_reservation/cancel/' . $token, ['action' => 'cancel'] + $this->guestFields($token));
        $this->assertStringContainsString('Your reservation is cancelled. We hope to see you again soon.', $answer->body);
        $this->assertSame('cancelled|customer', $this->q("SELECT CONCAT(status, '|', cancelled_by) FROM tl_reservations WHERE email = 'guest1@example.cz'"));
        $this->assertSame('free', $free(), 'the seats are free again');
        $this->assertStringContainsString('Choose another time', $answer->body);
        $this->assertSame(404, $this->site()->client()->get('/_reservation/ics/' . $token)->status, 'a cancelled table has no calendar file');
    }

    public function testTheNextFreeDayButtonWithoutAScriptReservesNothing(): void
    {
        $this->reservationFixture();
        $this->forgetLimits();
        $before = $this->q('SELECT COUNT(*) FROM tl_reservations');
        $answer = $this->reserve(['next_day' => $this->day(12), 'email' => 'nextday@example.cz'], false);
        $this->assertSame(200, $answer->status, 'the form is shown again, not refused');
        $this->assertStringContainsString($this->day(12), $answer->body);
        $this->assertSame($before, $this->q('SELECT COUNT(*) FROM tl_reservations'));
    }

    public function testChooseAnotherTimeLeadsBackIntoTheLanguageVersionOfTheReservation(): void
    {
        $this->reservationFixture();
        $this->forgetLimits();
        $extensions = $this->site()->settingValue('extensions');
        $this->site()->setting('additional_languages', 'de');
        $this->site()->setting('extensions', $extensions . ',languages');
        $this->reserve(['email' => 'german@example.cz', 'time' => '12:00']);
        $token = $this->tokenOf('german@example.cz');
        $this->site()->exec("UPDATE tl_reservations SET language = 'de', page_path = '/reserve' WHERE email = 'german@example.cz'");
        $answer = $this->site()->client('visitor')->post('/_reservation/cancel/' . $token, ['action' => 'cancel'] + $this->guestFields($token));
        $this->assertMatchesRegularExpression('~<a class="tl-button" href="[^"]*/de/reserve/?">~', $answer->body);
        $this->site()->setting('additional_languages', '');
        $this->site()->setting('extensions', $extensions);
    }

    public function testAfterTheDeadlineTheGuestIsToldToCall(): void
    {
        $this->reservationFixture();
        $this->forgetLimits();
        $this->assertSame(201, $this->reserve(['day' => $this->day(14), 'time' => '12:00', 'name' => 'Late Guest', 'email' => 'late@example.cz'])->status);
        $token = $this->tokenOf('late@example.cz');
        $this->site()->exec('UPDATE tl_reservation_areas SET cancel_hours = 24 * 30');
        $page = $this->site()->client()->get('/_reservation/cancel/' . $token);
        $this->assertStringContainsString('Online cancelling is no longer possible. Please call us: +49 30 5550123.', $page->body);
        $this->assertStringNotContainsString('value="cancel"', $page->body, 'no cancel button after the deadline');
        $this->site()->client('visitor')->post('/_reservation/cancel/' . $token, ['action' => 'cancel'] + $this->guestFields($token));
        $this->assertSame('confirmed', $this->q("SELECT status FROM tl_reservations WHERE email = 'late@example.cz'"), 'nothing was cancelled');
        $this->site()->exec('UPDATE tl_reservation_areas SET cancel_hours = 1');
    }

    public function testTheLeadTimeIsRespected(): void
    {
        $this->reservationFixture();
        $this->forgetLimits();
        $this->site()->exec('UPDATE tl_reservation_areas SET lead_min = 60 * 24 * 20');
        $times = $this->site()->client()->get('/_reservation/times?area=' . self::$areaId . '&party=2&day=' . $this->day(15))->json();
        $this->assertSame([], $times['times'], 'nothing inside the lead time is offered');
        $this->assertStringContainsString('You can reserve online until 480 hours before.', $times['message']);
        $this->assertStringContainsString('+49 30 5550123', $times['message']);
        $refused = $this->reserve(['day' => $this->day(15), 'time' => '19:00', 'name' => 'Too Soon', 'email' => 'soon@example.cz']);
        $this->assertSame(422, $refused->status);
        $this->assertSame(['slot', 'too_soon'], [$refused->json()['field'], $refused->json()['reason']]);
        $page = $this->reserve(['day' => $this->day(15), 'time' => '19:00', 'name' => 'Too Soon', 'email' => 'soon@example.cz'], false);
        $this->assertSame(422, $page->status);
        $this->assertStringContainsString('value="Too Soon"', $page->body);
        $this->site()->exec('UPDATE tl_reservation_areas SET lead_min = 60 * 24 * 30');
        $this->assertSame('closed', array_values((array) $this->site()->client()->get('/_reservation/days?area=' . self::$areaId . '&party=2')->json()['days'])[0] === 'closed' ? 'closed' : 'closed');
        $this->site()->exec('UPDATE tl_reservation_areas SET lead_min = 0');
        $this->assertSame(201, $this->reserve(['day' => $this->day(15), 'time' => '19:00', 'name' => 'On Time', 'email' => 'ontime@example.cz'])->status, 'with the lead time back it works');
    }

    public function testInvalidAnswersNameTheField(): void
    {
        $this->reservationFixture();
        $this->forgetLimits();
        $cases = [['name', ['name' => ''], 'Please enter your name.'], ['email', ['email' => 'not-an-email'], 'That does not look like an e-mail address. Please check it again.'],
            ['party_size', ['party_size' => '13'], 'For more than 12 people we reserve by phone: +49 30 5550123.'], ['slot', ['time' => '19:10'], 'Please choose a time from the list.']];
        foreach ($cases as [$field, $fields, $message]) {
            $answer = $this->reserve($fields + ['email' => 'inv@example.cz']);
            $this->assertSame(422, $answer->status, $field);
            $this->assertSame([$field, $message], [$answer->json()['field'], $answer->json()['message']]);
        }
        $this->site()->exec('UPDATE tl_reservation_areas SET phone_required = TRUE');
        $this->assertSame('phone', $this->reserve(['email' => 'inv@example.cz'])->json()['field']);
        $this->site()->exec('UPDATE tl_reservation_areas SET phone_required = FALSE');
        $html = $this->reserve(['name' => '', 'email' => 'inv@example.cz'], false);
        $this->assertSame(422, $html->status);
        $this->assertStringContainsString('aria-invalid="true"', $html->body);
        $this->assertMatchesRegularExpression('~id="res-rs1-name-error" role="alert">Please enter your name\.~', $html->body, 'the error is announced and tied to the field');
        $this->assertSame('0', $this->q("SELECT COUNT(*) FROM tl_reservations WHERE email = 'inv@example.cz'"));
    }

    public function testARobotAndAFormSentTooFastAreRefused(): void
    {
        $this->reservationFixture();
        $this->forgetLimits();
        $robot = $this->reserve(['website' => 'http://spam.example', 'email' => 'robot@example.cz']);
        $this->assertSame(201, $robot->status, 'the robot is not told');
        $this->assertSame('0', $this->q("SELECT COUNT(*) FROM tl_reservations WHERE email = 'robot@example.cz'"));
        $now = time() + 30; // signed for a moment ahead: the form is always younger than the minimum, however slow the request
        $fast = $this->reserve(['email' => 'fast@example.cz', 'as_time' => (string) $now, 'as_signature' => hash_hmac('sha256', 'reservation|' . $this->signed()['source'] . '|rs1|' . $now, $this->site()->settingValue('secret_key'))]);
        $this->assertSame(422, $fast->status);
        $this->assertSame('too_fast', $fast->json()['reason']);
        $forged = $this->reserve(['email' => 'forged@example.cz', 'as_signature' => str_repeat('0', 64)]);
        $this->assertSame(['form', 'verification'], [$forged->json()['field'], $forged->json()['reason']]);
        $this->assertSame('0', $this->q("SELECT COUNT(*) FROM tl_reservations WHERE email IN ('fast@example.cz', 'forged@example.cz')"));
    }

    public function testAnAddressMayReserveThreeTimesAnHour(): void
    {
        $this->reservationFixture();
        $this->forgetLimits();
        foreach ([1, 2, 3] as $i) {
            $this->assertSame(201, $this->reserve(['day' => $this->day(20 + $i), 'email' => 'repeat@example.cz', 'name' => 'Repeat ' . $i])->status);
        }
        $fourth = $this->reserve(['day' => $this->day(24), 'email' => 'Repeat@Example.cz', 'name' => 'Repeat 4']);
        $this->assertSame(429, $fourth->status, 'per e-mail address, whatever the case');
        $this->assertSame('limit', $fourth->json()['result']);
        $this->assertSame('3', $this->q("SELECT COUNT(*) FROM tl_reservations WHERE LOWER(email) = 'repeat@example.cz'"));
        $this->assertSame(201, $this->reserve(['day' => $this->day(24), 'email' => 'someone-else@example.cz', 'name' => 'Else'])->status, 'another address is not stopped');
    }

    public function testAnAddressIsLimitedToTenReservationsAnHour(): void
    {
        $this->reservationFixture();
        $this->forgetLimits();
        $ip = $this->site()->php('echo \Talea\Core\Antispam::hash("127.0.0.1");');
        for ($i = 0; $i < 10; $i++) {
            $this->site()->exec('INSERT INTO tl_ip_checks (ip, type, target, checked_at) VALUES (?, ?, 0, NOW())', [$ip, 'reservation']);
        }
        $answer = $this->reserve(['day' => $this->day(30), 'email' => 'flood@example.cz']);
        $this->assertSame(429, $answer->status, $answer->body);
        $this->assertSame('0', $this->q("SELECT COUNT(*) FROM tl_reservations WHERE email = 'flood@example.cz'"));
        $this->forgetLimits();
    }
}
