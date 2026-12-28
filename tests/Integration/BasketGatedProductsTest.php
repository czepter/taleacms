<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Builder\Build;
use Talea\Builder\Products;
use Talea\Core\App;
use Talea\Core\Members;
use Talea\Core\Request;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Member-gated products in the enquiry basket (regression fix for 52f9b05b):
 * - Guests and unauthorized members cannot resolve or prefill gated products (neither name, variant nor code), including in mixed baskets.
 * - Signed-in authorized members CAN resolve, prefill and submit gated products (alone or in a mixed basket with public products).
 */
#[Group('integration')]
final class BasketGatedProductsTest extends DatabaseTestCase
{
    protected function tearDown(): void
    {
        unset($_COOKIE[Members::COOKIE]);
        $ref = new \ReflectionClass(Members::class);
        $ref->getProperty('resolved')->setValue(null, false);
        $ref->getProperty('current')->setValue(null, null);
        parent::tearDown();
    }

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

    private function signInMember(int $memberId): void
    {
        $token = bin2hex(random_bytes(32));
        $this->db()->insert('member_sessions', [
            'member_id' => $memberId,
            'token_hash' => hash('sha256', $token),
            'created_at' => date('Y-m-d H:i:s'),
            'expires_at' => date('Y-m-d H:i:s', time() + 3600),
        ]);
        $_COOKIE[Members::COOKIE] = $token;
        $ref = new \ReflectionClass(Members::class);
        $ref->getProperty('resolved')->setValue(null, false);
        $ref->getProperty('current')->setValue(null, null);
    }

