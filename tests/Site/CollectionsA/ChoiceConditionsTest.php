<?php

declare(strict_types=1);

namespace Talea\Tests\Site\CollectionsA;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * Display conditions by the value of a choice field ("equals", "not_equals"): the element of an item shows by the option as it is stored
 * ("on site"), whatever language the page is shown in. The hidden element leaves nothing behind; the check names conditions that cannot work.
 */
#[Group('site')]
final class ChoiceConditionsTest extends SiteTestCase
{
    use CollectionsHelpers;

    /** The item template: one element per case, each with something to find in the text, the style, a FAQ and the structured data. */
    private function template(bool $draft = false): array
    {
        $on = static fn (string $id, array $conditions, string $text): array => ['id' => $id, 'type' => 'container', 'conditions' => $conditions, 'style' => ['base' => ['background' => 'primary']], 'children' => [
            ['type' => 'text', 'content' => ['html' => '<p>' . $text . '</p>']],
        ]];

        return ['v' => 1, 'children' => [['id' => 'sec1', 'type' => 'section', 'children' => [
            ['type' => 'heading', 'tag' => 'h1', 'content' => ['text' => '{{name}}']],
            $on('onsite', ['equals' => ['remote' => 'on site']], 'ONSITE-BLOCK'),
            $on('away', ['not_equals' => ['remote' => ['on site']]], 'AWAY-BLOCK'),
            $on('mixed', ['equals' => ['remote' => ['hybrid', 'remote']]], 'MIXED-BLOCK'),
            ['id' => 'hide', 'type' => 'container', 'conditions' => ['equals' => ['remote' => 'on site']], 'children' => [
                ['id' => 'hidefaq', 'type' => 'faq', 'content' => ['items' => [['question' => 'Hidden question?', 'answer' => 'Hidden answer.']]]],
                ['id' => 'hidesd', 'type' => 'structured_data', 'content' => ['data' => ['type' => 'Product', 'fields' => ['name' => 'Hidden product']]]],
            ]],
            ['id' => 'withfilled', 'type' => 'text', 'conditions' => ['equals' => ['remote' => 'on site'], 'filled' => ['location']], 'content' => ['html' => '<p>BOTH-BLOCK {{location}}</p>']],
        ] + ($draft ? [8 => ['id' => 'drafty', 'type' => 'text', 'conditions' => ['equals' => ['remote' => 'remote']], 'content' => ['html' => '<p>DRAFT-REMOTE-BLOCK</p>']]] : [])]]];
    }

    private function item(string $path, bool $draft = false): string
    {
        $this->site()->clearPageCache();

        return $this->condensed(($draft ? $this->site()->admin() : $this->visitor())->get($path . ($draft ? '?build=draft' : ''))->body);
    }

    /** A visible page with a published build; the page as a visitor sees it. @param array<string, mixed> $build */
    private function publishPage(string $slug, array $build): string
    {
        $page = $this->mcpData('create_page', ['title' => ucfirst($slug), 'slug' => $slug, 'visible' => true]);
        $this->assertSame('published', $this->mcpData('save_build', ['id' => $page['id'], 'publish' => true, 'build' => $build])['status'] ?? null);
        $this->site()->clearPageCache();

        return $this->condensed($this->visitor()->get('/' . $slug)->body);
    }

    /** The main part, the rules for elements with an id and the structured data of a page (what a hidden element must not leave anything in). */
    private function condensed(string $body): string
    {
        preg_match('/<main.*?<\/main>/s', $body, $main);
        preg_match_all('/<script type="application\/ld\+json">.*?<\/script>/s', $body, $data);
        preg_match_all('/^.*#s-[a-z0-9-]+.*$/m', (string) preg_replace('/^.*?<style/s', '<style', explode('</style>', $body)[0] . ' '), $rules);

        return ($main[0] ?? $body) . implode("\n", $data[0]) . "\n" . implode("\n", $rules[0]);
    }

    /** Whether the main part of an item page shows the marker. */
    private function shows(string $html, string $marker): bool
    {
        return str_contains($html, $marker);
    }

