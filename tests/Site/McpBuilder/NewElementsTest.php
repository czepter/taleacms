<?php

declare(strict_types=1);

namespace Talea\Tests\Site\McpBuilder;

use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Group;

/** New builder elements: breadcrumbs, icon, gallery, tabs, carousel, map, accordion (was: section 31). */
#[Group('site')]
final class NewElementsTest extends SiteTestCase
{
    use McpBuilderHelpers;

    public function testNewElementsPassTheValidatorAndAreShown(): void
    {
        $text = $this->rawText('save_build', ['id' => $this->site()->publicId('pages', $this->zPage()), 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [
            ['type' => 'breadcrumbs'],
            ['type' => 'icon', 'content' => ['icon' => 'phone', 'shape' => 'circle']],
            ['type' => 'gallery', 'content' => ['photos' => [['src' => 'media/2026/01/a.jpg', 'alt' => 'Workshop'], ['src' => 'media/2026/01/b.jpg', 'alt' => '']]]],
            ['type' => 'tabs', 'content' => ['tabs' => [['name' => 'Basics', 'content' => '<p>A</p>'], ['name' => 'Plus', 'content' => '<p>B</p>']]]],
            ['type' => 'carousel', 'content' => ['per_view' => '2'], 'children' => [['type' => 'text', 'content' => ['html' => '<p>Slide</p>']]]],
            ['type' => 'carousel', 'content' => ['navigation' => 'scrollbar', 'arrow_position' => 'below'], 'children' => [['type' => 'text', 'content' => ['html' => '<p>Old slide</p>']]]],
            ['type' => 'map', 'content' => ['address' => 'Brno, Freedom Square']],
            ['type' => 'faq', 'content' => ['single_open' => true, 'faq_schema' => false, 'items' => [['question' => 'What?', 'answer' => '<p>That.</p>']]]],
        ]]]]]);
        $this->assertStringContainsString('"errors":[]', $text, 'the new elements pass the validator');
        $this->site()->clearPageCache();

        $body = $this->visit('/z-html');
        foreach (['class="tl-breadcrumbs"', 'aria-current="page">Z HTML', 'class="tl-icon tl-icon--circle" aria-hidden="true"><svg', 'class="tl-gallery"', 'alt="Workshop"', 'role="tablist"', 'aria-controls="zp-', 'data-carousel', '--tl-per-view:2', 'data-insert="https://maps.google.com/maps?q=Brno', 'name="faq-'] as $pattern) {
            $this->assertStringContainsString($pattern, $body, "new element on the site: $pattern");
        }
        // the carousel navigation: arrows beside the slides and dots without a scrollbar by default; the scrollbar stays only when chosen
        $this->assertStringContainsString('class="tl-carousel tl-slider tl-slider--no-scrollbar tl-slider--sides"', $body);
        $this->assertStringContainsString('class="tl-carousel tl-slider tl-slider--below"', $body);
        $this->assertSame(1, substr_count($body, 'class="tl-slider-dots"'), 'dots only where chosen');
        $this->assertSame(2, substr_count($body, 'class="tl-slider-arrows"'));
        $this->assertSame(1, substr_count($body, '.tl-slider-dots button::before { content'), 'the slider CSS once per page, in the builder layer');
        $this->assertStringContainsString('var(--tl-slider-dot-active-color, var(--tl-color-primary))', $body, 'the look can be set with --tl-slider-* properties');
        // without autoplay nothing changes: no timer attribute, no pause button
        $this->assertStringNotContainsString('data-autoplay', $body);
        $this->assertStringNotContainsString('<button type="button" class="tl-slider-pause"', $body);
        $this->assertStringContainsString('"BreadcrumbList"', $body, 'breadcrumbs for search engines too');
        $this->assertStringNotContainsString('"FAQPage"', $body, 'an accordion with faq off has no FAQPage data');
    }

    /** the news list may have a heading of its own above the cards */
    public function testNewsListHeading(): void
    {
        $this->rawText('create_category', ['name' => 'Heading news']);
        $this->rawText('create_news', ['title' => '[News headline]', 'category' => 'Heading news', 'content' => '<p>[Text]</p>', 'publish' => true]);
        $text = $this->rawText('save_build', ['id' => $this->site()->publicId('pages', $this->zPage()), 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [
            ['type' => 'news_list', 'content' => ['heading' => '[Latest news]', 'count' => 3]],
        ]]]]]);
        $this->assertStringContainsString('"errors":[]', $text, 'the news list with a heading passes the validator');
        $this->site()->clearPageCache();
        $body = $this->visit('/z-html');
        $this->assertMatchesRegularExpression('#<h2 class="tl-news-heading">\[Latest news\]</h2><article class="tl-news">.*?\[News headline\]#s', $body, 'the heading stands above the news cards');
    }

    /** the carousel can rotate on its own: seconds per slide, a pause button and a status line only then; fade is a class, the value is kept within bounds */
    public function testCarouselAutoplay(): void
    {
        $slide = [['type' => 'text', 'content' => ['html' => '<p>Slide</p>']]];
        $text = $this->rawText('save_build', ['id' => $this->site()->publicId('pages', $this->zPage()), 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [
            ['type' => 'carousel', 'content' => ['autoplay' => true, 'interval' => 4, 'transition' => 'fade', 'description' => 'Header photos'], 'children' => $slide],
            ['type' => 'carousel', 'content' => ['autoplay' => true, 'interval' => 99, 'transition' => 'spin'], 'children' => $slide],
            ['type' => 'carousel', 'content' => ['loop' => true], 'children' => $slide],
        ]]]]]);
        $this->assertStringContainsString('"errors":[]', $text);
        $this->site()->clearPageCache();
        $body = $this->visit('/z-html');

        $this->assertStringContainsString('class="tl-carousel tl-slider tl-slider--no-scrollbar tl-slider--sides tl-carousel--fade" data-carousel data-autoplay="4"', $body, 'fade and the seconds per slide');
        $this->assertStringContainsString('data-carousel data-autoplay="30"', $body, 'the interval is capped; an unknown transition is a plain slide');
        $this->assertSame(1, substr_count($body, 'tl-carousel--fade" data-carousel'), 'only the fade carousel gets the class');
        $this->assertStringContainsString('data-carousel data-loop aria-roledescription', $body, 'loop without autoplay only wraps the arrows');
        $this->assertSame(2, substr_count($body, '<button type="button" class="tl-slider-pause" aria-pressed="false" aria-label="Pause slideshow" hidden></button>'), 'a pause button only where slides rotate');
        $this->assertSame(2, substr_count($body, '<span class="tl-slider-status" role="status"></span>'));
        $this->assertStringContainsString('.tl-carousel--fade[data-enabled]', $body, 'the fade CSS comes with the carousel');
        $this->assertStringContainsString('/image/slider.js', $body, 'the slider script comes with a carousel');
        $this->assertStringNotContainsString('/image/slider.js', $this->visit('/'), 'a page without a slider does not load it');
    }
}
