<?php

declare(strict_types=1);

// One of the two parallel processes of tests/Integration/ReservationRaceTest.php: own PHP process, own database connection.
// argv[1] = JSON {db: connection config, input: Reservations::create() input, start: microtime to wait for, hold_us: pause inside the critical section}
// Prints the answer of create() as one JSON line.

use Talea\Core\App;
use Talea\Core\Request;
use Talea\Core\Reservations;

require dirname(__DIR__) . '/bootstrap.php';

$job = json_decode((string) ($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);
date_default_timezone_set('Europe/Berlin');
$app = new App(['db' => $job['db']], Request::fromGlobals());
$app->db()->value('SELECT 1'); // connect before the barrier
$app->settings()->get('site_name');
$holdUs = (int) $job['hold_us'];
Reservations::$probe = static function (string $stage) use ($holdUs): void {
    if ($stage === 'write') {
        usleep($holdUs); // both processes would now be inside the critical section if nothing serialised them
    }
};
while (microtime(true) < (float) $job['start']) {
    usleep(200);
}
$r = Reservations::create($app, $job['input'], new \DateTimeImmutable($job['now']));
echo json_encode(['result' => $r['result'], 'reason' => $r['reason'] ?? null, 'id' => $r['reservation']['id'] ?? null]), "\n";
