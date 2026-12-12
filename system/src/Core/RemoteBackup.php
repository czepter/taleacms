<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Copy of the database backup off the server: FTP/FTPS (another hosting, NAS) or S3-compatible storage
 * (Amazon S3, Backblaze B2, Wasabi, Cloudflare R2…). A backup on the same disk as the site does not protect against
 * losing the hosting. Since 1.8 the media go to the same place, incrementally (syncMedia). No libraries: FTPS and S3
 * through cURL (the FTPS certificate is verified; S3 requests carry an AWS Signature V4 signature).
 */
final class RemoteBackup
{
    /** Which media files are already copied (path => "size:mtime") and to which target. */
    public const string MEDIA_MANIFEST = Backup::FOLDER . '/media-copy.json';

    /**
     * The database backups this site uploaded to the target (name => time of the upload) and to which target. Only these names are ever
     * deleted from the target: a file that is there for any other reason (another site, the owner's own files) is never touched.
     */
    public const string COPIES_MANIFEST = Backup::FOLDER . '/offsite-copies.json';

    /** Off-site copies are deleted after this many days unless the setting `remote_backup_keep_days` says otherwise (0 = keep them all). */
    public const int KEEP_DAYS = 90;

    /** What a copy of this site is called (`Backup::write`): nothing else is deleted, and a name cannot carry a path or a command. */
    private const string COPY_NAME = '/^talea-[A-Za-z0-9._-]{1,120}\.sql(?:\.gz)?$/';

    /** The longest failure text kept in a status, an event or a message on screen. */
    public const int FAILURE_LENGTH = 200;

    /** Seconds between background runs of the media copy when nothing is waiting. */
    private const int MEDIA_INTERVAL = 3600;

    /** Seconds before the next background run after one that failed while files still wait. */
    private const int RETRY_INTERVAL = 300;

    /** After this many failures a media file is left out: tried once per GIVEN_UP_PAUSE, again when it changes or by “Create backup now”. */
    public const int COPY_TRIES = 3;

    /** Seconds between two tries of a file that was left out. */
    public const int GIVEN_UP_PAUSE = 86400;

    /** Files refused one after another that end a run. */
    private const int REFUSED_IN_ROW = 3;

    /** The code of an upload exception that may concern only the one file; any other error is the target's and ends the run. */
    public const int FILE_REFUSED = 1;

    /** The cURL errors of a transfer that broke after it had begun: partial file, time-out, empty answer, sending, receiving. */
    private const array BROKEN_TRANSFER = [18, 28, 52, 55, 56];

    /** The tiny file that shows whether a storage that refused a file takes files at all. */
    public const string CHECK_FILE = 'media/talea-check.tmp';

    /** The middle part of remote_media_status when everything but the left-out files is copied. */
    private const string SKIPPED_PATTERN = '/^ok, (\d+) file\(s\) could not be copied$/';

    /**
     * A failure of the off-site copy as one short line that is safe to show and to store: the passwords and the user name
     * of the target, credentials in an address, e-mail addresses and the install folder are gone. Pure and idempotent, so a
     * status saved earlier can be cleaned again when it is read.
     */
    public static function failureText(string $error, string ...$secrets): string
    {
        foreach ($secrets as $secret) {
            if (mb_strlen($secret) < 4) {
                continue;
            }
            foreach ([$secret, rawurlencode($secret), (string) preg_replace('/[\s|]+/u', ' ', $secret)] as $form) {
                $error = str_ireplace($form, '…', $error);
            }
        }
        $error = (string) preg_replace('#\b([a-z][a-z0-9+.-]*://)[^\s/@]+@#i', '$1', $error);
        $error = ErrorReport::scrub($error);
        $error = str_replace([TALEA_ROOT . '/', TALEA_ROOT], '', $error);
        $error = trim((string) preg_replace('/[\s|]+/u', ' ', $error));
        if (mb_strlen($error) > self::FAILURE_LENGTH) {
            $error = rtrim(mb_substr($error, 0, self::FAILURE_LENGTH - 1)) . '…';
        }

        return $error;
    }

