<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Talea\Core\Backup;
use Talea\Tests\Support\DatabaseTestCase;

/** Backup::changedSince(): what makes the next daily backup, on every engine. */
#[CoversClass(Backup::class)]
final class BackupChangesTest extends DatabaseTestCase
{
    private const string OLD = '2020-01-01 10:00:00';

    private function since(): int
    {
        return strtotime('2021-01-01 00:00:00');
    }

    /** One row of $table whose time column $column says $time and every other time column says the old day. */
    private function row(string $table, string $column, string $time): void
    {
        $db = $this->db();
        $times = array_fill_keys(Backup::FROM_VISITORS[$table], null);
        $times['created_at'] = self::OLD;
        $times[$column] = $time;
        $times = array_filter($times, static fn (?string $value): bool => $value !== null);
        $id = fn (string $name): int => $db->insert($name, match ($name) {
            'booking_services' => ['name' => 'Service'],
            'booking_staff' => ['name' => 'Person'],
            default => ['name' => 'Terrace'],
        });
        $key = bin2hex(random_bytes(8));
        $db->insert($table, $times + match ($table) {
            'enquiries' => ['form' => 'Contact', 'email' => 'a@example.com', 'data' => '[]', 'status' => 0],
            'bookings' => ['service_id' => $id('booking_services'), 'staff_id' => $id('booking_staff'), 'starts_at' => '2030-01-01 10:00:00', 'ends_at' => '2030-01-01 11:00:00', 'token_hash' => hash('sha256', $key), 'status' => $column === 'cancelled_at' ? 'cancelled' : 'confirmed'],
            'reservations' => ['area_id' => $id('reservation_areas'), 'starts_at' => '2030-01-01 10:00:00', 'ends_at' => '2030-01-01 11:30:00', 'party_size' => 2, 'token_hash' => hash('sha256', $key), 'status' => $column === 'cancelled_at' ? 'cancelled' : 'confirmed'],
            'subscribers' => ['email' => $key . '@example.com', 'status' => 0, 'token' => substr(hash('sha256', $key), 0, 32)],
            'members' => ['email' => $key . '@example.com'],
            'form_links' => ['form_id' => null, 'token_hash' => hash('sha256', $key), 'email' => '', 'expires_at' => '2030-01-01 00:00:00'],
        });
    }

    /** @return iterable<string, array{string, string}> */
    public static function timeColumns(): iterable
    {
        foreach (Backup::FROM_VISITORS as $table => $columns) {
            foreach ($columns as $column) {
                yield $table . '.' . $column => [$table, $column];
            }
        }
    }

    public function testNothingChangedWithoutRows(): void
    {
        $this->assertFalse(Backup::changedSince($this->db(), $this->since()));
    }

    #[DataProvider('timeColumns')]
    public function testARecentTimeMakesTheNextBackup(string $table, string $column): void
    {
        $this->row($table, $column, '2021-06-01 12:00:00');
        $this->assertTrue(Backup::changedSince($this->db(), $this->since()), $table . '.' . $column);
    }

    #[DataProvider('timeColumns')]
    public function testAnOldTimeDoesNot(string $table, string $column): void
    {
        $this->row($table, $column, '2020-06-01 12:00:00');
        $this->assertFalse(Backup::changedSince($this->db(), $this->since()), $table . '.' . $column);
    }

    public function testTheChangeLogCounts(): void
    {
        $this->db()->insert('change_log', ['created_at' => '2021-06-01 12:00:00', 'module' => 'test', 'action' => 'change']);
        $this->assertTrue(Backup::changedSince($this->db(), $this->since()));
    }

    /** A sign-in, a reminder and a visit are not something a visitor sent: they must not bring the daily backup. */
    public function testASignInAndAReminderAloneDoNot(): void
    {
        $db = $this->db();
        $db->insert('members', ['email' => 'm@example.com', 'created_at' => self::OLD, 'confirmed_at' => self::OLD, 'last_login_at' => '2021-06-01 12:00:00']);
        $db->insert('bookings', ['service_id' => 1, 'staff_id' => 1, 'starts_at' => '2030-01-01 10:00:00', 'ends_at' => '2030-01-01 11:00:00', 'token_hash' => hash('sha256', 'r'), 'created_at' => self::OLD, 'reminded_at' => '2021-06-01 12:00:00']);
        $db->insert('stats_days', ['day' => '2021-06-01', 'visits' => 10, 'views' => 20]);
        $this->assertFalse(Backup::changedSince($db, $this->since()));
    }

    /** A question the database cannot answer is never read as "nothing changed". */
    public function testADatabaseErrorCountsAsAChange(): void
    {
        $this->assertTrue(Backup::changedSince($this->db(), $this->since(), ['no_such_table' => ['created_at']]));
    }
}
