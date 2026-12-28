<?php
/**
 * Explicit CSRF-protected confirmation when the user already has an active session on the primary website and is
 * signing in to another site of the owner. When the target site requires passkey-only and the current primary session
 * was not opened with a passkey or backup code, asks for passkey or backup-code confirmation before issuing the token.
 *
 * @var Talea\Core\App $app
 * @var string $csrf
 * @var array<string, mixed> $user
 * @var array{site_id: int, public_id: string, name: string, host: string, flow: string, to: ?string} $target
 * @var bool $allowed
 * @var bool|null $needsPasskey
 * @var bool|null $hasLocalKey
 * @var string|null $error
 */
$label = (string) ($user['name'] !== '' ? $user['name'] . ' (' . $user['username'] . ')' : $user['username']);
$needsPasskey = !empty($needsPasskey);
$hasLocalKey = !empty($hasLocalKey);
?>
<div class="oauth-consent">
<?php if (!$allowed): ?>
	<p class="notice notice-error" role="alert"><?= e(t('You have no access to this site.')) ?></p>
	<p class="buttons"><a class="navigation" href="<?= e($app->url('admin.php')) ?>"><?= e(t('Back to the administration')) ?></a></p>
<?php else: ?>
	<p><?= e(t('You are signed in as %s. Continue to sign in to %s (%s)?', $label, $target['name'], $target['host'])) ?></p>
<?php if ($needsPasskey): ?>
	<p class="help"><?= e(t('This website requires signing in with a passkey or a backup code.')) ?></p>
<?php endif ?>
<?php if (!empty($error)): ?>
	<p class="notice notice-error" role="alert"><?= e($error) ?></p>
<?php endif ?>
	<form method="post" action="<?= e($app->url('admin.php')) ?>">
		<?= $csrf ?>
		<input type="hidden" name="central_confirm" value="1">
		<input type="hidden" name="central_target" value="<?= e($target['public_id']) ?>">
		<input type="hidden" name="central_host" value="<?= e($target['host']) ?>">
		<input type="hidden" name="central_flow" value="<?= e($target['flow']) ?>">
		<?php if ($target['to'] !== null): ?><input type="hidden" name="central_to" value="<?= e($target['to']) ?>"><?php endif ?>
<?php if ($needsPasskey): ?>
<?php if ($hasLocalKey): ?>
		<div class="passkey-confirm">
			<button class="navigation" type="button" data-passkey-confirm="<?= e($app->url('admin.php?action=proof')) ?>"><?= e(t('Confirm with your passkey')) ?></button>
			<span class="badge badge-published" data-passkey-done hidden><?= e(t('Confirmed with your passkey')) ?></span>
			<span class="field-error" data-passkey-error hidden role="alert"></span>
		</div>
<?php endif ?>
		<div class="login-field"><label for="central-backup-code"><?= e(t('Backup code')) ?></label> <input class="textfield" type="text" id="central-backup-code" name="backup_code" size="20" maxlength="24" autocomplete="one-time-code"></div>
<?php endif ?>
		<div class="buttons">
			<button class="btn" type="submit"><?= e(t('Continue to %s', $target['name'])) ?></button>
			<a class="navigation" href="<?= e($app->url('admin.php')) ?>"><?= e(t('Cancel')) ?></a>
		</div>
	</form>
<?php if ($needsPasskey && $hasLocalKey): ?>
	<script src="<?= e($app->url('image/passkeys.js')) ?>?v=<?= e(TALEA_VERSION) ?>" defer></script>
<?php endif ?>
<?php endif ?>
</div>
