<?php

/*
 * The verification address of the fake CAPTCHA (TALEA_CAPTCHA_VERIFY points here, served by `php -S`): it answers like the providers'
 * siteverify. Accepted: the secret "test-secret" with a token of fake-widget.js – "tok-<ms>" once (a token is single use, as at the
 * providers), "short-<ms>-<lifetime ms>" once until its lifetime is over (plus a second). Every check is appended to verify.log in the folder it runs in.
 */

declare(strict_types=1);

$answer = (string) ($_POST['response'] ?? '');
$used = getcwd() . '/used.txt';
$seen = is_file($used) ? file($used, FILE_IGNORE_NEW_LINES) : [];
$fresh = !in_array($answer, $seen, true);
$ok = ($_POST['secret'] ?? '') === 'test-secret' && $fresh && (
    preg_match('/^tok-\d+$/', $answer) === 1
    || (preg_match('/^short-(\d+)-(\d+)$/', $answer, $m) === 1 && microtime(true) * 1000 - (float) $m[1] < (float) $m[2] + 1000)
);
if ($answer !== '') {
    file_put_contents($used, $answer . "\n", FILE_APPEND | LOCK_EX);
}
file_put_contents(getcwd() . '/verify.log', ($ok ? 'ok ' : 'refused ') . $answer . "\n", FILE_APPEND | LOCK_EX);
header('Content-Type: application/json');
echo json_encode($ok ? ['success' => true] : ['success' => false, 'error-codes' => [$fresh ? 'invalid-input-response' : 'timeout-or-duplicate']]);
