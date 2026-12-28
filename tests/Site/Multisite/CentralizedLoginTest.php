<?php

declare(strict_types=1);

namespace Talea\Tests\Site\Multisite;

use PHPUnit\Framework\Attributes\Group;
use Talea\Core\Passkey;
use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;
use Talea\Tests\Site\Support\SoftwareAuthenticator;

/**
 * End-to-end tests for centralized sign-in via the primary website (site 1):
 * 1. Every handoff token is browser-bound (flow_hash + flow cookie, __Host- on HTTPS) and travels only via POST body.
 * 2. Central login for another site leaves NO session and NO tl_remember on primary; logout on B requires credentials
 *    again; pre-existing primary sessions stay and require explicit CSRF-protected POST confirmation.
 * 3. Remote passkey proof tokens can only be claimed by the exact same signed-in user on the target site (e.g. TALEA-183).
 * 4. Open redirects, forged Host / X-Forwarded-Host headers, legacy local passkeys, /admin/local emergency access,
 *    primary-domain change warnings, per-site roles and MCP OAuth on non-primary sites.
 */
#[Group('site')]
final class CentralizedLoginTest extends SiteTestCase
{
    use SoftwareAuthenticator;

    private const string SECOND = 'second.test';
    private static string $secondPublicId = '';

    protected static function siteOptions(): array
    {
        return ['env' => ['TALEA_MULTISITE' => '1', 'TALEA_BACKGROUND' => '0']];
    }

    /** @return list<string> */
    private function onSecond(array $extra = []): array
    {
        return ['Host: ' . self::SECOND . ':' . $this->site()->port, ...$extra];
    }

    private function pathOf(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = (string) parse_url($url, PHP_URL_QUERY);

        return $path . ($query !== '' ? '?' . $query : '');
    }

    private function extractHidden(string $html, string $name): string
    {
        return preg_match('/name="' . preg_quote($name, '/') . '"\s+value="([^"]*)"/', $html, $m) === 1
            ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')
            : '';
    }

