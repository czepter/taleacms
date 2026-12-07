<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * One page cannot stall the website import. A page that makes the host stop the import (the step ran out of time, the host cut it off
 * for time or memory) twice without getting any further is skipped and named in the result; the rest of the site comes in. A heavy page
 * that is still downloading new images or files is finished in the next steps instead.
 *
 * How a stop is noticed: before a page is touched the state says which page it is and how much had been brought over so far (the rows of
 * tl_import_map of this site) and is written to disk; a finished step clears it. A step that finds the marker still there was stopped
 * on that page: with more rows now it made progress (the count starts again), without it the stop is counted. A pause for lack of time
 * (WebImportPaused) is counted the same way. The counters live in the import state (stalls: address => stops), the pages given up
 * in stalled (listed) and result.stalled (counted).
 */
final class WebImportStalls
{
    /** Stops without progress after which a page is skipped. */
    public const int LIMIT = 2;

    /**
     * How much of the site has been brought over: the rows of the import map of this import's site.
     *
     * @param array<string, mixed> $state
     */
    public static function progress(Db $db, array $state): int
    {
        return (int) $db->value('SELECT COUNT(*) FROM {import_map} WHERE source = ?', ['web:' . mb_substr((string) $state['domain'], 0, 36)]);
    }

    /**
     * A step starts: did the last one stop on a page? The page is counted – or, when it brought something over meanwhile, forgiven – and
     * given up when this was its second stop.
     *
     * @param array<string, mixed> $state
     * @param list<string> $urls the addresses of the import in order
     */
    public static function settle(Db $db, array &$state, array $urls): void
    {
        $working = $state['working'] ?? null;
        $state['working'] = null;
        if (!is_array($working) || ($urls[(int) $state['position']] ?? null) !== ($working['url'] ?? '')) {
            return;
        }
        if (self::stopped($db, $state, (string) $working['url'], (int) ($working['marks'] ?? 0))) {
            $state['position']++;
        }
    }

    /**
     * The page was stopped. Returns true when this was its second stop without progress and it is given up (the caller moves on).
     *
     * @param array<string, mixed> $state
     * @param int $before the progress when the page was started
     */
    public static function stopped(Db $db, array &$state, string $url, int $before): bool
    {
        if (self::progress($db, $state) > $before) {
            unset($state['stalls'][$url]); // it brought something over: a heavy page, not a stuck one
            return false;
        }
        $state['stalls'][$url] = (int) ($state['stalls'][$url] ?? 0) + 1;
        if ($state['stalls'][$url] < self::LIMIT) {
            return false;
        }
        unset($state['stalls'][$url]);
        $state['result']['stalled'] = (int) ($state['result']['stalled'] ?? 0) + 1;
        if (count($state['stalled'] ?? []) < WpImport::MAX_LISTED) {
            $query = (string) parse_url($url, PHP_URL_QUERY);
            $state['stalled'][] = ['path' => mb_substr('/' . WebImport::path($url) . ($query !== '' ? '?' . $query : ''), 0, 200)];
        }

        return true;
    }

    /**
     * The page is about to be touched: written down, and on disk, so a step the host kills leaves it behind.
     *
     * @param array<string, mixed> $state
     */
    public static function begin(Db $db, array &$state, string $url): int
    {
        $before = self::progress($db, $state);
        $state['working'] = ['url' => $url, 'marks' => $before];
        WebImport::save($state);

        return $before;
    }
}
