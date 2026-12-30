<?php

declare(strict_types=1);

namespace Talea\Admin;

use Talea\Core\Db;
use Talea\Core\EnquiryStatus;
use Talea\Core\Mail;
use Talea\Core\SavedReplies;
use Talea\Core\Settings;

/**
 * Presentation, waiting-time and mailto logic for the redesigned Enquiries inbox (TALEA-205).
 *
 * Pure helpers separated from database access so waiting durations, sender/message extraction,
 * mailto URL building (CRLF + 1800-char limit), headlines and saved-reply pre-filling are
 * directly unit-testable.
 */
final class EnquiryInbox
{
    /** Maximum mailto: URL length (bytes/ASCII chars after encoding) before falling back to copy + bodyless mailto. */
    public const int MAILTO_MAX_LENGTH = 1800;

    /** Waiting duration (seconds) after which an unanswered enquiry is highlighted as waiting long (24 hours). */
    public const int URGENT_WAIT_SECONDS = 86400;

    /** Valid status tab/filter keys. Empty string and 'open' both map to the default "To do" tab. */
    public const array FILTERS = ['open', 'waiting', 'resolved', 'spam', 'trash', 'all', 'mine'];

    /** Normalises the query ?status= value. Empty string defaults to 'open' (To do). */
    public static function normalizeFilter(string $filter): string
    {
        if ($filter === '' || $filter === 'open') {
            return 'open';
        }

        return in_array($filter, self::FILTERS, true) ? $filter : 'open';
    }

    /** Headline for the Enquiries inbox based on how many enquiries are waiting for a reply (status 0 or 1). */
    public static function headline(int $todoCount): string
    {
        $todoCount = max(0, $todoCount);

        return match ($todoCount) {
            0 => t('Nobody is waiting for you'),
            1 => t('1 enquiry is waiting for you'),
            default => t('%d enquiries are waiting for you', $todoCount),
        };
    }

    /**
     * Formats how long an enquiry has been waiting since $since (created_at for To do, waiting_since for Waiting).
     *
     * @return array{text: string, urgent: bool, seconds: int}
     */
    public static function waitingDuration(?string $since, ?int $now = null): array
    {
        if ($since === null || trim($since) === '') {
            return ['text' => '—', 'urgent' => false, 'seconds' => 0];
        }
        try {
            $dt = new \DateTimeImmutable($since);
        } catch (\Throwable) {
            return ['text' => '—', 'urgent' => false, 'seconds' => 0];
        }
        $seconds = max(0, ($now ?? time()) - $dt->getTimestamp());

        $text = match (true) {
            $seconds < 60 => t('just now'),
            $seconds < 3600 => ($m = intdiv($seconds, 60)) === 1 ? t('for 1 minute') : t('for %d minutes', $m),
            $seconds < 86400 => ($h = intdiv($seconds, 3600)) === 1 ? t('for 1 hour') : t('for %d hours', $h),
            default => ($d = intdiv($seconds, 86400)) === 1 ? t('for 1 day') : t('for %d days', $d),
        };

        return [
            'text' => $text,
            'urgent' => $seconds >= self::URGENT_WAIT_SECONDS,
            'seconds' => $seconds,
        ];
    }

    /**
     * Extracts sender name, email, one-line list summary (without '·' separators), main quoted message
     * and secondary details from an enquiry row.
     *
     * @param array<string, mixed> $row
     * @return array{
     *   sender: string,
     *   email: string,
     *   summary: string,
     *   message: string,
     *   message_index: ?int,
     *   details: list<array{label: string, value: string, attachment: ?string, field: int}>
     * }
     */
    public static function extractData(array $row, Settings $settings): array
    {
        $email = (string) ($row['email'] ?? '');
        $trimmedEmail = trim($email);
        $form = trim((string) ($row['form'] ?? ''));
        $topic = trim((string) ($row['topic'] ?? ''));
        $values = SavedReplies::valuesFor($settings, $row);
        $name = trim($values['name']);
        $sender = $name !== '' ? $name : ($trimmedEmail !== '' ? $trimmedEmail : ($form !== '' ? $form : t('Enquiry')));

        $raw = json_decode((string) ($row['data'] ?? ''), true);
        $items = is_array($raw) ? array_values(array_filter($raw, static fn (mixed $item): bool => is_array($item))) : [];

        // Main message: longest non-attachment text >= 40 chars; otherwise first non-attachment field that is not the sender's name or email.
        $messageIndex = null;
        foreach ($items as $i => $d) {
            $val = trim((string) ($d[1] ?? ''));
            if (!isset($d[2]) && mb_strlen($val) >= 40 && ($messageIndex === null || mb_strlen($val) > mb_strlen(trim((string) ($items[$messageIndex][1] ?? ''))))) {
                $messageIndex = $i;
            }
        }
        if ($messageIndex === null) {
            foreach ($items as $i => $d) {
                $val = trim((string) ($d[1] ?? ''));
                if (!isset($d[2]) && $val !== '' && strcasecmp($val, $name) !== 0 && strcasecmp($val, $trimmedEmail) !== 0) {
                    $messageIndex = $i;
                    break;
                }
            }
        }

        $message = $messageIndex !== null ? trim((string) ($items[$messageIndex][1] ?? '')) : '';

        // One-line summary for the list row: topic when present, else the main message, else the form name (no '·' joins).
        $summarySource = $topic !== '' ? $topic : ($message !== '' ? $message : $form);
        $summarySingleLine = trim((string) preg_replace('/\s+/u', ' ', $summarySource));
        $summary = mb_strimwidth($summarySingleLine, 0, 120, '…');

        $details = [];
        foreach ($items as $i => $d) {
            if ($i === $messageIndex) {
                continue;
            }
            $details[] = [
                'label' => (string) ($d[0] ?? ''),
                'value' => (string) ($d[1] ?? ''),
                'attachment' => isset($d[2]) ? (string) $d[2] : null,
                'field' => $i,
            ];
        }

        return [
            'sender' => $sender,
            'email' => $email,
            'summary' => $summary,
            'message' => $message,
            'message_index' => $messageIndex,
            'details' => $details,
        ];
    }

