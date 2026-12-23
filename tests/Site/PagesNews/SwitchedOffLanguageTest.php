<?php

declare(strict_types=1);

namespace Talea\Tests\Site\PagesNews;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * A language version that is switched off keeps its content where it is: saving a record stored in it (submitting what the rendered
 * form really submits) changes neither its language nor its link to the original. A deliberate choice in the field still works.
 */
#[Group('site')]
final class SwitchedOffLanguageTest extends SiteTestCase
{
    /** @return array<string, array{string}> the site's active additional languages while 'de' is off */
    public static function switchedOff(): array
    {
        return ['no other language' => [''], 'another language active' => ['fr']];
    }

    #[DataProvider('switchedOff')]
    public function testSavingAPageKeepsItsLanguageAndOriginal(string $active): void
    {
        [$original, $page] = $this->translatedPage('keep' . $active);
        $this->languages($active);
        $id = $this->site()->publicId('pages', $page);
        $formPath = '/admin.php?module=pages&action=edit&id=' . $id;
        $form = $this->assertPage($formPath);
        $offered = $this->submitted($form, 'language');

        $this->adminPost('/admin.php?module=pages&action=save', $this->pageFields($page) + $this->languageFields($form), $formPath);

        $this->assertSame(['de', $original], $this->placeOf('pages', 'page_id', $page), 'language and translation_of stay');
        $this->assertSame('de', $offered, 'the form offers the stored language');
    }

    #[DataProvider('switchedOff')]
    public function testSavingThePageTabKeepsItsLanguageAndOriginal(string $active): void
    {
        [$original, $page] = $this->translatedPage('tab' . $active);
        $this->languages($active);
        $id = $this->site()->publicId('pages', $page);
        $formPath = '/admin.php?module=pages&action=website&id=' . $id . '&tab=page';
        $row = $this->pageFields($page);

        $this->adminPost('/admin.php?module=pages&action=settings_save&id=' . $id, ['tab' => 'page', 'title' => 'Renamed tab' . $active, 'slug' => $row['slug'], 'parent_id' => '', 'in_menu' => '1', 'sort_order' => '100'], $formPath);

        $this->assertSame('Renamed tab' . $active, $this->site()->value('SELECT title FROM tl_pages WHERE page_id = ?', [$page]), 'the tab was saved');
        $this->assertSame(['de', $original], $this->placeOf('pages', 'page_id', $page), 'language and translation_of stay');
    }

    #[DataProvider('switchedOff')]
    public function testSavingACategoryKeepsItsLanguageOriginalAndNews(string $active): void
    {
        $suffix = 'cat' . $active;
        $this->languages('de');
        $original = $this->category('Category ' . $suffix, '', '');
        $translation = $this->category('Kategorie ' . $suffix, 'de', $this->site()->publicId('categories', $original));
        $news = $this->news('Meldung ' . $suffix, $translation, '');
        $this->assertSame(['de', $original], $this->placeOf('categories', 'category_id', $translation));
        $this->languages($active);
        $formPath = '/admin.php?module=categories&action=edit&id=' . $this->site()->publicId('categories', $translation);
        $form = $this->assertPage($formPath);
        $offered = $this->submitted($form, 'language');

        $this->adminPost('/admin.php?module=categories&action=save', ['category_id' => $this->site()->publicId('categories', $translation), 'name' => 'Kategorie ' . $suffix,
            'slug' => 'kategorie-' . $suffix, 'description' => '', 'weight' => '100'] + $this->languageFields($form), $formPath);

        $this->assertSame('de', $this->site()->value('SELECT language FROM tl_news WHERE news_id = ?', [$news]), 'the news stay in the language');
        $this->assertSame(['de', $original], $this->placeOf('categories', 'category_id', $translation), 'language and translation_of stay');
        $this->assertSame('de', $offered, 'the form offers the stored language');
    }

