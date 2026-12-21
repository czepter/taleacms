<?php
/**
 * The day list of the table reservations: the day with its seats, the requests waiting over all days, and the reservations by time slot.
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Reservations $module
 * @var string $csrf
 * @var string $date the day shown (Y-m-d)
 * @var string $today
 * @var string $area the area filter (public id, '' = all)
 * @var bool $hide hide cancelled, declined, expired and withdrawn
 * @var string $search
 * @var list<array<string, mixed>> $areas the active areas
 * @var list<array{area: string, name: string, capacity: int, reservations: int, guests: int, taken: int}> $summary
 * @var list<array<string, mixed>> $rows
 * @var int $open requests waiting for an answer, over all days
 * @var array<string, mixed>|null $undo the reservation just marked as arrived or no-show
 * @var bool $isAdmin
 * @var bool $multi more than one area
 */
$keep = array_filter(['date' => $date, 'area' => $area, 'search' => $search, 'hide' => $hide ? '' : '0'], fn (string $v): bool => $v !== '');
$step = fn (string $modify): string => (new DateTimeImmutable($date))->modify($modify)->format('Y-m-d');
$link = fn (string $day): string => $module->url('', ['date' => $day] + array_diff_key($keep, ['date' => 1]));
echo $app->view->render('admin/list/head', ['count' => $open > 0 ? t('%d open', $open) : null, 'links' => $isAdmin ? [[$module->url('areas'), t('Areas and days off')]] : [],
    'primary' => $areas === [] ? null : [$module->url('new', ['date' => $date] + array_diff_key($keep, ['date' => 1, 'search' => 1, 'hide' => 1])), t('Add reservation')]]);
if ($areas === []): ?>
<?= $app->view->render('admin/empty', ['icon' => 'booking', 'heading' => t('Set up the reservations first.'), 'text' => $isAdmin ? t('Add an area (dining room, terrace, bar) with its seats and opening hours. Then put the reservation element on a page.') : t('An administrator has to add an area with its seats and opening hours first.'),
    'action' => $isAdmin ? [$module->url('area_edit'), t('Add an area')] : null]) ?>
<?php return; endif ?>
<?php if ($undo !== null): ?>
<div class="notice notice-ok res-undo" role="status" data-autohide="<?= Talea\Admin\Modules\Reservations::undoMilliseconds() ?>"><?= e($undo['status'] === 'no_show' ? t('Marked as no-show.') : t('Marked as arrived.')) ?>
	<form class="inline" method="post" action="<?= e($module->url('undo')) ?>"><?= $csrf ?><input type="hidden" name="id" value="<?= e((string) $undo['public_id']) ?>"><?php foreach ($keep as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach ?><button class="navigation res-btn" type="submit" aria-label="<?= e(t('Undo: %s', (string) $undo['name'])) ?>"><?= e(t('Undo')) ?></button></form></div>
<?php endif ?>
<?php if ($open > 0): ?>
<p class="notice notice-warning" role="status"><a href="<?= e($module->url('requests')) ?>"><?= e(t('Open requests (%d)', $open)) ?></a> <?= e(t('Guests wait for your answer.')) ?></p>
<?php endif ?>
<nav class="res-days" aria-label="<?= e(t('Day')) ?>">
	<a class="navigation res-btn" href="<?= e($link($step('-1 day'))) ?>" aria-label="<?= e(t('Previous day')) ?>">←</a>
	<a class="navigation res-btn" href="<?= e($link($today)) ?>"<?= $date === $today ? ' aria-current="date"' : '' ?>><?= e(t('Today')) ?></a>
	<a class="navigation res-btn" href="<?= e($link($step('+1 day'))) ?>" aria-label="<?= e(t('Next day')) ?>">→</a>
	<h2 class="res-date"><?= e(format_date_long($date)) ?></h2>
</nav>
<?php
$filters = '<input type="date" name="date" value="' . e($date) . '" aria-label="' . e(t('Date')) . '" data-submit-on-change required>';
if ($multi) {
    $filters .= '<select name="area" aria-label="' . e(t('Area')) . '" data-submit-on-change><option value="">' . e(t('all areas')) . '</option>';
    foreach ($areas as $a) {
        $filters .= '<option value="' . e($a['public_id']) . '"' . ($area === $a['public_id'] ? ' selected' : '') . '>' . e($a['name']) . '</option>';
    }
    $filters .= '</select>';
}
$filters .= '<label class="res-check"><input type="hidden" name="hide" value="0"><input type="checkbox" name="hide" value="1"' . ($hide ? ' checked' : '') . ' data-submit-on-change> ' . e(t('Hide cancelled')) . '</label>';
echo $app->view->render('admin/list/toolbar', ['tabsLabel' => t('Reservations'), 'tabs' => [], 'action' => $app->url('admin.php'), 'hidden' => ['module' => 'reservations'], 'filters' => $filters,
    'search' => ['name' => 'search', 'value' => $search, 'placeholder' => t('Search by name'), 'label' => t('Search by name')]]);
?>
<ul class="res-summary" aria-label="<?= e(t('Seats')) ?>">
<?php foreach ($summary as $s): ?>
	<li><?= $multi ? '<strong>' . e($s['name']) . '</strong> · ' : '' ?><?= e($date === $today ? t('Today') : format_date($date)) ?>: <?= e(t('%d of %d seats taken', $s['taken'], $s['capacity'])) ?> · <?= e($s['reservations'] === 1 ? t('1 reservation') : t('%d reservations', $s['reservations'])) ?></li>
<?php endforeach ?>
</ul>
<?php if ($rows === []): ?>
<?= $app->view->render('admin/empty', ['icon' => 'booking', 'heading' => t('There are no reservations for this day yet.'), 'text' => '', 'action' => [$module->url('new', ['date' => $date]), t('Add reservation')]]) ?>
<?php else:
    $slots = [];
    foreach ($rows as $r) {
        $slots[substr((string) $r['starts_at'], 11, 5)][] = $r;
    }
    foreach ($slots as $time => $group): ?>
<section class="res-slot" aria-labelledby="slot-<?= e(str_replace(':', '', (string) $time)) ?>">
	<h3 id="slot-<?= e(str_replace(':', '', (string) $time)) ?>"><?= e((string) $time) ?></h3>
	<ul class="res-list">
<?php foreach ($group as $r): ?>
		<?= $app->view->render('admin/reservations/row', ['app' => $app, 'r' => $r, 'keep' => $keep, 'csrf' => $csrf, 'module' => $module, 'multi' => $multi, 'from' => '']) ?>
<?php endforeach ?>
	</ul>
</section>
<?php endforeach ?>
<?php endif ?>