    public function testASiteWithJobsInTwoLanguagesAndAnItemTemplate(): void
    {
        $this->site()->setting('additional_languages', 'de');
        $this->mcpText('create_collection', ['name' => 'Job openings', 'preset' => 'jobs']);
        foreach (['', 'de'] as $language) {
            foreach ([['Carpenter', 'on site'], ['Developer', 'remote'], ['Blank', '']] as [$name, $place]) {
                $this->mcpText('save_collection_item', ['collection' => 'job-openings', 'name' => $name, 'slug' => strtolower($name), 'visible' => true, 'values' => ['location' => 'Brno', 'remote' => $place]] + ($language !== '' ? ['language' => $language] : []));
            }
        }
        $saved = $this->mcpData('save_build', ['collection' => 'job-openings', 'publish' => true, 'build' => $this->template()]);
        $this->assertSame('published', $saved['status'] ?? null);
        $this->assertSame([], $saved['errors'] ?? [], 'a condition by the stored option is no error');
    }

    public function testThePublishedItemPageShowsByTheStoredOption(): void
    {
        $onSite = $this->item('/job-openings/carpenter');
        $this->assertTrue($this->shows($onSite, 'ONSITE-BLOCK'), 'equals: the item is on site');
        $this->assertTrue($this->shows($onSite, 'Hidden question?') && $this->shows($onSite, 'Hidden product'), 'its children show with it');
        $this->assertFalse($this->shows($onSite, 'AWAY-BLOCK'), 'not_equals: "on site" is excluded');
        $this->assertFalse($this->shows($onSite, 'MIXED-BLOCK'), 'a list of other options');
        $this->assertTrue($this->shows($onSite, 'BOTH-BLOCK Brno'), 'next to filled: both hold');

        $remote = $this->item('/job-openings/developer');
        $this->assertFalse($this->shows($remote, 'ONSITE-BLOCK'));
        $this->assertTrue($this->shows($remote, 'AWAY-BLOCK'));
        $this->assertTrue($this->shows($remote, 'MIXED-BLOCK'));
        $this->assertFalse($this->shows($remote, 'BOTH-BLOCK'));
    }

    public function testAHiddenElementLeavesNothingBehind(): void
    {
        $hidden = $this->item('/job-openings/developer');
        foreach (['Hidden question?', 'Hidden answer.', 'Hidden product', 'FAQPage', 'ONSITE-BLOCK'] as $leak) {
            $this->assertStringNotContainsString($leak, $hidden, 'no ' . $leak . ' for an item that is not on site');
        }
        $shown = $this->item('/job-openings/carpenter');
        $this->assertStringContainsString('FAQPage', $shown, 'the shown FAQ writes its structured data (this is what the hidden one leaves out)');
        $this->assertStringContainsString('Hidden product', $shown);
        $this->assertStringContainsString('onsite', $shown, 'the shown block has its style');
        $this->assertStringNotContainsString('onsite', $hidden, 'the hidden block has none');
        $this->assertStringContainsString('away', $hidden);
        $this->assertStringNotContainsString('away', $shown);
    }

    public function testAnEmptyItemShowsOnlyWhatNotEqualsAllows(): void
    {
        $blank = $this->item('/job-openings/blank');
        $this->assertFalse($this->shows($blank, 'ONSITE-BLOCK'), 'empty value: equals hides');
        $this->assertFalse($this->shows($blank, 'MIXED-BLOCK'));
        $this->assertTrue($this->shows($blank, 'AWAY-BLOCK'), 'empty value: not_equals shows');
    }

