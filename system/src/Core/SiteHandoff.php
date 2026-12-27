<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * The handoff, a part of Sites: the one-time link that signs a person in on another site of the owner (table handoff_tokens,
 * docs/specs/multisite.md). It exists only to keep Sites readable.
 */
trait SiteHandoff
{
    /**
     * Where a handoff may land after the sign-in: an administration query "module=enquiries&action=detail&id=…" (letters, digits, _ and -
     * only, a few known keys), or null. Never a host or a path, so the link cannot send anyone elsewhere.
     */
    public static function landing(string $to): ?string
    {
        return preg_match('/^module=[a-z_]{1,30}(&(action|status|id)=[A-Za-z0-9_-]{1,40}){0,3}$/D', $to) === 1 ? $to : null;
    }

    /**
     * A one-time token for the sign-in on another site: only its sha256 is kept, with a hash of the network of the person who asked for
     * it ($network = Antispam::visitorKey of that request). The claim must come from the same network, so a link that leaks (a proxy log,
     * a referrer, a client's script on the target host) signs nobody in from elsewhere. $remember is the "stay signed in" the asking
     * browser takes along (Auth::rememberGrant); it stays in the row, never in the address.
     */
    public static function handoffToken(Db $db, int $userId, int $siteId, string $network, ?string $remember = null): string
    {
        $db->run('DELETE FROM {handoff_tokens} WHERE expires_at < ?', [gmdate('Y-m-d H:i:s', time() - 3600)]);
        if (!self::allows($db, $db->one('SELECT user_id, admin, sites_limited FROM {users} WHERE user_id = ?', [$userId]), $siteId)) {
            throw new \DomainException('This person may not work on that site.');
        }
        if (($moving = self::transferRefusal($db, $siteId, true)) !== null) {
            throw new \DomainException($moving);
        }
        $token = bin2hex(random_bytes(32));
        // UTC: the token is written on one site and claimed on another, and the two may run in different time zones (date() or NOW() would stretch the 60 s)
        $db->insert('handoff_tokens', ['token_hash' => hash('sha256', $token), 'user_id' => $userId, 'site_id' => $siteId, 'network_hash' => self::networkHash($network), 'expires_at' => gmdate('Y-m-d H:i:s', time() + self::HANDOFF_SECONDS), 'remember' => $remember]);

        return $token;
    }

    private static function networkHash(string $network): string
    {
        return hash('sha256', 'talea-handoff|' . $network);
    }

    /** Uses a token up on the site it was made for, from the network it was made for; the user id it vouches for, or null (unknown, used, expired, another site, another network). */
    public static function claimHandoff(Db $db, string $token, int $siteId, string $network): ?int
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }
        if (self::transferRefusal($db, $siteId) !== null) {
            return null;
        }
        $hash = hash('sha256', $token);
        $claimed = $db->run('UPDATE {handoff_tokens} SET used_at = ? WHERE token_hash = ? AND used_at IS NULL AND expires_at > ? AND site_id = ? AND network_hash = ?', [gmdate('Y-m-d H:i:s'), $hash, gmdate('Y-m-d H:i:s'), $siteId, self::networkHash($network)])->rowCount();

        $userId = $claimed === 1 ? (int) $db->value('SELECT user_id FROM {handoff_tokens} WHERE token_hash = ?', [$hash]) : null;

        // roles per site: a token for a person who may not work on this site (the limit changed meanwhile) signs nobody in
        return $userId !== null && self::allows($db, $db->one('SELECT user_id, admin, sites_limited FROM {users} WHERE user_id = ?', [$userId]), $siteId) ? $userId : null;
    }

    /** The "stay signed in" a token carries (handoffToken); only for a token claimHandoff has just accepted. */
    public static function handoffRemember(Db $db, string $token): ?string
    {
        $remember = $db->value('SELECT remember FROM {handoff_tokens} WHERE token_hash = ? AND used_at IS NOT NULL', [hash('sha256', $token)]);

        return $remember === null ? null : (string) $remember;
    }
}
