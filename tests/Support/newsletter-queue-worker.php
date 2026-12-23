<?php

/** One run of the queue of the mailing service in a process of its own (NewsletterQueueClaimTest): {"db": {...}} as the argument. */

declare(strict_types=1);

use Talea\Core\App;
use Talea\Core\Newsletter;
use Talea\Core\Request;

require dirname(__DIR__) . '/bootstrap.php';

$job = json_decode((string) $argv[1], true, 16, JSON_THROW_ON_ERROR);
Newsletter::processQueue(new App(['db' => $job['db']], Request::fromGlobals()));
