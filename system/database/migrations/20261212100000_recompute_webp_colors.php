<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Talea\Core\MigrationSupport;

/**
 * A transparent WebP gets no background colour (#397), but one that was shown before has it stored. The colour of every WebP is
 * emptied, so Front\ImageHtml computes it again on the next view. down() has nothing to undo.
 */
final class RecomputeWebpColors extends AbstractMigration
{
    public function up(): void
    {
        // media is an owner table: the owner's own run changes it, a further site's run leaves it
        if (MigrationSupport::ownerTableInSiteRun($this->getAdapter(), 'media')) {
            return;
        }
        $this->getUpdateBuilder()->update($this->getAdapter()->getOption('table_prefix') . 'media')->set('color', '')->where(['image_path LIKE' => '%.webp'])->execute();
    }

    public function down(): void {}
}
