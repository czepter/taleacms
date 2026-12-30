<?php

declare(strict_types=1);

namespace Talea\Admin;

use Talea\Builder\Build;
use Talea\Builder\Publisher;
use Talea\Builder\SampleContent;
use Talea\Core\Dialect\Dialect;
use Talea\Core\SeoFields;

/**
 * Pure gap analysis and SQL predicate for the redesigned Pages screen (TALEA-205).
 *
 * Computes what is still missing per page (description, focus keyword, placeholders in
 * square brackets) without fetching large content blobs in list queries.
 */
final class PageGaps
{
    /** Active content column expression matching placeholderSamples(): draft build, else published build, else text. */
    public const string CONTENT_SOURCE = "COALESCE(build_draft, build, text, '')";

    /**
     * Portable SQL predicate matching pages whose active content (build_draft, build, or text)
     * contains a square-bracket placeholder.
     */
    public static function placeholderSql(?Dialect $dialect = null): string
    {
        return $dialect !== null
            ? $dialect->hasPlaceholder(self::CONTENT_SOURCE)
            : self::CONTENT_SOURCE . " LIKE '%[_%]%'";
    }

    /**
     * Portable SQL predicate matching non-trashed pages with at least one gap.
     * Runs identically on MySQL 8, MariaDB 11.4+, PostgreSQL 18 and SQLite 3.40.
     */
    public static function sqlCondition(bool $scored, ?Dialect $dialect = null): string
    {
        $parts = [
            "(noindex = FALSE AND TRIM(COALESCE(description, '')) = '')",
            self::placeholderSql($dialect),
        ];
        if ($scored) {
            $parts[] = "(noindex = FALSE AND TRIM(COALESCE(focus_keywords, '')) = '')";
        }

        return '(' . implode(' OR ', $parts) . ')';
    }

    /**
     * Returns the ordered list of gaps for a page row.
     *
     * @param array<string, mixed> $page list row (with has_placeholders) or full row
     * @param bool $scored whether the Page check feature (focus keyword) is active
     * @param bool|null $hasPlaceholders explicit override when content was inspected in PHP
     * @return list<array{key: string, label: string}>
     */
    public static function forRow(array $page, bool $scored, ?bool $hasPlaceholders = null): array
    {
        $gaps = [];
        $noindex = !empty($page['noindex']);

        if (!$noindex && trim((string) ($page['description'] ?? '')) === '') {
            $gaps[] = ['key' => 'description', 'label' => t('Description')];
        }
        if ($scored && !$noindex && SeoFields::keywords((string) ($page['focus_keywords'] ?? '')) === []) {
            $gaps[] = ['key' => 'focus_keyword', 'label' => t('Search term')];
        }
        $placeholders = $hasPlaceholders ?? !empty($page['has_placeholders']);
        if ($placeholders) {
            $gaps[] = ['key' => 'placeholders', 'label' => t('Placeholders in square brackets')];
        }

        return $gaps;
    }

    /**
     * Inspects a full page row (build draft / published build / text) for square-bracket
     * placeholders and returns up to three distinct examples (read-only info for the panel).
     *
     * @param array<string, mixed> $page full row from {pages}
     * @return list<string>
     */
    public static function placeholderSamples(array $page): array
    {
        $build = Build::fromJson(Publisher::currentDraft($page) ?? ($page['build'] ?? null));
        if ($build !== null) {
            $found = array_values(array_unique(array_column(SampleContent::find($build), 'text')));

            return array_slice($found, 0, 3);
        }

        return array_slice(SampleContent::inText((string) ($page['text'] ?? '')), 0, 3);
    }

    /**
     * Comma-separated summary for the "What is missing" cell (never uses middle dots).
     *
     * @param list<array{key: string, label: string}> $gaps
     */
    public static function summary(array $gaps): string
    {
        return implode(', ', array_column($gaps, 'label'));
    }

    /**
     * Screen heading reflecting how many pages still have gaps.
     */
    public static function heading(int $gapCount, bool $trash = false): string
    {
        if ($trash || $gapCount <= 0) {
            return t('Pages');
        }
        if ($gapCount === 1) {
            return t('1 page is missing something');
        }

        return t('%d pages are missing something', $gapCount);
    }
}
