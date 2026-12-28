<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use Talea\Core\Migrator;
use Talea\Core\Sites;
use Talea\Tests\Support\DatabaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/** The real migrations against a real MySQL 8 (the class's database was built by Migrator::migrate in setUpBeforeClass). */
#[CoversClass(Migrator::class)]
final class MigratorTest extends DatabaseTestCase
{
    public function testEveryMigrationIsApplied(): void
    {
        $this->assertSame([], Migrator::pending($this->db()));
        $this->assertSame(count(Migrator::files()), (int) $this->db()->value('SELECT COUNT(*) FROM {migrations}'));
    }

    public function testMigratingAgainChangesNothing(): void
    {
        $this->assertSame([], Migrator::migrate($this->dbConfig()));
    }

    public function testAFreshDatabaseHasTheTablesOfTheSchema(): void
    {
        $schema = $this->isPostgres() ? 'current_schema()' : 'DATABASE()';
        $tables = (int) $this->db()->value($this->isSqlite()
            ? "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name LIKE ?"
            : "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = $schema AND table_name LIKE ?", [self::PREFIX . '%']);

        $this->assertGreaterThanOrEqual(90, $tables);
    }

    public function testEveryTableAndColumnInheritsTheDatabaseCollation(): void
    {
        if (!$this->isMySql()) {
            $this->markTestSkipped('MySQL: tables inherit utf8mb4_0900_ai_ci. PostgreSQL and SQLite: the lookup columns carry their own collation, see testLookupColumnsIgnoreCaseAndAccents.');
        }
        $this->assertSame([], array_column($this->db()->all(
            'SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_collation <> ?', ['utf8mb4_0900_ai_ci'],
        ), 't'));
        $this->assertSame([], array_column($this->db()->all(
            'SELECT CONCAT(table_name, ".", column_name) AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND collation_name IS NOT NULL AND collation_name <> ?', ['utf8mb4_0900_ai_ci'],
        ), 'c'));
    }

    public function testForeignKeyNamesCarryThePrefix(): void
    {
        if ($this->isSqlite()) {
            // SQLite keeps a constraint's name only in the table's CREATE statement
            $names = [];
            foreach ($this->db()->all("SELECT sql FROM sqlite_master WHERE type = 'table' AND sql LIKE '%FOREIGN KEY%'") as $r) {
                preg_match_all('/CONSTRAINT [`"]([^`"]+)[`"] FOREIGN KEY/', (string) $r['sql'], $m);
                $names = [...$names, ...$m[1]];
            }
            $this->assertNotSame([], $names);
            $this->assertSame([], array_values(array_filter($names, fn (string $n): bool => !str_starts_with($n, self::PREFIX . 'fk_'))));

            return;
        }
        $schema = $this->isPostgres() ? 'current_schema()' : 'DATABASE()';
        $this->assertSame([], array_column($this->db()->all(
            "SELECT constraint_name AS n FROM information_schema.referential_constraints WHERE constraint_schema = $schema AND constraint_name NOT LIKE ?", [self::PREFIX . 'fk\_%'],
        ), 'n'));
    }

    public function testDeletingAParentCascadesWhereTheSchemaSaysSo(): void
    {
        $db = $this->db();
        $db->run('INSERT INTO {users} (username, password, email, admin) VALUES (?, ?, ?, 0)', ['phpunit', 'x', 'phpunit@example.test']);
        $userId = (int) $db->value('SELECT user_id FROM {users} WHERE username = ?', ['phpunit']);
        $db->run('INSERT INTO {user_permissions} (user_id, module) VALUES (?, ?)', [$userId, 'pages']);

        $db->run('DELETE FROM {users} WHERE user_id = ?', [$userId]);

        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {user_permissions} WHERE user_id = ?', [$userId]));
    }

    public function testLookupColumnsIgnoreCaseAndAccents(): void
    {
        $db = $this->db();
        $db->insert('users', ['username' => 'Zoë', 'password' => 'x', 'email' => 'Zoe@Example.test']);

        // SQLite's NOCASE folds the letters A to Z only: there an accent still counts in `=` (LIKE through likeInsensitive() ignores it)
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {users} WHERE username = ?', [$this->isSqlite() ? 'zoë' : 'zoe']), 'username: any case, any accents');
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {users} WHERE email = ?', ['zoe@example.TEST']));
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {users} WHERE ' . $db->dialect()->likeInsensitive('username'), ['ZO%']), 'LIKE too');
    }

