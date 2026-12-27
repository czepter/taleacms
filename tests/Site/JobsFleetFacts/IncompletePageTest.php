<?php

declare(strict_types=1);

namespace Talea\Tests\Site\JobsFleetFacts;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\LinksConnectors\FakeServices;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * A short database error that takes out an element, the header, the footer or the pop-ups leaves a page with a hole: it is
 * served once, never kept in the page cache.
 */
#[Group('site')]
final class IncompletePageTest extends SiteTestCase
{
    use FakeServices;
    use PageCacheProbe;

    /**
     * Runs the test code while the rows matching $where (and only those) cannot be read: the table stands behind a view whose
     * column $column overflows for them. Not a missing table or column, so nothing may take it for "not installed yet".
     */
    private function whileRowsFail(string $table, string $column, string $where, callable $test): void
    {
        $statement = $this->site()->pdo->query("SELECT * FROM $table LIMIT 1");
        $columns = [];
        for ($i = 0; $i < $statement->columnCount(); $i++) {
            $name = $statement->getColumnMeta($i)['name'];
            $columns[] = $name === $column ? "CASE WHEN ABS(-9223372036854775807 - CASE WHEN $where THEN 1 ELSE 0 END) > 0 THEN $name END AS $name" : $name;
        }
        $statement = null;
        $this->site()->exec("ALTER TABLE $table RENAME TO {$table}_x");
        try {
            $this->site()->exec("CREATE VIEW $table AS SELECT " . implode(', ', $columns) . " FROM {$table}_x");
            $test();
        } finally {
            $this->site()->exec("DROP VIEW IF EXISTS $table");
            $this->site()->exec("ALTER TABLE {$table}_x RENAME TO $table");
        }
    }

    /**
     * One page view during the failure (run by $failing) has the hole and nothing else wrong and is logged once; nothing is
     * stored; the next view after it is complete and is cached again.
     *
     * @param list<string> $whole what the complete page shows
     * @param list<string> $lost which of it the failure takes away
     */
    private function assertHoleIsNotKept(string $path, array $whole, array $lost, callable $failing): void
    {
        $body = $this->assertStored($path, 'readable')->body;
        foreach ($whole as $mark) {
            $this->assertStringContainsString($mark, $body);
        }
        $this->site()->clearPageCache();
        @unlink($this->site()->path('storage/log/errors.log'));

        $failing(function () use ($path, $whole, $lost): void {
            $page = $this->visit($path);
            $this->assertSame(200, $page->status);
            foreach ($whole as $mark) {
                in_array($mark, $lost, true) ? $this->assertStringNotContainsString($mark, $page->body) : $this->assertStringContainsString($mark, $page->body);
            }
            $this->assertSame([], array_values(preg_grep('#/source-#', glob($this->site()->path('storage/cache/pages/*.html')) ?: [], PREG_GREP_INVERT)), 'the page with a hole is not stored');
            $this->assertSame(1, substr_count($this->errorLog(), 'PDOException'), 'one entry in the error log: ' . $this->errorLog());
            $this->assertNotStored($path, 'a page with a hole');
        });

        $after = $this->visit($path);
        $this->assertArrayNotHasKey('x-cache', $after->headers, 'the page with the hole was not stored');
        $again = $this->visit($path);
        $this->assertArrayHasKey('x-cache', $again->headers, 'the complete page is cached');
        foreach ($whole as $mark) {
            $this->assertStringContainsString($mark, $after->body);
            $this->assertStringContainsString($mark, $again->body);
        }
    }

