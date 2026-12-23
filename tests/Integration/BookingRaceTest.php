<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use Talea\Core\Db;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Accepting a request (Booking::confirm) locks the person, so two acceptances, or an acceptance and a new booking, cannot both
 * take one time. The test's own connection holds a lock while real worker processes run, so the order does not depend on timing
 * of the code. The lock is a write that changes nothing: it is a row lock on MySQL and PostgreSQL and the write lock on SQLite.
 */
final class BookingRaceTest extends DatabaseTestCase
{
    private const string TAKEN = 'This time has been taken meanwhile – propose other times or decline the request.';

    private int $staff = 0;

    private int $service = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->db();
        foreach (['mail_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => '1', 'smtp_encryption' => 'none', 'mail_from' => 'web@example.com', 'site_url' => 'https://example.com'] as $name => $value) {
            $db->upsert('settings', ['name' => $name, 'value' => $value], ['name']);
        }
        $this->service = $db->insert('booking_services', ['name' => 'Race', 'duration_min' => 60]);
        $this->staff = $db->insert('booking_staff', ['name' => 'Race person']);
    }

    protected function tearDown(): void
    {
        if ($this->staff > 0) {
            // the data of this test was committed: a rollback does not remove it
            $db = $this->db();
            if ($db->pdo()->inTransaction()) {
                $db->pdo()->rollBack();
            }
            foreach (['bookings' => 'staff_id', 'booking_staff' => 'id'] as $table => $column) {
                $db->run('DELETE FROM {' . $table . '} WHERE ' . $column . ' = ?', [$this->staff]);
            }
            $db->run('DELETE FROM {booking_services} WHERE id = ?', [$this->service]);
            $db->run('DELETE FROM {mail}');
            $db->run("DELETE FROM {settings} WHERE name IN ('mail_mode', 'smtp_host', 'smtp_port', 'smtp_encryption', 'mail_from', 'site_url')");
            $this->staff = 0;
        }
        parent::tearDown();
    }

    /** A request whose hold ran out: it keeps no other request from being made at the same time. */
    private function request(string $email, string $from, string $to, string $status = 'pending'): int
    {
        return $this->db()->insert('bookings', ['service_id' => $this->service, 'staff_id' => $this->staff, 'starts_at' => '2030-03-04 ' . $from . ':00', 'ends_at' => '2030-03-04 ' . $to . ':00',
            'name' => 'Guest', 'email' => $email, 'status' => $status, 'token_hash' => hash('sha256', $email), 'hold_until' => $status === 'pending' ? '2020-01-01 00:00:00' : null, 'created_at' => '2029-01-01 10:00:00']);
    }

    /** @return array{0: resource, 1: array<int, resource>} a worker that has printed "ready" and is now accepting the request */
    private function worker(int $booking): array
    {
        $job = ['db' => $this->dbConfig(), 'booking' => $booking];
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/Support/booking-confirm-worker.php', json_encode($job, JSON_THROW_ON_ERROR)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $this->assertSame("ready\n", fgets($pipes[1]));

        return [$process, $pipes];
    }

    /** @param array{0: resource, 1: array<int, resource>} $worker the error text Booking::confirm() answered with, null = accepted */
    private function answer(array $worker): ?string
    {
        [$process, $pipes] = $worker;
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $answer = json_decode(trim($out), true);
        $this->assertIsArray($answer, $out . $err);

        return $answer['error'];
    }

    private function lockRows(Db $db, string $table, string $column, int ...$ids): void
    {
        $db->pdo()->beginTransaction();
        foreach ($ids as $id) {
            $db->run('UPDATE {' . $table . '} SET name = name WHERE ' . $column . ' = ?', [$id]);
        }
    }

    public function testTwoOverlappingRequestsAreNotBothAccepted(): void
    {
        $a = $this->request('a@example.com', '10:00', '11:00');
        $b = $this->request('b@example.com', '10:30', '11:30');
        $this->db()->pdo()->commit();
        $this->lockRows($this->db(), 'bookings', 'id', $a, $b);
        $workers = [$this->worker($a), $this->worker($b)];
        usleep(1_500_000);
        $this->db()->pdo()->commit();
        $answers = array_map($this->answer(...), $workers);
        sort($answers);
        $this->assertSame([null, self::TAKEN], $answers, 'one is accepted, the other hears that the time is taken');
        $this->assertSame(1, (int) $this->db()->value("SELECT COUNT(*) FROM {bookings} WHERE staff_id = ? AND status = 'confirmed'", [$this->staff]));
        $this->assertSame(1, (int) $this->db()->value("SELECT COUNT(*) FROM {mail} WHERE recipient IN ('a@example.com', 'b@example.com')"), 'one confirmation');
    }

    public function testARequestIsNotAcceptedOverABookingBeingMade(): void
    {
        $request = $this->request('a@example.com', '10:00', '11:00');
        $this->db()->pdo()->commit();
        $this->lockRows($this->db(), 'booking_staff', 'id', $this->staff);
        $worker = $this->worker($request);
        usleep(1_500_000);
        $this->request('new@example.com', '10:30', '11:30', 'confirmed');
        $this->db()->pdo()->commit();
        $this->assertSame(self::TAKEN, $this->answer($worker));
        $this->assertSame('pending', $this->db()->value('SELECT status FROM {bookings} WHERE id = ?', [$request]));
    }
}
