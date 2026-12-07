<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Talea\Core\MigrationSupport;

/**
 * Saved replies for enquiries (Core\SavedReplies): short texts the owner answers with, one list per language version ('' = the
 * default language), at most 30 each, with the customer's name, the topic and the company name filled in when one is used.
 */
final class CreateSavedReplies extends AbstractMigration
{
    public function change(): void
    {
        $this->table('saved_replies', ['id' => false, 'primary_key' => ['reply_id']])
            ->addColumn('reply_id', 'integer', ['signed' => false, 'identity' => true, 'null' => false])
            ->addColumn('public_id', ...MigrationSupport::publicId($this->getAdapter()))
            ->addColumn('language', 'string', ['limit' => 35, 'null' => false, 'default' => '', 'comment' => 'language version; empty = the default language'])
            ->addColumn('name', 'string', ['limit' => 120, 'null' => false])
            ->addColumn('body', 'text', ['null' => false])
            ->addColumn('position', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addColumn('updated_at', 'datetime', ['null' => true])
            ->addIndex(['public_id'], ['name' => 'uq_saved_replies_public_id', 'unique' => true])
            ->addIndex(['language', 'position'], ['name' => 'ix_saved_replies_language'])
            ->create();
    }
}
