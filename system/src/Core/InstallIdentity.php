<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Which installation a database is. A backup names it in its header (`-- install: <id>`); a restore compares it with today's to decide whether
 * the file is a backup of THIS installation (today's accounts, keys and queues are kept, the file's accounts are blocked) or the old site's
 * backup on a fresh installation (disaster recovery: the file's accounts are the way in, and the installation goes on as the one it was).
 * Who is in the file is no evidence: every account of today may be newer than a backup of the same installation.
 *
 * The id is the setting `install_id` of the install's first site, made once and never shown (a random UUID). It travels in the backup like
 * any setting, so a restored site keeps its identity and the next backup carries it on; a restore of a file that lacks it (made before the
 * identity existed) keeps today's (RestoreGuard::SETTINGS). A backup without the header line is taken for this installation's.
 */
final class InstallIdentity
{
    public const string SETTING = 'install_id';

    /** The id of this installation; made on first use. Two processes that meet end up with the same one. */
    public static function id(Db $db): string
    {
        $site = $db->forOwner($db->installPrefix);
        $read = static fn (): string => trim((new Settings($site))->raw(self::SETTING));
        $id = $read();
        if ($id === '') {
            $new = Uuid::v4();
            $site->insertIgnore('settings', ['name' => self::SETTING, 'value' => $new]);
            $site->run("UPDATE {settings} SET value = ? WHERE name = ? AND value = ''", [$new, self::SETTING]);
            $id = $read();
        }

        return $id;
    }
}
