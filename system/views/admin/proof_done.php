<?php
/**
 * Shown on the target site once a remote passkey confirmation succeeded: image/handoff.js notifies the opener and closes
 * the popup; if opened in a tab or without opener, the user can close it manually and return to the form.
 *
 * @var Talea\Core\App $app
 */
?>
<div class="oauth-consent" data-proof-done>
	<p class="notice notice-ok" role="status"><?= e(t('Confirmed with your passkey. You can close this window and continue saving your changes.')) ?></p>
</div>
<script src="<?= e($app->url('image/handoff.js')) ?>?v=<?= e(TALEA_VERSION) ?>" defer></script>
