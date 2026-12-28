<?php

declare(strict_types=1);

namespace Talea\Builder\Elements;

use Talea\Front\NewsRepository;
use Talea\Builder\Context;
use Talea\Builder\Element;

/** List of the latest news (dynamic – it changes by itself as news items are added). */
final class News extends Element
{
    public const string TYPE = 'news_list';
    public const string EXTENSION = 'news';
    public const string NAME = 'News';
    public const string DESCRIPTION = 'Latest news as cards – they update themselves.';
    public const string ICON = 'article';
    public const string GROUP = 'Dynamic';
    public const array HTML_TAGS = ['div'];

    public static function properties(): array
    {
        return [
            'heading' => ['type' => 'text', 'label' => 'Heading above the list (optional)', 'default' => '', 'max' => 120],
            'count' => ['type' => 'number', 'label' => 'Number of news items', 'default' => 3, 'min' => 1, 'max' => 12],
            'category' => ['type' => 'text', 'label' => 'Only from category (address, optional)', 'default' => '', 'max' => 120],
            'images' => ['type' => 'boolean', 'label' => 'Show images', 'default' => true],
        ];
    }

    public static function defaultStyle(): array
    {
        return ['base' => ['display' => 'grid', 'columns' => 'auto:18rem', 'gap' => 'l']];
    }

    public static function baseCss(): string
    {
        return ':where(.tl-news-heading) { grid-column: 1 / -1; margin: 0; } /* the heading spans the cards of the grid */
.tl-news { display: flex; flex-direction: column; gap: var(--tl-space-xs); }
.tl-news img { display: block; width: 100%; aspect-ratio: 16 / 9; object-fit: cover; border-radius: var(--tl-radius); margin-block-end: var(--tl-space-xs); }
.tl-news time { font-size: var(--tl-step--1); color: var(--tl-color-muted); }
.tl-news h3 { margin: 0; font-size: var(--tl-step-1); }
.tl-news h3 a { color: inherit; text-decoration: none; }
.tl-news h3 a:hover { color: var(--tl-color-primary); }
.tl-news p { margin: 0; color: var(--tl-color-muted); }';
    }

    public static function render(array $p, string $a, string $children, Context $k): string
    {
        $o = $p['content'];
        $db = $k->app->db();
        $reader = new NewsRepository($db, $k->app->settings(), $k->app->request->basePath());
        $idt = $o['category'] === '' ? null : (
            $db->value('SELECT category_id FROM {categories} WHERE language = ? AND slug = ? LIMIT 1', [\Talea\Core\Language::siteColumn(), $o['category']])
            ?? $db->value('SELECT category_id FROM {categories} WHERE slug = ? LIMIT 1', [$o['category']])
        ); // with slugs per language seek the version's own category first via (language, slug)
        // on a news item page the list leaves out the item being read: one more is asked for, so the count stays
        $asked = (int) $o['count'] + ($k->currentNewsId > 0 ? 1 : 0);
        $showImages = (bool) $o['images'];
        [$news] = $idt === null
            ? $reader->listPublished(1, $asked, withSrcset: $showImages, withInlineSrcset: false)
            : $reader->inCategory((int) $idt, 1, $asked, withSrcset: $showImages, withInlineSrcset: false);
        $news = array_slice(array_values(array_filter($news, fn (array $n): bool => (int) $n['news_id'] !== $k->currentNewsId)), 0, (int) $o['count']);
        $html = '';
        foreach ($news as $n) {
            $url = $k->url('news/' . $n['slug']);
            $srcset = (string) ($n['image_srcset'] ?? '');
            $html .= '<article class="tl-news">'
                . ($showImages && $n['image'] !== '' ? '<img src="' . e($n['image']) . '"' . ($srcset !== '' ? ' srcset="' . e($srcset) . '" sizes="auto, (max-width: 700px) 100vw, 400px"' : '') . ' alt="" loading="lazy">' : '')
                . '<time datetime="' . e(date('c', strtotime($n['published_at']))) . '">' . e(format_date($n['published_at'])) . '</time>'
                . '<h3><a href="' . e($url) . '">' . e($n['title']) . '</a></h3>'
                . '<p>' . e(\Talea\Core\Html::plain($n['intro'], 180)) . '</p></article>';
        }
        if ($html === '' && $k->editor) {
            $html = '<p>' . e(t('There is no news yet.')) . '</p>';
        }
        $heading = (string) ($o['heading'] ?? '') !== '' && $html !== '' ? '<h2 class="tl-news-heading">' . e((string) $o['heading']) . '</h2>' : ''; // no heading over an empty list

        return '<div' . $a . '>' . $heading . $html . '</div>';
    }
}
