<?php

declare(strict_types=1);

namespace Talea\Tests\Site\AdminBuilder;

use PHPUnit\Framework\Attributes\Group;
use Talea\Core\Uuid;
use Talea\Tests\Site\Support\SiteTestCase;

/** Renaming a shared class follows it into every stored build, and the list of places that use it names the live ones (TALEA-125). */
#[Group('site')]
final class ClassRenameTest extends SiteTestCase
{
    public function testRenamingAClassRewritesEveryStoredBuild(): void
    {
        $rows = $this->seed('old-rename');

        $answer = $this->buildClass(['name' => 'old-rename', 'new_name' => 'new-rename']);
        $this->assertTrue($answer['ok']);

        $wrong = [];
        foreach ($rows as $label => [$table, $key, $columns]) {
            foreach ($columns as $column => $text) {
                $expected = self::build('new-rename', $text, $column === 'element');
                $actual = $this->stored($table, $key, $column);
                if ($actual !== $expected) {
                    $wrong[] = "$label.$column: $actual";
                }
            }
        }
        $this->assertSame([], $wrong, 'rows that do not have the new class, or lost their own content');
    }

    public function testTheUsageListNamesEveryLivePlace(): void
    {
        $this->seed('old-usage');

        $usage = $this->buildClass(['name' => 'old-usage', 'usage' => '1'])['usage'];

        $this->assertEqualsCanonicalizing([
            'page Page old-usage',
            'site part Header de old-usage',
            'site part Header fr old-usage',
            'pop-up Popup old-usage',
            'collection Collection old-usage',
            'collection Collection old-usage (de)',
            'collection Collection old-usage (fr)',
            'form Form old-usage',
            'page template Template old-usage',
            'component Component old-usage',
            'my section Section old-usage',
        ], $usage);
    }

    public function testAClassNameInTextIsNeitherRewrittenNorReported(): void
    {
        $site = $this->site();
        // the name is only the text of an element: once after a "classes" list, once in a build without one
        $builds = [
            'after-classes' => '{"v":1,"children":[{"id":"a1","type":"heading","tag":"h2","classes":["other"],"content":{"text":"old-text","url":"https:\/\/example.com"}}]}',
            'no-classes' => '{"v":1, "children":[{"id":"a1","type":"heading","tag":"h2","content":{"text":"old-text"}}]}',
        ];
        foreach ($builds as $slug => $build) {
            $this->insert('pages', ['public_id' => Uuid::v4(), 'slug' => $slug, 'title' => $slug, 'text' => '', 'build' => $build, 'build_draft' => $build]);
        }

        $this->assertSame([], $this->buildClass(['name' => 'old-text', 'usage' => '1'])['usage']);
        $this->assertTrue($this->buildClass(['name' => 'old-text', 'new_name' => 'new-text'])['ok']);

        foreach ($builds as $slug => $build) {
            foreach (['build', 'build_draft'] as $column) {
                $this->assertSame($build, $site->value("SELECT $column FROM tl_pages WHERE slug = ?", [$slug]), "$slug.$column stays byte for byte");
            }
        }
    }

    /**
     * One row in every table that stores builds. Each build has the class on its element, the class name as the element's text (so a
     * rename that touches text shows) and the row's own label as a note (so a row written with another row's build shows).
     *
     * @return array<string, array{string, array<string, mixed>, array<string, string>}> label => [table, key, column => content text]
     */
    private function seed(string $class): array
    {
        $rows = [];
        $add = function (string $label, string $table, array $key, array $values, array $columns) use (&$rows, $class): void {
            $texts = [];
            foreach ($columns as $column) {
                $texts[$column] = "$class|$label $column";
                $values[$column] = self::build($class, $texts[$column], $column === 'element');
            }
            $this->insert($table, $key + $values);
            $rows[$label] = [$table, $key, $texts];
        };
        $both = ['build', 'build_draft'];
        $now = '2026-01-01 00:00:00';
        $id = fn (string $table, string $column, string $where, string $value): int => (int) $this->site()->value("SELECT $column FROM tl_$table WHERE $where = ?", [$value]);

        $add('page', 'pages', ['slug' => "page-$class"], ['public_id' => Uuid::v4(), 'title' => "Page $class", 'text' => ''], $both);
        $add('trashed page', 'pages', ['slug' => "trashed-$class"], ['public_id' => Uuid::v4(), 'title' => "Trashed $class", 'text' => '', 'deleted_at' => $now], $both);
        $pageId = $id('pages', 'page_id', 'slug', "page-$class");
        // same type, told apart only by language and variant
        foreach (['de', 'fr'] as $language) {
            $add("header $language", 'site_parts', ['type' => 'header', 'language' => $language, 'variant' => $class], ['name' => "Header $language $class"], $both);
        }
        $add('popup', 'popups', ['slug' => "popup-$class"], ['public_id' => Uuid::v4(), 'name' => "Popup $class", 'rules' => '{}'], $both);
        $add('collection', 'collections', ['slug' => "collection-$class"], ['public_id' => Uuid::v4(), 'name' => "Collection $class", 'fields' => '[]'], $both);
        $collectionId = $id('collections', 'collection_id', 'slug', "collection-$class");
        foreach (['de', 'fr'] as $language) {
            $add("collection template $language", 'collection_templates', ['collection_id' => $collectionId, 'language' => $language], [], $both);
        }
        $add('form', 'forms', ['name' => "Form $class"], ['public_id' => Uuid::v4(), 'created_at' => $now], $both);
        $add('page template', 'page_templates', ['name' => "Template $class"], ['public_id' => Uuid::v4(), 'created_at' => $now], ['build']);
        $add('component', 'components', ['name' => "Component $class"], ['public_id' => Uuid::v4(), 'properties' => '[]', 'site_id' => 1], $both);
        $add('section', 'sections', ['name' => "Section $class"], ['public_id' => Uuid::v4()], ['element']);
        $add('revision', 'build_revisions', ['page_id' => $pageId], ['created_at' => $now], ['build']);
        $add('experiment', 'experiments', ['name' => "Experiment $class"], ['public_id' => Uuid::v4(), 'kind' => 'element', 'page_id' => $pageId, 'goal_type' => 'form', 'created_at' => $now], ['previous_build']);

        return $rows;
    }

    /** A stored build (or a saved section: one element) as the product writes it. @param string $text "content text|the row's label" */
    private static function build(string $class, string $text, bool $element = false): string
    {
        [$name, $label] = explode('|', $text) + [1 => ''];
        $json = '{"id":"a1","type":"heading","tag":"h2","content":{"text":"' . $name . '","note":"' . $label . '"},"classes":["' . $class . '"]}';

        return $element ? $json : '{"v":1,"children":[' . $json . ']}';
    }

    /** @param array<string, mixed> $values */
    private function insert(string $table, array $values): void
    {
        $this->site()->exec('INSERT INTO tl_' . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')', array_values($values));
    }

    /** @param array<string, mixed> $key */
    private function stored(string $table, array $key, string $column): string
    {
        return (string) $this->site()->value("SELECT $column FROM tl_$table WHERE " . implode(' AND ', array_map(fn (string $k): string => "$k = ?", array_keys($key))), array_values($key));
    }

    /** @param array<string, string> $fields @return array<string, mixed> */
    private function buildClass(array $fields): array
    {
        $response = $this->adminPost('/admin.php?module=pages&action=build_class', $fields);
        $this->assertSame(200, $response->status, $response->body);

        return json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
    }
}
