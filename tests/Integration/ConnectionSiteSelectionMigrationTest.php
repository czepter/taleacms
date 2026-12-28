<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Core\Migrator;
use Talea\Core\Sites;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Verifies migration 20261228100000_add_connection_allowed_sites on MySQL, PostgreSQL and SQLite:
 * nullable column on api_tokens and oauth_codes, existing rows stay NULL, idempotent re-run after
 * a data-only backup restore (where the column already exists while migrations table lacks the version),
 * and multisite prefix migration safety.
 */
#[Group('integration')]
final class ConnectionSiteSelectionMigrationTest extends DatabaseTestCase
{
    private const string VERSION = '20261228100000';

    public function testAllowedSitesColumnExistsIsNullableAndRerunsIdempotently(): void
    {
        $db = $this->db();
        if ($db->pdo()->inTransaction()) {
            $db->pdo()->rollBack(); // DDL + Phinx run outside the test transaction
        }

        $this->assertContains('allowed_sites', $db->columns('api_tokens'));
        $this->assertContains('allowed_sites', $db->columns('oauth_codes'));

        $userId = $db->insert('users', ['username' => 'miguser', 'password' => 'x', 'email' => 'mig@example.test', 'admin' => 2]);
        $legacyTokenId = $db->insert('api_tokens', [
            'user_id' => $userId,
            'name' => 'Legacy',
            'token_hash' => hash('sha256', 'talea_' . str_repeat('1', 48)),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $scopedTokenId = $db->insert('api_tokens', [
            'user_id' => $userId,
            'name' => 'Scoped',
            'allowed_sites' => '[1]',
            'token_hash' => hash('sha256', 'talea_' . str_repeat('2', 48)),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        try {
            // Simulate a data-only backup restore (PostgreSQL/SQLite) from an older release where
            // tl_migrations no longer lists 20261228100000 even though the column is already present.
            $db->run('DELETE FROM {migrations} WHERE version = ?', [self::VERSION]);
            $this->assertArrayHasKey(self::VERSION, Migrator::pending($db));

            Migrator::migrate($this->dbConfig());

            $this->assertSame([], Migrator::pending($db));
            $this->assertNull($db->value('SELECT allowed_sites FROM {api_tokens} WHERE token_id = ?', [$legacyTokenId]));
            $this->assertSame('[1]', $db->value('SELECT allowed_sites FROM {api_tokens} WHERE token_id = ?', [$scopedTokenId]));

            // Second site prefix migration must skip the owner tables cleanly
            $secondPrefix = 'tl2_';
            try {
                Migrator::migratePrefix($db, $secondPrefix);
                $this->assertContains('allowed_sites', $db->columns('api_tokens'));
                $this->assertContains('allowed_sites', $db->columns('oauth_codes'));
            } finally {
                Sites::dropTables($db, $secondPrefix);
            }
        } finally {
            $db->delete('api_tokens', ['user_id' => $userId]);
            $db->delete('users', ['user_id' => $userId]);
        }
    }
}