    public function testTheDraftPreviewDecidesTheSameWay(): void
    {
        $saved = $this->mcpData('save_build', ['collection' => 'job-openings', 'build' => $this->template(true)]);
        $this->assertNotSame('published', $saved['status'] ?? null);
        $this->assertSame([], $saved['errors'] ?? []);

        $remote = $this->item('/job-openings/developer', true);
        $this->assertTrue($this->shows($remote, 'DRAFT-REMOTE-BLOCK'), 'the draft: a matching item');
        $this->assertTrue($this->shows($remote, 'AWAY-BLOCK'));
        $this->assertFalse($this->shows($remote, 'ONSITE-BLOCK'));
        $onSite = $this->item('/job-openings/carpenter', true);
        $this->assertFalse($this->shows($onSite, 'DRAFT-REMOTE-BLOCK'), 'the draft: another item');
        $this->assertTrue($this->shows($onSite, 'ONSITE-BLOCK'));
        foreach (['Hidden question?', 'Hidden answer.', 'Hidden product', 'FAQPage', 'ONSITE-BLOCK'] as $leak) {
            $this->assertStringNotContainsString($leak, $remote, 'the draft of an item that is not on site: no ' . $leak);
        }
        $this->assertStringNotContainsString('onsite', $remote, 'the hidden block has no style in the draft either');
        foreach (['Hidden question?', 'Hidden product', 'FAQPage', 'onsite'] as $kept) {
            $this->assertStringContainsString($kept, $onSite, 'the draft of an item on site has ' . $kept . ' (what the hidden one leaves out)');
        }
        $blank = $this->item('/job-openings/blank', true);
        $this->assertFalse($this->shows($blank, 'ONSITE-BLOCK'), 'the draft: an empty item');
        $this->assertTrue($this->shows($blank, 'AWAY-BLOCK'));
        $this->assertFalse($this->shows($this->item('/job-openings/developer'), 'DRAFT-REMOTE-BLOCK'), 'visitors never see the draft');
        $this->mcpData('publish_build', ['collection' => 'job-openings']);
    }

    public function testAGermanPageMatchesTheStoredOptionNotTheShownText(): void
    {
        $german = $this->item('/de/job-openings/carpenter');
        $this->assertTrue($this->shows($german, 'ONSITE-BLOCK'), 'German: "on site" is shown as "Vor Ort", the condition still holds');
        $this->assertFalse($this->shows($german, 'AWAY-BLOCK'));
        $this->assertTrue($this->shows($this->item('/de/job-openings/developer'), 'AWAY-BLOCK'));
        $this->assertFalse($this->shows($this->item('/de/job-openings/developer'), 'ONSITE-BLOCK'));
    }

    public function testACollectionListShowsByTheOptionOfEachItem(): void
    {
        $build = ['v' => 1, 'children' => [['id' => 'ls1', 'type' => 'section', 'children' => [
            ['id' => 'lst', 'type' => 'collection_list', 'content' => ['collection' => 'job-openings'], 'children' => [
                ['id' => 'inl', 'type' => 'text', 'conditions' => ['equals' => ['remote' => 'remote']], 'content' => ['html' => '<p>LISTREMOTE {{name}}</p>']],
                ['id' => 'inn', 'type' => 'text', 'conditions' => ['not_equals' => ['remote' => 'remote']], 'content' => ['html' => '<p>LISTOTHER {{name}}</p>']],
            ]],
            ['id' => 'outer', 'type' => 'text', 'conditions' => ['equals' => ['remote' => 'remote']], 'content' => ['html' => '<p>OUTSIDE-LIST</p>']],
        ]]]];
        $html = $this->publishPage('job-list', $build);
        $this->assertStringContainsString('LISTREMOTE Developer', $html);
        $this->assertStringNotContainsString('LISTREMOTE Carpenter', $html);
        $this->assertStringContainsString('LISTOTHER Carpenter', $html);
        $this->assertStringContainsString('LISTOTHER Blank', $html, 'an empty option is "not remote"');
        $this->assertStringNotContainsString('LISTOTHER Developer', $html);
        $this->assertStringNotContainsString('OUTSIDE-LIST', $html, 'a page has no item: the element never appears');
    }

