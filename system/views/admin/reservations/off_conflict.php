<?php
/**
 * A day off on a day that holds reservations: nothing is written until the person confirms.
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Reservations $module
 * @var string $csrf
 * @var int $count
 * @var array<string, string> $fields
 * @var string $list the day list of that day
 * @var string $back
 */
?>
<div class="notice notice-warning res-overbook" role="alert">
	<p><?= e($count === 1 ? t('There is 1 reservation for this day. Cancel it first or inform the guest.') : t('There are %d reservations for this day. Cancel them first or inform the guests.', $count)) ?></p>
	<form method="post" action="<?= e($module->url('off_add')) ?>"><?= $csrf ?>
<?php foreach ($fields as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach ?>
		<a class="btn res-btn" href="<?= e($list) ?>"><?= e(t('View reservations')) ?></a>
		<a class="navigation res-btn" href="<?= e($back) ?>"><?= e(t('Cancel')) ?></a>
		<button class="navigation res-btn" type="submit"><?= e(t('Close the day anyway')) ?></button>
	</form>
</div>
