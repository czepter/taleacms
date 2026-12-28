<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * "Stay signed in", a part of Auth: the token in user_remember_tokens behind the cookie Auth::REMEMBER_COOKIE, the new session it
 * brings and how it ends. It uses Auth's own members (session, db, startSignIn()) and exists only to keep Auth readable.
 */
trait AuthRemember
{
    /** A new "stay signed in" token for this browser, valid until $expires: its row and the cookie. */
    private function issueRemember(int $idu, string $fingerprint, int $expires): void
    {
        $token = bin2hex(random_bytes(32));
        $this->db->insert('user_remember_tokens', ['user_id' => $idu, 'token_hash' => hash('sha256', $token), 'fingerprint' => $fingerprint,
            'created_at' => date('Y-m-d H:i:s'), 'expires_at' => date('Y-m-d H:i:s', $expires)]);
        if (random_int(1, 50) === 1) {
            $this->db->run('DELETE FROM {user_remember_tokens} WHERE expires_at < NOW()');
        }
        $this->session->cookie(\Talea\Core\Auth::REMEMBER_COOKIE, $token, $expires);
    }

    /** The "stay signed in" cookie of this request when it has the right shape, '' otherwise. */
    private static function rememberCookie(): string
    {
        $cookie = $_COOKIE[self::REMEMBER_COOKIE] ?? '';

        return is_string($cookie) && preg_match('/^[a-f0-9]{64}$/', $cookie) === 1 ? $cookie : '';
    }

    /**
     * A new session from the "stay signed in" cookie, when the old one has ended. The token stays the same until it expires
     * (no rotation: two requests racing with one cookie would otherwise sign each other out); a blocked account, a changed
     * password or an expired token ends it and drops the cookie. No second step is asked: it was passed when the cookie was set.
     *
     * @return array<string, mixed>|null
     */
    private function restoreSignIn(): ?array
    {
        $cookie = self::rememberCookie();
        if ($cookie === '') {
            return null;
        }
        $token = $this->db->one('SELECT * FROM {user_remember_tokens} WHERE token_hash = ? AND expires_at > NOW()', [hash('sha256', $cookie)]);
        $user = $token === null ? null : $this->db->one('SELECT * FROM {users} WHERE user_id = ? AND blocked = FALSE AND operator_user_id IS NULL', [$token['user_id']]);
        if ($user === null || !hash_equals(self::passwordHash((string) $user['password'], (int) ($user['session_epoch'] ?? 0)), (string) $token['fingerprint'])) {
            $this->forget();

            return null;
        }
        $this->session->regenerate();
        $this->startSignIn((int) $user['user_id'], (string) $user['password'], false, 'remember');
        $this->db->update('users', ['last_login_at' => date('Y-m-d H:i:s')], ['user_id' => $user['user_id']]);

        return $user;
    }

    /** The sha256 of this browser's "stay signed in" cookie, '' without one. */
    private static function rememberHash(): string
    {
        $cookie = self::rememberCookie();

        return $cookie === '' ? '' : hash('sha256', $cookie);
    }

    /**
     * The row behind this browser's "stay signed in" cookie, when it would sign this account in: not expired, made with the account's
     * current password and second factor, the account not blocked and not an operator's row. Null otherwise.
     *
     * @return array{expires_at: string, fingerprint: string}|null expires_at in the time zone of the site
     */
    private function rememberedToken(int $idu): ?array
    {
        $row = $this->db->one('SELECT t.expires_at, t.fingerprint, u.password, u.session_epoch FROM {user_remember_tokens} t JOIN {users} u ON u.user_id = t.user_id'
            . ' WHERE t.token_hash = ? AND t.user_id = ? AND t.expires_at > NOW() AND u.blocked = FALSE AND u.operator_user_id IS NULL', [self::rememberHash(), $idu]);
        if ($row === null || !hash_equals(self::passwordHash((string) $row['password'], (int) ($row['session_epoch'] ?? 0)), (string) $row['fingerprint'])) {
            return null;
        }

        return ['expires_at' => (string) $row['expires_at'], 'fingerprint' => (string) $row['fingerprint']];
    }

    /**
     * What a handoff to another site of the owner takes along when this browser stays signed in here: "<expiry in UTC> <fingerprint>"
     * (UTC: the two sites may run in different time zones). Null when it does not, so the other site remembers nothing either.
     */
    public function rememberGrant(): ?string
    {
        $token = $this->rememberedToken($this->id()); // nobody signed in (0) has no row

        return $token === null ? null : gmdate('Y-m-d H:i:s', (int) strtotime($token['expires_at'])) . ' ' . $token['fingerprint'];
    }

    /**
     * A "stay signed in" grant for a centralized sign-in on another site, without storing a token or setting a cookie on
     * the primary website itself: the target site issues its own remember token and cookie on claim.
     *
     * @param array<string, mixed> $user row of {users}
     */
    private function makeRememberGrant(array $user): string
    {
        $fingerprint = self::passwordHash((string) $user['password'], (int) ($user['session_epoch'] ?? 0));

        return gmdate('Y-m-d H:i:s', time() + self::REMEMBER_DAYS * 86400) . ' ' . $fingerprint;
    }

    /**
     * The "stay signed in" of another site of the owner ($grant, rememberGrant there) on this host: a token of its own with the same
     * expiry, never a later one. Nothing when the grant has run out or the password or second factor changed since it was made; a token
     * this browser already has that lasts at least as long stays.
     */
    private function takeRemember(int $idu, string $grant): void
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}) ([a-f0-9]+)$/D', $grant, $m) !== 1) {
            return;
        }
        $expires = (int) strtotime($m[1] . ' UTC');
        $fingerprint = (string) $this->session->get('fingerprint');
        if ($expires <= time() || !hash_equals($fingerprint, $m[2])) {
            return;
        }
        $own = $this->rememberedToken($idu);
        if ($own !== null && strtotime($own['expires_at']) >= $expires) {
            return; // switching back and forth must not pile up tokens
        }
        if (self::rememberHash() !== '') {
            $this->db->delete('user_remember_tokens', ['token_hash' => self::rememberHash()]); // its cookie is replaced
        }
        $this->issueRemember($idu, $fingerprint, $expires);
    }

    /** How many other browsers of the account still have a valid "stay signed in" token. */
    public function rememberedElsewhere(int $idu): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM {user_remember_tokens} WHERE user_id = ? AND token_hash <> ? AND expires_at > NOW()', [$idu, self::rememberHash()]);
    }

    /** Ends the "stay signed in" token of this browser and drops its cookie. */
    private function forget(): void
    {
        if (self::rememberHash() !== '') {
            $this->db->delete('user_remember_tokens', ['token_hash' => self::rememberHash()]);
        }
        if (isset($_COOKIE[self::REMEMBER_COOKIE])) {
            $this->session->cookie(\Talea\Core\Auth::REMEMBER_COOKIE, '', time() - 86400);
            unset($_COOKIE[self::REMEMBER_COOKIE]);
        }
    }
}
