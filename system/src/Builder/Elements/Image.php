<?php

declare(strict_types=1);

namespace Talea\Builder\Elements;

use Talea\Core\Images;
use Talea\Builder\Context;
use Talea\Builder\Element;

/** Image from Media: srcset from the prepared variants, lazy loading (except for the page's main image), optionally a caption and a link. */
final class Image extends Element
{
    public const string TYPE = 'image';
    public const string NAME = 'Image';
    public const string DESCRIPTION = 'A photo or illustration from Media, optionally with a caption and link.';
    public const string ICON = 'image';
    public const array HTML_TAGS = ['img'];

    public static function properties(): array
    {
        return [
            'src' => ['type' => 'image', 'label' => 'Image', 'default' => ''],
            'decorative' => ['type' => 'boolean', 'label' => 'Decorative image (adds nothing to the content: no description, hidden from screen readers)', 'default' => false],
            'alt' => ['type' => 'text', 'label' => 'Description for blind users (alt)', 'default' => '', 'max' => 300, 'when' => ['decorative' => false]],
            'caption' => ['type' => 'text', 'label' => 'Caption below the image', 'default' => '', 'max' => 300],
            'link' => ['type' => 'link', 'label' => 'Link', 'default' => ''],
            'priority' => ['type' => 'boolean', 'label' => 'Main image of the page (load immediately)', 'default' => false],
        ];
    }

    public static function defaultStyle(): array
    {
        return ['base' => ['width' => '100%', 'radius' => 'm']];
    }

    public static function render(array $p, string $a, string $children, Context $k): string
    {
        $o = $p['content'];
        if ($o['src'] === '') {
            return $k->editor ? '<div' . $a . ' style="display:grid;place-items:center;min-height:10rem;background:var(--tl-color-surface);color:var(--tl-color-muted)">' . e(t('Choose an image')) . '</div>' : '';
        }
        $src = $k->image($o['src']);
        $srcset = Images::srcset(ltrim(preg_replace('#^' . preg_quote($k->app->request->basePath(), '#') . '/#', '', $src) ?? $src, '/'), $k->app->request->basePath());
        $labelText = $o['caption'] !== '';
        $img = '<img' . ($labelText || $o['link'] !== '' ? '' : $a) . ' src="' . e($src) . '"' . ($srcset !== '' ? ' srcset="' . e($srcset) . '" sizes="' . ($o['priority'] ? '100vw' : 'auto, (max-width: 900px) 100vw, 900px') . '"' : '') // a lazy image: the browser knows its laid-out width (auto); the main image loads at once, so it cannot use auto, and it is usually full width: a fixed 900 px made the browser pick the 1200 px variant for a 1920 px hero
            . self::altAttributes($o['alt'], !empty($o['decorative'])) . ($o['priority'] ? ' fetchpriority="high"' : ' loading="lazy"') . '>';
        if ($o['link'] !== '') {
            $img = '<a' . ($labelText ? '' : Text::withClass($a, 'tl-linked')) . ' href="' . e($o['link']) . '">' . $img . '</a>';
        }

        return $labelText ? '<figure' . Text::withClass($a, 'tl-figure') . '>' . $img . '<figcaption>' . e($o['caption']) . '</figcaption></figure>' : $img;
    }

    public static function baseCss(): string
    {
        // the element's id and style sit on the <figure>, or on the <a> of a linked image without a caption: the crop group reaches the photo from there
        return '.tl-figure { margin: 0; }
:where(.tl-figure, .tl-linked, .tl-figure > a) > img { aspect-ratio: inherit; object-fit: inherit; object-position: inherit; }
.tl-figure img { display: block; width: 100%; height: auto; border-radius: inherit; }
.tl-figure figcaption { margin-block-start: var(--tl-space-xs); font-size: var(--tl-step--1); color: var(--tl-color-muted); }';
    }
}
