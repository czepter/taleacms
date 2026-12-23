<?php

declare(strict_types=1);

// One process of tests/Integration/BookingRaceTest.php: own PHP process, own database connection.
// argv[1] = JSON {db: connection config, booking: id}. Prints "ready", calls Booking::confirm() and prints its answer as one JSON line.

use Talea\Core\App;
use Talea\Core\Booking;
use Talea\Core\Request;

require dirname(__DIR__) . '/bootstrap.php';

$job = json_decode((string) ($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);
date_default_timezone_set('Europe/Berlin');
$app = new App(['db' => $job['db']], Request::fromGlobals());
$app->settings()->get('site_name');
$booking = Booking::find($app->db(), (int) $job['booking']);
echo "ready\n";
flush();
try {
    echo json_encode(['error' => Booking::confirm($app, (array) $booking, 'admin')]), "\n";
} catch (\Throwable $e) {
    echo json_encode(['error' => 'exception: ' . $e->getMessage()]), "\n";
}
