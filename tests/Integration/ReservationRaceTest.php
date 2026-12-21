<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use Talea\Tests\Support\DatabaseTestCase;

/**
 * Two real processes, two real connections, both asking for the last seats of one slot at the same moment. The area lock must serialise
 * them: exactly one gets the seats, the other hears "full" (not an error) and the capacity is never exceeded. The worker pauses 0.4 s
 * between the capacity check and the write, so without the lock both would pass the check.
 */
final class ReservationRaceTest extends DatabaseTestCase
{
    private const int ROUNDS = 3;

    private int $areaId = 0;

    protected function tearDown(): void
    {
        if ($this->areaId > 0) {
            // the data of this test was committed: a rollback does not remove it
            $db = $this->db();
            if ($db->pdo()->inTransaction()) {
                $db->pdo()->rollBack();
            }
            $db->run('DELETE FROM {reservations} WHERE area_id = ?', [$this->areaId]);
            $db->run('DELETE FROM {reservation_areas} WHERE id = ?', [$this->areaId]);
            $this->areaId = 0;
        }
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function race(string $slot, int $party): array
    {
        $start = microtime(true) + 2.0;
        $procs = [];
        foreach (['a', 'b'] as $who) {
            $job = ['db' => $this->dbConfig(), 'start' => $start, 'hold_us' => 400_000, 'now' => '2030-01-01 10:00:00',
                'input' => ['area_id' => $this->areaId, 'slot' => $slot, 'party_size' => $party, 'name' => 'Guest ' . $who, 'email' => $who . '@example.com']];
            $p = proc_open([PHP_BINARY, dirname(__DIR__) . '/Support/reservation-race-worker.php', json_encode($job, JSON_THROW_ON_ERROR)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($p);
            $procs[$who] = [$p, $pipes];
        }
        $out = [];
        foreach ($procs as $who => [$p, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($p);
            $out[$who] = json_decode(trim((string) $stdout), true) ?? ['result' => 'crash', 'reason' => trim($stderr) . ' (exit ' . $code . ')'];
        }

        return $out;
    }

    public function testTwoProcessesCannotTakeTheLastSeats(): void
    {
        $this->areaId = $this->db()->insert('reservation_areas', ['name' => 'Race', 'capacity' => 4, 'duration_min' => 60, 'slot_step_min' => 30, 'min_party' => 1, 'max_party' => 8, 'lead_min' => 0, 'horizon_days' => 365]);
        for ($d = 1; $d <= 7; $d++) {
            $this->db()->insert('reservation_hours', ['area_id' => $this->areaId, 'weekday' => $d, 'time_from' => '17:00', 'time_to' => '23:00']);
        }
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $day = '2030-02-' . sprintf('%02d', 10 + $round);
            // two seats are taken already: the last two are asked for by both processes
            $this->db()->insert('reservations', ['area_id' => $this->areaId, 'starts_at' => $day . ' 19:00:00', 'ends_at' => $day . ' 20:00:00', 'party_size' => 2, 'status' => 'confirmed',
                'token_hash' => hash('sha256', 'seed' . $round), 'created_at' => '2030-01-01 10:00:00']);
        }
        $this->db()->pdo()->commit(); // the workers' connections must see the set-up
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $day = '2030-02-' . sprintf('%02d', 10 + $round);
            $answers = $this->race($day . ' 19:00', 2);
            $results = array_column($answers, 'result');
            sort($results);
            $this->assertSame(['full', 'ok'], $results, 'round ' . $round . ': ' . json_encode($answers));
            $this->assertSame(2, (int) $this->db()->value('SELECT COUNT(*) FROM {reservations} WHERE area_id = ? AND starts_at = ?', [$this->areaId, $day . ' 19:00:00']), 'the seed and one winner');
            $this->assertLessThanOrEqual(4, (int) $this->db()->value('SELECT SUM(party_size) FROM {reservations} WHERE area_id = ? AND starts_at = ?', [$this->areaId, $day . ' 19:00:00']));
        }
    }
}
