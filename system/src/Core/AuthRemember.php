<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * "Stay signed in", a part of Auth: the token in user_remember_tokens behind the cookie Auth::REMEMBER_COOKIE, the new session it
 * brings and how it ends. It uses Auth's own members (session, db, startSignIn()) and exists only to keep Auth readable.
 */
trait AuthRemember
{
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
        $this->startSignIn((int) $user['user_id'], (string) $user['password']);
        $this->db->update('users', ['last_login_at' => date('Y-m-d H:i:s')], ['user_id' => $user['user_id']]);

        return $user;
    }

    /** The sha256 of this browser's "stay signed in" cookie, '' without one. */
    private static function rememberHash(): string
    {
        $cookie = self::rememberCookie();

        return $cookie === '' ? '' : hash('sha256', $cookie);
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
