<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * The proof of identity of a signed-in person (#332), a part of Auth: the password asked again, the proof recorded in the session by
 * a credential sign-in or a passkey confirmation, and the two checks that sensitive steps use. It reads Auth's own members
 * (user(), session, db, countError()) and exists only to keep Auth readable.
 */
trait AuthProof
{
    /** Shown when confirming with the password is locked; the person stays signed in. */
    public const string CONFIRM_LOCKED = 'Too many wrong passwords: confirming is locked for 15 minutes. You stay signed in.';

    /**
     * Confirms the signed-in person's current password for a sensitive step (3.3.3, N56). A wrong one counts like a wrong
     * sign-in: ten in a row lock the account for 15 minutes, while the person stays signed in. A locked account is not
     * checked at all, so the right password is refused too – unless the browser is a known device of the account (lockedFor), so
     * that strangers typing wrong passwords at the sign-in page cannot lock the signed-in person out of their confirmations. The password is taken as typed (N61).
     *
     * @param string $wrong the (untranslated) text for a wrong password
     * @return string|null null = confirmed, else the untranslated English reason
     */
    public function confirmPassword(string $typed, string $wrong = 'The current password is not correct.'): ?string
    {
        $user = $this->user();
        if ($user === null) {
            return $wrong;
        }
        if ($this->lockedFor($user)) {
            return self::CONFIRM_LOCKED;
        }
        if (self::matchingPassword($typed, (string) $user['password']) === null) {
            $this->countError($user);
            $this->countDeviceFailure($user);

            return $wrong;
        }
        // "ten in a row": a right password ends the series
        $this->db->update('users', ['failed_logins' => 0], ['user_id' => $user['user_id']]);
        $this->user['failed_logins'] = 0;

        return null;
    }

    /** How long a proof of identity in the session counts for a sensitive change (seconds). */
    public const int FRESH_SECONDS = 600;

    /** Proof kinds a person who signed in with a credential recently has: any of them counts for a change to other people or the site. */
    private const array PROOF_KINDS = ['password', 'code', 'backup', 'passkey', 'handoff'];

    /**
     * Is $proof (the session's record: ['at' => unix time, 'kind' => ...]) of one of $kinds and younger than FRESH_SECONDS at $now?
     *
     * @param list<string> $kinds
     */
    public static function freshProof(mixed $proof, array $kinds, int $now): bool
    {
        return is_array($proof) && isset($proof['at'], $proof['kind']) && is_int($proof['at']) && is_string($proof['kind'])
            && in_array($proof['kind'], $kinds, true) && $now - $proof['at'] < self::FRESH_SECONDS;
    }

    /**
     * The session remembers that the person proved who they are: a sign-in with a credential (password, app code, backup code,
     * passkey) or a passkey/backup code typed for a confirmation. "Stay signed in" and a typed password confirmation record nothing.
     */
    private function recordProof(string $kind, int $idu): void
    {
        $this->session->set('proof', ['at' => time(), 'kind' => $kind, 'user' => $idu]);
        if (in_array($kind, ['passkey', 'backup'], true)) {
            $this->session->set('auth_factor', $kind);
        }
    }

    /**
     * How many seconds the proof of this session still counts for Auth::requireFresh (0 = none: the next sensitive change asks). The forms
     * that ask in a dialog (views/admin/reauth_dialog) read it, so a person who signed in a minute ago is not asked at all.
     */
    public function freshSeconds(): int
    {
        $user = $this->user();
        $kinds = $user !== null && $this->passkeyOnly($user) ? ['passkey', 'backup', 'handoff'] : self::PROOF_KINDS;

        return $this->hasFreshProof($kinds) ? max(0, self::FRESH_SECONDS - (time() - (int) $this->session->get('proof')['at'])) : 0;
    }

    /** Seconds left on a passkey or backup-code proof for confirmOwn() (0 = none; a password sign-in never counts). */
    public function ownFreshSeconds(): int
    {
        return $this->hasFreshProof(['passkey', 'backup']) ? max(0, self::FRESH_SECONDS - (time() - (int) $this->session->get('proof')['at'])) : 0;
    }

    /** The signed-in person has a proof of one of $kinds younger than FRESH_SECONDS. @param list<string> $kinds */
    private function hasFreshProof(array $kinds): bool
    {
        $user = $this->user();
        $proof = $this->session->get('proof');

        return $user !== null && is_array($proof) && ($proof['user'] ?? 0) === (int) $user['user_id'] && self::freshProof($proof, $kinds, time());
    }

    /**
     * A sensitive change to other people or to the site (another person's password, e-mail or two-factor reset, a new administrator,
     * every section, weaker sign-in rules): a credential sign-in in the last ten minutes, a passkey confirmation (admin.php?action=proof)
     * or the person's own password typed now (confirmPassword).
     *
     * @return string|null null = proven, else the untranslated reason
     */
    public function requireFresh(Request $request): ?string
    {
        $refusal = $this->freshRefusal($request);
        if ($refusal !== null) {
            $this->noteRefusal($request, $refusal);
        }

        return $refusal;
    }

    /** What requireFresh decides: null = proven, else the untranslated reason. */
    private function freshRefusal(Request $request): ?string
    {
        $user = $this->user();
        if ($user !== null && $this->passkeyOnly($user)) {
            // a passkey-only account never proves itself with the password: a passkey, a backup code, or the operator's handoff
            return $this->hasFreshProof(['passkey', 'backup', 'handoff']) ? null : $this->confirmBackupOrAsk($request);
        }
        if ($this->hasFreshProof(self::PROOF_KINDS)) {
            return null;
        }
        $typed = $request->postRaw('current_password');

        return $typed === '' ? 'Confirm the change with your password or your passkey.' : $this->confirmPassword($typed);
    }

    private string $refusedItem = '';

    /** How long the page that follows a refusal still opens the confirmation dialog again (seconds). */
    private const int REFUSAL_SECONDS = 120;

    /**
     * Remembers that a form was refused for want of a proof and which dialog of the form asked for it (the hidden field reauth_dialog of
     * views/admin/reauth_dialog), so the page that shows the form again opens that dialog with the reason instead of leaving the person
     * with a message and no field. It only tells the page what to show: the proof itself is still decided by requireFresh.
     */
    private function noteRefusal(Request $request, string $reason): void
    {
        if ($request->post('reauth_dialog') !== '') {
            // the file a restore names is remembered with it: the dialog that opens again confirms that file and no other (views/admin/reauth_dialog, "carry")
            $this->session->set('proof_refusal', ['at' => time(), 'dialog' => $request->post('reauth_dialog'), 'action' => $request->get('action'), 'reason' => $reason, 'item' => $request->post('file')]);
        }
    }

    /**
     * The reason the last refusal gave for the dialog $id (once, and only on the page that follows it): null = none. A dialog that belongs
     * to one action of its form names it, so another button of the same form (restoring a backup next to the settings) does not open it.
     *
     * @return string|null the untranslated reason
     */
    public function refusalFor(string $id, string $action = ''): ?string
    {
        $refusal = $this->session->get('proof_refusal');
        if (!is_array($refusal) || ($refusal['dialog'] ?? '') !== $id || ($action !== '' && ($refusal['action'] ?? '') !== $action)) {
            return null;
        }
        $this->session->set('proof_refusal', null);
        $this->refusedItem = (string) ($refusal['item'] ?? '');

        return time() - (int) ($refusal['at'] ?? 0) < self::REFUSAL_SECONDS ? (string) ($refusal['reason'] ?? '') : null;
    }

    /**
     * Called at the start of every admin request: a remembered refusal belongs to the page that answers it, never to a later one. The first
     * page request after it may show it (and then uses it up); the next request, whatever page it is, forgets it. A POST does not count
     * (a form that answers its own send shows the reason itself and uses it up the same way), and neither does a background fetch of a
     * script (token, counts, status: the browser says `Sec-Fetch-Dest: empty` or the like); a client that sends no such header counts as a page.
     */
    public function ageRefusal(Request $request): void
    {
        $destination = strtolower((string) ($request->serverValues()['HTTP_SEC_FETCH_DEST'] ?? ''));
        // Never start a session on POST (including cross-site handoff POSTs where SameSite=Lax omits the session cookie)
        // or when no session cookie is present; otherwise PHP would emit Set-Cookie: talea=<new> and overwrite an active login.
        if ($request->isPost() || !isset($_COOKIE[Session::COOKIE]) || ($destination !== '' && !in_array($destination, ['document', 'iframe', 'frame'], true))) {
            return;
        }
        $refusal = $this->session->get('proof_refusal');
        if (!is_array($refusal)) {
            return;
        }
        $this->session->set('proof_refusal', ($refusal['armed'] ?? false) === true ? null : $refusal + ['armed' => true]);
    }

    /** The file the refusal that refusalFor() just handed out was about ('' = none): what the dialog that opens again has to confirm. */
    public function refusalItem(): string
    {
        return $this->refusedItem;
    }

    /**
     * A change to the person's own lasting access (a Claude connection, a passkey, two-factor sign-in): a passkey or backup code confirmed
     * in the last ten minutes, or the password typed now. A sign-in with the password alone does not count: the password is asked every
     * time. A passkey-only account is never asked for the password: a passkey or a backup code.
     *
     * @return string|null null = proven, else the untranslated reason
     */
    public function confirmOwn(Request $request): ?string
    {
        if ($this->hasFreshProof(['passkey', 'backup'])) {
            return null;
        }
        $user = $this->user();
        if ($user !== null && $this->passkeyOnly($user)) {
            return $this->confirmBackupOrAsk($request);
        }
        $typed = $request->postRaw('current_password');

        return $typed === '' ? 'The current password is not correct.' : $this->confirmPassword($typed);
    }

    /**
     * Ensures the signed-in session carries a passkey or backup-code factor for a passkey-only target site: accepts an
     * existing passkey/backup session factor, a fresh passkey/backup proof, or a valid backup_code submitted now.
     *
     * @return string|null null = satisfied, else untranslated error reason
     */
    public function confirmPasskeyOrBackup(Request $request): ?string
    {
        if ($this->hasPasskeyFactor()) {
            return null;
        }

        return $this->confirmBackupOrAsk($request);
    }

    /** A passkey-only account without a fresh proof: the backup code it typed, else the request to confirm. @return string|null null = confirmed */
    private function confirmBackupOrAsk(Request $request): ?string
    {
        $code = $request->post('backup_code');

        return $code === '' ? 'Confirm with your passkey or a backup code.' : $this->confirmBackupCode($code);
    }

    /** A backup code typed to confirm a step: spent when it is right, counted like a wrong sign-in when it is not. @return string|null null = confirmed */
    private function confirmBackupCode(string $code): ?string
    {
        $user = $this->user();
        if ($user === null) {
            return 'The backup code is not correct.';
        }
        if ($this->lockedFor($user)) {
            return self::CONFIRM_LOCKED;
        }
        $left = Totp::useBackupCode($user['totp_backup_codes'], $code);
        if ($left === null) {
            $this->countError($user);
            $this->countDeviceFailure($user);

            return 'The backup code is not correct.';
        }
        $this->db->update('users', ['totp_backup_codes' => $left], ['user_id' => $user['user_id']]);
        $this->user['totp_backup_codes'] = $left;
        $this->recordProof('backup', (int) $user['user_id']);

        return null;
    }

    /**
     * "Confirm with your passkey", part 1: a challenge for a key registered on THIS site's host (the device must check its owner).
     *
     * @return array<string, mixed>|null options for navigator.credentials.get(), null = the account has no local passkey
     */
    public function proofChallenge(string $siteUrl): ?array
    {
        $user = $this->user();
        $keys = $user === null ? [] : $this->localKeys((int) $user['user_id'], Passkey::rpId($siteUrl));
        if ($keys === []) {
            return null;
        }
        $challenge = Passkey::challenge();
        $this->session->set('proof_challenge', $challenge);

        return Passkey::signInOptions($challenge, Passkey::rpId($siteUrl), array_map(static fn (array $k): string => (string) $k['credential_id'], $keys), 'required');
    }

    /**
     * "Confirm with your passkey", part 2: the signature of a key of the signed-in account, made by a device that checked its owner.
     * A wrong one counts like a wrong password; the lock does not stop it, as a signature cannot be guessed. Success is a proof of kind passkey in the session.
     *
     * @param array<string, mixed> $response
     * @return string|null null = confirmed, else the untranslated reason
     */
    public function verifyProof(array $response, string $siteUrl): ?string
    {
        $user = $this->user();
        $challenge = (string) $this->session->get('proof_challenge', '');
        $this->session->remove('proof_challenge'); // valid for one attempt
        if ($user === null) {
            return 'The sign-in has expired, please start again.';
        }
        $key = $this->db->one('SELECT * FROM {user_passkeys} WHERE credential_hash = ? AND user_id = ?', [hash('sha256', Passkey::fromB64((string) ($response['id'] ?? ''))), $user['user_id']]);
        try {
            if ($key === null) {
                throw new \RuntimeException('This key does not belong to the account.');
            }
            $this->assertKey($key, $response, $challenge, $siteUrl, true);
        } catch (\RuntimeException $e) {
            $this->countError($user);
            $this->countDeviceFailure($user);

            return $e->getMessage();
        }
        $this->recordProof('passkey', (int) $user['user_id']);

        return null;
    }

    /**
     * Records a passkey proof received from the primary website's central proof flow: only accepted when the SAME user is
     * currently signed in on this site and allowed here (never signs anyone in or switches accounts).
     */
    public function recordRemoteProof(string $kind, int $userId): bool
    {
        $current = $this->user();
        if ($current === null || (int) $current['user_id'] !== $userId || !Sites::allowsHere($this->db, $current)) {
            return false;
        }
        if (!in_array($kind, ['passkey', 'backup'], true)) {
            return false;
        }
        $this->recordProof($kind, $userId);

        return true;
    }

    /**
     * Primary website: issues a WebAuthn proof challenge for $userId (signed broker request from a non-primary site),
     * without requiring or creating a login session on the primary website.
     *
     * @return array<string, mixed>|null
     */
    public function remoteProofChallenge(int $userId, string $siteUrl): ?array
    {
        $keys = $this->localKeys($userId, Passkey::rpId($siteUrl));
        if ($keys === []) {
            return null;
        }
        $challenge = Passkey::challenge();
        $this->session->set('remote_proof_challenge', ['challenge' => $challenge, 'user_id' => $userId, 'time' => time()]);

        return Passkey::signInOptions($challenge, Passkey::rpId($siteUrl), array_map(static fn (array $k): string => (string) $k['credential_id'], $keys), 'required');
    }

    /**
     * Primary website: verifies a WebAuthn passkey assertion for $expectedUserId (UV required) without creating a login
     * session on the primary website.
     *
     * @param array<string, mixed> $response
     * @return string|null null = verified, else untranslated error message
     */
    public function verifyRemoteProof(int $expectedUserId, array $response, string $siteUrl, string $ip): ?string
    {
        $attempts = (int) $this->db->value("SELECT COUNT(*) FROM {ip_checks} WHERE type = 'login' AND target = 0 AND ip = ? AND checked_at > NOW() - INTERVAL 15 MINUTE", [Antispam::hash($ip)]);
        if ($attempts >= 10) {
            return 'Too many attempts. Try again in 15 minutes.';
        }
        $stored = $this->session->get('remote_proof_challenge');
        $this->session->remove('remote_proof_challenge');
        if (!is_array($stored) || (int) ($stored['user_id'] ?? 0) !== $expectedUserId || time() - (int) ($stored['time'] ?? 0) > 300) {
            return 'The response does not belong to this attempt. Please try again.';
        }
        $user = $this->db->one('SELECT * FROM {users} WHERE user_id = ? AND blocked = FALSE AND operator_user_id IS NULL', [$expectedUserId]);
        $key = $user === null ? null : $this->db->one('SELECT * FROM {user_passkeys} WHERE credential_hash = ? AND user_id = ?', [hash('sha256', Passkey::fromB64((string) ($response['id'] ?? ''))), $expectedUserId]);
        try {
            if ($key === null || $user === null) {
                throw new \RuntimeException('This key does not belong to the account.');
            }
            $this->assertKey($key, $response, (string) $stored['challenge'], $siteUrl, true);
        } catch (\RuntimeException $e) {
            $this->db->insert('ip_checks', ['ip' => Antispam::hash($ip), 'type' => 'login', 'checked_at' => date('Y-m-d H:i:s')]);
            if ($user !== null) {
                $this->countError($user);
                $this->countDeviceFailure($user);
            }

            return $e->getMessage();
        }

        return null;
    }
}
