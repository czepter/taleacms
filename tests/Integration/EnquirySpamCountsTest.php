<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\App;
use Talea\Core\MonthlyReport;
use Talea\Core\Report;
use Talea\Core\Request;
use Talea\Core\SiteHealth;
use Talea\Fleet\Heartbeat;
use Talea\Tests\Support\DatabaseTestCase;

/** An enquiry recognised as spam (category = 'spam') is not an enquiry in any figure: Statistics, the monthly report, the usage file, the heartbeat. */
#[CoversClass(Report::class)]
#[CoversClass(MonthlyReport::class)]
#[CoversClass(SiteHealth::class)]
#[CoversClass(Heartbeat::class)]
final class EnquirySpamCountsTest extends DatabaseTestCase
{
    /** Two real enquiries (one still new) and three spam ones (all new) on the given day. */
    private function enquiries(string $at): void
    {
        $add = fn (string $category, int $status, string $form) => $this->db()->insert('enquiries', ['created_at' => $at, 'email' => 'a@example.com', 'data' => '[]', 'page' => '/' . strtolower($form),
            'landing_page' => '/' . strtolower($form), 'campaign' => 'utm_source=' . strtolower($form), 'referrer' => strtolower($form) . '.example', 'form' => $form, 'category' => $category, 'status' => $status]);
        $add('', 0, 'Contact');
        $add('sales', 2, 'Contact');
        for ($i = 0; $i < 3; $i++) {
            $add('spam', 0, 'Junk');
        }
    }

    private function app(): App
    {
        $app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $this->db());

        return $app;
    }

    public function testStatisticsLeaveSpamOut(): void
    {
        $this->enquiries(date('Y-m-d H:i:s'));

        $this->assertSame(2, Report::glance($this->db(), 7)['totals']['enquiries']);
        $report = Report::build($this->db(), 7);
        $this->assertSame(2, $report['totals']['enquiries']);
        $this->assertSame([['form' => 'Contact', 'enquiries' => 2]], $report['forms']);
        $this->assertSame(['/contact'], array_column($report['landing_pages'], 'path'));
        $this->assertSame(['contact.example'], array_column($report['referrers_of_enquiries'], 'site'));
        $this->assertStringNotContainsStringIgnoringCase('junk', (string) json_encode([$report['pages'], $report['campaigns']]));
    }

    public function testTheMonthlyReportTheUsageFileAndTheHeartbeatLeaveSpamOut(): void
    {
        $month = (new \DateTimeImmutable('first day of last month'))->setTime(0, 0);
        $this->enquiries($month->format('Y-m-10 10:00:00'));

        $enquiries = MonthlyReport::build($this->app(), $month)['enquiries'];
        $this->assertSame([2, 1], [$enquiries['total'], $enquiries['unanswered']]);
        $this->assertStringNotContainsStringIgnoringCase('junk', (string) json_encode($enquiries));
        $this->assertStringNotContainsString('spam', (string) json_encode($enquiries['categories']));

        $this->db()->run('UPDATE {sites} SET ready_at = ? WHERE ready_at IS NULL', [date('Y-m-d H:i:s')]); // the install's own site
        $rows = array_filter(SiteHealth::usageRows($this->db(), 'Owner', 2), fn (array $r): bool => $r[2] === $month->format('Y-m'));
        $this->assertSame([2], array_values(array_unique(array_column($rows, 6))));

        $this->db()->run('UPDATE {enquiries} SET created_at = ?', [date('Y-m-d H:i:s')]);
        $heartbeat = Heartbeat::build($this->app());
        $this->assertSame([1, 2], [$heartbeat['enquiries_unanswered'], $heartbeat['enquiries_7_days']]);
    }
}
