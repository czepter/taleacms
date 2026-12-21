<?php
/**
 * The set-up of the table reservations: the areas (dining room, terrace, bar) and the days off.
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Reservations $module
 * @var string $csrf
 * @var list<array<string, mixed>> $areas
 * @var array<string, string> $previews area public id => "Friday 19:00: 60 seats, 14 taken"
 * @var list<array{public_id: string, area: ?string, from: string, to: string, note: string}> $offs
 * @var array<string, string> $names area public id => name
 */
echo $app->view->render('admin/list/head', ['count' => null, 'links' => [[$module->url(), t('Day list')]], 'primary' => [$module->url('area_edit'), t('Add an area')]]);
?>
<?php if ($areas === []): ?>
<?= $app->view->render('admin/empty', ['icon' => 'booking', 'heading' => t('No area yet.'), 'text' => t('An area is a room or a part of the restaurant with its own seats and opening hours.'), 'action' => [$module->url('area_edit'), t('Add an area')]]) ?>
<?php else: ?>
<ul class="res-list" aria-label="<?= e(t('Areas')) ?>">
<?php foreach ($areas as $a): ?>
	<li class="res-row<?= $a['active'] ? '' : ' res-off' ?>">
		<div class="res-main">
			<p class="res-who"><strong><?= e($a['name']) ?></strong> <span class="res-party"><?= e(t('%d seats at the same time', $a['capacity'])) ?></span></p>
			<p class="res-meta"><?= $app->view->render('admin/list/status', ['kind' => $a['active'] ? 'live' : 'off', 'label' => $a['active'] ? t('Takes reservations') : t('Switched off')]) ?></p>
<?php if (($previews[$a['public_id']] ?? '') !== ''): ?><p class="res-note"><?= e($previews[$a['public_id']]) ?></p><?php endif ?>
		</div>
		<div class="res-actions">
			<a class="navigation res-btn" href="<?= e($module->url('area_edit', ['id' => $a['public_id']])) ?>" aria-label="<?= e(t('Edit: %s', $a['name'])) ?>"><?= e(t('Edit')) ?></a>
			<form class="inline" method="post" action="<?= e($module->url('area_delete')) ?>"><?= $csrf ?><input type="hidden" name="id" value="<?= e($a['public_id']) ?>"><button class="navigation res-btn danger" type="submit" aria-label="<?= e(t('Delete: %s', $a['name'])) ?>" data-confirm="<?= e(t('Delete the area %s? An area with reservations is switched off instead.', $a['name'])) ?>" data-confirm-no="<?= e(t('Keep')) ?>"><?= e(t('Delete')) ?></button></form>
		</div>
	</li>
<?php endforeach ?>
</ul>
<?php endif ?>
<h2 class="res-heading"><?= e(t('Closed days')) ?></h2>
<?php if ($offs === []): ?><p class="small-text"><?= e(t('No closed days are planned.')) ?></p><?php else: ?>
<ul class="res-list" aria-label="<?= e(t('Closed days')) ?>">
<?php foreach ($offs as $o): $name = $o['area'] === null ? t('All areas') : (string) ($names[$o['area']] ?? ''); $range = substr($o['from'], 0, 10) . (substr($o['to'], 0, 10) !== substr($o['from'], 0, 10) ? ' – ' . substr($o['to'], 0, 10) : ''); ?>
	<li class="res-row">
		<div class="res-main"><p class="res-who"><strong><?= e($range) ?></strong> <span class="tag"><?= e($name) ?></span></p><?php if ($o['note'] !== ''): ?><p class="res-note"><?= e($o['note']) ?></p><?php endif ?></div>
		<div class="res-actions"><form class="inline" method="post" action="<?= e($module->url('off_remove')) ?>"><?= $csrf ?><input type="hidden" name="id" value="<?= e($o['public_id']) ?>"><button class="navigation res-btn" type="submit" aria-label="<?= e(t('Remove: %s', $range)) ?>"><?= e(t('Remove')) ?></button></form></div>
	</li>
<?php endforeach ?>
</ul>
<?php endif ?>
<form class="form" method="post" action="<?= e($module->url('off_add')) ?>">
<?= $csrf ?>
<fieldset><legend><?= e(t('Close a day')) ?></legend>
<div class="row"><label for="off_area"><?= e(t('Area')) ?></label><div><select id="off_area" name="area"><option value=""><?= e(t('All areas')) ?></option>
<?php foreach ($areas as $a): ?><option value="<?= e($a['public_id']) ?>"><?= e($a['name']) ?></option><?php endforeach ?>
</select></div></div>
<div class="row"><label for="off_from"><?= e(t('From')) ?></label><div><input class="textfield" type="date" id="off_from" name="off_from" required></div></div>
<div class="row"><label for="off_to"><?= e(t('To')) ?></label><div><input class="textfield" type="date" id="off_to" name="off_to"><span class="help"><?= e(t('Leave empty for a single day.')) ?></span></div></div>
<div class="row"><label for="off_note"><?= e(t('Note')) ?></label><div><input class="textfield wide" id="off_note" name="note" maxlength="150"></div></div>
</fieldset>
<p class="buttons"><input class="btn" type="submit" value="<?= e(t('Close this day')) ?>"></p>
</form>
