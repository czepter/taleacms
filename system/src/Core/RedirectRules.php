<?php

declare(strict_types=1);

namespace Talea\Core;

/** Redirect rules beyond the exact address: how a rule matches a path and what it points to, and what a rule may say. */
final class RedirectRules
{
    public const array TYPES = [301, 302, 307, 410, 451];
    public const array MATCHES = ['exact', 'contains', 'starts', 'ends', 'regex'];

    /**
     * The address a stored exact path stands for, as Front\Kernel::redirectRule matches requests: `x.html` answers /x and `de/x`
     * answers /de/x, so a trailing .html goes and a leading additional language is split off.
     *
     * @return array{0: string, 1: string} language ('' = none) and the path without it, no slashes around it
     */
    public static function address(Settings $s, string $path): array
    {
        $path = (string) preg_replace('#\.html$#', '', trim(rawurldecode($path), '/ '));
        $segments = explode('/', $path);
        if (count($segments) > 1 && in_array($segments[0], Language::additional($s), true)) {
            return [array_shift($segments), implode('/', $segments)];
        }

        return ['', $path];
    }

    /**
     * The stored rule that answers an address of a language version, with its expanded `target`; null when there is none, or when
     * following it would circle (see circles()). `$exactOnly` skips the other match types.
     *
     * @return array<string, mixed>|null
     */
    public static function find(Db $db, Settings $settings, string $language, string $path, bool $exactOnly): ?array
    {
        $patterns = null;
        $rule = self::first($db, $language, $path, $exactOnly, $patterns);

        return $rule !== null && !self::circles($db, $settings, $language, $path, $rule, $patterns) ? $rule : null;
    }

    /** @param list<array<string, mixed>>|null $patterns the pattern rules, once read */
    private static function first(Db $db, string $language, string $path, bool $exactOnly, ?array &$patterns): ?array
    {
        // a language version's redirects carry its prefix (en/old: /old may be another page's – with slugs per language, or from a
        // Polylang or WPML import), so in a language version the prefixed form comes first; the form without it still answers
        $sources = $language !== '' ? [$language . '/' . $path, $path] : [$path];
        $pathPlain = (string) preg_replace('#\.html$#', '', $path);
        if ($language !== '') {
            $prefixed = $language . '/' . $path;
            $prefixedPlain = (string) preg_replace('#\.html$#', '', $prefixed);
            $candidates = array_values(array_unique([$prefixed, $prefixedPlain, $prefixedPlain . '.html', $path, $pathPlain, $pathPlain . '.html']));
            $in = implode(', ', array_fill(0, count($candidates), '?'));
            $rule = $db->one(
                "SELECT * FROM {redirects} WHERE from_path IN ({$in}) AND active = TRUE AND match_type = 'exact'"
                . ' ORDER BY CASE WHEN from_path = ? THEN 0 WHEN from_path IN (?, ?) THEN 1 WHEN from_path = ? THEN 2 ELSE 3 END ASC LIMIT 1',
                [...$candidates, $prefixed, $prefixedPlain, $prefixedPlain . '.html', $path],
            );
        } else {
            $candidates = array_values(array_unique([$path, $pathPlain, $pathPlain . '.html']));
            $in = implode(', ', array_fill(0, count($candidates), '?'));
            $rule = $db->one(
                "SELECT * FROM {redirects} WHERE from_path IN ({$in}) AND active = TRUE AND match_type = 'exact'"
                . ' ORDER BY CASE WHEN from_path = ? THEN 0 ELSE 1 END ASC LIMIT 1',
                [...$candidates, $path],
            );
        }
        if ($rule !== null) {
            return $rule + ['target' => $rule['to_path']];
        }
        if ($exactOnly) {
            return null;
        }
        // no exact rule: the other match types, in the order they were made (a few hundred at most)
        $patterns ??= $db->all('SELECT * FROM {redirects} WHERE active = TRUE AND match_type <> \'exact\' ORDER BY redirect_id LIMIT 500');
        foreach ($patterns as $rule) {
            foreach ($sources as $source) {
                if (($target = self::target($rule, $source)) !== null) {
                    return $rule + ['target' => $target];
                }
            }
        }

        return null;
    }

    /**
     * Would following the rule come back to an address already passed? Two rules a/ -> b/ and b/ -> a/ (a swap) are both
     * useful, but an address neither has would circle forever: it gets the 404 page instead.
     */
    private static function circles(Db $db, Settings $settings, string $language, string $path, array $rule, ?array &$patterns): bool
    {
        $seen = [$language . '|' . $path => true];
        for ($step = 0; $step < 20; $step++) {
            if ((int) $rule['type'] >= 400 || preg_match('#^https?://#i', $rule['target'])) {
                return false;
            }
            [$prefix, $path] = self::address($settings, (string) strtok($rule['target'], '?#'));
            $language = $prefix !== '' ? $prefix : $language;
            // an item's file, calendar entry or text version lives as long as its page (name.ics of a whole calendar has no page of its own)
            $page = (string) preg_replace(str_contains($path, '/') ? '#(/latest|\.md|\.ics)$#' : '#\.md$#', '', $path);
            if ($path === '' || \Talea\Admin\Modules\Redirects::leadsToContent($db, ($language !== '' ? $language . '/' : '') . $page, true)) {
                return false;
            }
            if (isset($seen[$language . '|' . $path])) {
                return true;
            }
            $seen[$language . '|' . $path] = true;
            if (($rule = self::first($db, $language, $path, false, $patterns)) === null) {
                return false;
            }
        }

        return true;
    }

