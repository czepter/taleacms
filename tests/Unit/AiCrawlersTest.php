<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Talea\Front\Seo;

/** The AI robots robots.txt asks to stay away, by the setting ai_crawlers. */
final class AiCrawlersTest extends TestCase
{
    public function testThreeChoices(): void
    {
        $this->assertSame([], Seo::blockedAiBots('allow'));
        $answersOnly = Seo::blockedAiBots('search_only');
        $all = Seo::blockedAiBots('block');
        foreach (['GPTBot', 'ClaudeBot', 'Google-Extended', 'CCBot', 'MistralAI-Training'] as $bot) {
            $this->assertContains($bot, $answersOnly, $bot . ' collects training data');
        }
        foreach (['OAI-SearchBot', 'ChatGPT-User', 'Claude-SearchBot', 'Claude-User', 'PerplexityBot', 'DuckAssistBot', 'meta-webindexer', 'Amzn-SearchBot', 'MistralAI-Index'] as $bot) {
            $this->assertNotContains($bot, $answersOnly, $bot . ' answers, so "answers only" lets it in');
            $this->assertContains($bot, $all, $bot);
        }
        $this->assertSame([], array_diff($answersOnly, $all), '"disallow" is never weaker than "answers only"');
        foreach (['Googlebot', 'Bingbot', 'Applebot'] as $bot) {
            $this->assertNotContains($bot, $all, 'ordinary search stays');
        }
    }
}