    public function testAComponentShowsByItsOwnChoiceProperty(): void
    {
        $component = $this->mcpData('save_component', ['name' => 'Place note', 'properties' => [['label' => 'Place', 'type' => 'choice', 'options' => ['on site', 'remote'], 'default' => 'remote']]]);
        $built = $this->mcpData('save_build', ['component' => $component['id'], 'publish' => true, 'build' => ['v' => 1, 'children' => [
            ['id' => 'c1', 'type' => 'text', 'conditions' => ['equals' => ['place' => 'on site']], 'content' => ['html' => '<p>COMP-ONSITE</p>']],
            ['id' => 'c2', 'type' => 'text', 'conditions' => ['not_equals' => ['place' => 'on site']], 'content' => ['html' => '<p>COMP-ELSE</p>']],
        ]]]);
        $this->assertSame('published', $built['status'] ?? null);
        $page = fn (string $slug, array $values): string => $this->publishPage($slug, ['v' => 1, 'children' => [['id' => 'p1', 'type' => 'section', 'children' => [['type' => 'component', 'content' => ['component' => $component['id'], 'values' => $values]]]]]]);
        $on = $page('comp-on', ['place' => 'on site']);
        $this->assertStringContainsString('COMP-ONSITE', $on);
        $this->assertStringNotContainsString('COMP-ELSE', $on);
        $default = $page('comp-default', []);
        $this->assertStringContainsString('COMP-ELSE', $default, 'the default option "remote" counts');
        $this->assertStringNotContainsString('COMP-ONSITE', $default);
    }

    public function testThePageCacheKeepsTheDecisionUntilTheItemChanges(): void
    {
        $this->site()->clearPageCache();
        $first = $this->visitor()->get('/job-openings/developer');
        $this->assertStringContainsString('AWAY-BLOCK', $first->body);
        $second = $this->visitor()->get('/job-openings/developer');
        $this->assertSame('talea', $second->headers['x-cache'] ?? '', 'the second visit is served from the cache');
        $this->assertStringContainsString('AWAY-BLOCK', $second->body);

        $id = $this->site()->publicId('collection_items', (int) $this->sq("SELECT item_id FROM tl_collection_items WHERE slug = 'developer' AND language = ''"));
        $this->mcpText('save_collection_item', ['collection' => 'job-openings', 'id' => $id, 'name' => 'Developer', 'values' => ['location' => 'Brno', 'remote' => 'on site']]);
        $third = $this->visitor()->get('/job-openings/developer');
        $this->assertStringContainsString('ONSITE-BLOCK', $third->body, 'a changed value shows on the next visit');
        $this->assertStringNotContainsString('AWAY-BLOCK', $third->body);
        $this->mcpText('save_collection_item', ['collection' => 'job-openings', 'id' => $id, 'name' => 'Developer', 'values' => ['location' => 'Brno', 'remote' => 'remote']]);
        $this->assertStringContainsString('AWAY-BLOCK', $this->visitor()->get('/job-openings/developer')->body);
    }

    public function testAFieldThatIsNoChoiceFieldHidesTheElementWhateverTheOperator(): void
    {
        $build = $this->template();
        $build['children'][0]['children'][] = ['id' => 'nofield', 'type' => 'text', 'conditions' => ['equals' => ['location' => 'Brno']], 'content' => ['html' => '<p>NOCHOICE-BLOCK</p>']];
        $build['children'][0]['children'][] = ['id' => 'nofieldne', 'type' => 'text', 'conditions' => ['not_equals' => ['no_such_field' => 'x']], 'content' => ['html' => '<p>NOFIELD-NE-BLOCK</p>']];
        $this->mcpData('save_build', ['collection' => 'job-openings', 'publish' => true, 'build' => $build]);
        $html = $this->item('/job-openings/carpenter');
        $this->assertTrue($this->shows($html, 'ONSITE-BLOCK'), 'the rest of the template is there');
        $this->assertFalse($this->shows($html, 'NOCHOICE-BLOCK'), 'a text field has no stored option: hidden');
        $this->assertFalse($this->shows($html, 'NOFIELD-NE-BLOCK'), 'not_equals on a field the item lacks: hidden as well');
        $this->mcpData('save_build', ['collection' => 'job-openings', 'publish' => true, 'build' => $this->template()]);
    }

