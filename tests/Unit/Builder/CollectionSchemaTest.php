<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Talea\Builder\CollectionSchema;

#[CoversClass(CollectionSchema::class)]
final class CollectionSchemaTest extends TestCase
{
    /** @return array<string, mixed> */
    private function collection(string $type = 'Article'): array
    {
        return ['fields' => [['key' => 'written', 'label' => 'Written', 'type' => 'date'], ['key' => 'topic', 'label' => 'Topic', 'type' => 'text']],
            'schema_org' => json_encode(['type' => $type, 'fields' => ['datePublished' => 'written', 'articleSection' => 'topic']])];
    }

    /** @return array<string, mixed> */
    private function item(array $over = []): array
    {
        return $over + ['name' => 'Choosing a ladder', 'data' => ['written' => '2015-07-11', 'topic' => 'Tools'], 'created_at' => '2020-01-01 10:00:00', 'updated_at' => null, 'language' => ''];
    }

    public function testAFullArticle(): void
    {
        $node = CollectionSchema::forItem($this->collection(), $this->item(['updated_at' => '2021-03-04 12:00:00']), 'https://example.test/guides/ladder', 'About ladders', 'https://example.test/media/l.jpg', 'https://example.test/#org', ['@type' => 'Organization'], language: 'en');

        $this->assertSame('Article', $node['@type']);
        $this->assertSame('Choosing a ladder', $node['headline']);
        $this->assertSame('https://example.test/guides/ladder', $node['url']);
        $this->assertSame('https://example.test/guides/ladder', $node['mainEntityOfPage']);
        $this->assertSame('About ladders', $node['description']);
        $this->assertSame('https://example.test/media/l.jpg', $node['image']);
        $this->assertSame('2015-07-11', $node['datePublished']);
        $this->assertStringStartsWith('2021-03-04T12:00:00', $node['dateModified']);
        $this->assertSame('Tools', $node['articleSection']);
        $this->assertSame(['@id' => 'https://example.test/#org'], $node['author']);
        $this->assertSame(['@id' => 'https://example.test/#org'], $node['publisher']);
        $this->assertSame('en', $node['inLanguage']);
    }

    public function testABlogPostingAndMissingValuesLeavePropertiesOut(): void
    {
        $node = CollectionSchema::forItem($this->collection('BlogPosting'), $this->item(['data' => []]), 'https://example.test/g/x', 'Text', '', '#o');

        $this->assertSame('BlogPosting', $node['@type']);
        foreach (['image', 'datePublished', 'dateModified', 'articleSection'] as $absent) {
            $this->assertArrayNotHasKey($absent, $node, $absent . ' is never invented');
        }
        $this->assertSame(\Talea\Core\Language::tag(\Talea\Core\Language::code()), $node['inLanguage'], 'the page language when the item has none');
    }

    public function testALongNameIsCutAndAPersonIssuerStillGetsAuthorAndPublisher(): void
    {
        $node = CollectionSchema::forItem($this->collection(), $this->item(['name' => str_repeat('ä', 200), 'language' => 'pt-br']), 'https://example.test/g/x', '', '', '#p', ['@type' => 'Person']);

        $this->assertSame(110, mb_strlen($node['headline']));
        $this->assertSame(['@id' => '#p'], $node['author']);
        $this->assertSame(['@id' => '#p'], $node['publisher']);
        $this->assertSame('pt-BR', $node['inLanguage']);
    }

    public function testSanitizeAcceptsTheNewTypesAndMapsADateField(): void
    {
        $fields = $this->collection()['fields'];
        foreach (['Article', 'BlogPosting'] as $type) {
            $this->assertSame(['type' => $type, 'fields' => ['datePublished' => 'written'], 'currency' => ''],
                CollectionSchema::sanitize(['type' => $type, 'fields' => ['datePublished' => 'written', 'articleSection' => 'nope']], $fields));
        }
    }
}
