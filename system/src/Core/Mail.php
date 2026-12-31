<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Sending e-mails: either with the server's mail() function or through the site's own SMTP server ("Settings → Mail",
 * Settings → Mail).
 *
 * SMTP is more reliable - messages go out from a verified mailbox (SPF, DKIM) and do not end up in spam. The client is
 * deliberately small and has no libraries: STARTTLS or SSL, AUTH LOGIN/PLAIN login, one connection is reused while
 * processing the mail queue.
 */
final class Mail
{
    /** Text of the last error (for the test e-mail and System status). */
    public static string $error = '';

    /**
     * The SMTP server refused the message, the sender or every recipient for good (a 5xx reply after MAIL FROM, e.g. a spam filter's
     * "550 5.7.1"): another attempt would get the same answer, so it is not retried.
     */
    public static bool $refused = false;

    /**
     * The SMTP server refused one recipient because the mailbox does not exist (a 5.1.x reply or a 550-style "no such user" to RCPT TO): a hard
     * bounce. Only this says anything about the address – a refused message, a closed relay or a server that answers 5xx to everyone does not
     * (Core\Mailing writes the address to the suppression list only when the server accepted other mail meanwhile).
     */
    public static bool $bounced = false;

    /**
     * The last message went out, but not to everyone: "refused addresses – the server's reply" of the recipients refused for good ('' = all
     * accepted). It goes to the mail log (error) and never into an event.
     */
    public static string $partial = '';

    /**
     * SMTP servers ("host:port") that kept this request waiting for nothing – no connection, no greeting, no reply within the time limit – with what
     * went wrong. Another message in the same request is only queued instead of waiting the whole limit again; the next request or cron run asks
     * again. Dropped by forgetSilence() when a request or a cron run starts (App::boot), so a process that serves several requests never carries it
     * over, and keyed by server, so another site's mail server is not affected.
     *
     * @var array<string, string>
     */
    private static array $silent = [];

    /** The last attempt ended in a timeout (it waited the whole limit), not in an answer: only that makes a server "silent". */
    private static bool $timedOut = false;

    /** Seconds to wait for the SMTP server to accept the connection, and for each of its replies (tests shorten them). */
    public static float $connectTimeout = 10.0;
    public static float $readTimeout = 15.0;

    /** The code of the last SMTP reply (0 = none yet). */
    private static int $code = 0;

    /** The text of the last SMTP reply. */
    private static string $reply = '';

    /** @var resource|null open SMTP connection */
    private static $connection = null;

    /** Identity of the SMTP endpoint/credentials currently held in self::$connection, so another site never reuses it. */
    private static string $connectionKey = '';

    /** How long until a failed send is retried (minutes); after the last attempt the message stays in the queue as failed. */
    private const array RETRY_DELAYS = [5, 30, 120, 720];

    /** The 'error' of a queued message that was taken back because something newer overtook it (withdraw()): in the log, but no failure. */
    public const string WITHDRAWN = 'not-sent:withdrawn';

    /** The 'error' of a queued message whose time had passed when the mail server came back: in the log, but no failure. */
    public const string EXPIRED = 'not-sent:expired';

    /**
     * Strict allowlist for a single email address without trimming:
     * local-part (letters, digits, . _ + ' -) @ domain labels (letters incl. umlauts, digits, inner hyphens) with at least one dot.
     */
    public const string EMAIL_PATTERN = "/\\A[\\p{L}0-9_+'-]+(?:\\.[\\p{L}0-9_+'-]+)*@(?:[\\p{L}0-9](?:[\\p{L}0-9-]*[\\p{L}0-9])?\\.)+[\\p{L}0-9](?:[\\p{L}0-9-]*[\\p{L}0-9])?\\z/u";

    /** Validates a single email address against the strict allowlist without trimming whitespace or newlines. */
    public static function isValidAddress(string $email): bool
    {
        return $email !== '' && preg_match(self::EMAIL_PATTERN, $email) === 1;
    }

    /**
     * Validates a single email address against the strict allowlist (without trimming) and percent-encodes
     * local-part and domain for use in a RFC 6068 mailto: URI. Returns '' when the address is invalid.
     */
    public static function mailtoAddress(string $email): string
    {
        if (!self::isValidAddress($email)) {
            return '';
        }
        $at = strpos($email, '@');
        if ($at === false) {
            return '';
        }

        return rawurlencode(substr($email, 0, $at)) . '@' . rawurlencode(substr($email, $at + 1));
    }

