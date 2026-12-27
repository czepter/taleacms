<?php

declare(strict_types=1);

namespace Talea\Tests\Site\ImportersBooking;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * TALEA-52 stage B: the administration of table reservations – the module is gone with the feature off, a section permission guards it,
 * the day list, an entry by hand with the overbook warning, the marks of the host (arrived, no-show with undo, cancel), requests, and the set-up
 * of an area with its hours and days off. One site for the class; the tests build on each other in the order they are written.
 */
#[Group('site')]
final class ReservationsAdminTest extends SiteTestCase
{
    private static ?string $day = null;
    private static string $area = '';
    private static ?Http $editor = null;

    private function day(): string
    {
        return self::$day ??= date('Y-m-d', strtotime('+10 days'));
    }

    /** Follows one redirect of a POST as the same browser. */
    private function follow(Response $response, ?Http $as = null): Response
    {
        $this->assertSame(302, $response->status, 'a redirect');

        return ($as ?? $this->site()->admin())->get((string) preg_replace('~^https?://[^/]+~', '', $response->redirect));
    }

    private function post(string $action, array $fields, string $form = 'list', ?Http $as = null): Response
    {
        $as ??= $this->site()->admin();

        return $as->post('/admin.php?module=reservations&action=' . $action, ['_csrf' => $as->get('/admin.php?module=reservations&action=' . $form)->csrf()] + $fields);
    }

    private function rows(string $where = '1 = 1'): string
    {
        return (string) $this->site()->value("SELECT GROUP_CONCAT(CONCAT(name, ':', status, ':', party_size) ORDER BY id) FROM tl_reservations WHERE $where");
    }

    public function testTheModuleIsGoneWhileTheFeatureIsOff(): void
    {
        $this->assertPage('/admin.php?module=reservations', 403, message: 'reservations off: no admin module');
        $this->assertPageLacks('/admin.php', 'module=reservations', message: 'reservations off: not in the menu');
        $this->site()->setting('extensions', $this->site()->settingValue('extensions') . ',reservations');
    }

    public function testAnEditorNeedsTheSection(): void
    {
        $site = $this->site();
        $this->adminPost('/admin.php?module=roles&action=save', ['role_id' => 0, 'name' => 'Host', 'level' => 1, 'modules' => ['pages']], '/admin.php?module=roles');
        $role = (int) $site->value("SELECT role_id FROM tl_role WHERE name = 'Host'");
        $this->adminPost('/admin.php?module=users&action=save', ['user_id' => 0, 'name' => 'Host', 'username' => 'host', 'password' => $site->password, 'admin' => 'r' . $role]);
        self::$editor = $site->client('host');
        $site->signIn(self::$editor, 'host');
        $this->assertPage('/admin.php?module=reservations', 403, as: self::$editor, message: 'an editor without the section is refused');
        $this->adminPost('/admin.php?module=roles&action=save', ['role_id' => $role, 'name' => 'Host', 'level' => 1, 'modules' => ['pages', 'reservations']], '/admin.php?module=roles');
        $this->assertPage('/admin.php?module=reservations', 200, 'Set up the reservations first.', self::$editor, 'with the section the list opens (no area yet)');
        $this->assertPage('/admin.php?module=reservations&action=areas', 403, as: self::$editor, message: 'the set-up is the administrator\'s');
    }