    public function testMcpNamesAConditionThatCannotWorkAndKeepsItStored(): void
    {
        $build = ['v' => 1, 'children' => [['id' => 'sec1', 'type' => 'section', 'children' => [
            ['id' => 'bad1', 'type' => 'text', 'conditions' => ['equals' => ['location' => 'Brno']], 'content' => ['html' => '<p>A</p>']],
            ['id' => 'bad2', 'type' => 'text', 'conditions' => ['equals' => ['remote' => ['on site', 'on-site']]], 'content' => ['html' => '<p>B</p>']],
            ['id' => 'ok1', 'type' => 'text', 'conditions' => ['equals' => ['remote' => 'hybrid']], 'content' => ['html' => '<p>C</p>']],
        ]]]];
        $messages = static fn (array $result): array => array_column(array_filter($result['check'] ?? [], static fn (array $f): bool => isset($f['id'])), 'message', 'id');

        $saved = $this->mcpData('save_build', ['collection' => 'job-openings', 'build' => $build]);
        $found = $messages($saved);
        $this->assertStringContainsString('“location”', $found['bad1'] ?? '', 'save_build: not a choice field');
        $this->assertStringContainsString('“on-site”', $found['bad2'] ?? '', 'save_build: not an option');
        $this->assertStringContainsString('Options: “on site”, “hybrid”, “remote”.', $found['bad2'] ?? '');
        $this->assertArrayNotHasKey('ok1', $found);
        $this->assertSame(array_keys($found), ['bad1', 'bad2'], 'they come first');

        $read = $this->mcpData('get_build', ['collection' => 'job-openings']);
        $this->assertSame(['location' => ['Brno']], $read['build']['children'][0]['children'][0]['conditions']['equals'] ?? null, 'nothing is dropped: the condition stays stored');
        $this->assertStringContainsString('“on-site”', $messages($read)['bad2'] ?? '', 'get_build warns too');

        $edited = $this->mcpData('edit_build', ['collection' => 'job-openings', 'operations' => [['op' => 'update', 'id' => 'ok1', 'conditions' => ['equals' => ['remote' => 'hybryd']]]]]);
        $this->assertStringContainsString('“hybryd”', $messages($edited)['ok1'] ?? '', 'edit_build: a typo in an option');

        $published = $this->mcpData('publish_build', ['collection' => 'job-openings']);
        $this->assertStringContainsString('“on-site”', json_encode($published, JSON_UNESCAPED_UNICODE), 'publish_build names it as well');
        $this->assertSame('hybryd', $this->mcpData('get_build', ['collection' => 'job-openings'])['build']['children'][0]['children'][2]['conditions']['equals']['remote'][0] ?? null, 'and it stays');

        // no item: a page
        $page = $this->mcpData('create_page', ['title' => 'Plain page', 'slug' => 'plain-page']);
        $onPage = $this->mcpData('save_build', ['id' => $page['id'], 'build' => ['v' => 1, 'children' => [['id' => 'sec1', 'type' => 'section', 'children' => [
            ['id' => 'noitem', 'type' => 'text', 'conditions' => ['equals' => ['remote' => 'remote']], 'content' => ['html' => '<p>X</p>']],
        ]]]]]);
        $this->assertStringContainsString('needs an item', $messages($onPage)['noitem'] ?? '', 'a page has no item');
    }

