<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use Talea\Core\App;
use Talea\Core\Messages;
use Talea\Core\ReservationAreas;
use Talea\Core\ReservationFlow;
use Talea\Core\Request;
use Talea\Core\Reservations;
use Talea\Core\Settings;
use Talea\Tests\Support\DatabaseTestCase;

/** The guest flow of table reservations: mails, links by token, the team's answers, the job for requests that ran out. */
final class ReservationFlowTest extends DatabaseTestCase
{
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = new \DateTimeImmutable('2030-01-01 10:00:00');
        $s = new Settings($this->db());
        // no mail server is reachable: every mail fails at once and waits in the queue with its text, which the tests read
        foreach (['mail_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => '1', 'site_email' => 'owner@example.test', 'site_name' => 'Trattoria', 'site_language' => 'en',
            'site_url' => 'https://trattoria.test', 'company_phone' => '+49 30 1234567', 'extensions' => 'reservations'] as $k => $v) {
            $s->set($k, $v);
        }
    }

    private function app(): App
    {
        $app = new App($this->dbConfig(), Request::fromGlobals());
        (new \ReflectionProperty($app, 'db'))->setValue($app, $this->db());

        return $app;
    }

    /** @return array<string, mixed> */
    private function area(array $input = []): array
    {
        $r = ReservationAreas::saveArea($this->app(), $input + ['name' => 'Dining room', 'capacity' => 10, 'duration_min' => 60, 'min_party' => 1, 'horizon_days' => 365, 'notify_email' => 'host@example.test', 'confirm_from_party' => 7,
            'hours' => [1 => '17:00-23:00', 2 => '17:00-23:00', 3 => '17:00-23:00', 4 => '17:00-23:00', 5 => '17:00-23:00', 6 => '17:00-23:00', 7 => '17:00-23:00']]);
        $this->assertSame('ok', $r['result'], json_encode($r));

        return $r['area'];
    }

    /** @return array<string, mixed> */
    private function book(array $area, string $slot, int $party, array $over = []): array
    {
        return ReservationFlow::book($this->app(), $over + ['area_id' => $area['id'], 'slot' => $slot, 'party_size' => $party, 'name' => 'Eva', 'email' => 'eva@example.com', 'language' => '', 'page_path' => '/reservation'], $this->now);
    }

    /** @return list<array{to: string, subject: string, text: string}> the queued mails, oldest first */
    private function mails(): array
    {
        return array_map(fn (array $r): array => ['to' => (string) $r['recipient'], 'subject' => (string) $r['subject'], 'text' => (string) (json_decode((string) $r['body'], true)['text'] ?? '')],
            $this->db()->all('SELECT recipient, subject, body FROM {mail} ORDER BY mail_id'));
    }

    private function clearMails(): void
    {
        $this->db()->run('DELETE FROM {mail}');
    }

    private function token(array $result): string
    {
        return (string) $result['reservation']['token'];
    }

    public function testAConfirmedTableMailsTheGuestAndTheTeam(): void
    {
        $area = $this->area();
        $r = $this->book($area, '2030-01-10 19:00', 4);
        $this->assertSame('confirmed', $r['reservation']['status']);
        $this->assertSame('/reservation', $r['reservation']['page_path']);

        $mails = $this->mails();
        $this->assertSame(['eva@example.com', 'host@example.test'], array_column($mails, 'to'));
        $this->assertSame('Your reservation at Trattoria on 10 Jan 2030, 19:00', $mails[0]['subject']);
        $token = $this->token($r);
        $this->assertStringContainsString("Hello Eva,\n\nyour table for 4 people is reserved: Thursday, 10 Jan 2030 at 19:00.", $mails[0]['text']);
        $this->assertStringContainsString('https://trattoria.test/_reservation/cancel/' . $token, $mails[0]['text']);
        $this->assertStringContainsString('https://trattoria.test/_reservation/ics/' . $token, $mails[0]['text']);
        $this->assertStringContainsString('New reservation: 10 Jan 2030 19:00, 4 people', $mails[1]['subject']);
        $this->assertStringContainsString("Guest: Eva\nEmail: eva@example.com", $mails[1]['text']);
        $this->assertStringNotContainsString($token, $mails[1]['text'], 'the team never gets the guest link');
        $this->assertStringContainsString('/admin/reservations?date=2030-01-10', $mails[1]['text']);
        $this->assertSame(hash('sha256', $token), $this->db()->value('SELECT token_hash FROM {reservations} WHERE id = ?', [$r['reservation']['id']]));
    }

    public function testTheTeamMailOfANewTableCanBeSwitchedOffButARequestAlwaysReachesIt(): void
    {
        $area = $this->area(['notify' => false]);
        $this->book($area, '2030-01-10 19:00', 4);
        $this->assertSame(['eva@example.com'], array_column($this->mails(), 'to'), 'switched off: only the guest');

        $this->clearMails();
        $r = $this->book($area, '2030-01-10 21:00', 8);
        $this->assertSame('pending', $r['reservation']['status']);
        $mails = $this->mails();
        $this->assertSame(['eva@example.com', 'host@example.test'], array_column($mails, 'to'), 'the open request is ALWAYS mailed to the team');
        $this->assertSame('Your request at Trattoria: 10 Jan 2030, 21:00 (not yet confirmed)', $mails[0]['subject']);
        $this->assertStringContainsString('You will hear from us by 3 Jan 2030 10:00', $mails[0]['text']);
        $this->assertStringContainsString('/_reservation/cancel/' . $this->token($r), $mails[0]['text'], 'the withdraw link');
        $this->assertStringNotContainsString('/_reservation/ics/', $mails[0]['text'], 'no calendar file for an open request');
        $this->assertStringContainsString('Request waiting for your answer', $mails[1]['subject']);
        $this->assertStringContainsString('Accept or decline the request by 3 Jan 2030 10:00', $mails[1]['text']);
    }

    public function testTheTeamMailGoesToTheSiteEmailWhenTheAreaHasNoAddress(): void
    {
        $area = $this->area(['notify_email' => '']);
        $this->book($area, '2030-01-10 19:00', 2);
        $this->assertSame(['eva@example.com', 'owner@example.test'], array_column($this->mails(), 'to'));
    }

    public function testAcceptingARequestRenewsTheLinkAndMailsTheCalendarFile(): void
    {
        $area = $this->area();
        $r = $this->book($area, '2030-01-10 19:00', 8);
        $first = $this->token($r);
        $id = (int) $r['reservation']['id'];
        $this->assertNull(ReservationFlow::ics($this->app(), $first), 'an open request has no calendar file');
        $this->clearMails();

        $ok = ReservationFlow::accept($this->app(), $id, false, 'admin', $this->now);
        $this->assertSame('ok', $ok['result']);
        $this->assertArrayNotHasKey('token', $ok['reservation']);
        $mails = $this->mails();
        $this->assertCount(1, $mails);
        $this->assertSame(['eva@example.com'], array_column($mails, 'to'));
        $this->assertSame('Confirmed: your table at Trattoria on 10 Jan 2030, 19:00', $mails[0]['subject']);
        preg_match('~/_reservation/cancel/([a-f0-9]{32})~', $mails[0]['text'], $m);
        $this->assertNotSame($first, $m[1], 'the mail carries a new link');
        $this->assertStringContainsString('/_reservation/ics/' . $m[1], $mails[0]['text']);
        $this->assertSame($id, Reservations::byToken($this->db(), $m[1])['id']);
        $this->assertSame($id, Reservations::byToken($this->db(), $first)['id'], 'the link of the first mail keeps working');
        $this->assertSame(hash('sha256', $m[1]), $this->db()->value('SELECT token_hash FROM {reservations} WHERE id = ?', [$id]), 'only the hash is stored');

        $ics = (string) ReservationFlow::ics($this->app(), $m[1]);
        $this->assertStringContainsString("BEGIN:VCALENDAR\r\n", $ics);
        $this->assertStringContainsString('DTSTART:20300110T', $ics);
        $this->assertStringContainsString('SUMMARY:Table at Trattoria', $ics);
        $this->assertStringContainsString('UID:talea-reservation-' . $ok['reservation']['public_id'] . '@trattoria.test', $ics);
        $this->assertSame('invalid', ReservationFlow::accept($this->app(), $id, false, 'admin', $this->now)['result'], 'a second accept changes nothing');
        $this->assertCount(1, $this->mails());
    }

    public function testDecliningAndCancellingMailTheGuest(): void
    {
        $area = $this->area();
        $request = $this->book($area, '2030-01-10 19:00', 8);
        $table = $this->book($area, '2030-01-10 21:00', 2);
        $this->clearMails();

        $this->assertTrue(ReservationFlow::decline($this->app(), (int) $request['reservation']['id'], 'admin'));
        $this->assertFalse(ReservationFlow::decline($this->app(), (int) $request['reservation']['id'], 'admin'));
        $mails = $this->mails();
        $this->assertSame('Your request at Trattoria on 10 Jan 2030: unfortunately not possible', $mails[0]['subject']);
        $this->assertStringContainsString('Nothing is reserved.', $mails[0]['text']);
        $this->assertStringContainsString('pick another date: https://trattoria.test/reservation', $mails[0]['text'], 'the page of the form');
        $this->assertStringContainsString('call us: +49 30 1234567', $mails[0]['text']);

        $this->assertTrue(ReservationFlow::cancel($this->app(), (int) $table['reservation']['id'], 'admin'));
        $this->assertSame('Your reservation at Trattoria on 10 Jan 2030 was cancelled', $this->mails()[1]['subject']);
        $this->assertSame(['declined', 'cancelled'], [Reservations::find($this->db(), (int) $request['reservation']['id'])['status'], Reservations::find($this->db(), (int) $table['reservation']['id'])['status']]);
    }

    public function testAGuestMailIsWrittenInTheLanguageOfTheReservation(): void
    {
        $area = $this->area();
        (new Settings($this->db()))->set('additional_languages', 'de');
        $this->book($area, '2030-01-10 19:00', 4, ['language' => 'de']);
        $expected = \Talea\Core\Language::runWith('de', fn (): string => t('Your reservation at %s on %s, %s', 'Trattoria', format_date('2030-01-10'), '19:00'));
        $this->assertSame($expected, $this->mails()[0]['subject'], 'texts and date format come from the language of the reservation');
        $this->assertNotSame('Your reservation at Trattoria on 10 Jan 2030, 19:00', $expected);
    }

    public function testAnOwnTextOfAMessageWinsAndTheCatalogueKnowsThePlaceholders(): void
    {
        $area = $this->area();
        $s = new Settings($this->db());
        $s->set(Messages::key('reservation_confirmation', 'subject'), 'Booked: {date} {time} at {site name}');
        $this->book($area, '2030-01-10 19:00', 4);
        $this->assertSame('Booked: 10 Jan 2030 19:00 at Trattoria', $this->mails()[0]['subject']);
        $this->assertNull(Messages::check('reservation_request', '{people} {deadline} {withdraw link}'));
        $this->assertNotNull(Messages::check('reservation_request', '{cancel link}'));
    }

    public function testTheTeamEntersAReservationByHandAndMayOverbook(): void
    {
        $area = $this->area(['capacity' => 4]);
        $this->assertSame('ok', $this->book($area, '2030-01-10 19:00', 4)['result']);
        $this->clearMails();

        $full = $this->book($area, '2030-01-10 19:00', 2, ['by' => 'admin', 'name' => 'Walk-in', 'email' => '', 'source' => 'walk_in']);
        $this->assertSame('full', $full['result']);
        $forced = $this->book($area, '2030-01-10 19:00', 2, ['by' => 'admin', 'name' => 'Walk-in', 'email' => '', 'source' => 'walk_in', 'force' => true]);
        $this->assertSame('ok', $forced['result']);
        $this->assertSame('walk_in', $forced['reservation']['source']);
        $this->assertSame([], $this->mails(), 'no address, and the team needs no mail about its own entry');

        $phone = $this->book($area, '2030-01-11 19:00', 2, ['by' => 'admin', 'source' => 'unknown']);
        $this->assertSame('manual', $phone['reservation']['source'], 'a source of the team is one of manual, phone, walk_in');
        $this->assertSame(['eva@example.com'], array_column($this->mails(), 'to'), 'with an address the guest gets the confirmation');
        $this->clearMails();
        $this->assertSame('ok', $this->book($area, '2030-01-12 19:00', 2, ['by' => 'admin', 'notify_guest' => false])['result']);
        $this->assertSame([], $this->mails());
        $this->assertSame(['manual', 'customer'], [$this->db()->value("SELECT source FROM {reservations} WHERE party_size = 2 AND starts_at = '2030-01-12 19:00:00'"), 'customer']);
    }

    public function testTheCancelDeadlineIsExactlyCancelHoursBeforeTheStart(): void
    {
        $area = $this->area(['cancel_hours' => 3]);
        $token = $this->token($this->book($area, '2030-01-10 19:00', 2));

        $s = ReservationFlow::state($this->app(), $token, new \DateTimeImmutable('2030-01-10 16:00:00'));
        $this->assertSame(['confirmed', true, '2030-01-10 16:00:00'], [$s['state'], $s['can_cancel'], $s['cancel_deadline']]);
        $late = new \DateTimeImmutable('2030-01-10 16:00:01');
        $this->assertFalse(ReservationFlow::state($this->app(), $token, $late)['can_cancel']);
        $this->assertSame(['result' => 'invalid', 'field' => 'cancel', 'reason' => 'cancel_deadline', 'contact' => '+49 30 1234567'], ReservationFlow::cancelByToken($this->app(), $token, $late));
        $this->assertSame('confirmed', Reservations::byToken($this->db(), $token)['status'], 'nothing changed');

        $this->clearMails();
        $this->assertSame(['result' => 'ok'], ReservationFlow::cancelByToken($this->app(), $token, new \DateTimeImmutable('2030-01-10 16:00:00')));
        $row = Reservations::byToken($this->db(), $token);
        $this->assertSame(['cancelled', 'customer'], [$row['status'], $row['cancelled_by']]);
        $this->assertStringContainsString('Reservation cancelled: 10 Jan 2030 19:00, 2 people', $this->mails()[0]['subject']);
        $this->assertSame('host@example.test', $this->mails()[0]['to']);
        $this->assertSame(['result' => 'invalid', 'field' => 'reservation', 'reason' => 'state', 'state' => 'cancelled'], ReservationFlow::cancelByToken($this->app(), $token, $this->now));
        $this->assertSame(['result' => 'invalid', 'field' => 'reservation', 'reason' => 'not_found'], ReservationFlow::cancelByToken($this->app(), str_repeat('a', 32), $this->now));
        $this->assertNull(ReservationFlow::state($this->app(), 'nonsense'));
    }

    public function testAZeroHourDeadlineAllowsCancellingUntilTheStartItself(): void
    {
        $area = $this->area(['cancel_hours' => 0]);
        $token = $this->token($this->book($area, '2030-01-10 19:00', 2));
        $this->assertTrue(ReservationFlow::state($this->app(), $token, new \DateTimeImmutable('2030-01-10 19:00:00'))['can_cancel']);
        $this->assertFalse(ReservationFlow::state($this->app(), $token, new \DateTimeImmutable('2030-01-10 19:00:01'))['can_cancel']);
    }

    public function testACancelByAGuestMailsTheTeamOnlyWhenTheAreaMailIsOn(): void
    {
        $area = $this->area(['notify' => false]);
        $token = $this->token($this->book($area, '2030-01-10 19:00', 2));
        $this->clearMails();
        $this->assertSame('ok', ReservationFlow::cancelByToken($this->app(), $token, $this->now)['result']);
        $this->assertSame([], $this->mails());
    }

    public function testAnOpenRequestCanBeWithdrawnAnyTimeWhileItIsOpen(): void
    {
        $area = $this->area(['notify' => false]);
        $r = $this->book($area, '2030-01-10 19:00', 8);
        $token = $this->token($r);
        $this->assertSame(['pending', false, true], array_values(array_intersect_key(ReservationFlow::state($this->app(), $token, $this->now), ['state' => 1, 'can_cancel' => 1, 'can_withdraw' => 1])));
        $this->assertSame('invalid', ReservationFlow::cancelByToken($this->app(), $token, $this->now)['result'], 'an open request is not cancelled but withdrawn');
        $this->clearMails();

        // the last minute before the hold ends (start - 2 h = 17:00 is earlier than created + 48 h only for a near table; here 3 Jan 10:00)
        $this->assertSame(['result' => 'ok'], ReservationFlow::withdrawByToken($this->app(), $token, new \DateTimeImmutable('2030-01-03 09:59:59')));
        $row = Reservations::byToken($this->db(), $token);
        $this->assertSame(['withdrawn', 'customer', null], [$row['status'], $row['cancelled_by'], $row['hold_until']]);
        $mails = $this->mails();
        $this->assertSame(['host@example.test'], array_column($mails, 'to'), 'a withdrawn request is mailed to the team even with the area mail off');
        $this->assertStringContainsString('Request withdrawn: 10 Jan 2030 19:00, 8 people', $mails[0]['subject']);
        $this->assertSame('withdrawn', ReservationFlow::state($this->app(), $token, $this->now)['state']);
        $this->assertSame(['result' => 'invalid', 'field' => 'reservation', 'reason' => 'state', 'state' => 'withdrawn'], ReservationFlow::withdrawByToken($this->app(), $token, $this->now));
        $this->assertSame('ok', $this->book($area, '2030-01-10 19:00', 8)['result'], 'the seats are free again');
    }

    public function testARequestWhoseHoldRanOutCannotBeWithdrawnAnyMore(): void
    {
        $area = $this->area();
        $token = $this->token($this->book($area, '2030-01-10 19:00', 8));
        $late = new \DateTimeImmutable('2030-01-03 10:00:00');
        $this->assertSame('expired', ReservationFlow::state($this->app(), $token, $late)['state'], 'before the job swept it');
        $this->assertSame(['result' => 'invalid', 'field' => 'reservation', 'reason' => 'state', 'state' => 'expired'], ReservationFlow::withdrawByToken($this->app(), $token, $late));
    }

    public function testAGuestPageStateForEveryStatus(): void
    {
        $area = $this->area();
        $tokens = [];
        foreach (['2030-01-10 17:00' => 'declined', '2030-01-10 18:00' => 'done', '2030-01-10 19:00' => 'no_show'] as $slot => $status) {
            $r = $this->book($area, $slot, 2);
            $tokens[$status] = $this->token($r);
            $id = (int) $r['reservation']['id'];
            $status === 'declined' ? $this->db()->update('reservations', ['status' => 'declined'], ['id' => $id]) : Reservations::setStatus($this->app(), $id, $status);
        }
        foreach ($tokens as $status => $token) {
            $s = ReservationFlow::state($this->app(), $token, $this->now);
            $this->assertSame([$status, false, false], [$s['state'], $s['can_cancel'], $s['can_withdraw']], $status);
            $this->assertSame('Dining room', $s['reservation']['area']);
            $this->assertArrayNotHasKey('token_hash', $s['reservation']);
            $this->assertArrayNotHasKey('id', $s['reservation']);
        }
    }

    public function testArrivedNoShowAndTheUndo(): void
    {
        $area = $this->area(['capacity' => 4]);
        $id = (int) $this->book($area, '2030-01-10 19:00', 4)['reservation']['id'];
        $this->assertTrue(Reservations::setStatus($this->app(), $id, 'no_show'));
        $this->assertSame('ok', $this->book($area, '2030-01-10 19:00', 4)['result'], 'a no-show frees its seats');
        $this->assertFalse(Reservations::setStatus($this->app(), $id, 'done'), 'only a confirmed reservation is marked');
        $this->assertTrue(Reservations::undoStatus($this->app(), $id), 'Undo: back to confirmed');
        $this->assertSame('confirmed', Reservations::find($this->db(), $id)['status']);
        $this->assertFalse(Reservations::undoStatus($this->app(), $id), 'nothing to undo');
        $this->assertTrue(Reservations::setStatus($this->app(), $id, 'done'));
        $this->assertTrue(Reservations::undoStatus($this->app(), $id));
        $this->assertSame(['no_show', 'undo', 'done', 'undo'], array_column($this->db()->all("SELECT action FROM {change_log} WHERE module = 'reservations' AND action <> 'area_create' ORDER BY log_id"), 'action'), 'every team action is in the change log');
    }

    public function testARequestThatRanOutIsClosedAndTheGuestIsToldExactlyOnce(): void
    {
        $area = $this->area();
        $r = $this->book($area, '2030-01-10 19:00', 8);
        $id = (int) $r['reservation']['id'];
        $this->clearMails();

        $before = new \DateTimeImmutable('2030-01-03 09:59:59');
        $this->assertSame(['closed' => 0, 'mailed' => 0], ReservationFlow::closeExpired($this->app(), $before));
        $later = new \DateTimeImmutable('2030-01-03 10:00:00');
        $this->assertSame(['closed' => 1, 'mailed' => 1], ReservationFlow::closeExpired($this->app(), $later));
        $this->assertSame(['closed' => 0, 'mailed' => 0], ReservationFlow::closeExpired($this->app(), $later), 'a second run sends nothing');
        $this->assertSame(['closed' => 0, 'mailed' => 0], ReservationFlow::closeExpired($this->app(), $later->modify('+1 hour')));

        $mails = $this->mails();
        $this->assertCount(1, $mails);
        $this->assertSame(['eva@example.com'], array_column($mails, 'to'));
        $this->assertSame('Your request at Trattoria on 10 Jan 2030 was not confirmed', $mails[0]['subject']);
        $this->assertStringContainsString('Call us (+49 30 1234567) or choose a new date: https://trattoria.test/reservation. We are sorry.', $mails[0]['text']);
        $row = Reservations::find($this->db(), $id);
        $this->assertSame('expired', $row['status']);
        $this->assertSame('2030-01-03 10:00:00', $row['expired_notified_at']);
        $this->assertSame('expired', ReservationFlow::state($this->app(), $this->token($r), $later)['state']);
    }

    public function testTheDailyCleanUpMayExpireFirstTheJobStillMailsOnce(): void
    {
        $area = $this->area();
        $id = (int) $this->book($area, '2030-01-10 19:00', 8)['reservation']['id'];
        $this->clearMails();
        $this->db()->run("UPDATE {reservations} SET hold_until = '2020-01-01 00:00:00' WHERE id = ?", [$id]);
        $this->assertSame(1, Reservations::closeExpired($this->db()), 'what Notifications::purgePersonalData does');
        $this->assertSame([], $this->mails());
        $this->assertSame(1, ReservationFlow::closeExpired($this->app(), new \DateTimeImmutable('2029-12-31 10:00:00'))['mailed']);
        $this->assertSame(0, ReservationFlow::closeExpired($this->app(), new \DateTimeImmutable('2029-12-31 10:00:00'))['mailed']);
        $this->assertCount(1, $this->mails());
    }

    public function testNoExpiryMailForARequestWhoseTimeHasPassedOrWithoutAnAddress(): void
    {
        $area = $this->area();
        $past = (int) $this->book($area, '2030-01-10 19:00', 8)['reservation']['id'];
        $none = (int) $this->book($area, '2030-01-10 21:00', 8, ['by' => 'customer', 'email' => 'x@example.com'])['reservation']['id'];
        $this->db()->update('reservations', ['email' => ''], ['id' => $none]);
        $this->clearMails();

        $this->assertSame(['closed' => 2, 'mailed' => 0], ReservationFlow::closeExpired($this->app(), new \DateTimeImmutable('2030-01-11 12:00:00')));
        $this->assertSame([], $this->mails());
        $this->assertNotNull(Reservations::find($this->db(), $past)['expired_notified_at'], 'marked, so it is never looked at again');
        $this->assertNotNull(Reservations::find($this->db(), $none)['expired_notified_at']);
    }

    public function testTheJobSweepsRequestsEvenWithTheFeatureOff(): void
    {
        $area = $this->area();
        $id = (int) $this->book($area, '2030-01-10 19:00', 8)['reservation']['id'];
        $this->clearMails();
        $this->assertSame('closed 0, mailed 0', ReservationFlow::run($this->app()));
        (new Settings($this->db()))->set('extensions', '');
        $this->db()->run("UPDATE {reservations} SET hold_until = '2020-01-01 00:00:00' WHERE id = ?", [$id]);
        $this->assertSame('closed 1, mailed 1', ReservationFlow::run($this->app()), 'the hold ran out: the request expires and the guest hears of it now, not after a switch-on');
        $this->assertSame('expired', Reservations::find($this->db(), $id)['status']);
    }

    public function testCancellingAnOpenRequestDeclinesItWithoutTheWordCancelled(): void
    {
        $area = $this->area();
        $id = (int) $this->book($area, '2030-01-10 19:00', 8)['reservation']['id'];
        $this->clearMails();
        $this->assertTrue(ReservationFlow::cancel($this->app(), $id, 'admin'));
        $this->assertSame('declined', Reservations::find($this->db(), $id)['status']);
        $mails = $this->mails();
        $this->assertCount(1, $mails);
        $this->assertSame('Your request at Trattoria on 10 Jan 2030: unfortunately not possible', $mails[0]['subject']);
        $this->assertStringContainsString('Nothing is reserved.', $mails[0]['text']);
    }

    public function testTheLinksOfAMailLeadBackIntoTheLanguageVersionOfTheReservation(): void
    {
        $area = $this->area();
        (new Settings($this->db()))->set('additional_languages', 'de');
        (new Settings($this->db()))->set('extensions', 'reservations,languages');
        $id = (int) $this->book($area, '2030-01-10 19:00', 8, ['language' => 'de'])['reservation']['id'];
        $plain = (int) $this->book($area, '2030-01-10 21:00', 8)['reservation']['id'];
        $this->clearMails();
        ReservationFlow::decline($this->app(), $id, 'admin');
        ReservationFlow::decline($this->app(), $plain, 'admin');
        $mails = $this->mails();
        $this->assertStringContainsString('https://trattoria.test/de/reservation', $mails[0]['text'], 'a mail sent by the team keeps the prefix of the guest');
        $this->assertStringNotContainsString('/de/', $mails[1]['text'], 'the default language has none');
        $this->assertStringContainsString('https://trattoria.test/reservation', $mails[1]['text']);
    }

    public function testAPageTextIsFilledWithTheReservation(): void
    {
        $area = $this->area();
        $r = $this->book($area, '2030-01-10 19:00', 1);
        $row = Reservations::find($this->db(), (int) $r['reservation']['id']);
        $this->assertSame('Thursday, 10 Jan 2030 at 19:00 for 1 person. We have sent you a confirmation to eva@example.com.', \Talea\Core\ReservationMails::pageText($this->app(), 'reservation_thanks_details', $row));
        $this->assertSame('Online cancelling is no longer possible. Please call us: +49 30 1234567.', \Talea\Core\ReservationMails::pageText($this->app(), 'reservation_cancel_late', $row));
    }
}
