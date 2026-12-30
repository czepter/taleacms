<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Talea\Admin\Kernel as AdminKernel;
use Talea\Admin\Modules\Claude;
use Talea\Core\App;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\Session;
use Talea\Core\Settings;
use Talea\Core\View;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Verifies AI -> AI connections (/admin.php?module=claude) on MySQL, PostgreSQL 18 (native uuid public_id) and SQLite
 * for both empty and populated {api_tokens} tables across administrators and limited editors.
 */
#[CoversClass(Claude::class)]
#[Group('integration')]
final class ClaudeConnectionsListTest extends DatabaseTestCase
{
    public function testActionListRendersEmptyAndPopulatedConnectionsAcrossAllEngines(): void
    {
        Language::set('en', 'admin-');
        $db = $this->db();
        $db->upsert('settings', ['name' => 'extensions', 'value' => 'claude'], ['name']);

        $adminId = $db->insert('users', [
            'username' => 'claude_admin',
            'email' => 'claude_admin@example.test',
            'password' => password_hash('secret', PASSWORD_DEFAULT),
            'admin' => 2,
            'name' => '',
        ]);
        $editorId = $db->insert('users', [
            'username' => 'claude_editor',
            'email' => 'claude_editor@example.test',
            'password' => password_hash('secret', PASSWORD_DEFAULT),
            'admin' => 1,
            'name' => 'Bob Editor',
            'sites_limited' => true,
        ]);
        $operatorId = $db->insert('users', [
            'username' => 'claude_operator',
            'email' => 'claude_operator@example.test',
            'password' => password_hash('secret', PASSWORD_DEFAULT),
            'admin' => 2,
            'name' => 'Operator',
            'operator_user_id' => 99,
        ]);

        $adminUser = (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$adminId]);
        $editorUser = (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$editorId]);
        $editorPublicId = (string) $editorUser['public_id'];

        // 1. Empty {api_tokens} table renders HTTP 200 on every engine (including PostgreSQL native uuid columns)
        $emptyResp = (new Claude(new AdminKernel($this->makeSignedInApp($adminUser))))->handle('list');
        $this->assertSame(200, $emptyResp->status);

        // 2. Populate personal tokens, multi-row OAuth app tokens, another user's token and an operator's token
        $now = date('Y-m-d H:i:s');
        $future = date('Y-m-d H:i:s', time() + 3600);
        $adminTokenId = $db->insert('api_tokens', [
            'user_id' => $adminId,
            'name' => 'Admin CLI Token',
            'token_hash' => hash('sha256', 'tok-admin-1'),
            'kind' => 'token',
            'access' => 'full',
            'tool_set' => 'content',
            'created_at' => $now,
        ]);
        $adminTokenPublicId = (string) $db->value('SELECT public_id FROM {api_tokens} WHERE token_id = ?', [$adminTokenId]);

        $db->insert('api_tokens', [
            'user_id' => $adminId,
            'client_id' => 'claude-desktop-client',
            'name' => 'Claude Desktop',
            'token_hash' => hash('sha256', 'tok-app-1'),
            'kind' => 'refresh',
            'access' => 'drafts',
            'tool_set' => 'content',
            'created_at' => $now,
            'expires_at' => $future,
        ]);
        $db->insert('api_tokens', [
            'user_id' => $adminId,
            'client_id' => 'claude-desktop-client',
            'name' => 'Claude Desktop',
            'token_hash' => hash('sha256', 'tok-app-2'),
            'kind' => 'access',
            'access' => 'full',
            'tool_set' => 'all',
            'created_at' => $now,
            'used_at' => $now,
            'expires_at' => $future,
        ]);

        $editorTokenId = $db->insert('api_tokens', [
            'user_id' => $editorId,
            'name' => 'Editor Personal Token',
            'token_hash' => hash('sha256', 'tok-editor-1'),
            'kind' => 'token',
            'access' => 'read',
            'tool_set' => 'content',
            'created_at' => $now,
        ]);
        $editorTokenPublicId = (string) $db->value('SELECT public_id FROM {api_tokens} WHERE token_id = ?', [$editorTokenId]);

        $operatorTokenId = $db->insert('api_tokens', [
            'user_id' => $operatorId,
            'name' => 'Operator Token',
            'token_hash' => hash('sha256', 'tok-op-1'),
            'kind' => 'token',
            'access' => 'full',
            'tool_set' => 'all',
            'created_at' => $now,
        ]);
        $operatorTokenPublicId = (string) $db->value('SELECT public_id FROM {api_tokens} WHERE token_id = ?', [$operatorTokenId]);

        // Admin view lists own token, grouped OAuth app, revocable editor token (with owner public_id), and non-revocable operator token
        $adminResp = (new Claude(new AdminKernel($this->makeSignedInApp($adminUser))))->handle('list');
        $this->assertSame(200, $adminResp->status);
        $this->assertStringContainsString('Admin CLI Token', $adminResp->body);
        $this->assertStringContainsString($adminTokenPublicId, $adminResp->body);
        $this->assertStringContainsString('Claude Desktop', $adminResp->body);
        $this->assertStringContainsString('claude-desktop-client', $adminResp->body);
        $this->assertStringContainsString('Bob Editor', $adminResp->body);
        $this->assertStringContainsString($editorTokenPublicId, $adminResp->body);
        $this->assertStringContainsString($editorPublicId, $adminResp->body);
        $this->assertStringContainsString('Operator Token', $adminResp->body);
        $this->assertStringNotContainsString($operatorTokenPublicId, $adminResp->body, 'operator connection is not revocable by site admin');

        // Limited editor view lists only own connections
        $editorResp = (new Claude(new AdminKernel($this->makeSignedInApp($editorUser))))->handle('list');
        $this->assertSame(200, $editorResp->status);
        $this->assertStringContainsString('Editor Personal Token', $editorResp->body);
        $this->assertStringContainsString($editorTokenPublicId, $editorResp->body);
        $this->assertStringNotContainsString('Admin CLI Token', $editorResp->body);
    }

    /** @param array<string, mixed> $user */
    private function makeSignedInApp(array $user): App
    {
        $db = $this->db();
        $request = new Request(['module' => 'claude'], [], ['HTTP_HOST' => 'example.test', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin.php?module=claude', 'SCRIPT_NAME' => '/admin.php', 'REMOTE_ADDR' => '198.51.100.10']);
        $ref = new \ReflectionClass(App::class);
        $app = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('config')->setValue($app, ['db' => $this->dbConfig()]);
        $ref->getProperty('request')->setValue($app, $request);
        $ref->getProperty('db')->setValue($app, $db);
        $ref->getProperty('settings')->setValue($app, new Settings($db));
        $ref->getProperty('view')->setValue($app, new View([TALEA_SYSTEM . '/views']));
        $session = new Session(false);
        (new \ReflectionProperty(Session::class, 'started'))->setValue($session, true);
        $ref->getProperty('session')->setValue($app, $session);
        $ref->getProperty('site')->setValue($app, null);
        $app->auth()->signInAs($user);

        return $app;
    }
}
