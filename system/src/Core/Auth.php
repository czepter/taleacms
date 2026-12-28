<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Sign-in to the administration and permissions.
 *
 * Roles: an author writes their own news items (can publish them only with the "permission to publish"), an editor manages
 * content and publishes everyone's news items, an administrator also users and settings. Access to modules is
 * set individually for authors and editors; an author can have a supervising editor.
 */
final class Auth
{
    use AuthProof;
    use AuthRemember;

    public const int AUTHOR = 0;
    public const int EDITOR = 1;
    public const int ADMIN = 2;

    public const array TYPES = [self::AUTHOR => 'author', self::EDITOR => 'editor', self::ADMIN => 'administrator'];

    /** After this many wrong passwords or codes in a row the account is locked for 15 minutes (it unlocks itself again). */
    private const int MAX_ERRORS = 10;

    /**
     * Cookie of a browser that completed a sign-in to an account before: while that account is locked, the browser may still sign in
     * (password and code). Without it, anyone could keep any account locked from one address and shut its owner out. Value: a random
     * token, its sha256 in user_devices; it ends with a new password, a change of two-factor sign-in or passkeys, and after
     * KNOWN_DEVICE_DAYS. Wrong guesses from it still count, and after KNOWN_DEVICE_FAILURES of them it no longer opens a locked account.
     */
    public const string KNOWN_DEVICE_COOKIE = 'tl_device';
    public const int KNOWN_DEVICE_DAYS = 365;
    private const int KNOWN_DEVICE_FAILURES = 5;

    /** A sign-in ends after this many seconds without a request (3.3.3, N60); an open admin page keeps it alive (image/admin.js). */
    public const int IDLE_LIMIT = 8 * 3600;

    /** A sign-in ends this many seconds after it started, however active it is (3.3.3, N60) – the keep-alive never extends it. */
    public const int SESSION_LIMIT = 24 * 3600;

    /**
     * "Stay signed in": the cookie that brings a new session once the old one has ended (idle, absolute limit, closed browser).
     * Its sha256 is in user_remember_tokens; it lasts REMEMBER_DAYS from the sign-in and ends with a sign-out or a new password.
     * The cookie is host-only; a handoff to another site of the owner gives that host its own, with the same expiry (AuthRemember).
     */
    public const string REMEMBER_COOKIE = 'tl_remember';

    public const int REMEMBER_DAYS = 30;

    /**
     * The one answer to a failed password step (3.3.3, N51): a wrong name, a wrong password, a temporarily locked account
     * and a blocked one all get it, so the answer never confirms a password. It still tells a locked-out owner what to do.
     */
    public const string SIGN_IN_FAILED = 'Wrong user name or password, or the account is temporarily locked after a series of failed attempts. Try again in 15 minutes or reset your password.';

    /**
     * Verified when there is no account to check against, or the account is locked or blocked: the response time then does
     * not reveal which case it was (a hash of a random password nobody knows – not a secret).
     */
    // nosemgrep: generic.secrets.security.detected-bcrypt-hash.detected-bcrypt-hash
    private const string DUMMY_HASH = '$2y$12$6C4TPEcYRJ/rRw6iWsrlxu0aH1i91pzK/8KiwqEW3Pa6sTj89Q3Zu';

    /** @var array<string, mixed>|null|false false = not loaded yet */
    private array|null|false $user = false;

    /** @var list<string>|null */
    private ?array $modules = null;

    /** @var array{user_id: int, remember: ?string, proof_kind: string}|null completed centralized sign-in awaiting handoff (no primary session created) */
    private ?array $centralAuth = null;

    /** Returns and clears the completed centralized sign-in result, or null if sign-in is not yet complete. @return array{user_id: int, remember: ?string, proof_kind: string}|null */
    public function takeCentralAuth(): ?array
    {
        $result = $this->centralAuth;
        $this->centralAuth = null;

        return $result;
    }

    public function __construct(private readonly Db $db, private readonly Session $session, private ?Settings $settings = null)
    {
    }

    /** The settings of the site the account is signed in to (passkey-only, the host of the passkeys). */
    private function settings(): Settings
    {
        return $this->settings ??= new Settings($this->db);
    }

    /** Settings of $siteId (in multisite), or of the current site when $siteId is null or matches this prefix. */
    private function settingsFor(?int $siteId = null): Settings
    {
        if ($siteId === null || !Sites::enabled()) {
            return $this->settings();
        }
        $prefix = (string) ($this->db->value('SELECT prefix FROM {sites} WHERE site_id = ?', [$siteId]) ?? '');
        if ($prefix === '' || $prefix === $this->db->prefix) {
            return $this->settings();
        }

        return new Settings($this->db->forSite($prefix));
    }

