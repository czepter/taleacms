<?php

declare(strict_types=1);

namespace Talea\Tests\Site\ImportersBooking;

use Talea\Tests\Site\Support\Response;

/**
 * What the guest tests of table reservations (TALEA-52 stage C) stand on: mail that fails (so every e-mail keeps its body in the queue and the
 * guest link can be read from it), the feature switched on, one area (10 seats at the same time, lunch and evening hours every day, a request from
 * 6 people, no lead time) made in the administration, and a page with the Table reservation element. Each class that uses it gets its own copy.
 */
trait ReservationFixture
{
    private static bool $reservationReady = false;
    private static string $areaId = '';
    private static string $source = '';
    private static string $extensionsBefore = '';

    private function reservationFixture(): void
    {
        if (self::$reservationReady) {
            return;
        }
        $site = $this->site();
        foreach (['mail_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => '1', 'smtp_encryption' => 'none', 'smtp_user' => '', 'mail_from' => 'web@example.cz', 'company_phone' => '+49 30 5550123'] as $name => $value) {
            $site->setting($name, $value);
        }
        self::$extensionsBefore = $site->settingValue('extensions');
        $site->setting('extensions', self::$extensionsBefore . ',reservations');
        $admin = $site->admin();
        $csrf = $admin->get('/admin.php?module=reservations&action=area_edit')->csrf();
        $hours = array_fill(1, 7, '12:00-14:00, 18:00-22:00');
        $admin->post('/admin.php?module=reservations&action=area_save', ['_csrf' => $csrf, 'id' => '', 'name' => 'Dining room', 'active' => '1', 'capacity' => '10', 'max_per_slot' => '', 'slot_step_min' => '30', 'duration_min' => '90',
            'min_party' => '1', 'max_party' => '12', 'confirm_from_party' => '6', 'lead_min' => '0', 'horizon_days' => '365', 'cancel_hours' => '1', 'notify' => '1', 'notify_email' => 'host@example.cz', 'hours' => $hours]);
        self::$areaId = (string) $site->value("SELECT public_id FROM tl_reservation_areas WHERE name = 'Dining room'");
        $site->mcp('create_page', ['title' => 'Reserve', 'slug' => 'reserve', 'visible' => true]);
        $page = (int) $site->value("SELECT page_id FROM tl_pages WHERE slug = 'reserve'");
        $site->mcp('save_build', ['id' => $site->publicId('pages', $page), 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [
            ['type' => 'heading', 'tag' => 'h1', 'content' => ['text' => 'Reserve a table']],
            ['id' => 'rs1', 'type' => 'reservation', 'content' => new \stdClass()],
        ]]]]]);
        self::$reservationReady = true;
    }

    /** A day inside the horizon on which the area is open (every day is). */
    private function day(int $ahead = 10): string
    {
        return date('Y-m-d', strtotime('+' . $ahead . ' days'));
    }

    /** The signed fields of the form on the page (a visitor reads them from the markup; the time signature is made the way the server checks it). @return array<string, string> */
    private function signed(?Response $page = null): array
    {
        $page ??= $this->site()->client()->get('/reserve');
        $source = $page->field('source');
        $time = time() - 10;

        return ['source' => $source, 'element' => 'rs1', 'back' => '/reserve', 'as_time' => (string) $time,
            'as_signature' => hash_hmac('sha256', 'reservation|' . $source . '|rs1|' . $time, $this->site()->settingValue('secret_key'))];
    }

    /** A visitor's POST to /_reservation. @param array<string, string> $fields */
    private function reserve(array $fields, bool $json = true, ?string $as = 'visitor'): Response
    {
        $defaults = ['day' => $this->day(), 'time' => '19:00', 'party_size' => '2', 'name' => 'Guest One', 'email' => 'guest1@example.cz', 'phone' => '', 'note' => ''];

        return $this->site()->client($as ?? 'visitor')->post('/_reservation', $fields + $this->signed() + $defaults, $json ? ['Accept: application/json'] : []);
    }

    /** The guest token of the newest mail to an address (the first link in the mail). */
    private function tokenOf(string $to, string $kind = 'cancel', string $order = 'DESC'): string
    {
        $body = (string) $this->site()->value("SELECT body FROM tl_mail WHERE recipient = ? ORDER BY mail_id $order LIMIT 1", [$to]);
        $text = (string) (json_decode($body, true)['text'] ?? '');

        return preg_match('#_reservation/' . $kind . '/([a-f0-9]{32})#', $text, $m) === 1 ? $m[1] : '';
    }

    /** Takes back the limits of the address, so a class that reserves a lot is not stopped by the hourly cap. */
    private function forgetLimits(): void
    {
        $this->site()->exec('DELETE FROM tl_ip_checks');
        $this->site()->php('array_map("unlink", glob(TALEA_ROOT . "/storage/cache/limits/*") ?: []);');
    }

    private function q(string $sql, array $params = []): string
    {
        return (string) $this->site()->value($sql, $params);
    }
}
