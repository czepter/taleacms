<?php

declare(strict_types=1);

namespace Talea\Tests\Site\CollectionsA;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * A choice field stores an English option ("on site"); the German page shows it translated ("Vor Ort"). Everything that takes
 * the option from the item must still find it: a component property, a related list, the filter buttons, the Markdown version.
 */
#[Group('site')]
final class TranslatedChoicesTest extends SiteTestCase
{
    use CollectionsHelpers;

    /** The main part of a collection item page. */
    private function main(string $path): string
    {
        $this->site()->clearPageCache();
        $body = $this->visitor()->get($path)->body;
        preg_match('/<main.*?<\/main>/s', $body, $m);

        return $m[0] ?? $body;
    }

    public function testASiteWithJobsInTwoLanguages(): void
    {
        $this->site()->setting('additional_languages', 'de');
        $this->mcpText('create_collection', ['name' => 'Job openings', 'preset' => 'jobs']);
        $component = $this->mcpData('save_component', ['name' => 'Badge', 'properties' => [['label' => 'Place', 'type' => 'choice', 'options' => ['on site', 'hybrid', 'remote'], 'default' => 'hybrid']]]);
        $built = $this->mcpData('save_build', ['component' => $component['id'], 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'text', 'content' => ['html' => '<p>Badge: {{place}}.</p>']]]]]);
        $this->assertSame('published', $built['status'] ?? null);

        foreach (['', 'de'] as $language) {
            foreach ([['Carpenter', 'on site'], ['Joiner', 'on site'], ['Developer', 'remote']] as [$name, $place]) {
                $this->mcpText('save_collection_item', ['collection' => 'job-openings', 'name' => $name, 'slug' => strtolower($name), 'visible' => true, 'values' => ['location' => 'Brno', 'remote' => $place]] + ($language !== '' ? ['language' => $language] : []));
            }
            $saved = $this->mcpData('save_build', ['collection' => 'job-openings', 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [
                ['type' => 'heading', 'tag' => 'h1', 'content' => ['text' => '{{name}} {{remote}}']],
                ['type' => 'component', 'content' => ['component' => $component['id'], 'values' => ['place' => '{{remote}}']]],
                ['type' => 'collection_list', 'content' => ['collection' => 'job-openings', 'filter_field' => 'remote', 'filter_value' => '{{remote}}', 'exclude_current' => true, 'empty_text' => 'Nothing related.'], 'children' => [['type' => 'heading', 'tag' => 'h3', 'content' => ['text' => 'Related: {{name}}']]]],
                ['type' => 'collection_list', 'content' => ['collection' => 'job-openings', 'filter_field' => 'remote', 'filters' => true], 'children' => [['type' => 'heading', 'tag' => 'h3', 'content' => ['text' => 'All: {{name}}']]]],
            ]]]]] + ($language !== '' ? ['language' => $language] : []));
            $this->assertSame('published', $saved['status'] ?? null);
        }
    }

    public function testAComponentPropertyTakesTheStoredOption(): void
    {
        $this->assertStringContainsString('<p>Badge: Vor Ort.</p>', $this->main('/de/job-openings/carpenter'), 'German: the property got the option, the text inside is translated (not the default)');
        $this->assertStringContainsString('<p>Badge: remote.</p>', $this->main('/job-openings/developer'), 'English: as before');
        $this->assertStringContainsString('<p>Badge: on site.</p>', $this->main('/job-openings/carpenter'));
    }

    public function testARelatedListFindsItemsWithTheSameOption(): void
    {
        $german = $this->main('/de/job-openings/carpenter');
        $this->assertStringContainsString('Related: Joiner', $german, 'German: the item with the same workplace is related');
        $this->assertStringNotContainsString('Related: Developer', $german);
        $this->assertStringNotContainsString('Nothing related.', $german);
        $english = $this->main('/job-openings/carpenter');
        $this->assertStringContainsString('Related: Joiner', $english);
        $this->assertStringNotContainsString('Related: Developer', $english);
    }

    public function testFilterButtonsSayTheOptionTranslatedAndLinkTheStoredOne(): void
    {
        preg_match_all('/<a href="([^"]*)"[^>]*>([^<]*)<\/a>/', (string) preg_replace('/^.*?<ul class="tl-collection-filters"/s', '<ul class="tl-collection-filters"', $this->main('/de/job-openings/carpenter')), $german, PREG_SET_ORDER);
        $buttons = array_column($german, 2, 1);
        $this->assertContains('Vor Ort', $buttons, 'German: the button says the translated option');
        $this->assertNotContains('on site', $buttons);
        $href = array_search('Vor Ort', $buttons, true);
        $this->assertMatchesRegularExpression('#^/de/job-openings/carpenter\?f-[a-z0-9]+=on\+site$#', (string) $href, 'the address keeps the stored option');
        // the address works: only the on-site jobs
        $list = $this->visitor()->get((string) $href)->body;
        $this->assertStringContainsString('All: Joiner', $list);
        $this->assertStringNotContainsString('All: Developer', $list);

        $english = $this->main('/job-openings/carpenter');
        $this->assertMatchesRegularExpression('#<a href="/job-openings/carpenter\?f-[a-z0-9]+=on\+site">on site</a>#', $english, 'English: unchanged');
    }

    public function testTheMarkdownVersionPrintsTheOptionTranslated(): void
    {
        $this->assertStringContainsString('Workplace: Vor Ort', $this->visitor()->get('/de/job-openings/carpenter.md')->body);
        $this->assertStringContainsString('Workplace: on site', $this->visitor()->get('/job-openings/carpenter.md')->body, 'English: unchanged');
    }

    public function testTheCheckKnowsWhatTheSiteComputesForAnEventsCollection(): void
    {
        $this->mcpText('create_collection', ['name' => 'Events', 'preset' => 'events']);
        $element = static fn (string $id, array $filled): array => ['id' => $id, 'type' => 'text', 'conditions' => ['filled' => $filled], 'content' => ['html' => '<p>{{places_left_line}}</p>']];
        $saved = $this->mcpData('save_build', ['collection' => 'events', 'build' => ['v' => 1, 'children' => [['id' => 'sec1', 'type' => 'section', 'children' => [
            $element('tx1', ['places_left', 'when', 'where', 'event_status', 'ical']), $element('tx2', ['places_lef']),
        ]]]]]);
        $flagged = array_column($saved['check'] ?? [], 'message', 'id');
        $this->assertArrayNotHasKey('tx1', $flagged, 'what the site computes for events is known');
        $this->assertStringContainsString('“places_lef”', $flagged['tx2'] ?? '', 'a typo is still reported');

        $edited = $this->mcpData('edit_build', ['collection' => 'events', 'operations' => [['op' => 'update', 'id' => 'tx1', 'conditions' => ['filled' => ['places_left', 'notice_status']]]]]);
        $flagged = array_column($edited['check'] ?? [], 'message', 'id');
        $this->assertStringContainsString('“notice_status”', $flagged['tx1'] ?? '', 'edit_build checks alike; a key of another kind of collection is unknown');
        $this->assertStringNotContainsString('places_left”', $flagged['tx1'] ?? '');
    }

    /** The builder gets the known keys from PHP (Collections::knownKeys, Check::itemKeys, NewsWrapper::KEYS): the typo check relies on them. */
    public function testTheBuilderIsHandedTheKnownKeys(): void
    {
        $keys = function (string $path): array {
            $body = $this->assertPage($path)->body;
            $this->assertSame(1, preg_match('#<script type="application/json" id="builder-data">(.*?)</script>#s', $body, $m), $path);
            $data = json_decode($m[1], true);

            return (array) ($data['detail_collection']['keys'] ?? []);
        };
        $this->mcpText('create_collection', ['name' => 'Events', 'preset' => 'events']);
        $this->assertContains('places_left', $keys('/admin.php?module=collections&action=builder&id=' . $this->site()->publicId('collections', (int) $this->sq("SELECT collection_id FROM tl_collections WHERE slug = 'events'"))), 'events: what the site computes');
        $component = $this->mcpData('save_component', ['name' => 'Keys', 'properties' => [['label' => 'Tone', 'type' => 'text']]]);
        $this->assertSame(['tone'], $keys('/admin.php?module=components&action=builder&id=' . $component['id']), 'a component: its property keys');
        $this->assertSame(\Talea\Builder\NewsWrapper::KEYS, $keys('/admin.php?module=parts&action=builder&type=news_item&language='), 'the news wrapper: its own keys');
    }
}