    /**
     * The password step of the sign-in. $address is what the per-address limit counts by – Antispam::visitorKey(): the
     * visitor's address behind the proxy, an IPv6 address by its /64 (3.3.3, N54). $password is taken as typed (N61).
     * $login is the user name or the e-mail address of the account; $remember sets the "stay signed in" cookie once the
     * sign-in is complete (after the second step, if the account has one).
     *
     * @return string|null error text, null = signed in (or waiting for the second step)
     */
    public function login(string $login, string $password, string $address, bool $remember = false, ?int $forSiteId = null): ?string
    {
        // Slowing down password guessing: at most 10 attempts from one address per 15 minutes
        $attempts = (int) $this->db->value(
            "SELECT COUNT(*) FROM {ip_checks} WHERE type = 'login' AND target = 0 AND ip = ? AND checked_at > NOW() - INTERVAL 15 MINUTE",
            [Antispam::hash($address)],
        );
        if ($attempts >= 10) {
            return t('Too many sign-in attempts. Try again in 15 minutes.');
        }

        $user = $this->account($login);
        // A locked or blocked account is never checked against its own password (3.3.3, N51): a different answer to the
        // right password would confirm it, and the lock would shut out only the real owner. The dummy hash is verified
        // instead – for a nonexistent user too – so the response time is the same in every case.
        $closed = $user !== null && (!empty($user['blocked']) || $this->lockedFor($user));
        $typed = self::matchingPassword($password, $user !== null && !$closed ? (string) $user['password'] : self::DUMMY_HASH);

        if ($typed === null || $user === null || $closed) {
            $this->db->insert('ip_checks', ['ip' => Antispam::hash($address), 'type' => 'login', 'checked_at' => date('Y-m-d H:i:s')]);
            if ($user !== null && !$closed) {
                // after 10 errors in a row the account is locked for 15 minutes - not permanently, and a known device still gets in (lockedFor)
                $this->countError($user);
                $this->countDeviceFailure($user);
            }

            return t(self::SIGN_IN_FAILED);
        }

        if (password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
            $newHash = password_hash($typed, PASSWORD_DEFAULT);
            $this->db->update('users', ['password' => $newHash], ['user_id' => $user['user_id']]);
            $user['password'] = $newHash;
        }
        // the failure counter is reset only by a completed sign-in (recordSignIn): with two-factor sign-in a correct password
        // must not wipe the wrong codes counted so far, or the per-account lock would never be reached (3.3.2, N7)

        $noAccess = $forSiteId !== null
            ? (Sites::allows($this->db, $user, $forSiteId) ? null : t('You have no access to this site.'))
            : self::noAccessHere($this->db, $user);
        if ($noAccess !== null) {
            return $noAccess; // asked after the password: it is not a way to find out which accounts exist
        }
        $this->session->regenerate();
        if ($this->hasTwoStep($user) && !$this->escapeSignIn($user)) {
            // the password matches, but the account has two-factor sign-in: only the code from the app, a backup code or a passkey completes it
            $this->session->set('pending_user', ['user_id' => (int) $user['user_id'], 'time' => time(), 'remember' => $remember, 'for_site' => $forSiteId]);

            return null;
        }
        $this->recordSignIn((int) $user['user_id']);
        if ($forSiteId !== null) {
            // centralized sign-in for another site: leave no session and no remember cookie on the primary website
            $this->centralAuth = ['user_id' => (int) $user['user_id'], 'remember' => $remember ? $this->makeRememberGrant($user) : null, 'proof_kind' => 'password'];

            return null;
        }
        $this->startSignIn((int) $user['user_id'], (string) $this->db->value('SELECT password FROM {users} WHERE user_id = ?', [$user['user_id']]), $remember);
        $this->recordProof('password', (int) $user['user_id']);

        return null;
    }

    /** Roles per site: why this account may not work on the site $db is connected to, or null. @param array<string, mixed> $user */
    private static function noAccessHere(Db $db, array $user): ?string
    {
        return Sites::allowsHere($db, $user) ? null : t('You have no access to this site.');
    }

