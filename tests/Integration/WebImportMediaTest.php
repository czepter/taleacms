<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\ImageDownloader;
use Talea\Core\Settings;
use Talea\Core\WebImport;
use Talea\Core\WebImportFiles;
use Talea\Tests\Support\DatabaseTestCase;
use Talea\Tests\Support\LocalOldSite;

/** Video and sound of the old site come into Media; what cannot be brought over is left out with a note, never left pointing at the old host. */
#[CoversClass(WebImportFiles::class)]
#[CoversClass(WebImport::class)]
final class WebImportMediaTest extends DatabaseTestCase
{
    private const string MP4 = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08free";

    private LocalOldSite $old;

    protected function setUp(): void
    {
        parent::setUp();
        $this->old = new LocalOldSite();
        $this->old->start();
    }

    protected function tearDown(): void
    {
        foreach ($this->db()->all('SELECT image_path FROM {media}') as $row) {
            \Talea\Core\Files::delete((string) $row['image_path']);
        }
        $this->old->stop();
        parent::tearDown();
    }

    private function author(): int
    {
        $row = $this->db()->value("SELECT user_id FROM {users} WHERE username = 'importer'");

        return $row !== null ? (int) $row : $this->db()->insert('users', ['username' => 'importer', 'password' => 'x', 'name' => 'Importer', 'email' => 'importer@example.test', 'admin' => 2, 'language' => '', 'confirmed_at' => date('Y-m-d H:i:s')]);
    }

    /** @return array{0: array<string, mixed>, 1: string, 2: string} the state, the stored build and the stored text of the imported page */
    private function importPage(string $body, bool $images = true): array
    {
        $state = WebImport::newState($this->old->origin, ['images' => $images, 'redirects' => false, 'news' => false]);
        $html = '<html><head><title>Film | Acme</title></head><body><main><h1>Film</h1><p>' . str_repeat('We have been filming the coast for thirty years. ', 3) . '</p>' . $body . '</main></body></html>';
        (new WebImport($this->db(), new Settings($this->db()), $this->author(), new ImageDownloader($this->old->origin, true)))->importHtml($this->old->origin . '/film/', $html, $state);
        $row = $this->db()->one("SELECT build, text FROM {pages} WHERE slug = 'film'");

        return [$state, (string) $row['build'], (string) $row['text']];
    }

    public function testAVideoComesIntoMediaAndBecomesAVideoElement(): void
    {
        $this->old->put('movies/film.mp4', self::MP4);
        [$state, $build, $text] = $this->importPage('<video controls poster="/p.jpg"><source src="/movies/film.webm" type="video/webm"><source src="/movies/film.mp4" type="video/mp4"></video>');
        $this->assertMatchesRegularExpression('#"type":"video".*"url":"/media/\d{4}/\d{2}/film-[0-9a-f]{6}\.mp4"#', $build);
        $this->assertStringNotContainsString('127.0.0.1', $build . $text, 'nothing points at the old host');
        $this->assertSame(1, $state['result']['files']);
        $this->assertSame([], $state['attention']);
        $this->assertSame(1, (int) $this->db()->value("SELECT COUNT(*) FROM {media} WHERE image_path LIKE 'media/%.mp4'"));
    }

    public function testASoundFileBecomesAVideoElementThatPlaysSound(): void
    {
        $this->old->put('audio/hello.mp3', "ID3\x03\x00\x00\x00\x00\x00\x00" . str_repeat("\xFF\xFB\x90\x00", 20));
        [, $build] = $this->importPage('<audio controls src="/audio/hello.mp3"></audio>');
        $this->assertMatchesRegularExpression('#"type":"video".*"url":"/media/\d{4}/\d{2}/hello-[0-9a-f]{6}\.mp3"#', $build);
    }

    public function testAVideoThatCannotBeBroughtOverIsLeftOutWithANote(): void
    {
        [$state, $build, $text] = $this->importPage('<video src="/movies/gone.mp4" controls></video>');
        $this->assertStringNotContainsString('127.0.0.1', $build . $text);
        $this->assertStringNotContainsString('"type":"video"', $build);
        $this->assertStringContainsString('[Video from the old page', $build, 'a placeholder marks the place');
        $this->assertSame(['video_file'], array_column($state['attention'], 'kind'));
        $this->assertSame(0, $state['result']['files']);
    }