    #[DataProvider('switchedOff')]
    public function testSavingACollectionItemKeepsItsLanguage(string $active): void
    {
        [$collection, $item] = $this->translatedItem('item' . $active);
        $this->languages($active);
        $collectionId = $this->site()->publicId('collections', $collection);
        $itemId = $this->site()->publicId('collection_items', $item);
        $formPath = '/admin.php?module=collections&action=item&id=' . $collectionId . '&item=' . $itemId;
        $form = $this->assertPage($formPath);
        $offered = $this->submitted($form, 'language');

        $this->adminPost('/admin.php?module=collections&action=save_item', ['collection_id' => $collectionId, 'item_id' => $itemId, 'name' => 'Eintrag',
            'slug' => (string) $this->site()->value('SELECT slug FROM tl_collection_items WHERE item_id = ?', [$item]), 'visible' => '1'] + $this->languageFields($form), $formPath);

        $this->assertSame('de', $this->site()->value('SELECT language FROM tl_collection_items WHERE item_id = ?', [$item]), 'the language stays');
        $this->assertSame('de', $offered, 'the form offers the stored language');
    }

    public function testSavingANewsItemOfASwitchedOffCategoryKeepsItsOriginal(): void
    {
        $this->languages('de');
        $category = $this->category('Category news', '', '');
        $translated = $this->category('Kategorie news', 'de', $this->site()->publicId('categories', $category));
        $original = $this->news('Original news', $category, '');
        $news = $this->news('Deutsche Meldung', $translated, $this->site()->publicId('news', $original));
        $this->assertSame(['de', $original], $this->placeOf('news', 'news_id', $news));
        $this->languages('');
        $formPath = '/admin.php?module=news&action=edit&id=' . $this->site()->publicId('news', $news);
        $form = $this->assertPage($formPath);
        $submittedOriginal = $this->submitted($form, 'translation_of');

        $this->adminPost('/admin.php?module=news&action=save', ['news_id' => $this->site()->publicId('news', $news)] + $this->newsFields('Deutsche Meldung', $translated)
            + ($submittedOriginal === null ? [] : ['translation_of' => $submittedOriginal]), $formPath);

        $this->assertSame(['de', $original], $this->placeOf('news', 'news_id', $news), 'translation_of stays');
    }

    public function testADeliberateChangeThroughTheFieldStillWorks(): void
    {
        [$original, $page] = $this->translatedPage('move');
        $formPath = '/admin.php?module=pages&action=edit&id=' . $this->site()->publicId('pages', $page);
        $originalId = $this->site()->publicId('pages', $original);
        $save = fn (string $language) => $this->adminPost('/admin.php?module=pages&action=save', ['language' => $language, 'translation_of' => $originalId] + $this->pageFields($page), $formPath);

        $this->languages('de,fr');
        $save('fr');
        $this->assertSame(['fr', $original], $this->placeOf('pages', 'page_id', $page), 'de to fr');
        $save('de');
        $save('');
        $this->assertSame(['', null], $this->placeOf('pages', 'page_id', $page), 'de to the default language, no original');
        $save('de');

        $this->languages('fr');
        $save('fr');
        $this->assertSame(['fr', $original], $this->placeOf('pages', 'page_id', $page), 'a switched-off de to fr');
        $this->languages('de');
        $save('de');
        $this->languages('fr');
        $save('');
        $this->assertSame(['', null], $this->placeOf('pages', 'page_id', $page), 'a switched-off de to the default language');
    }

