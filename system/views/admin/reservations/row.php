<?php
/**
 * One reservation as a card (a row on a wide screen): who, how many, the note, the status and the actions that fit the status.
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Reservations $module
 * @var string $csrf
 * @var array<string, mixed> $r the reservation (Core\ReservationDay)
 * @var array<string, string> $keep the day and filters the actions return to
 * @var bool $multi more than one area
 * @var string $from 'requests' on the list of requests (the actions return there)
 */
use Talea\Admin\Modules\Reservations;

$icon = require __DIR__ . '/../icons.php';
$who = $r['anonymised_at'] !== null ? t('anonymised') : (string) $r['name'];
$status = $r['expired'] ? 'expired' : (string) $r['status'];
$labels = ['confirmed' => ['live', 'Confirmed'], 'pending' => ['hidden', 'Requested'], 'done' => ['draft', 'Arrived'], 'no_show' => ['error', 'No-show'], 'cancelled' => ['off', 'Cancelled'],
    'declined' => ['off', 'Declined'], 'expired' => ['off', 'Expired'], 'withdrawn' => ['off', 'Withdrawn']];
[$kind, $label] = $labels[$status] ?? ['draft', $status];
$digits = preg_replace('/[^+\d]/', '', (string) $r['phone']);
$note = trim((string) $r['note']);
$hidden = '<input type="hidden" name="id" value="' . e((string) $r['public_id']) . '">' . ($from !== '' ? '<input type="hidden" name="from" value="' . e($from) . '">' : '');
foreach ($keep as $k => $v) {
    $hidden .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
}
$post = fn (string $action, string $text, string $name, array $extra = []): string => '<form class="inline" method="post" action="' . e($module->url($action)) . '">' . $csrf . $hidden
    . '<button class="navigation res-btn' . (($extra['class'] ?? '') !== '' ? ' ' . e($extra['class']) : '') . '" type="submit" aria-label="' . e($text . ': ' . $name) . '"'
    . (isset($extra['confirm']) ? ' data-confirm="' . e($extra['confirm']) . '" data-confirm-no="' . e($extra['no']) . '"' : '') . '>' . e($text) . '</button></form>';
$active = in_array($status, ['confirmed', 'pending'], true);
?>
<li class="res-row res-<?= e($status) ?>">
	<div class="res-main">
		<p class="res-who"><strong><?= e($who) ?></strong> <span class="res-party"><?= e($r['party_size'] === 1 ? t('1 person') : t('%d people', $r['party_size'])) ?></span><?= $from !== '' ? ' <span class="res-when">' . e(format_date((string) $r['starts_at'], true)) . '</span>' : '' ?><?= $multi ? ' <span class="tag">' . e((string) $r['area_name']) . '</span>' : '' ?></p>
		<p class="res-meta"><?= $app->view->render('admin/list/status', ['kind' => $kind, 'label' => t($label)]) ?>
<?php if ($status === 'pending' && $r['hold_until'] !== null): ?> <span class="res-deadline"><?= e(t('Answer by %s', format_date((string) $r['hold_until'], true))) ?></span><?php endif ?>
<?php if ($digits !== '' && $r['anonymised_at'] === null): ?> <a class="res-phone" href="tel:<?= e($digits) ?>"><?= e((string) $r['phone']) ?></a><?php endif ?></p>
<?php if ($note !== ''): ?>
		<p class="res-note"><?php if (Reservations::mentionsAllergy($note)): ?><span class="tag tag-warning res-allergy"><span aria-hidden="true"><?= $icon('flag') ?></span><?= e(t('Allergy')) ?></span> <?php endif ?><?= e(mb_strimwidth($note, 0, 90, '…')) ?></p>
<?php endif ?>
	</div>
	<div class="res-actions">
<?php if ($status === 'confirmed'): ?>
		<?= $post('arrived', t('Arrived'), $who) ?>
		<?= $post('no_show', t('No-show'), $who) ?>
<?php elseif ($status === 'pending'): ?>
		<?= $post('accept', t('Accept'), $who, ['class' => 'res-primary']) ?>
		<?= $post('decline', t('Decline'), $who, ['confirm' => t('Decline the request of %s? The guest gets an e-mail.', $who), 'no' => t('Back')]) ?>
<?php elseif (in_array($status, ['done', 'no_show'], true)): ?>
		<?= $post('undo', t('Undo'), $who) ?>
<?php endif ?>
<?php if ($active): ?>
		<a class="navigation res-btn" href="<?= e($module->url('edit', ['id' => $r['public_id']])) ?>" aria-label="<?= e(t('Edit: %s', $who)) ?>"><?= e(t('Edit')) ?></a>
<?php endif ?>
<?php if ($status === 'confirmed'): ?>
		<?= $post('cancel', t('Cancel'), $who, ['confirm' => t('Cancel the reservation of %s? The guest gets an e-mail.', $who), 'no' => t('Keep')]) ?>
<?php endif ?>
	</div>
</li>
