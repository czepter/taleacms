<?php
/**
 * Remote passkey confirmation on the primary website (opened in a popup/tab from a non-primary site's fresh_proof).
 *
 * @var Talea\Core\App $app
 * @var string $csrf
 * @var array{name: string, host: string} $target
 * @var array{target: string, host: string, flow: string, user: string, exp: int} $payload
 * @var string $sig
 * @var string $username
 */
?>
<div class="oauth-consent">
	<p><?= e(t('Confirm the change on %s (%s) with your passkey for %s.', $target['name'], $target['host'], $username)) ?></p>
	<form method="post" action="<?= e($app->url('admin.php?action=proof')) ?>" data-passkey-central-proof="<?= e($app->url('admin.php?action=proof')) ?>">
		<?= $csrf ?>
		<input type="hidden" name="target" value="<?= e($payload['target']) ?>">
		<input type="hidden" name="host" value="<?= e($payload['host']) ?>">
		<input type="hidden" name="flow" value="<?= e($payload['flow']) ?>">
		<input type="hidden" name="user" value="<?= e($payload['user']) ?>">
		<input type="hidden" name="exp" value="<?= e((string) $payload['exp']) ?>">
		<input type="hidden" name="sig" value="<?= e($sig) ?>">
		<p class="buttons"><button class="btn" type="button" data-passkey-central-button><?= e(t('Confirm with your passkey')) ?></button></p>
		<p class="notice notice-error" data-passkey-error hidden role="alert"></p>
		<p class="small-text" data-passkey-unsupported hidden><?= e(t('This browser does not support passkeys, or the site is not running on HTTPS.')) ?></p>
	</form>
</div>
<script src="<?= e($app->url('image/passkeys.js')) ?>?v=<?= e(TALEA_VERSION) ?>" defer></script>