    public function testOperationalIndexesExist(): void
    {
        $expected = [
            'enquiries' => [
                'ix_enquiries_deleted_at_created_at' => ['deleted_at', 'created_at'],
                'ix_enquiries_status_deleted_at_category' => ['status', 'deleted_at', 'category'],
            ],
            'change_log' => [
                'ix_change_log_module_action_created_at' => ['module', 'action', 'created_at'],
            ],
            'subscribers' => [
                'ix_subscribers_created_at' => ['created_at'],
            ],
            'mail' => [
                'ix_mail_created_at' => ['created_at'],
            ],
            'webhook_deliveries' => [
                'ix_webhook_deliveries_created' => ['created'],
            ],
            'events' => [
                'ix_events_type_created_at' => ['type', 'created_at'],
            ],
            'ip_checks' => [
                'ix_ip_checks_type_ip_checked_at' => ['type', 'ip', 'checked_at'],
                'ix_ip_checks_checked_at' => ['checked_at'],
            ],
        ];

        $assertIndexes = function (string $tablePrefix, string $indexPrefix) use ($expected): void {
            foreach ($expected as $table => $indexes) {
                $realTable = $tablePrefix . $table;
                $actual = $this->tableIndexes($realTable);
                foreach ($indexes as $index => $columns) {
                    $realIndex = $indexPrefix . $index;
                    $this->assertArrayHasKey($realIndex, $actual, "{$realTable} should have index {$realIndex}");
                    $this->assertSame($columns, $actual[$realIndex], "{$realTable}.{$realIndex} should cover the expected columns in order");
                }
            }
        };

        // Site 1 (install prefix) keeps plain index names
        $assertIndexes(self::PREFIX, '');

        // A second multisite prefix gets prefixed index names without colliding with site 1
        $secondPrefix = 'tl2_';
        if ($this->db()->pdo()->inTransaction()) {
            $this->db()->pdo()->rollBack(); // DDL runs outside the test transaction
        }
        try {
            Migrator::migratePrefix($this->db(), $secondPrefix);
            $assertIndexes($secondPrefix, $secondPrefix);
            $assertIndexes(self::PREFIX, '');
        } finally {
            Sites::dropTables($this->db(), $secondPrefix);
        }
    }

    /** @return array<string, list<string>> index name => ordered column names */
    private function tableIndexes(string $realTable): array
    {
        $rows = match (true) {
            $this->isSqlite() => $this->db()->all(
                'WITH t(name) AS (SELECT ?)'
                . ' SELECT il.name AS index_name, ii.name AS column_name'
                . ' FROM t, pragma_index_list(t.name) il, pragma_index_info(il.name) ii'
                . ' ORDER BY il.name, ii.seqno',
                [$realTable],
            ),
            $this->isPostgres() => $this->db()->all(
                'SELECT i.relname AS index_name, a.attname AS column_name'
                . ' FROM pg_index ix'
                . ' JOIN pg_class t ON t.oid = ix.indrelid'
                . ' JOIN pg_class i ON i.oid = ix.indexrelid'
                . ' JOIN pg_namespace n ON n.oid = t.relnamespace'
                . ' CROSS JOIN LATERAL unnest(ix.indkey) WITH ORDINALITY AS k(attnum, ord)'
                . ' JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = k.attnum'
                . ' WHERE n.nspname = current_schema() AND t.relname = ?'
                . ' ORDER BY i.relname, k.ord',
                [$realTable],
            ),
            default => $this->db()->all(
                'SELECT index_name AS index_name, column_name AS column_name'
                . ' FROM information_schema.statistics'
                . ' WHERE table_schema = DATABASE() AND table_name = ?'
                . ' ORDER BY index_name, seq_in_index',
                [$realTable],
            ),
        };

        $indexes = [];
        foreach ($rows as $row) {
            $indexes[(string) $row['index_name']][] = (string) $row['column_name'];
        }

        return $indexes;
    }

    public function testATestsChangesAreRolledBack(): void
    {
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {users}'));
    }
}
