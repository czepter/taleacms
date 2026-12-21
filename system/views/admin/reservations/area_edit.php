<?php
/**
 * One area: its seats, the rules for guests, the weekly hours with several shifts, who is told.
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Reservations $module
 * @var string $csrf
 * @var array<string, mixed> $a the area (a new one with the defaults of the product)
 * @var array<int, string> $hours weekday => the shifts as text ("11:30-14:30, 17:00-22:00")
 * @var list<int> $steps
 * @var string $preview "Friday 19:00: 60 seats, 14 taken"
 * @var string $error
 * @var array<string, list<array{0: string, 1: string}>> $siteWeek the opening hours of the site
 */
use Talea\Core\Booking;
use Talea\Core\Hours;

$isNew = (string) $a['public_id'] === '';
$value = fn (string $key): string => $a[$key] === null ? '' : (string) $a[$key];
?>
<p class="navigation-row"><a class="navigation" href="<?= e($module->url('areas')) ?>">← <?= e(t('Areas and days off')) ?></a></p>
<?php if ($error !== ''): ?><p class="notice notice-error" role="alert"><?= e($error) ?></p><?php endif ?>
<form class="form" method="post" action="<?= e($module->url('area_save')) ?>">
<?= $csrf ?><input type="hidden" name="id" value="<?= e((string) $a['public_id']) ?>">
<fieldset><legend><?= e($isNew ? t('New area') : t('Area')) ?></legend>
<div class="row"><label for="name"><?= e(t('Name')) ?></label><div><input class="textfield wide" id="name" name="name" required maxlength="150" value="<?= e((string) $a['name']) ?>"></div></div>
<div class="row"><span></span><div><label><input type="checkbox" name="active" value="1"<?= $a['active'] ? ' checked' : '' ?>> <?= e(t('Takes reservations')) ?></label></div></div>
<div class="row"><label for="capacity"><?= e(t('Seats at the same time')) ?></label><div><input class="textfield short" type="number" id="capacity" name="capacity" required min="1" max="5000" value="<?= e($value('capacity')) ?>"></div></div>
<div class="row"><label for="max_per_slot"><?= e(t('Max. reservations per time slot')) ?></label><div><input class="textfield short" type="number" id="max_per_slot" name="max_per_slot" min="1" max="1000" value="<?= e($value('max_per_slot')) ?>"><span class="help"><?= e(t('Optional: how many tables may start at the same time. Empty = only the seats limit.')) ?></span></div></div>
<div class="row"><label for="slot_step_min"><?= e(t('Start times every')) ?></label><div><select id="slot_step_min" name="slot_step_min">
<?php foreach ($steps as $s): ?><option value="<?= $s ?>"<?= (int) $a['slot_step_min'] === $s ? ' selected' : '' ?>><?= e(t('%d minutes', $s)) ?></option><?php endforeach ?>
</select></div></div>
<div class="row"><label for="duration_min"><?= e(t('A table is taken for')) ?></label><div><input class="textfield short" type="number" id="duration_min" name="duration_min" required min="15" max="720" value="<?= e($value('duration_min')) ?>"> <?= e(t('minutes')) ?></div></div>
</fieldset>
<fieldset><legend><?= e(t('Rules for guests')) ?></legend>
<div class="row"><label for="min_party"><?= e(t('Smallest party')) ?></label><div><input class="textfield short" type="number" id="min_party" name="min_party" required min="1" max="500" value="<?= e($value('min_party')) ?>"></div></div>
<div class="row"><label for="max_party"><?= e(t('Max. party size online')) ?></label><div><input class="textfield short" type="number" id="max_party" name="max_party" required min="1" max="500" value="<?= e($value('max_party')) ?>"><span class="help"><?= e(t('Larger groups are asked to phone.')) ?></span></div></div>
<div class="row"><label for="confirm_from_party"><?= e(t('Large parties ask from')) ?></label><div><input class="textfield short" type="number" id="confirm_from_party" name="confirm_from_party" min="2" max="500" value="<?= e($value('confirm_from_party')) ?>"> <?= e(t('people')) ?><span class="help"><?= e(t('From this size a guest sends a request that you accept or decline. Empty = every reservation is confirmed at once.')) ?></span></div></div>
<div class="row"><label for="lead_min"><?= e(t('Latest online reservation')) ?></label><div><input class="textfield short" type="number" id="lead_min" name="lead_min" required min="0" max="43200" value="<?= e($value('lead_min')) ?>"> <?= e(t('minutes before the start')) ?></div></div>
<div class="row"><label for="horizon_days"><?= e(t('Bookable ahead')) ?></label><div><input class="textfield short" type="number" id="horizon_days" name="horizon_days" required min="0" max="730" value="<?= e($value('horizon_days')) ?>"> <?= e(t('days')) ?></div></div>
<div class="row"><label for="cancel_hours"><?= e(t('Guests cancel online until')) ?></label><div><input class="textfield short" type="number" id="cancel_hours" name="cancel_hours" required min="0" max="720" value="<?= e($value('cancel_hours')) ?>"> <?= e(t('hours before the start')) ?></div></div>
<div class="row"><span></span><div><label><input type="checkbox" name="phone_required" value="1"<?= $a['phone_required'] ? ' checked' : '' ?>> <?= e(t('A phone number is required')) ?></label></div></div>
</fieldset>
<fieldset><legend><?= e(t('Who is told')) ?></legend>
<div class="row"><span></span><div><label><input type="checkbox" name="notify" value="1"<?= $a['notify'] ? ' checked' : '' ?>> <?= e(t('E-mail me about new and cancelled reservations')) ?></label><span class="help"><?= e(t('A new request always sends an e-mail.')) ?></span></div></div>
<div class="row"><label for="notify_email"><?= e(t('E-mail address')) ?></label><div><input class="textfield wide" type="email" id="notify_email" name="notify_email" maxlength="190" value="<?= e($value('notify_email')) ?>"><span class="help"><?= e(t('Empty = the e-mail of the site (Settings).')) ?></span></div></div>
</fieldset>
<fieldset><legend><?= e(t('Weekly hours')) ?></legend>
<p class="help"><?= e(t('Shifts like 11:30-14:30, 17:00-22:00; an empty day is closed. All empty = the opening hours of the site (Business details) with their exceptions.')) ?></p>
<?php foreach (Booking::WEEKDAYS as $d => $dayName): ?>
<div class="row"><label for="hours_<?= $d ?>"><?= e(t($dayName)) ?></label><div><input class="textfield" id="hours_<?= $d ?>" name="hours[<?= $d ?>]" maxlength="100" value="<?= e($hours[$d] ?? '') ?>" placeholder="<?= e(Hours::rangesText($siteWeek[$dayName] ?? [])) ?>"></div></div>
<?php endforeach ?>
</fieldset>
<?php if ($preview !== ''): ?><p class="res-preview" role="status"><?= e($preview) ?></p><?php endif ?>
<p class="buttons"><input class="btn" type="submit" value="<?= e(t('Save')) ?>"></p>
</form>