    /**
     * The account a sign-in name points to: the one with that user name, or else the one with that e-mail address. An address
     * that several accounts share signs none of them in – the name tells them apart.
     *
     * @return array<string, mixed>|null
     */
    private function account(string $login): ?array
    {
        // the row that stands for an operator (Core\Owners::operatorRow) never signs in with a password: only the handoff opens it
        $user = $this->db->one('SELECT * FROM {users} WHERE username = ? AND operator_user_id IS NULL', [$login]);
        if ($user !== null || !str_contains($login, '@')) {
            return $user;
        }
        $matches = $this->db->all('SELECT * FROM {users} WHERE email = ? AND operator_user_id IS NULL LIMIT 2', [$login]);

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * Whether another account has this address, so that saving it would make two that share it (account() signs neither in). Blocked
     * accounts count. The column is case-insensitive on all engines, the same comparison sign-in uses. $current is the address the
     * account has now: one that already shares it keeps saving its other data.
     */
    public static function emailTaken(Db $db, string $email, int $except, string $current = ''): bool
    {
        if ($email === '' || mb_strtolower($email) === mb_strtolower($current)) {
            return false;
        }

        return $db->value('SELECT 1 FROM {users} WHERE email = ? AND user_id <> ? AND operator_user_id IS NULL', [$email, $except]) !== null;
    }

    /**
     * The password as typed when it matches the hash, null when it does not (3.3.3, N61: sign-in no longer trims it, as
     * none of the places that set a password do). A password saved trimmed before 3.3.3 still opens when typed with the
     * spaces; the second check runs for the real and the dummy hash alike, so the timing stays equal.
     */
    public static function matchingPassword(string $password, string $hash): ?string
    {
        if (password_verify($password, $hash)) {
            return $password;
        }

        return trim($password) !== $password && password_verify(trim($password), $hash) ? trim($password) : null;
    }

    /** @param array<string, mixed> $user */
    private static function isLocked(array $user): bool
    {
        return $user['locked_until'] !== null && strtotime((string) $user['locked_until']) > time();
    }

    /** The account is locked and this browser has not signed in to it before (KNOWN_DEVICE_COOKIE). @param array<string, mixed> $user */
    private function lockedFor(array $user): bool
    {
        return self::isLocked($user) && !$this->knownDevice($user);
    }

    /** The sha256 of the known-device cookie of this request when it has the right shape, '' otherwise. */
    private static function deviceHash(): string
    {
        $cookie = $_COOKIE[self::KNOWN_DEVICE_COOKIE] ?? '';

        return is_string($cookie) && preg_match('/^[a-f0-9]{64}$/', $cookie) === 1 ? hash('sha256', $cookie) : '';
    }

    /** This browser has a live known-device row of the account with fewer than KNOWN_DEVICE_FAILURES failures. @param array<string, mixed> $user */
    private function knownDevice(array $user): bool
    {
        $hash = self::deviceHash();

        return $hash !== '' && (int) $this->db->value(
            'SELECT COUNT(*) FROM {user_devices} WHERE token_hash = ? AND user_id = ? AND failures < ? AND created_at > NOW() - INTERVAL ' . self::KNOWN_DEVICE_DAYS . ' DAY',
            [$hash, $user['user_id'], self::KNOWN_DEVICE_FAILURES],
        ) > 0;
    }

    /** A wrong password or code made with this browser's known-device cookie (of this account) is recorded on it. @param array<string, mixed> $user */
    private function countDeviceFailure(array $user): void
    {
        if (self::deviceHash() !== '') {
            $this->db->run('UPDATE {user_devices} SET failures = failures + 1 WHERE token_hash = ? AND user_id = ?', [self::deviceHash(), $user['user_id']]);
        }
    }

    /** A new known-device token for this browser in place of its old one; the cookie lasts KNOWN_DEVICE_DAYS. */
    private function issueDevice(int $idu): void
    {
        $token = bin2hex(random_bytes(32));
        if (self::deviceHash() !== '') {
            $this->db->delete('user_devices', ['token_hash' => self::deviceHash()]);
        }
        if (random_int(1, 50) === 1) {
            $this->db->run('DELETE FROM {user_devices} WHERE created_at < NOW() - INTERVAL ' . self::KNOWN_DEVICE_DAYS . ' DAY');
        }
        $this->db->insert('user_devices', ['user_id' => $idu, 'token_hash' => hash('sha256', $token), 'failures' => 0, 'created_at' => date('Y-m-d H:i:s')]);
        $this->session->cookie(self::KNOWN_DEVICE_COOKIE, $token, time() + self::KNOWN_DEVICE_DAYS * 86400);
        $_COOKIE[self::KNOWN_DEVICE_COOKIE] = $token;
    }

    /** One more wrong password, code or passkey for the account; the tenth in a row locks it for 15 minutes. @param array<string, mixed> $user */
    private function countError(array $user): void
    {
        $errorCount = (int) $user['failed_logins'] + 1;
        $locks = $errorCount >= self::MAX_ERRORS;
        $this->db->update('users', $locks
            ? ['failed_logins' => 0, 'locked_until' => date('Y-m-d H:i:s', time() + 900)]
            : ['failed_logins' => $errorCount], ['user_id' => $user['user_id']]);
        if ($locks) {
            // the administrators hear about it (Core\Alerts): somebody may be guessing; the event holds the account's name, never what was typed
            Events::record($this->db, 'security.account_locked', 'warning', t('The account %s was locked for 15 minutes after %d wrong passwords or codes in a row.', (string) $user['username'], self::MAX_ERRORS),
                ['username' => (string) $user['username']]);
        }
    }

    /**
     * A completed sign-in in the session: the account, the password fingerprint, and since 3.3.3 (N60) when it started and
     * when it was last used – user() ends it after IDLE_LIMIT without a request, or SESSION_LIMIT after it started.
     */
    private function startSignIn(int $idu, string $passwordHash, bool $remember = false, string $authFactor = 'password'): void
    {
        // the form token stays with its account: a page another account left open in this session is not accepted under this one.
        // token_user outlives the sign-in (sessionUser removes user_id when it ends); the same account keeps the token
        $owner = $this->session->get('token_user') ?? $this->session->get('user_id');
        if ($owner !== null && $owner !== $idu) {
            $this->session->remove('_csrf');
        }
        $this->session->set('token_user', $idu);
        $this->session->set('user_id', $idu);
        $this->session->set('auth_factor', $authFactor);
        $this->session->remove('proof'); // a sign-in starts without proof; the credential that opened it records its own (recordProof)
        $fingerprint = $this->fingerprint($idu, $passwordHash);
        $this->session->set('fingerprint', $fingerprint);
        $this->session->set('login_at', time());
        $this->session->set('last_seen', time());
        $this->user = false;
        $this->issueDevice($idu);
        if ($remember) {
            $this->issueRemember($idu, $fingerprint, time() + self::REMEMBER_DAYS * 86400);
        }
    }

    /**
     * Ends the other sign-ins of the account: the "stay signed in" tokens and known browsers of every other browser, and the live
     * sessions too (the epoch in their fingerprint moves on). Called when two-factor sign-in or a passkey changes (a lost phone or
     * device must not leave a sign-in behind), or when the owner asks for it in My account. This browser keeps its own session;
     * for another person's account (an administrator resetting it) that ends all of them.
     */
    public function forgetOtherDevices(int $idu): void
    {
        $own = $idu === $this->id(); // asked before the epoch moves: after it, this very session would no longer match
        $this->db->run('UPDATE {users} SET session_epoch = session_epoch + 1 WHERE user_id = ?', [$idu]);
        if ($own) {
            $this->session->set('fingerprint', $this->fingerprint($idu, (string) $this->db->value('SELECT password FROM {users} WHERE user_id = ?', [$idu])));
            if (self::rememberHash() !== '') {
                $this->db->run('UPDATE {user_remember_tokens} SET fingerprint = ? WHERE token_hash = ? AND user_id = ?', [$this->session->get('fingerprint'), self::rememberHash(), $idu]);
            }
            $this->user = false;
        }
        $this->db->run('DELETE FROM {user_remember_tokens} WHERE user_id = ? AND token_hash <> ?', [$idu, self::rememberHash()]);
        $this->db->run('DELETE FROM {user_devices} WHERE user_id = ? AND token_hash <> ?', [$idu, self::deviceHash()]);
        Sites::revokeHandoffTokens($this->db, $idu);
        Owners::revokeOperator($this->db, $idu); // an operator's rows in the clients go too (their sessions in the clients with them); made again at the next handoff
    }

    /**
     * Every live session, remembered sign-in and known browser of the account ends (used when an account is blocked or unblocked,
     * so that unblocking never brings an earlier sign-in back).
     */
    public static function endEverySignIn(Db $db, int $idu): void
    {
        $db->run('UPDATE {users} SET session_epoch = session_epoch + 1 WHERE user_id = ?', [$idu]);
        $db->delete('user_remember_tokens', ['user_id' => $idu]);
        $db->delete('user_devices', ['user_id' => $idu]);
        Sites::revokeHandoffTokens($db, $idu);
    }

    /** Is a sign-in that started at $loginAt and was last used at $lastSeen still valid at $now? (3.3.3, N60) */
    public static function sessionValid(int $loginAt, int $lastSeen, int $now): bool
    {
        return $now - $lastSeen < self::IDLE_LIMIT && $now - $loginAt < self::SESSION_LIMIT;
    }

    /**
     * Password hash stored in the session: after a password change all other sign-ins of the same account stop being valid
     * (a stolen session, a forgotten computer). By itself it reveals nothing - it is a shortened hash of an already hashed password.
     * The epoch (users.session_epoch) moves on when the second factor changes and ends the other sign-ins the same way; 0 is the
     * value before there was one, so sessions that began earlier stay valid.
     */
    public static function passwordHash(string $hash, int $epoch = 0): string
    {
        return substr(hash('sha256', 'talea-session|' . $hash . ($epoch > 0 ? '|' . $epoch : '')), 0, 24);
    }

    /** The fingerprint of a sign-in to the account with this password hash now: password and second-factor epoch. */
    private function fingerprint(int $idu, string $passwordHash): string
    {
        return self::passwordHash($passwordHash, (int) $this->db->value('SELECT session_epoch FROM {users} WHERE user_id = ?', [$idu]));
    }

    /** After changing one's own password: this sign-in stays valid (with its "stay signed in" cookie), the others do not. */
    public function refreshAfterPasswordChange(string $newHash): void
    {
        $userId = (int) $this->id();
        $this->session->regenerate();
        $fingerprint = $this->fingerprint($userId, $newHash);
        $this->session->set('fingerprint', $fingerprint);
        if (self::rememberHash() !== '') {
            $this->db->run('UPDATE {user_remember_tokens} SET fingerprint = ? WHERE token_hash = ? AND user_id = ?', [$fingerprint, self::rememberHash(), $userId]);
        }
        // the known browsers of the account end with the old password; this one gets a new token
        $this->db->delete('user_devices', ['user_id' => $userId]);
        Sites::revokeHandoffTokens($this->db, $userId);
        foreach (['passkey_setup_intent', 'remote_proof_intent', 'switch_intent', 'operator_switch_intent'] as $intentKey) {
            $this->session->remove($intentKey);
        }
        $this->issueDevice($userId);
        $this->user = false;
    }

    /** The password was entered correctly and a code from the authenticator app is awaited (at most 5 minutes). */
    public function isAwaitingCode(): bool
    {
        $pending = $this->session->get('pending_user');

        return is_array($pending) && time() - (int) $pending['time'] < 300;
    }

    /** Second step of the sign-in: a code from the app, or a one-time backup code (the only code of an account with passkeys alone). @return string|null error text */
    public function verifyCode(string $code, string $ip, ?int $forSiteId = null): ?string
    {
        if (!$this->isAwaitingCode()) {
            return t('The sign-in has expired, please start again.');
        }
        $attempts = (int) $this->db->value("SELECT COUNT(*) FROM {ip_checks} WHERE type = 'login' AND target = 0 AND ip = ? AND checked_at > NOW() - INTERVAL 15 MINUTE", [Antispam::hash($ip)]);
        if ($attempts >= 10) {
            return t('Too many attempts. Try again in 15 minutes.');
        }
        $pending = $this->session->get('pending_user');
        $targetSite = $forSiteId ?? (isset($pending['for_site']) && is_int($pending['for_site']) ? $pending['for_site'] : null);
        $user = $this->db->one('SELECT * FROM {users} WHERE user_id = ? AND blocked = FALSE', [(int) $pending['user_id']]);
        if ($user !== null && $this->lockedFor($user)) {
            $this->session->remove('pending_user');

            return t('The account is temporarily locked after a series of failed attempts. Try again in 15 minutes.');
        }
        $backupCodes = $user === null ? null : Totp::useBackupCode($user['totp_backup_codes'], $code);
        $step = $user === null || $this->passkeyOnly($user, $targetSite) ? null : Totp::step(Vault::openValue($this->settings(), (string) $user['totp_secret']) ?? '', $code); // a passkey-only account: backup codes and passkeys only; a seed that cannot be opened never passes
        if ($step !== null && !$this->claimCodeStep((int) $user['user_id'], $step)) {
            $step = null; // a code of a step this account already signed in with never passes again
        }
        if ($user === null || ($step === null && $backupCodes === null)) {
            $this->db->insert('ip_checks', ['ip' => Antispam::hash($ip), 'type' => 'login', 'checked_at' => date('Y-m-d H:i:s')]);
            if ($user !== null) {
                // wrong codes are counted per account, not only per IP address: whoever knows the password must not try codes from many addresses
                $this->countError($user);
                $this->countDeviceFailure($user);
            }

            return t('The code is not correct.');
        }
        $noAccess = $targetSite !== null
            ? (Sites::allows($this->db, $user, $targetSite) ? null : t('You have no access to this site.'))
            : self::noAccessHere($this->db, $user);
        if ($noAccess !== null) {
            $this->session->remove('pending_user');

            return $noAccess;
        }
        $this->recordSignIn((int) $user['user_id']);
        if ($backupCodes !== null) {
            $this->db->update('users', ['totp_backup_codes' => $backupCodes], ['user_id' => $user['user_id']]);
        }
        $remember = !empty($pending['remember']);
        $this->session->remove('pending_user');
        if ($targetSite !== null) {
            // centralized sign-in for another site: leave no session and no remember cookie on the primary website
            $this->centralAuth = ['user_id' => (int) $user['user_id'], 'remember' => $remember ? $this->makeRememberGrant($user) : null, 'proof_kind' => $step === null ? 'backup' : 'code'];

            return null;
        }
        $this->session->regenerate();
        $kind = $step === null ? 'backup' : 'code';
        $this->startSignIn((int) $user['user_id'], (string) $user['password'], $remember, $kind);
        $this->recordProof($kind, (int) $user['user_id']);

        return null;
    }

    /**
     * Claims the step of a code from the app: true when the account has not signed in with this step or a later one. The
     * check and the record are one UPDATE, so two sign-ins with the same code at the same moment cannot both pass.
     */
    private function claimCodeStep(int $userId, int $step): bool
    {
        return $this->db->run('UPDATE {users} SET totp_last_step = ? WHERE user_id = ? AND (totp_last_step IS NULL OR totp_last_step < ?)', [$step, $userId, $step])->rowCount() === 1;
    }

    /** Does the account waiting for the second step have registered passkeys (optionally matching $rpId)? */
    public function isAwaitingKey(?string $rpId = null): bool
    {
        if (!$this->isAwaitingCode()) {
            return false;
        }
        $keys = $this->accountKeys((int) $this->session->get('pending_user')['user_id']);
        if ($rpId === null || $rpId === '') {
            return $keys !== [];
        }

        return array_filter($keys, static fn (array $k): bool => $k['rp_id'] === '' || $k['rp_id'] === $rpId) !== [];
    }

    /** Does the account waiting for the second step have a passkey registered for $host (e.g. a legacy local passkey on a non-primary site)? */
    public function awaitingKeysForHost(string $host): bool
    {
        return $this->isAwaitingCode() && $this->localKeys((int) $this->session->get('pending_user')['user_id'], $host) !== [];
    }

    /** Does the account waiting for the second step have an authenticator app (else it has passkeys alone)? */
    public function awaitingApp(?int $forSiteId = null): bool
    {
        $pending = $this->isAwaitingCode() ? $this->session->get('pending_user') : null;
        $targetSite = $forSiteId ?? (isset($pending['for_site']) && is_int($pending['for_site']) ? $pending['for_site'] : null);
        $user = $pending !== null ? $this->db->one('SELECT * FROM {users} WHERE user_id = ?', [(int) $pending['user_id']]) : null;

        return $user !== null && (string) $user['totp_secret'] !== '' && !$this->passkeyOnly($user, $targetSite);
    }

    /** @return list<array<string, mixed>> passkeys of the account */
    public function accountKeys(int $idu): array
    {
        return $this->db->all('SELECT * FROM {user_passkeys} WHERE user_id = ? ORDER BY passkey_id', [$idu]);
    }

    /**
     * The passkeys registered for THIS site's host ($host or site_url). Used for local WebAuthn assertions on this origin.
     *
     * @return list<array<string, mixed>>
     */
    public function localKeys(int $idu, ?string $host = null): array
    {
        $rpId = $host !== null && $host !== '' ? strtolower($host) : Passkey::rpId($this->settings()->get('site_url'));

        return $rpId === '' ? [] : $this->db->all('SELECT * FROM {user_passkeys} WHERE user_id = ? AND rp_id = ? ORDER BY passkey_id', [$idu, $rpId]);
    }

    /**
     * Multisite: the passkeys registered on the primary website (site 1's primary host), which work across all sites of
     * the owner via centralized sign-in and remote proof.
     *
     * @return list<array<string, mixed>>
     */
    public function primaryKeys(int $idu): array
    {
        $primary = Sites::primaryLoginHost($this->db);

        return $primary === null ? [] : $this->db->all('SELECT * FROM {user_passkeys} WHERE user_id = ? AND rp_id = ? ORDER BY passkey_id', [$idu, $primary]);
    }

    /**
     * The passkeys that work for this account on this site (or on $forSiteId in multisite): without multisite only the
     * keys of this site's host; with multisite the keys of the primary website (valid across all sites) plus any legacy
     * keys still registered on that site's own host.
     *
     * @return list<array<string, mixed>>
     */
    public function workingKeys(int $idu, ?int $forSiteId = null): array
    {
        $local = Passkey::rpId($this->settingsFor($forSiteId)->get('site_url'));
        $primary = Sites::enabled() ? Sites::primaryLoginHost($this->db) : null;
        $hosts = array_values(array_unique(array_filter([$local, $primary], static fn (?string $h): bool => $h !== null && $h !== '')));
        if ($hosts === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($hosts), '?'));

        return $this->db->all('SELECT * FROM {user_passkeys} WHERE user_id = ? AND rp_id IN (' . $placeholders . ') ORDER BY passkey_id', [$idu, ...$hosts]);
    }