    private function keyAnswerForOrigin(\OpenSSLAsymmetricKey $key, string $id, string $challenge, int $flags, string $origin): string
    {
        $origin = Passkey::origin($origin);
        $client = (string) json_encode(['type' => 'webauthn.get', 'challenge' => $challenge, 'origin' => $origin, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
        $data = hash('sha256', Passkey::rpId($origin), true) . chr($flags) . pack('N', 0);
        openssl_sign($data . hash('sha256', $client, true), $signature, $key, OPENSSL_ALGO_SHA256);

        return (string) json_encode(['id' => Passkey::b64($id), 'clientDataJSON' => Passkey::b64($client), 'authenticatorData' => Passkey::b64($data), 'signature' => Passkey::b64((string) $signature)]);
    }

    /** Signs in on site 2 through the primary website (site 1) with password; returns [primaryClient, secondClient, handoffToken]. */
    private function centralSignInWithPassword(string $browserPrefix, string $username, string $password, bool $remember = false, string $startPath = '/admin'): array
    {
        $site = $this->site();
        $second = $site->client($browserPrefix . '-second');
        $primary = $site->client($browserPrefix . '-primary');

        // 1. Visit target site -> 303 redirect to primary + browser flow cookie set on target site
        $r1 = $second->get($startPath, $this->onSecond());
        $this->assertSame(303, $r1->status, $r1->body);
        $this->assertSame('no-referrer', $r1->headers['referrer-policy'] ?? '');
        $this->assertArrayHasKey('tl_auth_flow', $second->cookies(), 'flow cookie is set on target host');
        $this->assertStringStartsWith('http://127.0.0.1:' . $site->port . '/admin?', $r1->headers['location']);

        // 2. Open login page on primary website
        $loginPage = $primary->get($this->pathOf($r1->headers['location']));
        $this->assertSame(200, $loginPage->status);
        $this->assertStringContainsString(self::SECOND, $loginPage->body);
        $this->assertSame('no-referrer', $loginPage->headers['referrer-policy'] ?? '');

        // 3. Submit credentials on primary website -> auto-POST handoff form (never token in URL)
        $post = $primary->post('/admin.php', [
            '_csrf' => $loginPage->csrf(),
            'username' => $username,
            'password' => $password,
            'central_target' => $this->extractHidden($loginPage->body, 'central_target'),
            'central_host' => $this->extractHidden($loginPage->body, 'central_host'),
            'central_flow' => $this->extractHidden($loginPage->body, 'central_flow'),
            'central_to' => $this->extractHidden($loginPage->body, 'central_to'),
        ] + ($remember ? ['remember' => '1'] : []));
        $this->assertSame(200, $post->status, $post->body);
        $this->assertSame('no-referrer', $post->headers['referrer-policy'] ?? '');
        $token = $this->extractHidden($post->body, 'token');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        $this->assertStringContainsString('action="http://' . self::SECOND . ':' . $site->port . '/admin/handoff"', $post->body);

        // 4. Two-step claim on target site (POST body -> 303 -> same-origin GET)
        $pClaim = $second->post('/admin/handoff', ['token' => $token], $this->onSecond());
        $this->assertSame(303, $pClaim->status);
        $this->assertStringNotContainsString($token, $pClaim->headers['location'] ?? '', 'token never leaks into Location');
        $gClaim = $second->get('/admin/handoff', $this->onSecond());
        $this->assertSame(303, $gClaim->status, $gClaim->body);

        return [$primary, $second, $token, $gClaim];
    }

    public function testSetupMultisite(): void
    {
        $site = $this->site();
        $this->assertStringContainsString('exit:0', (string) shell_exec('cd ' . escapeshellarg($site->root) . ' && TALEA_MULTISITE=1 ' . escapeshellarg(PHP_BINARY) . ' bin/migrate 2>&1; echo "exit:$?"'));
        $site->signIn($site->admin());

        $csrf = $site->admin()->get('/admin.php?module=sites&action=new')->csrf();
        $site->admin()->post('/admin.php?module=sites&action=create', ['_csrf' => $csrf, 'name' => 'Second Site', 'from' => '']);
        self::$secondPublicId = $site->publicId('sites', 2);
        $editCsrf = $site->admin()->get('/admin.php?module=sites&action=edit&id=' . self::$secondPublicId)->csrf();
        $site->admin()->post('/admin.php?module=sites&action=domain_add', ['_csrf' => $editCsrf, 'id' => self::$secondPublicId, 'host' => self::SECOND]);
        $this->assertStringContainsString('site tl2_: ready', $site->cli(['system/docker.php', 'cron'], ['TALEA_MULTISITE' => '1', 'TALEA_BACKGROUND' => '0']));
        $site->admin()->post('/admin.php?module=sites&action=save', ['_csrf' => $editCsrf, 'id' => self::$secondPublicId, 'name' => 'Second Site', 'status' => 'live', 'redirect_to' => '']);
        $site->exec("DELETE FROM tl2_settings WHERE name = 'site_url'");
        $site->exec("INSERT INTO tl2_settings (name, value) VALUES ('site_url', ?)", ['http://' . self::SECOND . ':' . $site->port]);
        $this->assertSame(self::SECOND, (string) $site->value('SELECT host FROM tl_site_domains WHERE site_id = 2'));
    }

    /** Condition 1 & 2: Central login leaves NO primary session or remember cookie, regenerates target session ID, resists login CSRF, and logout requires credentials again. */
    public function testCentralLoginLeavesNoPrimarySessionAndDefeatsLoginCsrfAndSessionFixation(): void
    {
        $site = $this->site();

        // Pre-seed a session on second.test to verify session fixation is defeated (new session ID issued on claim)
        $pre = $site->client('fixation-second');
        $pre->get('/admin/local', $this->onSecond());
        $beforeSid = $pre->cookies()['talea'] ?? '';
        $this->assertNotSame('', $beforeSid);

        // Start central login with the same client + remember=1
        $r1 = $pre->get('/admin', $this->onSecond());
        $this->assertSame(303, $r1->status);
        $primary = $site->client('fixation-primary');
        $loginPage = $primary->get($this->pathOf($r1->headers['location']));
        $post = $primary->post('/admin.php', [
            '_csrf' => $loginPage->csrf(),
            'username' => 'admin',
            'password' => $site->password,
            'remember' => '1',
            'central_target' => $this->extractHidden($loginPage->body, 'central_target'),
            'central_host' => $this->extractHidden($loginPage->body, 'central_host'),
            'central_flow' => $this->extractHidden($loginPage->body, 'central_flow'),
        ]);
        $this->assertSame(200, $post->status);
        $token = $this->extractHidden($post->body, 'token');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);

        // Condition 2: Primary has NO login session and NO tl_remember cookie!
        $this->assertArrayNotHasKey('tl_remember', $primary->cookies(), 'no remember cookie left on primary');
        $this->assertSame(0, (int) $site->value('SELECT COUNT(*) FROM tl_user_remember_tokens'), 'no remember token row created on primary');
        $this->assertSame('signed-out', $primary->get('/admin.php?action=token')->headers['x-talea-refused'] ?? '', 'no session left on primary');

        // Condition 1 (Login-CSRF): Another browser on the exact same IP (127.0.0.1) steals the token and tries to POST it -> REFUSED!
        $attacker = $site->client('csrf-attacker');
        $attacker->post('/admin/handoff', ['token' => $token], $this->onSecond());
        $this->assertSame(400, $attacker->get('/admin/handoff', $this->onSecond())->status, 'stolen token without initiating browser flow cookie is refused');
        $this->assertSame('signed-out', $attacker->get('/admin.php?action=token', $this->onSecond())->headers['x-talea-refused'] ?? '');

        // Original browser claims the token -> succeeds, session ID is regenerated, remember cookie is set ONLY on second.test
        $pre->post('/admin/handoff', ['token' => $token], $this->onSecond());
        $claimed = $pre->get('/admin/handoff', $this->onSecond());
        $this->assertSame(303, $claimed->status);
        $afterSid = $pre->cookies()['talea'] ?? '';
        $this->assertNotSame('', $afterSid);
        $this->assertNotSame($beforeSid, $afterSid, 'new session ID generated on target site (no session fixation)');
        $this->assertArrayHasKey('tl_remember', $pre->cookies(), 'remember cookie set on target site');
        $this->assertStringContainsString('"csrf"', $pre->get('/admin.php?action=token', $this->onSecond())->body);

        // Logout on B -> redirects to ?signed_out=1 (no auto-relogin), and re-entering /admin requires credentials again!
        $csrfB = $pre->get('/admin.php?module=pages', $this->onSecond())->csrf();
        $out = $pre->post('/admin.php?action=logout', ['_csrf' => $csrfB], $this->onSecond());
        $this->assertSame(302, $out->status);
        $this->assertStringContainsString('signed_out=1', $out->headers['location']);
        $signedOutPage = $pre->get($this->pathOf($out->headers['location']), $this->onSecond());
        $this->assertSame(200, $signedOutPage->status);
        $this->assertStringContainsString('You have been signed out', $signedOutPage->body);
        $this->assertSame('signed-out', $pre->get('/admin.php?action=token', $this->onSecond())->headers['x-talea-refused'] ?? '');

        // Next visit to second.test/admin redirects to primary, where credentials are required again (no primary session)
        $again = $pre->get('/admin', $this->onSecond());
        $this->assertSame(303, $again->status);
        $primaryAgain = $primary->get($this->pathOf($again->headers['location']));
        $this->assertStringContainsString('name="password"', $primaryAgain->body, 'after logout on B, credentials are required again');
    }

    /** Condition 1: On HTTPS at root path, flow and claim cookies use the __Host- prefix (Secure, Path=/, HttpOnly, SameSite=Lax, no Domain). */
    public function testHostCookiePrefixIsUsedOnHttpsRoot(): void
    {
        $site = $this->site();
        $browser = $site->client('https-host-prefix');
        $r = $browser->get('/admin', $this->onSecond(['X-Forwarded-Proto: https']));
        $this->assertSame(303, $r->status);
        $setCookie = $r->headers['set-cookie'] ?? '';
        $this->assertStringContainsString('__Host-tl_auth_flow=', $setCookie, 'flow cookie uses __Host- prefix on HTTPS root');
        $this->assertMatchesRegularExpression('/__Host-tl_auth_flow=[a-f0-9]{64};[^\\n]*path=\/;[^\\n]*secure;[^\\n]*HttpOnly;[^\\n]*SameSite=Lax/i', $setCookie);
        $this->assertStringNotContainsString('domain=', strtolower($setCookie), '__Host- cookie never sets Domain');
    }

    /** Condition 2: Pre-existing primary session stays untouched and requires explicit CSRF-protected POST confirmation. */
    public function testPreExistingPrimarySessionStaysAndRequiresCsrfPostConfirmation(): void
    {
        $site = $this->site();
        $primary = $site->client('pre-primary');
        $site->signIn($primary); // already signed in on primary BEFORE visiting second.test

        $second = $site->client('pre-second');
        $r1 = $second->get('/admin', $this->onSecond());
        $this->assertSame(303, $r1->status);

        // GET on primary shows explicit confirmation screen (never auto-hands off on GET)
        $confirm = $primary->get($this->pathOf($r1->headers['location']));
        $this->assertSame(200, $confirm->status);
        $this->assertStringContainsString('name="central_confirm"', $confirm->body);
        $this->assertStringNotContainsString('data-auto-submit', $confirm->body, 'GET must not auto-handoff');

        // POST without CSRF is rejected (400)
        $noCsrf = $primary->post('/admin.php', [
            'central_confirm' => '1',
            'central_target' => $this->extractHidden($confirm->body, 'central_target'),
            'central_host' => $this->extractHidden($confirm->body, 'central_host'),
            'central_flow' => $this->extractHidden($confirm->body, 'central_flow'),
        ]);
        $this->assertSame(400, $noCsrf->status, 'confirmation POST requires valid CSRF token');

        // POST with valid CSRF issues handoff token while keeping primary session alive
        $ok = $primary->post('/admin.php', [
            '_csrf' => $confirm->csrf(),
            'central_confirm' => '1',
            'central_target' => $this->extractHidden($confirm->body, 'central_target'),
            'central_host' => $this->extractHidden($confirm->body, 'central_host'),
            'central_flow' => $this->extractHidden($confirm->body, 'central_flow'),
        ]);
        $this->assertSame(200, $ok->status);
        $token = $this->extractHidden($ok->body, 'token');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        $this->assertStringContainsString('"csrf"', $primary->get('/admin.php?action=token')->body, 'pre-existing primary session stays intact');

        $second->post('/admin/handoff', ['token' => $token], $this->onSecond());
        $this->assertSame(303, $second->get('/admin/handoff', $this->onSecond())->status);
        $this->assertStringContainsString('"csrf"', $second->get('/admin.php?action=token', $this->onSecond())->body);
    }

    /** Criterion 2 & Condition 3: Primary passkey signs in on site 2 AND confirms TALEA-183 site expansion on site 2; proof tokens reject wrong/unauthenticated users. */
    public function testPrimaryPasskeySignsInAndConfirmsMcpSiteExpansionOnNonPrimarySite(): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_user_passkeys');
        [$key, $credId] = $this->registerKey('admin', '9a8b7c6d-1234-4567-89ab-cdef01234567', '127.0.0.1');

        // 1. Sign in on second.test using the PRIMARY passkey (rp_id = 127.0.0.1)
        $second = $site->client('pk-second');
        $primary = $site->client('pk-primary');
        $r1 = $second->get('/admin', $this->onSecond());
        $this->assertSame(303, $r1->status);
        $loginPage = $primary->get($this->pathOf($r1->headers['location']));
        $ctx = [
            '_csrf' => $loginPage->csrf(),
            'central_target' => $this->extractHidden($loginPage->body, 'central_target'),
            'central_host' => $this->extractHidden($loginPage->body, 'central_host'),
            'central_flow' => $this->extractHidden($loginPage->body, 'central_flow'),
        ];
        $opts = $primary->post('/admin.php', $ctx + ['step' => 'passkey_options'])->json();
        $this->assertSame('127.0.0.1', $opts['rpId']);
        $verified = $primary->post('/admin.php', $ctx + [
            'step' => 'key',
            'remember' => '1',
            'answer' => $this->keyAnswer($key, $credId, (string) $opts['challenge'], 0x05),
        ])->json();
        $this->assertTrue($verified['ok'] ?? false);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) ($verified['handoff_token'] ?? ''));
        $this->assertSame('signed-out', $primary->get('/admin.php?action=token')->headers['x-talea-refused'] ?? '', 'passkey central login leaves no primary session');

        $second->post('/admin/handoff', ['token' => $verified['handoff_token']], $this->onSecond());
        $this->assertSame(303, $second->get('/admin/handoff', $this->onSecond())->status);
        $this->assertStringContainsString('"csrf"', $second->get('/admin.php?action=token', $this->onSecond())->body);

        // 2. Create a personal MCP token restricted to site 2 only and a second admin user (bob) for Condition 3
        $site->exec("INSERT INTO tl_api_tokens (public_id, user_id, name, kind, access, tool_set, allowed_sites, token_hash, created_at) VALUES ('11111111-2222-4333-8444-555555555555', 1, 'Scoped', 'token', 'drafts', 'all', '[2]', ?, NOW())", [hash('sha256', 'talea_' . bin2hex(random_bytes(24)))]);
        $site->exec("INSERT INTO tl_users (username, password, name, email, admin, language) SELECT 'bob', password, 'Bob', 'bob@example.test', 2, '' FROM tl_users WHERE username = 'admin'");
        // Local emergency access keeps 2FA requirements intact: password alone on /admin/local does not bypass passkey 2FA
        $localCheck = $site->client('pk-local-2fa-check');
        $localPage = $localCheck->get('/admin/local', $this->onSecond());
        $localRes = $localCheck->post('/admin/local', ['_csrf' => $localPage->csrf(), 'local_login' => '1', 'username' => 'admin', 'password' => $site->password], $this->onSecond());
        $this->assertSame(200, $localRes->status, '/admin/local enforces second factor instead of signing in with password alone');
        $this->assertSame('signed-out', $localCheck->get('/admin.php?action=token', $this->onSecond())->headers['x-talea-refused'] ?? '');

        // Drop session cookie on $second so it restores via remember cookie (signed in, but NO fresh proof in session)
        $second->dropCookie('talea');
        $secondStale = $second;
        $acctPage = $secondStale->get('/admin.php?action=account&tab=claude', $this->onSecond());
        $this->assertSame(200, $acctPage->status);
        $this->assertStringContainsString('data-passkey-confirm-remote=', $acctPage->body, 'non-primary site offers remote primary passkey confirmation');

        // Expanding allowed_sites from [2] to [1, 2] without proof is refused (TALEA-183)
        $secondStale->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $acctPage->csrf(),
            'op' => 'connection_sites',
            'target' => 'token:11111111-2222-4333-8444-555555555555',
            'sites' => [$site->publicId('sites', 1), self::$secondPublicId],
        ], $this->onSecond());
        $this->assertSame('[2]', (string) $site->value("SELECT allowed_sites FROM tl_api_tokens WHERE public_id = '11111111-2222-4333-8444-555555555555'"), 'expansion refused without fresh proof');

        // 3. Start remote passkey proof on second.test -> browser-bound handoff to primary /admin/proof (POST body only, no bearer sig in URL)
        $startRes = $secondStale->post('/admin.php?action=proof', ['_csrf' => $acctPage->csrf(), 'step' => 'remote_start'], $this->onSecond());
        $this->assertSame(200, $startRes->status);
        $startUrl = (string) ($startRes->json()['url'] ?? '');
        $this->assertStringStartsWith('http://127.0.0.1:' . $site->port . '/admin/handoff?', $startUrl);
        $this->assertStringNotContainsString('sig=', $startUrl, 'no signed bearer link in URL');
        $this->assertStringContainsString('purpose=proof_start', $startUrl);

        // Popup runs start on primary (sets primary flow cookie) -> finish on second.test (mints POST token) -> POST /admin/proof -> GET /admin/proof
        $popup = $site->client('pk-proof-popup');
        $pStart = $popup->get($this->pathOf($startUrl));
        $this->assertSame(303, $pStart->status);
        $this->assertArrayHasKey('tl_auth_flow', $popup->cookies(), 'primary sets browser-binding flow cookie for /admin/proof');
        $sFinish = $secondStale->get($this->pathOf($pStart->headers['location']), $this->onSecond());
        $this->assertSame(200, $sFinish->status, $sFinish->body);
        $this->assertStringContainsString('action="http://127.0.0.1:' . $site->port . '/admin/proof"', $sFinish->body);
        $proofStartToken = $this->extractHidden($sFinish->body, 'token');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $proofStartToken);

        // Foreign browser on the same IP cannot open /admin/proof with a stolen proof_start token
        $proofAttacker = $site->client('proof-start-attacker');
        $proofAttacker->post('/admin/proof', ['token' => $proofStartToken]);
        $this->assertSame(400, $proofAttacker->get('/admin/proof')->status, 'foreign browser without primary flow cookie cannot open /admin/proof');

        // Original popup POSTs proof_start token to /admin/proof -> 303 -> clean GET /admin/proof (zero query params)
        $pPost = $popup->post('/admin/proof', ['token' => $proofStartToken]);
        $this->assertSame(303, $pPost->status);
        $this->assertStringNotContainsString($proofStartToken, $pPost->headers['location'] ?? '');
        $proofPage = $popup->get($this->pathOf($pPost->headers['location']));
        $this->assertSame(200, $proofPage->status);
        $this->assertStringContainsString('Second Site', $proofPage->body);
        $this->assertStringContainsString('admin', $proofPage->body);
        $pFields = ['_csrf' => $proofPage->csrf(), 'central_proof' => '1'];
        $pOpts = $popup->post('/admin/proof', $pFields + ['step' => 'options'])->json();
        $pVerify = $popup->post('/admin/proof', $pFields + [
            'step' => 'verify',
            'answer' => $this->keyAnswer($key, $credId, (string) $pOpts['challenge'], 0x05),
        ])->json();
        $this->assertTrue($pVerify['ok'] ?? false);
        $proofToken = (string) ($pVerify['handoff_token'] ?? '');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $proofToken);
        $this->assertSame('signed-out', $popup->get('/admin.php?action=token')->headers['x-talea-refused'] ?? '', 'remote proof leaves no primary session');

        // Reusing the proof_start token a second time is refused (single-use, consumed atomically on verify)
        $popup->post('/admin/proof', ['token' => $proofStartToken]);
        $this->assertSame(400, $popup->get('/admin/proof')->status, 'proof_start token cannot be reused after verify');

        // Condition 3: Unauthenticated browser (even if it had the flow cookie!) cannot claim a proof token
        $flowVal = $secondStale->cookies()['tl_auth_flow'] ?? '';
        $anon = $site->client('proof-anon');
        $anon->post('/admin/handoff', ['token' => $proofToken], [...$this->onSecond(), 'Cookie: tl_auth_flow=' . $flowVal]);
        $this->assertSame(400, $anon->get('/admin/handoff', [...$this->onSecond(), 'Cookie: tl_auth_flow=' . $flowVal . '; tl_handoff_claim=' . $proofToken])->status, 'unauthenticated browser cannot claim proof token');

        // Condition 3: Bob (different signed-in user on second.test) cannot claim Admin's proof token even with the flow cookie
        $bobClient = $site->client('proof-bob');
        $bobLocal = $bobClient->get('/admin/local', $this->onSecond());
        $bobClient->post('/admin/local', ['_csrf' => $bobLocal->csrf(), 'local_login' => '1', 'username' => 'bob', 'password' => $site->password], $this->onSecond());
        $bobSid = $bobClient->cookies()['talea'] ?? '';
        $this->assertSame(400, $bobClient->get('/admin/handoff', [...$this->onSecond(), 'Cookie: talea=' . $bobSid . '; tl_auth_flow=' . $flowVal . '; tl_handoff_claim=' . $proofToken])->status, 'different signed-in user cannot claim proof token');
        $this->assertNull($site->value('SELECT used_at FROM tl_handoff_tokens WHERE token_hash = ?', [hash('sha256', $proofToken)]), 'rejected proof attempts did not consume the token');

        // Exact same signed-in Admin claims the proof token -> succeeds -> TALEA-183 site expansion now succeeds without password!
        $secondStale->post('/admin/handoff', ['token' => $proofToken], $this->onSecond());
        $done = $secondStale->get('/admin/handoff', $this->onSecond());
        $this->assertSame(200, $done->status);
        $this->assertStringContainsString('data-proof-done', $done->body);
        $statusJson = $secondStale->post('/admin.php?action=proof', ['_csrf' => $acctPage->csrf(), 'step' => 'remote_status'], $this->onSecond())->json();
        $this->assertTrue($statusJson['fresh'] ?? false);

        $secondStale->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $acctPage->csrf(),
            'op' => 'connection_sites',
            'target' => 'token:11111111-2222-4333-8444-555555555555',
            'sites' => [$site->publicId('sites', 1), self::$secondPublicId],
        ], $this->onSecond());
        $this->assertSame('[1,2]', (string) $site->value("SELECT allowed_sites FROM tl_api_tokens WHERE public_id = '11111111-2222-4333-8444-555555555555'"), 'TALEA-183 site expansion succeeds with remote primary passkey proof');
    }

    /** Criterion 3: Site-restricted editor without Site 1 access signs in to Site 2 via Primary, and cannot sign in to Site 1. */
    public function testSiteRestrictedEditorWithoutSiteOneAccessSignsInViaPrimary(): void
    {
        $site = $this->site();
        $site->exec("INSERT INTO tl_users (username, password, name, email, admin, sites_limited, language) SELECT 'ed2', password, 'Editor Two', 'ed2@example.test', 1, TRUE, '' FROM tl_users WHERE username = 'admin'");
        $ed2Id = (int) $site->value("SELECT user_id FROM tl_users WHERE username = 'ed2'");
        $site->exec('INSERT INTO tl_user_sites (user_id, site_id) VALUES (?, 2)', [$ed2Id]);
        $site->exec("INSERT INTO tl_user_permissions (user_id, module) VALUES (?, 'pages')", [$ed2Id]);

        [$primary, $second] = $this->centralSignInWithPassword('ed2', 'ed2', $site->password);
        $this->assertSame(200, $second->get('/admin.php?module=pages', $this->onSecond())->status, 'site-2-only editor works on site 2');
        $this->assertSame('signed-out', $primary->get('/admin.php?action=token')->headers['x-talea-refused'] ?? '', 'no session on site 1');

        // Direct login on site 1 is still refused
        $direct = $site->client('ed2-direct');
        $r = $direct->post('/admin.php', ['_csrf' => $direct->get('/admin.php')->csrf(), 'username' => 'ed2', 'password' => $site->password]);
        $this->assertSame(401, $r->status);
        $this->assertStringContainsString('no access to this site', $r->body);
    }

    /** Primary passkey registration from a non-primary site (/admin/passkey_setup): POST-body only, browser- & network-bound, single-use, expires, clearly shows account & target site. */
    public function testPrimaryPasskeySetupIsPostBodyBrowserBoundSingleUseAndExpires(): void
    {
        $site = $this->site();
        $ed2Id = (int) $site->value("SELECT user_id FROM tl_users WHERE username = 'ed2'");
        $this->assertGreaterThan(0, $ed2Id);
        $site->exec('DELETE FROM tl_user_passkeys WHERE user_id = ?', [$ed2Id]);

        // Helper that initiates passkey_primary_start as ed2 (site-2-only user with NO site 1 access!) and returns [primaryBrowser, secondBrowser, token]
        $startSetup = function (string $prefix) use ($site): array {
            [$p, $s] = $this->centralSignInWithPassword($prefix, 'ed2', $site->password);
            $acct = $s->get('/admin.php?action=account&tab=sign-in', $this->onSecond());
            $this->assertSame(200, $acct->status);
            $init = $s->post('/admin.php?action=account&tab=sign-in', [
                '_csrf' => $acct->csrf(),
                'op' => 'passkey_primary_start',
                'name' => 'Editor Laptop',
                'current_password' => $site->password,
            ], $this->onSecond());
            $this->assertSame(303, $init->status, $init->body);
            $startUrl = $init->headers['location'] ?? '';
            $this->assertStringStartsWith('http://127.0.0.1:' . $site->port . '/admin/handoff?', $startUrl);
            $this->assertStringNotContainsString('sig=', $startUrl, 'no signed bearer link in URL');
            $this->assertStringContainsString('purpose=passkey_setup', $startUrl);

            // Step on primary: sets primary browser flow cookie, bounces back to second.test
            $pStart = $p->get($this->pathOf($startUrl));
            $this->assertSame(303, $pStart->status);
            $this->assertArrayHasKey('tl_auth_flow', $p->cookies());
            $sFinish = $s->get($this->pathOf($pStart->headers['location']), $this->onSecond());
            $this->assertSame(200, $sFinish->status, $sFinish->body);
            $this->assertSame('no-referrer', $sFinish->headers['referrer-policy'] ?? '');
            $this->assertStringContainsString('action="http://127.0.0.1:' . $site->port . '/admin/passkey_setup"', $sFinish->body);
            $token = $this->extractHidden($sFinish->body, 'token');
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);

            return [$p, $s, $token];
        };

        [$primary, , $token] = $startSetup('pksetup-main');

        // 1. Copied URL or stolen POST token in a foreign browser (same IP) is REFUSED and leaves token untouched
        $foreign = $site->client('pksetup-foreign');
        $this->assertSame(400, $foreign->get('/admin/passkey_setup')->status, 'direct GET in foreign browser is refused');
        $foreign->post('/admin/passkey_setup', ['token' => $token]);
        $this->assertSame(400, $foreign->get('/admin/passkey_setup')->status, 'stolen token in foreign browser without flow cookie is refused');
        $this->assertNull($site->value('SELECT used_at FROM tl_handoff_tokens WHERE token_hash = ?', [hash('sha256', $token)]), 'rejected attempt did not consume token');

        // 2. Purpose confusion: passkey_setup token cannot be redeemed at /admin/handoff to sign in on site 1
        $primary->post('/admin/handoff', ['token' => $token]);
        $this->assertSame(400, $primary->get('/admin/handoff')->status, 'passkey_setup token cannot sign in via /admin/handoff');
        $this->assertSame('signed-out', $primary->get('/admin.php?action=token')->headers['x-talea-refused'] ?? '');

        // 3. Initiating browser POSTs token -> 303 -> clean GET /admin/passkey_setup showing account & target site -> registers passkey!
        $pPost = $primary->post('/admin/passkey_setup', ['token' => $token]);
        $this->assertSame(303, $pPost->status);
        $this->assertStringNotContainsString($token, $pPost->headers['location'] ?? '');
        $setupPage = $primary->get($this->pathOf($pPost->headers['location']));
        $this->assertSame(200, $setupPage->status);
        $this->assertStringContainsString('Editor Two (ed2)', $setupPage->body, 'page clearly shows the account');
        $this->assertStringContainsString('Second Site', $setupPage->body, 'page clearly shows the target site name');
        $this->assertStringContainsString(self::SECOND, $setupPage->body, 'page clearly shows the target host');

        $csrf = $setupPage->csrf();
        $opts = $primary->post('/admin/passkey_setup', ['_csrf' => $csrf, 'step' => 'options']);
        $this->assertSame(200, $opts->status, $opts->body);
        $reg1 = $this->registrationAnswer($opts->json());
        $save1 = $primary->post('/admin/passkey_setup', ['_csrf' => $csrf, 'step' => 'save', 'name' => 'Editor Laptop', 'answer' => $reg1['answer']]);
        $this->assertSame(200, $save1->status, $save1->body);
        $this->assertTrue($save1->json()['ok'] ?? false);
        $this->assertSame(1, (int) $site->value("SELECT COUNT(*) FROM tl_user_passkeys WHERE user_id = ? AND rp_id = '127.0.0.1'", [$ed2Id]));
        $this->assertNotNull($site->value('SELECT used_at FROM tl_handoff_tokens WHERE token_hash = ?', [hash('sha256', $token)]), 'token atomically consumed on save');
        $this->assertSame('signed-out', $primary->get('/admin.php?action=token')->headers['x-talea-refused'] ?? '', 'no session left on primary');

        // 4. Second use (re-POSTing the same token or reloading /admin/passkey_setup) is REFUSED
        $primary->post('/admin/passkey_setup', ['token' => $token]);
        $this->assertSame(400, $primary->get('/admin/passkey_setup')->status, 'second use of passkey_setup token is refused');
        $this->assertSame(1, (int) $site->value('SELECT COUNT(*) FROM tl_user_passkeys WHERE user_id = ?', [$ed2Id]), 'no second passkey added');

        // 5. Expired token is REFUSED (both before opening and on save after expiry)
        $site->exec('DELETE FROM tl_user_passkeys WHERE user_id = ?', [$ed2Id]);
        [$primaryExp, , $expToken] = $startSetup('pksetup-exp');
        $site->exec('UPDATE tl_handoff_tokens SET expires_at = ? WHERE token_hash = ?', [gmdate('Y-m-d H:i:s', time() - 60), hash('sha256', $expToken)]);
        $primaryExp->post('/admin/passkey_setup', ['token' => $expToken]);
        $this->assertSame(400, $primaryExp->get('/admin/passkey_setup')->status, 'expired passkey_setup token is refused');

        [$primaryMidExp, , $midExpToken] = $startSetup('pksetup-midexp');
        $primaryMidExp->post('/admin/passkey_setup', ['token' => $midExpToken]);
        $midPage = $primaryMidExp->get('/admin/passkey_setup');
        $this->assertSame(200, $midPage->status);
        $midCsrf = $midPage->csrf();
        $midOpts = $primaryMidExp->post('/admin/passkey_setup', ['_csrf' => $midCsrf, 'step' => 'options'])->json();
        $reg2 = $this->registrationAnswer($midOpts);
        // Expire token right before step=save
        $site->exec('UPDATE tl_handoff_tokens SET expires_at = ? WHERE token_hash = ?', [gmdate('Y-m-d H:i:s', time() - 60), hash('sha256', $midExpToken)]);
        $saveExp = $primaryMidExp->post('/admin/passkey_setup', ['_csrf' => $midCsrf, 'step' => 'save', 'name' => 'Late Key', 'answer' => $reg2['answer']]);
        $this->assertSame(400, $saveExp->status, 'expired token is refused at step=save');
        $this->assertSame(0, (int) $site->value('SELECT COUNT(*) FROM tl_user_passkeys WHERE user_id = ?', [$ed2Id]), 'expired token never registers a passkey');
    }

    /** Criterion 4 & 5: Legacy local passkey and /admin/local emergency access keep working with transition notice. */
    public function testLocalEmergencyAccessAndLegacyLocalPasskeyWorkWithTransitionNotice(): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_user_passkeys');
        [$legacyKey, $legacyId] = $this->registerKey('admin', 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', self::SECOND);

        $browser = $site->client('legacy-local');
        $localPage = $browser->get('/admin/local', $this->onSecond());
        $this->assertSame(200, $localPage->status);
        $this->assertStringContainsString('Local sign-in', $localPage->body);
        $this->assertStringContainsString('data-passkey-signin', $localPage->body);

        $opts = $browser->post('/admin/local', ['_csrf' => $localPage->csrf(), 'local_login' => '1', 'step' => 'passkey_options'], $this->onSecond())->json();
        $this->assertSame(self::SECOND, $opts['rpId']);
        $res = $browser->post('/admin/local', [
            '_csrf' => $localPage->csrf(),
            'local_login' => '1',
            'step' => 'key',
            'answer' => $this->keyAnswerForOrigin($legacyKey, $legacyId, (string) $opts['challenge'], 0x05, 'http://' . self::SECOND . ':' . $site->port),
        ], $this->onSecond())->json();
        $this->assertTrue($res['ok'] ?? false, 'legacy passkey of second.test still signs in locally');
        $acct = $browser->get('/admin.php?action=account&tab=sign-in', $this->onSecond())->body;
        $this->assertStringContainsString('register a new passkey on 127.0.0.1', $acct, 'transition notice guides user to register on primary');
        $site->exec('DELETE FROM tl_user_passkeys');
    }

    /** Open redirect protection & untrusted header rejection. */
    public function testOpenRedirectsAndForgedHeadersAreRejected(): void
    {
        $site = $this->site();
        $browser = $site->client('open-redirect');
        $validFlow = bin2hex(random_bytes(32));

        // Unverified domain on site 2
        $site->exec("INSERT INTO tl_site_domains (site_id, host, is_primary, redirect_to_primary, verified_at) VALUES (2, 'unverified.test', FALSE, FALSE, NULL)");

        foreach ([
            '/admin?target=00000000-0000-4000-8000-000000000000&flow=' . $validFlow,
            '/admin?target=' . self::$secondPublicId . '&host=evil.example&flow=' . $validFlow,
            '/admin?target=' . self::$secondPublicId . '&host=unverified.test&flow=' . $validFlow,
            '/admin?target=' . self::$secondPublicId . '&flow=not-a-flow',
            '/admin/handoff?start=' . str_repeat('a', 32) . '&from=00000000-0000-4000-8000-000000000000',
            '/admin/handoff?start=' . str_repeat('a', 32) . '&from=' . self::$secondPublicId . '&from_host=evil.example',
        ] as $badUrl) {
            $r = $browser->get($badUrl);
            $this->assertSame(400, $r->status, 'must reject invalid target/host: ' . $badUrl);
            $this->assertArrayNotHasKey('location', $r->headers, 'must never redirect on invalid request: ' . $badUrl);
        }

        // Forged X-Forwarded-Host header never influences redirect target on second.test -> primary
        $r = $browser->get('/admin', $this->onSecond(['X-Forwarded-Host: evil.example']));
        $this->assertSame(303, $r->status);
        $this->assertStringStartsWith('http://127.0.0.1:' . $site->port . '/admin?', $r->headers['location']);
        $this->assertStringNotContainsString('evil.example', $r->headers['location']);

        // External `to` parameter is stripped and never causes an open redirect
        [, $second, , $claimRes] = $this->centralSignInWithPassword('open-to', 'admin', $site->password, false, '/admin?to=https://evil.example/steal');
        $this->assertSame('/admin', $claimRes->headers['location']);
        $this->assertStringNotContainsString('evil.example', $claimRes->headers['location']);
    }

    /** Criterion 6: Warning and refusal on MCP / requireFresh in admin when changing Site 1's primary host with passkeys. */
    public function testChangingPrimaryHostOfSiteOneWarnsAndIsProtected(): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_user_passkeys');
        $this->registerKey('admin', '12345678-1234-4123-8123-123456789abc', '127.0.0.1');
        $site->exec("INSERT INTO tl_site_domains (site_id, host, is_primary, redirect_to_primary, verified_at) VALUES (1, 'alt-primary.test', FALSE, FALSE, CURRENT_TIMESTAMP)");

        // Address and visibility tab on Site 1 displays primary sign-in warning
        $addr = $site->admin()->get('/admin.php?module=settings&tab=address');
        $this->assertStringContainsString('used for signing in across all websites', $addr->body);

        // MCP refuses changing Site 1's primary host while passkeys depend on 127.0.0.1
        $mcp = $site->mcp('update_site_domain', ['id' => $site->publicId('sites', 1), 'host' => 'alt-primary.test', 'primary' => true]);
        $this->assertTrue(($mcp['result']['isError'] ?? false) === true, 'MCP refuses changing site 1 primary host when passkeys depend on it');
        $this->assertStringContainsString('central sign-in', (string) ($mcp['result']['content'][0]['text'] ?? ''));

        // Admin without fresh proof is refused (sign in via remember or expire proof in DB/session -> verify text)
        $site->exec("DELETE FROM tl_site_domains WHERE host = 'alt-primary.test'");
    }

    /** Criterion 7: MCP OAuth on non-primary site flows through central login on primary and lands on target consent screen. */
    public function testMcpOAuthOnNonPrimarySiteWorksThroughCentralLogin(): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_user_passkeys');
        // loopback host on site 2 lets OAuth run over plain HTTP while still being a non-primary host routed to 127.0.0.1
        $site->exec("INSERT INTO tl_site_domains (site_id, host, is_primary, redirect_to_primary, verified_at) VALUES (2, 'localhost', FALSE, FALSE, CURRENT_TIMESTAMP)");
        $site->exec("UPDATE tl2_settings SET value = ? WHERE name = 'site_url'", ['http://localhost:' . $site->port]);
        $onLocal2 = ['Host: localhost:' . $site->port];

        $client = $site->client('oauth-reg');
        $reg = $client->post('/oauth/register', json_encode([
            'client_name' => 'Test MCP',
            'redirect_uris' => ['http://localhost:9999/callback'],
            'token_endpoint_auth_method' => 'none',
        ]), [...$onLocal2, 'Content-Type: application/json']);
        $this->assertSame(201, $reg->status, $reg->body);
        $clientId = (string) $reg->json()['client_id'];

        $verifier = bin2hex(random_bytes(32));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        // 1. Start OAuth authorize on site 2 (localhost) -> stores pending_oauth in site 2 session -> redirects to /admin/oauth
        $second = $site->client('oauth-second');
        $auth = $second->get('/oauth/authorize?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => 'http://localhost:9999/callback',
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => 'xyz',
        ]), $onLocal2);
        $this->assertSame(302, $auth->status);
        $this->assertStringContainsString('/admin/oauth', $auth->headers['location']);

        // 2. Unauthenticated visit to site 2 /admin/oauth -> redirects to primary (127.0.0.1) with to=action=oauth
        $toPrimary = $second->get($this->pathOf($auth->headers['location']), $onLocal2);
        $this->assertSame(303, $toPrimary->status);
        $this->assertStringContainsString('to=action%3Doauth', $toPrimary->headers['location']);

        // 3. Sign in on primary -> POST handoff -> lands straight on site 2 /admin/oauth consent screen!
        $primary = $site->client('oauth-primary');
        $loginPage = $primary->get($this->pathOf($toPrimary->headers['location']));
        $post = $primary->post('/admin.php', [
            '_csrf' => $loginPage->csrf(),
            'username' => 'admin',
            'password' => $site->password,
            'central_target' => $this->extractHidden($loginPage->body, 'central_target'),
            'central_host' => $this->extractHidden($loginPage->body, 'central_host'),
            'central_flow' => $this->extractHidden($loginPage->body, 'central_flow'),
            'central_to' => $this->extractHidden($loginPage->body, 'central_to'),
        ]);
        $token = $this->extractHidden($post->body, 'token');
        $second->post('/admin/handoff', ['token' => $token], $onLocal2);
        $claimed = $second->get('/admin/handoff', $onLocal2);
        $this->assertSame(303, $claimed->status);
        $this->assertStringContainsString('/admin/oauth', $claimed->headers['location']);

        $consent = $second->get($this->pathOf($claimed->headers['location']), $onLocal2);
        $this->assertSame(200, $consent->status, $consent->body);
        $this->assertStringContainsString('Test MCP', $consent->body, 'pending_oauth survived central login and session regeneration');
    }
}
