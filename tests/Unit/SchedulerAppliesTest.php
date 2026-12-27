<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Talea\Core\Mailing;
use Talea\Core\Scheduler;
use Talea\Tests\Support\FakeSettings;

#[CoversClass(Scheduler::class)]
final class SchedulerAppliesTest extends TestCase
{
    public function testGatesElevenDisabledJobsAndKeepsInvariantJobsActive(): void
    {
        $minimal = FakeSettings::site([
            'extensions' => '-',
            'remote_backup' => 'off',
            'backup_media' => '1',
            'link_check' => '0',
            'alerts_enabled' => '0',
            'triage_assistant' => '0',
            'ai_key' => '',
            'report_monthly' => '0',
            'page_cache' => '0',
            'newsletter_service' => '',
            'newsletter_key' => '',
            'newsletter_list' => '',
            'newsletter_webhook' => '',
            'newsletter_previous' => '',
            'imported_recheck' => '',
            'auto_backups' => '0',
            'redirect_auto' => '0',
            'indexnow' => '0',
        ]);

        // All 11 gated jobs are skipped when their features are disabled.
        foreach ([
            'media_sync',
            'links',
            'alerts',
            'triage',
            'monthly_report',
            'booking_reminders',
            'agent_runs',
            'sites_cleanup',
            'page_cache',
            'newsletter_sync',
            'import_recheck',
        ] as $job) {
            $this->assertFalse(Scheduler::applies($job, $minimal), "disabled job $job must be gated");
        }

        // Jobs with post-disable cleanup or explicit invariants stay ungated (including registration_reminders,
        // because existing open course registrations can still be answered when enquiries is switched off).
        foreach ([
            'backup',
            'redirects',
            'indexnow',
            'newsletter_mailing',
            'registration_reminders',
            'reservation_requests',
            'notices',
        ] as $job) {
            $this->assertTrue(Scheduler::applies($job, $minimal), "invariant job $job must stay active");
        }

        $this->assertSame(0, Scheduler::JOBS['import_recheck'][0], 'import_recheck keeps interval 0');
        $this->assertSame(900, Scheduler::JOBS['cleanup'][0], 'cleanup runs on a 15-minute cadence');
    }

    public function testGatedJobsActivateWhenTheirConditionsAreMet(): void
    {
        $enabled = FakeSettings::site([
            'extensions' => 'enquiries,assistant,bookings,claude',
            'remote_backup' => 's3',
            'backup_host' => 's3.example.test',
            'backup_media' => '1',
            'link_check' => '1',
            'alerts_enabled' => '1',
            'triage_assistant' => '1',
            'ai_key' => 'test-key',
            'report_monthly' => '1',
            'booking_reminder_hours' => '0',
            'page_cache' => '1',
            'newsletter_service' => 'webhook',
            'newsletter_key' => '',
            'newsletter_list' => '',
            'newsletter_webhook' => 'https://hooks.example.test/newsletter',
            'newsletter_previous' => '',
            'imported_recheck' => (string) json_encode(['after' => null, 'checked' => 0, 'changed' => 0, 'done' => false]),
        ]);

        $this->assertTrue(Scheduler::applies('media_sync', $enabled));
        $this->assertSame(function_exists('curl_init'), Scheduler::applies('links', $enabled));
        $this->assertTrue(Scheduler::applies('alerts', $enabled));
        $this->assertTrue(Scheduler::applies('triage', $enabled));
        $this->assertTrue(Scheduler::applies('monthly_report', $enabled));
        $this->assertTrue(Scheduler::applies('booking_reminders', $enabled), 'booking_reminders stays active when Booking::isOn() even with booking_reminder_hours = 0');
        $this->assertTrue(Scheduler::applies('agent_runs', $enabled));
        $this->assertTrue(Scheduler::applies('page_cache', $enabled));
        $this->assertTrue(Scheduler::applies('newsletter_sync', $enabled));
        $this->assertTrue(Scheduler::applies('import_recheck', $enabled));

        // media_sync requires backup_media = 1 as well as RemoteBackup::isOn().
        $this->assertFalse(Scheduler::applies('media_sync', FakeSettings::site([
            'remote_backup' => 's3',
            'backup_host' => 's3.example.test',
            'backup_media' => '0',
        ])));

        // triage requires enquiries + assistant + triage_assistant + non-empty ai_key.
        $this->assertFalse(Scheduler::applies('triage', FakeSettings::site([
            'extensions' => 'enquiries,assistant',
            'triage_assistant' => '1',
            'ai_key' => '',
        ])));
        $this->assertFalse(Scheduler::applies('triage', FakeSettings::site([
            'extensions' => 'enquiries',
            'triage_assistant' => '1',
            'ai_key' => 'test-key',
        ])));

        // newsletter_sync stays active while newsletter_previous is non-empty so waiting remove:N unsubscribes drain.
        $this->assertTrue(Scheduler::applies('newsletter_sync', FakeSettings::site([
            'newsletter_service' => '',
            'newsletter_key' => '',
            'newsletter_list' => '',
            'newsletter_webhook' => '',
            'newsletter_previous' => '{"1":{"service":"webhook","webhook":"https://old.example.test"}}',
        ])), 'newsletter_sync remains active while newsletter_previous holds pending removals');

        // import_recheck turns off once done = true.
        $this->assertFalse(Scheduler::applies('import_recheck', FakeSettings::site([
            'imported_recheck' => (string) json_encode(['after' => null, 'checked' => 5, 'changed' => 0, 'done' => true]),
        ])));

        // sites_cleanup follows Sites::enabled() (TALEA_MULTISITE).
        putenv('TALEA_MULTISITE=1');
        try {
            $this->assertTrue(Scheduler::applies('sites_cleanup', $enabled));
        } finally {
            putenv('TALEA_MULTISITE');
        }
        $this->assertFalse(Scheduler::applies('sites_cleanup', $enabled));
    }

    public function testCronActiveFollowsMailingCronThreshold(): void
    {
        $now = time();
        $this->assertFalse(Scheduler::cronActive(FakeSettings::site(['tasks_last_run' => '0'])), 'unset cron is inactive');
        $this->assertTrue(Scheduler::cronActive(FakeSettings::site(['tasks_last_run' => (string) ($now - 300)])), 'recent cron run is active');
        $this->assertTrue(Scheduler::cronActive(FakeSettings::site(['tasks_last_run' => (string) ($now - Mailing::CRON_MINUTES * 60)])), 'cron run at the threshold is active');
        $this->assertFalse(Scheduler::cronActive(FakeSettings::site(['tasks_last_run' => (string) ($now - Mailing::CRON_MINUTES * 60 - 60)])), 'stale cron run is inactive');
    }
}