    /**
     * Sign-in with a passkey, part 1: a challenge for the device. After the password it lists the account's keys; on the
     * first step it lists none, so the device offers the keys it keeps for the site and nothing tells which accounts exist.
     *
     * @return array<string, mixed>|null options for navigator.credentials.get(), null = nothing to wait for
     */
    public function keyChallenge(string $siteUrl): ?array
    {
        $pending = $this->isAwaitingCode();
        $rpId = Passkey::rpId($siteUrl);
        if ($pending && !$this->isAwaitingKey($rpId)) {
            return null;
        }
        $challenge = Passkey::challenge();
        $this->session->set('passkey_challenge', $challenge);
        $keys = $pending ? array_map(
            static fn (array $k): string => (string) $k['credential_id'],
            array_values(array_filter(
                $this->accountKeys((int) $this->session->get('pending_user')['user_id']),
                static fn (array $k): bool => $k['rp_id'] === '' || $k['rp_id'] === $rpId,
            )),
        ) : [];

        return Passkey::signInOptions($challenge, $rpId, $keys, $pending ? 'preferred' : 'required');
    }

    /**
     * Sign-in with a passkey, part 2: verifying the signature. After the password it is the second step and must be a key of
     * that account; on the first step the key alone signs in, so the device must have checked its owner (PIN, fingerprint).
     * A failure counts the same as a wrong code. $remember is the tick of the first step (after the password it came then).
     *
     * @param array<string, mixed> $response
     * @return string|null error text, null = signed in
     */
    public function verifyKey(array $response, string $siteUrl, string $ip, bool $remember = false, ?int $forSiteId = null): ?string
    {
        $attempts = (int) $this->db->value("SELECT COUNT(*) FROM {ip_checks} WHERE type = 'login' AND target = 0 AND ip = ? AND checked_at > NOW() - INTERVAL 15 MINUTE", [Antispam::hash($ip)]);
        if ($attempts >= 10) {
            return t('Too many attempts. Try again in 15 minutes.');
        }
        $challenge = (string) $this->session->get('passkey_challenge', '');
        $this->session->remove('passkey_challenge'); // the challenge is valid for one attempt
        $pending = $this->isAwaitingCode() ? $this->session->get('pending_user') : null;
        $targetSite = $forSiteId ?? (isset($pending['for_site']) && is_int($pending['for_site']) ? $pending['for_site'] : null);
        $key = $this->db->one('SELECT * FROM {user_passkeys} WHERE credential_hash = ?' . ($pending !== null ? ' AND user_id = ?' : ''),
            array_merge([hash('sha256', Passkey::fromB64((string) ($response['id'] ?? '')))], $pending !== null ? [(int) $pending['user_id']] : []));
        $userId = $pending !== null ? (int) $pending['user_id'] : (int) ($key['user_id'] ?? 0);
        $user = $userId === 0 ? null : $this->db->one('SELECT * FROM {users} WHERE user_id = ? AND blocked = FALSE AND operator_user_id IS NULL', [$userId]);
        // no lock check: a passkey assertion cannot be guessed, so it opens a locked account (as first step or as second factor);
        // everything else about it is still verified below, and wrong ones still count
        try {
            if ($key === null || $user === null) {
                throw new \RuntimeException($pending !== null ? 'This key does not belong to the account.' : 'This passkey is not registered on this site.');
            }
            $this->assertKey($key, $response, $challenge, $siteUrl, $pending === null, $pending === null ? ['discoverable' => 1] : []);
        } catch (\RuntimeException $e) {
            $this->db->insert('ip_checks', ['ip' => Antispam::hash($ip), 'type' => 'login', 'checked_at' => date('Y-m-d H:i:s')]);
            if ($user !== null) {
                $this->countError($user);
                $this->countDeviceFailure($user);
            }

            return t($e->getMessage());
        }
        $noAccess = $targetSite !== null
            ? (Sites::allows($this->db, $user, $targetSite) ? null : t('You have no access to this site.'))
            : self::noAccessHere($this->db, $user);
        if ($noAccess !== null) {
            $this->session->remove('pending_user');

            return $noAccess;
        }
        $this->recordSignIn((int) $user['user_id']);
        $rememberFinal = $pending !== null ? !empty($pending['remember']) : $remember;
        $this->session->remove('pending_user');
        if ($targetSite !== null) {
            // centralized sign-in for another site: leave no session and no remember cookie on the primary website
            $this->centralAuth = ['user_id' => (int) $user['user_id'], 'remember' => $rememberFinal ? $this->makeRememberGrant($user) : null, 'proof_kind' => 'passkey'];

            return null;
        }
        $this->session->regenerate();
        $this->startSignIn((int) $user['user_id'], (string) $user['password'], $rememberFinal, 'passkey');
        $this->recordProof('passkey', (int) $user['user_id']);

        return null;
    }

