<?php

declare(strict_types=1);

namespace Talea\Tests\Site\Multisite;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Connections\ConnectionHelpers;
use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * End-to-end multisite MCP per-connection site selection (TALEA-183):
 *  - OAuth consent shows only sites the user may manage, pre-selects only the called site, requires >= 1, validates server-side.
 *  - Refresh preserves allowed_sites.
 *  - Enforcement across Server::user(), Server::onSite(), run_* runners, list_owner_sites, SiteTools, FleetTools,
 *    MediaUsage / list_media_without_alt, AgentJournal undo/sessions, UploadLinks, Confirmations, and combined monthly report.
 *  - Intersection with user site rights (later revocation drops token access immediately).
 *  - Fail closed on empty or malformed allowed_sites.
 *  - Legacy tokens (NULL) stay unrestricted until changed in My account.
 *  - My account retroactive editing for both OAuth apps and personal tokens (own tokens only, CSRF, allowed sites only, immediate effect).
 */
#[Group('site')]
final class McpSiteSelectionTest extends SiteTestCase
{
    use ConnectionHelpers;

    private static string $first = '';
    private static string $second = '';
    private static string $third = '';
    private static string $oauthAccess = '';
    private static string $oauthRefresh = '';
    private static string $oauthClient = '';
    private static string $editorPassword = 'editor-pass-12345';

    protected static function siteOptions(): array
    {
        return ['env' => ['TALEA_MULTISITE' => '1', 'TALEA_BACKGROUND' => '0', 'TALEA_TRUSTED_PROXIES' => '127.0.0.1']];
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function call(string $tool, array $arguments = [], ?string $token = null, string $host = ''): array
    {
        $site = $this->site();
        if ($host === '') {
            $result = $site->mcpConfirmed($tool, $arguments, $token)['result'] ?? [];

            return ['error' => ($result['isError'] ?? false) === true, 'text' => (string) ($result['content'][0]['text'] ?? '')];
        }
        $raw = $this->mcpOnHost($host, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments ?: new \stdClass()]], $token ?? $site->mcpToken);
        $result = (array) ($raw->json()['result'] ?? []);