    /** Subject line for replying to an enquiry via the user's email app. */
    public static function subjectFor(array $row): string
    {
        $topic = trim((string) ($row['topic'] ?? ''));
        $form = trim((string) ($row['form'] ?? ''));
        $base = $topic !== '' ? $topic : ($form !== '' ? $form : t('Enquiry'));

        return 'Re: ' . trim((string) preg_replace('/[\r\n]+/', ' ', $base));
    }

    /**
     * Validates a single email address against the strict allowlist (without trimming) and percent-encodes
     * local-part and domain for use in a RFC 6068 mailto: URI.
     */
    public static function mailtoAddress(string $email): string
    {
        if (!Mail::isValidAddress($email)) {
            return '';
        }
        $at = strpos($email, '@');
        if ($at === false) {
            return '';
        }

        return rawurlencode(substr($email, 0, $at)) . '@' . rawurlencode(substr($email, $at + 1));
    }

    /**
     * Validates a stored local path (single leading slash, no whitespace or backslashes) and prepends
     * the installation base path (e.g. "/sub") when the stored path does not already include it.
     */
    public static function localPageHref(string $path, string $basePath = ''): string
    {
        if (preg_match('#\A/(?!/)[^\s\\\\]*\z#', $path) !== 1) {
            return '';
        }
        $base = rtrim($basePath, '/');
        if ($base === '' || $path === $base || str_starts_with($path, $base . '/') || str_starts_with($path, $base . '?') || str_starts_with($path, $base . '#')) {
            return $path;
        }

        return $base . $path;
    }

    /**
     * Builds a RFC 6068 mailto: URL with CRLF line endings and RFC 3986 percent-encoding (%20, %0D%0A).
     * When the full URL exceeds MAILTO_MAX_LENGTH (1800 chars), returns the bodyless URL in `href`
     * and sets `too_long = true` so the client copies the body text and shows a hint instead of truncating.
     *
     * @return array{href: string, full: string, base: string, too_long: bool, length: int}
     */
    public static function mailto(string $email, string $subject, string $body): array
    {
        $cleanEmail = self::mailtoAddress($email);
        if ($cleanEmail === '') {
            return ['href' => '', 'full' => '', 'base' => '', 'too_long' => false, 'length' => 0];
        }
        $cleanSubject = trim((string) preg_replace('/[\r\n]+/', ' ', $subject));
        $normalizedBody = (string) preg_replace('/\r\n|\r|\n/', "\r\n", $body);

        $base = 'mailto:' . $cleanEmail . '?subject=' . rawurlencode($cleanSubject);
        $full = $normalizedBody !== '' ? $base . '&body=' . rawurlencode($normalizedBody) : $base;
        $length = strlen($full);
        $tooLong = $normalizedBody !== '' && $length > self::MAILTO_MAX_LENGTH;

        return [
            'href' => $tooLong ? $base : $full,
            'full' => $full,
            'base' => $base,
            'too_long' => $tooLong,
            'length' => $length,
        ];
    }

    /**
     * Saved replies for the enquiry's language version, pre-filled with customer name, topic and company.
     *
     * @param array<string, mixed> $row
     * @return list<array{id: string, name: string, body: string}>
     */
    public static function templatesFor(Db $db, Settings $settings, array $row, string $basePath = ''): array
    {
        $language = SavedReplies::languageOf($settings, (string) ($row['page'] ?? ''), $basePath);
        $replies = SavedReplies::all($db, $language);
        if ($replies === []) {
            return [];
        }
        $values = SavedReplies::valuesFor($settings, $row);
        $out = [];
        foreach ($replies as $reply) {
            $out[] = [
                'id' => (string) $reply['public_id'],
                'name' => (string) $reply['name'],
                'body' => SavedReplies::fill((string) $reply['body'], $values),
            ];
        }

        return $out;
    }

    /**
     * Determines the waiting reference timestamp for a row based on its current status:
     * status 3 (waiting for customer) uses waiting_since (falling back to created_at);
     * status 0/1 (waiting for us) uses created_at.
     *
     * @param array<string, mixed> $row
     */
    public static function waitingSince(array $row): ?string
    {
        if ((int) ($row['status'] ?? 0) === EnquiryStatus::WAITING) {
            $ws = (string) ($row['waiting_since'] ?? '');

            return $ws !== '' ? $ws : ((string) ($row['created_at'] ?? '') ?: null);
        }

        return ((string) ($row['created_at'] ?? '')) ?: null;
    }
}
