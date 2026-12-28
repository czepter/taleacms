<?php
/**
 * Remote passkey confirmation on the primary website (opened in a popup/tab from a non-primary site's fresh_proof).
 * Authorized via a single-use, browser- and network-bound POST handoff token (never a bearer URL).
 *
 * @var Talea\Core\App $app
 * @var string $csrf
 * @var array{name: string, host: string} $target
 * @var string $accountLabel
 */
?>
<div class="oauth-consent">
	<p><?= e(t('Confirm the change on %s (%s) with your passkey for %s.', $target['name'], $target['host'], $accountLabel)) ?></p>
	<form method="post" action="<?= e($app->url('admin.php?action=proof')) ?>" data-passkey-central-proof="<?= e($app->url('admin.php?action=proof')) ?>">
		<?= $csrf ?>
		<input type="hidden" name="central_proof" value="1">
		<p class="buttons"><button class="btn" type="button" data-passkey-central-button><?= e(t('Confirm with your passkey')) ?></button></p>
		<p class="notice notice-error" data-passkey-error hidden role="alert"></p>
		<p class="small-text" data-passkey-unsupported hidden><?= e(t('This browser does not support passkeys, or the site is not running on HTTPS.')) ?></p>
	</form>
</div>
<script src="<?= e($app->url('image/passkeys.js')) ?>?v=<?= e(TALEA_VERSION) ?>" defer></script>
