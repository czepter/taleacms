<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Talea\Core\MigrationSupport;

/**
 * Which sites an MCP connection (OAuth app or personal token) may reach in multisite mode (TALEA-183):
 * NULL = unrestricted (all sites the user may access; existing tokens and non-multisite connections stay unchanged),
 * otherwise a JSON list of positive integer site_ids (empty or malformed fails closed = no site).
 *
 * Idempotent: checks hasColumn() so re-running after a data-only backup restore on PostgreSQL or SQLite succeeds.
 */
final class AddConnectionAllowedSites extends AbstractMigration
{
    public function up(): void
    {
        foreach (['api_tokens', 'oauth_codes'] as $name) {
            if (MigrationSupport::ownerTableInSiteRun($this->getAdapter(), $name)) {
                continue;
            }
            $table = $this->table($name);
            if (!$table->hasColumn('allowed_sites')) {
                $table->addColumn('allowed_sites', 'text', [
                    'null' => true,
                    'after' => 'tool_set',
                    'comment' => 'JSON list of allowed site_ids (NULL = all sites the account may use)',
                ])->update();
            }
        }
    }

    public function down(): void
    {
        foreach (['api_tokens', 'oauth_codes'] as $name) {
            if (MigrationSupport::ownerTableInSiteRun($this->getAdapter(), $name)) {
                continue;
            }
            $table = $this->table($name);
            if ($table->hasColumn('allowed_sites')) {
                $table->removeColumn('allowed_sites')->update();
            }
        }
    }
}
