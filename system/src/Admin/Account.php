<?php

declare(strict_types=1);

namespace Talea\Admin;

use Talea\Core\Passkey;
use Talea\Core\Response;
use Talea\Core\Extensions;
use Talea\Core\Totp;

/**
 * My account: own name and e-mail, password change, two-factor sign-in. Available to every signed-in user.
 */
final class Account
{
    /** How long a new personal token is valid, in days (0 = no expiry); the default is a year (2.8). */
    public const array TOKEN_LIFETIMES = [30, 90, 365, 0];

    /** The screens of My account in its sidebar (?tab=): tab => label; 'claude' only while the Claude connection is on. */
    public const array TABS = ['details' => 'My details', 'password' => 'Password', 'sign-in' => 'Two-factor sign-in', 'claude' => 'AI connections'];

    /** The screen a form belongs to: a POST answers (and redirects) there, whatever the address said. */
    private const array OP_TABS = [
        'profile' => 'details', 'password' => 'password', 'remember_end' => 'password',
        'token_new' => 'claude', 'token_delete' => 'claude', 'tool_set' => 'claude', 'connection_sites' => 'claude', 'app_disconnect' => 'claude',
        'totp_start' => 'sign-in', 'totp_confirm' => 'sign-in', 'totp_off' => 'sign-in', 'passkey_delete' => 'sign-in', 'passkey_only' => 'sign-in', 'passkey_primary_start' => 'sign-in', 'backup_codes_new' => 'sign-in',
    ];

    public function __construct(private readonly Kernel $kernel)
    {
    }

