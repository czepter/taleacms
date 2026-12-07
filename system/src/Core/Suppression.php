<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * People who must stay gone, kept without their address: the table `suppressions` holds one-way fingerprints of e-mail addresses, each
 * with a reason and a date.
 *
 *  - `erased`       a personal data erasure was carried out (Core\PersonalData::erase). A restore of an older backup erases the person
 *                   again (Core\RestoreGuard), but only what was stored before the erasure.
 *  - `unsubscribed` the person unsubscribed from the news list (Front\Subscription), or an administrator removed the subscriber (Admin\Modules\Subscribers).
 *                   A restore removes the subscription again, and a mailing skips the address.
 *  - `bounced`      the mail server refused the address for good (Core\Mailing remembers it); a mailing skips it.
 *
 * The fingerprint is HMAC-SHA256 of the normalised address (PersonalData::normalise: trimmed, lower case) under the key
 * `suppression_key` of THIS site's settings: one key per site, so the same address has another fingerprint on every site and a
 * clone or a transfer cannot match. The key is a setting of its own (not the signing key of Antispam::key(): renewing that key must not
 * make every fingerprint useless), created on first use, listed in Vault::SETTINGS (sealed while TALEA_SECRET_KEY is set, so a dump of
 * the database alone cannot be used to test addresses) and in RestoreGuard::SETTINGS (a restore keeps today's key, otherwise the
 * fingerprints would stop matching). A person cannot be recovered from the table; whoever knows an address can ask `has()`.
 *
 * The table is no part of a backup (Backup skips it), of a site export, of a clone or a transfer (Sites::NOT_CLONED, TRANSFER_SKIP), and
 * a restore never reads or writes it.
 *
 * API: add(), has(), forget(), entries(), listed(), fingerprint(), fingerprinter(). Only `unsubscribed` and `bounced` are lifted by a new, confirmed
 * subscription (Front\Subscription); `erased` stays, a new enquiry of the same person is not touched by a restore because it is newer.
 */
final class Suppression
{
    public const string ERASED = 'erased';
    public const string UNSUBSCRIBED = 'unsubscribed';
    public const string BOUNCED = 'bounced';

    public const array REASONS = [self::ERASED, self::UNSUBSCRIBED, self::BOUNCED];

    /**
     * Remembers an address with a reason. The same address and reason twice is one row with the later date. false = not an e-mail address.
     *
     * @param string|null $at when it happened (Y-m-d H:i:s); null = now
     * @throws \InvalidArgumentException an unknown reason
     */
    public static function add(Db $db, string $email, string $reason, ?string $at = null): bool
    {
        if (!in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException('Unknown reason ' . $reason);
        }
        $fingerprint = self::fingerprint($db, $email);
        if ($fingerprint === null) {
            return false; // not an address, or the key cannot be read (logged by fingerprinter())
        }
        $db->upsert('suppressions', ['fingerprint' => $fingerprint, 'reason' => $reason, 'created_at' => $at ?? date('Y-m-d H:i:s')], ['fingerprint', 'reason']);

        return true;
    }

    /** Is the address kept, for any reason or for the given one? */
    public static function has(Db $db, string $email, ?string $reason = null): bool
    {
        $fingerprint = self::fingerprint($db, $email);
        if ($fingerprint === null) {
            return false;
        }

        return (int) $db->value('SELECT COUNT(*) FROM {suppressions} WHERE fingerprint = ?' . ($reason !== null ? ' AND reason = ?' : ''), $reason !== null ? [$fingerprint, $reason] : [$fingerprint]) > 0;
    }

    /** Lifts one reason, or all of them. Returns the number of rows removed. */
    public static function forget(Db $db, string $email, ?string $reason = null): int
    {
        $fingerprint = self::fingerprint($db, $email);

        return $fingerprint === null ? 0 : $db->run('DELETE FROM {suppressions} WHERE fingerprint = ?' . ($reason !== null ? ' AND reason = ?' : ''), $reason !== null ? [$fingerprint, $reason] : [$fingerprint])->rowCount();
    }

    /**
     * What is kept about the address: reason => date.
     *
     * @return array<string, string>
     */
    public static function entries(Db $db, string $email): array
    {
        $fingerprint = self::fingerprint($db, $email);

        return $fingerprint === null ? [] : array_map(strval(...), $db->pairs('SELECT reason, created_at FROM {suppressions} WHERE fingerprint = ? ORDER BY created_at DESC, reason', [$fingerprint]));
    }

    /**
     * Every fingerprint of one reason with its date, for code that walks addresses it already holds and asks "is this one listed?"
     * (a restore, a mailing): compare `fingerprint($db, $address)` with the keys.
     *
     * @return array<string, string> fingerprint => date
     */
    public static function listed(Db $db, string $reason): array
    {
        return array_map(strval(...), $db->pairs('SELECT fingerprint, created_at FROM {suppressions} WHERE reason = ?', [$reason]));
    }

    /** The fingerprint of an address (64 hex characters); null when it is not an e-mail address. */
    public static function fingerprint(Db $db, string $email): ?string
    {
        return self::fingerprinter($db)($email);
    }

    /**
     * fingerprint() for many addresses: reads the key once. A restore walks thousands of stored addresses with it. When the key cannot be
     * read the closure answers null for every address ("nobody is listed") and an event says why.
     *
     * @return \Closure(string): ?string
     */
    public static function fingerprinter(Db $db): \Closure
    {
        try {
            $key = self::key($db);
        } catch (SuppressionKeyUnreadable $e) {
            // once an hour, not once per address
            if ((int) $db->value('SELECT COUNT(*) FROM {events} WHERE type = ? AND created_at > ?', ['suppression.key_unreadable', date('Y-m-d H:i:s', time() - 3600)]) === 0) {
                Events::record($db, 'suppression.key_unreadable', 'error', mb_substr($e->getMessage(), 0, 255)); // never throws
            }
            $key = null;
        }

        return static function (string $email) use ($key): ?string {
            $email = PersonalData::normalise($email);

            return $email === null || $key === null ? null : hash_hmac('sha256', $email, $key);
        };
    }

    /**
     * The key of this site, made on first use and then only read. A stored key is never overwritten: made only where none is stored at all,
     * by an insert that a second process cannot double, so two requests that meet end up with the same key.
     *
     * @throws SuppressionKeyUnreadable a stored key that cannot be opened with the key in use
     */
    private static function key(Db $db): string
    {
        $settings = new Settings($db);
        if ($settings->raw('suppression_key') === '') {
            $new = Vault::sealValue($settings, bin2hex(random_bytes(32)));
            $db->insertIgnore('settings', ['name' => 'suppression_key', 'value' => $new]);
            $db->run("UPDATE {settings} SET value = ? WHERE name = 'suppression_key' AND value = ''", [$new]); // a row that exists but is empty
            $settings->reload();
        }
        $key = $settings->get('suppression_key');
        if ($key === '') {
            throw new SuppressionKeyUnreadable(t('The key of the list of erased and unsubscribed people is stored encrypted and cannot be read with the key in use – set the TALEA_SECRET_KEY it was stored with. Nobody is remembered until then.'));
        }

        return $key;
    }
}
