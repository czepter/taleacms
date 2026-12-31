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
        $db = $this->app->db();
        $months = ReportArchive::months($db);
        $first = $months === [] ? ReportArchive::firstAvailableMonth($db) : null;
        $firstLabel = $first !== null ? (\Talea\Core\MonthlyReport::MONTHS[(int) substr($first, 5, 2)] ?? 'January') . ' ' . substr($first, 0, 4) : null;

        return [
            'reports' => $months,
            'kept_months' => ReportArchive::KEEP_MONTHS,
            'next' => $months === []
                ? ($firstLabel !== null
                    ? 'No report is stored yet: the first report will appear in early ' . $firstLabel . '.'
                    : 'No report is stored yet: the background jobs store the previous month within an hour once a month has turned.')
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
        if (isset($report['sites']) && is_array($report['sites'])) {
            $auth = $this->app->auth();
            $effective = \Talea\Core\ClaudeConnection::effectiveSiteIds($this->app->db(), $auth->user(), $auth->connectionAllowedSites());
            if ($effective !== null) {
                $allowed = array_flip($effective);
                $report['sites'] = array_values(array_filter(
                    $report['sites'],
                    static fn (mixed $entry): bool => is_array($entry) && is_int($entry['site_id'] ?? null) && isset($allowed[$entry['site_id']]),
                ));
            }
            $report['sites'] = array_values(array_map(static function (mixed $entry): mixed {
                if (is_array($entry)) {
                    unset($entry['site_id']);
                }

                return $entry;
            }, $report['sites']));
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
