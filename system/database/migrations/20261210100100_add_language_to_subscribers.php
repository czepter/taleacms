<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * The language version a subscriber signed up in ('' = the default language, as on pages), so a newsletter on a multilingual site can go to
 * one language only (Core\MailingAudience). Subscribers from before stay '' – the default language.
 */
final class AddLanguageToSubscribers extends AbstractMigration
{
    public function change(): void
    {
        $this->table('subscribers')
            ->addColumn('language', 'string', ['limit' => 35, 'null' => false, 'default' => '', 'comment' => 'the language version of the sign-up page (empty = the default language)'])
            ->update();
    }
}
