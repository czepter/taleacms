<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use Talea\Core\App;
use Talea\Core\Audit;
use Talea\Core\Documents;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * TALEA-233: document expiry (Documents::latest) and audit validity windows must follow the site's PHP
 * calendar date rather than the database session's CURRENT_DATE, so expired documents return 404 even when
 * the database session clock lags behind the site's time zone (e.g. around midnight UTC vs CET/CEST).
 */
final class DocumentsExpiryTimezoneTest extends DatabaseTestCase
{
    private string $savedTz = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedTz = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        if ($this->savedTz !== '') {
            date_default_timezone_set($this->savedTz);
        }
        parent::tearDown();
    }

    private function makeApp(): App
    {
        $request = new Request([], [], ['HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/documents/price-list/latest']);
        $app = (new \ReflectionClass(App::class))->newInstanceWithoutConstructor();
        $ref = new \ReflectionClass(App::class);
        $ref->getProperty('config')->setValue($app, ['db' => ['prefix' => 'tl_']]);
        $ref->getProperty('request')->setValue($app, $request);
        $ref->getProperty('db')->setValue($app, $this->db());
        $ref->getProperty('settings')->setValue($app, new Settings($this->db()));

        return $app;
    }

    public function testExpiredDocumentIsUnavailableWhenDatabaseCurrentDateLagsBehindSiteTimezone(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        $settings->set('site_url', 'https://example.test');
        $settings->set('site_language', 'en');
        Language::setSite($settings, 'en');

        // Put PHP in UTC+14 and DB session in UTC-11 (25 hours apart): PHP's "yesterday" is guaranteed to be
        // >= DB's CURRENT_DATE at every hour of the day, reproducing the 23:00-24:00 UTC midnight skew deterministically.
        date_default_timezone_set('Pacific/Kiritimati');
        if ($db->dialect()->name() !== 'sqlite') {
            $db->dialect()->setTimeZone($db->pdo(), '-11:00');
        }
        $siteToday = date('Y-m-d');
        $siteYesterday = date('Y-m-d', strtotime('-1 day'));

        $fields = json_encode([['key' => 'file', 'type' => 'file', 'name' => 'File']], JSON_UNESCAPED_UNICODE);
        $collectionId = $db->insert('collections', [
            'public_id' => '23300000-1111-4222-8333-444444444441',
            'name' => 'Documents',
            'slug' => 'documents',
            'preset' => Documents::PRESET,
            'detail' => 1,
            'fields' => $fields,
            'build' => '{}',
        ]);
        $data = json_encode(['file' => '/media/price-list.pdf'], JSON_UNESCAPED_UNICODE);
        $itemId = $db->insert('collection_items', [
            'public_id' => '23300000-1111-4222-8333-444444444442',
            'collection_id' => $collectionId,
            'name' => 'Price list',
            'slug' => 'price-list',
            'language' => '',
            'data' => $data,
            'visible' => 1,
            'valid_until' => $siteYesterday,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $app = $this->makeApp();
        $this->assertNull(
            Documents::latest($app, 'documents', 'price-list'),
            'expired document (valid_until = site yesterday) must return 404 even when DB CURRENT_DATE lags behind site timezone',
        );

        // Moving valid_until to site today must make the document available again and list it in the audit expiring window
        $db->update('collection_items', ['valid_until' => $siteToday], ['item_id' => $itemId]);
        $response = Documents::latest($app, 'documents', 'price-list');
        $this->assertNotNull($response);
        $this->assertSame(302, $response->status);
        $documentFindings = static fn (): array => array_values(array_filter(
            (new Audit($app))->run(),
            static fn (array $finding): bool => ($finding['kind'] ?? '') === 'document',
        ));
        $this->assertCount(1, $documentFindings(), 'document expiring today in site timezone must appear in audit findings');

        // Audit expiring-document window must also follow site today (yesterday = already expired, not in upcoming window)
        $db->update('collection_items', ['valid_until' => $siteYesterday], ['item_id' => $itemId]);
        $this->assertCount(0, $documentFindings(), 'expired document is not listed as expiring today when DB CURRENT_DATE lags');
    }
}