    public function testADeliberateChangeOfACategoryMovesItsNews(): void
    {
        $this->languages('de');
        $original = $this->category('Category move', '', '');
        $originalId = $this->site()->publicId('categories', $original);
        $translation = $this->category('Kategorie move', 'de', $originalId);
        $news = $this->news('Meldung move', $translation, '');
        $id = $this->site()->publicId('categories', $translation);
        $save = fn (string $language) => $this->adminPost('/admin.php?module=categories&action=save', ['category_id' => $id, 'name' => 'Kategorie move', 'slug' => 'kategorie-move',
            'description' => '', 'weight' => '100', 'language' => $language, 'translation_of' => $originalId], '/admin.php?module=categories&action=edit&id=' . $id);
        $newsLanguage = fn (): string => (string) $this->site()->value('SELECT language FROM tl_news WHERE news_id = ?', [$news]);

        $this->languages('fr');
        $save('');
        $this->assertSame('', $newsLanguage(), 'the news follow to the default language');
        $this->assertSame(['', null], $this->placeOf('categories', 'category_id', $translation), 'a switched-off de to the default language, no original');

        $this->languages('de,fr');
        $save('de');
        $this->assertSame('de', $newsLanguage());
        $save('fr');
        $this->assertSame('fr', $newsLanguage(), 'the news follow to fr');
        $this->assertSame(['fr', $original], $this->placeOf('categories', 'category_id', $translation), 'de to fr');
    }

    public function testADeliberateChangeOfACollectionItemStillWorks(): void
    {
        [$collection, $item] = $this->translatedItem('move');
        $collectionId = $this->site()->publicId('collections', $collection);
        $itemId = $this->site()->publicId('collection_items', $item);
        $formPath = '/admin.php?module=collections&action=item&id=' . $collectionId . '&item=' . $itemId;
        $save = fn (string $language) => $this->adminPost('/admin.php?module=collections&action=save_item', ['collection_id' => $collectionId, 'item_id' => $itemId,
            'name' => 'Eintrag', 'slug' => 'entry', 'visible' => '1', 'language' => $language], $formPath);
        $place = fn (): array => array_values($this->site()->rows('SELECT language, slug FROM tl_collection_items WHERE item_id = ?', [$item])[0]);

        $this->languages('fr');
        $save('fr');
        $this->assertSame(['fr', 'entry'], $place(), 'a switched-off de to fr');
        $this->languages('de');
        $save('de');
        $this->languages('fr');
        $save('');
        $this->assertSame(['', 'entry-2'], $place(), 'a switched-off de to the default language, where the original has the address');
    }

    public function testMcpEchoingTheSwitchedOffLanguageKeepsIt(): void
    {
        [, $item] = $this->translatedItem('mcp');
        $this->languages('');

        $this->site()->mcpText('save_collection_item', ['collection' => 'coll-mcp', 'id' => $this->site()->publicId('collection_items', $item), 'language' => 'de', 'name' => 'Echo']);

        $this->assertSame(['de', 'Echo'], array_values($this->site()->rows('SELECT language, name FROM tl_collection_items WHERE item_id = ?', [$item])[0]));
    }

    // ---- helpers

    private function languages(string $additional): void
    {
        $this->site()->setting('additional_languages', $additional);
    }

    /** What the browser submits for a field of the rendered form: the selected option (else the first), an input's value; null = no field. */
    private function submitted(Response $form, string $name): ?string
    {
        if (preg_match('/<select[^>]*\sname="' . $name . '"[^>]*>(.*?)<\/select>/s', $form->body, $select) === 1) {
            preg_match_all('/<option value="([^"]*)"([^>]*)>/', $select[1], $options, PREG_SET_ORDER);
            foreach ($options as $option) {
                if (str_contains($option[2], 'selected')) {
                    return html_entity_decode($option[1]);
                }
            }

            return html_entity_decode($options[0][1] ?? '');
        }

        return preg_match('/<input[^>]*\sname="' . $name . '"[^>]*\svalue="([^"]*)"/', $form->body, $input) === 1 ? html_entity_decode($input[1]) : null;
    }

    /** @return array<string, string> `language` and `translation_of` as the form submits them; a field it does not render is not sent */
    private function languageFields(Response $form): array
    {
        return array_filter(['language' => $this->submitted($form, 'language'), 'translation_of' => $this->submitted($form, 'translation_of')], fn (?string $v): bool => $v !== null);
    }