        return ['status' => $raw->status, 'error' => ($result['isError'] ?? false) === true, 'text' => (string) ($result['content'][0]['text'] ?? '')];
    }

    /** @param array<string, mixed> $payload */
    private function mcpOnHost(string $host, array $payload, string $token): \Talea\Tests\Site\Support\Response
    {
        $headers = ['Authorization: Bearer ' . $token, 'Content-Type: application/json'];
        if ($host !== '') {
            $headers[] = 'Host: ' . $host;
            $headers[] = 'X-Forwarded-Proto: https';
        }

        return $this->site()->client('mcp-host')->post('/mcp', (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $headers);
    }

    private function authorizeAndGetConsent(Http $browser, string $client, string $state): \Talea\Tests\Site\Support\Response
    {
        $browser->get('/oauth/authorize?response_type=code&client_id=' . $client . '&redirect_uri=' . self::REDIRECT_URI
            . '&code_challenge=' . $this->pkceChallenge() . '&code_challenge_method=S256&state=' . $state);

        return $browser->get('/admin.php?action=oauth');
    }

    public function testSetupThreeSitesAndVerifyLegacyTokenStaysUnrestricted(): void
    {
        $site = $this->site();
        $this->assertStringContainsString('exit:0', (string) shell_exec('cd ' . escapeshellarg($site->root) . ' && TALEA_MULTISITE=1 ' . escapeshellarg(PHP_BINARY) . ' bin/migrate 2>&1; echo "exit:$?"'));
        $site->signIn($site->admin());

        self::$first = (string) $site->value('SELECT public_id FROM tl_sites WHERE site_id = 1');
        self::$second = $site->mcpResult('create_site', ['name' => 'Second Site'])['site']['id'];
        self::$third = $site->mcpResult('create_site', ['name' => 'Third Secret Site'])['site']['id'];

        $this->call('add_site_domain', ['id' => self::$second, 'host' => 'second.test']);
        $this->call('add_site_domain', ['id' => self::$third, 'host' => 'third.test']);
        $this->assertStringContainsString('site tl2_: ready', $site->cli(['system/docker.php', 'cron'], ['TALEA_MULTISITE' => '1', 'TALEA_BACKGROUND' => '0']));
        $this->call('update_site', ['id' => self::$second, 'status' => 'live']);
        $this->call('update_site', ['id' => self::$third, 'status' => 'live']);

        // Legacy token (allowed_sites IS NULL) reaches all three sites and can list all three
        $this->assertNull($site->value('SELECT allowed_sites FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', $site->mcpToken)]));
        $listed = array_column($site->mcpResult('list_owner_sites')['sites'], 'id');
        $this->assertSame([self::$first, self::$second, self::$third], $listed);
    }

    public function testOAuthConsentPreselectsCalledSiteValidatesServerSideAndRefreshKeepsSelection(): void
    {
        $site = $this->site();
        $admin = $site->admin();
        $client = $this->registerClient();
        self::$oauthClient = $client;

        $page = $this->authorizeAndGetConsent($admin, $client, 'sel');
        $this->assertStringContainsString('Which sites may this connection access?', $page->body);
        $this->assertMatchesRegularExpression('/value="' . preg_quote(self::$first, '/') . '" checked/', $page->body, 'only called site is pre-checked');
        $this->assertDoesNotMatchRegularExpression('/value="' . preg_quote(self::$second, '/') . '" checked/', $page->body);
        $this->assertDoesNotMatchRegularExpression('/value="' . preg_quote(self::$third, '/') . '" checked/', $page->body);

        // 0 sites selected -> refused, no code issued
        $empty = $admin->post('/admin.php?action=oauth', ['_csrf' => $page->csrf(), 'request' => $page->field('request'), 'allow' => '1', 'access' => 'full', 'tool_set' => 'all', 'current_password' => $site->password]);
        $this->assertSame('', $empty->redirect);
        $this->assertStringContainsString('Select at least one site.', $empty->body);
        $this->assertSame(0, (int) $site->value('SELECT COUNT(*) FROM tl_oauth_codes WHERE client_id = ?', [$client]));

        // Bogus / unknown site ID -> refused, no code issued
        $bogus = $admin->post('/admin.php?action=oauth', ['_csrf' => $page->csrf(), 'request' => $page->field('request'), 'allow' => '1', 'access' => 'full', 'tool_set' => 'all', 'sites' => [self::$first, '99999999-9999-4999-8999-999999999999'], 'current_password' => $site->password]);
        $this->assertSame('', $bogus->redirect);
        $this->assertStringContainsString('not available to your account', $bogus->body);
        $this->assertSame(0, (int) $site->value('SELECT COUNT(*) FROM tl_oauth_codes WHERE client_id = ?', [$client]));

        // Valid selection: Site 1 + Site 2 (not Site 3)
        $approved = $admin->post('/admin.php?action=oauth', ['_csrf' => $page->csrf(), 'request' => $page->field('request'), 'allow' => '1', 'access' => 'full', 'tool_set' => 'all', 'sites' => [self::$first, self::$second], 'current_password' => $site->password]);
        $this->assertSame(1, preg_match('/code=([a-f0-9]+)/', $approved->redirect, $m), 'redirect contains code: ' . $approved->redirect);
        $this->assertSame('[1,2]', $site->value('SELECT allowed_sites FROM tl_oauth_codes WHERE client_id = ?', [$client]));

        $tokens = $this->exchangeCode($client, $m[1]);
        $access = (string) ($tokens['access_token'] ?? '');
        $refresh = (string) ($tokens['refresh_token'] ?? '');
        $this->assertNotSame('', $access);
        $this->assertNotSame('', $refresh);
        $this->assertSame('[1,2]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', $access)]));
        $this->assertSame('[1,2]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', $refresh)]));

        // Refresh rotates tokens and preserves allowed_sites
        $refreshed = (array) $site->client('oauth')->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => $client])->json();
        self::$oauthAccess = (string) ($refreshed['access_token'] ?? '');
        self::$oauthRefresh = (string) ($refreshed['refresh_token'] ?? '');
        $this->assertNotSame('', self::$oauthAccess);
        $this->assertSame('[1,2]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', self::$oauthAccess)]));
        $this->assertSame('[1,2]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', self::$oauthRefresh)]));
    }

    public function testEnforcementAcrossServerUserOnSiteRunnersSiteToolsAndFailClosed(): void
    {
        $site = $this->site();
        $token = self::$oauthAccess; // allowed: [1, 2]

        // Called site: allowed on Site 1 and Site 2, 401 on unselected Site 3
        $this->assertSame(200, $this->mcpOnHost('', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $token)->status);
        $this->assertSame(200, $this->mcpOnHost('second.test', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $token)->status);
        $this->assertSame(401, $this->mcpOnHost('third.test', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $token)->status, 'unselected called site returns 401');

        // onSite(): works on Site 2, answers like unknown site on Site 3 (read and write)
        $this->assertFalse($this->call('create_page', ['title' => 'Allowed S2', 'visible' => false, 'site' => self::$second], $token)['error']);
        foreach ([['list_pages', ['site' => self::$third]], ['create_page', ['title' => 'Blocked S3', 'visible' => false, 'site' => self::$third]]] as [$tool, $args]) {
            $r = $this->call($tool, $args, $token);
            $this->assertTrue($r['error'], $tool);
            $this->assertStringContainsString('Unknown site', $r['text']);
        }
        $this->assertSame(0, (int) $site->value("SELECT COUNT(*) FROM tl3_pages WHERE title = 'Blocked S3'"));

        // Runners (run_read_tool, run_tool, run_destructive_tool) enforce allowed_sites too
        $this->assertTrue($this->call('run_read_tool', ['name' => 'list_pages', 'arguments' => new \stdClass(), 'site' => self::$third], $token)['error']);
        $this->assertStringContainsString('Unknown site', $this->call('run_read_tool', ['name' => 'list_pages', 'arguments' => new \stdClass(), 'site' => self::$third], $token)['text']);
        $this->assertStringContainsString('Unknown site', $this->call('run_tool', ['name' => 'create_page', 'arguments' => ['title' => 'Runner S3', 'visible' => false], 'site' => self::$third], $token)['text']);
        $this->assertStringContainsString('Unknown site', $this->call('run_tool', ['name' => 'create_page', 'arguments' => ['title' => 'Runner Inner S3', 'visible' => false, 'site' => self::$third]], $token)['text']);
        $this->assertStringContainsString('Unknown site', $this->call('run_destructive_tool', ['name' => 'trash_page', 'arguments' => ['id' => '11111111-1111-4111-8111-111111111111'], 'site' => self::$third], $token)['text']);
        $this->assertFalse($this->call('run_read_tool', ['name' => 'list_pages', 'arguments' => new \stdClass(), 'site' => self::$second], $token)['error']);

        // list_owner_sites lists ONLY selected sites (and omits redirect_to/look_parent to unselected Site 3)
        $site->exec('UPDATE tl_sites SET look_parent_id = 3 WHERE site_id = 2');
        $listed = json_decode($this->call('list_owner_sites', [], $token)['text'], true)['sites'];
        $this->assertSame([self::$first, self::$second], array_column($listed, 'id'));
        $this->assertNull($listed[1]['look_parent'], 'look_parent pointing to unselected site is not leaked');
        $site->exec('UPDATE tl_sites SET look_parent_id = NULL WHERE site_id = 2');

        // SiteTools: create_site & transfer_site refused (and omitted from tools/list); managing unselected Site 3 refused as unknown
        $listedToolNames = array_column((array) ($site->mcpRaw('{"jsonrpc":"2.0","id":1,"method":"tools/list"}', $token)['result']['tools'] ?? []), 'name');
        $this->assertNotContains('create_site', $listedToolNames);
        $this->assertNotContains('transfer_site', $listedToolNames);

        $this->assertTrue($this->call('create_site', ['name' => 'Forbidden New Site'], $token)['error']);
        $this->assertSame(0, (int) $site->value("SELECT COUNT(*) FROM tl_sites WHERE name = 'Forbidden New Site'"));
        $this->assertTrue($this->call('transfer_site', ['id' => self::$second, 'owner' => '11111111-1111-4111-8111-111111111111'], $token)['error']);

        foreach ([
            ['update_site', ['id' => self::$third, 'name' => 'Hacked']],
            ['update_site', ['id' => self::$second, 'status' => 'archived', 'redirect_to' => self::$third]],
            ['set_look_parent', ['id' => self::$third, 'parent' => self::$first]],
            ['set_look_parent', ['id' => self::$second, 'parent' => self::$third]],
            ['trash_site', ['id' => self::$third]],
            ['add_site_domain', ['id' => self::$third, 'host' => 'hack.test']],
            ['update_site_domain', ['id' => self::$third, 'host' => 'third.test', 'primary' => true]],
            ['remove_site_domain', ['id' => self::$third, 'host' => 'third.test']],
        ] as [$tool, $args]) {
            $r = $this->call($tool, $args, $token);
            $this->assertTrue($r['error'], $tool);
            $this->assertStringContainsString('No such site', $r['text'], $tool);
        }
        // Managing a selected site still works
        $this->assertFalse($this->call('update_site', ['id' => self::$second, 'name' => 'Second Renamed'], $token)['error']);

        // Fail closed: empty or corrupt allowed_sites denies every site (401)
        foreach (['[]', 'broken-json', '["1"]', '[0]'] as $i => $corrupt) {
            $badToken = 'talea_' . bin2hex(random_bytes(24));
            $site->exec("INSERT INTO tl_api_tokens (user_id, name, token_hash, access, allowed_sites, created_at) SELECT user_id, ?, ?, 'full', ?, NOW() FROM tl_users WHERE username = 'admin'", ['Bad ' . $i, hash('sha256', $badToken), $corrupt]);
            $this->assertSame(401, $this->mcpOnHost('', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $badToken)->status, "fail closed for {$corrupt}");
        }
    }

    public function testCrossSitePathsFleetMediaUndoUploadLinksConfirmationsAndReports(): void
    {
        $site = $this->site();
        $token = self::$oauthAccess; // [1, 2]

        // 1. Fleet tools: blocked on unselected Site 3 via `site` argument
        $site->exec("UPDATE tl_settings SET value = CONCAT(value, ',fleet') WHERE name = 'extensions' AND value NOT LIKE '%fleet%'");
        $site->exec("UPDATE tl3_settings SET value = CONCAT(value, ',fleet') WHERE name = 'extensions' AND value NOT LIKE '%fleet%'");
        $this->assertFalse($this->call('list_sites', [], $token)['error']);
        $fleetS3 = $this->call('list_sites', ['site' => self::$third], $token);
        $this->assertTrue($fleetS3['error']);
        $this->assertStringContainsString('Unknown site', $fleetS3['text']);

        // 2. Media usage: file used only on unselected Site 3 cannot be deleted AND Site 3's name/page title is redacted
        $relPath = 'media/2026/12/secret-s3.png';
        $absPath = $site->root . '/' . $relPath;
        if (!is_dir(dirname($absPath))) {
            mkdir(dirname($absPath), 0o775, true);
        }
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        file_put_contents($absPath, $png);
        $site->exec("INSERT INTO tl_media (owner_id, name, image_path, thumb_path, image_width, image_height, image_size, created_at) SELECT user_id, '', ?, ?, 1, 1, 68, NOW() FROM tl_users WHERE username = 'admin'", [$relPath, $relPath]);
        $mediaPublicId = (string) $site->value('SELECT public_id FROM tl_media WHERE image_path = ?', [$relPath]);
        $site->exec("INSERT INTO tl3_pages (title, slug, text, visible, updated_at) VALUES ('Top Secret S3 Page', 'secret-s3', ?, TRUE, NOW())", ['<img src="/' . $relPath . '">']);

        $del = $this->call('delete_media', ['id' => $mediaPublicId], $token);
        $this->assertTrue($del['error'], 'media used on unselected site cannot be deleted');
        $this->assertStringNotContainsString('Third Secret Site', $del['text']);
        $this->assertStringNotContainsString('Top Secret S3 Page', $del['text']);
        $this->assertStringContainsString('another site', $del['text']);

        $noAlt = $this->call('list_media_without_alt', [], $token)['text'];
        $this->assertStringNotContainsString('Third Secret Site', $noAlt);
        $this->assertStringNotContainsString('Top Secret S3 Page', $noAlt);
        $this->assertStringContainsString('another site', $noAlt);

        // 3. Undo: session touching Site 3 is hidden from list_agent_sessions and refused by undo_agent_session
        $site->exec("UPDATE tl_agent_sessions SET last_at = '2000-01-01 00:00:00'");
        $site->mcpResult('create_page', ['title' => 'Session On S3', 'visible' => false, 'site' => self::$third]); // unrestricted admin token
        $s3SessionId = (int) $site->value('SELECT MAX(id) FROM tl_agent_sessions');

        $sessions = json_decode($this->call('list_agent_sessions', ['limit' => 50], $token)['text'], true)['sessions'];
        $this->assertNotContains($s3SessionId, array_column($sessions, 'id'), 'session touching Site 3 is hidden');

        $undoS3 = $this->call('undo_agent_session', ['id' => $s3SessionId, 'confirm' => true], $token);
        $this->assertTrue($undoS3['error']);
        $this->assertStringContainsString('does not exist', $undoS3['text']);
        $this->assertSame(1, (int) $site->value("SELECT COUNT(*) FROM tl3_pages WHERE title = 'Session On S3'"), 'Site 3 row was not undone');

        // 4. Combined monthly report on Site 1 filters by site_id (not name), strips internal site_id, and fails closed on legacy reports without site_id
        $site->exec("UPDATE tl_sites SET name = 'Second Renamed' WHERE site_id = 3");
        try {
            $reportJson = json_encode([
                'month' => '2025-01',
                'sites' => [
                    ['site_id' => 2, 'name' => 'Second Renamed', 'visits' => 10],
                    ['site_id' => 3, 'name' => 'Second Renamed', 'visits' => 99],
                ],
            ], JSON_THROW_ON_ERROR);
            $site->exec("UPDATE tl_sites SET created_at = '2024-01-01 00:00:00' WHERE site_id = 1");
            $site->exec("DELETE FROM tl_monthly_reports WHERE month IN ('2025-01', '2024-12')");
            $site->exec("INSERT INTO tl_monthly_reports (public_id, month, data, created_at) VALUES ('11111111-1111-4111-8111-111111111111', '2025-01', ?, NOW())", [$reportJson]);

            $rep = json_decode($this->call('get_monthly_report', ['month' => '2025-01'], $token)['text'], true);
            $this->assertCount(1, $rep['report']['sites'] ?? [], 'unselected same-named site is excluded');
            $this->assertSame('Second Renamed', $rep['report']['sites'][0]['name'] ?? null);
            $this->assertSame(10, $rep['report']['sites'][0]['visits'] ?? null);
            $this->assertArrayNotHasKey('site_id', $rep['report']['sites'][0], 'internal site_id is not exposed in MCP output');

            $unrestrictedRep = $site->mcpResult('get_monthly_report', ['month' => '2025-01']);
            $this->assertSame([10, 99], array_column($unrestrictedRep['report']['sites'] ?? [], 'visits'));
            foreach ($unrestrictedRep['report']['sites'] as $entry) {
                $this->assertArrayNotHasKey('site_id', $entry, 'internal site_id is also stripped for unrestricted connections');
            }

            // Legacy report without site_id: omitted for restricted token (fail closed), still visible for unrestricted token
            $legacyJson = json_encode([
                'month' => '2024-12',
                'sites' => [
                    ['name' => 'Second Renamed', 'visits' => 15],
                    ['name' => 'Third Secret Site', 'visits' => 88],
                ],
            ], JSON_THROW_ON_ERROR);
            $site->exec("INSERT INTO tl_monthly_reports (public_id, month, data, created_at) VALUES ('22222222-2222-4222-8222-222222222222', '2024-12', ?, NOW())", [$legacyJson]);

            $legacyRestricted = json_decode($this->call('get_monthly_report', ['month' => '2024-12'], $token)['text'], true);
            $this->assertSame([], $legacyRestricted['report']['sites'] ?? null, 'legacy report entries without site_id are omitted for restricted connections');

            $legacyUnrestricted = $site->mcpResult('get_monthly_report', ['month' => '2024-12']);
            $this->assertSame(['Second Renamed', 'Third Secret Site'], array_column($legacyUnrestricted['report']['sites'] ?? [], 'name'));
        } finally {
            $site->exec("UPDATE tl_sites SET name = 'Third Secret Site' WHERE site_id = 3");
        }

        // 5. Upload links & Confirmations: created on Site 2, then Site 2 is removed via My account -> both fail immediately
        $uploadReq = json_decode($this->call('request_upload', ['files' => [['filename' => 'photo.png', 'alt' => 'P']], 'site' => self::$second], $token)['text'], true);
        $uploadPath = (string) parse_url((string) ($uploadReq['uploads'][0]['upload_url'] ?? ''), PHP_URL_PATH);
        $this->assertStringStartsWith('/mcp/upload/', $uploadPath);

        // Request confirmation code on Site 2 for delete_enquiry
        $site->exec("INSERT INTO tl2_enquiries (form, page, email, data, status, created_at) VALUES ('Contact', '/contact', 'c@example.test', '[]', 0, NOW())");
        $enqPublicId = (string) $site->value('SELECT public_id FROM tl2_enquiries ORDER BY enquiry_id DESC LIMIT 1');
        $firstConfirm = json_decode((string) ($site->mcp('delete_enquiry', ['id' => $enqPublicId, 'site' => self::$second], $token)['result']['content'][0]['text'] ?? ''), true);
        $confirmCode = (string) ($firstConfirm['confirmation'] ?? '');
        $this->assertNotSame('', $confirmCode);

        // Now restrict the OAuth app in My account to Site 1 ONLY -> immediate effect!
        $admin = $site->admin();
        $accPage = $admin->get('/admin.php?action=account&tab=claude');
        $saveResp = $admin->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $accPage->csrf(),
            'op' => 'connection_sites',
            'target' => 'app:' . self::$oauthClient,
            'sites' => [self::$first],
        ]);
        $this->assertSame(302, $saveResp->status);
        $this->assertSame('[1]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', $token)]));

        // Upload link on Site 2 is now rejected with 403
        $putResp = $site->client('upload')->put($uploadPath, $png, ['Host: second.test', 'X-Forwarded-Proto: https', 'Content-Type: image/png']);
        $this->assertSame(403, $putResp->status, 'upload link rejected once site removed from token');

        // Replaying the confirmation code on Site 2 is now rejected as Unknown site
        $replayConfirm = $site->mcp('delete_enquiry', ['id' => $enqPublicId, 'site' => self::$second, 'confirmation' => $confirmCode], $token)['result'] ?? [];
        $this->assertTrue(($replayConfirm['isError'] ?? false) === true);
        $this->assertStringContainsString('Unknown site', (string) ($replayConfirm['content'][0]['text'] ?? ''));
        $this->assertSame(1, (int) $site->value('SELECT COUNT(*) FROM tl2_enquiries WHERE public_id = ?', [$enqPublicId]), 'enquiry on Site 2 untouched');

        // Refresh after My account change keeps the new [1] selection
        $refreshed2 = (array) $site->client('oauth')->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => self::$oauthRefresh, 'client_id' => self::$oauthClient])->json();
        $newAccess = (string) ($refreshed2['access_token'] ?? '');
        $this->assertSame('[1]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', $newAccess)]));
        $this->assertStringContainsString('Unknown site', $this->call('list_pages', ['site' => self::$second], $newAccess)['text']);
    }

    public function testIntersectionWithUserSiteRightsAndMyAccountEditingOwnTokensOnly(): void
    {
        $site = $this->site();
        // Create limited editor allowed ONLY on Site 1 and Site 2 (NOT Site 3)
        $site->exec("INSERT INTO tl_users (username, password, email, admin, sites_limited) VALUES ('siteeditor', ?, 'siteeditor@example.test', 1, TRUE)", [password_hash(self::$editorPassword, PASSWORD_DEFAULT)]);
        $editorId = (int) $site->value("SELECT user_id FROM tl_users WHERE username = 'siteeditor'");
        $site->exec('INSERT INTO tl_user_sites (user_id, site_id) VALUES (?, 1), (?, 2)', [$editorId, $editorId]);
        $site->exec("INSERT INTO tl_user_permissions (user_id, module) VALUES (?, 'pages')", [$editorId]);

        $editorBrowser = $site->client('editor');
        $site->signIn($editorBrowser, 'siteeditor', self::$editorPassword);

        // Editor OAuth consent sees ONLY Site 1 and Site 2 (never Site 3)
        $editorClient = $this->registerClient();
        $consent = $this->authorizeAndGetConsent($editorBrowser, $editorClient, 'ed');
        $this->assertStringContainsString(self::$first, $consent->body);
        $this->assertStringContainsString(self::$second, $consent->body);
        $this->assertStringNotContainsString(self::$third, $consent->body, 'disallowed site is not offered');

        // Editor submitting disallowed Site 3 is rejected server-side
        $tampered = $editorBrowser->post('/admin.php?action=oauth', [
            '_csrf' => $consent->csrf(), 'request' => $consent->field('request'), 'allow' => '1', 'access' => 'full', 'tool_set' => 'all',
            'sites' => [self::$first, self::$third], 'current_password' => self::$editorPassword,
        ]);
        $this->assertSame('', $tampered->redirect);
        $this->assertStringContainsString('not available to your account', $tampered->body);

        // Editor approves Site 1 + Site 2
        $ok = $editorBrowser->post('/admin.php?action=oauth', [
            '_csrf' => $consent->csrf(), 'request' => $consent->field('request'), 'allow' => '1', 'access' => 'full', 'tool_set' => 'all',
            'sites' => [self::$first, self::$second], 'current_password' => self::$editorPassword,
        ]);
        $this->assertSame(1, preg_match('/code=([a-f0-9]+)/', $ok->redirect, $m));
        $editorAccess = (string) ($this->exchangeCode($editorClient, $m[1])['access_token'] ?? '');
        $this->assertFalse($this->call('list_pages', ['site' => self::$second], $editorAccess)['error']);

        // Later revocation of user's Site 2 right -> token immediately loses Site 2 (intersection!)
        $site->exec('DELETE FROM tl_user_sites WHERE user_id = ? AND site_id = 2', [$editorId]);
        $this->assertStringContainsString('Unknown site', $this->call('list_pages', ['site' => self::$second], $editorAccess)['text']);
        $this->assertSame(401, $this->mcpOnHost('second.test', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], $editorAccess)->status);
        $this->assertFalse($this->call('list_pages', [], $editorAccess)['error'], 'Site 1 still works');

        // Editor creates a personal token for Site 1 and tries to modify it to disallowed Site 3 -> refused
        $edAcc = $editorBrowser->get('/admin.php?action=account&tab=claude');
        $createdBody = $editorBrowser->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $edAcc->csrf(), 'op' => 'token_new', 'name' => 'Editor PAT', 'access' => 'full', 'tool_set' => 'all',
            'lifetime' => '365', 'sites' => [self::$first], 'current_password' => self::$editorPassword,
        ])->body;
        $this->assertStringContainsString('The token has been created.', $createdBody);
        $editorTokenPublicId = (string) $site->value("SELECT public_id FROM tl_api_tokens WHERE user_id = ? AND kind = 'token' ORDER BY token_id DESC LIMIT 1", [$editorId]);
        $this->assertSame('[1]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE public_id = ?', [$editorTokenPublicId]));

        // Editor tries to add disallowed Site 3 to own token -> refused
        $edAcc2 = $editorBrowser->get('/admin.php?action=account&tab=claude');
        $editorBrowser->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $edAcc2->csrf(), 'op' => 'connection_sites', 'target' => 'token:' . $editorTokenPublicId, 'sites' => [self::$first, self::$third],
        ]);
        $this->assertSame('[1]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE public_id = ?', [$editorTokenPublicId]), 'disallowed site rejected');

        // Foreign token protection: Editor tries to edit Admin's personal token AND Admin's OAuth app -> refused!
        $adminTokenPublicId = (string) $site->value('SELECT public_id FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', $site->mcpToken)]);
        $editorBrowser->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $edAcc2->csrf(), 'op' => 'connection_sites', 'target' => 'token:' . $adminTokenPublicId, 'sites' => [self::$first],
        ]);
        $this->assertNull($site->value('SELECT allowed_sites FROM tl_api_tokens WHERE public_id = ?', [$adminTokenPublicId]), 'foreign personal token untouched');

        $editorBrowser->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $edAcc2->csrf(), 'op' => 'connection_sites', 'target' => 'app:' . self::$oauthClient, 'sites' => [self::$first],
        ]);
        $this->assertSame('[1]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE client_id = ? LIMIT 1', [self::$oauthClient]), 'foreign OAuth app untouched');

        // CSRF protection: invalid CSRF on connection_sites is refused
        $admin = $site->admin();
        $badCsrf = $admin->post('/admin.php?action=account&tab=claude', [
            '_csrf' => 'invalid-csrf-token', 'op' => 'connection_sites', 'target' => 'token:' . $adminTokenPublicId, 'sites' => [self::$first],
        ]);
        $this->assertSame(400, $badCsrf->status, 'invalid CSRF rejected');
        $this->assertNull($site->value('SELECT allowed_sites FROM tl_api_tokens WHERE public_id = ?', [$adminTokenPublicId]), 'legacy token still unrestricted');

        // Admin retroactively restricts their OWN legacy personal token (NULL -> [1]): takes effect on next call!
        $this->assertFalse($this->call('list_pages', ['site' => self::$second])['error'], 'legacy personal token still reaches Site 2 before edit');
        $adminAcc = $admin->get('/admin.php?action=account&tab=claude');
        $this->assertStringContainsString('all allowed sites', $adminAcc->body);
        $admin->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $adminAcc->csrf(), 'op' => 'connection_sites', 'target' => 'token:' . $adminTokenPublicId, 'sites' => [self::$first],
        ]);
        $this->assertSame('[1]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE public_id = ?', [$adminTokenPublicId]));
        $this->assertStringContainsString('Unknown site', $this->call('list_pages', ['site' => self::$second])['text'], 'personal token change takes effect on next call');
        $this->assertFalse($this->call('list_pages', [])['error'], 'Site 1 still works');

        // Restore admin's personal token to NULL so teardown / any subsequent checks stay clean
        $site->exec('UPDATE tl_api_tokens SET allowed_sites = NULL WHERE public_id = ?', [$adminTokenPublicId]);
    }

    public function testAuditFollowUpReauthOnExpansionConcurrentRefreshAndMultiLoginApps(): void
    {
        $site = $this->site();
        $admin = $site->admin();

        // 1. Finding 1: Expanding site selection requires fresh password/passkey confirmation; narrowing does not (personal token + OAuth app)
        $acc = $admin->get('/admin.php?action=account&tab=claude');
        $created = $admin->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $acc->csrf(),
            'op' => 'token_new',
            'name' => 'Reauth Test Token',
            'lifetime' => '365',
            'access' => 'full',
            'tool_set' => 'all',
            'sites' => [self::$first, self::$second],
            'current_password' => $site->password,
        ])->body;
        $this->assertStringContainsString('The token has been created.', $created);
        $this->assertSame(1, preg_match('/talea_[a-f0-9]{48}/', $created, $tm));
        $personalToken = $tm[0];
        $personalPublicId = (string) $site->value('SELECT public_id FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', $personalToken)]);
        $this->assertSame('[1,2]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE public_id = ?', [$personalPublicId]));

        // Narrowing personal token [1,2] -> [1] works WITHOUT password
        $acc = $admin->get('/admin.php?action=account&tab=claude');
        $admin->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $acc->csrf(), 'op' => 'connection_sites', 'target' => 'token:' . $personalPublicId, 'sites' => [self::$first],
        ]);
        $this->assertSame('[1]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE public_id = ?', [$personalPublicId]), 'narrowing personal token works without password');
        $this->assertStringContainsString('Unknown site', $this->call('list_pages', ['site' => self::$second], $personalToken)['text']);

        // Expanding personal token [1] -> [1,2] WITHOUT password is refused server-side
        $acc = $admin->get('/admin.php?action=account&tab=claude');
        $admin->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $acc->csrf(), 'op' => 'connection_sites', 'target' => 'token:' . $personalPublicId, 'sites' => [self::$first, self::$second],
        ]);
        $afterNoPass = $admin->get('/admin.php?action=account&tab=claude')->body;
        $this->assertStringContainsString('Enter your current password to allow additional sites.', $afterNoPass);
        $this->assertSame('[1]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE public_id = ?', [$personalPublicId]), 'personal token expansion refused without password');

        // Expanding personal token [1] -> [1,2] WITH WRONG password is refused
        $admin->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $acc->csrf(), 'op' => 'connection_sites', 'target' => 'token:' . $personalPublicId,
            'sites' => [self::$first, self::$second], 'current_password' => 'WrongPassword123!',
        ]);
        $this->assertSame('[1]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE public_id = ?', [$personalPublicId]), 'personal token expansion refused with wrong password');

        // Expanding personal token [1] -> [1,2] WITH RIGHT password succeeds
        $acc = $admin->get('/admin.php?action=account&tab=claude');
        $admin->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $acc->csrf(), 'op' => 'connection_sites', 'target' => 'token:' . $personalPublicId,
            'sites' => [self::$first, self::$second], 'current_password' => $site->password,
        ]);
        $this->assertSame('[1,2]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE public_id = ?', [$personalPublicId]), 'personal token expansion succeeds with current password');
        $this->assertFalse($this->call('list_pages', ['site' => self::$second], $personalToken)['error']);

        // Same for OAuth app (self::$oauthClient is currently [1]): expansion requires password, narrowing does not
        $acc = $admin->get('/admin.php?action=account&tab=claude');
        $admin->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $acc->csrf(), 'op' => 'connection_sites', 'target' => 'app:' . self::$oauthClient, 'sites' => [self::$first, self::$second],
        ]);
        $this->assertSame('[1]', $site->value("SELECT allowed_sites FROM tl_api_tokens WHERE client_id = ? AND kind = 'refresh' ORDER BY token_id DESC LIMIT 1", [self::$oauthClient]), 'OAuth app expansion refused without password');

        $admin->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $acc->csrf(), 'op' => 'connection_sites', 'target' => 'app:' . self::$oauthClient,
            'sites' => [self::$first, self::$second], 'current_password' => $site->password,
        ]);
        $this->assertSame('[1,2]', $site->value("SELECT allowed_sites FROM tl_api_tokens WHERE client_id = ? AND kind = 'refresh' ORDER BY token_id DESC LIMIT 1", [self::$oauthClient]), 'OAuth app expansion succeeds with current password');

        // 2. Finding 3: Multiple active logins of the same OAuth app
        $multiClient = $this->registerClient();

        // Login 1 with [1, 2]
        $c1 = $this->authorizeAndGetConsent($admin, $multiClient, 'ml1');
        $a1 = $admin->post('/admin.php?action=oauth', ['_csrf' => $c1->csrf(), 'request' => $c1->field('request'), 'allow' => '1', 'access' => 'full', 'tool_set' => 'all', 'sites' => [self::$first, self::$second], 'current_password' => $site->password]);
        $this->assertSame(1, preg_match('/code=([a-f0-9]+)/', $a1->redirect, $m1));
        $tok1 = $this->exchangeCode($multiClient, $m1[1]);
        $access1 = (string) $tok1['access_token'];
        $refresh1 = (string) $tok1['refresh_token'];

        // Login 2 of the SAME app with ONLY [1]
        $c2 = $this->authorizeAndGetConsent($admin, $multiClient, 'ml2');
        $a2 = $admin->post('/admin.php?action=oauth', ['_csrf' => $c2->csrf(), 'request' => $c2->field('request'), 'allow' => '1', 'access' => 'full', 'tool_set' => 'all', 'sites' => [self::$first], 'current_password' => $site->password]);
        $this->assertSame(1, preg_match('/code=([a-f0-9]+)/', $a2->redirect, $m2));
        $tok2 = $this->exchangeCode($multiClient, $m2[1]);
        $access2 = (string) $tok2['access_token'];

        // My account MUST show the union (both Site 1 and Site 2 — never hiding Login 1's Site 2 behind Login 2's newer [1] token)
        $acc = $admin->get('/admin.php?action=account&tab=claude');
        $multiBlock = '';
        foreach (explode('<div class="connection">', $acc->body) as $part) {
            if (str_contains($part, 'value="app:' . $multiClient . '"')) {
                $multiBlock = $part;
                break;
            }
        }
        $this->assertNotSame('', $multiBlock, 'multiClient block present');
        $this->assertStringContainsString('<bdi>main</bdi>, <bdi>Second Renamed</bdi>', $multiBlock, 'union badge shows both Site 1 and Site 2');
        $this->assertStringContainsString('id="sites-confirm-app-' . $multiClient . '" data-reauth-adds="sites[]" data-reauth-allowed="' . self::$first . '"', $multiBlock, 'dialog baseline is the intersection (Site 1 only)');

        // Trying to save [1, 2] without password is refused because it would expand Login 2 from [1] to [1, 2]
        $admin->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $acc->csrf(), 'op' => 'connection_sites', 'target' => 'app:' . $multiClient, 'sites' => [self::$first, self::$second],
        ]);
        $this->assertSame('[1]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', $access2)]), 'Login 2 not expanded without password');

        // Narrowing to [1] works WITHOUT password and updates ALL active logins (both Login 1 and Login 2)
        $acc = $admin->get('/admin.php?action=account&tab=claude');
        $admin->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $acc->csrf(), 'op' => 'connection_sites', 'target' => 'app:' . $multiClient, 'sites' => [self::$first],
        ]);
        $this->assertSame('[1]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', $access1)]), 'Login 1 access narrowed');
        $this->assertSame('[1]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', $refresh1)]), 'Login 1 refresh narrowed');
        $this->assertSame('[1]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', $access2)]), 'Login 2 access narrowed');
        $this->assertStringContainsString('Unknown site', $this->call('list_pages', ['site' => self::$second], $access1)['text'], 'Login 1 loses Site 2 immediately');

        // If Login 1 was an unrestricted legacy login (NULL) alongside Login 2 ([1]), My account shows "all allowed sites"
        $site->exec('UPDATE tl_api_tokens SET allowed_sites = NULL WHERE token_hash IN (?, ?)', [hash('sha256', $access1), hash('sha256', $refresh1)]);
        $accLegacy = $admin->get('/admin.php?action=account&tab=claude');
        $multiLegacyBlock = '';
        foreach (explode('<div class="connection">', $accLegacy->body) as $part) {
            if (str_contains($part, 'value="app:' . $multiClient . '"')) {
                $multiLegacyBlock = $part;
                break;
            }
        }
        $this->assertStringContainsString('all allowed sites', $multiLegacyBlock, 'unrestricted older login is shown as all allowed sites');
        // Restricting to [1] without password narrows BOTH the NULL login and the [1] login
        $admin->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $accLegacy->csrf(), 'op' => 'connection_sites', 'target' => 'app:' . $multiClient, 'sites' => [self::$first],
        ]);
        $this->assertSame('[1]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', $access1)]));
        $this->assertSame('[1]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', $refresh1)]));

        // 3. Finding 2: Concurrent HTTP token refresh vs My account site restriction
        // Expand multiClient to [1, 2] with password, then run refresh + restriction concurrently over HTTP
        $acc = $admin->get('/admin.php?action=account&tab=claude');
        $admin->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $acc->csrf(), 'op' => 'connection_sites', 'target' => 'app:' . $multiClient,
            'sites' => [self::$first, self::$second], 'current_password' => $site->password,
        ]);
        $this->assertSame('[1,2]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', $refresh1)]));

        $acc = $admin->get('/admin.php?action=account&tab=claude');
        $baseUrl = rtrim($site->base, '/');
        $refreshWorker = <<<'PHP'
