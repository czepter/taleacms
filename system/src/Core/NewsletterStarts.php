<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * The newsletters that started sending, by public id. The table `newsletter_starts` is never part of a backup, an export or a clone and a
 * restore never touches it: it is how Core\RestoreGuard knows that a newsletter which a restored file holds as scheduled or sending has gone
 * out since – also when it was deleted afterwards (Mailing::delete allows that for a sent one) – and keeps it from being mailed again.
 */
final class NewsletterStarts
{
    /** Remembers that a newsletter started (written when it leaves draft or scheduled, and by a restore for every newsletter it finds sending, paused or sent). */
    public static function record(Db $db, string $publicId): void
    {
        if ($publicId !== '' && $db->tableExists('newsletter_starts')) {
            $db->insertIgnore('newsletter_starts', ['newsletter' => $publicId, 'started_at' => date('Y-m-d H:i:s')]);
        }
    }

    /** @return array<string, true> public id => true */
    public static function all(Db $db): array
    {
        return $db->tableExists('newsletter_starts') ? array_fill_keys(array_map('strval', $db->run('SELECT newsletter FROM {newsletter_starts}')->fetchAll(\PDO::FETCH_COLUMN)), true) : [];
    }
}
