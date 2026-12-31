<?php
/**
 * Shown after signing out on a non-primary site so the browser does not immediately redirect back to the primary site.
 *
 * @var Talea\Core\App $app
 * @var ?string $primaryHost
 */
?>
<div class="oauth-consent">
	<p class="notice notice-ok" role="status"><?= e(t('You have been signed out of this website.')) ?></p>
<?php if ($primaryHost !== null): ?>
	<p class="help"><?= e(t('Signing in again will take you to %s.', $primaryHost)) ?></p>
<?php endif ?>
	<div class="buttons">
		<a class="btn" href="<?= e($app->url('admin.php')) ?>"><?= e(t('Sign in again')) ?></a>
		<a class="navigation" href="<?= e($app->url('admin.php?action=local')) ?>"><?= e(t('Local sign-in')) ?></a>
	</div>
</div>