    /** @return array{0: string, 1: ?int} language and translation_of of a row */
    private function placeOf(string $table, string $key, int $id): array
    {
        $row = $this->site()->rows("SELECT language, translation_of FROM tl_$table WHERE $key = ?", [$id])[0];

        return [(string) $row['language'], $row['translation_of'] === null ? null : (int) $row['translation_of']];
    }

    /** A page in the default language and its German translation. @return array{0: int, 1: int} */
    private function translatedPage(string $suffix): array
    {
        $this->languages('de');
        $site = $this->site();
        $site->mcpText('create_page', ['title' => 'Original ' . $suffix]);
        $original = (int) $site->value('SELECT page_id FROM tl_pages WHERE title = ?', ['Original ' . $suffix]);
        $site->mcpText('create_page', ['title' => 'Seite ' . $suffix, 'language' => 'de', 'translation_of' => $site->publicId('pages', $original)]);
        $page = (int) $site->value('SELECT page_id FROM tl_pages WHERE title = ?', ['Seite ' . $suffix]);
        $this->assertSame(['de', $original], $this->placeOf('pages', 'page_id', $page));

        return [$original, $page];
    }

    /** @return array<string, string> what the page form sends besides the language fields */
    private function pageFields(int $page): array
    {
        $row = $this->site()->rows('SELECT title, slug, visible, sort_order FROM tl_pages WHERE page_id = ?', [$page])[0];

        return ['page_id' => $this->site()->publicId('pages', $page), 'title' => (string) $row['title'], 'slug' => (string) $row['slug'], 'text' => '',
            'sort_order' => (string) $row['sort_order']] + ($row['visible'] ? ['visible' => '1'] : []);
    }

    private function category(string $name, string $language, string $original): int
    {
        $this->adminPost('/admin.php?module=categories&action=save', ['name' => $name, 'language' => $language, 'translation_of' => $original], '/admin.php?module=categories&action=new');

        return (int) $this->site()->value('SELECT category_id FROM tl_categories WHERE name = ?', [$name]);
    }

    /** @return array<string, string> */
    private function newsFields(string $title, int $category): array
    {
        $admin = (int) $this->site()->value("SELECT user_id FROM tl_users WHERE username = 'admin'");

        return ['title' => $title, 'category_id' => $this->site()->publicId('categories', $category), 'author_id' => $this->site()->publicId('users', $admin), 'status' => 'draft', 'intro' => '', 'text' => ''];
    }

    private function news(string $title, int $category, string $original): int
    {
        $this->adminPost('/admin.php?module=news&action=save', $this->newsFields($title, $category) + ['translation_of' => $original], '/admin.php?module=news&action=new');

        return (int) $this->site()->value('SELECT news_id FROM tl_news WHERE title = ?', [$title]);
    }

    /** A collection with an item and its German version. @return array{0: int, 1: int} */
    private function translatedItem(string $suffix): array
    {
        $this->languages('de');
        $site = $this->site();
        $site->mcpText('create_collection', ['name' => 'Coll ' . $suffix, 'slug' => 'coll-' . $suffix, 'fields' => [['label' => 'Note', 'type' => 'text']]]);
        $collection = (int) $site->value('SELECT collection_id FROM tl_collections WHERE slug = ?', ['coll-' . $suffix]);
        $site->mcpText('save_collection_item', ['collection' => 'coll-' . $suffix, 'name' => 'Entry', 'visible' => true]);
        $site->mcpText('save_collection_item', ['collection' => 'coll-' . $suffix, 'name' => 'Eintrag', 'slug' => 'entry', 'language' => 'de', 'visible' => true]);
        $item = (int) $site->value("SELECT item_id FROM tl_collection_items WHERE collection_id = ? AND language = 'de'", [$collection]);
        $this->assertGreaterThan(0, $item);

        return [$collection, $item];
    }
}
