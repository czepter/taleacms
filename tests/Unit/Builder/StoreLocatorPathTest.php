<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Builder\Context;
use Talea\Builder\Elements\StoreLocator;
use Talea\Core\App;
use Talea\Core\Request;

/** TALEA-118: in a subfolder installation and a language version, the Leaflet folder keeps the base path and takes no language prefix. */
final class StoreLocatorPathTest extends TestCase
{
    public function testLeafletFolderHasNoLanguagePrefix(): void
    {
        $app = new App(['db' => ['driver' => 'sqlite', 'name' => ':memory:']], new Request([], [], ['SCRIPT_NAME' => '/sub/index.php', 'REQUEST_URI' => '/sub/de/find-us']));
        $app->languagePrefix = 'de';
        // just what the element reads: one Branches collection with one item
        $pdo = $app->db()->pdo();
        $pdo->exec('CREATE TABLE tl_collections (collection_id INTEGER, slug TEXT, preset TEXT, detail INTEGER, fields TEXT)');
        $pdo->exec('CREATE TABLE tl_collection_items (item_id INTEGER, collection_id INTEGER, name TEXT, slug TEXT, language TEXT, visible BOOLEAN, sort_order INTEGER, data TEXT, created_at TEXT)');
        $pdo->exec('CREATE TABLE tl_content_groups (content_type TEXT, content_id INTEGER)');
        $pdo->exec("INSERT INTO tl_collections VALUES (1, 'branches', 'branches', 0, '[]')");
        $pdo->exec("INSERT INTO tl_collection_items VALUES (1, 1, 'Brno', 'brno', '', 1, 0, '{}', '2026-01-01 00:00:00')");

        $content = ['collection' => '', 'location_field' => 'location', 'search_box' => true, 'nearest' => true, 'show_map' => true];
        $html = StoreLocator::render(['id' => 'x', 'tag' => 'div', 'content' => $content], '', '', new Context($app));

        $this->assertSame(1, preg_match('#data-leaflet="([^"]*)"#', $html, $m), $html);
        $this->assertSame('/sub/image/vendor/leaflet/', $m[1]);
    }
}