    public function testTheBuilderSaveReportsItUnderTheElementsConditions(): void
    {
        $id = $this->site()->publicId('collections', (int) $this->sq("SELECT collection_id FROM tl_collections WHERE slug = 'job-openings'"));
        $build = ['v' => 1, 'children' => [['id' => 'sec1', 'type' => 'section', 'children' => [
            ['id' => 'ok1', 'type' => 'text', 'content' => ['html' => '<p>A</p>']],
            ['id' => 'bad1', 'type' => 'text', 'conditions' => ['equals' => ['remote' => 'on-site']], 'content' => ['html' => '<p>B</p>']],
        ]]]];
        $response = $this->site()->admin()->post('/admin.php?module=collections&action=build_save&id=' . $id, ['_csrf' => $this->site()->csrf(), 'build' => json_encode($build)]);
        $this->assertSame(200, $response->status);
        $data = json_decode($response->body, true);
        $this->assertTrue($data['ok'] ?? false);
        $this->assertSame(['children[0].children[1].conditions'], array_keys($data['errors'] ?? []), 'under the path of the element');
        $this->assertStringContainsString('“on-site”', $data['errors']['children[0].children[1].conditions']);
        $this->assertSame(['on-site'], $data['build']['children'][0]['children'][1]['conditions']['equals']['remote'] ?? null, 'the build keeps it');

        $clean = json_decode($this->site()->admin()->post('/admin.php?module=collections&action=build_save&id=' . $id, ['_csrf' => $this->site()->csrf(), 'build' => json_encode($this->template())])->body, true);
        $this->assertSame([], $clean['errors'] ?? null, 'a working condition reports nothing');
    }

    public function testTheBuilderPageAndEveryBuildItHandsOverCarryTheErrors(): void
    {
        $this->mcpData('create_page', ['title' => 'Version page', 'slug' => 'version-page']);
        $id = $this->site()->publicId('pages', (int) $this->sq("SELECT page_id FROM tl_pages WHERE slug = 'version-page'"));
        $stale = ['v' => 1, 'children' => [['id' => 'sec1', 'type' => 'section', 'children' => [
            ['id' => 'stale1', 'type' => 'text', 'conditions' => ['equals' => ['remote' => 'remote']], 'content' => ['html' => '<p>S</p>']],
        ]]]];
        $clean = ['v' => 1, 'children' => [['id' => 'sec1', 'type' => 'section', 'children' => [['id' => 'fine1', 'type' => 'text', 'content' => ['html' => '<p>F</p>']]]]]];
        $action = fn (string $action, array $fields = []): array => (array) json_decode($this->site()->admin()->post('/admin.php?module=pages&action=' . $action . '&id=' . $id, ['_csrf' => $this->site()->csrf()] + $fields)->body, true);
        $loaded = function () use ($id): array {
            $body = $this->site()->admin()->get('/admin.php?module=pages&action=builder&id=' . $id)->body;
            $this->assertSame(1, preg_match('/<script[^>]*id="builder-data"[^>]*>(.*?)<\/script>/s', $body, $m), 'the builder page carries its data');

            return (array) json_decode($m[1], true);
        };
        $key = 'children[0].children[0].conditions';

        $this->mcpData('save_build', ['id' => $id, 'publish' => true, 'build' => $stale]);
        $this->assertSame([$key], array_keys($loaded()['errors'] ?? []), 'the builder page: a template with a condition that cannot work');
        $this->assertStringContainsString('needs an item', $loaded()['errors'][$key]);
        $this->mcpData('save_build', ['id' => $id, 'publish' => true, 'build' => $clean]);
        $this->assertSame([], $loaded()['errors'] ?? null, 'a clean build: no errors');
        $this->assertStringContainsString('"errors":{}', $this->site()->admin()->get('/admin.php?module=pages&action=builder&id=' . $id)->body, 'always an object in the page');

        $revision = (int) $this->sq("SELECT MAX(revision_id) FROM tl_build_revisions WHERE page_id = (SELECT page_id FROM tl_pages WHERE slug = 'version-page') AND build LIKE '%stale1%'");
        $this->assertGreaterThan(0, $revision);
        $restored = $action('build_restore', ['revision_id' => (string) $revision]);
        $this->assertSame([$key], array_keys($restored['errors'] ?? []), 'a version loaded into the draft brings its errors');
        $this->mcpData('publish_build', ['id' => $id]);
        $action('build_save', ['build' => json_encode($clean)]);
        $discarded = $action('build_discard');
        $this->assertSame([$key], array_keys($discarded['errors'] ?? []), 'discarding returns the published build with its errors');
        $this->assertStringContainsString('"errors":{}', $this->site()->admin()->post('/admin.php?module=pages&action=build_save&id=' . $id, ['_csrf' => $this->site()->csrf(), 'build' => json_encode($clean)])->body, 'a save of a clean build answers an object');

        $this->mcpData('save_build', ['id' => $id, 'publish' => true, 'build' => $stale]);
        $conflict = $this->site()->admin()->post('/admin.php?module=pages&action=build_save&id=' . $id, ['_csrf' => $this->site()->csrf(), 'version' => '0000000000000000', 'build' => json_encode($clean)]);
        $this->assertSame(409, $conflict->status);
        $this->assertSame([$key], array_keys((array) (json_decode($conflict->body, true)['errors'] ?? [])), 'the conflict answer ("load newer") carries the errors of the newer build');
    }

