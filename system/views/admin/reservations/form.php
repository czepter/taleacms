<?php
/**
 * A reservation entered by hand (a guest who phoned or walked in), or the time and party of one moved. The same form answers a refusal:
 * with the overbook warning it offers "Enter anyway" (force) and "Back".
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Reservations $module
 * @var string $csrf
 * @var array<string, string> $old what was typed (date, time, party, and for a new one area, name, email, phone, note, source)
 * @var list<array<string, mixed>> $areas
 * @var array<string, mixed>|null $r the reservation that moves, null = a new one
 * @var string $warning the overbook warning ('' = none)
 * @var string $error
 * @var list<string> $times free times nearby ("HH:MM")
 * @var array<string, string> $sources
 */
$isNew = $r === null;
$back = $module->url('', ['date' => $old['date'] !== '' ? $old['date'] : date('Y-m-d')]);
?>
<p class="navigation-row"><a class="navigation" href="<?= e($back) ?>">← <?= e(t('Reservations')) ?></a></p>
<?php if ($error !== ''): ?><p class="notice notice-error" role="alert"><?= e($error) ?></p><?php endif ?>
<?php if ($warning !== ''): ?>
<div class="notice notice-warning res-overbook" role="alert">
	<p><?= e($warning) ?></p>
<?php if ($times !== []): ?><p class="small-text"><?= e(t('Free at this size: %s', implode(', ', $times))) ?></p><?php endif ?>
</div>
<?php endif ?>
<form class="form" method="post" action="<?= e($module->url($isNew ? 'create' : 'update')) ?>">
<?= $csrf ?>
<?php if (!$isNew): ?><input type="hidden" name="id" value="<?= e((string) $r['public_id']) ?>"><?php endif ?>
<fieldset><legend><?= e(t('Table')) ?></legend>
<?php if ($isNew): ?>
<div class="row"><label for="area"><?= e(t('Area')) ?></label><div><select id="area" name="area" required>
<?php foreach ($areas as $a): ?><option value="<?= e($a['public_id']) ?>"<?= ($old['area'] ?? '') === $a['public_id'] || (($old['area'] ?? '') === '' && $a === $areas[0]) ? ' selected' : '' ?>><?= e($a['name']) ?></option><?php endforeach ?>
</select></div></div>
<?php else: ?>
<div class="row"><span><?= e(t('Guest')) ?></span><div><strong><?= e((string) $r['name']) ?></strong> · <?= e((string) $r['area']) ?></div></div>
<?php endif ?>
<div class="row"><label for="party"><?= e(t('Party size')) ?></label><div><input class="textfield short" type="number" id="party" name="party" required min="1" max="<?= Talea\Core\Reservations::MAX_PARTY_MANUAL ?>" inputmode="numeric" value="<?= e($old['party']) ?>"></div></div>
<div class="row"><label for="date"><?= e(t('Date')) ?></label><div><input class="textfield" type="date" id="date" name="date" required value="<?= e($old['date']) ?>"></div></div>
<div class="row"><label for="time"><?= e(t('Time')) ?></label><div><input class="textfield short" type="time" id="time" name="time" required step="300" value="<?= e($old['time']) ?>">
<span class="help"><?= e(t('Opening hours and days off apply; the lead time and the grid for guests do not.')) ?></span></div></div>
</fieldset>
<?php if ($isNew): ?>
<fieldset><legend><?= e(t('Guest')) ?></legend>
<div class="row"><label for="name"><?= e(t('Name')) ?></label><div><input class="textfield wide" id="name" name="name" required maxlength="150" value="<?= e($old['name']) ?>"></div></div>
<div class="row"><label for="email"><?= e(t('E-mail')) ?></label><div><input class="textfield wide" type="email" id="email" name="email" maxlength="190" value="<?= e($old['email']) ?>"><span class="help"><?= e(t('With an e-mail the guest gets the confirmation and the cancel link.')) ?></span></div></div>
<div class="row"><label for="phone"><?= e(t('Phone')) ?></label><div><input class="textfield" type="tel" id="phone" name="phone" maxlength="30" value="<?= e($old['phone']) ?>"></div></div>
<div class="row"><label for="note"><?= e(t('Note (allergies, high chair, occasion)')) ?></label><div><textarea class="textbox low" id="note" name="note" rows="3" maxlength="1000"><?= e($old['note']) ?></textarea></div></div>
<div class="row"><label for="source"><?= e(t('Entered')) ?></label><div><select id="source" name="source">
<?php foreach ($sources as $key => $label): ?><option value="<?= e($key) ?>"<?= ($old['source'] ?? '') === $key ? ' selected' : '' ?>><?= e(t($label)) ?></option><?php endforeach ?>
</select></div></div>
</fieldset>
<?php endif ?>
<p class="buttons"><?php if ($warning !== ''): ?><button class="btn" type="submit" name="force" value="1"><?= e(t('Enter anyway')) ?></button> <a class="navigation" href="<?= e($back) ?>"><?= e(t('Back')) ?></a><?php else: ?><input class="btn" type="submit" value="<?= e($isNew ? t('Save reservation') : t('Save')) ?>"><?php endif ?></p>
</form>
