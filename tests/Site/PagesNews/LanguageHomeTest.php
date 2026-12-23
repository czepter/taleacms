<?php

declare(strict_types=1);

namespace Talea\Tests\Site\PagesNews;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * The home page of a language version is the live translation of the home page. An older translation in the trash, or one that was
 * restored and is still hidden, never takes its place.
 */
#[Group('site')]
final class LanguageHomeTest extends SiteTestCase
{
    public function testATrashedTranslationDoesNotDisplaceTheLiveHomePage(): void
    {
        $this->reset();
        $this->translation('alt-start', 'Trashed German home', visible: false, trashed: true);
        $this->translation('neu-start', 'Live German home');

        $this->assertStringContainsString('Live German home', $this->visit('/de/')->body);
        $own = $this->visit('/de/neu-start');
        $this->assertSame(301, $own->status, 'the home page has one address');
        $this->assertStringEndsWith('/de/', $own->redirect);
    }

    public function testOnlyATrashedTranslationAnswersLikeNoTranslation(): void
    {
        $this->reset();
        $without = $this->visit('/de/');
        $this->translation('alt-start', 'Trashed German home', visible: false, trashed: true);
        $this->site()->clearPageCache();
        $with = $this->visit('/de/');

        $this->assertSame(200, $without->status, 'the fallback is the news listing');
        $this->assertSame(200, $with->status);
        $this->assertStringNotContainsString('Trashed German home', $with->body);
        $this->assertSame($this->mainOf($without), $this->mainOf($with));
    }

    public function testARestoredHiddenTranslationDoesNotDisplaceTheVisibleOne(): void
    {
        $this->reset();
        $this->translation('alt-start', 'Restored German home', visible: false);
        $this->translation('neu-start', 'Live German home');

        $this->assertStringContainsString('Live German home', $this->visit('/de/')->body);
    }

    // ---- helpers

    /** German is on and the home page has no translation. */
    private function reset(): void
    {
        $this->site()->setting('additional_languages', 'de');
        $this->site()->exec('DELETE FROM tl_pages WHERE translation_of = ?', [$this->home()]);
        $this->site()->clearPageCache();
    }

    private function home(): int
    {
        $home = (int) $this->site()->settingValue('home_page');
        $this->assertGreaterThan(0, $home);

        return $home;
    }

    /** Inserted in its final state: an UPDATE would move the row behind the later ones where no order is asked for. */
    private function translation(string $slug, string $text, bool $visible = true, bool $trashed = false): void
    {
        $this->site()->exec('INSERT INTO tl_pages (public_id, slug, title, description, text, language, translation_of, visible, deleted_at) VALUES (?, ?, ?, ?, ?, ?, ?, '
            . ($visible ? 'TRUE' : 'FALSE') . ', ' . ($trashed ? 'NOW()' : 'NULL') . ')',
            [\Talea\Core\Uuid::v4(), $slug, 'Title ' . $slug, '', '<p>' . $text . '</p>', 'de', $this->home()]);
        $this->site()->clearPageCache();
    }

    private function visit(string $path): Response
    {
        $response = $this->site()->client('visitor')->get($path);
        $this->assertFalse($response->hasPhpError(), "$path: shows a PHP error");

        return $response;
    }

    private function mainOf(Response $response): string
    {
        $this->assertSame(1, preg_match('/<main\b.*<\/main>/s', $response->body, $main));

        return $main[0];
    }
}
