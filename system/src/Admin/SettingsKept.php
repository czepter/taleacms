<?php

declare(strict_types=1);

namespace Talea\Admin;

use Talea\Core\Messages;
use Talea\Core\Response;

/**
 * What a save of settings did not apply, kept for the form (used by Admin\Modules\Settings): the fields are highlighted and show what the
 * person typed when the tab opens again (the session key settings_invalid, read by Settings::actionList), and the message names them.
 * The ones refused for want of a proof are told apart ('proof'): the confirmation dialog of the tab asks again for as long as they stand there.
 */
trait SettingsKept
{
    /**
     * Fields a save did not apply: they are highlighted and show the given values (what the person typed) when the tab opens again.
     *
     * @param list<string> $fields
     * @param array<string, string> $values
     */
    private function retain(string $tab, array $fields, array $values, bool $forProof = false): void
    {
        $kept = $this->app->session->get('settings_invalid');
        $kept = is_array($kept) && ($kept['tab'] ?? '') === $tab ? $kept : ['tab' => $tab, 'fields' => [], 'values' => [], 'proof' => []];
        $this->app->session->set('settings_invalid', ['tab' => $tab, 'fields' => [...$kept['fields'], ...$fields], 'values' => $values + $kept['values'],
            'proof' => [...($kept['proof'] ?? []), ...($forProof ? $fields : [])]]);
    }

    /**
     * Sensitive settings that came without a proof (SensitiveSettings): the old values stay, and what the person typed goes back into
     * the form – except a secret, which is never printed back.
     *
     * @param list<string> $keys
     * @param array<string, string> $before
     * @param array<string, string> $stored the sealed secrets as they were stored (SensitiveSettings::stored): one that cannot be opened reads as empty
     */
    private function keepRefused(string $tab, array $keys, array $before, array $stored): void
    {
        $settings = $this->app->settings();
        $types = $this->fields($tab);
        $typed = [];
        foreach ($keys as $key) {
            if (!str_starts_with($types[$key] ?? '', 'secret')) {
                $typed[$key] = $settings->get($key);
            }
        }
        SensitiveSettings::restore($settings, $keys, $before, $stored);
        $this->retain($tab, $keys, $typed, forProof: true);
    }

    /** Invalid values: a message with the field names as the user sees them, and the entered values back into the highlighted fields. */
    private function rejectInvalid(string $tab, array $errors, array $given): Response
    {
        $message = $this->invalidMessage($tab, $errors, $given);
        $this->app->session->set('settings_invalid', ['tab' => $tab, 'fields' => $errors, 'values' => $given]);

        return $this->back($message, '', $this->tabParams($tab), 'error');
    }

    /** What a save says about fields that were not saved because of their format (their names as the user sees them); the other settings are saved. */
    private function invalidMessage(string $tab, array $errors, array $given): string
    {
        $template = (string) @file_get_contents(TALEA_SYSTEM . '/views/admin/settings/' . $tab . '.php');
        $names = array_map(fn (string $key): string => ($parsed = Messages::parseKey($key)) !== null
            ? MessageSettings::invalid($parsed, $given[$key] ?? '')
            : (preg_match('/\$field\(\s*\'' . preg_quote($key, '/') . '\',\s*\'([^\']+)\'/', $template, $m) ? '„' . t($m[1]) . '“' : $key), $errors);

        return t('These fields have an invalid format and were not saved: %s. Please correct them (they are highlighted); the other settings are saved.', implode(', ', $names));
    }
}
