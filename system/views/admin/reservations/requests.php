<?php
/**
 * The requests that wait for an answer, over all days: the nearest table first.
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Reservations $module
 * @var string $csrf
 * @var list<array<string, mixed>> $rows
 * @var bool $multi
 */
?>
<p class="navigation-row"><a class="navigation" href="<?= e($module->url()) ?>">← <?= e(t('Reservations')) ?></a></p>
<?php if ($rows === []): ?>
<?= $app->view->render('admin/empty', ['icon' => 'booking', 'heading' => t('No requests are waiting.'), 'text' => t('A request from a large party appears here until you accept or decline it.'), 'action' => [$module->url(), t('Back to the day list')]]) ?>
<?php else: ?>
<ul class="res-list">
<?php foreach ($rows as $r): ?>
	<?= $app->view->render('admin/reservations/row', ['app' => $app, 'r' => $r + ['expired' => false], 'keep' => ['date' => substr((string) $r['starts_at'], 0, 10)], 'csrf' => $csrf, 'module' => $module, 'multi' => $multi, 'from' => 'requests']) ?>
<?php endforeach ?>
</ul>
<?php endif ?>
