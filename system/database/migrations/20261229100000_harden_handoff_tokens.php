<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Talea\Core\MigrationSupport;

/**
 * Hardens handoff_tokens for centralized sign-in via the primary website, browser-bound site switches, operator handoffs
 * and remote passkey confirmations: binds every token to a confirmed target host, a PKCE-style browser flow hash, its
 * purpose (login | switch | proof), optional fresh credential proof kind and validated server-side landing query.
 *
 * Idempotent: checks hasColumn() / hasIndexByName() so updating from 4.5.2 or re-running after a restore never fails.
 */
final class HardenHandoffTokens extends AbstractMigration
{
    public function up(): void
    {
        if (MigrationSupport::ownerTableInSiteRun($this->getAdapter(), 'handoff_tokens')) {
            return;
        }
        $table = $this->table('handoff_tokens');
        $changed = false;
        if (!$table->hasColumn('target_host')) {
            $table->addColumn('target_host', 'string', ['limit' => 253, 'null' => true, 'comment' => 'confirmed host name from site_domains the token may be claimed on']);
            $changed = true;
        }
        if (!$table->hasColumn('flow_hash')) {
            $table->addColumn('flow_hash', 'char', ['limit' => 64, 'null' => true, 'comment' => 'sha256 binding to the initiating browser flow cookie']);
            $changed = true;
        }
        if (!$table->hasColumn('purpose')) {
            $table->addColumn('purpose', 'string', ['limit' => 16, 'null' => false, 'default' => 'login', 'comment' => 'login | switch | proof | passkey_setup | proof_start']);
            $changed = true;
        }
        if (!$table->hasColumn('proof_kind')) {
            $table->addColumn('proof_kind', 'string', ['limit' => 16, 'null' => true, 'comment' => 'fresh credential proof kind carried from the primary sign-in (password | code | backup | passkey)']);
            $changed = true;
        }
        if (!$table->hasColumn('landing')) {
            $table->addColumn('landing', 'string', ['limit' => 255, 'null' => true, 'comment' => 'validated internal admin landing query']);
            $changed = true;
        }
        if (!$table->hasColumn('context')) {
            $table->addColumn('context', 'text', ['null' => true, 'comment' => 'JSON context for primary-site passkey setup and remote proof tokens']);
            $changed = true;
        }
        if (!$this->getAdapter()->hasIndexByName('handoff_tokens', 'ix_handoff_tokens_expires_at')) {
            $table->addIndex(['expires_at'], ['name' => 'ix_handoff_tokens_expires_at']);
            $changed = true;
        }
        if ($changed) {
            $table->update();
        }
    }

    public function down(): void
    {
        if (MigrationSupport::ownerTableInSiteRun($this->getAdapter(), 'handoff_tokens')) {
            return;
        }
        $table = $this->table('handoff_tokens');
        $changed = false;
        if ($this->getAdapter()->hasIndexByName('handoff_tokens', 'ix_handoff_tokens_expires_at')) {
            $table->removeIndexByName('ix_handoff_tokens_expires_at');
            $changed = true;
        }
        foreach (['context', 'landing', 'proof_kind', 'purpose', 'flow_hash', 'target_host'] as $column) {
            if ($table->hasColumn($column)) {
                $table->removeColumn($column);
                $changed = true;
            }
        }
        if ($changed) {
            $table->update();
        }
    }
}
