<?php

declare(strict_types=1);

namespace Talea\Tests\Site\Members;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * End-to-end HTTP test for member-gated products in the enquiry basket (regression fix for 52f9b05b):
 *  - Guest and unauthorized member cannot prefill or submit gated products (nor a mixed basket containing one).
 *  - Authorized signed-in member can prefill and submit both a gated-only basket and a mixed basket (public + gated).
 */
#[Group('site')]
final class MemberBasketTest extends SiteTestCase
{
    public function testEnquiryBasketSubmissionRespectsMemberAccess(): void
    {
        $site = $this->site();
        $now = date('Y-m-d H:i:s');

        $colId = (int) $site->value('SELECT COALESCE(MAX(collection_id), 0) FROM tl_collections') + 1;
        $site->exec(
            "INSERT INTO tl_collections (name, slug, preset, fields, detail, updated_at) VALUES ('Catalog', 'catalog', 'products', ?, TRUE, ?)",
            [json_encode([
                ['key' => 'code', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'variants', 'label' => 'Variants', 'type' => 'variants'],
            ]), $now],
        );
        $colId = (int) $site->value("SELECT collection_id FROM tl_collections WHERE slug = 'catalog'");

        $site->exec("INSERT INTO tl_member_groups (name, created_at) VALUES ('VIP', ?), ('Partners', ?)", [$now, $now]);
        $vipGroup = (int) $site->value("SELECT group_id FROM tl_member_groups WHERE name = 'VIP'");
        $otherGroup = (int) $site->value("SELECT group_id FROM tl_member_groups WHERE name = 'Partners'");

        $site->exec(
            "INSERT INTO tl_collection_items (collection_id, name, slug, data, visible, language, created_at, updated_at) VALUES (?, 'Public Widget', 'public-widget', ?, TRUE, '', ?, ?)",
            [$colId, json_encode(['code' => 'PUB-1', 'variants' => 'Standard | PUB-S | 10 EUR']), $now, $now],
        );
        $site->exec(
            "INSERT INTO tl_collection_items (collection_id, name, slug, data, visible, language, created_at, updated_at) VALUES (?, 'Members Machine', 'members-machine', ?, TRUE, '', ?, ?)",
            [$colId, json_encode(['code' => 'MEM-99', 'variants' => 'Internal | MEM-INT | 1 EUR']), $now, $now],
        );
        $gatedId = (int) $site->value("SELECT item_id FROM tl_collection_items WHERE slug = 'members-machine'");
        $site->exec("INSERT INTO tl_content_groups (content_type, content_id, group_id) VALUES ('item', ?, ?)", [$gatedId, $vipGroup]);

        // Publish an enquiry page containing a form with a required basket field
        $formBuild = \Talea\Builder\Build::sanitize([
            'v' => 1,
            'children' => [[
                'id' => 'f1',
                'type' => 'form',
                'content' => [
                    'name' => 'Product enquiry',
                    'fields' => [
                        ['type' => 'basket', 'label' => 'Products', 'required' => true],
                        ['type' => 'email', 'label' => 'Email', 'required' => true],
                    ],
                ],
            ]],
        ])[0];
        $site->exec(
            "INSERT INTO tl_pages (title, slug, text, build, visible, language, updated_at) VALUES ('Product Enquiry', 'product-enquiry', '', ?, TRUE, '', ?)",
            [json_encode($formBuild, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $now],
        );

        // Create two confirmed members: unauthorized (Partners) and authorized (VIP)
        $site->exec("INSERT INTO tl_members (email, name, confirmed_at, created_at) VALUES ('unauth@example.test', 'Unauth', ?, ?), ('vip@example.test', 'VIP', ?, ?)", [$now, $now, $now, $now]);
        $unauthId = (int) $site->value("SELECT member_id FROM tl_members WHERE email = 'unauth@example.test'");
        $vipId = (int) $site->value("SELECT member_id FROM tl_members WHERE email = 'vip@example.test'");
        $site->exec('INSERT INTO tl_member_group_links (member_id, group_id) VALUES (?, ?), (?, ?)', [$unauthId, $otherGroup, $vipId, $vipGroup]);

        $unauthCookie = bin2hex(random_bytes(32));
        $vipCookie = bin2hex(random_bytes(32));
        $expires = date('Y-m-d H:i:s', time() + 3600);
        $site->exec('INSERT INTO tl_member_sessions (member_id, token_hash, created_at, expires_at) VALUES (?, ?, ?, ?), (?, ?, ?, ?)', [
            $unauthId, hash('sha256', $unauthCookie), $now, $expires,
            $vipId, hash('sha256', $vipCookie), $now, $expires,
        ]);

        $submit = function (string $cookie, string $email, array $basket): \Talea\Tests\Site\Support\Response {
            $headers = $cookie !== '' ? ['Cookie: tl_member=' . $cookie] : [];
            $http = $this->site()->client('basket-' . md5($cookie . $email));
            $page = $http->get('/product-enquiry', $headers);
            $this->assertSame(200, $page->status);
            preg_match('/name="source"\s+value="([^"]+)"/', $page->body, $src);
            preg_match('/name="element"\s+value="([^"]+)"/', $page->body, $el);
            preg_match('/name="as_time"\s+value="([^"]+)"/', $page->body, $ts);
            preg_match('/name="as_signature"\s+value="([^"]+)"/', $page->body, $sig);
            preg_match('/<input[^>]*data-basket-field[^>]*>/', $page->body, $basketTag);
            preg_match('/name="([^"]+)"/', $basketTag[0] ?? '', $basketField);
            preg_match('/<input[^>]*type="email"[^>]*>/', $page->body, $emailTag);
            preg_match('/name="([^"]+)"/', $emailTag[0] ?? '', $emailField);
            sleep(3); // antispam minimum form time

            return $http->post('/form', [
                'source' => $src[1] ?? '',
                'element' => $el[1] ?? '',
                'as_time' => $ts[1] ?? '',
                'as_signature' => $sig[1] ?? '',
                'back' => '/product-enquiry',
                'website' => '',
                ($basketField[1] ?? 'f0') => json_encode($basket, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ($emailField[1] ?? 'f1') => $email,
            ], $headers);
        };

        $gatedOnly = [['c' => 'catalog', 'i' => 'members-machine', 'v' => 'Internal', 'q' => 1]];
        $mixed = [
            ['c' => 'catalog', 'i' => 'public-widget', 'v' => 'Standard', 'q' => 2],
            ['c' => 'catalog', 'i' => 'members-machine', 'v' => 'Internal', 'q' => 1],
        ];

        // 1. Guest: prefill hides gated item; gated-only and mixed submissions fail (basket field error)
        $guestPrefill = $site->client('g1')->get('/product-enquiry?product=catalog/members-machine&variant=Internal');
        $this->assertStringNotContainsString('Members Machine', $guestPrefill->body);
        $this->assertStringNotContainsString('MEM-INT', $guestPrefill->body);
        $this->assertStringContainsString('result=field&field=0', $submit('', 'guest1@example.test', $gatedOnly)->redirect);
        $this->assertStringContainsString('result=field&field=0', $submit('', 'guest2@example.test', $mixed)->redirect);

        // 2. Unauthorized member: prefill hides gated item; gated-only and mixed submissions fail (basket field error)
        $unauthPrefill = $site->client('u1')->get('/product-enquiry?product=catalog/members-machine&variant=Internal', ['Cookie: tl_member=' . $unauthCookie]);
        $this->assertStringNotContainsString('Members Machine', $unauthPrefill->body);
        $this->assertStringNotContainsString('MEM-INT', $unauthPrefill->body);
        $this->assertStringContainsString('result=field&field=0', $submit($unauthCookie, 'unauth1@example.test', $gatedOnly)->redirect);
        $this->assertStringContainsString('result=field&field=0', $submit($unauthCookie, 'unauth2@example.test', $mixed)->redirect);
        $this->assertSame(0, (int) $site->value('SELECT COUNT(*) FROM tl_enquiries'));

        // 3. Authorized VIP member: prefill shows gated item; gated-only AND mixed submissions succeed!
        $vipPrefill = $site->client('v1')->get('/product-enquiry?product=catalog/members-machine&variant=Internal', ['Cookie: tl_member=' . $vipCookie]);
        $this->assertStringContainsString('Members Machine', $vipPrefill->body);
        $this->assertStringContainsString('MEM-INT', $vipPrefill->body);

        $r1 = $submit($vipCookie, 'vip1@example.test', $gatedOnly);
        $this->assertStringContainsString('result=ok', $r1->redirect, 'authorized member gated-only basket succeeds: ' . $r1->redirect);

        $r2 = $submit($vipCookie, 'vip2@example.test', $mixed);
        $this->assertStringContainsString('result=ok', $r2->redirect, 'authorized member mixed basket succeeds: ' . $r2->redirect);

        $this->assertSame(2, (int) $site->value('SELECT COUNT(*) FROM tl_enquiries'));
        $latestData = (string) $site->value('SELECT data FROM tl_enquiries ORDER BY enquiry_id DESC LIMIT 1');
        $this->assertStringContainsString('2 × Public Widget – Standard (PUB-S)', $latestData);
        $this->assertStringContainsString('1 × Members Machine – Internal (MEM-INT)', $latestData);
    }
}
