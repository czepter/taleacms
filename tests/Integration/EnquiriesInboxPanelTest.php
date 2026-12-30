<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use ReflectionProperty;
use Talea\Admin\EnquiryInbox;
use Talea\Admin\Kernel;
use Talea\Admin\Modules\Enquiries;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Extensions;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\Response;
use Talea\Core\SavedReplies;
use Talea\Core\Settings;
use Talea\Front\Cache;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Integration coverage for TALEA-205 (Enquiries inbox + shared right-side panel):
 * longest-waiting-first order, empty state, access denial wording, read-only panel payload
 * with pre-filled templates and mailto CRLF/1800-char handling, explicit status transitions
 * (human-only), draft reply saves, and zero '·' separators or pill tabs.
 */
#[Group('integration')]
#[CoversClass(Enquiries::class)]
#[CoversClass(EnquiryInbox::class)]
final class EnquiriesInboxPanelTest extends DatabaseTestCase
{
    private const string CACHE_SITE = 'enquiries_inbox_panel_';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::useSite(self::CACHE_SITE);
        Cache::clear();
        Language::set('en', 'admin-');
        Language::setAdminRegister('');
    }

    protected function tearDown(): void
    {
        Language::set('en', 'admin-');
        Language::setAdminRegister('');
        Cache::clear();
        @rmdir(Cache::folder());
        Cache::useSite(null);
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function createUser(string $username, int $level, string $lang = 'en', string $register = ''): array
    {
        $id = $this->db()->insert('users', [
            'username' => $username,
            'name' => ucfirst($username),
            'email' => $username . '@example.test',
            'password' => password_hash('secret123', PASSWORD_DEFAULT),
            'admin' => $level,
            'language' => $lang,
            'register' => $register,
        ]);

        return (array) $this->db()->one('SELECT * FROM {users} WHERE user_id = ?', [$id]);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $post
     * @param array<string, string> $server
     * @param array<string, mixed> $userRow
     */
    private function dispatch(array $query, array $userRow, string $method = 'GET', array $post = [], array $server = []): Response
    {
        if ($method === 'POST') {
            $post += ['_csrf' => 'test-csrf-token'];
        }
        $app = new App(
            ['db' => $this->dbConfig()],
            new Request($query, $post, $server + [
                'REQUEST_METHOD' => $method,
                'REQUEST_URI' => '/admin.php?' . http_build_query($query),
                'HTTP_HOST' => 'example.test',
                'SCRIPT_NAME' => '/admin.php',
            ]),
            null,
            $this->db(),
        );
        $app->request->setOrigin('https://example.test');
        (new ReflectionProperty($app->session, 'started'))->setValue($app->session, true);
        $_SESSION['_csrf'] = 'test-csrf-token';
        (new ReflectionProperty($app->auth(), 'user'))->setValue($app->auth(), $userRow);
        $app->settings()->get('site_name');

        return (new Kernel($app))->handle();
    }

    public function testEmptyInboxShowsCalmEmptyStateAndGermanRegisterWording(): void
    {
        $settings = new Settings($this->db());
        Extensions::save($settings, ['enquiries']);

        $enAdmin = $this->createUser('enq_en', Auth::ADMIN, 'en');
        $resEn = $this->dispatch(['module' => 'enquiries'], $enAdmin);
        $this->assertSame(200, $resEn->status);
        $this->assertStringContainsString('Nobody is waiting for you', $resEn->body);
        $this->assertStringContainsString('id="enquiry-panel"', $resEn->body);
        $this->assertStringContainsString('enquiries-tabs', $resEn->body);
        $this->assertStringNotContainsString('class="list-tabs"', $resEn->body, 'underline tabs only, no pill tab bar');

        $deDuAdmin = $this->createUser('enq_dedu', Auth::ADMIN, 'de', 'informal');
        $resDu = $this->dispatch(['module' => 'enquiries'], $deDuAdmin);
        $this->assertSame(200, $resDu->status);
        $this->assertStringContainsString('Niemand wartet auf dich', $resDu->body);

        $deSieAdmin = $this->createUser('enq_desie', Auth::ADMIN, 'de', 'formal');
        $resSie = $this->dispatch(['module' => 'enquiries'], $deSieAdmin);
        $this->assertSame(200, $resSie->status);
        $this->assertStringContainsString('Niemand wartet auf Sie', $resSie->body);
    }

    public function testAccessDeniedWithoutEnquiriesPermissionShowsSpecificMessage(): void
    {
        $settings = new Settings($this->db());
        Extensions::save($settings, ['enquiries', 'news']);

        $authorDu = $this->createUser('author_du', Auth::AUTHOR, 'de', 'informal');
        $res = $this->dispatch(['module' => 'enquiries'], $authorDu);
        $this->assertSame(403, $res->status);
        $this->assertStringContainsString('Du hast keinen Zugriff auf Anfragen.', $res->body);

        $authorSie = $this->createUser('author_sie', Auth::AUTHOR, 'de', 'formal');
        $resSie = $this->dispatch(['module' => 'enquiries'], $authorSie);
        $this->assertSame(403, $resSie->status);
        $this->assertStringContainsString('Sie haben keinen Zugriff auf Anfragen.', $resSie->body);

        $jsonRes = $this->dispatch(
            ['module' => 'enquiries', 'action' => 'panel', 'id' => '00000000-0000-4000-8000-000000000001'],
            $authorDu,
            'GET',
            [],
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertSame(403, $jsonRes->status);
        $this->assertSame('Du hast keinen Zugriff auf Anfragen.', json_decode($jsonRes->body, true)['error'] ?? null);
    }

    public function testListOrdersLongestWaitingFirstAndPanelIsReadOnlyWithTemplatesAndMailto(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        Extensions::save($settings, ['enquiries']);
        $settings->set('site_name', 'Studio Nordlicht');
        $settings->set('company_name', 'Studio Nordlicht');

        $admin = $this->createUser('enq_panel_admin', Auth::ADMIN, 'de', 'informal');
        $twoDaysAgo = date('Y-m-d H:i:s', time() - 2 * 86400 - 3600);
        $threeHoursAgo = date('Y-m-d H:i:s', time() - 3 * 3600 - 60);

        $newerId = $db->insert('enquiries', [
            'created_at' => $threeHoursAgo,
            'form' => 'Contact',
            'page' => '/contact',
            'topic' => 'Familienfotos im Frühling',
            'email' => 'jonas@example.test',
            'status' => 0,
            'category' => '',
            'data' => json_encode([['Name', 'Jonas Weber', 'name' => 'name'], ['Nachricht', 'Wir möchten im April Familienfotos machen.']]),
            'note' => '',
        ]);
        $olderId = $db->insert('enquiries', [
            'created_at' => $twoDaysAgo,
            'form' => 'Contact',
            'page' => '/contact',
            'topic' => 'Hochzeit am 12.06.2027',
            'email' => 'marie.schulz@example.test',
            'status' => 0,
            'category' => '',
            'data' => json_encode([
                ['Name', 'Marie Schulz', 'name' => 'name'],
                ['Nachricht', 'Hallo, wir heiraten am 12.06.2027 in Jena. Habt ihr an dem Tag noch Zeit?'],
            ]),
            'note' => '',
        ]);
        $olderPid = $db->publicId('enquiries', $olderId);

        SavedReplies::save($db, $settings, '', '', 'Termin ist frei', "Hallo {name},\n\nfür {topic} sind wir frei.\n\nViele Grüße\n{company}");

        // List orders Marie (2 days) BEFORE Jonas (3 hours), and renders no '·' inside the enquiries inbox container
        $listRes = $this->dispatch(['module' => 'enquiries'], $admin);
        $this->assertSame(200, $listRes->status);
        $this->assertStringContainsString('2 Anfragen warten auf dich', $listRes->body);
        $mariePos = strpos($listRes->body, 'Marie Schulz');
        $jonasPos = strpos($listRes->body, 'Jonas Weber');
        $this->assertIsInt($mariePos);
        $this->assertIsInt($jonasPos);
        $this->assertLessThan($jonasPos, $mariePos, 'oldest waiting enquiry appears first');
        $this->assertStringContainsString('seit 2 Tagen', $listRes->body);
        $this->assertStringContainsString('seit 3 Stunden', $listRes->body);
        $inboxStart = strpos($listRes->body, 'class="enquiries-inbox"');
        $panelEnd = strpos($listRes->body, 'id="enquiry-panel"');
        $this->assertIsInt($inboxStart);
        $this->assertIsInt($panelEnd);
        $this->assertStringNotContainsString('·', substr($listRes->body, $inboxStart, $panelEnd - $inboxStart), 'no middle dot separator in enquiries list');

        // Opening the panel is strictly read-only: status stays 0 until the human marks it
        $panelRes = $this->dispatch(
            ['module' => 'enquiries', 'action' => 'panel', 'id' => $olderPid],
            $admin,
            'GET',
            [],
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertSame(200, $panelRes->status);
        $payload = json_decode($panelRes->body, true);
        $this->assertSame('Marie Schulz', $payload['sender']);
        $this->assertSame('marie.schulz@example.test', $payload['email']);
        $this->assertSame(0, $payload['status']);
        $this->assertSame('0', (string) $db->value('SELECT status FROM {enquiries} WHERE enquiry_id = ?', [$olderId]), 'opening panel does not mutate status');
        $this->assertCount(1, $payload['templates']);
        $this->assertSame('Termin ist frei', $payload['templates'][0]['name']);
        $this->assertStringContainsString('Hallo Marie Schulz,', $payload['templates'][0]['body']);
        $this->assertStringContainsString('Hochzeit am 12.06.2027', $payload['templates'][0]['body']);
        $this->assertStringContainsString('Studio Nordlicht', $payload['templates'][0]['body']);
        $this->assertFalse($payload['mailto']['too_long']);

        // Saving a very long drafted reply via JSON triage does not change status, and panel marks mailto too_long
        $longReply = str_repeat("Viele Grüße aus Thüringen!\n", 75);
        $saveRes = $this->dispatch(
            ['module' => 'enquiries', 'action' => 'triage'],
            $admin,
            'POST',
            ['id' => $olderPid, 'suggested_reply' => $longReply, 'autosave' => '1'],
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertSame(200, $saveRes->status);
        $this->assertTrue(json_decode($saveRes->body, true)['ok'] ?? false);
        $this->assertSame('0', (string) $db->value('SELECT status FROM {enquiries} WHERE enquiry_id = ?', [$olderId]), 'saving draft does not change status');

        $panelLong = json_decode($this->dispatch(
            ['module' => 'enquiries', 'action' => 'panel', 'id' => $olderPid],
            $admin,
            'GET',
            [],
            ['HTTP_ACCEPT' => 'application/json'],
        )->body, true);
        $this->assertTrue($panelLong['mailto']['too_long']);
        $this->assertStringNotContainsString('body=', $panelLong['mailto']['href']);

        // Only explicit "Mark as answered" (status=2) updates status and decrements waiting count
        $markRes = $this->dispatch(
            ['module' => 'enquiries', 'action' => 'status'],
            $admin,
            'POST',
            ['enquiry_id' => $olderPid, 'status' => '2'],
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertSame(200, $markRes->status);
        $markJson = json_decode($markRes->body, true);
        $this->assertTrue($markJson['ok'] ?? false);
        $this->assertSame(2, $markJson['status']);
        $this->assertSame(1, $markJson['counts']['todo']);
        $this->assertSame(1, $markJson['counts']['resolved']);
        $this->assertSame('1 Anfrage wartet auf dich', $markJson['headline']);
        $this->assertSame('2', (string) $db->value('SELECT status FROM {enquiries} WHERE enquiry_id = ?', [$olderId]));

        // Sanity check: second enquiry is still untouched
        $this->assertSame('0', (string) $db->value('SELECT status FROM {enquiries} WHERE enquiry_id = ?', [$newerId]));
    }

    public function testEnquiriesScriptInitializesAfterSidePanelIsAvailable(): void
    {
        $settings = new Settings($this->db());
        Extensions::save($settings, ['enquiries']);

        $admin = $this->createUser('enq_script_order', Auth::ADMIN, 'en');
        $res = $this->dispatch(['module' => 'enquiries'], $admin);
        $this->assertSame(200, $res->status);

        $enquiriesPos = strpos($res->body, 'image/enquiries.js');
        $sidePanelPos = strpos($res->body, 'image/side-panel.js');
        $this->assertIsInt($enquiriesPos, 'enquiries.js is included on the enquiries list');
        $this->assertIsInt($sidePanelPos, 'side-panel.js is included in the admin layout');

        $js = (string) file_get_contents(TALEA_ROOT . '/image/enquiries.js');
        $loadsAfterSidePanel = $enquiriesPos > $sidePanelPos;
        $defersUntilDomReady = str_contains($js, "addEventListener('DOMContentLoaded'") || str_contains($js, 'addEventListener("DOMContentLoaded"');

        $this->assertTrue(
            $loadsAfterSidePanel || $defersUntilDomReady,
            'enquiries.js runs before side-panel.js in document order and must wait for DOMContentLoaded so window.TaleaSidePanel exists',
        );
    }

    public function testDetailViewOmitsMailtoLinkWhenAddressHasDelimiters(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        Extensions::save($settings, ['enquiries']);
        $admin = $this->createUser('enq_detail_mailto', Auth::ADMIN, 'en');

        $id = $db->insert('enquiries', [
            'created_at' => date('Y-m-d H:i:s'),
            'form' => 'Contact',
            'page' => '/contact',
            'topic' => 'Question',
            'email' => 'user?extra=1@example.test',
            'status' => 0,
            'category' => '',
            'data' => json_encode([['Email', 'user?extra=1@example.test', 'name' => 'email'], ['Message', 'Hello']]),
            'note' => '',
        ]);
        $pid = $db->publicId('enquiries', $id);

        $res = $this->dispatch(['module' => 'enquiries', 'action' => 'detail', 'id' => $pid], $admin);
        $this->assertSame(200, $res->status);
        $this->assertStringNotContainsString('href="mailto:', $res->body);
        $this->assertStringNotContainsString('data-mailto-open', $res->body);
    }

    public function testDetailViewLinksOnlyLocalPagePaths(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        Extensions::save($settings, ['enquiries']);
        $admin = $this->createUser('enq_detail_page_link', Auth::ADMIN, 'en');

        $externalId = $db->insert('enquiries', [
            'created_at' => date('Y-m-d H:i:s'),
            'form' => 'Contact',
            'page' => 'https://example.invalid/landing',
            'topic' => 'Spring offer',
            'email' => 'visitor@example.test',
            'status' => 0,
            'category' => '',
            'data' => json_encode([['Message', 'Details please']]),
            'note' => '',
        ]);
        $protoRelId = $db->insert('enquiries', [
            'created_at' => date('Y-m-d H:i:s'),
            'form' => 'Contact',
            'page' => '//example.invalid/landing',
            'topic' => 'Autumn offer',
            'email' => 'visitor2@example.test',
            'status' => 0,
            'category' => '',
            'data' => json_encode([['Message', 'More details']]),
            'note' => '',
        ]);
        $localId = $db->insert('enquiries', [
            'created_at' => date('Y-m-d H:i:s'),
            'form' => 'Contact',
            'page' => '/contact',
            'topic' => 'Direct question',
            'email' => 'visitor3@example.test',
            'status' => 0,
            'category' => '',
            'data' => json_encode([['Message', 'Hello']]),
            'note' => '',
        ]);

        $extRes = $this->dispatch(['module' => 'enquiries', 'action' => 'detail', 'id' => $db->publicId('enquiries', $externalId)], $admin);
        $this->assertSame(200, $extRes->status);
        $this->assertStringNotContainsString('href="https://example.invalid/landing"', $extRes->body);
        $this->assertStringContainsString('https://example.invalid/landing', $extRes->body);
        $this->assertStringContainsString('Spring offer', $extRes->body);

        $relRes = $this->dispatch(['module' => 'enquiries', 'action' => 'detail', 'id' => $db->publicId('enquiries', $protoRelId)], $admin);
        $this->assertSame(200, $relRes->status);
        $this->assertStringNotContainsString('href="//example.invalid/landing"', $relRes->body);

        $locRes = $this->dispatch(['module' => 'enquiries', 'action' => 'detail', 'id' => $db->publicId('enquiries', $localId)], $admin);
        $this->assertSame(200, $locRes->status);
        $this->assertStringContainsString('<a href="/contact" target="_blank" rel="noopener">/contact</a>', $locRes->body);
        $this->assertStringContainsString('<a href="/contact" target="_blank" rel="noopener">Direct question</a>', $locRes->body);
    }
}