    /**
     * Verifies a passkey assertion of $key and records that the key was used: the signature counter, the time and the host (a
     * successful assertion proves the host the key works for, so user_passkeys.rp_id heals itself).
     *
     * @param array<string, mixed> $key row of user_passkeys
     * @param array<string, mixed> $response
     * @param array<string, mixed> $extra more columns of the key row to write (a key that signed in alone is kept on its device)
     * @throws \RuntimeException with the (untranslated) reason for the refusal
     */
    private function assertKey(array $key, array $response, string $challenge, string $siteUrl, bool $verified, array $extra = []): void
    {
        $counter = Passkey::verifySignIn($response, $challenge, Passkey::origin($siteUrl), Passkey::rpId($siteUrl), (string) $key['public_key'], (int) $key['sign_count'], $verified);
        $this->db->update('user_passkeys', ['sign_count' => $counter, 'used_at' => date('Y-m-d H:i:s'), 'rp_id' => Passkey::rpId($siteUrl)] + $extra, ['passkey_id' => $key['passkey_id']]);
    }

    /**
     * A completed sign-in (password alone, or password and the code or passkey): the last sign-in is what the check of
     * unused accounts counts from (Core\SecurityHygiene), so a password alone without the second step does not count.
     */
    private function recordSignIn(int $idu): void
    {
        // a link waiting to set a password (a reset, an invitation, one an administrator sent) is of no use to somebody who signed in
        $this->db->update('users', ['failed_logins' => 0, 'locked_until' => null, 'last_login_at' => date('Y-m-d H:i:s'), 'reset_token_hash' => '', 'reset_sent_at' => null], ['user_id' => $idu]);
    }

