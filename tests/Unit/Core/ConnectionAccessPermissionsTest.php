<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Core;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Talea\Core\ClaudeConnection;
use Talea\Mcp\Catalog;

/** Unit tests for AI connection access escalation rules and MCP tool boundaries (TALEA-214). */
#[CoversClass(ClaudeConnection::class)]
final class ConnectionAccessPermissionsTest extends TestCase
{
    public function testAccessRankOrderingAndUnknownFallback(): void
    {
        $this->assertSame(0, ClaudeConnection::accessRank('read'));
        $this->assertSame(1, ClaudeConnection::accessRank('drafts'));
        $this->assertSame(2, ClaudeConnection::accessRank('full'));
        $this->assertSame(0, ClaudeConnection::accessRank('unknown'));
        $this->assertSame(0, ClaudeConnection::accessRank(''));
    }

    public function testWeakestAccessFailsClosed(): void
    {
        $this->assertSame('read', ClaudeConnection::weakestAccess([]), 'empty active rows fail closed to read');
        $this->assertSame('full', ClaudeConnection::weakestAccess(['full']));
        $this->assertSame('drafts', ClaudeConnection::weakestAccess(['full', 'drafts']));
        $this->assertSame('read', ClaudeConnection::weakestAccess(['full', 'drafts', 'read']));
        $this->assertSame('read', ClaudeConnection::weakestAccess(['drafts', 'unexpected']));
    }

    public function testEscalatesAccessRules(): void
    {
        // Fail closed when no current rows exist
        $this->assertTrue(ClaudeConnection::escalatesAccess([], 'read'));
        $this->assertTrue(ClaudeConnection::escalatesAccess([], 'drafts'));
        $this->assertTrue(ClaudeConnection::escalatesAccess([], 'full'));

        // Downgrading or staying equal on a single row never escalates
        $this->assertFalse(ClaudeConnection::escalatesAccess(['full'], 'full'));
        $this->assertFalse(ClaudeConnection::escalatesAccess(['full'], 'drafts'));
        $this->assertFalse(ClaudeConnection::escalatesAccess(['full'], 'read'));
        $this->assertFalse(ClaudeConnection::escalatesAccess(['drafts'], 'drafts'));
        $this->assertFalse(ClaudeConnection::escalatesAccess(['drafts'], 'read'));
        $this->assertFalse(ClaudeConnection::escalatesAccess(['read'], 'read'));

        // Raising access on a single row always escalates
        $this->assertTrue(ClaudeConnection::escalatesAccess(['read'], 'drafts'));
        $this->assertTrue(ClaudeConnection::escalatesAccess(['read'], 'full'));
        $this->assertTrue(ClaudeConnection::escalatesAccess(['drafts'], 'full'));

        // Multi-login OAuth app: weakest row determines whether any row gets promoted
        $this->assertFalse(ClaudeConnection::escalatesAccess(['full', 'drafts'], 'drafts'));
        $this->assertFalse(ClaudeConnection::escalatesAccess(['full', 'drafts'], 'read'));
        $this->assertTrue(ClaudeConnection::escalatesAccess(['full', 'drafts'], 'full'), 'setting full promotes the drafts login');
        $this->assertFalse(ClaudeConnection::escalatesAccess(['drafts', 'read'], 'read'));
        $this->assertTrue(ClaudeConnection::escalatesAccess(['drafts', 'read'], 'drafts'), 'setting drafts promotes the read login');
        $this->assertTrue(ClaudeConnection::escalatesAccess(['drafts', 'read'], 'full'));
    }

    public function testWithinAdminScopeEnforcesNarrowerMultisiteBoundary(): void
    {
        // Single-site (no ownerSiteIds, unrestricted admin): always allowed
        $this->assertTrue(ClaudeConnection::withinAdminScope(null, null, [null], []));

        // Multisite: owner admin (managed = null -> all owner sites [1, 2])
        $this->assertTrue(ClaudeConnection::withinAdminScope(null, null, ['[1]'], [1, 2]));
        $this->assertTrue(ClaudeConnection::withinAdminScope(null, null, ['[1,2]'], [1, 2]));
        $this->assertTrue(ClaudeConnection::withinAdminScope(null, null, [null], [1, 2]));
        $this->assertFalse(ClaudeConnection::withinAdminScope(null, null, ['[1,99]'], [1, 2]), 'unknown site outside owner is refused');
        $this->assertFalse(ClaudeConnection::withinAdminScope(null, null, [], [1, 2]), 'empty active rows fail closed');

        // Multisite: site-limited admin managing only [1] (narrower variant)
        $this->assertTrue(ClaudeConnection::withinAdminScope([1], null, ['[1]'], [1, 2]), 'connection limited to managed site [1] is revocable');
        $this->assertFalse(ClaudeConnection::withinAdminScope([1], null, ['[1,2]'], [1, 2]), 'connection reaching site 2 beyond managed [1] is refused');
        $this->assertFalse(ClaudeConnection::withinAdminScope([1], null, ['[2]'], [1, 2]), 'connection on unmanaged site 2 is refused');
        $this->assertFalse(ClaudeConnection::withinAdminScope([1], null, [null], [1, 2]), 'unrestricted connection reaching beyond managed [1] is refused');
        $this->assertTrue(ClaudeConnection::withinAdminScope([1], [1], [null], [1, 2]), 'unrestricted connection of a user limited to [1] stays within managed [1]');
        $this->assertFalse(ClaudeConnection::withinAdminScope([1], [1, 2], [null], [1, 2]), 'unrestricted connection of a user with [1, 2] exceeds managed [1]');
    }

    public function testNoMcpToolManagesConnectionsTokensOrAccess(): void
    {
        foreach (array_keys(Catalog::TOOLS) as $tool) {
            foreach (['token', 'oauth', 'connection', 'revoke', 'allowed_sites', 'tool_set'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $tool, "MCP must not expose connection management tool: {$tool}");
            }
        }
    }
}