    public function testAnAreaIsSavedWithDefaultsAndHours(): void
    {
        $site = $this->site();
        $form = $this->assertPage('/admin.php?module=reservations&action=area_edit', 200, ['name="hours[1]"', 'name="slot_step_min"'])->body;
        $this->assertMatchesRegularExpression('/name="capacity"[^>]*value="20"/', $form, 'a new area starts from the defaults of the product');
        $hours = [];
        foreach (range(1, 7) as $d) {
            $hours[$d] = '12:00-14:00, 18:00-22:00';
        }
        $r = $this->post('area_save', ['id' => '', 'name' => 'Terrace', 'active' => '1', 'capacity' => '10', 'max_per_slot' => '', 'slot_step_min' => '30', 'duration_min' => '90', 'min_party' => '1',
            'max_party' => '12', 'confirm_from_party' => '6', 'lead_min' => '0', 'horizon_days' => '365', 'cancel_hours' => '1', 'notify' => '1', 'notify_email' => '', 'hours' => $hours], 'area_edit');
        $page = $this->follow($r);
        $this->assertStringContainsString('Settings saved. They apply to new reservations.', $page->body);
        $this->assertMatchesRegularExpression('/\w+ 18:00: 10 seats, 0 taken|\w+ 12:00: 10 seats, 0 taken/', $page->body, 'the preview line comes from real data');
        self::$area = (string) $site->value("SELECT public_id FROM tl_reservation_areas WHERE name = 'Terrace'");
        $this->assertSame('2', (string) $site->value('SELECT COUNT(*) FROM tl_reservation_hours WHERE weekday = 1'), 'two shifts on a weekday');
        $bad = $this->post('area_save', ['id' => self::$area, 'name' => 'Terrace', 'capacity' => '10', 'slot_step_min' => '30', 'duration_min' => '90', 'min_party' => '1', 'max_party' => '12', 'lead_min' => '0',
            'horizon_days' => '365', 'cancel_hours' => '1', 'hours' => [1 => '18:00-17:00']], 'area_edit');
        $this->assertSame(200, $bad->status);
        $this->assertStringContainsString('A shift must end after it starts, or run past midnight for no more than 18 hours in total.', $bad->body, 'wrong hours are explained and nothing is saved');
    }

    public function testADayWithoutReservationsIsEmpty(): void
    {
        $this->assertPage('/admin.php?module=reservations&date=' . $this->day(), 200, ['There are no reservations for this day yet.', 'Add reservation', '0 of 10 seats taken'], message: 'empty day');
    }

    public function testAReservationIsEnteredByHand(): void
    {
        $fields = ['area' => self::$area, 'date' => $this->day(), 'time' => '19:00', 'party' => '4', 'name' => 'Anna Muster', 'email' => '', 'phone' => '+49 30 1234567', 'note' => 'Nut allergy at the table', 'source' => 'phone'];
        $page = $this->follow($this->post('create', $fields, 'new'));
        $this->assertStringContainsString('The reservation is saved.', $page->body);
        $this->assertSame('Anna Muster:confirmed:4', $this->rows());
        $list = $this->assertPage('/admin.php?module=reservations&date=' . $this->day(), 200, ['Anna Muster', '4 of 10 seats taken', '1 reservation', 'href="tel:+49301234567"', 'Allergy', '19:00'])->body;
        $this->assertStringContainsString('aria-label="Arrived: Anna Muster"', $list, 'the buttons name the guest');
        $this->assertStringContainsString('data-confirm="Cancel the reservation of Anna Muster? The guest gets an e-mail."', $list);
        $refused = $this->post('create', ['name' => ''] + $fields, 'new');
        $this->assertSame(200, $refused->status, 'a refused entry answers in the form, it does not redirect');
        $this->assertStringContainsString('Enter the name of the guest.', $refused->body);
    }

    public function testTooManySeatsWarnAndMayBeEnteredAnyway(): void
    {
        $fields = ['area' => self::$area, 'date' => $this->day(), 'time' => '19:00', 'party' => '8', 'name' => 'Big Table', 'email' => '', 'phone' => '', 'note' => '', 'source' => 'walk_in'];
        $warn = $this->post('create', $fields, 'new');
        $this->assertSame(200, $warn->status, 'a full time re-shows the form');
        $this->assertStringContainsString('At 19:00 4 of 10 seats are taken. With this reservation it would be 12. Enter it anyway?', $warn->body);
        $this->assertStringContainsString('name="force" value="1"', $warn->body);
        $this->assertStringContainsString('value="Big Table"', $warn->body, 'the form stays filled');
        $this->assertSame('Anna Muster:confirmed:4', $this->rows(), 'nothing saved before the person confirms');
        $this->follow($this->post('create', ['force' => '1'] + $fields, 'new'));
        $this->assertSame('Anna Muster:confirmed:4,Big Table:confirmed:8', $this->rows(), 'overbooked on purpose');
        $this->assertPage('/admin.php?module=reservations&date=' . $this->day(), 200, '12 of 10 seats taken');
    }