    /**
     * Completes sign-in from a claimed one-time handoff token (Core\Sites::claimHandoff): centralized login (any role
     * allowed on this site), site switcher or cross-owner operator handoff. Always checks blocked status, per-site
     * permissions (Sites::allowsHere), target-site passkey-only enforcement, and operator validity, and regenerates the
     * session ID against session fixation.
     */
    public function signInFromHandoff(int $userId, ?string $grant = null, ?string $proofKind = null, bool $requireAdmin = false, ?string $authFactor = null): bool
    {
        $user = $this->db->one('SELECT user_id, password, admin, sites_limited, passkey_only, operator_user_id FROM {users} WHERE user_id = ? AND blocked = FALSE', [$userId]);
        if ($user === null) {
            return false;
        }
        if ($requireAdmin && (int) $user['admin'] !== self::ADMIN) {
            return false;
        }
        if (!Sites::allowsHere($this->db, $user)) {
            return false;
        }
        $isOperator = ($user['operator_user_id'] ?? null) !== null;
        if ($isOperator && (int) $user['admin'] !== self::ADMIN) {
            return false;
        }
        $fingerprint = $isOperator ? Owners::operatorFingerprint($this->db, (int) $user['operator_user_id']) : null;
        if ($isOperator && $fingerprint === null) {
            return false;
        }
        $effectiveFactor = $proofKind ?? $authFactor;
        if (!$isOperator && $this->passkeyOnly($user) && !in_array($effectiveFactor, ['passkey', 'backup'], true)) {
            return false;
        }
        $this->session->regenerate();
        $this->recordSignIn($userId);
        $this->startSignIn($userId, (string) $user['password'], false, $isOperator ? 'handoff' : ($effectiveFactor ?? 'handoff'));
        if ($fingerprint !== null) {
            $this->session->set('operator_fp', $fingerprint); // checked on every request (sessionUser)
            // an operator's row has no password or passkey of its own: the handoff is the proof
            $this->recordProof('handoff', $userId);
        } else {
            if ($grant !== null) {
                $this->takeRemember($userId, $grant);
            }
            if ($proofKind !== null && in_array($proofKind, Sites::HANDOFF_PROOF_KINDS, true)) {
                $this->recordProof($proofKind, $userId);
            }
        }

        return true;
    }

