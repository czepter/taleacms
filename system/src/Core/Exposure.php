<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * The daily self-check that the web server does not hand out what must stay private: files in storage/ (backups, logs, the database
 * file of an SQLite site) and config.php. A web server that ignores .htaccess (nginx, a missing Caddy rule) serves them to anybody, so the
 * check asks the site's own address for a harmless probe file it has just put there, and for config.php, and shows the answer in System
 * status. A server that cannot reach its own address is reported as "not checked", never as safe. Runs from cron only (the job
 * `exposure`): a request to itself from a page request would wait for a worker that is busy asking.
 */
final class Exposure
{
    public const string SETTING = 'exposure_check';

    /** Folders that get a probe file; the answer for each must not be the file. */
    public const array FOLDERS = ['storage', 'storage/backups'];

    /** How a leaked config.php shows: the server did not run it, so its source is the answer. */
    private const string SOURCE_MARK = '<?php';

    /**
     * Probes the site's own address and stores the result in the setting `exposure_check`.
     *
     * @param \Closure|null $fetch fn(string $url): ?array{status: int, body: string} – null = no answer; a test passes its own
     * @return array{time: int, state: string, leaks: list<string>, error: string} state: ok | leak | unreachable
     */
    public static function run(App $app, ?\Closure $fetch = null): array
    {
        $settings = $app->settings();
        $base = rtrim($settings->get('site_url') ?: $app->request->origin(), '/') . $app->url('');
        $fetch ??= self::fetch(...);
        $token = bin2hex(random_bytes(16));
        $name = 'exposure-probe-' . bin2hex(random_bytes(4)) . '.txt';
        $paths = [];
        $written = [];
        foreach (self::FOLDERS as $folder) {
            $file = TALEA_ROOT . '/' . $folder . '/' . $name;
            if (is_dir(TALEA_ROOT . '/' . $folder) && @file_put_contents($file, $token) !== false) {
                $written[] = $file;
                $paths[$folder . '/' . $name] = 'probe';
            }
        }
        if (!Config::fromEnv() && is_file(TALEA_ROOT . '/config.php')) {
            $paths['config.php'] = 'config';
        }
        $leaks = [];
        $error = '';
        try {
            foreach ($paths as $path => $kind) {
                $answer = $fetch($base . '/' . $path);
                if ($answer === null) {
                    $error = t('the site did not answer at %s', $base . '/' . $path);
                    break; // the server cannot reach itself: nothing else would be answered either
                }
                if (self::leaks($kind, $answer, $token)) {
                    $leaks[] = $path;
                }
            }
        } finally {
            foreach ($written as $file) {
                @unlink($file);
            }
        }
        $result = ['time' => time(), 'state' => $leaks !== [] ? 'leak' : ($error !== '' ? 'unreachable' : 'ok'), 'leaks' => $leaks, 'error' => $error];
        $settings->set(self::SETTING, (string) json_encode($result));
        if ($leaks !== []) {
            Events::record($app->db(), 'security.exposed', 'error', t('The web server hands out private files: %s', implode(', ', $leaks)), ['paths' => $leaks]);
        }

        return $result;
    }

    /** Does this answer for a probe file ('probe') or for config.php ('config') show what it must not? @param array{status: int, body: string} $answer */
    public static function leaks(string $kind, array $answer, string $token): bool
    {
        if ($answer['status'] !== 200) {
            return false;
        }

        return $kind === 'probe' ? str_contains($answer['body'], $token) : str_contains($answer['body'], self::SOURCE_MARK);
    }

    /** @return array{time?: int, state?: string, leaks?: list<string>, error?: string} the last result, [] = never checked */
    public static function last(Settings $settings): array
    {
        $result = json_decode($settings->get(self::SETTING), true);

        return is_array($result) ? $result : [];
    }

    /** Formats a stored exposure error in the active language (also translates entries stored in English). */
    public static function errorText(string $error): string
    {
        if (str_starts_with($error, 'the site did not answer at ')) {
            return t('the site did not answer at %s', substr($error, strlen('the site did not answer at ')));
        }

        return $error !== '' ? t($error) : '';
    }

    /** One GET of the site's own address, without redirects; the first bytes are enough to recognise a probe or PHP source. @return array{status: int, body: string}|null */
    private static function fetch(string $url): ?array
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_RANGE => '0-4095', CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; Talea self-check)',
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return $status === 0 ? null : ['status' => $status === 206 ? 200 : $status, 'body' => is_string($body) ? $body : ''];
    }
}