    public function handle(): Response
    {
        $app = $this->kernel->app;
        $r = $app->request;
        $db = $app->db();
        $user = $app->auth()->user();
        // backup codes made by the first passkey wait in the session for the page that follows its reload (key())
        $data = ['backupCodes' => (array) $app->session->get('backup_codes_new', []), 'newSecret' => '', 'newToken' => ''];
        if ($data['backupCodes'] !== [] && !$r->isPost()) {
            $app->session->remove('backup_codes_new');
        }
        $op = $r->isPost() ? ($db->internalId('api_tokens', $r->post('delete_token')) > 0 ? 'token_delete' : ($r->post('disconnect_client') !== '' ? 'app_disconnect' : ($r->post('tool_set_switch') !== '' ? 'tool_set' : $r->post('op')))) : '';
        $tab = $this->tab(self::OP_TABS[$op] ?? $r->get('tab'));

        if ($r->isPost() && (($user['operator_user_id'] ?? null) !== null || $app->auth()->connection() !== null)) {
            // the row that stands for an operator has no password, e-mail, second factor or token of its own to change (Core\Owners)
            $app->session->flash('error', 'This account belongs to the operator of the installation and cannot be changed here.');

            return Response::redirect($app->url('admin.php?action=account&tab=' . $tab));
        }
        if ($r->isPost()) {
            $message = null;
            switch ($op) {
                case 'profile':
                    if ($r->post('email') !== '' && filter_var($r->post('email'), FILTER_VALIDATE_EMAIL) === false) {
                        $message = ['error', 'The e-mail address is not valid.'];
                        break;
                    }
                    $email = mb_substr($r->post('email'), 0, 190);
                    $emailChanged = $email !== (string) $user['email'];
                    // the e-mail is where a password reset goes: changing it needs the current password, like a new password
                    // does – a stolen session alone must not take the account over (3.3.3, N56)
                    if ($emailChanged && ($refusal = $this->refusal($app->auth()->confirmOwn($r), 'Enter your current password to change the e-mail address. Nothing was saved.')) !== null) {
                        $message = ['error', $refusal];
                        break;
                    }
                    // asked after the password: a stolen session alone does not find out which addresses have an account
                    if (\Talea\Core\Auth::emailTaken($db, $email, (int) $user['user_id'], (string) $user['email'])) {
                        $message = ['error', 'Another account already uses this e-mail address. Nothing was saved.'];
                        break;
                    }
                    $postedLanguage = $r->post('language');
                    $currentLanguage = (string) ($user['language'] ?? '');
                    $siteAdminLanguage = \Talea\Core\Language::adminCode(null, $app->settings());
                    // admin language: keep '' when an account without an own choice saves without deviating from the
                    // effective site admin language (including non-admin site languages that fall back to 'en'), so it
                    // keeps following site language changes; store deliberate choices (also the fallback language
                    // explicitly, since '' would follow the site) and preserve existing explicit choices
                    $nextLanguage = match (true) {
                        !isset(\Talea\Core\Language::ADMIN_LANGUAGES[$postedLanguage]) => $currentLanguage,
                        $currentLanguage === '' && $postedLanguage === $siteAdminLanguage => '',
                        default => $postedLanguage,
                    };
                    $postedRegister = $r->post('register');
                    $currentRegister = (string) ($user['register'] ?? '');
                    $siteRegister = \Talea\Core\Language::normalizeRegister($app->settings()->get('german_register'));
                    // form of address in the German administration: keep '' when an account without an own choice saves
                    // without deviating from the site's register, so it keeps following the site; store deliberate choices
                    // and keep existing explicit choices (also when the selector was hidden on a non-German admin)
                    $nextRegister = match (true) {
                        !in_array($postedRegister, \Talea\Core\Language::REGISTERS, true) => $currentRegister,
                        $currentRegister === '' && $postedRegister === $siteRegister => '',
                        default => $postedRegister,
                    };
                    $db->update('users', ['name' => mb_substr($r->post('name'), 0, 100), 'email' => $email, 'url' => mb_substr($r->post('url'), 0, 255), 'position' => mb_substr($r->post('position'), 0, 100), 'photo' => mb_substr($r->post('photo'), 0, 255), 'bio' => mb_substr($r->post('bio'), 0, 1200),
                        'language' => $nextLanguage,
                        'register' => $nextRegister], ['user_id' => $user['user_id']]);
                    if ($emailChanged) {
                        PasswordReset::clearLink($db, (int) $user['user_id']); // a link sent to the old address (an invitation to a wrong one) must not outlive it
                        ChangeLog::write($app, 'account', 'email_change');
                        $this->noticeOfNewEmail($user, $email);
                    }
                    $message = ['ok', 'Details saved.'];
                    break;
                case 'password':
                    $newItems = (string) ($_POST['new_password'] ?? '');
                    $refusal = $app->auth()->confirmOwn($r);
                    $message = match (true) {
                        $refusal !== null => ['error', $refusal],
                        mb_strlen($newItems) < 10 => ['error', 'The new password must be at least 10 characters long.'],
                        $newItems !== (string) ($_POST['new_password_again'] ?? '') => ['error', 'The new passwords do not match.'],
                        default => null,
                    };
                    if ($message === null) {
                        $newHash = password_hash($newItems, PASSWORD_DEFAULT);
                        $db->update('users', ['password' => $newHash], ['user_id' => $user['user_id']]);
                        $app->auth()->refreshAfterPasswordChange($newHash); // this ends the other sign-ins of this account
                        PasswordReset::clearLink($db, (int) $user['user_id']); // and a reset or invitation link that was waiting
                        // apps connected over OAuth (Claude) always go – their refresh token lives a year; personal tokens on request
                        $revoked = \Talea\Front\OAuth::revokeConnections($db, (int) $user['user_id'])
                            + ($r->postBool('revoke_tokens') ? $db->delete('api_tokens', ['user_id' => $user['user_id'], 'kind' => 'token']) : 0);
                        ChangeLog::write($app, 'account', 'password_change', ($revoked > 0 ? $revoked . ' connection tokens revoked' : ''));
                        $message = ['ok', $revoked > 0 ? 'The password has been changed, other sign-ins ended and connection tokens revoked.' : 'The password has been changed and other sign-ins of this account have been ended.'];
                    }
                    break;
                case 'token_new':
                    if (!Extensions::isEnabled($app->settings(), 'claude')) {
                        break;
                    }
                    if ($app->auth()->isMissingRequired2fa($app->settings())) {
                        $message = ['error', 'The website requires two-step sign-in – you can create a token once you turn it on.'];
                        break;
                    }
                    $allowedSites = null;
                    if (\Talea\Core\Sites::enabled()) {
                        [$allowedSiteIds, $siteError] = \Talea\Core\ClaudeConnection::validateSiteSelection($db, $user, $r->postList('sites'));
                        if ($siteError !== null) {
                            $message = ['error', $siteError];
                            break;
                        }
                        $allowedSites = \Talea\Core\ClaudeConnection::encodeAllowedSites($allowedSiteIds);
                    }
                    // a token works without the person present, possibly for good: like a new password, it needs the current one (N56)
                    if (($refusal = $app->auth()->confirmOwn($r)) !== null) {
                        $message = ['error', $refusal];
                        break;
                    }
                    $token = 'talea_' . bin2hex(random_bytes(24));
                    $access = \Talea\Front\OAuth::access($r->post('access') ?: 'drafts'); // no choice sent: drafts only
                    // a personal token lists all tools unless the person picks the essentials (Claude Code and scripts)
                    $toolSet = \Talea\Mcp\Catalog::toolSet($r->post('tool_set'));
                    $toolSet = in_array($toolSet, \Talea\Mcp\Catalog::offered($app->settings()), true) ? $toolSet : 'all';
                    // a token with an expiry ends by itself (2.8); one without works until it is revoked and System status reports it
                    $days = in_array($r->postInt('lifetime', 365), self::TOKEN_LIFETIMES, true) ? $r->postInt('lifetime', 365) : 365;
                    $db->insert('api_tokens', ['user_id' => $user['user_id'], 'name' => mb_substr($r->post('name') ?: 'AI connection', 0, 100), 'access' => $access, 'tool_set' => $toolSet, 'allowed_sites' => $allowedSites, 'token_hash' => hash('sha256', $token), 'created_at' => date('Y-m-d H:i:s'),
                        'expires_at' => $days > 0 ? date('Y-m-d H:i:s', time() + $days * 86400) : null]);
                    ChangeLog::write($app, 'account', 'claude_token', $access . ($toolSet !== 'all' ? ', ' . $toolSet : '') . ($days > 0 ? ', ' . $days . ' days' : ', no expiry'));
                    // the token is shown only now - hence no redirect
                    return $this->page($tab, ['newToken' => $token] + $data);
                case 'connection_sites':
                    if (!Extensions::isEnabled($app->settings(), 'claude') || !\Talea\Core\Sites::enabled()) {
                        break;
                    }
                    $parts = explode(':', $r->post('target'), 2);
                    $kind = $parts[0];
                    $targetId = (string) ($parts[1] ?? '');
                    if ($kind === 'token') {
                        $tokenId = $db->internalId('api_tokens', $targetId);
                        $row = $tokenId > 0 ? $db->one("SELECT token_id, allowed_sites FROM {api_tokens} WHERE token_id = ? AND user_id = ? AND kind = 'token'", [$tokenId, $user['user_id']]) : null;
                        if ($row === null) {
                            $message = ['error', 'Connection not found.'];
                            break;
                        }
                        [$allowedSiteIds, $siteError] = \Talea\Core\ClaudeConnection::validateSiteSelection($db, $user, $r->postList('sites'));
                        if ($siteError !== null) {
                            $message = ['error', $siteError];
                            break;
                        }
                        $currentRaw = [$row['allowed_sites'] !== null ? (string) $row['allowed_sites'] : null];
                        if (($refusal = $this->confirmSiteExpansion($currentRaw, (array) $allowedSiteIds)) !== null) {
                            $message = ['error', $refusal];
                            break;
                        }
                        $encoded = \Talea\Core\ClaudeConnection::encodeAllowedSites($allowedSiteIds);
                        $db->run("UPDATE {api_tokens} SET allowed_sites = ? WHERE token_id = ? AND user_id = ? AND kind = 'token'", [$encoded, $tokenId, $user['user_id']]);
                        ChangeLog::write($app, 'account', 'claude_sites', count((array) $allowedSiteIds) . ' site(s)');
                        $message = ['ok', 'Site selection saved. It applies from the next call.'];
                        break;
                    }
                    if ($kind === 'app' && $targetId !== '') {
                        [$allowedSiteIds, $siteError] = \Talea\Core\ClaudeConnection::validateSiteSelection($db, $user, $r->postList('sites'));
                        $message = \Talea\Core\ClaudeConnection::withConnectionLock($db, (int) $user['user_id'], $targetId, function () use ($app, $db, $user, $targetId, $allowedSiteIds, $siteError): array {
                            $activeRows = $db->all("SELECT allowed_sites FROM {api_tokens} WHERE client_id = ? AND user_id = ? AND kind <> 'token' AND expires_at > ?", [$targetId, $user['user_id'], date('Y-m-d H:i:s')]);
                            if ($activeRows === []) {
                                return ['error', 'Connection not found.'];
                            }
                            if ($siteError !== null) {
                                return ['error', $siteError];
                            }
                            $currentRaw = array_map(static fn (array $row): ?string => $row['allowed_sites'] !== null ? (string) $row['allowed_sites'] : null, $activeRows);
                            if (($refusal = $this->confirmSiteExpansion($currentRaw, (array) $allowedSiteIds)) !== null) {
                                return ['error', $refusal];
                            }
                            $encoded = \Talea\Core\ClaudeConnection::encodeAllowedSites($allowedSiteIds);
                            $apply = static function () use ($db, $encoded, $targetId, $user): void {
                                $db->run("UPDATE {api_tokens} SET allowed_sites = ? WHERE client_id = ? AND user_id = ? AND kind <> 'token'", [$encoded, $targetId, $user['user_id']]);
                                $db->run('UPDATE {oauth_codes} SET allowed_sites = ? WHERE client_id = ? AND user_id = ?', [$encoded, $targetId, $user['user_id']]);
                            };
                            if ($db->pdo()->inTransaction()) {
                                $apply();
                            } else {
                                $db->transaction($apply);
                            }
                            ChangeLog::write($app, 'account', 'claude_sites', count((array) $allowedSiteIds) . ' site(s)');

                            return ['ok', 'Site selection saved. It applies from the next call.'];
                        }, static fn (): array => ['error', 'The connection is currently being updated. Please try again.']);
                        break;
                    }
                    $message = ['error', 'Connection not found.'];
                    break;
                case 'token_delete':
                    $db->delete('api_tokens', ['token_id' => $db->internalId('api_tokens', $r->post('delete_token')), 'user_id' => $user['user_id']]);
                    $message = ['ok', 'Token revoked.'];
                    break;
                case 'tool_set':
                    // an existing connection switches between the essentials and all tools – "<set>:token:<public id>" for a
                    // personal token, "<set>:app:<client_id>" for every token of a connected application (a refresh copies it)
                    $parts = explode(':', $r->post('tool_set_switch'), 3);
                    $toolSet = \Talea\Mcp\Catalog::toolSet($parts[0]);
                    $toolSet = in_array($toolSet, \Talea\Mcp\Catalog::offered($app->settings()), true) ? $toolSet : 'all';
                    $changed = match ($parts[1] ?? '') {
                        'token' => $db->run("UPDATE {api_tokens} SET tool_set = ? WHERE token_id = ? AND user_id = ? AND kind = 'token'", [$toolSet, $db->internalId('api_tokens', (string) ($parts[2] ?? '')), $user['user_id']])->rowCount(),
                        'app' => $db->run('UPDATE {api_tokens} SET tool_set = ? WHERE client_id = ? AND user_id = ?', [$toolSet, (string) ($parts[2] ?? ''), $user['user_id']])->rowCount(),
                        default => 0,
                    };
                    if ($changed > 0) {
                        ChangeLog::write($app, 'account', 'claude_tool_set', $toolSet);
                    }
                    $message = ['ok', match ($toolSet) {
                        'essentials' => 'Done – the AI will load the essentials in the next conversation and find the other tools when needed.',
                        'migration' => 'Done – the AI will load the migration tools in the next conversation and find the others when needed.',
                        'fleet' => 'Done – the AI will load the fleet console tools in the next conversation and find the others when needed.',
                        default => 'Done – the AI will see all tools in the next conversation.',
                    }];
                    break;
                case 'app_disconnect':
                    \Talea\Front\OAuth::revokeClient($db, (int) $user['user_id'], $r->post('disconnect_client'));
                    ChangeLog::write($app, 'account', 'disconnect_app');
                    $message = ['ok', 'Connection revoked.'];
                    break;
                case 'totp_start':
                    // an attacker's secret on the account would be the second factor: the key appears only after the password (N56)
                    if (($refusal = $app->auth()->confirmOwn($r)) !== null) {
                        $message = ['error', $refusal];
                        break;
                    }
                    $app->session->set('totp_new', Totp::newSecret());
                    break;
                case 'totp_confirm':
                    $secret = (string) $app->session->get('totp_new', '');
                    $step = $secret === '' ? null : Totp::step($secret, $r->post('code'));
                    if ($step === null) {
                        $message = ['error', 'The code does not match. Check the time on your phone and try again.'];
                        break;
                    }
                    [$codes, $json] = Totp::backupCodes();
                    // the confirming code is spent too: it cannot sign in a second time
                    $db->update('users', ['totp_secret' => \Talea\Core\Vault::sealValue($app->settings(), $secret), 'totp_backup_codes' => $json, 'totp_last_step' => $step], ['user_id' => $user['user_id']]);
                    $app->session->remove('totp_new');
                    $app->auth()->forgetOtherDevices((int) $user['user_id']); // a remembered sign-in from before would skip the new code
                    ChangeLog::write($app, 'account', 'two_step_on');
                    // the backup codes are shown only now - hence no redirect
                    return $this->page($tab, ['backupCodes' => $codes] + $data);
                case 'passkey_options':
                case 'passkey_save':
                    return $this->key($r->post('op') === 'passkey_save', $user);
                case 'passkey_primary_start':
                    $primaryHost = \Talea\Core\Sites::primaryLoginHost($db);
                    if (!\Talea\Core\Sites::enabled() || \Talea\Core\Sites::isPrimaryLoginHost($app) || $app->site === null || $primaryHost === null) {
                        break;
                    }
                    if (($refusal = $this->refusal($app->auth()->confirmOwn($r), 'Enter your current password to add a passkey.')) !== null) {
                        $message = ['error', $refusal];
                        break;
                    }
                    $nonce = bin2hex(random_bytes(16));
                    $app->session->set('passkey_setup_intent', [
                        'nonce' => $nonce,
                        'user_id' => (int) $user['user_id'],
                        'name' => mb_substr(trim($r->post('name')), 0, 80),
                        'expires' => time() + 120,
                    ]);
                    $primaryOrigin = \Talea\Core\Sites::confirmedOrigin($db, 1, $primaryHost);
                    $query = [
                        'start' => $nonce,
                        'from' => (string) $app->site['public_id'],
                        'from_host' => (string) $app->site['host'],
                        'purpose' => 'passkey_setup',
                    ];

                    return Response::redirect($primaryOrigin . $r->basePath() . '/admin/handoff?' . http_build_query($query), 303)
                        ->withHeader('Cache-Control', 'no-store, private')
                        ->withHeader('Referrer-Policy', 'no-referrer');
                case 'passkey_delete':
                    // the last key may be the whole second factor: a stolen session alone must not take it away (as totp_off)
                    if (($refusal = $this->refusal($app->auth()->confirmOwn($r), 'Enter the correct password to remove a passkey.')) !== null) {
                        $message = ['error', $refusal];
                        break;
                    }
                    $db->run('DELETE FROM {user_passkeys} WHERE passkey_id = ? AND user_id = ?', [$db->internalId('user_passkeys', $r->post('passkey_id')), $user['user_id']]);
                    $app->auth()->forgetOtherDevices((int) $user['user_id']); // the lost device may have ticked "stay signed in"
                    ChangeLog::write($app, 'account', 'passkey_removed');
                    if ($app->auth()->hasTwoStep($user)) {
                        $message = ['ok', 'The passkey has been removed.'];
                    } else {
                        // the last passkey of an account without the app: two-factor sign-in is off, the backup codes go with it
                        $db->update('users', ['totp_backup_codes' => null], ['user_id' => $user['user_id']]);
                        $message = ['ok', 'The passkey has been removed. Two-factor sign-in is turned off.'];
                    }
                    break;
                case 'backup_codes_new':
                    // new codes in place of the ones left (a phone lost, the codes running low): the old ones stop working
                    if (!$app->auth()->hasTwoStep($user)) {
                        break;
                    }
                    if (($refusal = $app->auth()->confirmOwn($r)) !== null) {
                        $message = ['error', $refusal];
                        break;
                    }
                    [$codes, $json] = Totp::backupCodes();
                    $db->update('users', ['totp_backup_codes' => $json], ['user_id' => $user['user_id']]);
                    ChangeLog::write($app, 'account', 'backup_codes_new');
                    // the codes are shown only now - hence no redirect
                    return $this->page($tab, ['backupCodes' => $codes] + $data);
                case 'passkey_only':
                    // the account signs in only with a passkey (or password plus passkey / backup code) once it has one for this site
                    if (($refusal = $app->auth()->confirmOwn($r)) !== null) {
                        $message = ['error', $refusal];
                        break;
                    }
                    $on = $r->postBool('passkey_only');
                    $db->update('users', ['passkey_only' => (int) $on], ['user_id' => $user['user_id']]);
                    if ($on) {
                        $app->auth()->forgetOtherDevices((int) $user['user_id']); // a remembered sign-in from before would skip the passkey
                    }
                    ChangeLog::write($app, 'account', $on ? 'passkey_only_on' : 'passkey_only_off');
                    $message = ['ok', $on ? 'Passkey-only sign-in is on.' : 'Passkey-only sign-in is off.'];
                    break;
                case 'remember_end':
                    $app->auth()->forgetOtherDevices((int) $user['user_id']);
                    ChangeLog::write($app, 'account', 'remembered_ended');
                    $message = ['ok', 'Stay signed in has ended on all other devices.'];
                    break;
                case 'totp_off':
                    if (($refusal = $this->refusal($app->auth()->confirmOwn($r), 'Enter the correct password to turn it off.')) !== null) {
                        $message = ['error', $refusal];
                        break;
                    }
                    // passkeys are a second factor of their own and stay – with them the backup codes stay too
                    $left = $app->auth()->accountKeys((int) $user['user_id']) !== [];
                    $db->update('users', ['totp_secret' => ''] + ($left ? [] : ['totp_backup_codes' => null]), ['user_id' => $user['user_id']]);
                    $app->auth()->forgetOtherDevices((int) $user['user_id']);
                    ChangeLog::write($app, 'account', 'two_step_off');
                    $message = ['ok', $left ? 'The code from the app is turned off. Your passkeys still protect the sign-in.' : 'Two-factor sign-in is turned off.'];
                    break;
            }
            if ($message !== null) {
                $app->session->flash(...$message);

                return Response::redirect($app->url('admin.php?action=account&tab=' . $tab));
            }
        }

        return $this->page($tab, ['newSecret' => (string) $app->session->get('totp_new', '')] + $data);
    }

