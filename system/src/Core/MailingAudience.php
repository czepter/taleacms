<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Who a newsletter goes to (Core\Mailing): the confirmed subscribers of its audience, without the addresses kept on the suppression list.
 *
 * `all` is every confirmed subscriber; a language code is the subscribers who signed up in that language version (subscribers.language,
 * '' = the default language, as on pages). The number shown before sending is the number sent: mailable() is what start() queues. A suppressed
 * address (erased, unsubscribed, bounced: Core\Suppression) is part of the audience but is never written to; it is counted as skipped.
 */
final class MailingAudience
{
    public const string ALL = 'all';

    /** The audiences this site may send to now: all, and each language version it has. @return list<string> */
    public static function allowed(Settings $s): array
    {
        $languages = Language::additional($s) === [] ? [] : [Language::defaults($s), ...Language::additional($s)];

        return [self::ALL, ...$languages];
    }

    /** The audience a newsletter has when nobody chose: everyone on a site with one language, otherwise the language of the newsletter. */
    public static function fallback(Settings $s, string $language): string
    {
        $allowed = self::allowed($s);

        return count($allowed) === 1 ? self::ALL : ($language !== '' && in_array($language, $allowed, true) ? $language : Language::defaults($s));
    }

    /** Why a newsletter may not go to its audience, or null: the site no longer has the language (it is never widened to everyone). */
    public static function refusal(Settings $s, string $audience): ?string
    {
        return in_array($audience, self::allowed($s), true) ? null : 'The newsletter was written for an audience the site no longer has – choose who it goes to again.';
    }

    /**
     * The confirmed subscribers of the audience.
     *
     * @return list<array{subscriber_id: int, email: string}>
     */
    public static function subscribers(Db $db, Settings $s, string $audience): array
    {
        $where = 'status = 1';
        $params = [];
        if ($audience !== self::ALL) {
            $where .= ' AND language = ?';
            $params[] = $audience === Language::defaults($s) ? '' : $audience;
        }

        return array_map(fn (array $r): array => ['subscriber_id' => (int) $r['subscriber_id'], 'email' => (string) $r['email']],
            $db->all('SELECT subscriber_id, email FROM {subscribers} WHERE ' . $where . ' ORDER BY subscriber_id', $params));
    }

    /**
     * The fingerprints of every address kept off the lists, whatever the reason.
     *
     * @return array<string, true>
     */
    public static function kept(Db $db): array
    {
        $kept = [];
        foreach ($db->all('SELECT DISTINCT fingerprint FROM {suppressions}') as $r) {
            $kept[(string) $r['fingerprint']] = true;
        }

        return $kept;
    }

    /**
     * Mailable subscriber counts for every allowed audience in one pass over the suppression list and active subscribers.
     *
     * @return array<string, int>
     */
    public static function countsByAudience(Db $db, Settings $s): array
    {
        $counts = array_fill_keys(self::allowed($s), 0);
        $default = Language::defaults($s);
        $hasDefault = isset($counts[$default]);
        $kept = self::kept($db);
        $print = $kept === [] ? null : Suppression::fingerprinter($db);
        foreach ($db->all('SELECT email, language FROM {subscribers} WHERE status = 1') as $r) {
            if ($print !== null && isset($kept[(string) $print((string) $r['email'])])) {
                continue;
            }
            $counts[self::ALL]++;
            $lang = (string) ($r['language'] ?? '');
            if ($lang === '') {
                if ($hasDefault) {
                    $counts[$default]++;
                }
            } elseif ($lang !== self::ALL && $lang !== $default && isset($counts[$lang])) {
                $counts[$lang]++;
            }
        }

        return $counts;
    }

    /**
     * Who the newsletter would go to now.
     *
     * @return array{audience: int, mailable: int, ids: list<int>} everyone confirmed in the audience, those who would get it, and their keys
     */
    public static function count(Db $db, Settings $s, string $audience): array
    {
        $kept = self::kept($db);
        $print = $kept === [] ? null : Suppression::fingerprinter($db);
        $ids = [];
        $all = self::subscribers($db, $s, $audience);
        foreach ($all as $o) {
            if ($print === null || !isset($kept[(string) $print($o['email'])])) {
                $ids[] = $o['subscriber_id'];
            }
        }

        return ['audience' => count($all), 'mailable' => count($ids), 'ids' => $ids];
    }
}