    /** Authentication factor that opened or was verified in this session ('passkey' | 'backup' | 'code' | 'password' | 'remember' | 'handoff' | null). */
    public function sessionFactor(): ?string
    {
        if ($this->user() === null) {
            return null;
        }
        $factor = $this->session->get('auth_factor');

        return is_string($factor) && $factor !== '' ? $factor : null;
    }

    /** Whether this session carries a passkey or backup-code factor acceptable for a passkey-only target site. */
    public function hasPasskeyFactor(): bool
    {
        return $this->passkeyFactorKind() !== null;
    }

    /** Returns 'passkey' or 'backup' when this session carries an acceptable factor for passkey-only sites, else null. */
    public function passkeyFactorKind(): ?string
    {
        if ($this->hasFreshProof(['passkey', 'backup'])) {
            $kind = $this->session->get('proof')['kind'] ?? null;

            return in_array($kind, ['passkey', 'backup'], true) ? $kind : null;
        }
        $factor = $this->sessionFactor();

        return in_array($factor, ['passkey', 'backup'], true) ? $factor : null;
    }

    public function logout(): void
    {
        $userId = $this->id();
        $this->forget();
        Sites::revokeHandoffTokens($this->db, $userId);
        $this->session->destroy();
        $this->user = null;
    }

    /** @return array<string, mixed>|null */
    public function user(): ?array
    {
        if ($this->user === false) {
            $this->user = $this->sessionUser() ?? $this->restoreSignIn();
            if ($this->user !== null && !Sites::allowsHere($this->db, $this->user)) {
                $this->user = null; // roles per site: a person who may not work on this site is signed out here
            }
            ErrorReport::user((string) ($this->user['public_id'] ?? '')); // the local error log names who was signed in
        }

        return $this->user;
    }

    /** The account signed in by the PHP session, null when there is none or it has ended. @return array<string, mixed>|null */
    private function sessionUser(): ?array
    {
        // without a session cookie there is nobody who could be signed in - and no session is started for the check (the site stays cacheable)
        if (!isset($_COOKIE[Session::COOKIE])) {
            return null;
        }
        $id = $this->session->get('user_id');
        $user = is_int($id) ? $this->db->one('SELECT * FROM {users} WHERE user_id = ? AND blocked = FALSE', [$id]) : null;
        if ($user === null) {
            return null;
        }
        if (($user['operator_user_id'] ?? null) !== null) {
            // an operator's row lives only as long as the operator is an unblocked administrator of owner 1 AND keeps the password the
            // session was opened with: a new password of the operator ends it
            $fingerprint = Owners::operatorFingerprint($this->db, (int) $user['operator_user_id']);
            if ($fingerprint === null || !hash_equals($fingerprint, (string) $this->session->get('operator_fp', ''))) {
                return null;
            }
        }
        $hash = $this->session->get('fingerprint');
        $current = self::passwordHash((string) $user['password'], (int) ($user['session_epoch'] ?? 0));
        if ($hash === null) {
            $this->session->set('fingerprint', $current); // a sign-in from before this check existed
        } elseif (!hash_equals($current, (string) $hash)) {
            $this->session->remove('user_id'); // the password or the second factor has changed since the sign-in

            return null;
        }
        // 3.3.3 (N60): the idle and the absolute limit are checked here, not left to the session garbage collector;
        // tokens (MCP, OAuth) never come this way – signInAs() sets the user without a session
        $now = time();
        $loginAt = $this->session->get('login_at');
        $lastSeen = $this->session->get('last_seen');
        if (!is_int($loginAt) || !is_int($lastSeen)) {
            $this->session->set('login_at', $now); // a sign-in from before 3.3.3: its limits start now
        } elseif (!self::sessionValid($loginAt, $lastSeen, $now)) {
            foreach (['user_id', 'fingerprint', 'login_at', 'last_seen'] as $key) {
                $this->session->remove($key);
            }

            return null;
        }
        $this->session->set('last_seen', $now);

        return $user;
    }

    /** Sign-in without a session - for requests authenticated by a token (MCP). */
    public function signInAs(array $user): void
    {
        $this->user = $user;
        $this->modules = null;
    }

    /** @var array{name: string, access: string, tool_set: string, allowed_sites: list<int>|null}|null the Claude connection of this request (MCP, 2.2) */
    private ?array $connection = null;

    /**
     * The request comes through a Claude connection: its name goes to the change log, and a connection limited to drafts
     * or to reading never publishes, whatever the user's role (canPublish). $allowedSites restricts which sites the
     * connection may reach in multisite mode (null = all sites the user may use, [] = none).
     *
     * @param list<int>|null $allowedSites
     */
    public function useConnection(string $name, string $access, string $toolSet = 'all', ?array $allowedSites = null): void
    {
        $this->connection = [
            'name' => $name,
            'access' => isset(\Talea\Mcp\Catalog::CONNECTION_ACCESS[$access]) ? $access : 'read',
            'tool_set' => \Talea\Mcp\Catalog::toolSet($toolSet),
            'allowed_sites' => $allowedSites,
        ];
    }

    /** @return array{name: string, access: string, tool_set: string, allowed_sites: list<int>|null}|null */
    public function connection(): ?array
    {
        return $this->connection;
    }

    /** @return list<int>|null the site_ids this connection is restricted to (null = unrestricted) */
    public function connectionAllowedSites(): ?array
    {
        return $this->connection['allowed_sites'] ?? null;
    }

    /** Whether the active Claude connection is restricted to a chosen subset of sites. */
    public function isSiteRestricted(): bool
    {
        return $this->connection !== null && $this->connection['allowed_sites'] !== null;
    }

    public function id(): int
    {
        return (int) ($this->user()['user_id'] ?? 0);
    }

    public function isAdmin(): bool
    {
        return (int) ($this->user()['admin'] ?? -1) === self::ADMIN;
    }

    public function isEditor(): bool
    {
        return (int) ($this->user()['admin'] ?? -1) === self::EDITOR;
    }

