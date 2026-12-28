<?php
/**
 * Focused passkey registration on the primary website started from a non-primary site's My account screen.
 *
 * @var Talea\Core\App $app
 * @var string $csrf
 * @var array{name: string, host: string} $target
 * @var array{target: string, host: string, user: string, name: string, exp: int} $payload
 * @var string $sig
 * @var string $primaryHost
 * @var string $returnUrl
 */
?>
<div class="oauth-consent">
	<p><?= e(t('Register your passkey on the primary website (%s). It will then work for signing in to all websites, including %s.', $primaryHost, $target['name'])) ?></p>
	<form method="post" action="<?= e($app->url('admin.php?action=passkey_setup')) ?>" data-passkey-central-setup="<?= e($app->url('admin.php?action=passkey_setup')) ?>">
		<?= $csrf ?>
		<input type="hidden" name="target" value="<?= e($payload['target']) ?>">
		<input type="hidden" name="host" value="<?= e($payload['host']) ?>">
		<input type="hidden" name="user" value="<?= e($payload['user']) ?>">
		<input type="hidden" name="device_name" value="<?= e($payload['name']) ?>">
		<input type="hidden" name="exp" value="<?= e((string) $payload['exp']) ?>">
		<input type="hidden" name="sig" value="<?= e($sig) ?>">
		<div class="row"><label for="central-passkey-name"><?= e(t('Device name')) ?></label><div><input class="textfield" type="text" id="central-passkey-name" name="name" value="<?= e($payload['name']) ?>" size="30" maxlength="80" placeholder="<?= e(t('e.g. MacBook, phone')) ?>"></div></div>
		<p class="buttons">
			<button class="btn" type="button" data-passkey-setup-button><?= e(t('Add a passkey from this device')) ?></button>
			<a class="navigation" href="<?= e($returnUrl) ?>"><?= e(t('Back to %s', $target['name'])) ?></a>
		</p>
		<p class="notice notice-error" data-passkey-error hidden role="alert"></p>
		<p class="small-text" data-passkey-unsupported hidden><?= e(t('This browser does not support passkeys, or the site is not running on HTTPS.')) ?></p>
		<div class="notice notice-ok" data-passkey-setup-done hidden role="status">
			<p><strong><?= e(t('The passkey has been added.')) ?></strong> <?= e(t('It now works for signing in to all websites.')) ?></p>
			<div data-passkey-backup-box hidden>
				<p><?= e(t('Two-factor sign-in is on. Save your backup codes – each works once when you do not have your device. They will not be shown again.')) ?></p>
				<p class="backup-codes" data-passkey-backup-codes></p>
			</div>
			<p class="buttons"><a class="btn" href="<?= e($returnUrl) ?>"><?= e(t('Return to %s', $target['name'])) ?></a></p>
		</div>
	</form>
</div>
<script src="<?= e($app->url('image/passkeys.js')) ?>?v=<?= e(TALEA_VERSION) ?>" defer></script>
