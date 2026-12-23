<?php

declare(strict_types=1);

namespace Talea\Tests\Site\CollectionsA;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/** TALEA-118: the store locator in language versions finds the Leaflet folder (files never carry the language prefix). */
#[Group('site')]
final class LocatorLanguagesTest extends SiteTestCase
{
    use CollectionsHelpers;

    public function testEveryLanguageVersionLoadsLeafletFromTheSharedFolder(): void
    {
        $this->site()->setting('additional_languages', 'de,pt-br');
        $this->mcpText('create_collection', ['name' => 'Branches', 'preset' => 'branches']);
        $original = null;
        foreach (['', 'de', 'pt-br'] as $language) {
            $this->mcpText('save_collection_item', ['collection' => 'branches', 'name' => 'Brno', 'slug' => 'brno', 'language' => $language, 'values' => ['address' => 'Main Street 1, Brno', 'location' => '49.1951, 16.6068'], 'visible' => true]);
            $this->mcpText('create_page', ['title' => 'Find us', 'slug' => 'find-us', 'language' => $language, 'visible' => true] + ($original === null ? [] : ['translation_of' => $original]));
            $id = $this->site()->publicId('pages', (int) $this->sq("SELECT page_id FROM tl_pages WHERE slug = 'find-us' AND language = ?", [$language]));
            $original ??= $id;
            $this->mcpText('save_build', ['id' => $id, 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [['type' => 'store_locator']]]]]]);
        }

        foreach (['/find-us', '/de/find-us', '/pt-br/find-us'] as $address) {
            $page = $this->visitor()->get($address);
            $this->assertSame(200, $page->status, $address);
            $this->assertSame(1, preg_match('#data-leaflet="([^"]*)"#', $page->body, $m), "$address carries the store locator");
            $this->assertSame('/image/vendor/leaflet/', $m[1], "$address: the folder has no language prefix");
            // as the script does: the folder + the file name, an absolute path on the same host
            $this->assertPage($m[1] . 'leaflet.js', 200, 'Leaflet 1.9.4', message: "$address: leaflet.js is there");
            $this->assertPage($m[1] . 'leaflet.css', 200, 'leaflet-marker-icon', message: "$address: leaflet.css is there");
        }
    }
}
