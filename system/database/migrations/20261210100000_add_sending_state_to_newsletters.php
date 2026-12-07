<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * What a newsletter on its way needs besides the queue (Core\Mailing): how many addresses it did not write to (on the suppression list or gone
 * before their turn), who it goes to (the audience), the last results for the brake, and why it stopped on its own. The statuses paused and
 * cancelled need no column: `status` is a short string.
 */
final class AddSendingStateToNewsletters extends AbstractMigration
{
    public function change(): void
    {
        $this->table('newsletters')
            ->addColumn('skipped_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => 'recipients not written to: kept on the suppression list, or unsubscribed before their turn (recipients = sent + failed + skipped)'])
            ->addColumn('audience', 'string', ['limit' => 35, 'null' => false, 'default' => 'all', 'comment' => 'who it goes to: all | a language code of the site'])
            ->addColumn('outcomes', 'string', ['limit' => 50, 'null' => false, 'default' => '', 'comment' => 'the last results of the sending, 1 = accepted by the mail server, 0 = failed (the brake looks at the last 50)'])
            ->addColumn('notice', 'string', ['limit' => 20, 'null' => false, 'default' => '', 'comment' => 'why it stopped on its own: brake | audience | company'])
            ->update();
    }
}