    public function testEditMovesAReservation(): void
    {
        $id = (string) $this->site()->value("SELECT public_id FROM tl_reservations WHERE name = 'Big Table'");
        $this->assertPage('/admin.php?module=reservations&action=edit&id=' . $id, 200, ['Big Table', 'name="party"']);
        $this->follow($this->post('update', ['id' => $id, 'date' => $this->day(), 'time' => '20:00', 'party' => '6'], 'new'));
        $this->assertSame('20:00:00', substr((string) $this->site()->value('SELECT starts_at FROM tl_reservations WHERE public_id = ?', [$id]), 11, 8));
        $this->assertSame('6', (string) $this->site()->value('SELECT party_size FROM tl_reservations WHERE public_id = ?', [$id]));
    }

    public function testArrivedNoShowUndoAndCancel(): void
    {
        $id = (string) $this->site()->value("SELECT public_id FROM tl_reservations WHERE name = 'Anna Muster'");
        $keep = ['date' => $this->day()];
        $this->follow($this->post('arrived', ['id' => $id] + $keep));
        $this->assertSame('done', $this->site()->value('SELECT status FROM tl_reservations WHERE public_id = ?', [$id]));
        $this->follow($this->post('undo', ['id' => $id] + $keep));
        $this->assertSame('confirmed', $this->site()->value('SELECT status FROM tl_reservations WHERE public_id = ?', [$id]));

        $response = $this->post('no_show', ['id' => $id] + $keep);
        $this->assertSame('no_show', $this->site()->value('SELECT status FROM tl_reservations WHERE public_id = ?', [$id]));
        $page = $this->follow($response)->body;
        $this->assertStringContainsString('Marked as no-show.', $page);
        $this->assertStringContainsString('data-autohide="8000"', $page);
        $this->assertStringContainsString('aria-label="Undo: Anna Muster"', $page);
        $this->follow($this->post('undo', ['id' => $id] + $keep));
        $this->assertSame('confirmed', $this->site()->value('SELECT status FROM tl_reservations WHERE public_id = ?', [$id]), 'undo takes the no-show back');

        $this->follow($this->post('cancel', ['id' => $id] + $keep));
        $this->assertSame('cancelled', $this->site()->value('SELECT status FROM tl_reservations WHERE public_id = ?', [$id]));
        $this->assertPageLacks('/admin.php?module=reservations&date=' . $this->day(), 'Anna Muster', message: 'cancelled ones are hidden by default');
        $this->assertPage('/admin.php?module=reservations&hide=0&date=' . $this->day(), 200, ['Anna Muster', 'Cancelled'], message: 'and shown on request');
        $gone = $this->follow($this->post('cancel', ['id' => $id] + $keep))->body;
        $this->assertStringContainsString('This reservation can no longer be changed. The list was refreshed.', $gone, 'a reservation that is already cancelled');
    }

