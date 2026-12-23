<?php

/** One run of the mail queue in a process of its own (MailQueueClaimTest): {"db": {...}} as the argument; prints "ready" before it starts. */

declare(strict_types=1);

use Talea\Core\App;
use Talea\Core\Mail;
use Talea\Core\Request;

require dirname(__DIR__) . '/bootstrap.php';

$job = json_decode((string) $argv[1], true, 16, JSON_THROW_ON_ERROR);
$app = new App(['db' => $job['db']], Request::fromGlobals());
$settings = $app->settings();
echo "ready\n";
Mail::processQueue($settings);
