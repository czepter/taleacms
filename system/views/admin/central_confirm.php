<?php
/**
 * Explicit CSRF-protected confirmation when the user already has an active session on the primary website and is
 * signing in to another site of the owner.
 *
 * @var Talea\Core\App $app
 * @var string $csrf
 * @var array<string, mixed> $user
 * @var array{site_id: int, public_id: string, name: string, host: string, flow: string, to: ?string} $target
 * @var bool $allowed
 */
$label = (string) ($user['name'] !== '' ? $user['name'] . ' (' . $user['username'] . ')' : $user['username']);
?>
<div class="oauth-consent">
<?php if (!$allowed): ?>
	<p class="notice notice-error" role="alert"><?= e(t('You have no access to this site.')) ?></p>
	<p class="buttons"><a class="navigation" href="<?= e($app->url('admin.php')) ?>"><?= e(t('Back to the administration')) ?></a></p>
<?php else: ?>
	<p><?= e(t('You are signed in as %s. Continue to sign in to %s (%s)?', $label, $target['name'], $target['host'])) ?></p>
	<form method="post" action="<?= e($app->url('admin.php')) ?>">
		<?= $csrf ?>
		<input type="hidden" name="central_confirm" value="1">
		<input type="hidden" name="central_target" value="<?= e($target['public_id']) ?>">
		<input type="hidden" name="central_host" value="<?= e($target['host']) ?>">
		<input type="hidden" name="central_flow" value="<?= e($target['flow']) ?>">
		<?php if ($target['to'] !== null): ?><input type="hidden" name="central_to" value="<?= e($target['to']) ?>"><?php endif ?>
		<div class="buttons">
			<button class="btn" type="submit"><?= e(t('Continue to %s', $target['name'])) ?></button>
			<a class="navigation" href="<?= e($app->url('admin.php')) ?>"><?= e(t('Cancel')) ?></a>
		</div>
	</form>
<?php endif ?>
</div>