    public function testAFileThatIsNoVideoIsRefused(): void
    {
        $this->old->put('movies/fake.mp4', '<html><body>not a video</body></html>');
        [$state, $build] = $this->importPage('<video src="/movies/fake.mp4"></video>');
        $this->assertSame(['video_file'], array_column($state['attention'], 'kind'));
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {media}'));
        $this->assertStringNotContainsString('127.0.0.1', $build);
    }

    public function testAFileThatClaimsToBeVideoOrSoundButIsSomethingElseIsRefused(): void
    {
        $this->old->put('movies/archive.mp4', "PK\x03\x04" . str_repeat("\x00", 40)); // a ZIP
        $this->old->put('audio/notes.mp3', "Just some notes, not a sound.\n");        // a text file
        [$state, $build, $text] = $this->importPage('<video src="/movies/archive.mp4"></video><p><a href="/audio/notes.mp3">Listen</a></p>');
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {media}'), 'neither is stored in Media');
        $this->assertSame(['audio_file', 'video_file'], array_column($state['attention'], 'kind'));
        $this->assertStringNotContainsString('"type":"video"', $build, 'no player');
        $this->assertStringNotContainsString('127.0.0.1', $build . $text);
        $this->assertStringContainsString('Listen', $text, 'the words of the link stay');
    }

    public function testAVideoFromAnotherHostIsLeftOutToo(): void
    {
        [$state, $build] = $this->importPage('<video src="https://cdn.other.example/film.mp4"></video><audio src="https://cdn.other.example/a.mp3"></audio>');
        $this->assertStringNotContainsString('cdn.other.example', $build);
        $this->assertSame(['video_file', 'audio_file'], array_column($state['attention'], 'kind'));
    }

    public function testALinkToAVideoPointsAtMediaOrLosesItsAddress(): void
    {
        $this->old->put('movies/intro.mp4', self::MP4);
        [$state, $build, $text] = $this->importPage('<p><a href="/movies/intro.mp4">Watch the intro</a> <a href="/movies/lost.mp4">Watch the rest</a></p>');
        $this->assertMatchesRegularExpression('#href=\\\\?"/media/\d{4}/\d{2}/intro-[0-9a-f]{6}\.mp4#', $build . $text);
        $this->assertStringContainsString('Watch the rest', $text, 'the words stay');
        $this->assertStringNotContainsString('lost.mp4', $build . $text, 'the old address does not');
        $this->assertSame(['video_file'], array_column($state['attention'], 'kind'));
    }

    public function testWithoutImagesTheVideoIsAPlaceholderAndNothingIsDownloaded(): void
    {
        $this->old->put('movies/film.mp4', self::MP4);
        [$state, $build] = $this->importPage('<video src="/movies/film.mp4"></video>', false);
        $this->assertSame([0, ['video_file']], [(int) $this->db()->value('SELECT COUNT(*) FROM {media}'), array_column($state['attention'], 'kind')]);
        $this->assertStringContainsString('[Video from the old page', $build);
    }

    public function testWithoutImagesALinkToAVideoLosesTheOldAddress(): void
    {
        $this->old->put('movies/intro.mp4', self::MP4);
        [$state, $build, $text] = $this->importPage('<p><a href="/movies/intro.mp4">Watch the intro</a> <a href="/audio/hello.mp3">Listen</a> <a href="/files/list.pdf">Prices</a></p>', false);
        $this->assertStringContainsString('Watch the intro', $text, 'the words stay');
        $this->assertStringNotContainsString('intro.mp4', $build . $text, 'the old address does not');
        $this->assertStringNotContainsString('hello.mp3', $build . $text);
        $this->assertStringContainsString('list.pdf', $text, 'a document keeps its address as before');
        $this->assertSame([0, ['video_file', 'audio_file']], [(int) $this->db()->value('SELECT COUNT(*) FROM {media}'), array_column($state['attention'], 'kind')]);
    }

    public function testMediaAddressesAreTheOldSitesOwn(): void
    {
        $html = '<video src="/a.mp4"><source src="https://old.example/b.webm"></video><audio><source src="//cdn.example/c.mp3"></audio><a href="/d.mp3">d</a><a href="/e.pdf">e</a>';
        $this->assertSame(['https://old.example/a.mp4', 'https://old.example/b.webm', 'https://old.example/d.mp3'], WebImportFiles::mediaAddresses($html, 'https://old.example'));
    }
}