    private static function clean(Settings $s, string $error): string
    {
        return self::failureText($error, $s->get('backup_password'), $s->get('backup_user'));
    }

    /**
     * A stored status with its failure text cleaned again: it may have been saved before the text was masked. The form is "date|ok or error"
     * (backups) or "date|ok or error|files waiting" (media); an old error text may itself hold "|", so everything after the date is the
     * text, except a trailing number written by Talea. Cleaning twice gives the same result.
     */
    public static function cleanStatus(Settings $s, string $status): string
    {
        if (!preg_match('/^([^|]*)\|(.*?)(\|\d+)?$/su', $status, $m) || in_array($m[2], ['', 'ok'], true) || preg_match(self::SKIPPED_PATTERN, $m[2]) === 1) {
            return $status;
        }

        return $m[1] . '|' . self::clean($s, $m[2]) . ($m[3] ?? '');
    }

    /** @return string|null error text, null = uploaded (or remote backup is turned off) */
    public static function upload(Settings $s, string $path): ?string
    {
        if (!self::isOn($s)) {
            return null;
        }
        $pruned = 0;
        try {
            [$put, $close, $delete] = self::open($s);
            try {
                $put(basename($path), $path);
                self::remember($s, basename($path));
                $pruned = self::prune($s, $delete, basename($path));
            } finally {
                $close();
            }
            $error = null;
        } catch (\Throwable $e) {
            $error = self::clean($s, $e->getMessage());
        }
        $s->set('remote_backup_status', date('Y-m-d H:i') . '|' . ($error ?? 'ok'));
        if ($pruned > 0) {
            Events::record($s->db(), 'backup.pruned', 'info', t('%d old off-site copies of the backup were deleted.', $pruned), ['offsite' => true, 'deleted' => $pruned]);
        }
        if ($error !== null) {
            // the automatic and the manual backup both end here: a failed copy is a failed backup (#336)
            Events::record($s->db(), 'backup.failed', 'error', t('The off-site copy of the backup failed: %s', $error), ['file' => basename($path), 'offsite' => true]);
        }

        return $error;
    }

    /** Which target the manifest of copies belongs to: a new target starts a new list, the old target's files are not this site's to delete there. */
    private static function target(Settings $s): string
    {
        return sha1($s->get('remote_backup') . '|' . $s->get('backup_host') . '|' . $s->get('backup_folder'));
    }

    /** @return array{target: string, files: array<string, int>} */
    private static function copies(Settings $s): array
    {
        $manifest = is_file(self::COPIES_MANIFEST) ? json_decode((string) file_get_contents(self::COPIES_MANIFEST), true) : null;
        if (!is_array($manifest) || ($manifest['target'] ?? '') !== self::target($s) || !is_array($manifest['files'] ?? null)) {
            return ['target' => self::target($s), 'files' => []];
        }

        return ['target' => $manifest['target'], 'files' => array_map('intval', $manifest['files'])];
    }