    /** Expanding a connection's allowed sites needs fresh password or passkey confirmation; narrowing does not. @param list<string|null> $currentRaw @param list<int> $allowedSiteIds */
    private function confirmSiteExpansion(array $currentRaw, array $allowedSiteIds): ?string
    {
        if (!\Talea\Core\ClaudeConnection::expandsSites($currentRaw, $allowedSiteIds)) {
            return null;
        }

        return $this->refusal($this->kernel->app->auth()->confirmOwn($this->kernel->app->request), 'Enter your current password to allow additional sites.');
    }

    /** The reason a confirmation was refused, with this operation's own text for the plain "password is not correct". */
    private function refusal(?string $reason, string $opText): ?string
    {
        return $reason === 'The current password is not correct.' ? $opText : $reason;
    }

    /** A known screen of My account, else the first; the AI connection only while its extension is on. */
    private function tab(string $tab): string
    {
        return isset(self::TABS[$tab]) && ($tab !== 'claude' || Extensions::isEnabled($this->kernel->app->settings(), 'claude')) ? $tab : 'details';
    }

    /**
     * Registration of a passkey (fingerprint, Face ID, security key) - called by the script image/passkeys.js.
     * A passkey is a second factor of its own (and signs in alone when the device checks its owner). The first one on an
     * account without two-factor sign-in turns it on and creates the backup codes – the fallback in case the device is lost;
     * they wait in the session and My account shows them once after the page reloads.
     * The challenge is issued only to whoever types the current password (3.3.3, N56): a stolen session alone must not add
     * the attacker's own key. Saving needs that challenge, so it needs the password too.
     *
     * @param array<string, mixed> $user
     */
    private function key(bool $save, array $user): Response
    {
        $app = $this->kernel->app;
        $primaryHost = \Talea\Core\Sites::enabled() ? \Talea\Core\Sites::primaryLoginHost($app->db()) : null;
        $url = $primaryHost !== null && \Talea\Core\Sites::isPrimaryLoginHost($app)
            ? \Talea\Core\Sites::confirmedOrigin($app->db(), 1, $primaryHost)
            : ($app->settings()->get('site_url') ?: $app->request->origin());
        if (!$save) {
            if (($refusal = $this->refusal($app->auth()->confirmOwn($app->request), 'Enter your current password to add a passkey.')) !== null) {
                return Response::json(['error' => t($refusal)], 403);
            }
            $challenge = Passkey::challenge();
            $app->session->set('passkey_registration', $challenge);
            $replace = $this->replacedKey($user); // "Register again": the key that is made anew is not excluded, or the device would refuse

            return Response::json(Passkey::registrationOptions(
                $challenge, Passkey::rpId($url), $app->settings()->get('site_name'),
                Passkey::b64(substr(hash('sha256', 'talea-passkey|' . $url . '|' . $user['user_id'], true), 0, 16)),
                (string) $user['username'], (string) $user['name'],
                array_map(static fn (array $k): string => (string) $k['credential_id'], array_filter($app->auth()->accountKeys((int) $user['user_id']), static fn (array $k): bool => $replace === null || $k['passkey_id'] !== $replace['passkey_id'])),
            ));
        }
        $challenge = (string) $app->session->get('passkey_registration', '');
        $app->session->remove('passkey_registration');
        try {
            $new = Passkey::verifyRegistration((array) json_decode((string) ($_POST['answer'] ?? ''), true), $challenge, Passkey::origin($url), Passkey::rpId($url));
        } catch (\RuntimeException $e) {
            return Response::json(['error' => t($e->getMessage())], 400);
        }
        $hash = hash('sha256', Passkey::fromB64($new['id']));
        if ($app->db()->value('SELECT passkey_id FROM {user_passkeys} WHERE credential_hash = ?', [$hash]) !== null) {
            return Response::json(['error' => t('This key is already registered.')], 400);
        }
        $name = mb_substr(trim($app->request->post('name')), 0, 80);
        $first = !$app->auth()->hasTwoStep($user);
        $replace = $this->replacedKey($user);
        $app->db()->insert('user_passkeys', [
            'user_id' => $user['user_id'], 'name' => $name !== '' ? $name : t('Passkey'), 'credential_hash' => $hash, 'credential_id' => $new['id'],
            'public_key' => $new['key'], 'alg' => $new['alg'], 'rp_id' => Passkey::rpId($url), 'sign_count' => $new['counter'], 'created_at' => date('Y-m-d H:i:s'),
            // whether the device kept the key (credProps): only a kept key signs in alone; unknown stays NULL
            'discoverable' => match ($app->request->post('discoverable')) { '1' => 1, '0' => 0, default => null },
        ]);
        if ($replace !== null) {
            $app->db()->delete('user_passkeys', ['passkey_id' => $replace['passkey_id'], 'user_id' => $user['user_id']]);
            ChangeLog::write($app, 'account', 'passkey_renewed', $name);
            $app->session->flash('ok', 'The passkey is registered again. It can now sign you in on its own.');

            return Response::json(['ok' => true]);
        }
        ChangeLog::write($app, 'account', 'passkey_added', $name);
        if ($first) {
            [$codes, $json] = Totp::backupCodes();
            $app->db()->update('users', ['totp_backup_codes' => $json], ['user_id' => $user['user_id']]);
            $app->session->set('backup_codes_new', $codes);
            $app->auth()->forgetOtherDevices((int) $user['user_id']); // a remembered sign-in from before would skip the new second step
            ChangeLog::write($app, 'account', 'two_step_on', 'passkey');
        }
        $app->session->flash('ok', 'The passkey has been added. Next time you can sign in with it alone, or with your password and the passkey.');

        return Response::json(['ok' => true]);
    }