    /** Whether an address is one business fact and nothing else ({{fact.company_email}}): Facts::fill() puts the value in and checks it then. */
    public static function isFactAddress(string $address): bool
    {
        return preg_match('/\\A\\{\\{\\s*fact\\.[a-z][a-z0-9_]{1,39}\\s*\\}\\}\\z/', $address) === 1;
    }

    /** The address part of a mailto: URI that is still being put together: a lone fact as written, anything else as mailtoAddress() gives it. */
    public static function mailtoTarget(string $address): string
    {
        return self::isFactAddress($address) ? $address : self::mailtoAddress($address);
    }

    /** Whether a value uses the mailto: scheme as browsers parse it (ignoring embedded ASCII whitespace and control characters). */
    public static function isMailtoScheme(string $value): bool
    {
        return stripos((string) preg_replace('/[\x00-\x20]+/', '', $value), 'mailto:') === 0;
    }

    /**
     * Resolves and validates a mailto: URI template using strict address validation and RFC 6068 encoding.
     * Query parameters are only preserved when present in $template itself, never injected from substituted address values.
     *
     * @param callable(string): string $fillAddress
     * @param callable(string): string $fillQuery
     */
    public static function fillMailtoUri(string $template, callable $fillAddress, callable $fillQuery): string
    {
        if (stripos($template, 'mailto:') === 0) {
            $qPos = strpos($template, '?');
            $address = $fillAddress($qPos === false ? substr($template, 7) : substr($template, 7, $qPos - 7));
            $encoded = self::mailtoTarget($address);
            if ($encoded === '') {
                return '';
            }
            if ($qPos === false) {
                return 'mailto:' . $encoded;
            }
            $query = $fillQuery(substr($template, $qPos + 1));

            return $query === '' ? 'mailto:' . $encoded : 'mailto:' . $encoded . '?' . $query;
        }
        $filled = $fillAddress($template);
        $encoded = stripos($filled, 'mailto:') === 0 ? self::mailtoTarget(substr($filled, 7)) : '';

        return $encoded === '' ? '' : 'mailto:' . $encoded;
    }

