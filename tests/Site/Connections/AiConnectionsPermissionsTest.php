<?php

declare(strict_types=1);

namespace Talea\Tests\Site\Connections;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\SiteTestCase;
use Talea\Tests\Site\Support\SoftwareAuthenticator;

/**
 * TALEA-214 rights & security contract for AI connections:
 * - Each person edits and revokes only their own connections (even admins cannot edit or revoke foreign connections here).
 * - Only a signed-in human session can change connection rights (never an AI connection or Bearer token).
 * - Raising access requires password or passkey; downgrading and revoking apply immediately from the next MCP call.
 */
#[Group('site')]
final class AiConnectionsPermissionsTest extends SiteTestCase
{
    use ConnectionHelpers;
    use SoftwareAuthenticator;

    private function createToken(Http $browser, string $password, string $name, string $access = 'full', string $toolSet = 'all'): array
    {
        $page = $browser->get('/admin.php?action=account&tab=claude');
        $created = $browser->post('/admin.php?action=account&tab=claude', [
            '_csrf' => $page->csrf(),
            'op' => 'token_new',
            'current_password' => $password,
            'name' => $name,
            'lifetime' => '365',
            'access' => $access,
            'tool_set' => $toolSet,
        ]);
        $this->assertSame(1, preg_match('/talea_[a-f0-9]{48}/', $created->body, $m), "Token {$name} created");
        $token = $m[0];
        $publicId = (string) $this->site()->value('SELECT public_id FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', $token)]);
        $this->assertNotSame('', $publicId);

        return ['token' => $token, 'public_id' => $publicId];
    }

    private function createOAuthConnection(Http $browser, string $password, string $clientName, string $access = 'full', string $toolSet = 'all'): array
    {
        $body = json_encode(['client_name' => $clientName, 'redirect_uris' => [self::REDIRECT_URI], 'token_endpoint_auth_method' => 'none']);
        $reg = $this->site()->client('oauth')->post('/oauth/register', (string) $body, ['Content-Type: application/json']);
        $clientId = (string) (($reg->json())['client_id'] ?? '');
        $this->assertNotSame('', $clientId);

        $browser->get('/oauth/authorize?response_type=code&client_id=' . $clientId . '&redirect_uri=' . self::REDIRECT_URI
            . '&code_challenge=' . $this->pkceChallenge() . '&code_challenge_method=S256&state=s1');
        $consent = $browser->get('/admin.php?action=oauth');
        $redirect = $browser->post('/admin.php?action=oauth', [
            '_csrf' => $consent->csrf(),
            'request' => $consent->field('request'),
            'allow' => '1',
            'access' => $access,
            'tool_set' => $toolSet,
            'current_password' => $password,
        ])->redirect;
        $this->assertSame(1, preg_match('/code=([a-f0-9]+)/', $redirect, $m), 'OAuth code issued');
        $tokens = $this->exchangeCode($clientId, $m[1]);

        return [
            'client_id' => $clientId,
            'access_token' => (string) ($tokens['access_token'] ?? ''),
            'refresh_token' => (string) ($tokens['refresh_token'] ?? ''),
        ];
    }

    public function testOwnOnlyEditingAndAdminCanRevokeForeignButNeverEditAndNonAdminCannotRevokeForeign(): void
    {
        $site = $this->site();
        $admin = $site->admin();

        // Create an editor user
        $editorPass = 'EditorPass12345!';
        $this->adminPost('/admin.php?module=users&action=save', [
            'user_id' => '',
            'name' => 'Eva Editor',
            'username' => 'eva',
            'password' => $editorPass,
            'admin' => 1,
        ]);
        $evaPublicId = (string) $site->value("SELECT public_id FROM tl_users WHERE username = 'eva'");
        $adminPublicId = (string) $site->value("SELECT public_id FROM tl_users WHERE username = 'admin'");

        $editor = $site->client('eva');
        $login = $editor->get('/admin.php');
        $editor->post('/admin.php', ['_csrf' => $login->csrf(), 'username' => 'eva', 'password' => $editorPass]);

        // Empty state for Eva before she creates a connection
        $evaEmpty = $editor->get('/admin.php?module=claude');
        $this->assertSame(200, $evaEmpty->status);
        $this->assertStringContainsString('AI connections', $evaEmpty->body);
        $this->assertStringContainsString('No AI connected yet.', $evaEmpty->body);

        // Create own connections for admin and editor (including shared OAuth client_id to prove foreign app revoke isolates by owner!)
        $adminTok = $this->createToken($admin, $site->password, 'Admin Laptop', 'full');
        $evaTok = $this->createToken($editor, $editorPass, 'Eva CLI', 'full');
        $evaApp = $this->createOAuthConnection($editor, $editorPass, 'Eva Assistant', 'drafts');
        // Admin also connects the SAME OAuth client_id
        $admin->get('/oauth/authorize?response_type=code&client_id=' . $evaApp['client_id'] . '&redirect_uri=' . self::REDIRECT_URI
            . '&code_challenge=' . $this->pkceChallenge() . '&code_challenge_method=S256&state=s2');
        $consentAdmin = $admin->get('/admin.php?action=oauth');
        $redirectAdmin = $admin->post('/admin.php?action=oauth', [
            '_csrf' => $consentAdmin->csrf(), 'request' => $consentAdmin->field('request'), 'allow' => '1',
            'access' => 'full', 'tool_set' => 'all', 'current_password' => $site->password,
        ])->redirect;
        $this->assertSame(1, preg_match('/code=([a-f0-9]+)/', $redirectAdmin, $mA));
        $adminSameApp = $this->exchangeCode($evaApp['client_id'], $mA[1]);

        // Admin sees both rows: Edit ONLY for admin's own rows, Revoke for own AND foreign rows (with confirmation text)
        $adminList = $admin->get('/admin.php?module=claude');
        $this->assertSame(200, $adminList->status);
        $this->assertStringContainsString('Admin Laptop', $adminList->body);
        $this->assertStringContainsString('Eva CLI', $adminList->body);
        $this->assertStringContainsString('Eva Assistant', $adminList->body);
        $this->assertStringContainsString('/admin/claude/edit/' . $adminTok['public_id'], $adminList->body, 'admin sees Edit for own token');
        $this->assertStringNotContainsString('/admin/claude/edit/' . $evaTok['public_id'], $adminList->body, 'admin NEVER sees Edit for Eva token');
        $this->assertStringContainsString('data-confirm="Eva CLI loses access immediately. Revoke?"', $adminList->body, 'admin sees Revoke confirmation for foreign token');
        $this->assertStringContainsString('data-confirm="Eva Assistant loses access immediately. Revoke?"', $adminList->body, 'admin sees Revoke confirmation for foreign app');

        // Editor sees only own connections (not Admin Laptop)
        $evaList = $editor->get('/admin.php?module=claude');
        $this->assertStringContainsString('Eva CLI', $evaList->body);
        $this->assertStringContainsString('Eva Assistant', $evaList->body);
        $this->assertStringNotContainsString('Admin Laptop', $evaList->body);

        // Non-admin CANNOT edit OR revoke Admin's token or OAuth app (even when passing owner param!)
        $csrfEva = $evaList->csrf();
        $editor->post('/admin.php?module=claude&action=save', [
            '_csrf' => $csrfEva,
            'kind' => 'token',
            'id' => $adminTok['public_id'],
            'owner' => $adminPublicId,
            'access' => 'read',
            'tool_set' => 'all',
            'current_password' => $editorPass,
        ]);
        $this->assertSame('full', $site->value('SELECT access FROM tl_api_tokens WHERE public_id = ?', [$adminTok['public_id']]), 'non-admin cannot change admin token');

        $editor->post('/admin.php?module=claude&action=revoke', [
            '_csrf' => $csrfEva,
            'kind' => 'token',
            'id' => $adminTok['public_id'],
            'owner' => $adminPublicId,
        ]);
        $this->assertSame('1', (string) $site->value('SELECT COUNT(*) FROM tl_api_tokens WHERE public_id = ?', [$adminTok['public_id']]), 'non-admin cannot revoke admin token');

        $editor->post('/admin.php?module=claude&action=revoke', [
            '_csrf' => $csrfEva,
            'kind' => 'app',
            'id' => $evaApp['client_id'],
            'owner' => $adminPublicId,
        ]);
        $this->assertGreaterThan(0, (int) $site->value('SELECT COUNT(*) FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', (string) $adminSameApp['access_token'])]), 'non-admin cannot revoke admin OAuth app');

        // Bearer token (AI connection) CANNOT mutate or revoke connections via admin endpoints (human session only)
        $anon = $site->client('bearer-only');
        $anon->post('/admin.php?module=claude&action=save', [
            'kind' => 'token', 'id' => $adminTok['public_id'], 'access' => 'read', 'tool_set' => 'all',
        ], ['Authorization: Bearer ' . $adminTok['token']]);
        $this->assertSame('full', $site->value('SELECT access FROM tl_api_tokens WHERE public_id = ?', [$adminTok['public_id']]), 'Bearer token cannot change connection rights');

        $anon->post('/admin.php?module=claude&action=revoke', [
            'kind' => 'token', 'id' => $evaTok['public_id'], 'owner' => $evaPublicId,
        ], ['Authorization: Bearer ' . $adminTok['token']]);
        $this->assertSame('1', (string) $site->value('SELECT COUNT(*) FROM tl_api_tokens WHERE public_id = ?', [$evaTok['public_id']]), 'Bearer token cannot revoke foreign connection');

        // Admin CANNOT view edit form or save changes to Eva's token or OAuth app — even with admin password and owner param!
        $csrfAdmin = $adminList->csrf();
        $editForeign = $admin->get('/admin.php?module=claude&action=edit&kind=token&id=' . $evaTok['public_id']);
        $this->assertSame(302, $editForeign->status, 'admin cannot open edit screen for foreign token');

        $admin->post('/admin.php?module=claude&action=save', [
            '_csrf' => $csrfAdmin,
            'kind' => 'token',
            'id' => $evaTok['public_id'],
            'owner' => $evaPublicId,
            'access' => 'read',
            'tool_set' => 'essentials',
            'current_password' => $site->password,
        ]);
        $this->assertSame('full', $site->value('SELECT access FROM tl_api_tokens WHERE public_id = ?', [$evaTok['public_id']]), 'admin cannot edit foreign token access');
        $this->assertSame('all', $site->value('SELECT tool_set FROM tl_api_tokens WHERE public_id = ?', [$evaTok['public_id']]), 'admin cannot edit foreign token tool set');

        $admin->post('/admin.php?module=claude&action=save', [
            '_csrf' => $csrfAdmin,
            'kind' => 'app',
            'id' => $evaApp['client_id'],
            'owner' => $evaPublicId,
            'access' => 'read',
            'tool_set' => 'essentials',
            'current_password' => $site->password,
        ]);
        $this->assertSame('drafts', $site->value('SELECT access FROM tl_api_tokens WHERE token_hash = ?', [hash('sha256', $evaApp['access_token'])]), 'admin cannot edit foreign OAuth app');

        // Admin CAN revoke Eva's personal token — takes effect on the next MCP call!
        $revTok = $admin->post('/admin.php?module=claude&action=revoke', [
            '_csrf' => $csrfAdmin,
            'kind' => 'token',
            'id' => $evaTok['public_id'],
            'owner' => $evaPublicId,
        ]);
        $this->assertSame(302, $revTok->status);
        $this->assertSame('0', (string) $site->value('SELECT COUNT(*) FROM tl_api_tokens WHERE public_id = ?', [$evaTok['public_id']]), 'admin can revoke foreign token');
        $evaTokAfter = $site->client('eva-tok-after')->post('/mcp', '{"jsonrpc":"2.0","id":1,"method":"tools/list"}', [
            'Authorization: Bearer ' . $evaTok['token'], 'Content-Type: application/json',
        ]);
        $this->assertSame(401, $evaTokAfter->status, 'foreign token revoked by admin immediately fails');

        // Admin CAN revoke Eva's OAuth app — Eva's tokens stop working immediately, while Admin's OWN connection on the same client_id stays intact!
        $csrfAdmin = $admin->get('/admin.php?module=claude')->csrf();
        $revApp = $admin->post('/admin.php?module=claude&action=revoke', [
            '_csrf' => $csrfAdmin,
            'kind' => 'app',
            'id' => $evaApp['client_id'],
            'owner' => $evaPublicId,
        ]);
        $this->assertSame(302, $revApp->status);
        $evaAppAfter = $site->client('eva-app-after')->post('/mcp', '{"jsonrpc":"2.0","id":1,"method":"tools/list"}', [
            'Authorization: Bearer ' . $evaApp['access_token'], 'Content-Type: application/json',
        ]);
        $this->assertSame(401, $evaAppAfter->status, 'foreign OAuth access token revoked by admin immediately fails');
        $evaRefreshAfter = $site->client('oauth')->post('/oauth/token', [
            'grant_type' => 'refresh_token', 'refresh_token' => $evaApp['refresh_token'], 'client_id' => $evaApp['client_id'],
        ]);
        $this->assertSame(400, $evaRefreshAfter->status, 'foreign OAuth refresh token revoked by admin immediately fails');
        $adminAppStillWorks = $site->mcpRaw('{"jsonrpc":"2.0","id":1,"method":"tools/list"}', (string) $adminSameApp['access_token']);
        $this->assertArrayHasKey('result', $adminAppStillWorks, 'revoking Eva OAuth app does not affect Admin own connection on the same client_id');
    }

    public function testDowngradeImmediateAndEscalateRequiresPasswordOrPasskeyAndRevokeBlocksImmediately(): void
    {
        $site = $this->site();
        $admin = $site->admin();

        // 1. Personal token: start at full
        $tok = $this->createToken($admin, $site->password, 'My Script', 'full', 'all');
        $editPage = $admin->get('/admin.php?module=claude&action=edit&kind=token&id=' . $tok['public_id']);
        $this->assertSame(200, $editPage->status);
        $this->assertStringContainsString('data-reauth-raises="access"', $editPage->body);
        $this->assertStringContainsString('data-reauth-access-level="2"', $editPage->body);

        // Downgrade full -> drafts WITHOUT password succeeds and applies on the VERY NEXT MCP call
        $downgrade = $admin->post('/admin.php?module=claude&action=save', [
            '_csrf' => $editPage->csrf(),
            'kind' => 'token',
            'id' => $tok['public_id'],
            'access' => 'drafts',
            'tool_set' => 'essentials',
        ]);
        $this->assertSame(302, $downgrade->status);
        $this->assertSame('drafts', $site->value('SELECT access FROM tl_api_tokens WHERE public_id = ?', [$tok['public_id']]));
        $this->assertSame('essentials', $site->value('SELECT tool_set FROM tl_api_tokens WHERE public_id = ?', [$tok['public_id']]));
        $this->assertStringContainsString('can only save drafts', $this->answerRaw($site->mcp('update_settings', ['settings' => ['site_name' => 'Nope']], $tok['token'])), 'downgrade to drafts applies on next call');
        $toolsList = $this->answerRaw($site->mcpRaw('{"jsonrpc":"2.0","id":1,"method":"tools/list"}', $tok['token']));
        $this->assertStringContainsString('"name":"find_tools"', $toolsList, 'tool_set change to essentials applies on next call');

        // Downgrade drafts -> read WITHOUT password succeeds and applies immediately
        $editPage = $admin->get('/admin.php?module=claude&action=edit&kind=token&id=' . $tok['public_id']);
        $admin->post('/admin.php?module=claude&action=save', [
            '_csrf' => $editPage->csrf(),
            'kind' => 'token',
            'id' => $tok['public_id'],
            'access' => 'read',
            'tool_set' => 'all',
        ]);
        $this->assertSame('read', $site->value('SELECT access FROM tl_api_tokens WHERE public_id = ?', [$tok['public_id']]));
        $this->assertStringContainsString('can only read the site', $this->answerRaw($site->mcp('create_page', ['title' => 'Blocked'], $tok['token'])), 'downgrade to read applies on next call');

        // Escalate read -> drafts WITHOUT password is REFUSED (even with fresh password sign-in session!)
        $editPage = $admin->get('/admin.php?module=claude&action=edit&kind=token&id=' . $tok['public_id']);
        $refusedNoPass = $admin->post('/admin.php?module=claude&action=save', [
            '_csrf' => $editPage->csrf(),
            'kind' => 'token',
            'id' => $tok['public_id'],
            'access' => 'drafts',
            'tool_set' => 'essentials',
        ]);
        $this->assertSame('read', $site->value('SELECT access FROM tl_api_tokens WHERE public_id = ?', [$tok['public_id']]), 'escalation without password refused');
        $this->assertSame('all', $site->value('SELECT tool_set FROM tl_api_tokens WHERE public_id = ?', [$tok['public_id']]), 'refused escalation saves nothing');
        $this->assertStringContainsString('open', $refusedNoPass->body, 'reauth dialog re-opens on refusal');

        // Escalate read -> full WITH WRONG password is REFUSED
        $admin->post('/admin.php?module=claude&action=save', [
            '_csrf' => $editPage->csrf(),
            'kind' => 'token',
            'id' => $tok['public_id'],
            'access' => 'full',
            'tool_set' => 'all',
            'current_password' => 'WrongPass999!',
        ]);
        $this->assertSame('read', $site->value('SELECT access FROM tl_api_tokens WHERE public_id = ?', [$tok['public_id']]), 'escalation with wrong password refused');

        // Escalate read -> full WITH RIGHT password SUCCEEDS and applies immediately
        $editPage = $admin->get('/admin.php?module=claude&action=edit&kind=token&id=' . $tok['public_id']);
        $okEscalate = $admin->post('/admin.php?module=claude&action=save', [
            '_csrf' => $editPage->csrf(),
            'kind' => 'token',
            'id' => $tok['public_id'],
            'access' => 'full',
            'tool_set' => 'all',
            'current_password' => $site->password,
        ]);
        $this->assertSame(302, $okEscalate->status);
        $this->assertSame('full', $site->value('SELECT access FROM tl_api_tokens WHERE public_id = ?', [$tok['public_id']]));
        $pageOk = $site->mcp('create_page', ['title' => 'Allowed After Escalate'], $tok['token']);
        $this->assertArrayNotHasKey('isError', $pageOk['result'] ?? [], 'escalated token can now write');

        // Revoke personal token: next MCP call returns 401
        $listPage = $admin->get('/admin.php?module=claude');
        $revoked = $admin->post('/admin.php?module=claude&action=revoke', [
            '_csrf' => $listPage->csrf(),
            'kind' => 'token',
            'id' => $tok['public_id'],
        ]);
        $this->assertSame(302, $revoked->status);
        $afterRevoke = $site->client('mcp-revoked')->post('/mcp', '{"jsonrpc":"2.0","id":1,"method":"tools/list"}', [
            'Authorization: Bearer ' . $tok['token'],
            'Content-Type: application/json',
        ]);
        $this->assertSame(401, $afterRevoke->status, 'revoked personal token is immediately rejected');

        // 2. OAuth connection: start at full, downgrade -> read without password, refresh keeps read, escalate with passkey, revoke blocks both access and refresh
        $app = $this->createOAuthConnection($admin, $site->password, 'Tool OAuth', 'full', 'all');
        $editApp = $admin->get('/admin.php?module=claude&action=edit&kind=app&id=' . $app['client_id']);
        $this->assertSame(200, $editApp->status);

        // Downgrade OAuth full -> read without password
        $admin->post('/admin.php?module=claude&action=save', [
            '_csrf' => $editApp->csrf(),
            'kind' => 'app',
            'id' => $app['client_id'],
            'access' => 'read',
            'tool_set' => 'essentials',
        ]);
        $this->assertStringContainsString('can only read the site', $this->answerRaw($site->mcp('create_page', ['title' => 'OAuth Blocked'], $app['access_token'])), 'OAuth access token sees downgrade on next call');

        // Refreshing keeps the downgraded access and tool_set
        $refreshed = $site->client('oauth')->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $app['refresh_token'],
            'client_id' => $app['client_id'],
        ])->json();
        $newAccess = (string) ($refreshed['access_token'] ?? '');
        $newRefresh = (string) ($refreshed['refresh_token'] ?? '');
        $this->assertNotSame('', $newAccess);
        $this->assertStringContainsString('can only read the site', $this->answerRaw($site->mcp('create_page', ['title' => 'OAuth Still Read'], $newAccess)), 'refreshed OAuth token stays downgraded');

        // Escalate OAuth read -> drafts using a passkey proof (no password sent!)
        [$key, $keyId] = $this->registerKey('admin', '2c8b6d2f-3e4a-4b6c-9d0e-1f2a3b4c5d6e');
        $csrfProof = $admin->get('/admin.php?module=claude')->csrf();
        $opts = $admin->post('/admin.php?action=proof', ['_csrf' => $csrfProof, 'step' => 'options']);
        $this->assertSame(200, $opts->status);
        $verify = $admin->post('/admin.php?action=proof', [
            '_csrf' => $csrfProof,
            'step' => 'verify',
            'answer' => $this->keyAnswer($key, $keyId, (string) ($opts->json()['challenge'] ?? ''), 0x05),
        ]);
        $this->assertSame(200, $verify->status);

        $editApp = $admin->get('/admin.php?module=claude&action=edit&kind=app&id=' . $app['client_id']);
        $escalatedPasskey = $admin->post('/admin.php?module=claude&action=save', [
            '_csrf' => $editApp->csrf(),
            'kind' => 'app',
            'id' => $app['client_id'],
            'access' => 'drafts',
            'tool_set' => 'all',
        ]);
        $this->assertSame(302, $escalatedPasskey->status, 'escalation succeeds with passkey proof');
        $draftCreated = $site->mcp('create_page', ['title' => 'OAuth Draft Allowed'], $newAccess);
        $this->assertArrayNotHasKey('isError', $draftCreated['result'] ?? [], 'OAuth token immediately gets drafts after passkey escalation');

        // Revoke OAuth app: both access token and refresh token immediately fail
        $listPage = $admin->get('/admin.php?module=claude');
        $admin->post('/admin.php?module=claude&action=revoke', [
            '_csrf' => $listPage->csrf(),
            'kind' => 'app',
            'id' => $app['client_id'],
        ]);
        $mcpAfter = $site->client('mcp-oauth-revoked')->post('/mcp', '{"jsonrpc":"2.0","id":1,"method":"tools/list"}', [
            'Authorization: Bearer ' . $newAccess,
            'Content-Type: application/json',
        ]);
        $this->assertSame(401, $mcpAfter->status, 'revoked OAuth access token is immediately rejected');
        $refreshAfter = $site->client('oauth')->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $newRefresh,
            'client_id' => $app['client_id'],
        ]);
        $this->assertSame(400, $refreshAfter->status, 'revoked OAuth refresh token is immediately rejected');
    }
}