    private function signOutMember(): void
    {
        unset($_COOKIE[Members::COOKIE]);
        $ref = new \ReflectionClass(Members::class);
        $ref->getProperty('resolved')->setValue(null, false);
        $ref->getProperty('current')->setValue(null, null);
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

    public function testGatedProductsRespectMemberAuthorizationForGuestUnauthorizedAuthorizedAndMixedBaskets(): void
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

        $vipGroupId = $db->insert('member_groups', ['name' => 'VIP', 'created_at' => $now]);
        $otherGroupId = $db->insert('member_groups', ['name' => 'Partners', 'created_at' => $now]);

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
        $this->assertGreaterThan(0, $publicId);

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
        $db->insert('content_groups', ['content_type' => 'item', 'content_id' => $gatedId, 'group_id' => $vipGroupId]);

        $otherGatedId = $db->insert('collection_items', [
            'collection_id' => $colId,
            'name' => 'Partner Special',
            'slug' => 'partner-special',
            'data' => json_encode(['code' => 'PRT-7', 'variants' => 'Pro | PRT-PRO | 99 EUR']),
            'visible' => true,
            'language' => '',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $db->insert('content_groups', ['content_type' => 'item', 'content_id' => $otherGatedId, 'group_id' => $otherGroupId]);

        // Shared slug across languages: lower item_id is VIP-gated, higher item_id is public.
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
        $db->insert('content_groups', ['content_type' => 'item', 'content_id' => $sharedGatedId, 'group_id' => $vipGroupId]);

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

        $publicPayload = json_encode([['c' => 'catalog', 'i' => 'public-widget', 'v' => 'Standard', 'q' => 2]], JSON_THROW_ON_ERROR);
        $gatedPayload = json_encode([['c' => 'catalog', 'i' => 'members-only', 'v' => 'Internal', 'q' => 1]], JSON_THROW_ON_ERROR);
        $mixedPayload = json_encode([
            ['c' => 'catalog', 'i' => 'public-widget', 'v' => 'Standard', 'q' => 2],
            ['c' => 'catalog', 'i' => 'members-only', 'v' => 'Internal', 'q' => 1],
        ], JSON_THROW_ON_ERROR);
        $mixedWithForbiddenPayload = json_encode([
            ['c' => 'catalog', 'i' => 'members-only', 'v' => 'Internal', 'q' => 1],
            ['c' => 'catalog', 'i' => 'partner-special', 'v' => 'Pro', 'q' => 1],
        ], JSON_THROW_ON_ERROR);
        $build = $this->basketFormBuild();

        // 1. Guest (no member session): public works; gated and mixed baskets fail; no prefill leakage
        $guestApp = $this->appWithQuery([]);
        $this->assertSame(['2 × Public Widget – Standard (PUB-S)'], Products::basketLines($db, $publicPayload, $guestApp));
        $this->assertNull(Products::basketLines($db, $gatedPayload, $guestApp), 'guest cannot resolve gated product');
        $this->assertNull(Products::basketLines($db, $gatedPayload), 'null App defaults to guest / public only');
        $this->assertNull(Products::basketLines($db, $mixedPayload, $guestApp), 'guest mixed basket with gated product fails');

        $guestGatedHtml = Build::render($this->appWithQuery(['product' => 'catalog/members-only', 'variant' => 'Internal']), $build)['html'];
        $this->assertStringNotContainsString('Members Only Machine', $guestGatedHtml);
        $this->assertStringNotContainsString('MEM-99', $guestGatedHtml);
        $this->assertStringNotContainsString('MEM-INT', $guestGatedHtml);

        $guestSharedHtml = Build::render($this->appWithQuery(['product' => 'catalog/shared-item']), $build)['html'];
        $this->assertStringContainsString('Open Edition', $guestSharedHtml);
        $this->assertStringContainsString('OPEN-1', $guestSharedHtml);
        $this->assertStringNotContainsString('Restricted Edition', $guestSharedHtml);
        $this->assertStringNotContainsString('RES-1', $guestSharedHtml);

        // 2. Unauthorized member (signed in, in Partners group — NOT VIP): same rejection for VIP product
        $unauthMemberId = $db->insert('members', ['email' => 'partner@example.test', 'name' => 'Partner', 'confirmed_at' => $now, 'created_at' => $now]);
        $db->insert('member_group_links', ['member_id' => $unauthMemberId, 'group_id' => $otherGroupId]);
        $this->signInMember($unauthMemberId);

        $unauthApp = $this->appWithQuery([]);
        $this->assertSame(['2 × Public Widget – Standard (PUB-S)'], Products::basketLines($db, $publicPayload, $unauthApp));
        $this->assertNull(Products::basketLines($db, $gatedPayload, $unauthApp), 'unauthorized member cannot resolve VIP product');
        $this->assertNull(Products::basketLines($db, $mixedPayload, $unauthApp), 'unauthorized member mixed basket with VIP product fails');

        $unauthHtml = Build::render($this->appWithQuery(['product' => 'catalog/members-only', 'variant' => 'Internal']), $build)['html'];
        $this->assertStringNotContainsString('Members Only Machine', $unauthHtml);
        $this->assertStringNotContainsString('MEM-99', $unauthHtml);
        $this->assertStringNotContainsString('MEM-INT', $unauthHtml);

        // 3. Authorized member (signed in, in VIP group): VIP product and mixed basket work; Partners-only product still rejected
        $vipMemberId = $db->insert('members', ['email' => 'vip@example.test', 'name' => 'VIP', 'confirmed_at' => $now, 'created_at' => $now]);
        $db->insert('member_group_links', ['member_id' => $vipMemberId, 'group_id' => $vipGroupId]);
        $this->signInMember($vipMemberId);

        $vipApp = $this->appWithQuery([]);
        $this->assertSame(
            ['1 × Members Only Machine – Internal (MEM-INT)'],
            Products::basketLines($db, $gatedPayload, $vipApp),
            'authorized member resolves gated product',
        );
        $this->assertSame(
            ['2 × Public Widget – Standard (PUB-S)', '1 × Members Only Machine – Internal (MEM-INT)'],
            Products::basketLines($db, $mixedPayload, $vipApp),
            'authorized member resolves mixed basket of public and gated products',
        );
        $this->assertNull(
            Products::basketLines($db, $mixedWithForbiddenPayload, $vipApp),
            'mixed basket containing a product from an unauthorized group is still rejected',
        );

        $vipPrefill = Build::render($this->appWithQuery(['product' => 'catalog/members-only', 'variant' => 'Internal']), $build);
        $this->assertStringContainsString('Members Only Machine', $vipPrefill['html']);
        $this->assertStringContainsString('MEM-INT', $vipPrefill['html']);

        $vipForbiddenPrefill = Build::render($this->appWithQuery(['product' => 'catalog/partner-special', 'variant' => 'Pro']), $build)['html'];
        $this->assertStringNotContainsString('Partner Special', $vipForbiddenPrefill);
        $this->assertStringNotContainsString('PRT-7', $vipForbiddenPrefill);
        $this->assertStringNotContainsString('PRT-PRO', $vipForbiddenPrefill);

        $this->signOutMember();
    }
}
