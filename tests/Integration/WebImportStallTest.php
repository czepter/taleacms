<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\ImageDownloader;
use Talea\Core\Settings;
use Talea\Core\WebImport;
use Talea\Core\WebImportStalls;
use Talea\Tests\Support\DatabaseTestCase;
use Talea\Tests\Support\LocalOldSite;

/** One page cannot stall the website import: a page that stops the host twice without getting anywhere is skipped and named. */
#[CoversClass(WebImportStalls::class)]
#[CoversClass(WebImport::class)]
final class WebImportStallTest extends DatabaseTestCase
{
    private LocalOldSite $old;

    protected function setUp(): void
    {
        parent::setUp();
        $this->old = new LocalOldSite();
        $this->old->start();
        $this->db()->insert('settings', ['name' => 'extensions', 'value' => 'redirects']);
    }

    protected function tearDown(): void
    {
        foreach ($this->db()->all('SELECT image_path FROM {media}') as $row) {
            \Talea\Core\Files::delete((string) $row['image_path']);
            \Talea\Core\Images::delete((string) $row['image_path']);
        }
        $this->old->stop();
        parent::tearDown();
    }

    private function page(string $title, string $body = ''): string
    {
        return '<html><head><title>' . $title . ' | Acme</title></head><body><main><h1>' . $title . '</h1><p>' . str_repeat('We have been here for thirty years and know the coast. ', 3) . '</p>' . $body . '</main></body></html>';
    }

    /** @return array<string, mixed> an import ready to run over the given old addresses (files of the old site, query allowed) */
    private function state(string ...$paths): array
    {
        $state = WebImport::newState($this->old->origin, ['images' => true, 'redirects' => false, 'news' => false]);
        foreach ($paths as $path) {
            $state['urls'][$this->old->origin . $path] = 1;
        }
        WebImport::confirm($state, null);

        return $state;
    }

    private function author(): int
    {
        $row = $this->db()->value("SELECT user_id FROM {users} WHERE username = 'importer'");

        return $row !== null ? (int) $row : $this->db()->insert('users', ['username' => 'importer', 'password' => 'x', 'name' => 'Importer', 'email' => 'importer@example.test', 'admin' => 2, 'language' => '', 'confirmed_at' => date('Y-m-d H:i:s')]);
    }

    private function importer(?float $seconds = null, float $grace = 0.0): WebImport
    {
        $import = new WebImport($this->db(), new Settings($this->db()), $this->author(), new ImageDownloader($this->old->origin, true));

        return $seconds === null ? $import : $import->withTime($seconds, $grace);
    }

    /** What a step killed by the host leaves behind: the marker of the page it was working on. */
    private function stopTheHost(array &$state, string $path): void
    {
        $state['working'] = ['url' => $this->old->origin . $path, 'marks' => WebImportStalls::progress($this->db(), $state)];
    }

    public function testAPageThatStoppedTheHostTwiceWithoutProgressIsSkippedAndNamed(): void
    {
        $state = $this->state('/stuck.html', '/last.html');
        $this->old->put('last.html', $this->page('Last'));
        $url = $this->old->origin . '/stuck.html';

        // the host kills the step on /stuck.html twice: nothing was downloaded in between
        $this->stopTheHost($state, '/stuck.html');
        $this->importer(0.0)->step($state);
        $this->assertSame([0, [$url => 1], 0], [$state['position'], $state['stalls'], $state['result']['stalled']], 'the first stop is counted, the page gets another try');
        $this->stopTheHost($state, '/stuck.html');
        $this->importer(0.0)->step($state);
        $this->assertSame([1, [], 1, [['path' => '/stuck.html']]], [$state['position'], $state['stalls'], $state['result']['stalled'], $state['stalled']], 'the second stop skips the page and names it');

        $this->importer()->step($state);
        $this->assertSame('done', $state['phase']);
        $this->assertSame(['last'], array_column($this->db()->all('SELECT slug FROM {pages}'), 'slug'), 'the rest of the site came in');
        $this->assertNull($state['working'], 'a finished step leaves no marker');
    }

    public function testAStopThatFollowsProgressIsNotCounted(): void
    {
        $state = $this->state('/heavy.html');
        $this->stopTheHost($state, '/heavy.html');
        // the page downloaded an image before the host stopped it: its mapping is there now
        $this->db()->insert('import_map', ['source' => 'web:' . $state['domain'], 'type' => 'image', 'source_id' => sha1('x'), 'local_id' => 0]);
        $this->importer(0.0)->step($state);
        $this->assertSame([[], 0, 0], [$state['stalls'], $state['position'], $state['result']['stalled']], 'a heavy page that keeps downloading is finished in the next steps');
    }

    public function testThePageIsWrittenDownBeforeItIsTouched(): void
    {
        $state = $this->state('/one.html');
        $this->old->put('one.html', $this->page('One'));
        $this->importer()->step($state);
        $this->assertNull($state['working']);
        // nobody saved the state after the step: the file holds what the step itself wrote while it worked – the page it was on
        $this->assertSame($this->old->origin . '/one.html', WebImport::load((string) $state['id'])['working']['url'] ?? null);
        WebImport::delete((string) $state['id']);
    }

    public function testAPausedPageWithoutProgressIsCountedAndSkippedAfterTheSecondTime(): void
    {
        $state = $this->state('/slow.html?sleep=300', '/after.html');
        $this->old->put('slow.html', $this->page('Slow', '<img src="/img/a.png" alt="">'));
        $this->old->put('after.html', $this->page('After'));
        // the old host needs 300 ms for the page: the step's 100 ms are gone before the first image could be fetched
        $this->importer(0.1)->step($state);
        $this->assertSame([0, 1], [$state['position'], $state['stalls'][$this->old->origin . '/slow.html?sleep=300'] ?? null], 'the first pause without progress is counted, the page stays');
        $this->importer(0.1)->step($state);
        $this->assertSame([1, 1, '/slow.html?sleep=300'], [$state['position'], $state['result']['stalled'], $state['stalled'][0]['path'] ?? null], 'the second one skips it');
        $this->importer()->step($state);
        $this->assertSame(['done', ['after']], [$state['phase'], array_column($this->db()->all('SELECT slug FROM {pages}'), 'slug')]);
    }

    public function testAHeavyPageThatKeepsDownloadingIsFinishedNotSkipped(): void
    {
        $image = imagecreatetruecolor(400, 300);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        $images = '';
        foreach (range(1, 4) as $i) {
            $this->old->put('img/' . $i . '.png', $png);
            $images .= '<img src="/img/' . $i . '.png?sleep=250" alt="">';
        }
        $state = $this->state('/heavy.html');
        $this->old->put('heavy.html', $this->page('Heavy', $images));
        $steps = 0;
        while ($state['phase'] === 'import' && $steps++ < 12) {
            $this->importer(0.1)->step($state); // every step has time for one image only
        }
        $this->assertGreaterThan(1, $steps, 'it took several steps');
        $this->assertSame([1, 4, 0, []], [$state['result']['pages'], $state['result']['images'], $state['result']['stalled'], $state['stalled']], 'every step made progress, so the page was finished');
    }
}
