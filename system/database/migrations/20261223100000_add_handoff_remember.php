<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Multisite, handoff tokens (docs/specs/multisite.md): "stay signed in" goes along to the other site, so a token keeps until when the
 * browser that asked for it is remembered. Owner table.
 */
final class AddHandoffRemember extends AbstractMigration
{
    public function change(): void
    {
        $this->table('handoff_tokens')
            ->addColumn('remember', 'string', ['limit' => 60, 'null' => true, 'comment' => '"<UTC expiry> <fingerprint>" of the "stay signed in" of the browser that asked for the token; NULL = it has none'])
            ->update();
    }
}
