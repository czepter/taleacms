<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * The proof of a consent given at a form (Builder\FormNews, Front\Subscription::fromForm): the wording of the news box the person ticked, the page
 * and the form it was on. The time is the sign-up time (created_at). Empty for a sign-up from the Newsletter element and for subscribers from before.
 */
final class AddConsentToSubscribers extends AbstractMigration
{
    public function change(): void
    {
        $this->table('subscribers')
            ->addColumn('consent_text', 'text', ['null' => true, 'comment' => 'the wording of the news box the person ticked'])
            ->addColumn('consent_page', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => 'the page with the form'])
            ->addColumn('consent_form', 'string', ['limit' => 120, 'null' => false, 'default' => '', 'comment' => 'the name of the form'])
            ->update();
    }
}