    /**
     * The escape for a lockout (TALEA_PASSKEY_ONLY_OFF, as an environment variable or define() in config.php, guarded with defined() as the file is read more than once): passkey-only sign-in is off and
     * an administrator who has neither the app nor backup codes any more signs in with the password alone (escapeSignIn).
     */
    public static function passkeyOnlyOff(): bool
    {
        return Config::flag('PASSKEY_ONLY_OFF', false) || (defined('TALEA_PASSKEY_ONLY_OFF') && (bool) constant('TALEA_PASSKEY_ONLY_OFF'));
    }

    /**
     * The account signs in only with a passkey (or password plus passkey / backup code): the account chose it (users.passkey_only) or the
     * target site ($forSiteId, or current site when null) asks it of every account (setting passkey_only) – and it has a working passkey,
     * so nobody is locked out.
     *
     * @param array<string, mixed> $user
     */
    public function passkeyOnly(array $user, ?int $forSiteId = null): bool
    {
        return !self::passkeyOnlyOff()
            && (!empty($user['passkey_only']) || $this->settingsFor($forSiteId)->get('passkey_only') === '1')
            && $this->workingKeys((int) $user['user_id'], $forSiteId) !== [];
    }

    /** While the escape is on: an administrator with no app and no backup codes left is let in with the password alone. @param array<string, mixed> $user */
    private function escapeSignIn(array $user): bool
    {
        return self::passkeyOnlyOff() && (int) $user['admin'] === self::ADMIN && (string) $user['totp_secret'] === '' && (array) json_decode((string) $user['totp_backup_codes'], true) === [];
    }

    /** Two-factor sign-in is on: an authenticator app (TOTP) or at least one passkey – a passkey is a second factor of its own. @param array<string, mixed> $user */
    public function hasTwoStep(array $user): bool
    {
        return (string) ($user['totp_secret'] ?? '') !== '' || (int) $this->db->value('SELECT COUNT(*) FROM {user_passkeys} WHERE user_id = ?', [$user['user_id']]) > 0;
    }

    /** The site requires two-factor sign-in and this user does not have it yet (can only go to "My account" to turn it on). */
    public function isMissingRequired2fa(Settings $siteSettings): bool
    {
        $required = $siteSettings->get('require_2fa');
        $user = $this->user();

        return $user !== null && ($required === 'everyone' || ($required === 'admins' && $this->isAdmin())) && !$this->hasTwoStep($user);
    }

    public function canPublish(): bool
    {
        return ($this->isAdmin() || $this->isEditor()) && ($this->connection['access'] ?? 'full') === 'full';
    }

    /**
     * A Claude connection limited to drafts (2.2): besides drafts it may save what a person still has to apply (3.2) – a
     * hidden collection item, a proposed exception to the opening hours, a triage suggestion, a notebook note.
     */
    public function draftsOnly(): bool
    {
        return ($this->connection['access'] ?? 'full') === 'drafts';
    }

    /**
     * Can insert or change code that runs on the site (the Custom HTML element, head code): an administrator, and through a Claude
     * connection only one with full access – a connection limited to drafts must not reach the administrator's browser through a preview.
     */
    public function canWriteCode(): bool
    {
        return $this->isAdmin() && !Demo::active() && ($this->connection['access'] ?? 'full') === 'full';
    }

    /** Does the signed-in user have access to the module? Admin always; others according to tl_user_permissions. */
    public function hasModule(string $ident, bool $forEveryone = false): bool
    {
        if ($this->user() === null) {
            return false;
        }
        if ($this->isAdmin() || $forEveryone) {
            return true;
        }
        $this->modules ??= array_column(
            $this->db->all('SELECT module FROM {user_permissions} WHERE user_id = ?', [$this->id()]),
            'module',
        );

        return in_array($ident, $this->modules, true);
    }

    /**
     * Can the signed-in user edit this news item? The same rules as in the administration: the News module, an author only their own,
     * and a published news item only someone who can publish.
     *
     * @param array<string, mixed> $newsItem row of tl_news
     */
    public function canEditArticle(array $newsItem): bool
    {
        if (!$this->hasModule('news')) {
            return false;
        }
        $authors = $this->managedAuthors();

        return ($authors === null || in_array((int) $newsItem['author_id'], $authors, true)) && (empty($newsItem['visible']) || $this->canPublish());
    }

    /**
     * Part of the WHERE condition (starts with „ AND“, or is empty) that limits the news list to what the signed-in user can see:
     * an author only their own news items, an editor and an administrator all of them.
     */
    public function articleScope(string $alias = ''): string
    {
        $authors = $this->managedAuthors();

        return $authors === null ? '' : ' AND ' . $alias . 'author_id IN (' . implode(',', array_map(intval(...), $authors)) . ')';
    }

    /*
     * What a list may show: list_pages, list_news, list_collection_items and the translation overview (Core\Translations, admin
     * and translation_status) take their conditions from here, so the rules cannot drift apart. Each is part of a WHERE
     * condition: it starts with " AND", or is empty.
     */

    /** Pages: without the Pages section only the published ones – the user can link to those, drafts stay unseen. */
    public function pageListScope(string $alias = ''): string
    {
        return $this->hasModule('pages') ? '' : ' AND ' . $alias . 'visible = TRUE';
    }

    /** News: an author only their own (articleScope), and without the News section only what visitors see. */
    public function newsListScope(string $alias = ''): string
    {
        return $this->articleScope($alias) . ($this->hasModule('news') ? '' : ' AND ' . $alias . 'visible = TRUE AND ' . $alias . 'published_at <= NOW()');
    }

    /** Collection items: without the Collections section only the items shown on the site. */
    public function collectionItemListScope(string $alias = ''): string
    {
        return $this->hasModule('collections') ? '' : ' AND ' . $alias . 'visible = TRUE';
    }

    /**
     * IDs of authors whose news items the user can manage: an author only themselves, an editor and an administrator all (null = no limit).
     *
     * @return list<int>|null
     */
    public function managedAuthors(): ?array
    {
        return $this->isAdmin() || $this->isEditor() ? null : [$this->id()];
    }
}
