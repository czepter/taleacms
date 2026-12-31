<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use ReflectionProperty;
use Talea\Admin\Kernel as AdminKernel;
use Talea\Admin\Modules\Bookings as BookingsModule;
use Talea\Admin\Modules\Enquiries as EnquiriesModule;
use Talea\Core\Antispam;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Booking;
use Talea\Core\Extensions;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\Response;
use Talea\Core\Settings;
use Talea\Front\Booking as FrontBooking;
use Talea\Front\Cache;
use Talea\Front\Forms as FrontForms;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Behavioral integration tests for strict email validation across public forms (contact & booking)
 * and admin views (enquiry detail, enquiry panel, booking detail).
 */
#[Group('integration')]
final class EmailValidationFlowTest extends DatabaseTestCase
{
    private const string CACHE_SITE = 'email_validation_flow_';

    /** @var list<string> */
    private const array INVALID_CASES = [
        'alice&bob@example.test',
        'alice&amp;bob@example.test',
        'user%20name@example.test',
        'user@ex&ample.test',
        'user@ex&amp;ample.test',
        'user@ex%20ample.test',
        'a?b@x.de',
        'a,b@x.de',
        ' max@example.de',
        'max@example.de ',
        "max@example.de\n",
    ];

    /** @var array<string, string> email => expected encoded mailto path */
    private const array VALID_CASES = [
        'max.muster+tag@example.de' => 'max.muster%2Btag@example.de',
        "o'brien@example.test" => 'o%27brien@example.test',
        'info@müller.de' => 'info@m%C3%BCller.de',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::useSite(self::CACHE_SITE);
        Cache::clear();
        Language::set('en', 'admin-');
        Language::setAdminRegister('');
        $s = new Settings($this->db());
        $s->set('site_name', 'Studio Validation');
        $s->set('site_url', 'https://example.test');
        $s->set('site_language', 'en');
        $s->set('secret_key', str_repeat('e', 64));
        $s->set('booking_lead_hours', '0');
        $s->set('booking_horizon_days', '60');
        Extensions::save($s, ['enquiries', 'bookings']);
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
    private function createAdmin(): array
    {
        $db = $this->db();
        $id = $db->insert('users', [
            'username' => 'mail_val_admin',
            'name' => 'Mail Admin',
            'email' => 'admin@example.test',
            'password' => password_hash('secret123', PASSWORD_DEFAULT),
            'admin' => Auth::ADMIN,
            'language' => 'en',
        ]);

        return (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$id]);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $post
     * @param array<string, string> $extraServer
     */
    private function makeApp(array $query, array $post, ?array $user = null, array $extraServer = []): App
    {
        $server = $extraServer + [
            'REQUEST_METHOD' => $post !== [] ? 'POST' : 'GET',
            'REQUEST_URI' => ($user !== null ? '/admin.php?' : '/?') . http_build_query($query),
            'HTTP_HOST' => 'example.test',
            'REMOTE_ADDR' => '203.0.113.10',
            'SCRIPT_NAME' => $user !== null ? '/admin.php' : '/index.php',
        ];
        $app = new App(['db' => $this->dbConfig(), 'debug' => false], new Request($query, $post, $server), null, $this->db());
        $app->request->setOrigin('https://example.test');
        if ($user !== null) {
            (new ReflectionProperty($app->session, 'started'))->setValue($app->session, true);
            $_SESSION['_csrf'] = 'test-csrf-token';
            (new ReflectionProperty($app->auth(), 'user'))->setValue($app->auth(), $user);
        }

        return $app;
    }

    /**
     * @param array<string, mixed> $admin
     * @param array<string, string> $query
     * @param array<string, string> $extraServer
     */
    private function dispatchAdmin(string $module, string $action, array $admin, array $query = [], array $extraServer = []): Response
    {
        $app = $this->makeApp(['module' => $module, 'action' => $action] + $query, [], $admin, $extraServer);
        $kernel = new AdminKernel($app);

        return match ($module) {
            'bookings' => (new BookingsModule($kernel))->handle($action),
            default => (new EnquiriesModule($kernel))->handle($action),
        };
    }

    public function testEnquiryDetailAndPanelOmitMailtoForStoredInvalidAddressesAndRenderValidLinks(): void
    {
        $db = $this->db();
        $admin = $this->createAdmin();

        foreach (self::INVALID_CASES as $i => $invalid) {
            $id = $db->insert('enquiries', [
                'created_at' => date('Y-m-d H:i:s'),
                'form' => 'Contact',
                'page' => '/contact',
                'topic' => 'Stored invalid #' . $i,
                'email' => $invalid,
                'status' => 0,
                'category' => '',
                'data' => json_encode([
                    ['Name', 'Visitor ' . $i, 'name' => 'name'],
                    ['Email', $invalid, 'name' => 'email'],
                    ['Message', 'Please get back to me.'],
                ]),
                'note' => '',
            ]);
            $pid = $db->publicId('enquiries', $id);
            $label = json_encode($invalid, JSON_UNESCAPED_UNICODE);

            // Enquiry detail view: no mailto link, stored text stays visible and escaped
            $detail = $this->dispatchAdmin('enquiries', 'detail', $admin, ['id' => $pid]);
            $this->assertSame(200, $detail->status, 'detail 200 for ' . $label);
            $this->assertStringNotContainsString('href="mailto:', $detail->body, 'detail omits mailto for ' . $label);
            $this->assertStringNotContainsString('data-mailto-open', $detail->body, 'detail omits open-in-email button for ' . $label);
            $this->assertStringContainsString(e($invalid), $detail->body, 'detail shows escaped text for ' . $label);

            // Enquiry panel JSON: empty mailto href, raw stored email retained for display
            $panel = $this->dispatchAdmin('enquiries', 'panel', $admin, ['id' => $pid], ['HTTP_ACCEPT' => 'application/json']);
            $this->assertSame(200, $panel->status, 'panel 200 for ' . $label);
            $json = json_decode($panel->body, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('', $json['mailto']['href'], 'panel omits mailto href for ' . $label);
            $this->assertSame($invalid, $json['email'], 'panel keeps stored email text for ' . $label);
        }

        foreach (self::VALID_CASES as $valid => $expectedPath) {
            $id = $db->insert('enquiries', [
                'created_at' => date('Y-m-d H:i:s'),
                'form' => 'Contact',
                'page' => '/contact',
                'topic' => 'Stored valid',
                'email' => $valid,
                'status' => 0,
                'category' => '',
                'data' => json_encode([
                    ['Name', 'Valid Visitor', 'name' => 'name'],
                    ['Email', $valid, 'name' => 'email'],
                    ['Message', 'Looking forward to hearing from you.'],
                ]),
                'note' => '',
            ]);
            $pid = $db->publicId('enquiries', $id);
            $label = json_encode($valid, JSON_UNESCAPED_UNICODE);

            $detail = $this->dispatchAdmin('enquiries', 'detail', $admin, ['id' => $pid]);
            $this->assertSame(200, $detail->status, 'detail 200 for ' . $label);
            $this->assertStringContainsString('href="mailto:' . $expectedPath . '?subject=', $detail->body, 'detail renders mailto for ' . $label);

            $panel = $this->dispatchAdmin('enquiries', 'panel', $admin, ['id' => $pid], ['HTTP_ACCEPT' => 'application/json']);
            $json = json_decode($panel->body, true, 512, JSON_THROW_ON_ERROR);
            $this->assertStringStartsWith('mailto:' . $expectedPath . '?subject=', $json['mailto']['href'], 'panel renders mailto for ' . $label);
        }
    }

    public function testBookingDetailViewOmitsMailtoForStoredInvalidAddressesAndShowsEscapedText(): void
    {
        $db = $this->db();
        $admin = $this->createAdmin();
        $app = $this->makeApp([], [], $admin);

        $service = Booking::saveService($app, ['name' => 'Consultation', 'duration_min' => 30, 'active' => true]);
        $this->assertIsArray($service);
        $staff = Booking::saveStaff($app, [
            'name' => 'Alex',
            'email' => 'alex@example.test',
            'services' => [(int) $service['id']],
            'hours' => [1 => '09:00-17:00', 2 => '09:00-17:00', 3 => '09:00-17:00', 4 => '09:00-17:00', 5 => '09:00-17:00'],
        ]);
        $this->assertIsArray($staff);

        foreach (self::INVALID_CASES as $i => $invalid) {
            $id = $db->insert('bookings', [
                'service_id' => (int) $service['id'],
                'staff_id' => (int) $staff['id'],
                'starts_at' => '2030-06-10 ' . sprintf('%02d:00:00', 9 + $i),
                'ends_at' => '2030-06-10 ' . sprintf('%02d:30:00', 9 + $i),
                'status' => 'confirmed',
                'name' => 'Guest ' . $i,
                'email' => $invalid,
                'phone' => '',
                'note' => '',
                'source' => '/book',
                'language' => 'en',
                'token_hash' => hash('sha256', bin2hex(random_bytes(16))),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $pid = $db->publicId('bookings', $id);
            $label = json_encode($invalid, JSON_UNESCAPED_UNICODE);

            $res = $this->dispatchAdmin('bookings', 'detail', $admin, ['id' => $pid]);
            $this->assertSame(200, $res->status, 'booking detail 200 for ' . $label);
            $this->assertStringNotContainsString('href="mailto:', $res->body, 'booking detail omits mailto for ' . $label);
            $this->assertStringContainsString(e($invalid), $res->body, 'booking detail keeps escaped text for ' . $label);
        }

        $offset = 0;
        foreach (self::VALID_CASES as $valid => $expectedPath) {
            $id = $db->insert('bookings', [
                'service_id' => (int) $service['id'],
                'staff_id' => (int) $staff['id'],
                'starts_at' => '2030-06-11 ' . sprintf('%02d:00:00', 9 + $offset),
                'ends_at' => '2030-06-11 ' . sprintf('%02d:30:00', 9 + $offset),
                'status' => 'confirmed',
                'name' => 'Valid Guest ' . $offset,
                'email' => $valid,
                'phone' => '',
                'note' => '',
                'source' => '/book',
                'language' => 'en',
                'token_hash' => hash('sha256', bin2hex(random_bytes(16))),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $offset++;
            $pid = $db->publicId('bookings', $id);
            $label = json_encode($valid, JSON_UNESCAPED_UNICODE);

            $res = $this->dispatchAdmin('bookings', 'detail', $admin, ['id' => $pid]);
            $this->assertSame(200, $res->status, 'booking detail 200 for ' . $label);
            $this->assertStringContainsString('<a href="mailto:' . $expectedPath . '">' . e($valid) . '</a>', $res->body, 'booking detail renders mailto for ' . $label);
        }
    }

    public function testPublicContactFormRejectsInvalidEmailsAndAcceptsValidAllowlistEmails(): void
    {
        $db = $this->db();
        $build = [
            'v' => 1,
            'children' => [[
                'id' => 'sec1',
                'type' => 'section',
                'children' => [[
                    'id' => 'frm1',
                    'type' => 'form',
                    'content' => [
                        'name' => 'Contact',
                        'recipient' => '',
                        'fields' => [
                            ['key' => 'kmail', 'label' => 'Email', 'type' => 'email', 'required' => true],
                            ['key' => 'kmsg', 'label' => 'Message', 'type' => 'textarea', 'required' => true],
                        ],
                    ],
                ]],
            ]],
        ];
        $pageId = $db->insert('pages', [
            'slug' => 'contact-val',
            'title' => 'Contact',
            'text' => '',
            'visible' => 1,
            'build' => json_encode($build, JSON_UNESCAPED_UNICODE),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $pagePid = $db->publicId('pages', $pageId);
        $source = 'page:' . $pagePid;

        $antispam = new Antispam($db, new Settings($db));
        $signedTime = (string) (time() - 10);
        $signature = hash_hmac('sha256', 'form|' . $source . '|frm1|' . $signedTime, $antispam->key());

        $submit = function (string $email, int $seq) use ($source, $signedTime, $signature): Response {
            $post = [
                'source' => $source,
                'element' => 'frm1',
                'back' => '/contact-val',
                'as_time' => $signedTime,
                'as_signature' => $signature,
                'website' => '',
                'kmail' => $email,
                'kmsg' => 'Enquiry message #' . $seq,
            ];
            $app = $this->makeApp([], $post, null, ['REMOTE_ADDR' => '203.0.113.' . (20 + $seq)]);

            return (new FrontForms($app))->process();
        };

        $seq = 0;
        foreach (self::INVALID_CASES as $invalid) {
            if (trim($invalid) !== $invalid) {
                continue; // spaces around an input are removed, so these are valid ones (below)
            }
            $seq++;
            $res = $submit($invalid, $seq);
            $location = (string) ($res->headers['Location'] ?? '');
            $label = json_encode($invalid, JSON_UNESCAPED_UNICODE);
            $this->assertSame(303, $res->status, 'contact form redirects for ' . $label);
            $this->assertStringContainsString('result=field&field=0', $location, 'contact form rejects ' . $label . ' with existing field error (got ' . $location . ')');
        }
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {enquiries}'), 'no enquiry stored for invalid addresses');

        $this->assertStringContainsString('result=ok', (string) ($submit(" \tedge@example.de \r\n", ++$seq)->headers['Location'] ?? ''), 'contact form trims the address');
        $this->assertSame('edge@example.de', $db->value('SELECT email FROM {enquiries} WHERE email LIKE ?', ['%edge@%']));

        foreach (array_keys(self::VALID_CASES) as $valid) {
            $seq++;
            $res = $submit($valid, $seq);
            $location = (string) ($res->headers['Location'] ?? '');
            $label = json_encode($valid, JSON_UNESCAPED_UNICODE);
            $this->assertSame(303, $res->status, 'contact form redirects for ' . $label);
            $this->assertStringContainsString('result=ok', $location, 'contact form accepts ' . $label . ' (got ' . $location . ')');
            $stored = $db->value('SELECT email FROM {enquiries} WHERE email = ?', [$valid]);
            $this->assertSame($valid, $stored, 'contact form stores valid address ' . $label);
        }
    }

    public function testPublicBookingFormRejectsInvalidEmailsAndAcceptsValidAllowlistEmails(): void
    {
        $db = $this->db();
        if ($db->pdo()->inTransaction()) {
            $db->pdo()->rollBack();
        }
        $s = new Settings($db);
        $s->set('site_name', 'Studio Validation');
        $s->set('site_url', 'https://example.test');
        $s->set('site_language', 'en');
        $s->set('secret_key', str_repeat('e', 64));
        $s->set('booking_lead_hours', '0');
        $s->set('booking_horizon_days', '60');
        Extensions::save($s, ['enquiries', 'bookings']);

        $serviceId = 0;
        $staffId = 0;
        $pageId = 0;
        try {
            $setupApp = $this->makeApp([], []);
            $service = Booking::saveService($setupApp, ['name' => 'Session', 'duration_min' => 30, 'active' => true]);
            $this->assertIsArray($service);
            $serviceId = (int) $service['id'];
            $staff = Booking::saveStaff($setupApp, [
                'name' => 'Sam',
                'email' => 'sam@example.test',
                'services' => [$serviceId],
                'hours' => [1 => '09:00-17:00', 2 => '09:00-17:00', 3 => '09:00-17:00', 4 => '09:00-17:00', 5 => '09:00-17:00', 6 => '09:00-17:00', 7 => '09:00-17:00'],
            ]);
            $this->assertIsArray($staff);
            $staffId = (int) $staff['id'];

            $servicePid = $db->publicId('booking_services', $serviceId);
            $staffPid = $db->publicId('booking_staff', $staffId);
            $build = [
                'v' => 1,
                'children' => [[
                    'id' => 'sec1',
                    'type' => 'section',
                    'children' => [[
                        'id' => 'bk1',
                        'type' => 'booking',
                        'content' => [
                            'service' => $servicePid,
                            'staff' => $staffPid,
                        ],
                    ]],
                ]],
            ];
            $pageId = $db->insert('pages', [
                'slug' => 'book-val',
                'title' => 'Book',
                'text' => '',
                'visible' => 1,
                'build' => json_encode($build, JSON_UNESCAPED_UNICODE),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            $pagePid = $db->publicId('pages', $pageId);
            $source = 'page:' . $pagePid;

            $antispam = new Antispam($db, new Settings($db));
            $signedTime = (string) (time() - 10);
            $signature = hash_hmac('sha256', 'booking|' . $source . '|bk1|' . $signedTime, $antispam->key());
            $day = (new \DateTimeImmutable('+3 days'))->format('Y-m-d');

            $submit = function (string $email, int $seq, string $slot) use ($source, $signedTime, $signature, $servicePid, $staffPid): Response {
                $post = [
                    'source' => $source,
                    'element' => 'bk1',
                    'back' => '/book-val',
                    'as_time' => $signedTime,
                    'as_signature' => $signature,
                    'website' => '',
                    'consent' => '1',
                    'service' => $servicePid,
                    'staff' => $staffPid,
                    'slot' => $slot,
                    'name' => 'Visitor ' . $seq,
                    'email' => $email,
                    'phone' => '',
                    'note' => '',
                ];
                $app = $this->makeApp([], $post, null, ['REMOTE_ADDR' => '203.0.113.' . (60 + $seq)]);

                return (new FrontBooking($app))->process();
            };

            $seq = 0;
            foreach (self::INVALID_CASES as $invalid) {
                if (trim($invalid) !== $invalid) {
                    continue; // spaces around an input are removed, so these are valid ones (below)
                }
                $seq++;
                $res = $submit($invalid, $seq, $day . ' 09:00');
                $location = (string) ($res->headers['Location'] ?? '');
                $label = json_encode($invalid, JSON_UNESCAPED_UNICODE);
                $this->assertSame(303, $res->status, 'booking form redirects for ' . $label);
                $this->assertStringContainsString('result=email', $location, 'booking form rejects ' . $label . ' with existing email error (got ' . $location . ')');
            }
            $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {bookings} WHERE service_id = ?', [$serviceId]), 'no booking stored for invalid addresses');

            $slotHour = 10;
            foreach (array_keys(self::VALID_CASES) as $valid) {
                $seq++;
                $res = $submit($valid, $seq, $day . ' ' . sprintf('%02d:00', $slotHour));
                $slotHour++;
                $location = (string) ($res->headers['Location'] ?? '');
                $label = json_encode($valid, JSON_UNESCAPED_UNICODE);
                $this->assertSame(303, $res->status, 'booking form redirects for ' . $label);
                $this->assertMatchesRegularExpression('/result=(ok|pending)/', $location, 'booking form accepts ' . $label . ' (got ' . $location . ')');
                $stored = $db->value('SELECT email FROM {bookings} WHERE service_id = ? AND email = ?', [$serviceId, $valid]);
                $this->assertSame($valid, $stored, 'booking form stores valid address ' . $label);
            }

            $res = $submit(" \tedge@example.de \r\n", ++$seq, $day . ' 15:00');
            $this->assertMatchesRegularExpression('/result=(ok|pending)/', (string) ($res->headers['Location'] ?? ''), 'booking form trims the address');
            $this->assertSame('edge@example.de', $db->value('SELECT email FROM {bookings} WHERE service_id = ? AND email LIKE ?', [$serviceId, '%edge@%']));
        } finally {
            if ($db->pdo()->inTransaction()) {
                $db->pdo()->rollBack();
            }
            if ($staffId > 0) {
                $db->run('DELETE FROM {bookings} WHERE staff_id = ?', [$staffId]);
                $db->run('DELETE FROM {booking_staff} WHERE id = ?', [$staffId]);
            }
            if ($serviceId > 0) {
                $db->run('DELETE FROM {booking_services} WHERE id = ?', [$serviceId]);
            }
            if ($pageId > 0) {
                $db->run('DELETE FROM {pages} WHERE page_id = ?', [$pageId]);
            }
            $db->run("DELETE FROM {ip_checks} WHERE type = 'booking'");
            $db->run('DELETE FROM {mail}');
            $db->run("DELETE FROM {events} WHERE type = 'booking.created'");
        }
    }

    public function testOriginLinksRespectLocalPathCheckAndSubfolderBasePath(): void
    {
        $db = $this->db();
        $admin = $this->createAdmin();
        $subServer = [
            'SCRIPT_NAME' => '/sub/admin.php',
            'REQUEST_URI' => '/sub/admin.php?module=enquiries&action=detail',
        ];

        // 1. Enquiry detail on subfolder install (/sub): unprefixed stored path gets /sub prefix; prefixed path is not doubled; non-local is plain text
        $enqUnprefixed = $db->insert('enquiries', [
            'created_at' => date('Y-m-d H:i:s'),
            'form' => 'Contact',
            'page' => '/contact',
            'topic' => 'Migrated enquiry',
            'email' => 'max.muster+tag@example.de',
            'status' => 0,
            'category' => '',
            'data' => json_encode([['Message', 'Hello from subfolder']]),
            'note' => '',
        ]);
        $enqPrefixed = $db->insert('enquiries', [
            'created_at' => date('Y-m-d H:i:s'),
            'form' => 'Contact',
            'page' => '/sub/contact',
            'topic' => 'Current enquiry',
            'email' => 'max.muster+tag@example.de',
            'status' => 0,
            'category' => '',
            'data' => json_encode([['Message', 'Hello already prefixed']]),
            'note' => '',
        ]);

        $resUnprefixed = $this->dispatchAdmin('enquiries', 'detail', $admin, ['id' => $db->publicId('enquiries', $enqUnprefixed)], $subServer);
        $this->assertSame(200, $resUnprefixed->status);
        $this->assertStringContainsString('<a href="/sub/contact" target="_blank" rel="noopener">/contact</a>', $resUnprefixed->body);
        $this->assertStringContainsString('<a href="/sub/contact" target="_blank" rel="noopener">Migrated enquiry</a>', $resUnprefixed->body);
        $this->assertStringNotContainsString('href="/contact"', $resUnprefixed->body);

        $resPrefixed = $this->dispatchAdmin('enquiries', 'detail', $admin, ['id' => $db->publicId('enquiries', $enqPrefixed)], $subServer);
        $this->assertSame(200, $resPrefixed->status);
        $this->assertStringContainsString('<a href="/sub/contact" target="_blank" rel="noopener">/sub/contact</a>', $resPrefixed->body);
        $this->assertStringNotContainsString('/sub/sub/contact', $resPrefixed->body);

        // 2. Booking detail: rejects non-local source URLs and prefixes local paths on subfolder installs
        $setupApp = $this->makeApp([], [], $admin);
        $service = Booking::saveService($setupApp, ['name' => 'Origin Check', 'duration_min' => 30, 'active' => true]);
        $this->assertIsArray($service);
        $staff = Booking::saveStaff($setupApp, [
            'name' => 'Robin',
            'email' => 'robin@example.test',
            'services' => [(int) $service['id']],
            'hours' => [1 => '09:00-17:00'],
        ]);
        $this->assertIsArray($staff);

        $insertBooking = fn (string $source, int $hour): string => $db->publicId('bookings', $db->insert('bookings', [
            'service_id' => (int) $service['id'],
            'staff_id' => (int) $staff['id'],
            'starts_at' => '2030-07-01 ' . sprintf('%02d:00:00', $hour),
            'ends_at' => '2030-07-01 ' . sprintf('%02d:30:00', $hour),
            'status' => 'confirmed',
            'name' => 'Origin Guest',
            'email' => 'max.muster+tag@example.de',
            'phone' => '',
            'note' => '',
            'source' => $source,
            'language' => 'en',
            'token_hash' => hash('sha256', bin2hex(random_bytes(16))),
            'created_at' => date('Y-m-d H:i:s'),
        ]));

        foreach (['https://example.invalid/book', '//example.invalid/book', 'javascript:alert(1)'] as $idx => $badSource) {
            $pid = $insertBooking($badSource, 9 + $idx);
            $res = $this->dispatchAdmin('bookings', 'detail', $admin, ['id' => $pid]);
            $this->assertSame(200, $res->status);
            $this->assertStringNotContainsString('href="' . e($badSource) . '"', $res->body, 'booking detail does not link non-local source ' . $badSource);
            $this->assertStringContainsString(e($badSource), $res->body, 'booking detail keeps non-local source as escaped text');
        }

        $subBookServer = [
            'SCRIPT_NAME' => '/sub/admin.php',
            'REQUEST_URI' => '/sub/admin.php?module=bookings&action=detail',
        ];
        $pidLocal = $insertBooking('/book', 13);
        $resLocal = $this->dispatchAdmin('bookings', 'detail', $admin, ['id' => $pidLocal], $subBookServer);
        $this->assertSame(200, $resLocal->status);
        $this->assertStringContainsString('<a href="/sub/book" target="_blank" rel="noopener">/book</a>', $resLocal->body);
        $this->assertStringNotContainsString('href="/book"', $resLocal->body);

        $pidAlreadyPrefixed = $insertBooking('/sub/book', 14);
        $resAlreadyPrefixed = $this->dispatchAdmin('bookings', 'detail', $admin, ['id' => $pidAlreadyPrefixed], $subBookServer);
        $this->assertSame(200, $resAlreadyPrefixed->status);
        $this->assertStringContainsString('<a href="/sub/book" target="_blank" rel="noopener">/sub/book</a>', $resAlreadyPrefixed->body);
        $this->assertStringNotContainsString('/sub/sub/book', $resAlreadyPrefixed->body);
    }
}
