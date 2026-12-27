<?php

declare(strict_types=1);

namespace Talea\Tests\Site\PagesNews;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;
use Talea\Tests\Support\TestDatabase;

/** A change made while a visitor builds a page, or followed by an error, must not leave the old page in the cache. */
#[Group('site')]
final class PageCacheStaleTest extends SiteTestCase
{
    public function testAPageBuiltWhileAnAdminSaveRunsDoesNotSurviveTheSave(): void
    {
        if (TestDatabase::isSqlite()) {
            $this->markTestSkipped('SQLite locks the whole database: the visitor could not read while the save waits.');
        }
        $site = $this->site();
        $site->exec("INSERT INTO tl_categories (name, slug, description, language) VALUES ('Old name', 'race', '', '')");
        $category = (int) $site->value("SELECT category_id FROM tl_categories WHERE slug = 'race'");
        // an empty category is noindex, and a noindex page is not cached
        $site->exec("INSERT INTO tl_news (slug, title, intro, text, category_id, published_at, announced_at, visible, language) VALUES ('race-post', 'Race post', '', '', ?, '2026-01-01 10:00:00', '2026-01-01 10:00:00', TRUE, '')", [$category]);
        $site->runTasks(); // the background jobs a visit would start (they clear the cache) are not due while the save waits
        $site->clearPageCache();
        $visitor = $site->client('visitor');
        $admin = $site->admin();
        $fields = ['_csrf' => $admin->get('/admin.php?module=categories')->csrf(), 'category_id' => $site->publicId('categories', $category), 'name' => 'New name', 'slug' => 'race', 'description' => '', 'weight' => 100];
        $cookies = [];
        foreach ($admin->cookies() as $name => $value) {
            $cookies[] = $name . '=' . $value;
        }
        $post = curl_init($site->base . '/admin.php?module=categories&action=save');
        curl_setopt_array($post, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => http_build_query($fields), CURLOPT_COOKIE => implode('; ', $cookies),
            CURLOPT_USERAGENT => 'Mozilla/5.0 test', CURLOPT_TIMEOUT => 60]);
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $post);
        $blocked = TestDatabase::isPostgres()
            ? "SELECT COUNT(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock' AND query LIKE 'UPDATE%categories%'"
            : "SELECT COUNT(*) FROM information_schema.processlist WHERE db = DATABASE() AND info LIKE 'UPDATE%categories%'";
        $site->pdo->beginTransaction(); // holds the category's row, so the save waits after the kernel has cleared the cache
        try {
            $site->exec('UPDATE tl_categories SET weight = weight + 1 WHERE category_id = ?', [$category]);
            $deadline = microtime(true) + 20;
            do {
                curl_multi_exec($multi, $running);
                curl_multi_select($multi, 0.05);
                if (TestDatabase::isPostgres()) {
                    $site->pdo->query('SELECT pg_stat_clear_snapshot()'); // inside a transaction pg_stat_activity repeats its first answer
                }
                $waiting = (int) $site->pdo->query($blocked)->fetchColumn() > 0;
            } while (!$waiting && $running > 0 && microtime(true) < $deadline);
            $this->assertTrue($waiting, 'the save waits for the row');

            $this->assertStringContainsString('Old name', $visitor->get('/news/category/race')->body);
            $this->assertSame('talea', $visitor->get('/news/category/race')->headers['x-cache'] ?? '', 'the old page is in the cache');
        } finally {
            $site->pdo->rollBack();
        }
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.05);
        } while ($running > 0);
        $this->assertSame(302, curl_getinfo($post, CURLINFO_RESPONSE_CODE), 'the category was saved');

        $this->assertStringContainsString('New name', $visitor->get('/news/category/race')->body, 'the page of the old state is gone with the save');
    }

    public function testAnMcpToolThatFailsAfterWritingStillClearsTheCache(): void
    {
        $site = $this->site();
        $site->mcp('create_page', ['title' => 'Old title', 'slug' => 'stale-mcp', 'content' => '<p>Text.</p>', 'visible' => true]);
        $dir = $site->path('extensions/breaker');
        mkdir($dir, 0775, true);
        file_put_contents($dir . '/extension.json', '{"name":"Breaker","class":"Breaker\\\\Ext","requires":{"api":1}}');
        file_put_contents($dir . '/Extension.php', <<<'PHP'
<?php namespace Breaker; final class Ext implements \Talea\Extension\ExtensionInterface { public function register(\Talea\Extension\Api $api): void {
    $api->mcpTool('break', 'Writes, then fails.', [], 'write', function (array $a) use ($api): array {
        $api->app()->db()->run("UPDATE {pages} SET title = 'New title' WHERE slug = 'stale-mcp'");
        throw new \RuntimeException('failed halfway');
    });
} }
PHP . "\n");
        $this->adminPost('/admin.php?module=addons&action=toggle', ['slug' => 'breaker', 'on' => 1, 'trust' => 1]);
        $visitor = $site->client('visitor');
        $this->assertStringContainsString('Old title', $visitor->get('/stale-mcp')->body);
        $this->assertSame('talea', $visitor->get('/stale-mcp')->headers['x-cache'] ?? '');

        $this->assertTrue($site->mcp('ext_breaker_break')['result']['isError'] ?? false, 'the tool fails');
        $this->assertSame('New title', (string) $site->value("SELECT title FROM tl_pages WHERE slug = 'stale-mcp'"), 'but it wrote before that');

        $this->assertStringContainsString('New title', $visitor->get('/stale-mcp')->body);
    }
}
