<?php

declare(strict_types=1);

namespace Talea\Tests\Site\CollectionsA;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * The signed preview link of a collection's item template (Core\Preview target collection:…, MCP preview_link with collection): it shows
 * the template draft on visible items, or on the sample when there is none, and opens no hidden item. The administrator (the builder's
 * canvas) and the whole-site preview still see hidden items.
 */
#[Group('site')]
final class TemplatePreviewLinkTest extends SiteTestCase
{
    use CollectionsHelpers;

    public function testTheFixture(): void
    {
        $fields = [['key' => 'note', 'label' => 'Note', 'type' => 'text']];
        $this->mcpText('create_collection', ['name' => 'Team', 'slug' => 'team', 'item_pages' => true, 'redirect_hidden_to' => '/contact', 'fields' => $fields]);
        $this->mcpText('create_collection', ['name' => 'Projects', 'slug' => 'projects', 'item_pages' => true, 'fields' => $fields]);
        $this->mcpText('save_collection_item', ['collection' => 'team', 'name' => 'Shown person', 'slug' => 'shown', 'visible' => true, 'values' => ['note' => 'public note']]);
        $this->mcpText('save_collection_item', ['collection' => 'team', 'name' => 'Secret person', 'slug' => 'secret', 'visible' => false, 'values' => ['note' => 'secret note']]);
        $this->mcpText('save_collection_item', ['collection' => 'projects', 'name' => 'Draft project', 'slug' => 'draft', 'visible' => false]);
        $build = ['v' => 1, 'children' => [['id' => 'marker', 'type' => 'heading', 'tag' => 'h2', 'content' => ['text' => 'Template draft marker']]]];
        $this->mcpText('save_build', ['collection' => 'team', 'build' => $build]);
        $this->mcpText('save_build', ['collection' => 'projects', 'build' => $build]);

        $this->assertSame('1', $this->sq("SELECT COUNT(*) FROM tl_collection_items WHERE slug = 'secret' AND visible = FALSE"));
    }

    public function testTheTemplateLinkShowsTheDraftOnAVisibleItem(): void
    {
        $template = $this->templateLink('team');
        $this->assertStringContainsString('/team/shown?', $template, 'the link points to a visible item');
        $page = $this->open($template);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('Template draft marker', $page->body);
    }

    public function testTheTemplateLinkOpensNoHiddenItem(): void
    {
        $key = $this->keyOf($this->templateLink('team'));
        $response = $this->visitor()->get('/team/secret?build=draft&preview_key=' . $key);
        $this->assertStringNotContainsString('Secret person', $response->body, 'the template link shows no hidden item');
        $this->assertSame(301, $response->status, 'it gets the redirect of hidden items, as without the link');
        $this->assertStringEndsWith('/contact', (string) $response->redirect);
    }

    public function testWithoutVisibleItemsTheTemplateLinkUsesTheSample(): void
    {
        $template = $this->templateLink('projects');
        $this->assertStringContainsString('/projects/_sample?', $template, 'not the hidden item');
        $page = $this->open($template);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('Template draft marker', $page->body);
        $this->assertStringNotContainsString('Draft project', $page->body);
        $this->assertSame(404, $this->visitor()->get('/projects/_sample')->status, 'the sample needs the template draft');
        $this->assertSame(404, $this->visitor()->get('/projects/draft?build=draft&preview_key=' . $this->keyOf($template))->status, 'the hidden item stays hidden');
    }

    public function testAdministratorsAndTheSitePreviewStillSeeHiddenItems(): void
    {
        $this->assertPage('/team/secret?build=draft&editor=1', 200, 'Secret person', message: 'the builder');
        $this->assertPage('/team/secret?build=draft', 200, 'Secret person', message: 'the administrator with the draft');
        $this->assertPage('/projects/_sample?build=draft&editor=1', 200, 'Template draft marker', message: 'the builder on the sample');
        $site = (string) $this->mcpData('preview_link', ['site' => true])['preview'];
        $preview = $this->site()->client('site-preview');
        $preview->get(substr($site, strlen($this->origin($site))));
        $this->assertStringContainsString('Secret person', $preview->get('/team/secret')->body, 'the whole-site preview shows hidden items as before');
        $this->assertNotSame(200, $this->visitor()->get('/team/secret')->status, 'a visitor does not');
    }

    private function templateLink(string $collection): string
    {
        return (string) ($this->mcpData('preview_link', ['collection' => $collection])['preview'] ?? '');
    }

    private function keyOf(string $link): string
    {
        return (string) preg_replace('/^.*preview_key=([^&]+).*$/', '$1', $link);
    }

    private function origin(string $url): string
    {
        return (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $url);
    }

    private function open(string $link): Response
    {
        return $this->visitor()->get(substr($link, strlen($this->origin($link))));
    }
}