    public function testAComponentWithAValidConditionGivesNoFinding(): void
    {
        $component = $this->mcpData('save_component', ['name' => 'Valid note', 'properties' => [['label' => 'Place', 'type' => 'choice', 'options' => ['on site', 'remote'], 'default' => 'remote']]]);
        $build = ['v' => 1, 'children' => [['id' => 'vc1', 'type' => 'text', 'conditions' => ['equals' => ['place' => ['on site', 'remote']]], 'content' => ['html' => '<p>OK</p>']]]];
        $saved = $this->mcpData('save_build', ['component' => $component['id'], 'build' => $build]);
        $this->assertArrayNotHasKey('vc1', array_column(array_filter($saved['check'] ?? [], static fn (array $f): bool => isset($f['id'])), 'message', 'id'), 'save_build: a component\'s own choice property is a valid field');
        $this->assertSame([], $saved['errors'] ?? [], 'save_build: no errors');

        $response = $this->site()->admin()->post('/admin.php?module=components&action=build_save&id=' . $component['id'], ['_csrf' => $this->site()->csrf(), 'build' => json_encode($build)]);
        $this->assertSame(200, $response->status);
        $this->assertTrue((json_decode($response->body, true)['ok'] ?? false), $response->body);
        $this->assertStringContainsString('"errors":{}', $response->body, 'the builder\'s save: nothing to report');
    }

    public function testACheckWithManyOtherFindingsStillReportsTheBadCondition(): void
    {
        $children = [];
        for ($i = 1; $i <= 15; $i++) {
            $children[] = ['id' => 'btn' . $i, 'type' => 'button', 'content' => ['text' => 'Go ' . $i, 'link' => '']];
        }
        $children[] = ['id' => 'lastbad', 'type' => 'text', 'conditions' => ['equals' => ['remote' => 'on-site']], 'content' => ['html' => '<p>Z</p>']];
        $saved = $this->mcpData('save_build', ['collection' => 'job-openings', 'build' => ['v' => 1, 'children' => [['id' => 'sec1', 'type' => 'section', 'children' => $children]]]]);
        $ids = array_column(array_filter($saved['check'] ?? [], static fn (array $f): bool => isset($f['id'])), 'id');
        $this->assertGreaterThan(8, count(array_filter($ids, static fn (string $id): bool => str_starts_with($id, 'btn'))), 'there are many other findings');
        $this->assertContains('lastbad', $ids, 'the bad condition on the last element is still reported');
        $this->assertSame('lastbad', $ids[0] ?? null, 'and it comes first');
        $this->mcpData('save_build', ['collection' => 'job-openings', 'build' => $this->template()]);
    }

