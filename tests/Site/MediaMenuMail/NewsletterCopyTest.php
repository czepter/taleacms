<?php

declare(strict_types=1);

namespace Talea\Tests\Site\MediaMenuMail;

use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Group;

/** Saving a newsletter keeps every chosen news item in its order, however old; a newsletter duplicates as a new draft. */
#[Group('site')]
final class NewsletterCopyTest extends SiteTestCase
{
    private function newsItem(string $title, int $daysAgo): int
    {
        $site = $this->site();
        $answer = $site->mcp('create_news', ['title' => $title, 'category' => 'General', 'text' => '<p>Text.</p>', 'publish' => true]);
        $id = (int) $site->value('SELECT news_id FROM tl_news WHERE title = ?', [$title]);
        $this->assertGreaterThan(0, $id, (string) json_encode($answer));
        $site->exec("UPDATE tl_news SET published_at = NOW() - INTERVAL $daysAgo DAY WHERE news_id = ?", [$id]);

        return $id;
    }

    public function testChosenNewsStayAndADuplicateLeavesOutTheUnpublished(): void
    {
        $site = $this->site();
        $site->setting('extensions', 'news,newsletter_signup,claude');
        $site->mcp('create_category', ['name' => 'General']);
        $oldest = $this->newsItem('The oldest one', 500);
        $older = $this->newsItem('An older one', 400);
        for ($i = 1; $i <= 41; $i++) {
            $this->newsItem("Filler $i", $i);
        }
        $newest = $this->newsItem('The newest one', 0);
        $public = fn (int $id): string => $site->publicId('news', $id);
        $stored = fn (string $subject): string => (string) $site->value('SELECT news_ids FROM tl_newsletters WHERE subject = ?', [$subject]);

        // chosen in an order of their own, two of them far outside the 40 newest
        $site->mcp('draft_newsletter', ['subject' => 'Old stories', 'intro' => 'Hello.', 'news_mode' => 'chosen', 'news_ids' => [$public($older), $public($newest), $public($oldest)]]);
        $this->assertSame("$older,$newest,$oldest", $stored('Old stories'));
        $id = $site->publicId('newsletters', (int) $site->value("SELECT id FROM tl_newsletters WHERE subject = 'Old stories'"));
        $form = $this->assertPage('/admin.php?module=newsletters&action=edit&id=' . $id, 200, 'The oldest one');

        // what the browser sends: the ticked boxes in the order they stand on the page
        preg_match_all('/<input type="checkbox" name="news_ids\[\]" value="([^"]+)" checked>/', $form->body, $ticked);
        $this->assertSame([$public($older), $public($newest), $public($oldest)], $ticked[1], 'the chosen ones come first, in their order');
        $this->adminPost('/admin.php?module=newsletters&action=save', ['id' => $id, 'subject' => 'Old stories', 'intro' => 'Hello.', 'news_mode' => 'chosen', 'news_ids' => $ticked[1]], '/admin.php?module=newsletters&action=edit&id=' . $id);
        $this->assertSame("$older,$newest,$oldest", $stored('Old stories'), 'saving keeps them and their order');

        // a sent one duplicates as a draft; the item that is not published any more is left out and the page says so
        $site->exec("UPDATE tl_newsletters SET status = 'sent', finished_at = NOW(), recipients = 3, sent_count = 3 WHERE subject = 'Old stories'");
        $site->exec('UPDATE tl_news SET visible = FALSE WHERE news_id = ?', [$newest]);
        $this->assertPage('/admin.php?module=newsletters', 200, 'Duplicate as a new draft');
        $copy = $this->adminPost('/admin.php?module=newsletters&action=duplicate', ['id' => $id], '/admin.php?module=newsletters&action=edit&id=' . $id);
        $this->assertStringContainsString('action=edit', str_replace('admin/newsletters/edit', 'action=edit', $copy->redirect), 'the copy opens');
        $row = $site->rows("SELECT status, news_ids, intro, recipients, sent_count, finished_at FROM tl_newsletters WHERE subject = 'Old stories' ORDER BY id DESC LIMIT 1")[0];
        $this->assertSame(['draft', "$older,$oldest", 'Hello.', 0, 0, null], [$row['status'], $row['news_ids'], $row['intro'], (int) $row['recipients'], (int) $row['sent_count'], $row['finished_at']]);
        $this->assertStringContainsString('were left out of the copy', $site->admin()->get($copy->redirect)->body);

        // the same over MCP, with a change of its own
        $result = $site->mcpResult('draft_newsletter', ['copy_of' => $id, 'subject' => 'Old stories again']);
        $this->assertStringContainsString('left out', implode(' ', $result['notes'] ?? []));
        $this->assertSame("$older,$oldest", $stored('Old stories again'));
    }
}