    /** The passkey of this account that "Register again" replaces (its public id in the request), or null. @param array<string, mixed> $user @return array<string, mixed>|null */
    private function replacedKey(array $user): ?array
    {
        $id = $this->kernel->app->request->post('replace');

        return $id === '' ? null : $this->kernel->app->db()->one('SELECT * FROM {user_passkeys} WHERE public_id = ? AND user_id = ?', [$id, $user['user_id']]);
    }

    /**
     * The old address learns that the account's e-mail changed (3.3.3, N56) – whoever took over a session cannot quietly
     * move the password reset to their own mailbox. In the account's admin language; nothing to send when it had none.
     *
     * @param array<string, mixed> $user the account before the change
     */
    private function noticeOfNewEmail(array $user, string $newEmail): void
    {
        $app = $this->kernel->app;
        $old = (string) $user['email'];
        if ($old === '') {
            return;
        }
        $site = $app->settings()->get('site_name');
        $language = (string) ($user['language'] ?? '') !== '' ? (string) $user['language'] : \Talea\Core\Language::defaults($app->settings());
        [$subject, $text] = \Talea\Core\Language::runWith($language, fn (): array => [
            t('The e-mail address of your account was changed') . ' – ' . $site,
            t('Hello,') . "\n\n" . t('the e-mail address of the account %s in the administration of %s was changed to %s.', (string) $user['username'], $site, $newEmail !== '' ? $newEmail : '–')
                . "\n\n" . t('If you did not change it, tell the administrator of the site at once – someone else may be using your account.'),
        ], 'admin-', \Talea\Core\Language::adminRegister($user, $app->settings()));
        \Talea\Core\Mail::send($app->settings(), $old, $subject, $text);
    }