    /** @param array{target: string, files: array<string, int>} $manifest */
    private static function saveCopies(array $manifest): void
    {
        if (!is_dir(Backup::FOLDER)) {
            @mkdir(Backup::FOLDER, 0775, true);
        }
        file_put_contents(self::COPIES_MANIFEST, (string) json_encode($manifest, JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /** A file went to the target: from now on this site may delete it there (never before). */
    private static function remember(Settings $s, string $name): void
    {
        if (preg_match(self::COPY_NAME, $name) !== 1) {
            return;
        }
        $manifest = self::copies($s);
        $manifest['files'][$name] = time();
        self::saveCopies($manifest);
    }

    /**
     * The copies that are old enough to go: the names in `$files` (name => time of the upload) that are older than `$days`, oldest first.
     * The newest copy always stays, so a target that has stopped receiving backups is never emptied. Pure.
     *
     * @param array<string, int> $files
     * @return list<string>
     */
    public static function due(array $files, int $days, int $now): array
    {
        if ($days <= 0 || count($files) < 2) {
            return [];
        }
        asort($files);
        $newest = array_key_last($files);
        $due = [];
        foreach ($files as $name => $uploaded) {
            if ($name !== $newest && $uploaded < $now - $days * 86400 && preg_match(self::COPY_NAME, (string) $name) === 1) {
                $due[] = (string) $name;
            }
        }

        return $due;
    }

    /**
     * Deletes the copies this site uploaded that are older than the setting `remote_backup_keep_days` (0 = keep them all) after an upload.
     * A copy leaves the list only when the target confirms the delete; a refusal or a lost connection keeps it and it is tried again at the
     * next backup. The file just uploaded is never touched.
     *
     * @param callable(string): void $delete throws unless the target confirmed
     * @return int copies the target confirmed deleted
     */
    private static function prune(Settings $s, callable $delete, string $except): int
    {
        $days = $s->int('remote_backup_keep_days');
        $manifest = self::copies($s);
        $deleted = 0;
        foreach (self::due($manifest['files'], $days, time()) as $name) {
            if ($name === $except) {
                continue;
            }
            try {
                $delete($name);
            } catch (\Throwable) {
                continue; // not confirmed: it stays on the list
            }
            unset($manifest['files'][$name]);
            $deleted++;
        }
        if ($deleted > 0) {
            self::saveCopies($manifest);
        }

        return $deleted;
    }

    public static function isOn(Settings $s): bool
    {
        if (Demo::active()) {
            return false;
        }
        return in_array($s->get('remote_backup'), ['ftp', 's3'], true) && $s->get('backup_host') !== '';
    }

    /**
     * Incremental copy of media/ to the same target as the database backups (1.8), into its folder media/. Only new and
     * changed files go (a manifest remembers what is there); a file deleted on the site stays in the copy. It runs for
     * at most $seconds and continues next time. Status: remote_media_status = "Y-m-d H:i|ok, "ok, N file(s) could not be
     * copied" or error|files waiting" (copyState).
     *
     * A file that cannot be uploaded does not stop the others: it goes to the end of the queue and after COPY_TRIES failures it
     * is left out, then tried once a day, when it changes, or with $again (“Create backup now”). A target that takes nothing
     * must not use up the tries of every file, so an error of the connection or of the whole target (an exception without the
     * code FILE_REFUSED) ends the run and counts for no file, REFUSED_IN_ROW refusals in a row end the run, and refusals count
     * only when the target then takes a tiny test file.
     *
     * @return string|null error text, null = done or nothing to do
     */
    public static function syncMedia(Settings $s, int $seconds = 20, bool $again = false): ?string
    {
        if (!self::isOn($s) || !$s->bool('backup_media')) {
            return null;
        }
        $target = self::target($s);
        $stored = is_file(self::MEDIA_MANIFEST) ? json_decode((string) file_get_contents(self::MEDIA_MANIFEST), true) : null;
        $manifest = is_array($stored) && ($stored['target'] ?? '') === $target ? $stored : ['target' => $target, 'files' => []]; // a new target gets everything
        $pending = [];
        foreach (SiteExport::mediaFiles() as $path => $size) {
            $signature = $size . ':' . (int) @filemtime(TALEA_ROOT . '/' . $path);
            if (($manifest['files'][$path] ?? '') !== $signature) {
                $pending[$path] = $signature;
            }
        }
        $notes = self::failedNotes($manifest, $pending);
        // a file left out long ago does not hide a new failure
        $failedBefore = array_filter($notes, fn (array $note): bool => $note['tries'] < self::COPY_TRIES) !== [];
        if ($again) {
            $notes = array_map(fn (array $note): array => ['tries' => 0] + $note, $notes);
        }
        $waiting = self::copyOrder($pending, $notes, time());
        $failed = []; // path => error, in this run
        $counted = []; // path => true: the failure is the file's, not the target's
        $error = null;
        if ($waiting !== []) {
            $start = microtime(true);
            $path = '';
            try {
                [$put, $close, $delete] = self::open($s);
                try {
                    $refused = [];
                    $inRow = 0;
                    foreach ($waiting as $path => $signature) {
                        if (microtime(true) - $start > $seconds) {
                            break;
                        }
                        $local = TALEA_ROOT . '/' . $path;
                        clearstatcache(true, $local);
                        if (!is_file($local)) {
                            unset($waiting[$path]); // deleted since the list was made
                            continue;
                        }
                        if (!is_readable($local)) {
                            $failed[$path] = t('A file of the site cannot be read – check its permissions.');
                            $counted[$path] = true;
                            continue;
                        }
                        try {
                            $put($path, $local);
                        } catch (\RuntimeException $e) {
                            if ($e->getCode() !== self::FILE_REFUSED) {
                                throw $e;
                            }
                            $failed[$path] = $e->getMessage();
                            $refused[$path] = true;
                            if (++$inRow >= self::REFUSED_IN_ROW) {
                                break;
                            }
                            continue;
                        }
                        $inRow = 0;
                        $manifest['files'][$path] = $signature;
                        unset($waiting[$path], $notes[$path]);
                    }
                    if ($refused !== [] && self::takesFiles($put, $delete)) {
                        $counted += $refused;
                    }
                } finally {
                    $close();
                }
            } catch (\Throwable $e) {
                $error = $e->getMessage();
                if ($path !== '' && isset($waiting[$path])) {
                    $failed[$path] = $error; // not counted, but another file is first next time
                }
            }
        }
        foreach ($failed as $path => $message) {
            $isCounted = isset($counted[$path]);
            $tries = min(self::COPY_TRIES, ($notes[$path]['tries'] ?? 0) + ($isCounted ? 1 : 0));
            $last = $isCounted ? time() : ($notes[$path]['last'] ?? 0);
            unset($notes[$path]);
            $notes[$path] = ['signature' => $pending[$path], 'tries' => $tries, 'last' => $last]; // to the end of the queue
            if ($isCounted && $tries >= self::COPY_TRIES) {
                unset($waiting[$path]); // left out
            } else {
                $error ??= $message;
            }
        }
        $manifest['failed'] = $notes;
        if ($notes === []) {
            unset($manifest['failed']);
        }
        if ($manifest !== $stored) {
            if (!is_dir(Backup::FOLDER)) {
                @mkdir(Backup::FOLDER, 0775, true);
            }
            file_put_contents(self::MEDIA_MANIFEST, (string) json_encode($manifest, JSON_UNESCAPED_SLASHES), LOCK_EX);
        }
        $failing = $failedBefore || self::copyState($s->get('remote_media_status'))['result'] === 'failed';
        $skipped = count(array_filter($notes, fn (array $note): bool => $note['tries'] >= self::COPY_TRIES));
        $error = $error === null ? null : self::clean($s, $error);
        $text = $error ?? ($skipped === 0 ? 'ok' : 'ok, ' . $skipped . ' file(s) could not be copied');
        $s->set('remote_media_status', date('Y-m-d H:i') . '|' . $text . '|' . count($waiting));
        if ($error !== null && !$failing) {
            // once when the copy starts failing, not on every retry
            Events::record($s->db(), 'backup.failed', 'error', t('The off-site copy of the media failed: %s', $error), ['offsite' => true, 'media' => true]);
        }

        return $error;
    }

    /**
     * The failed files of the manifest that are still the same file – one that changed, was copied or is gone from the site
     * starts again with no failures. Pure.
     *
     * @param array<string, mixed> $manifest
     * @param array<string, string> $pending path => signature
     * @return array<string, array{signature: string, tries: int, last: int}>
     */
    public static function failedNotes(array $manifest, array $pending): array
    {
        $notes = [];
        foreach ((array) ($manifest['failed'] ?? []) as $path => $note) {
            if (is_array($note) && isset($pending[$path]) && ($note['signature'] ?? '') === $pending[$path]) {
                $notes[$path] = ['signature' => $pending[$path], 'tries' => max(0, (int) ($note['tries'] ?? 0)), 'last' => (int) ($note['last'] ?? 0)];
            }
        }

        return $notes;
    }

    /**
     * The order of an upload: the files that have not failed, then the failed ones, the longest waiting first; a left-out one
     * only when GIVEN_UP_PAUSE passed since its last try. Pure.
     *
     * @param array<string, string> $pending path => signature
     * @param array<string, array{signature: string, tries: int, last: int}> $notes failedNotes()
     * @return array<string, string>
     */
    public static function copyOrder(array $pending, array $notes, int $now): array
    {
        $again = array_filter($notes, fn (array $note): bool => $note['tries'] < self::COPY_TRIES || $now - $note['last'] >= self::GIVEN_UP_PAUSE);

        return array_diff_key($pending, $notes) + array_map(fn (array $note): string => $note['signature'], $again);
    }

    /** Does the target take a tiny file? Deleted again; a target that refuses deletion keeps it and the next check overwrites it. */
    private static function takesFiles(callable $put, callable $delete): bool
    {
        $local = Backup::FOLDER . '/.upload-' . bin2hex(random_bytes(6)) . '.tmp';
        try {
            if ((!is_dir(Backup::FOLDER) && !@mkdir(Backup::FOLDER, 0775, true)) || @file_put_contents($local, "Talea checks that the storage takes files.\n") === false) {
                return false;
            }
            $put(self::CHECK_FILE, $local);
        } catch (\Throwable) {
            return false;
        } finally {
            @unlink($local);
        }
        try {
            $delete(self::CHECK_FILE);
        } catch (\Throwable) {
            // it stays there
        }

        return true;
    }

    /**
     * What remote_media_status says. result: '' (no copy yet) | ok | skipped (all but the left-out files) | failed. Pure.
     *
     * @return array{at: string, result: string, text: string, waiting: int, skipped: int}
     */
    public static function copyState(string $status): array
    {
        [$at, $text, $waiting] = explode('|', $status, 3) + [1 => '', 2 => '0'];
        $skipped = preg_match(self::SKIPPED_PATTERN, $text, $m) === 1 ? (int) $m[1] : 0;

        return ['at' => $at, 'result' => $skipped > 0 ? 'skipped' : ($text === '' || $text === 'ok' ? $text : 'failed'), 'text' => $text, 'waiting' => (int) $waiting, 'skipped' => $skipped];
    }

    /** The first left-out media file, '' = none. */
    public static function firstSkipped(): string
    {
        $manifest = is_file(self::MEDIA_MANIFEST) ? json_decode((string) file_get_contents(self::MEDIA_MANIFEST), true) : null;
        foreach ((array) ($manifest['failed'] ?? []) as $path => $note) {
            if (is_array($note) && (int) ($note['tries'] ?? 0) >= self::COPY_TRIES) {
                return (string) $path;
            }
        }

        return '';
    }

    /** What is wrong with the media copy, for System status; null = nothing. The file is named only where $details may be shown. */
    public static function mediaProblem(Settings $s, bool $details): ?string
    {
        if (!self::isOn($s) || !$s->bool('backup_media')) {
            return null;
        }
        $copy = self::copyState($s->get('remote_media_status'));

        return match (true) {
            $copy['result'] === 'skipped' && $details && ($first = self::firstSkipped()) !== '' => t('media: %d file(s) could not be copied, the first is %s', $copy['skipped'], $first),
            $copy['result'] === 'skipped' => t('media: %d file(s) could not be copied', $copy['skipped']),
            $copy['result'] === 'failed' => t('media: the last attempt %s failed', $copy['at']),
            default => null,
        };
    }

    /** From background tasks: at most once an hour, right away while files are still waiting, a few minutes after an error. */
    public static function syncMediaInBackground(Settings $s, int $seconds): void
    {
        if (!self::isOn($s) || !$s->bool('backup_media')) {
            return;
        }
        $copy = self::copyState($s->get('remote_media_status'));
        $pause = $copy['waiting'] === 0 ? self::MEDIA_INTERVAL : ($copy['result'] === 'failed' ? self::RETRY_INTERVAL : 0);
        if (time() - $s->int('media_sync_check') < $pause) {
            return;
        }
        $s->set('media_sync_check', (string) time());
        self::syncMedia($s, $seconds);
    }

    /**
     * A connection to the target: a function that uploads one file under a path relative to the backup folder, one that closes
     * the connection and one that deletes a file of the backup folder (it throws unless the target confirmed).
     *
     * @return array{0: callable(string, string): void, 1: callable(): void, 2: callable(string): void}
     */
    private static function open(Settings $s): array
    {
        return $s->get('remote_backup') === 'ftp' ? self::ftp($s) : self::s3($s);
    }

    /**
     * Explicit FTPS through cURL: unlike `ftp_ssl_connect()` (which accepts any certificate) cURL checks the server
     * certificate and its name, so a man in the middle cannot read the backup or the FTP password.
     *
     * @return array{0: callable(string, string): void, 1: callable(): void, 2: callable(string): void}
     */
    private static function ftp(Settings $s): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('The cURL extension is missing on the server.');
        }
        $host = $s->get('backup_host');
        if (!preg_match('/^[A-Za-z0-9.-]+$/', $host)) {
            throw new \RuntimeException('Enter the FTP server address without ftp:// and without a path.');
        }
        $folder = trim($s->get('backup_folder'), '/');
        $put = function (string $remote, string $local) use ($s, $host, $folder): void {
            $f = fopen($local, 'rb');
            $ch = curl_init(self::ftpUrl($host, $folder, $remote));
            curl_setopt_array($ch, self::ftpOptions($s->get('backup_user'), $s->get('backup_password'), $f, (int) filesize($local)));
            $ok = curl_exec($ch);
            $error = curl_error($ch);
            $refused = self::ftpsFileRefused(curl_errno($ch), (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME) > 0);
            fclose($f);
            if ($ok === false) {
                throw new \RuntimeException('The file could not be uploaded to the FTP server ' . $host . ($error !== '' ? ': ' . $error : '') . '.', $refused ? self::FILE_REFUSED : 0);
            }
        };

        $delete = function (string $name) use ($s, $host, $folder): void {
            $ch = curl_init(rtrim(self::ftpUrl($host, $folder, ''), '/') . '/');
            curl_setopt_array($ch, self::ftpDeleteOptions($s->get('backup_user'), $s->get('backup_password'), $folder, $name));
            $ok = curl_exec($ch); // cURL fails when the server answers the DELE with an error (550 …)
            $error = curl_error($ch);
            if ($ok === false) {
                throw new \RuntimeException('The FTP server did not confirm the delete' . ($error !== '' ? ': ' . $error : '') . '.');
            }
        };

        return [$put, fn () => null, $delete];
    }

    /**
     * cURL options of the delete of one copy over FTPS: the same TLS rules as the upload, the command `DELE folder/name` sent before anything
     * is listed. Only the name of a backup of this site is accepted, so a name can never bring a second command along.
     *
     * @return array<int, mixed>
     */
    public static function ftpDeleteOptions(string $user, string $password, string $folder, string $name): array
    {
        if ((preg_match(self::COPY_NAME, $name) !== 1 && $name !== self::CHECK_FILE) || preg_match('/[\x00-\x1f]/', $folder) === 1) {
            throw new \InvalidArgumentException('Only the backups of this site are deleted.');
        }
        $path = trim(trim($folder, '/') . '/' . $name, '/');

        return [
            CURLOPT_USERPWD => $user . ':' . $password,
            CURLOPT_USE_SSL => CURLUSESSL_ALL,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOBODY => true, CURLOPT_QUOTE => ['DELE ' . $path],
            CURLOPT_PROTOCOLS => CURLPROTO_FTP,
            CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 60,
            CURLOPT_RETURNTRANSFER => true,
        ];
    }

    /**
     * Can a failed FTPS upload be the fault of this one file – its name or folder refused (cURL 25 and 9), or the transfer broken
     * after it had begun? A failed connection, sign-in or certificate, a closing server (421) and a full disk or quota (452, 552)
     * concern every file. Pure.
     */
    public static function ftpsFileRefused(int $errno, int $reply, bool $sending): bool
    {
        return !in_array($reply, [421, 452, 552], true) && (in_array($errno, [9, 25], true) || ($sending && in_array($errno, self::BROKEN_TRANSFER, true)));
    }

    /**
     * The same for S3: the storage refused the request (4xx, 500), or the transfer broke after it had begun. A failed connection,
     * a redirect, "slow down" (429), an overloaded storage (502–504) and a full one (a quota) concern every file. Whether a refusal
     * was about the file (a 403 may be either) is found out by takesFiles(). Pure.
     */
    public static function s3FileRefused(int $status, string $errorCode, int $errno, bool $sending): bool
    {
        return $status >= 400 ? $status <= 500 && $status !== 429 && stripos($errorCode, 'quota') === false
            : $status < 200 && $sending && in_array($errno, self::BROKEN_TRANSFER, true);
    }

    public static function ftpUrl(string $host, string $folder, string $remote): string
    {
        $path = implode('/', array_map(rawurlencode(...), array_filter(explode('/', trim($folder . '/' . $remote, '/')), fn (string $p): bool => $p !== '')));

        return 'ftp://' . $host . '/' . $path;
    }

    /**
     * cURL options of one FTPS upload: TLS is required (never plain FTP) and the certificate and host name are verified.
     *
     * @param resource $file
     * @return array<int, mixed>
     */
    public static function ftpOptions(string $user, string $password, $file, int $size): array
    {
        return [
            CURLOPT_USERPWD => $user . ':' . $password,
            CURLOPT_USE_SSL => CURLUSESSL_ALL,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR,
            CURLOPT_UPLOAD => true, CURLOPT_INFILE => $file, CURLOPT_INFILESIZE => $size,
            CURLOPT_PROTOCOLS => CURLPROTO_FTP,
            CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 300,
            CURLOPT_RETURNTRANSFER => true,
        ];
    }

    /** @return array{0: callable(string, string): void, 1: callable(): void, 2: callable(string): void} */
    private static function s3(Settings $s): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('The cURL extension is missing on the server.');
        }
        $host = preg_replace('#^https?://|/.*$#', '', $s->get('backup_host')) ?? '';
        $bucket = trim($s->get('backup_folder'), '/');
        if ($bucket === '' || !preg_match('/^[a-z0-9.-]+$/i', $host)) {
            throw new \RuntimeException('Enter the storage address (e.g. s3.eu-central-1.amazonaws.com) and the bucket name.');
        }
        // tests: the storage can be a local fake server (only through the database, it is not in the admin)
        $base = 'https://' . $host;
        $test = $s->get('backup_test_url');
        if ($test !== '' && preg_match('#^http://(127\.0\.0\.1:\d+)$#', $test, $m)) {
            [$base, $host] = [$test, $m[1]];
        }
        $put = function (string $remote, string $local) use ($s, $host, $bucket, $base): void {
            $uri = '/' . implode('/', array_map(rawurlencode(...), explode('/', $bucket . '/' . $remote)));
            $headers = self::signS3('PUT', $host, $uri, (string) hash_file('sha256', $local), $s->get('backup_region') ?: 'us-east-1', $s->get('backup_user'), $s->get('backup_password'), time());
            $f = fopen($local, 'rb');
            $ch = curl_init($base . $uri);
            curl_setopt_array($ch, [
                CURLOPT_PUT => true, CURLOPT_INFILE => $f, CURLOPT_INFILESIZE => filesize($local), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 300,
                CURLOPT_PROTOCOLS => str_starts_with($base, 'https://') ? CURLPROTO_HTTPS : CURLPROTO_HTTP,
                CURLOPT_HTTPHEADER => array_map(fn (string $k, string $v): string => $k . ': ' . $v, array_keys($headers), $headers),
            ]);
            $response = (string) curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            fclose($f);
            if ($code < 200 || $code >= 300) {
                $refused = self::s3FileRefused($code, preg_match('#<Code>([^<]+)</Code>#', $response, $c) === 1 ? $c[1] : '', curl_errno($ch), curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME) > 0);
                throw new \RuntimeException('The storage rejected the upload (code ' . $code . ')' . (preg_match('#<Message>([^<]+)#', $response, $m) ? ': ' . $m[1] : ($code === 0 ? ': could not connect' : '')) . '.', $refused ? self::FILE_REFUSED : 0);
            }
        };

        $delete = function (string $name) use ($s, $host, $bucket, $base): void {
            if (preg_match(self::COPY_NAME, $name) !== 1 && $name !== self::CHECK_FILE) {
                throw new \InvalidArgumentException('Only the backups of this site are deleted.');
            }
            $uri = '/' . implode('/', array_map(rawurlencode(...), explode('/', $bucket . '/' . $name)));
            $headers = self::signS3('DELETE', $host, $uri, hash('sha256', ''), $s->get('backup_region') ?: 'us-east-1', $s->get('backup_user'), $s->get('backup_password'), time());
            $ch = curl_init($base . $uri);
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
                CURLOPT_PROTOCOLS => str_starts_with($base, 'https://') ? CURLPROTO_HTTPS : CURLPROTO_HTTP,
                CURLOPT_HTTPHEADER => array_map(fn (string $k, string $v): string => $k . ': ' . $v, array_keys($headers), $headers),
            ]);
            curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($code !== 204 && $code !== 200) { // only what the storage confirms counts as deleted
                throw new \RuntimeException('The storage did not confirm the delete (code ' . $code . ').');
            }
        };

        return [$put, fn () => null, $delete];
    }

    /**
     * Request headers signed with AWS Signature Version 4 (service s3).
     *
     * @return array<string, string>
     */
    public static function signS3(string $method, string $host, string $uri, string $bodyHash, string $region, string $key, string $secret, int $time): array
    {
        $date = gmdate('Ymd\THis\Z', $time);
        $day = substr($date, 0, 8);
        $headers = ['host' => $host, 'x-amz-content-sha256' => $bodyHash, 'x-amz-date' => $date];
        $signedHeaders = implode(';', array_keys($headers));
        $canonical = $method . "\n" . $uri . "\n\n" . implode('', array_map(fn (string $k, string $v): string => $k . ':' . $v . "\n", array_keys($headers), $headers)) . "\n" . $signedHeaders . "\n" . $bodyHash;
        $scope = $day . '/' . $region . '/s3/aws4_request';
        $stringToSign = "AWS4-HMAC-SHA256\n" . $date . "\n" . $scope . "\n" . hash('sha256', $canonical);
        $k = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', 's3', hash_hmac('sha256', $region, hash_hmac('sha256', $day, 'AWS4' . $secret, true), true), true), true);

        return [
            'Host' => $host, 'x-amz-content-sha256' => $bodyHash, 'x-amz-date' => $date,
            'Authorization' => 'AWS4-HMAC-SHA256 Credential=' . $key . '/' . $scope . ', SignedHeaders=' . $signedHeaders . ', Signature=' . hash_hmac('sha256', $stringToSign, $k),
        ];
    }
}
