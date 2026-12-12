<?php

declare(strict_types=1);

namespace Talea\Builder;

use Talea\Core\Db;

/**
 * The News item wrapper (site part "news_item") may place the title, the date, the category and the cover itself: {{title}},
 * {{date}}, {{category}}, {{category_url}}, {{image}} and {{image_caption}}. The switch "without_header" of the Page content
 * element then leaves the news item's own header and cover out.
 *
 * The values are not Context::$item: that one is an item of a collection and changes what a form, a button and unknown
 * {{tokens}} do. Only these keys are filled, in the wrapper itself – inside its collection lists and components the list's and
 * component's own values apply.
 */
final class NewsWrapper
{
    /** The address of the sample the builder shows on a site without news: not a news item while it is used (previewPath). */
    public const string SAMPLE_SLUG = 'sample';

    public const array KEYS = ['title', 'date', 'category', 'category_url', 'image', 'image_caption'];

    /** An image field that holds the cover. */
    private const string COVER = '/^\s*\{\{image\}\}\s*$/D';

    /**
     * The values of a news item as Front\NewsRepository::bySlug() gives it, as Collections::fill() takes them. "_alt" is no
     * placeholder: it describes the cover where an Image shows it without its own description.
     *
     * @param array<string, mixed> $newsItem
     * @param callable(string): string $url url within the site
     * @return array<string, array{0: string, 1: string}>
     */
    public static function values(array $newsItem, callable $url): array
    {
        // the caption and "Photo: the author" as one plain line
        $caption = str_replace(' <span', ' · <span', (string) ($newsItem['image_caption_html'] ?? ''));

        return [
            'title' => [(string) $newsItem['title'], 'text'],
            'date' => [format_date((string) $newsItem['published_at']), 'text'],
            'category' => [(string) $newsItem['category_name'], 'text'],
            'category_url' => [(string) $newsItem['category_slug'] === '' ? '' : $url('news/category/' . $newsItem['category_slug']), 'link'],
            'image' => [(string) $newsItem['image'], 'image'],
            'image_caption' => [trim(html_entity_decode(strip_tags($caption), ENT_QUOTES | ENT_HTML5)), 'text'],
            '_alt' => [(string) ($newsItem['image_alt'] ?? ''), 'text'],
        ];
    }

    /** A news item for the builder canvas of a site that has none yet. @return array<string, mixed> */
    public static function sample(): array
    {
        return [
            'news_id' => 0, 'title' => '[' . t('Title') . ']', 'published_at' => date('Y-m-d H:i:s'), 'updated_at' => null,
            'category_name' => '[' . t('Category') . ']', 'category_slug' => '', 'author_name' => null, 'image' => '',
            'intro' => '<p>' . e(t('The page content goes here (news item, news list, 404 message).')) . '</p>', 'text' => '', 'tags' => [],
        ];
    }

    /**
     * Where the wrapper is seen: the newest published news item of the language version. Without one a draft shows on the
     * sample (Front\NewsPages), the published wrapper nowhere – the address is the news list.
     */
    public static function previewPath(Db $db, string $language, bool $draft): string
    {
        $slug = $db->value('SELECT slug FROM {news} WHERE visible = TRUE AND deleted_at IS NULL AND published_at <= NOW() AND language = ? AND ' . \Talea\Core\Members::notGated('news', 'news_id') . ' ORDER BY published_at DESC LIMIT 1', [$language]);

        return 'news' . ($slug !== null ? '/' . $slug : ($draft ? '/' . self::SAMPLE_SLUG : ''));
    }

    /** The fields the builder offers in the wrapper, as it does with the fields of a collection. @return list<array{key: string, label: string, type: string}> */
    public static function builderFields(): array
    {
        $labels = ['title' => ['Title', 'text'], 'date' => ['Date', 'text'], 'category' => ['Category', 'text'], 'category_url' => ['Link to the category', 'link'],
            'image' => ['Cover image', 'image'], 'image_caption' => ['Caption and author of the cover', 'text']];

        return array_map(fn (string $key): array => ['key' => $key, 'label' => t($labels[$key][0]), 'type' => $labels[$key][1]], self::KEYS);
    }

    /**
     * Whether the wrapper needs the news item: a {{key}} in the content of an element, a "filled" display condition naming
     * one of the keys, or the switch. Any other wrapper renders as it always did.
     *
     * @param array<string, mixed> $build
     */
    public static function isUsed(array $build): bool
    {
        $pattern = '/\{\{(?:' . implode('|', self::KEYS) . ')\}\}/';
        foreach (self::elements($build['children'] ?? []) as $p) {
            if (preg_match($pattern, (string) json_encode($p['content'] ?? [])) === 1
                || array_intersect((array) ($p['conditions']['filled'] ?? []), self::KEYS) !== []) {
                return true;
            }
        }

        return self::withoutHeader($build);
    }

    /** @param array<string, mixed> $build */
    public static function withoutHeader(array $build): bool
    {
        foreach (self::elements($build['children'] ?? []) as $p) {
            if (($p['type'] ?? '') === Elements\PageContent::TYPE) {
                return !empty($p['content']['without_header']);
            }
        }

        return false;
    }

    /**
     * The first Image above the Page content that shows the cover loads at once, as the news item's own cover does.
     *
     * @param array<string, mixed> $build
     * @return array<string, mixed>
     */
    public static function prioritizeCover(array $build): array
    {
        $done = false;
        $walk = function (array $children) use (&$walk, &$done): array {
            foreach ($children as $i => $p) {
                if ($done || !is_array($p)) {
                    continue;
                }
                if (($p['type'] ?? '') === Elements\PageContent::TYPE) {
                    $done = true;
                } elseif (self::isCover($p)) {
                    $children[$i]['content']['priority'] = true;
                    $done = true;
                } elseif (is_array($p['children'] ?? null) && $p['type'] !== Elements\CollectionList::TYPE) {
                    $children[$i]['children'] = $walk($p['children']);
                }
            }

            return $children;
        };
        $build['children'] = $walk(is_array($build['children'] ?? null) ? $build['children'] : []);

        return $build;
    }

    /**
     * An Image of the cover after its {{image}} was filled: the address as the news item prints it (also one an image field
     * would refuse) and, without its own description, the description of the cover.
     *
     * @param array<string, mixed> $written the element as stored
     * @param array<string, mixed> $content its filled content
     * @param array<string, array{0: string, 1: string}> $values
     * @return array<string, mixed> the content
     */
    public static function fillCover(array $written, array $content, array $values): array
    {
        if (self::isCover($written)) {
            $content['src'] = $values['image'][0];
            $content['alt'] = (string) ($content['alt'] ?? '') !== '' ? $content['alt'] : $values['_alt'][0];
        }

        return $content;
    }

    /** @param array<string, mixed> $p */
    private static function isCover(array $p): bool
    {
        return ($p['type'] ?? '') === Elements\Image::TYPE && is_string($p['content']['src'] ?? null) && preg_match(self::COVER, $p['content']['src']) === 1;
    }

    /**
     * The elements of the wrapper in the order of the page. What is inside a collection list belongs to its items.
     *
     * @return \Generator<int, array<string, mixed>, mixed, void>
     */
    public static function elements(mixed $children): \Generator
    {
        foreach (is_array($children) ? $children : [] as $p) {
            if (is_array($p)) {
                yield $p;
                if (($p['type'] ?? '') !== Elements\CollectionList::TYPE) {
                    yield from self::elements($p['children'] ?? []);
                }
            }
        }
    }
}
