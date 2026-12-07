<?php
/**
 * Statistics and leads (Core\Report, 2.3).
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Stats $module
 * @var array<string, mixed> $report
 * @var list<array<string, mixed>> $experiments the running experiments (Builder\Experiments::all)
 */
$days = (int) $report['period_days'];
$chart = $report['days'];
$totals = $report['totals'];
$max = max(1, ...array_column($chart, 'views'));
$leads = fn (array $r): string => format_count((int) $r['enquiries']) . ' / ' . format_count((int) $r['signups']);
$table = function (string $title, array $rows, array $columns, string $empty = 'No data yet.', string $class = ''): void {
    echo '<div' . ($class !== '' ? ' class="' . $class . '"' : '') . '><h2>' . e(t($title)) . '</h2>';
    if ($rows === []) {
        echo '<p>' . e(t($empty)) . '</p></div>';

        return;
    }
    echo '<div class="tab-wrap"><table class="listing"><thead><tr>';
    foreach ($columns as $label => $_) {
        echo '<th scope="col"' . ($label === array_key_first($columns) ? '' : ' class="number"') . '>' . e(t($label)) . '</th>';
    }
    echo '</tr></thead><tbody>';
    foreach ($rows as $row) {
        echo '<tr>';
        foreach ($columns as $label => $cell) {
            echo '<td' . ($label === array_key_first($columns) ? '' : ' class="number"') . '>' . $cell($row) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div></div>';
};
$percent = fn (?float $p): string => $p === null ? '–' : e(format_count($p, 1)) . ' %';
// real-user speed (Core\WebVitals): the p75 value with Google's rating as a badge, marked as not yet meaningful below WebVitals::RATE_FROM measurements
$ratingBadge = ['good' => ['badge-published', 'good'], 'needs_improvement' => ['badge-draft', 'needs improvement'], 'poor' => ['badge-error', 'poor']];
$vital = function (array $r, string $metric, callable $format) use ($ratingBadge): string {
    if ($r[$metric . '_p75'] === null) {
        return '–';
    }
    [$class, $label] = $ratingBadge[$r[$metric . '_rating']] ?? ['', $r[$metric . '_rating']];
    $tentative = $r[$metric . '_tentative'] ? ' <span class="badge" title="' . e(t('Fewer than %s measurements: one unusual page view can decide this value.', \Talea\Core\WebVitals::RATE_FROM)) . '">' . e(t('not yet meaningful')) . '</span>' : '';

    return e($format((float) $r[$metric . '_p75'])) . ' <span class="badge ' . $class . '">' . e(t($label)) . '</span>' . $tentative;
};
?>
<div class="stats-head">
<p class="small-text"><?= e(t('Counted without cookies')) ?></p>
<nav class="tabs" aria-label="<?= e(t('Period')) ?>">
<?php foreach (Talea\Core\Report::PERIODS as $d): ?>
	<a href="<?= e($module->url('', ['days' => $d])) ?>"<?= $days === $d ? ' class="active" aria-current="page"' : '' ?>><?= e(t('%s days', $d)) ?></a>
<?php endforeach ?>
</nav>
</div>
<div class="tiles">
	<div class="tiles-item"><strong><?= format_count((int) $totals['visits']) ?></strong><span><?= e(t('Visits')) ?></span></div>
	<div class="tiles-item"><strong><?= format_count((int) $totals['views']) ?></strong><span><?= e(t('Page views')) ?></span></div>
	<div class="tiles-item"><strong><?= format_count((int) $totals['enquiries'] + (int) $totals['signups']) ?></strong><span><?= e(t('Leads (enquiries and sign-ups)')) ?></span></div>
	<div class="tiles-item"><strong><?= $percent($totals['conversion']) ?></strong><span><?= e(t('Visits that became a lead')) ?></span></div>
	<div class="tiles-item"><strong><?= format_count(Talea\Core\Conversions::total($report['contact_clicks'])) ?></strong><span><?= e(t('Contact clicks (calls, e-mails, WhatsApp)')) ?></span></div>
</div>
<?php $countingSince = $report['counting_since']; ?>
<?php if ($countingSince !== null): ?>
<p class="small-text stats-counting"><?= e(Talea\Front\Stats::countingNote($countingSince)) ?></p>
<?php endif ?>
<?php $peak = array_reduce($chart, fn (?array $best, array $h): array => $best === null || $h['views'] > $best['views'] ? $h : $best); ?>
<figure class="stats-chart">
<figcaption><?= e(t('Page views and visits by day')) ?></figcaption>
<div class="chart" role="group" aria-label="<?= e(t('Bar chart of page views by day')) ?>" aria-describedby="stats-chart-summary">
<?php foreach ($chart as $h): ?>
<?php $dayLabel = t('%s: %s page views, %s visits', format_date($h['day']), $h['views'], $h['visits']) . ($h['enquiries'] + $h['signups'] > 0 ? ', ' . t('%s leads', $h['enquiries'] + $h['signups']) : ''); ?>
	<div class="chart-column"<?= $h['day'] === $countingSince ? ' data-counting-change' : '' ?> role="img" data-tip="<?= e($dayLabel) ?>" aria-label="<?= e($dayLabel) ?>" tabindex="0"><i data-tip-anchor style="height:<?= round($h['views'] / $max * 100, 1) ?>%"><b style="height:<?= $h['views'] > 0 ? round($h['visits'] / $h['views'] * 100, 1) : 0 ?>%"></b></i></div>
<?php endforeach ?>
</div>
<p class="visually-hidden" id="stats-chart-summary"><?= e(t('%s to %s: %s page views and %s visits in all; the most page views on %s (%s).', format_date($chart[0]['day']), format_date($chart[count($chart) - 1]['day']), format_count(array_sum(array_column($chart, 'views'))), format_count(array_sum(array_column($chart, 'visits'))), format_date((string) $peak['day']), format_count((int) $peak['views']))) ?></p>
<p class="small-text"><?= e(format_date($chart[0]['day'])) ?> – <?= e(format_date($chart[count($chart) - 1]['day'])) ?> · <?= e(t('the light part of each bar is page views, the dark part visits. Measurement uses no cookies and stores no IP addresses; bots are not counted.')) ?></p>
</figure>
<?php if ($experiments !== []): ?>
<section class="stats-experiments" aria-labelledby="stats-experiments-heading">
	<h2 id="stats-experiments-heading"><?= e(t('Running experiments')) ?></h2>
	<ul>
<?php foreach ($experiments as $x): ?>
		<li><a href="<?= e($app->url('admin.php?module=experiments&action=show&id=' . $x['public_id'])) ?>"><strong><?= e($x['name']) ?></strong></a> <span class="small-text"><?= e($x['page_title']) ?></span></li>
<?php endforeach ?>
	</ul>
</section>
<?php endif ?>

<div class="stats-tables">
<?php
$table('Pages that bring leads', $report['pages'], [
    'Page' => fn (array $r): string => '<a href="' . e($r['path']) . '" target="_blank" rel="noopener">' . e($r['path']) . '</a>',
    'Views' => fn (array $r): string => format_count((int) $r['views']),
    'Enquiries / sign-ups' => $leads,
    'Conversion' => fn (array $r): string => $percent($r['conversion']),
    // contact clicks (Core\Conversions): a visitor who clicks the number three times is one call
    'Calls / e-mails / WhatsApp' => fn (array $r): string => format_count((int) $r['calls']) . ' / ' . format_count((int) $r['emails']) . ' / ' . format_count((int) $r['whatsapp']),
], 'No data yet.', 'stats-wide'); // five columns take the whole row (3.1.1)
$table('Real-user speed (Core Web Vitals)', $report['web_vitals'], [
    'Page' => fn (array $r): string => '<a href="' . e($r['path']) . '" target="_blank" rel="noopener">' . e($r['path']) . '</a>',
    'Measurements' => fn (array $r): string => format_count((int) $r['samples']),
    'LCP' => fn (array $r): string => $vital($r, 'lcp', fn (float $v): string => format_count($v / 1000, 1) . ' s'),
    'CLS' => fn (array $r): string => $vital($r, 'cls', fn (float $v): string => rtrim(rtrim(format_count($v, 3), '0'), ',.')),
    'INP' => fn (array $r): string => $vital($r, 'inp', fn (float $v): string => format_count($v) . ' ms'),
], 'No measurements yet – they arrive from visitors’ browsers while the statistics are on.', 'stats-wide');
$table('Campaigns', $report['campaigns'], [
    'Campaign (source / medium / name)' => fn (array $r): string => e($r['campaign']),
    'Visits' => fn (array $r): string => format_count((int) $r['visits']),
    'Enquiries / sign-ups' => $leads,
], 'No visits from links with utm parameters yet.');
$table('First pages of visits that brought a lead', $report['landing_pages'], [
    'Page' => fn (array $r): string => e($r['path']),
    'Enquiries / sign-ups' => $leads,
], 'Known only for visitors who allowed marketing cookies in the cookie bar.');
$table('Where visitors come from', $report['referrers'], [
    'Site' => fn (array $r): string => e($r['site']),
    'Visits' => fn (array $r): string => format_count((int) $r['visits']),
]);
$table('Devices', $report['devices'], [
    'Device' => fn (array $r): string => e(t(['phone' => 'Phone', 'tablet' => 'Tablet', 'computer' => 'Computer'][$r['device']] ?? $r['device'])),
    'Visits' => fn (array $r): string => format_count((int) $r['visits']),
]);
$table('Pop-ups', $report['popups'], [
    'Pop-up' => fn (array $r): string => e($r['popup']) . ($r['active'] ? '' : ' <span class="badge">' . e(t('inactive')) . '</span>'),
    'Views' => fn (array $r): string => format_count((int) $r['views']),
    'Conversions' => fn (array $r): string => format_count((int) $r['conversions']),
    'Conversion' => fn (array $r): string => $percent($r['conversion']),
], 'The site has no pop-ups.');
$table('Most read news', $report['news'], [
    'News item' => fn (array $r): string => '<a href="' . e($app->url('admin.php?module=news&action=edit&id=' . $r['id'])) . '">' . e($r['title']) . '</a>',
    'Views' => fn (array $r): string => format_count((int) $r['views']),
]);
// what visitors search for on the site (Core\SearchStats): only the words, without cookies
$table('Searched on the site', $report['site_searches']['terms'], [
    'Search term' => fn (array $r): string => e($r['term']),
    'Searches' => fn (array $r): string => format_count((int) $r['searches']),
], 'Nobody has searched the site yet.');
$table('Searched on the site without a result', $report['site_searches']['empty'], [
    'Search term' => fn (array $r): string => e($r['term']),
    'Searches' => fn (array $r): string => format_count((int) $r['searches']),
], 'Every search found something.');
// search engines (2.13, Core\SearchData): per connected engine the latest 28-day snapshot of the period – queries, pages, Google's sitemaps
$searchTitles = ['google' => ['Top queries (Google)', 'Top pages (Google)'], 'bing' => ['Top queries (Bing)', 'Top pages (Bing)']];
$searchColumns = fn (string $label, string $key): array => [
    $label => fn (array $r): string => $key === 'page' ? '<a href="' . e($r[$key]) . '" target="_blank" rel="noopener">' . e($r[$key]) . '</a>' : e($r[$key]),
    'Clicks' => fn (array $r): string => format_count((int) $r['clicks']),
    'Impressions' => fn (array $r): string => format_count((int) $r['impressions']),
    'CTR' => fn (array $r): string => $percent((float) $r['ctr']),
    'Position' => fn (array $r): string => format_count((float) $r['position'], 1),
];
$searchDays = [];
foreach ($report['search'] as $engine => $data) {
    if ($data === null || !isset($searchTitles[$engine])) {
        continue;
    }
    $searchDays[] = ($engine === 'google' ? 'Google' : 'Bing') . ' ' . format_date((string) $data['day']);
    $table($searchTitles[$engine][0], $data['queries'], $searchColumns('Query', 'query'), 'No queries in this snapshot yet.', 'stats-wide');
    $table($searchTitles[$engine][1], $data['pages'], $searchColumns('Page', 'page'), 'No pages in this snapshot yet.', 'stats-wide');
    if (isset($data['sitemaps'])) {
        $table('Sitemaps (Google)', $data['sitemaps'], [
            'Sitemap' => fn (array $r): string => e($r['path']),
            'Submitted' => fn (array $r): string => format_count((int) $r['submitted']),
            'Indexed' => fn (array $r): string => format_count((int) $r['indexed']),
        ], 'Search Console has no sitemap of this site yet.');
    }
}
if ($searchDays === []) {
    $table('Search engines', [], [], 'Connect Google Search Console or Bing Webmaster Tools in Administration → Connections; the queries and pages arrive with the daily job.');
}
?>
</div>
<?php if ($searchDays !== []): ?><p class="small-text"><?= e(t('Search engines: the latest snapshot of the period (%s), each covering the 28 days before it; the position is the average place in the results, 1 = first.', implode(', ', $searchDays))) ?></p><?php endif ?>
<p class="small-text"><?= e(t('Searches on the site are counted as the words only, without cookies and without anything about the visitor, and kept for 400 days; searches by signed-in people are not counted.')) ?></p>
<p class="small-text"><?= e(t('Pop-up counters run since the pop-up was made or reset. Claude reads the same report with get_stats.')) ?> <?= e(t('Contact clicks: a click on a phone number, an e-mail address or a WhatsApp link counts as a lead once per visitor, page and day – without cookies.')) ?> <?= e(t('Speed: the 75th percentile of what real visitors experienced – loading of the main content (LCP, good up to 2.5 s), layout shifts (CLS, good up to 0.1) and the response to interaction (INP, good up to 200 ms); values are the upper edge of a histogram bucket, so they never flatter.')) ?></p>