    /** @param array<string, mixed> $data */
    private function page(string $tab, array $data): Response
    {
        $app = $this->kernel->app;
        $user = $app->db()->one('SELECT * FROM {users} WHERE user_id = ?', [$app->auth()->id()]);
        // like the settings, My account lists its screens in the sidebar instead of the sections
        $this->kernel->sidebar = $app->view->render('admin/account_menu', ['app' => $app, 'tab' => $tab,
            'tabs' => array_filter(self::TABS, fn (string $id): bool => $id === $this->tab($id), ARRAY_FILTER_USE_KEY)]);

        $now = date('Y-m-d H:i:s');
        // apps connected via OAuth (the Claude connector): one item per client, valid while it has an active token;
        // allowed_sites shows the union across all active logins of that client, common_allowed_sites their intersection
        $apps = $app->db()->all("SELECT client_id, MAX(name) AS name, " . \Talea\Front\OAuth::strongestAccessSql() . " AS access, (SELECT n.tool_set FROM {api_tokens} n WHERE n.client_id = t.client_id AND n.user_id = ? AND n.expires_at > ? ORDER BY n.token_id DESC LIMIT 1) AS tool_set, MIN(created_at) AS created_at, MAX(used_at) AS used_at FROM {api_tokens} t WHERE user_id = ? AND client_id IS NOT NULL AND expires_at > ? GROUP BY client_id ORDER BY MIN(created_at) DESC",
            [$user['user_id'], $now, $user['user_id'], $now]);
        if ($apps !== []) {
            $rawByClient = [];
            foreach ($app->db()->all("SELECT client_id, allowed_sites FROM {api_tokens} WHERE user_id = ? AND client_id IS NOT NULL AND kind <> 'token' AND expires_at > ?", [$user['user_id'], $now]) as $row) {
                $rawByClient[(string) $row['client_id']][] = $row['allowed_sites'] !== null ? (string) $row['allowed_sites'] : null;
            }
            foreach ($apps as &$appRow) {
                $rows = $rawByClient[(string) $appRow['client_id']] ?? [];
                $appRow['allowed_sites'] = \Talea\Core\ClaudeConnection::combineAllowedSites($rows);
                $appRow['common_allowed_sites'] = \Talea\Core\ClaudeConnection::commonAllowedSiteIds($rows);
            }
            unset($appRow);
        }

        $primaryHost = \Talea\Core\Sites::enabled() ? \Talea\Core\Sites::primaryLoginHost($app->db()) : null;
        $isPrimarySite = \Talea\Core\Sites::isPrimaryLoginHost($app);
        if (!$isPrimarySite && $primaryHost !== null) {
            $this->kernel->formOrigins[] = \Talea\Core\Sites::confirmedOrigin($app->db(), 1, $primaryHost);
        }

        return $this->kernel->page(self::TABS[$tab], $app->view->render('admin/account', $data + [
            'app' => $app, 'username' => $user, 'csrf' => $app->session->csrfField(), 'tab' => $tab,
            'uri' => $data['newSecret'] !== '' ? Totp::uri($data['newSecret'], $user['username'], $app->settings()->get('site_name')) : '',
            'codesLeft' => count((array) json_decode((string) $user['totp_backup_codes'], true)),
            'claude' => Extensions::isEnabled($app->settings(), 'claude'),
            'keys' => $app->auth()->accountKeys((int) $user['user_id']),
            'primaryHost' => $primaryHost,
            'isPrimarySite' => $isPrimarySite,
            // passkey-only sign-in (#333): chosen by this account, asked by the site, and how many passkeys work on this site's host
            'passkeyOnlyWanted' => !empty($user['passkey_only']), 'siteRequires' => $app->settings()->get('passkey_only') === '1',
            'workingKeys' => count($app->auth()->workingKeys((int) $user['user_id'])),
            'remembered' => $app->auth()->rememberedElsewhere((int) $user['user_id']),
            'tokens' => $app->db()->all("SELECT * FROM {api_tokens} WHERE user_id = ? AND kind = 'token' ORDER BY token_id DESC", [$user['user_id']]),
            'apps' => $apps,
            'ownFresh' => $app->auth()->ownFreshSeconds(),
            'selectableSites' => \Talea\Core\ClaudeConnection::selectableSites($app->db(), (array) $user),
            'mcpUrl' => $app->request->origin() . $app->url('mcp'),
        ]));
    }
}
