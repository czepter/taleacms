<?php

declare(strict_types=1);

namespace Talea\Tests\Site\FormsLook;

use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Group;

/** Own declarations in the states of a shared class: MCP, the builder, the draft look, versions, a page package and the live page. */
#[Group('site')]
final class ClassStateCssTest extends SiteTestCase
{
    use SiteHelpers;

    public function testTheStatesKeepTheirDeclarations(): void
    {
        $this->call('save_classes', ['css' => '.promo { color: red } .promo:hover { filter: brightness(1.1) }']);
        $page = $this->call('create_page', ['title' => 'Promo page', 'slug' => 'promo-page', 'visible' => true]);
        $id = (string) $this->pick($page, 'id');
        $this->call('save_build', ['id' => $id, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'classes' => ['promo'], 'children' => [['type' => 'heading', 'content' => ['text' => 'Hello']]]]]], 'publish' => true]);
        $this->site()->clearPageCache();
        $this->assertStringContainsString('.promo:is(:hover, :focus-visible) { filter: brightness(1.1); }', $this->site()->client()->get('/promo-page')->body);

        // a change of an existing class waits in the draft look; a rule for one state leaves the other states alone
        $this->call('save_classes', ['css' => '@media (max-width: 767px) { .promo { float: none; clip-path: inset(0); width: calc(1px } }']);
        $listed = $this->pick($this->call('list_classes', ['name' => 'promo']), 0, 'style');
        $this->assertStringContainsString('filter: brightness(1.1);', $listed);
        $this->assertStringContainsString('clip-path: inset(0);', $listed);
        $this->assertStringNotContainsString('calc(1px', $listed);

        $this->call('publish_look');
        $this->site()->clearPageCache();
        $this->assertStringContainsString('@media (max-width: 767px) { .promo { float: none; clip-path: inset(0); } }', $this->site()->client()->get('/promo-page')->body);

        // the look version from before the change brings the earlier declarations back into the draft
        $version = (int) $this->pick($this->call('list_look_versions'), 'versions', 0, 'id');
        $this->call('restore_look_version', ['id' => $version]);
        $restored = $this->pick($this->call('list_classes', ['name' => 'promo']), 0, 'style');
        $this->assertStringContainsString('filter: brightness(1.1);', $restored);
        $this->assertStringNotContainsString('clip-path', $restored);
        $this->call('discard_look');

        // a page package takes the class with it, with the declarations of its states
        $package = $this->site()->admin()->get('/admin.php?module=pages&action=export&id=' . $id)->json();
        $this->assertSame('filter: brightness(1.1);', $package['classes'][0]['style']['css']['hover'] ?? null);

        // the builder's class panel saves a state's CSS and names what it refuses
        $saved = $this->adminPost('/admin.php?module=pages&action=build_class&id=' . $id, ['name' => 'promo', 'css' => '', 'style' => (string) json_encode(['css' => ['active' => 'float: left; width: expression(1)']])], '/admin.php?module=pages&action=builder&id=' . $id)->json();
        $this->assertSame('float: left;', $saved['classes']['promo']['style']['css']['active'] ?? null);
        $this->assertStringContainsString('expression(1)', implode(' ', $saved['errors'] ?? []));
    }
}
