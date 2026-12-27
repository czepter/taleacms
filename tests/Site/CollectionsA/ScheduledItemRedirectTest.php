<?php

declare(strict_types=1);

namespace Talea\Tests\Site\CollectionsA;

use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * A collection with a redirect of hidden items: an item that is only scheduled leads there with a temporary redirect (a browser
 * keeps a 301 for good, so an early visitor would never see the published item); hidden and trashed items keep the 301.
 */
#[Group('site')]
final class ScheduledItemRedirectTest extends SiteTestCase
{
    use CollectionsHelpers;

    public function testAScheduledItemRedirectsTemporarily(): void
    {
        $this->site()->setting('additional_languages', 'de');
        $this->mcpText('create_collection', ['name' => 'Team', 'slug' => 'team', 'item_pages' => true, 'redirect_hidden_to' => '/target',
            'fields' => [['key' => 'note', 'label' => 'Note', 'type' => 'text']]]);
        $this->item('planned', ['publish_at' => '2099-01-01 08:00']);

        $this->assertTemporary('/team/planned');
        $this->assertTemporary('/team/planned'); // not stored by the page cache
    }

    public function testThePublishedItemAnswersAtTheSameAddress(): void
    {
        $this->item('soon', ['publish_at' => '2099-01-01 08:00']);
        $this->assertTemporary('/team/soon');

        // the time has come, the job has not run yet
        $this->site()->exec("UPDATE tl_collection_items SET publish_at = NOW() - INTERVAL 1 MINUTE WHERE slug = 'soon'");
        $this->assertTemporary('/team/soon');

        $this->site()->exec('UPDATE tl_jobs SET last_run = NULL');
        $this->site()->runTasks();
        $this->assertPage('/team/soon', 200, 'Soon', message: 'the published item has its page');
    }

    public function testHiddenAndTrashedItemsStayPermanent(): void
    {
        $this->item('hidden', ['visible' => false]);
        $this->item('trashed', ['visible' => false]);
        $this->item('dropped', ['publish_at' => '2099-01-01 08:00']);
        $this->site()->exec("UPDATE tl_collection_items SET deleted_at = NOW() WHERE slug IN ('trashed', 'dropped')");
        $this->assertSame('1', $this->sq("SELECT COUNT(*) FROM tl_collection_items WHERE slug = 'dropped' AND publish_at IS NOT NULL"), 'the trashed item keeps its date');

        foreach (['hidden', 'trashed', 'dropped'] as $slug) {
            $response = $this->visitor()->get('/team/' . $slug);
            $this->assertSame(301, $response->status, $slug);
            $this->assertStringEndsWith('/target', (string) $response->redirect, $slug);
        }
    }

    public function testAScheduledItemOfALanguageVersion(): void
    {
        $this->item('versioned', ['language' => 'de', 'publish_at' => '2099-01-01 08:00']);

        $this->assertTemporary('/de/team/versioned');
    }

    public function testTheLatestAddressOfADocument(): void
    {
        $this->mcpText('create_collection', ['name' => 'Documents', 'preset' => 'documents']);
        $docs = $this->sq("SELECT slug FROM tl_collections WHERE preset = 'documents'");
        $this->site()->exec("UPDATE tl_collections SET hidden_redirect = '/target' WHERE slug = ?", [$docs]);
        $values = ['file' => '/media/plan.pdf'];
        $this->mcpText('save_collection_item', ['collection' => $docs, 'name' => 'Plan', 'slug' => 'plan', 'values' => $values, 'publish_at' => '2099-01-01 08:00']);
        $this->mcpText('save_collection_item', ['collection' => $docs, 'name' => 'Old', 'slug' => 'old', 'values' => $values, 'visible' => false]);

        $this->assertTemporary("/$docs/plan/latest");
        $old = $this->visitor()->get("/$docs/old/latest");
        $this->assertSame(301, $old->status, 'a hidden document without a date');
        $this->assertStringEndsWith('/target', (string) $old->redirect);
    }

    /** @param array<string, mixed> $extra */
    private function item(string $slug, array $extra): void
    {
        $this->mcpText('save_collection_item', $extra + ['collection' => 'team', 'name' => ucfirst($slug), 'slug' => $slug]);
        $this->assertSame('0', $this->sq('SELECT CASE WHEN visible THEN 1 ELSE 0 END FROM tl_collection_items WHERE slug = ?', [$slug]), "$slug waits hidden");
    }

    private function assertTemporary(string $path): Response
    {
        $response = $this->visitor()->get($path);
        $this->assertSame(302, $response->status, $path);
        $this->assertStringEndsWith('/target', (string) $response->redirect, $path);
        $this->assertStringContainsString('no-store', strtolower($response->headers['cache-control'] ?? ''), $path);

        return $response;
    }
}
