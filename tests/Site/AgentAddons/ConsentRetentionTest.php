<?php

declare(strict_types=1);

namespace Talea\Tests\Site\AgentAddons;

use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Group;

/** Cookie consent records are proof: a Claude connection can only keep them longer. The tests run in order. */
#[Group('site')]
final class ConsentRetentionTest extends SiteTestCase
{
    use AgentHelpers;

    private function stored(): ?string
    {
        $value = $this->site()->value("SELECT value FROM tl_settings WHERE name = 'cookies_log_months'");

        return $value === null ? null : (string) $value;
    }

    /** @param array<string, mixed> $settings @return array<string, mixed> the answer of update_settings */
    private function update(array $settings): array
    {
        return $this->mcpData('update_settings', ['settings' => $settings]);
    }

    private function assertRefused(string $months, string $current): void
    {
        $answer = $this->mcpRawText('update_settings', ['settings' => ['cookies_log_months' => $months]]);
        $this->assertStringContainsString('"isError":true', $answer, "$current -> $months is refused");
        $this->assertStringContainsString('administration', $answer, 'the refusal says where a shorter period is set');
        $this->assertStringContainsString("now $current", $answer, 'the refusal names the current period');
    }

    public function testTheDefaultPeriodCannotBeShortenedAndNothingOfTheCallIsSaved(): void
    {
        $this->site()->exec("DELETE FROM tl_settings WHERE name = 'cookies_log_months'");
        $before = $this->site()->settingValue('site_description');
        $footer = $this->site()->settingValue('footer_text');

        $this->assertRefused('12', '36');
        $answer = $this->mcpRawText('update_settings', ['settings' => ['site_description' => 'Not saved before', 'cookies_log_months' => 12, 'footer_text' => 'Not saved after']]);
        $this->assertStringContainsString('"isError":true', $answer);
        $this->assertSame([null, $before, $footer], [$this->stored(), $this->site()->settingValue('site_description'), $this->site()->settingValue('footer_text')], 'nothing of the call is saved');
    }

    public function testAStoredPeriodCanOnlyStayOrGetLonger(): void
    {
        $this->site()->setting('cookies_log_months', '24');
        $this->assertRefused('1', '24');
        $this->assertSame('24', $this->stored());

        foreach (['24', '36', '0'] as $months) {
            $this->assertSame($months, $this->pick($this->update(['cookies_log_months' => $months]), 'saved', 'cookies_log_months'), "$months is saved");
            $this->assertSame($months, $this->stored());
        }
        $this->assertRefused('120', '0');
        $this->assertSame('0', $this->stored(), 'without limit stays without limit');
    }

    /** A session that lengthened the period from 24 to 36 and changed the description. */
    private function lengtheningSession(string $description): int
    {
        $this->site()->setting('cookies_log_months', '24');
        $this->site()->setting('site_description', 'Before the session');
        $this->site()->exec("UPDATE tl_agent_sessions SET last_at = '2000-01-01 00:00:00'");
        $this->update(['cookies_log_months' => 36, 'site_description' => $description]);

        return (int) $this->sq('SELECT MAX(id) FROM tl_agent_sessions');
    }

    public function testUndoOverMcpLeavesTheLongerPeriodAlsoWithForce(): void
    {
        foreach ([false, true] as $force) {
            $session = $this->lengtheningSession('Changed by Claude');
            $result = json_decode($this->site()->mcpConfirmedText('undo_agent_session', ['id' => $session, 'confirm' => true, 'force' => $force]), true);

            $this->assertSame('36', $this->stored(), 'the longer period stays' . ($force ? ' (force)' : ''));
            $this->assertStringContainsString('cookies_log_months', (string) json_encode($result['conflicts'] ?? null), 'and is reported');
            $this->assertSame('Before the session', $this->site()->settingValue('site_description'), 'the rest of the session is undone');
        }
    }

    public function testUndoInTheAdministrationPutsTheShorterPeriodBack(): void
    {
        $session = $this->lengtheningSession('Changed again');
        $this->adminPost('/admin.php?module=changelog&action=undo', ['id' => $session], '/admin.php?module=changelog&action=sessions');

        $this->assertSame(['24', 'Before the session'], [$this->stored(), $this->site()->settingValue('site_description')]);
    }

    public function testTheSettingsFormStillSavesAShorterPeriod(): void
    {
        $this->site()->setting('cookies_log_months', '36');
        $this->adminPost('/admin.php?module=settings&action=save', ['tab' => 'cookies', 'cookies_mode' => 'builtin', 'cookies_log' => '1', 'cookies_log_months' => '12'], '/admin.php?module=settings&tab=cookies');

        $this->assertSame('12', $this->stored());
    }
}