    /** The refusal message, null when the rule is fine. */
    public static function validate(string $from, string $to, string $match, int $type): ?string
    {
        $from = trim($from);
        $to = trim($to);
        if (!in_array($match, self::MATCHES, true)) {
            return t('Unknown match type.');
        }
        if (!in_array($type, self::TYPES, true)) {
            return t('Unknown redirect type.');
        }
        if ($from === '' || mb_strlen($from) > 255) {
            return t('The address or pattern must be 1 to 255 characters.');
        }
        if ($match === 'regex') {
            if (@preg_match(self::pattern($from), '') === false) {
                return t('The regular expression is not valid.');
            }
            // a rule that answers every address (or, for 410 and 451, the empty one) would swallow the whole site
            if (($type >= 400 && preg_match(self::pattern($from), '') === 1) || array_sum(array_map(fn (string $p): int => (int) preg_match(self::pattern($from), $p), ['x', 'a/b', 'zq-9'])) === 3) {
                return t('The pattern matches every address.');
            }
        } elseif (trim($from, '/') === '') {
            return t('The address or pattern must be 1 to 255 characters.');
        }
        if ($type < 400 && $to === '') {
            return t('A redirect needs a target.');
        }
        // a target that target() would never use: it could be saved and then silently never match
        // (a path has no spaces: "not a path" is a typo, not an address)
        if ($to !== '' && (preg_match('/[\x00-\x1f\x7f]/', $to) || (!preg_match('#^https?://#i', $to) && preg_match('#^(/[/\\\\]|\\\\|[a-z][a-z0-9+.-]*:)|\s#i', $to)))) {
            return t('The target must be a path on this site or a full https://… address.');
        }
        if (trim($from, '/') === trim($to, '/') && $to !== '') {
            return t('The address and the target are the same.');
        }
        if ($to !== '' && self::target(['match_type' => $match, 'from_path' => $from, 'to_path' => $to], $to) !== null) {
            return t('The target would match the rule itself: a loop.');
        }

        return null;
    }

    /** Where the rule sends the path, null when it does not match (also when the pattern fails at run time). */
    public static function target(array $rule, string $path): ?string
    {
        $path = trim($path, '/');
        $from = (string) $rule['from_path'];
        $to = (string) $rule['to_path'];
        $match = $rule['match_type'] ?? 'exact';
        if ($match === 'regex') {
            if (@preg_match(self::pattern($from), $path, $m) !== 1) {
                return null; // no match, or a PCRE error (backtrack limit): never a failure
            }

            return self::safe($to, preg_replace_callback('/\$([1-9])/', fn (array $x): string => $m[(int) $x[1]] ?? '', $to));
        }
        $from = trim($from, '/') . (str_ends_with($from, '/') && $match === 'starts' ? '/' : '');
        $lower = mb_strtolower($path);
        $needle = mb_strtolower($from);
        $hit = match ($match) {
            'exact' => $lower === $needle,
            'contains' => str_contains($lower, $needle),
            'starts' => str_starts_with($lower, $needle),
            'ends' => str_ends_with($lower, $needle),
            default => false,
        };
        if (!$hit) {
            return null;
        }

        return self::safe($to, $match === 'starts' && str_ends_with($to, '/') ? $to . mb_substr($path, mb_strlen($from)) : $to);
    }

    /**
     * The expanded target, null when substituting the visitor's text made it something the template did not say: only a template that
     * starts with http:// or https:// may leave the site, and only to the host the template names (a capture right after the host must
     * not turn https://shop.example.com$1 into …@evil.example); otherwise the result must stay a path of this site (no //host, no \, no scheme).
     */
    private static function safe(string $template, ?string $result): ?string
    {
        if ($result === null || preg_match('/[\x00-\x1f\x7f]/', $result)) {
            return null;
        }
        if (preg_match('#^https?://#i', $template)) {
            $host = parse_url((string) preg_replace('/\$[1-9]/', '', $template), PHP_URL_HOST);
            preg_match('#^https?://([^/?\#]*)#i', $result, $authority);

            return is_string($host) && $host !== '' && !str_contains($authority[1] ?? '@', '@') && strcasecmp((string) parse_url($result, PHP_URL_HOST), $host) === 0 ? $result : null;
        }

        return preg_match('#^(\\s|/[/\\\\]|\\\\|[a-z][a-z0-9+.-]*:)#i', $result) ? null : $result;
    }

    private static function pattern(string $from): string
    {
        return "\x01" . $from . "\x01iu"; // a control character as the delimiter cannot collide with the pattern
    }
}
