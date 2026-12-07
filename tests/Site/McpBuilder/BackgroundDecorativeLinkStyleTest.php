<?php

declare(strict_types=1);

namespace Talea\Tests\Site\McpBuilder;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/** #366 over MCP and on the public page: background size and position, the decorative image switch, the link style of a Text. */
#[Group('site')]
final class BackgroundDecorativeLinkStyleTest extends SiteTestCase
{
    use McpBuilderHelpers;

    public function testBuilderSchemaDocumentsTheNewWords(): void
    {
        $schema = $this->mcpData('builder_schema');
        $this->assertSame('background-size: cover|contain|auto|repeat', $schema['style']['background_size']);
        $this->assertStringStartsWith('background-position: center|top|bottom|left|right|top left', $schema['style']['background_position']);
        $fields = array_column($this->mcpData('builder_schema', ['elements' => ['image', 'gallery', 'hotspots', 'text']])['elements'], 'fields', 'type');
        foreach (['image', 'gallery', 'hotspots'] as $type) {
            $this->assertSame('boolean', $fields[$type]['decorative']['type'], $type);
        }
        $this->assertSame(['default', 'subtle', 'text_colour'], $fields['text']['link_style']['options']);
        $this->assertStringContainsString('background_size', implode(' ', $schema['rules']));
        $this->assertStringContainsString('decorative', implode(' ', $schema['rules']));
    }

    public function testTheWordsAreSavedRenderedAndReported(): void
    {
        $site = $this->site();
        $page = $site->publicId('pages', $this->zPage());
        $result = $this->mcpData('save_build', ['id' => $page, 'publish' => true, 'build' => ['v' => 1, 'children' => [['id' => 'sec1', 'type' => 'section', 'style' => [
            'base' => ['background_image' => 'media/2026/05/bg-a.jpg', 'background_size' => 'contain', 'background_position' => 'top left'],
            'mobile' => ['background_size' => 'repeat'],
        ], 'children' => [
            ['id' => 'img1', 'type' => 'image', 'content' => ['src' => 'media/2026/05/bg-b.jpg', 'decorative' => true, 'alt' => 'ignored']],
            ['id' => 'img2', 'type' => 'image', 'content' => ['src' => 'media/2026/05/bg-c.jpg', 'decorative' => true, 'link' => '/contact']],
            ['id' => 'gal1', 'type' => 'gallery', 'content' => ['decorative' => true, 'label' => 'Ornaments', 'photos' => [['src' => 'media/2026/05/bg-d.jpg', 'alt' => 'x']]]],
            ['id' => 'txt1', 'type' => 'text', 'content' => ['html' => '<p><a href="/contact">Contact</a></p>', 'link_style' => 'subtle']],
        ]], ['id' => 'sec2', 'type' => 'section', 'style' => ['base' => ['background' => 'surface', 'background_size' => 'contain']]]]]]);
        $this->assertSame(['children[1].style.base.background_size'], array_keys($result['errors']), 'nothing else is wrong');
        $this->assertSame(['children[1].style.base.background_size'], array_column($result['dropped'], 'path'), 'a size without an image is reported and left out');
        $flagged = array_values(array_filter($result['check'], static fn (array $f): bool => $f['id'] !== null)); // (the page's heading outline has no element)
        $this->assertSame(['img2'], array_column($flagged, 'id'), 'only the decorative image that is a link is flagged');
        $this->assertStringContainsString('A decorative image cannot be a link', $flagged[0]['message']);

        $site->clearPageCache();
        $body = $this->visit('/z-html');
        $this->assertStringContainsString('background-size: contain; background-position: top left; background-repeat: no-repeat;', $body);
        $this->assertStringContainsString('background-size: auto; background-repeat: repeat;', $body, 'the phone tiles the image');
        $this->assertMatchesRegularExpression('#<img[^>]*bg-b[^>]*alt="" aria-hidden="true"#', $body);
        $this->assertStringNotContainsString('ignored', $body);
        $this->assertMatchesRegularExpression('#<img[^>]*bg-d[^>]*alt="" aria-hidden="true"#', $body);
        $this->assertStringContainsString('class="tl-text tl-text--links-subtle', $body);
        $this->assertStringContainsString(':where(.tl-text--links-subtle a)', $body, 'the rule is on the page that uses the element');
    }
}