    /**
     * Sends the message right away. When that fails (SMTP outage), it stores it in the queue and retries later - so
     * a registration confirmation or a new password is not lost. Every message has a log entry ("Settings → Mail").
     *
     * @param string $recipient one address, or several separated by commas (they all see each other in To)
     * @param array<string, string> $headers extra headers (e.g. List-Unsubscribe); 'Bcc' = hidden recipients separated by commas,
     *        they get the message without anyone seeing them (the header never goes out with it)
     * @param bool $queueOnFailure false = a one-off message that is not retried on error (test e-mail)
     * @param array{ref?: string, expires?: int, late?: array{from: int, subject: string, text: string}} $queue what holds while the message waits
     *        (kept in the JSON of tl_mail.body): 'ref' = what it is about, for withdraw(); 'expires' = the moment (Unix time) from which it is no longer
     *        sent; 'late' = the subject and text that replace it once 'from' has passed
     */
    public static function send(Settings $siteSettings, string $recipient, string $subject, string $text, string $html = '', array $headers = [], bool $queueOnFailure = true, array $queue = []): bool
    {
        if ($html === '' && Language::isRtl(Language::code())) {
            $html = self::rightToLeft($text, Language::code()); // a plain message in Arabic reads from the right in every mail client
            if (isset($queue['late'])) {
                $queue['late']['html'] = self::rightToLeft($queue['late']['text'], Language::code());
            }
        }
        if (isset($queue['late']) && time() > $queue['late']['from']) {
            [$subject, $text, $html] = [$queue['late']['subject'], $queue['late']['text'], $queue['late']['html'] ?? ''];
            unset($queue['late']);
        }
        // the server kept this request waiting already: the message is only queued, the background jobs try it later
        $parked = $queueOnFailure ? self::silence($siteSettings) : null;
        if ($parked !== null) {
            [$ok, self::$error, self::$partial, self::$refused, self::$bounced] = [false, $parked, '', false, false];
        } else {
            $ok = self::deliver($siteSettings, $recipient, $subject, $text, $html, $headers);
        }
        $error = self::$error;
        $partial = self::$partial;
        $refused = self::$refused && $queueOnFailure; // a refused test e-mail is answered on the spot, not in the problem log
        $queueOnFailure = $queueOnFailure && !self::$refused;
        try {
            $id = $siteSettings->db()->insert('mail', [
                'recipient' => mb_substr($recipient, 0, 190), 'subject' => mb_substr($subject, 0, 255), 'created_at' => date('Y-m-d H:i:s'), 'attempts' => $parked === null ? 1 : 0,
                'sent_at' => $ok ? date('Y-m-d H:i:s') : null, 'error' => $parked !== null ? '' : mb_substr($ok ? $partial : $error, 0, 255), // a message that was not tried has no error yet
                'body' => $ok || !$queueOnFailure ? null : json_encode(['to' => $recipient, 'text' => $text, 'html' => $html, 'headers' => $headers] + $queue, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'next_attempt_at' => $ok || !$queueOnFailure ? null : date('Y-m-d H:i:s', time() + self::RETRY_DELAYS[0] * 60),
            ]);
            if ($refused) {
                // refused for good: reported now, as the last failed attempt of a queued message is
                Events::record($siteSettings->db(), 'mail.failed', 'error', mb_substr(t('E-mail “%s” could not be sent: %s', $subject, $error), 0, 255), ['mail' => $id]);
            }
            if ($partial !== '' && $queueOnFailure) {
                self::recordPartial($siteSettings->db(), $subject, $id);
            }
            if (random_int(1, 50) === 1) {
                $siteSettings->db()->run('DELETE FROM {mail} WHERE created_at < NOW() - INTERVAL 30 DAY');
            }
        } catch (\Throwable $e) {
            // the mail log must not break sending (e.g. before the migration runs, the table does not exist yet)
            ErrorReport::capture($e, 'warning', ['tags' => ['mail' => 'log']]);
        }
        self::$error = $error;

        return $ok;
    }

    /**
     * The HTML part of a plain message in a right-to-left language: the same text with dir="rtl", the lines kept and the
     * addresses as links. Mail clients guess the direction of plain text line by line - a line that starts with a Latin name
     * or a number would otherwise turn to the left.
     */
    public static function rightToLeft(string $text, string $language): string
    {
        $body = preg_replace_callback('~https?://(?:(?!&quot;|&#039;)[^\s<>"])+~', fn (array $m): string => '<a href="' . $m[0] . '" dir="ltr">' . $m[0] . '</a>', e($text)) ?? e($text);

        return '<!DOCTYPE html><html lang="' . e($language) . '" dir="rtl"><head><meta charset="utf-8"></head>'
            . '<body><div dir="rtl" style="font:15px/1.6 Tahoma, Arial, sans-serif; text-align: right; white-space: pre-wrap;">' . $body . '</div></body></html>';
    }

    /** @var list<int> the messages later() queued in this request (mail_id): afterResponse() sends these and no others */
    private static array $pending = [];

    /**
     * Puts the message into the queue (tl_mail) and sends it right after the response (afterResponse in admin.php; the
     * background jobs retry it like any queued message). The answer to the request then takes as long whether a message
     * was sent or not – the password reset does not reveal by its timing which accounts exist (3.3.3, N59).
     */
    public static function later(Settings $siteSettings, string $recipient, string $subject, string $text): void
    {
        try {
            self::$pending[] = $siteSettings->db()->insert('mail', [
                'recipient' => mb_substr($recipient, 0, 190), 'subject' => mb_substr($subject, 0, 255), 'created_at' => date('Y-m-d H:i:s'), 'attempts' => 0,
                'sent_at' => null, 'error' => '', 'next_attempt_at' => date('Y-m-d H:i:s'),
                'body' => json_encode(['to' => $recipient, 'text' => $text, 'html' => '', 'headers' => []], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            ]);
        } catch (\Throwable $e) {
            ErrorReport::capture($e, 'warning', ['tags' => ['mail' => 'queue']]);
            self::send($siteSettings, $recipient, $subject, $text); // without the queue table (before a migration) right away
        }
    }

    /**
     * Takes back the waiting messages about something ('ref' of send()): they are not sent any more and stay in the log as withdrawn. The reference
     * is compared with the key of the decoded JSON, so nothing a customer typed into a name or a note can pass for one. Returns how many.
     */
    public static function withdraw(Db $db, string ...$refs): int
    {
        $count = 0;
        foreach ($refs as $ref) {
            foreach ($db->all('SELECT mail_id, body FROM {mail} WHERE sent_at IS NULL AND body LIKE ?', ['%"ref":"' . $ref . '"%']) as $row) {
                if ((json_decode((string) $row['body'], true)['ref'] ?? null) === $ref) {
                    $count += self::drop($db, (int) $row['mail_id'], self::WITHDRAWN);
                }
            }
        }

        return $count;
    }

    /** A waiting message leaves the queue without being sent: no attempt, no failure, the text is not kept. Returns 1, or 0 when it is gone already. */
    private static function drop(Db $db, int $id, string $why): int
    {
        return $db->run('UPDATE {mail} SET body = NULL, next_attempt_at = NULL, error = ? WHERE mail_id = ? AND sent_at IS NULL AND body IS NOT NULL', [$why, $id])->rowCount();
    }

    /** A new request or cron run starts (App::boot): no server is silent yet. */
    public static function forgetSilence(): void
    {
        self::$silent = [];
    }

    /** What the SMTP server of these settings did when it kept this request waiting in vain; null = no news, or the way out is not SMTP. */
    private static function silence(Settings $siteSettings): ?string
    {
        return self::$silent === [] ? null : (self::$silent[self::server($siteSettings)] ?? null);
    }

    /** The attempt that just failed ended in a timeout (a method, so that the analysis does not take the reset at its start for the state now). */
    private static function waitedInVain(): bool
    {
        return self::$timedOut;
    }

    /** "host:port" of the site's SMTP server; '' when it sends with the server's mail() function. */
    private static function server(Settings $siteSettings): string
    {
        return $siteSettings->get('mail_mode') === 'smtp' && $siteSettings->get('smtp_host') !== '' ? strtolower($siteSettings->get('smtp_host')) . ':' . self::port($siteSettings) : '';
    }

    private static function port(Settings $siteSettings): int
    {
        return $siteSettings->int('smtp_port') ?: ($siteSettings->get('smtp_encryption') === 'ssl' ? 465 : 587);
    }

    /**
     * After the page was sent (index.php, admin.php): delivers what later() queued in this request, however many older messages wait – a sign-in link
     * must not come after a backlog. Those stay with the background jobs (cron, or a visit once a minute), and so does what fails here.
     */
    public static function afterResponse(App $app): void
    {
        $own = self::$pending;
        if ($own === []) {
            return;
        }
        self::$pending = [];
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        ignore_user_abort(true);
        try {
            self::processQueue($app->settings(), count($own), $own);
        } catch (\Throwable $e) {
            ErrorReport::capture($e, 'warning', ['tags' => ['mail' => 'after-response']]); // the background jobs try again
        }
    }

    /**
     * Messages since $since that did not leave: given up after the last attempt or refused for good (each records the event mail.failed; a
     * failed test e-mail, answered on the spot, records none). How many, and what the mail server last answered ('' when the log no longer has it).
     *
     * @return array{count: int, error: string}
     */
    public static function failedSince(Db $db, string $since): array
    {
        $count = (int) $db->value("SELECT COUNT(*) FROM {events} WHERE type = 'mail.failed' AND created_at > ?", [$since]);
        $data = $count > 0 ? json_decode((string) $db->value("SELECT data FROM {events} WHERE type = 'mail.failed' AND created_at > ? ORDER BY id DESC LIMIT 1", [$since]), true) : null;

        return ['count' => $count, 'error' => is_array($data) && isset($data['mail']) ? (string) $db->value('SELECT error FROM {mail} WHERE mail_id = ?', [(int) $data['mail']]) : ''];
    }

    /**
     * Messages that failed at least twice and still wait for another try (a failed attempt is counted when the next one starts, so one that is
     * being tried right now may show a little early). One failed attempt can be a hiccup – the warning waits for the second –, but a server
     * that stays away for hours is reported long before the queue gives up (RETRY_DELAYS). How many, and what the mail server answered last.
     *
     * @return array{count: int, error: string}
     */
    public static function waiting(Db $db): array
    {
        $where = "sent_at IS NULL AND body IS NOT NULL AND attempts >= 2 AND error <> ''";
        $count = (int) $db->value('SELECT COUNT(*) FROM {mail} WHERE ' . $where);

        return ['count' => $count, 'error' => $count > 0 ? (string) $db->value('SELECT error FROM {mail} WHERE ' . $where . ' ORDER BY mail_id DESC LIMIT 1') : ''];
    }

    /** Messages since $since that reached only some of their recipients (the event mail.recipient_refused, one per message). */
    public static function partialSince(Db $db, string $since): int
    {
        return (int) $db->value("SELECT COUNT(*) FROM {events} WHERE type = 'mail.recipient_refused' AND created_at > ?", [$since]);
    }

    /** The subject only: neither the address nor the server's reply, which often quotes it (Core\Events). */
    private static function recordPartial(Db $db, string $subject, int $id): void
    {
        Events::record($db, 'mail.recipient_refused', 'warning', mb_substr(t('E-mail “%s” did not reach every recipient, see Settings → Mail', $subject), 0, 255), ['mail' => $id]);
    }

    /**
     * Another attempt at messages waiting in the queue, the oldest first; called from background tasks. Returns the number sent.
     *
     * @param list<int> $only just these messages (mail_id), when they are due; empty = whatever is due
     * @param int|null $now the moment that 'expires' and 'late' of send() are compared with (tests), null = now
     */
    public static function processQueue(Settings $siteSettings, int $maxCount = 10, array $only = [], ?int $now = null): int
    {
        if (self::silence($siteSettings) !== null) {
            return 0; // the server did not answer a moment ago in this request: nothing is claimed, no attempt is used up
        }
        $db = $siteSettings->db();
        $sent = 0;
        $own = $only === [] ? '' : ' AND mail_id IN (' . implode(',', array_map(intval(...), $only)) . ')';
        foreach ($db->all('SELECT * FROM {mail} WHERE sent_at IS NULL AND body IS NOT NULL AND next_attempt_at <= NOW()' . $own . ' ORDER BY mail_id LIMIT ' . max(1, $maxCount)) as $z) {
            if (self::silence($siteSettings) !== null) {
                break; // the attempt before waited for the server in vain: the rest keeps its attempts for the next run
            }
            $body = json_decode((string) $z['body'], true) ?: [];
            if (isset($body['expires']) && ($now ?? time()) >= (int) $body['expires']) {
                self::drop($db, (int) $z['mail_id'], self::EXPIRED);
                continue;
            }
            $attempt = (int) $z['attempts'] + 1;
            // claim the message first: a concurrent request (the background jobs, Mail::afterResponse) then does not send it a second time – the last
            // attempt has no next one, but stays claimed as long as a first one. One that was withdrawn since the list was read has no body any more
            if ($db->run('UPDATE {mail} SET attempts = ?, next_attempt_at = ? WHERE mail_id = ? AND attempts = ? AND sent_at IS NULL AND body IS NOT NULL',
                [$attempt, date('Y-m-d H:i:s', time() + (self::RETRY_DELAYS[$attempt - 1] ?? self::RETRY_DELAYS[0]) * 60), $z['mail_id'], $z['attempts']])->rowCount() === 0) {
                continue;
            }
            if (isset($body['late']) && ($now ?? time()) > (int) $body['late']['from']) {
                $body = $body['late'] + ['html' => ''] + $body;
                $z['subject'] = (string) $body['subject'];
            }
            // 'to' keeps a list longer than the log column; messages queued before it have only the column
            if (self::deliver($siteSettings, (string) ($body['to'] ?? $z['recipient']), $z['subject'], (string) ($body['text'] ?? ''), (string) ($body['html'] ?? ''), (array) ($body['headers'] ?? []))) {
                $db->update('mail', ['sent_at' => date('Y-m-d H:i:s'), 'body' => null, 'next_attempt_at' => null, 'error' => mb_substr(self::$partial, 0, 255)], ['mail_id' => $z['mail_id']]);
                if (self::$partial !== '') {
                    self::recordPartial($db, (string) $z['subject'], (int) $z['mail_id']);
                }
                $sent++;
            } elseif ($db->value('SELECT body FROM {mail} WHERE mail_id = ?', [$z['mail_id']]) !== null) { // null = withdrawn during the attempt: nothing failed
                $end = self::$refused || !isset(self::RETRY_DELAYS[$attempt - 1]);
                $db->update('mail', ['error' => mb_substr(self::$error, 0, 255)] + ($end ? ['body' => null, 'next_attempt_at' => null] : []), ['mail_id' => $z['mail_id']]);
                if ($end) {
                    // the subject and the error, not the recipient (2.8, Core\Events)
                    Events::record($db, 'mail.failed', 'error', mb_substr(t('E-mail “%s” could not be sent: %s', (string) ($z['subject'] ?? ''), self::$error), 0, 255), ['mail' => (int) $z['mail_id']]);
                    // a message is lost: the error tracking hears of it once per reason – never the recipient or the subject
                    ErrorReport::message('E-mail given up after ' . $attempt . ' attempts: ' . self::$error, 'warning',
                        ['tags' => ['mail_transport' => $siteSettings->get('mail_mode')], 'fingerprint' => ['mail-failed', ErrorReport::scrub(self::$error)]]);
                }
            }
        }

        return $sent;
    }

    /**
     * Sends one message right away, without the mail log and the retry queue – newsletters keep their own queue and
     * their recipients must not end up in the log (Core\Mailing).
     *
     * @param array<string, string> $headers
     */
    public static function deliverNow(Settings $siteSettings, string $recipient, string $subject, string $text, string $html, array $headers = []): bool
    {
        return self::deliver($siteSettings, $recipient, $subject, $text, $html, $headers);
    }

    /** @param array<string, string> $headers */
    private static function deliver(Settings $siteSettings, string $recipient, string $subject, string $text, string $html = '', array $headers = []): bool
    {
        self::$error = '';
        self::$refused = false;
        self::$bounced = false;
        self::$partial = '';
        self::$timedOut = false;
        if (Demo::active()) {
            self::$error = 'Sending e-mail is switched off in the public demo.';

            return false; // nobody uses the demo to send e-mail to strangers
        }
        $from = $siteSettings->get('mail_from') !== '' ? $siteSettings->get('mail_from') : $siteSettings->get('site_email');
        $to = self::addresses($recipient);
        $bcc = isset($headers['Bcc']) ? self::addresses($headers['Bcc']) : [];
        if ($from === '' || $to === [] || (isset($headers['Bcc']) && $bcc === [])) {
            self::$error = $from === '' ? 'The site e-mail (Settings → General) and the sender address are both empty.' : 'The recipient address is not valid.';

            return false;
        }
        // From-Name: the sender name of this message only (a form's thank-you e-mail); the address stays the site's, so it is not taken for spam
        $ownName = trim((string) preg_replace('/[\x00-\x1F\x7F"<>]+/u', ' ', (string) ($headers['From-Name'] ?? '')));
        unset($headers['Bcc'], $headers['From-Name']);
        $name = $ownName !== '' ? mb_substr($ownName, 0, 120) : ($siteSettings->get('mail_from_name') !== '' ? $siteSettings->get('mail_from_name') : $siteSettings->get('site_name'));
        $h = ['From' => self::mailbox($name, $from), 'MIME-Version' => '1.0'] + $headers;
        if ($siteSettings->get('mail_reply_to') !== '') {
            $h['Reply-To'] ??= self::mailbox($siteSettings->get('mail_reply_to_name'), $siteSettings->get('mail_reply_to')); // a form's own Reply-To (the visitor) wins
        }
        if ($html === '') {
            $h['Content-Type'] = 'text/plain; charset=utf-8';
            $h['Content-Transfer-Encoding'] = 'base64';
            $body = chunk_split(base64_encode($text));
        } else {
            $boundary = 'talea-' . bin2hex(random_bytes(8));
            $h['Content-Type'] = 'multipart/alternative; boundary="' . $boundary . '"';
            $body = "--{$boundary}\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text))
                . "--{$boundary}\r\nContent-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "--{$boundary}--\r\n";
        }
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $rows = [];
        foreach ($h as $name => $value) {
            $rows[] = $name . ': ' . str_replace(["\r", "\n"], '', $value); // headers must not be splittable by an injected line break
        }

        if ($siteSettings->get('mail_mode') === 'smtp' && $siteSettings->get('smtp_host') !== '') {
            try {
                // hidden recipients are only in the envelope (RCPT TO), never in the message
                self::smtp($siteSettings, $from, [...$to, ...$bcc], array_merge(['Date: ' . date('r'), 'To: ' . implode(', ', $to), 'Subject: ' . $encodedSubject,
                    'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . (substr((string) strrchr($from, '@'), 1) ?: 'localhost') . '>'], $rows), $body);

                return true;
            } catch (\RuntimeException $e) {
                self::$error = $e->getMessage();
                if (self::waitedInVain()) {
                    self::$silent[self::server($siteSettings)] = self::$error; // the next message of this request does not wait for it again
                }
                self::close();

                return false;
            }
        }
        if (!function_exists('mail')) {
            self::$error = 'The mail() function is disabled on the server – set up sending via SMTP.';

            return false;
        }
        if ($bcc !== []) {
            $rows[] = 'Bcc: ' . implode(', ', $bcc); // the server's sendmail delivers to it and removes the header
        }
        $ok = @mail(implode(', ', $to), $encodedSubject, $body, implode("\r\n", $rows));
        if (!$ok) {
            self::$error = 'The server refused to send the message (the mail() function failed).';
        }

        return $ok;
    }

    /** "Name <address>" with the name MIME-encoded; only the address when there is no name. */
    private static function mailbox(string $name, string $address): string
    {
        return $name === '' ? $address : '=?UTF-8?B?' . base64_encode($name) . "?= <{$address}>";
    }

    /**
     * The addresses of a recipient list separated by commas; empty when any of them is not valid (nothing goes out to half
     * a list, and a line break or a quote can never smuggle in another header).
     *
     * @return list<string>
     */
    public static function addresses(string $list): array
    {
        $valid = [];
        foreach (explode(',', $list) as $address) {
            $address = trim($address);
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false || preg_match('/[\x00-\x20\x7F"<>,]/', $address)) {
                return [];
            }
            $valid[strtolower($address)] ??= $address;
        }

        return array_values($valid);
    }

    /**
     * A recipient refused for good (5xx) is left out and the others get the message; when every one is, the first refusal is thrown. Any other
     * failed reply or a lost connection throws before DATA: nobody got anything and the queue retries the whole list.
     *
     * @param list<string> $recipients
     * @param list<string> $headers
     */
    private static function smtp(Settings $siteSettings, string $from, array $recipients, array $headers, string $body): void
    {
        $key = self::connectionKey($siteSettings);
        if (!is_resource(self::$connection) || self::$connectionKey !== $key) {
            self::close();
            self::connect($siteSettings);
            self::$connectionKey = $key;
        } else {
            self::statement('RSET', [250]);
        }
        self::statement('MAIL FROM:<' . $from . '>', [250]);
        $refused = [];
        $first = null;
        $bounced = false;
        $reply = '';
        foreach ($recipients as $recipient) {
            try {
                self::statement('RCPT TO:<' . $recipient . '>', [250, 251]);
            } catch (\RuntimeException $e) {
                if (self::$code < 500 || self::$code > 599) {
                    throw $e;
                }
                if ($first === null) {
                    [$first, $bounced, $reply] = [$e, self::mailboxMissing(self::$code, self::$reply), trim((string) preg_replace('/\s+/', ' ', self::$reply))];
                }
                $refused[] = $recipient;
            }
        }
        if ($first !== null && count($refused) === count($recipients)) {
            self::$refused = true;
            self::$bounced = $bounced;

            throw $first;
        }
        self::statement('DATA', [354]);
        // a line starting with a dot gets the dot doubled, a lone dot ends the message
        $message = preg_replace('/^\./m', '..', implode("\r\n", $headers) . "\r\n\r\n" . $body) ?? '';
        self::refusable(rtrim($message, "\r\n") . "\r\n.", [250], t('the message'));
        if ($refused !== []) {
            // valid UTF-8 whatever the server wrote: a row the database refuses would stay in the queue and go out again
            self::$partial = mb_scrub(implode(', ', $refused) . ' – ' . $reply, 'UTF-8');
        }
    }

    /**
     * A statement whose 5xx reply is final: a message the server's filter refused. The name is what
     * the error calls it (the message, not its first header).
     *
     * @param list<int> $expected
     */
    private static function refusable(string $statement, array $expected, string $name): void
    {
        try {
            self::statement($statement, $expected, false, $name);
        } catch (\RuntimeException $e) {
            self::$refused = self::$code >= 500 && self::$code < 600;

            throw $e;
        }
    }

    /**
     * Does a reply to RCPT TO say that the mailbox does not exist, for good? A permanent (5xx) refusal with an enhanced status of 5.1.1–5.1.3, 5.1.6 or
     * 5.1.10 (bad destination mailbox or system address, the mailbox moved or gone), or, without an enhanced status, 550, 551 or 553 that names an unknown
     * user or mailbox. Everything else – a temporary 4xx, a policy refusal (5.7.x), a full mailbox (5.2.x), a bad sender (5.1.7, 5.1.8), a relay that
     * refuses (554, 5.7.1) – says something about the message or the server, not about the address.
     */
    public static function mailboxMissing(int $code, string $reply): bool
    {
        if ($code < 500 || $code > 599) {
            return false;
        }
        if (preg_match('/\b5\.(\d{1,3})\.(\d{1,3})\b/', $reply, $m) === 1) {
            return (int) $m[1] === 1 && in_array((int) $m[2], [1, 2, 3, 6, 10], true);
        }

        return in_array($code, [550, 551, 553], true)
            && preg_match('/user unknown|unknown user|no such (user|mailbox|recipient|address)|does not exist|doesn\'t exist|invalid (recipient|mailbox|address)|mailbox (unavailable|not found|does not exist)|recipient (rejected|unknown|not found)|undeliverable/i', $reply) === 1;
    }

    private static function connect(Settings $siteSettings): void
    {
        $host = $siteSettings->get('smtp_host');
        $encryption = $siteSettings->get('smtp_encryption');
        $port = self::port($siteSettings);
        if (!preg_match('/^[a-z0-9.-]+$/i', $host)) {
            throw new \RuntimeException('The SMTP server address is not valid.');
        }
        $started = hrtime(true);
        $connection = @stream_socket_client(($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $number, $error, self::$connectTimeout);
        if ($connection === false) {
            self::$timedOut = (hrtime(true) - $started) / 1e9 >= self::$connectTimeout * 0.9; // a refusal comes at once, a silent host takes the whole limit
            throw new \RuntimeException(t('Could not connect to the SMTP server %s. Check the address, port and encryption; some hosts block outgoing SMTP.', "{$host}:{$port}" . ($error !== '' ? " ({$error})" : '')));
        }
        stream_set_timeout($connection, (int) floor(self::$readTimeout), (int) (fmod(self::$readTimeout, 1.0) * 1_000_000));
        self::$connection = $connection;
        self::response([220]);
        $me = 'EHLO ' . (preg_replace('/[^a-z0-9.-]/i', '', (string) ($_SERVER['SERVER_NAME'] ?? '')) ?: 'localhost');
        $options = self::statement($me, [250]);
        if ($encryption === 'tls') {
            self::statement('STARTTLS', [220]);
            if (@stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true) {
                throw new \RuntimeException('The encrypted connection (STARTTLS) could not be established – the server probably has an invalid certificate.');
            }
            $options = self::statement($me, [250]);
        }
        if ($siteSettings->get('smtp_user') !== '') {
            try {
                if (preg_match('/AUTH[ =][^\r\n]*PLAIN/i', $options)) {
                    self::statement('AUTH PLAIN ' . base64_encode("\0" . $siteSettings->get('smtp_user') . "\0" . $siteSettings->get('smtp_password')), [235], true);
                } else {
                    self::statement('AUTH LOGIN', [334]);
                    self::statement(base64_encode($siteSettings->get('smtp_user')), [334], true);
                    self::statement(base64_encode($siteSettings->get('smtp_password')), [235], true);
                }
            } catch (\RuntimeException $e) {
                throw new \RuntimeException(t('The SMTP server refused the sign-in. Check the user name and password. Gmail needs an app password.') . ' ' . $e->getMessage());
            }
        }
        register_shutdown_function(self::close(...));
    }

    /** @param list<int> $expected */
    private static function statement(string $statement, array $expected, bool $secret = false, ?string $name = null): string
    {
        self::$code = 0;
        if (@fwrite(self::$connection, $statement . "\r\n") === false) {
            throw new \RuntimeException('The connection to the SMTP server was interrupted.');
        }

        return self::response($expected, $name ?? ($secret ? '(credentials)' : strtok($statement, "\r\n ")));
    }

    /** @param list<int> $expected */
    private static function response(array $expected, string $commandName = 'connection'): string
    {
        $response = '';
        do {
            $row = fgets(self::$connection, 1024);
            if ($row === false) {
                self::$timedOut = stream_get_meta_data(self::$connection)['timed_out']; // a closed connection is an answer of a kind, a timeout is not
                throw new \RuntimeException('The SMTP server did not respond in time.');
            }
            $response .= $row;
        } while (isset($row[3]) && $row[3] === '-');
        self::$code = (int) substr($response, 0, 3);
        self::$reply = $response;
        if (!in_array(self::$code, $expected, true)) {
            throw new \RuntimeException(t('SMTP server reply to %s: %s', $commandName, mb_substr(trim($response), 0, 200)));
        }

        return $response;
    }

    private static function connectionKey(Settings $siteSettings): string
    {
        return strtolower($siteSettings->get('smtp_host')) . '|' . self::port($siteSettings) . '|' . $siteSettings->get('smtp_encryption')
            . '|' . $siteSettings->get('smtp_user') . '|' . hash('sha256', $siteSettings->get('smtp_password'));
    }

    public static function close(): void
    {
        if (is_resource(self::$connection)) {
            @fwrite(self::$connection, "QUIT\r\n");
            @fclose(self::$connection);
        }
        self::$connection = null;
        self::$connectionKey = '';
    }
}