    public function testRequestsAreAcceptedOrDeclined(): void
    {
        $site = $this->site();
        $area = $site->internalId('reservation_areas', self::$area);
        $insert = function (string $name, string $time) use ($site, $area): string {
            $uuid = sprintf('%08x-%04x-4%03x-a%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, PHP_INT_MAX >> 16));
            $site->exec('INSERT INTO tl_reservations (public_id, area_id, starts_at, ends_at, party_size, name, email, phone, note, status, token_hash, hold_until, cancelled_by, source, language, created_at) '
                . "VALUES (?, ?, ?, ?, 8, ?, '', '', '', 'pending', ?, ?, '', '', '', ?)", [$uuid, $area, $this->day() . ' ' . $time . ':00', $this->day() . ' ' . $time . ':00', $name, hash('sha256', $uuid), date('Y-m-d H:i:s', strtotime('+2 days')), date('Y-m-d H:i:s')]);

            return $uuid;
        };
        $accept = $insert('Request One', '12:00');
        $decline = $insert('Request Two', '12:30');
        $page = $this->assertPage('/admin.php?module=reservations&date=' . $this->day(), 200, ['Open requests (2)', 'Requested', 'Answer by'])->body;
        $this->assertStringContainsString('Decline the request of Request Two? The guest gets an e-mail.', $page);
        $this->assertPage('/admin.php?module=reservations&action=requests', 200, ['Request One', 'Request Two']);
        $this->assertStringContainsString('Accepted.', $this->follow($this->post('accept', ['id' => $accept, 'date' => $this->day()]))->body);
        $this->assertSame('confirmed', $site->value('SELECT status FROM tl_reservations WHERE public_id = ?', [$accept]));
        $this->follow($this->post('decline', ['id' => $decline, 'from' => 'requests']));
        $this->assertSame('declined', $site->value('SELECT status FROM tl_reservations WHERE public_id = ?', [$decline]));
        $again = $this->follow($this->post('decline', ['id' => $decline, 'from' => 'requests']))->body;
        $this->assertStringContainsString('This request is no longer open. The list was refreshed.', $again);
    }

    public function testClosingADayWithReservationsAsksFirst(): void
    {
        $fields = ['area' => '', 'off_from' => $this->day(), 'off_to' => '', 'note' => 'Private party'];
        $ask = $this->post('off_add', $fields, 'areas');
        $this->assertSame(200, $ask->status);
        $this->assertMatchesRegularExpression('/There (is 1 reservation|are \d+ reservations) for this day\./', $ask->body);
        $this->assertStringContainsString('View reservations', $ask->body);
        $this->assertSame('0', (string) $this->site()->value('SELECT COUNT(*) FROM tl_reservation_off'), 'nothing written before the person confirms');
        $this->follow($this->post('off_add', ['force' => '1'] + $fields, 'areas'));
        $this->assertSame('1', (string) $this->site()->value('SELECT COUNT(*) FROM tl_reservation_off'));
        $this->assertPage('/admin.php?module=reservations&action=areas', 200, ['Closed days', 'Private party', 'Terrace']);
        $off = (string) $this->site()->value('SELECT public_id FROM tl_reservation_off');
        $this->follow($this->post('off_remove', ['id' => $off], 'areas'));
        $this->assertSame('0', (string) $this->site()->value('SELECT COUNT(*) FROM tl_reservation_off'));
    }

    public function testLoweringTheCapacityWarnsAndDeletingKeepsReservations(): void
    {
        $base = ['id' => self::$area, 'name' => 'Terrace', 'active' => '1', 'capacity' => '3', 'slot_step_min' => '30', 'duration_min' => '90', 'min_party' => '1', 'max_party' => '12', 'confirm_from_party' => '6',
            'lead_min' => '0', 'horizon_days' => '365', 'cancel_hours' => '1'];
        $page = $this->follow($this->post('area_save', $base, 'area_edit'))->body;
        $this->assertStringContainsString('than the new capacity (3). Existing reservations stay. Only no new ones are added.', $page);
        $this->assertStringContainsString('Settings saved. They apply to new reservations.', $page);
        $this->assertSame('1', (string) $this->site()->value('SELECT COUNT(*) FROM tl_reservation_areas WHERE active = TRUE'));
        $this->assertStringContainsString('switched off instead', $this->follow($this->post('area_delete', ['id' => self::$area], 'areas'))->body, 'an area with reservations is switched off');
        $this->assertSame('0', (string) $this->site()->value('SELECT COUNT(*) FROM tl_reservation_areas WHERE active = TRUE'));
        $this->assertSame('1', (string) $this->site()->value('SELECT COUNT(*) FROM tl_reservation_areas'));
    }
}
