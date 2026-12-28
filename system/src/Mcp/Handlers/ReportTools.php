<?php

declare(strict_types=1);

namespace Talea\Mcp\Handlers;

use Talea\Core\ReportArchive;

/**
 * The archive of the monthly reports over MCP (#161, Core\ReportArchive): which months are stored and one month's data – the
 * same JSON Settings → Reports prints. Administrators only, like the Settings. Part of Mcp\Tools.
 *
 * @phpstan-ignore trait.unused
 */
trait ReportTools
{
    /** list_monthly_reports */
    private function toolListMonthlyReports(string $name, array $a): mixed
    {
        $this->onlyAdministratorsReadReports();
        $months = ReportArchive::months($this->app->db());

        return [
            'reports' => $months,
            'kept_months' => ReportArchive::KEEP_MONTHS,
            'next' => $months === [] ? 'No report is stored yet: the background jobs store the previous month within an hour once a month has turned.'
                : 'get_monthly_report with a month gives its data and the printable page (print_url) to share with the user.',
        ];
    }

    /** get_monthly_report */
    private function toolGetMonthlyReport(string $name, array $a): mixed
    {
        $this->onlyAdministratorsReadReports();
        $month = trim((string) ($a['month'] ?? ''));
        if (preg_match(ReportArchive::MONTH_PATTERN, $month) !== 1) {
            throw new \InvalidArgumentException('month must be YYYY-MM (list_monthly_reports lists the stored months).');
        }
        $stored = ReportArchive::get($this->app->db(), $month) ?? throw new \InvalidArgumentException('No report is stored for ' . $month . ' – list_monthly_reports lists the stored months.');
        $report = $stored['data'];
        $auth = $this->app->auth();
        $effective = \Talea\Core\ClaudeConnection::effectiveSiteIds($this->app->db(), $auth->user(), $auth->connectionAllowedSites());
        if ($effective !== null && isset($report['sites']) && is_array($report['sites'])) {
            $allowed = array_flip($effective);
            $allowedNames = [];
            foreach (\Talea\Core\Sites::overview($this->app->db(), false) as $site) {
                if (isset($allowed[(int) $site['site_id']])) {
                    $allowedNames[(string) $site['name']] = true;
                }
            }
            $report['sites'] = array_values(array_filter(
                $report['sites'],
                static fn (mixed $entry): bool => is_array($entry) && isset($allowedNames[(string) ($entry['name'] ?? '')]),
            ));
        }

        return [
            'id' => $stored['id'], 'month' => $stored['month'], 'created_at' => $stored['created_at'],
            'print_url' => $this->app->request->origin() . $this->app->url('admin.php?module=settings&action=report_view&month=' . $stored['month']),
            'report' => $report,
        ] + \Talea\Mcp\Untrusted::mark(['report']); // the same referrers, landing pages, campaigns and search terms as get_stats
    }

    private function onlyAdministratorsReadReports(): void
    {
        if (!$this->app->auth()->isAdmin()) {
            throw new \DomainException('The monthly reports are for administrators (Settings → Reports).');
        }
    }
}
