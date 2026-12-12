<?php

// Instant indexing (Core\IndexNow): the receiver POST /indexnow (the tests set the database-only setting indexnow_test_url to this server).
// The log keeps what each request carried (host, key, keyLocation, urlList) and the User-Agent. The flag file "indexnow-status" (a status code)
// makes it answer with that code instead of 200, and "indexnow-retry-after" adds a Retry-After header to the answer.
if ($path !== '/indexnow' || $method !== 'POST') {
    return false;
}
$log('indexnow', ['body' => $json, 'agent' => $headers['user-agent'] ?? '', 'type' => $headers['content-type'] ?? '']);
$status = is_file($fakeFile('indexnow-status')) ? (int) file_get_contents($fakeFile('indexnow-status')) : 200;
if (is_file($fakeFile('indexnow-retry-after'))) {
    header('Retry-After: ' . trim((string) file_get_contents($fakeFile('indexnow-retry-after'))));
}

return $reply($status, $status < 300 ? [] : ['message' => 'refused <b>on purpose</b>']);
