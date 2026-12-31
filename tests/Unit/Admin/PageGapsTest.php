<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Talea\Admin\PageGaps;
use Talea\Core\Language;

/**
 * Unit tests for PageGaps (TALEA-205): per-page gap detection, placeholder extraction,
 * comma-separated summaries without middle dots, dynamic headings, and German translations.
 */
final class PageGapsTest extends TestCase
{
    protected function setUp(): void
    {
        Language::set('en', 'admin-');
        Language::setAdminRegister('informal');
    }

    protected function tearDown(): void
    {
        Language::set('en');
        Language::setAdminRegister('');
    }

    public function testForRowDetectsMissingDescriptionFocusKeywordAndPlaceholders(): void
    {
        $row = [
            'noindex' => 0,
            'description' => '   ',
            'focus_keywords' => '',
            'has_placeholders' => 1,
        ];

        $gaps = PageGaps::forRow($row, scored: true);
        $this->assertSame(['description', 'focus_keyword', 'placeholders'], array_column($gaps, 'key'));
        $this->assertSame('Description, Search term, Placeholders in square brackets', PageGaps::summary($gaps));
        $this->assertStringNotContainsString('·', PageGaps::summary($gaps));

        // Without Page check (scored: false), focus keyword is not flagged as missing
        $unscored = PageGaps::forRow($row, scored: false);
        $this->assertSame(['description', 'placeholders'], array_column($unscored, 'key'));
    }

    public function testNoindexSuppressesSearchGapsButKeepsPlaceholders(): void
    {
        $row = [
            'noindex' => 1,
            'description' => '',
            'focus_keywords' => '',
            'has_placeholders' => 1,
        ];

        $gaps = PageGaps::forRow($row, scored: true);
        $this->assertSame(['placeholders'], array_column($gaps, 'key'));

        $cleanNoindex = ['noindex' => 1, 'description' => '', 'focus_keywords' => '', 'has_placeholders' => 0];
        $this->assertSame([], PageGaps::forRow($cleanNoindex, scored: true));
    }

    public function testCompletePageHasNoGaps(): void
    {
        $row = [
            'noindex' => 0,
            'description' => 'Wedding photography in Jena and Thuringia.',
            'focus_keywords' => 'wedding photographer Jena',
            'has_placeholders' => 0,
        ];

        $this->assertSame([], PageGaps::forRow($row, scored: true));
        $this->assertSame('', PageGaps::summary([]));
    }

    public function testPlaceholderSamplesReadsBuildDraftBeforePublishedBuildAndText(): void
    {
        $draftBuild = json_encode([
            'v' => 1,
            'children' => [[
                'id' => 's1',
                'type' => 'section',
                'children' => [
                    ['id' => 't1', 'type' => 'text', 'content' => ['html' => '<p>Hello [Customer name] from [City]</p>']],
                    ['id' => 't2', 'type' => 'text', 'content' => ['html' => '<p>Price [price] and [phone]</p>']],
                ],
            ]],
        ]);
        $samples = PageGaps::placeholderSamples(['build_draft' => $draftBuild, 'build' => null, 'text' => '']);
        $this->assertSame(['[Customer name]', '[price]'], $samples);

        $textSamples = PageGaps::placeholderSamples([
            'build_draft' => null,
            'build' => null,
            'text' => '<p>Responsible: [Company name], [Street], [Email], [Phone]</p>',
        ]);
        $this->assertSame(['[Company name]', '[Street]', '[Email]'], $textSamples);
    }

    public function testHeadingsAndSqlCondition(): void
    {
        $this->assertSame('Pages', PageGaps::heading(0));
        $this->assertSame('1 page is missing something', PageGaps::heading(1));
        $this->assertSame('4 pages are missing something', PageGaps::heading(4));
        $this->assertSame('Pages', PageGaps::heading(4, trash: true));

        $scoredSql = PageGaps::sqlCondition(true);
        $this->assertStringContainsString('description', $scoredSql);
        $this->assertStringContainsString('focus_keywords', $scoredSql);
        $this->assertStringContainsString("COALESCE(build_draft, build, text, '')", $scoredSql);

        $unscoredSql = PageGaps::sqlCondition(false);
        $this->assertStringNotContainsString('focus_keywords', $unscoredSql);

        $this->assertStringContainsString('REGEXP', PageGaps::sqlCondition(true, new \Talea\Core\Dialect\MySql()));
        $this->assertStringContainsString(' ~ ', PageGaps::sqlCondition(true, new \Talea\Core\Dialect\Postgres()));
        $this->assertStringContainsString('talea_has_placeholder(', PageGaps::sqlCondition(true, new \Talea\Core\Dialect\Sqlite()));
    }

    public function testGermanTranslationsCoverFormalAndInformalStates(): void
    {
        Language::setAdminRegister('formal');
        Language::set('de', 'admin-');
        $this->assertSame('Alle Seiten sind ausgefüllt', t('All pages are filled in'));
        $this->assertSame('Alle Seiten ansehen', t('View all pages'));
        $this->assertSame('Die Seiten konnten nicht geladen werden.', t('The pages could not be loaded.'));
        $this->assertSame('Erneut laden', t('Reload'));
        $this->assertSame('Bei 4 Seiten fehlt noch etwas', PageGaps::heading(4));
        $this->assertStringContainsString('können Sie nicht bearbeiten', t('View only – you cannot edit published pages.'));
        $this->assertStringContainsString('Laden Sie neu', t('This page was changed elsewhere in the meantime. Reload to see the current state.'));

        Language::setAdminRegister('informal');
        Language::set('de', 'admin-');
        $this->assertStringContainsString('kannst du nicht bearbeiten', t('View only – you cannot edit published pages.'));
        $this->assertStringContainsString('Lade neu', t('This page was changed elsewhere in the meantime. Reload to see the current state.'));
    }
}
