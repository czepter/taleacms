<?php

declare(strict_types=1);

namespace Talea\Admin;

use Talea\Core\Settings;
use Talea\Core\Vault;

/**
 * The settings a stolen session must not be able to change without proving who is at the keyboard (Auth::requireFresh): what runs
 * on every page (code and script hosts), where data and mail go (connections to outside services, webhooks), where the backups
 * go and the address of the site (the links of password resets are built from it). Admin\Modules\Settings::actionSave compares them before and after a save and keeps the old value when the proof is missing;
 * the tab shows the confirmation row (views/admin/fresh_proof) while it holds one of them. Not among them: values that only
 * decide how a page looks or reads. `tests/Unit/SensitiveSettingsTest.php` guards the lists: every `code` and `secret` field is here.
 */
final class SensitiveSettings
{
    /** Code and script hosts: what the visitor's browser runs on every page. */
    public const array CODE = ['head_code', 'marketing_code', 'cookies_external_code', 'gtm_id', 'matomo_url', 'matomo_id', 'plausible_url', 'umami_url'];

    /** Credentials and targets of outside services: the writing assistant, the mailing service, the mail server, the CAPTCHA. */
    public const array CONNECTIONS = [
        'ai_provider', 'ai_key', 'newsletter_service', 'newsletter_key', 'newsletter_list', 'newsletter_webhook',
        'mail_mode', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_provider', 'smtp_user', 'smtp_password',
        'captcha_provider', 'captcha_site_key', 'captcha_secret', 'captcha_fail_open',
    ];

    /** Where every new enquiry and every published news item is sent. */
    public const array WEBHOOKS = ['webhook_enquiries', 'webhook_url'];

    /** Where the backups are copied to and whether they are made. */
    public const array BACKUPS = ['remote_backup', 'backup_host', 'backup_user', 'backup_password', 'backup_folder', 'backup_region', 'auto_backups', 'backup_media', 'remote_backup_keep_days'];

    /**
     * The addresses of the site: the links of password resets and invitations are built from site_url, so it decides where a stolen
     * reset link leads; printed short addresses and QR codes are built from short_link_domain.
     */
    public const array ADDRESS = ['site_url', 'redirect_to_site_url', 'short_link_domain'];

    /** The group names a refusal names (translated where they are shown). */
    public const array GROUPS = ['code' => 'code for every page', 'connections' => 'connections to outside services', 'webhooks' => 'webhooks', 'backups' => 'backup settings', 'address' => 'the site address'];

    /** @return list<string> */
    public static function keys(): array
    {
        return [...self::CODE, ...self::CONNECTIONS, ...self::WEBHOOKS, ...self::BACKUPS, ...self::ADDRESS];
    }

    /**
     * The sensitive ones among $keys, in the order they have there.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    public static function among(array $keys): array
    {
        return array_values(array_intersect($keys, self::keys()));
    }

    /** Which group a sensitive key belongs to (a key of GROUPS), '' for any other. */
    public static function group(string $key): string
    {
        return match (true) {
            in_array($key, self::CODE, true) => 'code',
            in_array($key, self::CONNECTIONS, true) => 'connections',
            in_array($key, self::WEBHOOKS, true) => 'webhooks',
            in_array($key, self::BACKUPS, true) => 'backups',
            in_array($key, self::ADDRESS, true) => 'address',
            default => '',
        };
    }

    /**
     * The values of the watched keys now: the "before" of a save.
     *
     * @param list<string> $keys
     * @return array<string, string>
     */
    public static function snapshot(Settings $settings, array $keys): array
    {
        $values = [];
        foreach (self::among($keys) as $key) {
            $values[$key] = $settings->get($key);
        }

        return $values;
    }

    /**
     * The sealed secrets among $keys exactly as they are stored (the "before" of a save, next to snapshot()). A sealed value that cannot be
     * opened reads as empty, so putting back what snapshot() read would erase it for good: restore() puts the stored value back instead.
     *
     * @param list<string> $keys
     * @return array<string, string>
     */
    public static function stored(Settings $settings, array $keys): array
    {
        $stored = [];
        foreach (self::among($keys) as $key) {
            if (in_array($key, Vault::SETTINGS, true) && Vault::isSealed($settings->raw($key))) {
                $stored[$key] = $settings->raw($key);
            }
        }

        return $stored;
    }

    /**
     * Puts the "before" of a refused save back: a sealed secret as it was stored, any other value as snapshot() read it.
     *
     * @param list<string> $keys
     * @param array<string, string> $before from snapshot()
     * @param array<string, string> $stored from stored()
     */
    public static function restore(Settings $settings, array $keys, array $before, array $stored): void
    {
        foreach ($keys as $key) {
            if (isset($stored[$key])) {
                $settings->setStored($key, $stored[$key]);
            } else {
                $settings->set($key, $before[$key]);
            }
        }
    }

    /**
     * The watched keys whose value is not the one in $before.
     *
     * @param array<string, string> $before
     * @return list<string>
     */
    public static function changed(Settings $settings, array $before): array
    {
        return array_values(array_filter(array_keys($before), static fn (string $key): bool => self::comparable($key, $settings->get($key)) !== self::comparable($key, $before[$key])));
    }

    /**
     * A value as it counts in the comparison of changed(): what a form sends for "nothing chosen" is not a change.
     * A browser posts code with CRLF line endings, so code that only differs in them is the same code. The mail service of the
     * Mail tab is '' until the tab is saved for the first time, and the form always sends a choice – "other" for a server that is no
     * mail service – which changes nothing about where mail goes (MailServices::server() returns null for it).
     */
    private static function comparable(string $key, string $value): string
    {
        $value = str_replace("\r\n", "\n", $value);

        return $key === \Talea\Core\MailServices::SETTING && $value === \Talea\Core\MailServices::OTHER ? '' : $value;
    }

    /**
     * The group names of $keys as one sentence part, translated.
     *
     * @param list<string> $keys
     */
    public static function describe(array $keys): string
    {
        $groups = array_values(array_unique(array_map(self::group(...), $keys)));

        return implode(', ', array_map(static fn (string $group): string => t(self::GROUPS[$group] ?? 'settings'), $groups));
    }
}