    /** @param list<array<string, mixed>> $children */
    private function page(string $slug, array $children): void
    {
        $site = $this->site();
        $site->mcp('create_page', ['title' => $slug, 'slug' => $slug, 'visible' => true]);
        $id = (int) $site->value('SELECT page_id FROM tl_pages WHERE slug = ?', [$slug]);
        $site->mcp('save_build', ['id' => $site->publicId('pages', $id), 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => $children]]]]);
    }

    private static function heading(string $text): array
    {
        return ['type' => 'heading', 'tag' => 'h2', 'content' => ['text' => $text]];
    }

    /** The page the element, header, footer and pop-up cases break: made by the first test that asks for it. */
    private function seed(): void
    {
        if ($this->site()->value("SELECT COUNT(*) FROM tl_pages WHERE slug = 'element-hole'") > 0) {
            return;
        }
        $site = $this->site();
        $category = (string) $site->value("SELECT slug FROM tl_categories WHERE language = '' ORDER BY category_id LIMIT 1");
        $site->mcp('create_news', ['title' => 'NEWSMARK', 'category' => (string) $site->value('SELECT name FROM tl_categories WHERE slug = ?', [$category]), 'publish' => true]);
        $this->page('element-hole', [self::heading('PAGEMARK'), ['type' => 'news_list', 'content' => ['category' => $category]]]);
        foreach (['header' => 'HEADERMARK', 'footer' => 'FOOTERMARK'] as $part => $mark) {
            $site->mcp('save_build', ['part' => $part, 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [self::heading($mark)]]]]]);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->site()->setting('page_cache', '1');
        $this->site()->runTasks(); // the first run of the jobs clears the cache
    }

    public function testAnElementThatCannotReadLeavesThePageUncached(): void
    {
        $this->seed();
        $this->assertHoleIsNotKept('/element-hole', ['PAGEMARK', 'NEWSMARK', 'HEADERMARK', 'FOOTERMARK'], ['NEWSMARK'],
            fn (callable $test) => $this->whileUnreadable('tl_categories', 'slug', $test));
    }

    public function testAHeaderThatCannotBeReadLeavesThePageUncached(): void
    {
        $this->seed();
        $this->assertHoleIsNotKept('/element-hole', ['PAGEMARK', 'HEADERMARK', 'FOOTERMARK'], ['HEADERMARK'],
            fn (callable $test) => $this->whileRowsFail('tl_site_parts', 'name', "type = 'header'", $test));
    }

    public function testAFooterThatCannotBeReadLeavesThePageUncached(): void
    {
        $this->seed();
        $this->assertHoleIsNotKept('/element-hole', ['PAGEMARK', 'HEADERMARK', 'FOOTERMARK'], ['FOOTERMARK'],
            fn (callable $test) => $this->whileRowsFail('tl_site_parts', 'name', "type = 'footer'", $test));
    }

    public function testPopupsThatCannotBeReadLeaveThePageUncached(): void
    {
        $this->seed();
        $site = $this->site();
        $site->mcp('save_popup', ['name' => 'Bar', 'template' => 'announcement_bar']);
        $id = $site->publicId('popups', (int) $site->value('SELECT popup_id FROM tl_popups'));
        $site->mcp('save_build', ['popup' => $id, 'publish' => true, 'build' => ['v' => 1, 'children' => [self::heading('POPUPMARK')]]]);
        $site->mcp('save_popup', ['id' => $id, 'active' => true]);

        $this->assertHoleIsNotKept('/element-hole', ['PAGEMARK', 'HEADERMARK', 'POPUPMARK'], ['POPUPMARK'],
            fn (callable $test) => $this->whileUnreadable('tl_popups', 'active', $test));
    }

    public function testUnreadableGoogleReviewsLeaveThePageUncached(): void
    {
        $site = $this->site();
        $this->connectFake('google');
        $this->adminPost('/admin.php?module=connectors&action=save', ['service' => 'google', 'client_id' => 'test-client', 'secret' => '', 'config' => ['location' => 'accounts/100/locations/2001']], '/admin.php?module=connectors');
        $this->runJob('gbp');
        $this->page('reviews-hole', [self::heading('PAGEMARK'), ['type' => 'google_reviews']]);

        $this->assertHoleIsNotKept('/reviews-hole', ['PAGEMARK', 'class="tl-reviews-list"'], ['class="tl-reviews-list"'],
            fn (callable $test) => $this->whileRowsFail('tl_google_reviews', 'author', 'TRUE', $test));
    }

    public function testAnAddonTokenOrFilterThatCannotReadLeavesThePageUncached(): void
    {
        $dir = $this->site()->path('extensions/probe');
        mkdir($dir, 0775, true);
        file_put_contents($dir . '/extension.json', '{"name":"Probe","class":"Probe\\\\Ext","requires":{"api":1}}');
        file_put_contents($dir . '/Extension.php', <<<'PHP'
<?php
namespace Probe;
final class Ext implements \Talea\Extension\ExtensionInterface
{
    public function register(\Talea\Extension\Api $api): void
    {
        $api->token('count', fn (): string => 'TOKENMARK' . (int) $api->app()->db()->value('SELECT COUNT(email) FROM {subscribers}'));
        $api->filter('footer', fn (string $html): string => $html . '<!-- FILTERMARK' . (int) $api->app()->db()->value('SELECT COUNT(reason) FROM {suppressions}') . ' -->');
    }
}
PHP);
        $this->adminPost('/admin.php?module=addons&action=toggle', ['slug' => 'probe', 'on' => 1, 'trust' => 1]);
        $this->page('addon-hole', [['type' => 'text', 'content' => ['html' => '<p>PAGEMARK {{ext.probe.count}}</p>']]]);

        $this->assertHoleIsNotKept('/addon-hole', ['PAGEMARK', 'TOKENMARK0', 'FILTERMARK0'], ['TOKENMARK0'],
            fn (callable $test) => $this->whileUnreadable('tl_subscribers', 'email', $test));
        $this->assertHoleIsNotKept('/addon-hole', ['PAGEMARK', 'TOKENMARK0', 'FILTERMARK0'], ['FILTERMARK0'],
            fn (callable $test) => $this->whileUnreadable('tl_suppressions', 'reason', $test));
    }

    public function testAnElementBrokenForGoodKeepsThePageCacheable(): void
    {
        $site = $this->site();
        $this->page('broken-element', [self::heading('PAGEMARK')]);
        // stored past the validator: a heading whose text is a list, which the renderer cannot print
        $site->exec('UPDATE tl_pages SET build = ? WHERE slug = ?', [json_encode(['v' => 1, 'children' => [
            ['id' => 'aaaa', 'type' => 'heading', 'tag' => 'h2', 'content' => ['text' => 'PAGEMARK']],
            ['id' => 'bbbb', 'type' => 'heading', 'tag' => 'h2', 'content' => ['text' => ['BROKENMARK']]],
        ]]), 'broken-element']);
        @unlink($site->path('storage/log/errors.log'));

        $page = $this->assertStored('/broken-element', 'an element broken for good');
        $this->assertStringContainsString('PAGEMARK', $page->body);
        $this->assertStringNotContainsString('BROKENMARK', $page->body);
        $this->assertSame('', $this->errorLog());
    }

    public function testATextOutputWithALostReadIsNotStored(): void
    {
        $site = $this->site();
        $site->clearPageCache();
        $sources = fn (): array => glob($site->path('storage/cache/pages/source-*.html')) ?: [];

        $this->whileUnreadable('tl_facts', 'fact_key', function () use ($sources): void {
            $this->assertSame(200, $this->visit('/llms.txt')->status);
            $this->assertSame([], $sources());
        });

        $this->visit('/llms.txt');
        $this->assertCount(1, $sources(), 'complete, it is stored');
    }

    public function testAnUpdateDoesNotServeTheOldVersionsText(): void
    {
        $site = $this->site();
        $site->clearPageCache();
        $this->visit('/llms.txt');
        $stored = glob($site->path('storage/cache/pages/source-*.html')) ?: [];
        $this->assertCount(1, $stored);
        file_put_contents($stored[0], 'OLDVERSIONMARK');
        $this->assertStringContainsString('OLDVERSIONMARK', $this->visit('/llms.txt')->body, 'served from the cache');

        $bootstrap = $site->path('system/bootstrap.php');
        $original = (string) file_get_contents($bootstrap);
        try {
            file_put_contents($bootstrap, preg_replace("/(const TALEA_VERSION = ')[^']*/", '${1}99.0.0', $original));
            touch($bootstrap, time() + 5);
            sleep(3); // opcache looks at a file's time every 2 seconds
            $this->assertStringNotContainsString('OLDVERSIONMARK', $this->visit('/llms.txt')->body);
        } finally {
            file_put_contents($bootstrap, $original);
            touch($bootstrap, time() + 10);
        }
    }
}