    public function testTheSiteAuditNamesTemplatesComponentsAndListsAfterAnOptionIsRenamed(): void
    {
        // the German version has a template of its own, a list on a page and a component use the options too; the default template is the clean one again
        $this->mcpData('save_build', ['collection' => 'job-openings', 'publish' => true, 'build' => $this->template()]);
        $this->mcpData('save_build', ['collection' => 'job-openings', 'language' => 'de', 'publish' => true, 'build' => ['v' => 1, 'children' => [['id' => 'sec1', 'type' => 'section', 'children' => [
            ['id' => 'degerman', 'type' => 'text', 'conditions' => ['equals' => ['remote' => 'on site']], 'content' => ['html' => '<p>DE</p>']],
        ]]]]]);
        $component = $this->mcpData('save_component', ['name' => 'Audit note', 'properties' => [['label' => 'Place', 'type' => 'choice', 'options' => ['on site', 'remote'], 'default' => 'remote']]]);
        $this->mcpData('save_build', ['component' => $component['id'], 'publish' => true, 'build' => ['v' => 1, 'children' => [['id' => 'acomp', 'type' => 'text', 'conditions' => ['equals' => ['place' => 'on site']], 'content' => ['html' => '<p>AC</p>']]]]]);
        $this->publishPage('audit-list', ['v' => 1, 'children' => [['id' => 'al1', 'type' => 'section', 'children' => [
            ['id' => 'alist', 'type' => 'collection_list', 'content' => ['collection' => 'job-openings'], 'children' => [
                ['id' => 'ainside', 'type' => 'text', 'conditions' => ['not_equals' => ['remote' => 'remote']], 'content' => ['html' => '<p>{{name}}</p>']],
            ]],
        ]]]]);
        $elements = function (): array {
            $found = array_filter((array) ($this->mcpData('site_audit', ['kind' => 'build'])['findings'] ?? []), static fn (mixed $f): bool => is_array($f) && str_contains((string) ($f['message'] ?? ''), 'display condition'));
            $names = array_map(static fn (array $f): string => (string) ($f['element'] ?? ''), $found);
            sort($names);

            return $names;
        };
        // the list on the page "Job list" of an earlier test has a condition outside any item: that one is reported all along
        $before = $elements();
        $this->assertSame(['outer'], $before, 'every option exists: only the element that has no item is reported');

        $options = ['in the office', 'hybrid', 'from home'];
        $fields = json_decode($this->sq("SELECT fields FROM tl_collections WHERE slug = 'job-openings'"), true);
        foreach ($fields as &$field) {
            if ($field['key'] === 'remote') {
                $field['options'] = $options;
            }
        }
        unset($field);
        $this->site()->exec("UPDATE tl_collections SET fields = ? WHERE slug = 'job-openings'", [json_encode($fields)]);
        $this->mcpData('save_component', ['id' => $component['id'], 'properties' => [['label' => 'Place', 'type' => 'choice', 'options' => ['in the office', 'remote'], 'default' => 'remote']]]);

        // a footer and an active pop-up have no item either
        $bad = static fn (string $id): array => ['v' => 1, 'children' => [['id' => 'sec_' . $id, 'type' => 'section', 'tag' => 'footer', 'children' => [
            ['id' => $id, 'type' => 'text', 'conditions' => ['equals' => ['remote' => 'remote']], 'content' => ['html' => '<p>X</p>']],
        ]]]];
        $this->mcpData('save_build', ['part' => 'footer', 'publish' => true, 'build' => $bad('foot')]);
        $popup = $this->mcpData('save_popup', ['template' => 'blank', 'name' => 'Audit window']);
        $this->mcpData('save_build', ['popup' => $popup['id'], 'publish' => true, 'build' => $bad('pop')]);
        $this->site()->exec('UPDATE tl_popups SET active = TRUE WHERE name = ?', ['Audit window']);

        $audit = json_encode($this->mcpData('site_audit', ['kind' => 'build']), JSON_UNESCAPED_UNICODE);
        $this->assertSame(['acomp', 'ainside', 'away', 'degerman', 'foot', 'hide', 'inl', 'inn', 'mixed', 'onsite', 'outer', 'pop', 'withfilled'], $elements(), 'the template, its German version, the component, the lists, the footer and the pop-up name what no longer works');
        $this->assertStringContainsString('“on site”', $audit, 'the old option is named');
        $this->assertStringContainsString('Options: “in the office”, “hybrid”, “from home”.', $audit);
        $this->assertStringContainsString('(de)', $audit, 'the German template says its language');
        $this->assertStringContainsString('?language=de', $audit, 'and links its builder');
    }
}
