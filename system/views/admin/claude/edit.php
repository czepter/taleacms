<?php
/**
 * Edit an own AI connection (Modules\Claude::actionEdit, TALEA-214): access level, tool set and (in multisite) allowed sites.
 * Downgrading access or narrowing sites applies immediately on save; raising access or adding sites requires password or passkey.
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Claude $module
 * @var string $csrf
 * @var array<string, mixed> $connection
 * @var string $role
 * @var list<string> $offered
 * @var string $selectedAccess
 * @var string $selectedToolSet
 * @var list<array{site_id: int, public_id: string, name: string, host: ?string, current: bool}> $selectableSites
 * @var list<string> $selectedSites
 * @var list<string> $commonAllowedPublicIds
 * @var int $weakestAccessRank
 * @var int $ownFresh
 * @var string|null $reauthError
 */
$sitesList = $selectableSites ?? [];
$now = date('Y-m-d H:i:s');
$expired = $connection['expires_at'] !== null && (string) $connection['expires_at'] < $now;
?>
<p class="navigation-row"><a class="navigation" href="<?= e($module->url()) ?>"><?= e(t('Back to AI connections')) ?></a></p>
<div class="connection">
	<p><strong><?= e((string) $connection['name']) ?></strong> <span class="badge"><?= e(t($connection['kind'] === 'token' ? 'personal token' : 'connected application')) ?></span>
		<?= e(t('created %s', format_date((string) $connection['created_at']))) ?>, <?= e($connection['used_at'] !== null ? t('last used %s', format_date((string) $connection['used_at'], true)) : t('not used yet')) ?>,
		<?= $connection['expires_at'] === null ? e(t('no expiry')) : ($expired ? '<strong>' . e(t('expired %s', format_date((string) $connection['expires_at']))) . '</strong>' : e(t('valid until %s', format_date((string) $connection['expires_at'])))) ?></p>
</div>
<form class="form" method="post" action="<?= e($module->url('save')) ?>">
	<?= $csrf ?>
	<input type="hidden" name="kind" value="<?= e((string) $connection['kind']) ?>">
	<input type="hidden" name="id" value="<?= e((string) $connection['id']) ?>">
	<?= $app->view->render('admin/connection-access', ['role' => $role, 'selected' => $selectedAccess, 'toolSet' => $selectedToolSet, 'offered' => $offered]) ?>
	<?= $app->view->render('admin/connection-sites', ['selectableSites' => $sitesList, 'selectedSites' => $selectedSites, 'help' => 'Choose at least one site. Restricting sites applies on the next call; adding sites requires your password or passkey.']) ?>
	<p class="help"><?= e(t('Lowering access or restricting sites takes effect on the next call. Raising access or adding sites requires your password or passkey.')) ?></p>
	<noscript><?= $app->view->render('admin/fresh_proof', ['app' => $app, 'id' => 'connection-plain', 'error' => $reauthError, 'help' => t('Only needed when raising access or adding sites.')]) ?></noscript>
	<p class="buttons"><button class="btn" type="submit"><?= e(t('Save')) ?></button> <a class="navigation" href="<?= e($module->url()) ?>"><?= e(t('Cancel')) ?></a></p>
	<dialog class="confirmation reauth" id="connection-confirm" data-reauth-raises="access" data-reauth-access-level="<?= e((string) $weakestAccessRank) ?>"<?php if ($sitesList !== []): ?> data-reauth-adds="sites[]" data-reauth-allowed="<?= e(implode(' ', $commonAllowedPublicIds)) ?>"<?php endif ?><?php if ($ownFresh > 0): ?> data-fresh="<?= $ownFresh ?>"<?php endif ?><?= $reauthError !== null ? ' open' : '' ?> aria-labelledby="connection-confirm-title" aria-describedby="connection-confirm-text">
		<h2 id="connection-confirm-title"><?= e(t('Confirm higher access')) ?></h2>
		<p class="reauth-text" id="connection-confirm-text"><?= e(t('Raising access or adding sites expands what this connection may do. Confirm with your current password or passkey.')) ?></p>
		<?= $app->view->render('admin/fresh_proof', ['app' => $app, 'id' => 'connection', 'error' => $reauthError]) ?>
		<div><button class="btn" type="submit"><?= e(t('Save')) ?></button> <button class="navigation" type="button" commandfor="connection-confirm" command="close"><?= e(t('Cancel')) ?></button></div>
	</dialog>
</form>
