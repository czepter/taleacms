<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Sessions follow the second factor and Claude sessions belong to a person.
 *
 * users.session_epoch is mixed into the session fingerprint (Core\Auth::passwordHash): a change of the sign-in app or a passkey, or an
 * administrator's two-factor reset, raises it and every other live sign-in of the account ends, as a new password already does.
 * agent_sessions.user_id: the Claude changes of one connection name are grouped per person, so that two colleagues whose connections
 * are both called "Claude" no longer share one undo session (Core\AgentJournal). Sessions made before stay without a person.
 */
final class SessionsFollowTheSecondFactor extends AbstractMigration
{
    public function change(): void
    {
        $this->table('users')
            ->addColumn('session_epoch', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => 'raised when the second factor changes: part of the session fingerprint (Auth::passwordHash)'])
            ->update();
        $this->table('agent_sessions')
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => true, 'comment' => 'the person whose connection made the changes; NULL = a session from before this was recorded'])
            ->update();
    }
}
