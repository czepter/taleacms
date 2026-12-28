<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Builder\Build;
use Talea\Builder\Products;
use Talea\Core\App;
use Talea\Core\Request;
use Talea\Tests\Support\DatabaseTestCase;

/** Member-gated products must not be resolved by the public enquiry basket or prefilled in a public form. */
#[Group('integration')]
final class BasketGatedProductsTest extends DatabaseTestCase
{
    /** @param array<string, mixed> $query */
    private function appWithQuery(array $query): App
    {
        return new App(
            ['db' => ['prefix' => 'tl_']],
            new Request($query, [], ['HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/contact', 'REQUEST_METHOD' => 'GET']),
            null,
            $this->db(),
        );
    }

    /** @return array<string, mixed> */
    private function basketFormBuild(): array
    {
        return Build::sanitize([
            'v' => 1,
            'children' => [[
                'id' => 'f1',
                'type' => 'form',
                'content' => [
                    'name' => 'Enquiry',
                    'fields' => [
                        ['type' => 'basket', 'label' => 'Products', 'required' => true],
                        ['type' => 'email', 'label' => 'Email', 'required' => true],
                    ],
                ],
            ]],
        ])[0];
    }

    public function testGatedProductIsRejectedByBasketLinesAndFormPrefill(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');

        $colId = $db->insert('collections', [
            'name' => 'Catalog',
            'slug' => 'catalog',
            'preset' => 'products',
            'fields' => json_encode([
                ['key' => 'code', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'variants', 'label' => 'Variants', 'type' => 'variants'],
            ]),
            'detail' => 1,
            'updated_at' => $now,
        ]);

        $groupId = $db->insert('member_groups', ['name' => 'Members', 'created_at' => $now]);

        $publicId = $db->insert('collection_items', [
            'collection_id' => $colId,
            'name' => 'Public Widget',
            'slug' => 'public-widget',
            'data' => json_encode(['code' => 'PUB-1', 'variants' => 'Standard | PUB-S | 10 EUR']),
            'visible' => true,
            'language' => '',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $gatedId = $db->insert('collection_items', [
            'collection_id' => $colId,
            'name' => 'Members Only Machine',
            'slug' => 'members-only',
            'data' => json_encode(['code' => 'MEM-99', 'variants' => 'Internal | MEM-INT | 1 EUR']),
            'visible' => true,
            'language' => '',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $db->insert('content_groups', ['content_type' => 'item', 'content_id' => $gatedId, 'group_id' => $groupId]);

        // Also seed a shared slug where the lower item_id is gated and a higher item_id (another language) is public.
        $sharedGatedId = $db->insert('collection_items', [
            'collection_id' => $colId,
            'name' => 'Restricted Edition',
            'slug' => 'shared-item',
            'data' => json_encode(['code' => 'RES-1']),
            'visible' => true,
            'language' => '',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $db->insert('content_groups', ['content_type' => 'item', 'content_id' => $sharedGatedId, 'group_id' => $groupId]);

        $db->insert('collection_items', [
            'collection_id' => $colId,
            'name' => 'Open Edition',
            'slug' => 'shared-item',
            'data' => json_encode(['code' => 'OPEN-1']),
            'visible' => true,
            'language' => 'en',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Public product still resolves normally
        $this->assertSame(
            ['2 × Public Widget – Standard (PUB-S)'],
            Products::basketLines($db, json_encode([['c' => 'catalog', 'i' => 'public-widget', 'v' => 'Standard', 'q' => 2]], JSON_THROW_ON_ERROR)),
        );
        $this->assertGreaterThan(0, $publicId);

        // Gated product is rejected by basketLines()
        $this->assertNull(
            Products::basketLines($db, json_encode([['c' => 'catalog', 'i' => 'members-only', 'v' => '', 'q' => 1]], JSON_THROW_ON_ERROR)),
            'member-gated product must not resolve via basketLines()',
        );
        $this->assertNull(
            Products::basketLines($db, json_encode([['c' => 'catalog', 'i' => 'members-only', 'v' => 'Internal', 'q' => 1]], JSON_THROW_ON_ERROR)),
            'member-gated product variant must not resolve via basketLines()',
        );

        // Public form basket field must not prefill a gated product from ?product=
        $build = $this->basketFormBuild();
        $gatedHtml = Build::render($this->appWithQuery(['product' => 'catalog/members-only', 'variant' => 'Internal']), $build)['html'];
        $this->assertStringNotContainsString('Members Only Machine', $gatedHtml);
        $this->assertStringNotContainsString('MEM-99', $gatedHtml);
        $this->assertStringNotContainsString('MEM-INT', $gatedHtml);

        // Public product still prefills normally
        $publicHtml = Build::render($this->appWithQuery(['product' => 'catalog/public-widget', 'variant' => 'Standard']), $build)['html'];
        $this->assertStringContainsString('Public Widget', $publicHtml);

        // Shared slug across languages must resolve and prefill only the public item, never the gated one
        $sharedHtml = Build::render($this->appWithQuery(['product' => 'catalog/shared-item']), $build)['html'];
        $this->assertStringContainsString('Open Edition', $sharedHtml);
        $this->assertStringContainsString('OPEN-1', $sharedHtml);
        $this->assertStringNotContainsString('Restricted Edition', $sharedHtml);
        $this->assertStringNotContainsString('RES-1', $sharedHtml);
    }
}