$ch = curl_init($argv[1] . '/oauth/token');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query(['grant_type' => 'refresh_token', 'refresh_token' => $argv[3], 'client_id' => $argv[2]]),
    CURLOPT_HTTPHEADER => ['X-Forwarded-Proto: https'],
    CURLOPT_RETURNTRANSFER => true,
]);
$body = curl_exec($ch);
echo json_encode(['status' => curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => $body]);
PHP;
        $proc = proc_open([PHP_BINARY, '-r', $refreshWorker, '--', $baseUrl, $multiClient, $refresh1], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        $restrictResp = $admin->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $acc->csrf(), 'op' => 'connection_sites', 'target' => 'app:' . $multiClient, 'sites' => [self::$first],
        ]);
        $refreshOut = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($proc));
        $this->assertSame(302, $restrictResp->status);

        $refreshRes = json_decode($refreshOut, true);
        $this->assertContains($refreshRes['status'] ?? 0, [200, 503], 'concurrent refresh either succeeded or returned 503: ' . $refreshOut);

        // Every active token row of multiClient MUST now be [1] — never reverted to [1,2]!
        $remaining = $site->rows("SELECT allowed_sites FROM tl_api_tokens WHERE client_id = ? AND expires_at > NOW()", [$multiClient]);
        $this->assertNotEmpty($remaining);
        foreach ($remaining as $row) {
            $this->assertSame('[1]', $row['allowed_sites'], 'concurrent refresh never reverts a saved site restriction');
        }
        if (($refreshRes['status'] ?? 0) === 200) {
            $newTokens = json_decode((string) ($refreshRes['body'] ?? ''), true);
            $newAccess = (string) ($newTokens['access_token'] ?? '');
            $this->assertNotSame('', $newAccess);
            $this->assertStringContainsString('Unknown site', $this->call('list_pages', ['site' => self::$second], $newAccess)['text'], 'freshly rotated access token enforces [1]');
        }
    }

    #[Depends('testAuditFollowUpReauthOnExpansionConcurrentRefreshAndMultiLoginApps')]
    public function testAiConnectionsEditAndAdminForeignRevokeRespectMultisiteScope(): void
    {
        $site = $this->site();
        $admin = $site->admin();

        // Create a second user (editor) who has access to Site 1 and Site 2
        $editorPass = 'MsEditorPass12345!';
        $uForm = $admin->get('/admin.php?module=users&action=new');
        $admin->post('/admin.php?module=users&action=save', [
            '_csrf' => $uForm->csrf(), 'user_id' => '', 'name' => 'MS Editor', 'username' => 'mseditor',
            'password' => $editorPass, 'admin' => '1',
        ]);
        $editorPublicId = (string) $site->value("SELECT public_id FROM tl_users WHERE username = 'mseditor'");
        $editor = $site->client('mseditor');
        $login = $editor->get('/admin.php');
        $editor->post('/admin.php', ['_csrf' => $login->csrf(), 'username' => 'mseditor', 'password' => $editorPass]);

        // Editor creates a token reaching [1, 2]
        $acc = $editor->get('/admin.php?action=account&tab=claude');
        $created = $editor->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $acc->csrf(), 'op' => 'token_new', 'name' => 'MS Editor Token', 'lifetime' => '365',
            'access' => 'full', 'tool_set' => 'all', 'sites' => [self::$first, self::$second], 'current_password' => $editorPass,
        ])->body;
        $this->assertSame(1, preg_match('/talea_[a-f0-9]{48}/', $created, $tm));
        $editorToken = $tm[0];
        $editorTokenId = (string) $site->value('SELECT public_id FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', $editorToken)]);

        // If Site 2 is currently transferring out (outside admin's managed scope), admin CANNOT revoke a foreign token reaching Site 2
        $site->exec('UPDATE tl_sites SET transfer_to = 999 WHERE site_id = 2');
        try {
            $list = $admin->get('/admin.php?module=claude');
            $this->assertStringNotContainsString('data-confirm="MS Editor Token loses access immediately. Revoke?"', $list->body, 'out-of-scope foreign token has no Revoke button');
            $admin->post('/admin.php?module=claude&action=revoke', [
                '_csrf' => $list->csrf(), 'kind' => 'token', 'id' => $editorTokenId, 'owner' => $editorPublicId,
            ]);
            $this->assertSame('1', (string) $site->value('SELECT COUNT(*) FROM tl_api_tokens WHERE public_id = ?', [$editorTokenId]), 'narrower multisite guard refuses foreign revoke reaching transferring site');
        } finally {
            $site->exec('UPDATE tl_sites SET transfer_to = NULL WHERE site_id = 2');
        }

        // Once Site 2 is back within the admin's managed owner sites, admin CAN revoke the foreign token, but still CANNOT edit it
        $list = $admin->get('/admin.php?module=claude');
        $this->assertStringContainsString('data-confirm="MS Editor Token loses access immediately. Revoke?"', $list->body, 'in-scope foreign token gets Revoke button');
        $this->assertStringNotContainsString('/admin/claude/edit/' . $editorTokenId, $list->body, 'admin never gets Edit link for foreign token');

        $admin->post('/admin.php?module=claude&action=save', [
            '_csrf' => $list->csrf(), 'kind' => 'token', 'id' => $editorTokenId, 'owner' => $editorPublicId,
            'access' => 'read', 'tool_set' => 'essentials', 'sites' => [self::$first], 'current_password' => $site->password,
        ]);
        $this->assertSame('full', $site->value('SELECT access FROM tl_api_tokens WHERE public_id = ?', [$editorTokenId]), 'admin cannot edit foreign token in multisite');

        $admin->post('/admin.php?module=claude&action=revoke', [
            '_csrf' => $list->csrf(), 'kind' => 'token', 'id' => $editorTokenId, 'owner' => $editorPublicId,
        ]);
        $this->assertSame('0', (string) $site->value('SELECT COUNT(*) FROM tl_api_tokens WHERE public_id = ?', [$editorTokenId]), 'admin revokes in-scope foreign token');

        // Own edit on /admin/claude/edit: narrowing sites & access works without password; expanding sites requires password
        $accA = $admin->get('/admin.php?action=account&tab=claude');
        $createdA = $admin->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $accA->csrf(), 'op' => 'token_new', 'name' => 'Admin MS Token', 'lifetime' => '365',
            'access' => 'full', 'tool_set' => 'all', 'sites' => [self::$first, self::$second], 'current_password' => $site->password,
        ])->body;
        $this->assertSame(1, preg_match('/talea_[a-f0-9]{48}/', $createdA, $am));
        $adminTokenId = (string) $site->value('SELECT public_id FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', $am[0])]);

        $editA = $admin->get('/admin.php?module=claude&action=edit&kind=token&id=' . $adminTokenId);
        $this->assertSame(200, $editA->status);
        $admin->post('/admin.php?module=claude&action=save', [
            '_csrf' => $editA->csrf(), 'kind' => 'token', 'id' => $adminTokenId,
            'access' => 'drafts', 'tool_set' => 'essentials', 'sites' => [self::$first],
        ]);
        $this->assertSame('drafts', $site->value('SELECT access FROM tl_api_tokens WHERE public_id = ?', [$adminTokenId]));
        $this->assertSame('[1]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE public_id = ?', [$adminTokenId]));

        // Expanding sites without password via /admin/claude/save is refused
        $editA = $admin->get('/admin.php?module=claude&action=edit&kind=token&id=' . $adminTokenId);
        $admin->post('/admin.php?module=claude&action=save', [
            '_csrf' => $editA->csrf(), 'kind' => 'token', 'id' => $adminTokenId,
            'access' => 'drafts', 'tool_set' => 'essentials', 'sites' => [self::$first, self::$second],
        ]);
        $this->assertSame('[1]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE public_id = ?', [$adminTokenId]), 'expanding sites on AI connections edit requires password');

        // Expanding sites WITH password succeeds
        $admin->post('/admin.php?module=claude&action=save', [
            '_csrf' => $editA->csrf(), 'kind' => 'token', 'id' => $adminTokenId,
            'access' => 'drafts', 'tool_set' => 'essentials', 'sites' => [self::$first, self::$second], 'current_password' => $site->password,
        ]);
        $this->assertSame('[1,2]', $site->value('SELECT allowed_sites FROM tl_api_tokens WHERE public_id = ?', [$adminTokenId]));
    }
}
