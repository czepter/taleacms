<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Talea\Admin\Modules\Settings as SettingsModule;
use Talea\Admin\SensitiveSettings;
use Talea\Core\Backup;
use Talea\Core\RestoreGuard;
use Talea\Core\Sites;
use Talea\Core\Vault;

/** What a restore keeps as it is today (#360): the list of settings must follow every secret and every setting that steers where data goes. */
final class RestoreGuardTest extends TestCase
{
    public function testEverySealedSecretAndEveryWatchedSettingStaysAsItIsToday(): void
    {
        $kept = RestoreGuard::SETTINGS;
        $this->assertSame([], array_values(array_diff(Vault::SETTINGS, $kept)), 'a sealed secret of the backup would bring back an old key');
        foreach ([SensitiveSettings::CONNECTIONS, SensitiveSettings::WEBHOOKS, SensitiveSettings::BACKUPS] as $group) {
            $this->assertSame([], array_values(array_diff($group, $kept)), 'a connection, webhook or backup setting would be switched back by a restore');
        }
        $this->assertContains('remote_backup_keep_days', $kept, 'the retention of off-site copies is today\'s as well');
        $this->assertSame(array_values(array_unique($kept)), $kept, 'no setting is listed twice');
    }

    public function testEverySecretTypedSettingIsKept(): void
    {
        $fields = (new \ReflectionClassConstant(SettingsModule::class, 'FIELDS'))->getValue();
        foreach ($fields as $tab => $tabFields) {
            foreach ($tabFields as $key => $type) {
                if ($type === 'secret' || str_starts_with((string) $type, 'secret:')) {
                    $this->assertContains($key, RestoreGuard::SETTINGS, $key . ' (' . $tab . ') is a secret: a restore keeps today\'s');
                }
            }
        }
    }

    public function testTheSigningKeyAndTheFingerprintKeyAreKept(): void
    {
        $this->assertContains('secret_key', RestoreGuard::SETTINGS);
        $this->assertContains('suppression_key', RestoreGuard::SETTINGS, 'without today\'s key the fingerprints of erased people would no longer match');
    }

    public function testTheIdentityOfTheInstallationSurvivesARestoreOfAFileThatLacksIt(): void
    {
        $this->assertContains('install_id', RestoreGuard::SETTINGS);
    }

    public function testWhatNeverTravelsIsNamedInEveryPlace(): void
    {
        foreach (['suppressions', 'newsletter_starts', 'indexnow_urls'] as $table) {
            $this->assertContains($table, Backup::NEVER_RESTORED, $table . ' is no part of a backup and a file that names it is refused');
            $this->assertContains($table, Sites::TRANSFER_SKIP, $table . ' does not move with a transfer between owners');
            $this->assertStringContainsString("'" . $table . "'", (string) file_get_contents(TALEA_ROOT . '/system/src/Core/Sites.php'), $table . ' is not cloned');
        }
    }
}
