<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * A newsletter on its way can be stopped (Core\Mailing): pause, resume, cancel – and the send stops itself when the mail server fails too
 * often (the brake). Every change of status is one UPDATE that names the status it expects, so cron, a click and Claude never both win.
 *
 *  - pause    `sending` → `paused`: nothing goes out until a person resumes; the queue keeps its place. Claude's connection may do this.
 *  - resume   `paused` → `sending`: only a person (the administration); the brake starts counting afresh.
 *  - cancel   `sending` or `paused` → `cancelled`: what was not sent is dropped for good; only a person.
 *  - brake    5 of the last 50 e-mails failed at the mail server: the send pauses itself and the author gets an e-mail.
 *  - switching the Newsletter feature off pauses it too (Core\Mailing).
 */
final class MailingControl
{
    /** The brake: this many failures among the last WINDOW attempts pause the send. */
    public const int BRAKE_FAILURES = 5;
    public const int BRAKE_WINDOW = 50;

    /** The results of the attempts so far with one more at the end ('1' accepted, '0' failed), the last WINDOW of them. */
    public static function push(string $outcomes, bool $accepted): string
    {
        return substr($outcomes . ($accepted ? '1' : '0'), -self::BRAKE_WINDOW);
    }

    /** Did too many of the last attempts fail? */
    public static function tripped(string $outcomes): bool
    {
        return substr_count(substr($outcomes, -self::BRAKE_WINDOW), '0') >= self::BRAKE_FAILURES;
    }

    /** @return bool whether this call paused it (false = it was not being sent, or somebody paused it first) */
    public static function pause(App $app, int $id, string $notice = ''): bool
    {
        $changed = $app->db()->run("UPDATE {newsletters} SET status = 'paused', notice = ?, changed = ? WHERE id = ? AND status = 'sending'", [$notice, date('Y-m-d H:i:s'), $id])->rowCount() > 0;
        if ($changed) {
            $n = (array) Mailing::byId($app->db(), $id);
            \Talea\Admin\ChangeLog::write($app, 'newsletters', $notice === 'brake' ? 'paused by the brake' : 'pause', mb_substr((string) ($n['subject'] ?? ''), 0, 200));
        }

        return $changed;
    }

    /** @return bool whether it was paused and is being sent again */
    public static function resume(App $app, int $id): bool
    {
        $problem = Mailing::problem($app);
        if ($problem !== null) {
            throw new \DomainException($problem);
        }
        $changed = $app->db()->run("UPDATE {newsletters} SET status = 'sending', notice = '', outcomes = '', changed = ? WHERE id = ? AND status = 'paused'", [date('Y-m-d H:i:s'), $id])->rowCount() > 0;
        if ($changed) {
            // what was claimed for a later attempt when it stopped waits no longer
            $app->db()->run('UPDATE {newsletter_queue} SET next_attempt = NOW() WHERE newsletter_id = ? AND next_attempt IS NOT NULL', [$id]);
            \Talea\Admin\ChangeLog::write($app, 'newsletters', 'resume', mb_substr((string) ((array) Mailing::byId($app->db(), $id))['subject'], 0, 200));
        }

        return $changed;
    }

    /** @return bool whether it was on its way and is cancelled now; what was not sent is not */
    public static function cancel(App $app, int $id): bool
    {
        $db = $app->db();
        $changed = $db->run("UPDATE {newsletters} SET status = 'cancelled', finished_at = NOW(), changed = ? WHERE id = ? AND status IN ('sending', 'paused')", [date('Y-m-d H:i:s'), $id])->rowCount() > 0;
        if ($changed) {
            $db->delete('newsletter_queue', ['newsletter_id' => $id]);
            \Talea\Admin\ChangeLog::write($app, 'newsletters', 'cancel', mb_substr((string) ((array) Mailing::byId($db, $id))['subject'], 0, 200));
        }

        return $changed;
    }

    /** Pauses the newsletter because the mail server keeps failing, and tells its author (or the site e-mail) by e-mail. */
    public static function brake(App $app, int $id): void
    {
        if (!self::pause($app, $id, 'brake')) {
            return;
        }
        $db = $app->db();
        $n = (array) Mailing::byId($db, $id);
        Events::record($db, 'mail.newsletter_paused', 'error', mb_substr(t('The newsletter “%s” paused itself: %d of the last %d e-mails failed at the mail server.', (string) $n['subject'], self::BRAKE_FAILURES, self::BRAKE_WINDOW), 0, 255), ['newsletter' => $id]);
        self::tellAuthor($app, $n, t('Newsletter paused: %s', (string) $n['subject']),
            t('Hello,') . "\n\n" . t('your newsletter “%s” paused itself: at least %d of the last %d e-mails could not be handed to the mail server (%s).', (string) $n['subject'], self::BRAKE_FAILURES, self::BRAKE_WINDOW, mb_substr(Mail::$error, 0, 160)) . "\n\n"
            . t('Nothing more goes out until you resume it. Check the mail settings (Settings → Mail) and the status of your mail service, then open the newsletter and choose Resume – or cancel it.') . "\n"
            . Mailing::absolute($app, 'admin.php?module=newsletters&action=edit&id=' . $n['public_id']) . "\n");
    }

    /** An e-mail about a newsletter to its author, or to the site e-mail when the author has no usable address. @param array<string, mixed> $n */
    public static function tellAuthor(App $app, array $n, string $subject, string $text): void
    {
        $s = $app->settings();
        $to = (string) ($n['author'] !== null ? $app->db()->value('SELECT email FROM {users} WHERE user_id = ?', [(int) $n['author']]) : '');
        $to = filter_var($to, FILTER_VALIDATE_EMAIL) !== false ? $to : (string) $s->get('site_email');
        if ($to !== '') {
            Mail::send($s, $to, $subject, $text);
        }
    }
}
