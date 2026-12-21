<?php
/**
 * An acceptance that would exceed the seats: the figures and the choice (Accept anyway / Back).
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Reservations $module
 * @var string $csrf
 * @var array<string, mixed> $r the request
 * @var string $warning
 * @var string $action
 * @var array<string, string> $fields
 * @var string $button
 * @var string $back
 */
?>
<div class="notice notice-warning res-overbook" role="alert">
	<p><?= e($warning) ?></p>
	<form method="post" action="<?= e($action) ?>"><?= $csrf ?>
<?php foreach ($fields as $k => $v): if ($v === '') { continue; } ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach ?>
		<button class="btn res-btn" type="submit"><?= e($button) ?></button> <a class="navigation res-btn" href="<?= e($back) ?>"><?= e(t('Back')) ?></a>
	</form>
</div>
