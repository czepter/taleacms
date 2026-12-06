<?php

declare(strict_types=1);

namespace Talea\Admin;

use Talea\Core\App;

/**
 * The code an administrator puts in the head of one page (pages.head_code): script on a public page, so changing it needs the same
 * fresh proof as the code for the whole site (Auth::requireFresh, SensitiveSettings). Saving the page with the code as it is needs none.
 * Only Admin\Modules\Pages::persist() calls this.
 */
final class PageHeadCode
{
    public const int MAX = 20000;

    /** The session key of what the settings sidebar's Advanced tab typed while the proof was missing: page public id => code. */
    private const string KEPT = 'page_head_code';

    /**
     * The code to store from a form's fields, and the reason it must not be stored yet.
     *
     * @param array<string, mixed>|null $page the stored page (its page_id), null = a new one
     * @param array<string, mixed> $in the form's fields
     * @param bool $sidebar saved from the settings sidebar: a refused code is kept for the tab to show again
     * @return array{0: ?string, 1: ?string} [the value (null = none), the untranslated refusal or null = proven or unchanged]
     */
    public static function fromInput(App $app, ?array $page, array $in, bool $sidebar = false): array
    {
        $typed = trim((string) ($in['head_code'] ?? '')) !== '' ? mb_substr((string) $in['head_code'], 0, self::MAX) : null;
        $id = (int) ($page['page_id'] ?? 0);
        $stored = $id > 0 ? $app->db()->value('SELECT head_code FROM {pages} WHERE page_id = ?', [$id]) : null;
        if (self::same($typed, $stored === null ? null : (string) $stored)) {
            return [$typed, null];
        }
        $refusal = $app->auth()->requireFresh($app->request);
        if ($refusal !== null && $sidebar && $id > 0) {
            $kept = (array) $app->session->get(self::KEPT);
            $app->session->set(self::KEPT, [(string) $app->db()->publicId('pages', $id) => (string) $typed] + $kept);
        }

        return [$typed, $refusal];
    }

    /** What the sidebar typed for this page and was refused, shown once; null = nothing. @param array<string, mixed> $page */
    public static function kept(App $app, array $page): ?string
    {
        $kept = (array) $app->session->get(self::KEPT);
        $code = $kept[(string) ($page['public_id'] ?? '')] ?? null;
        unset($kept[(string) ($page['public_id'] ?? '')]);
        $app->session->set(self::KEPT, $kept);

        return is_string($code) ? $code : null;
    }

    /** Code before and after a save, line endings aside (a browser posts CRLF for what is stored with LF). */
    private static function same(?string $typed, ?string $stored): bool
    {
        $plain = static fn (?string $code): ?string => $code === null || trim($code) === '' ? null : str_replace("\r\n", "\n", $code);

        return $plain($typed) === $plain($stored);
    }
}
