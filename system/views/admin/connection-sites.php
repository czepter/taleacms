<?php
/**
 * Multisite site selection for an MCP connection (TALEA-183): shown on the OAuth consent screen and when creating a
 * personal token while TALEA_MULTISITE is on. Only sites the signed-in person may manage are listed.
 *
 * @var list<array{site_id: int, public_id: string, name: string, host: ?string, current: bool}> $selectableSites
 * @var list<string> $selectedSites public IDs ticked
 * @var string $help untranslated help text shown below the cards
 */
if ($selectableSites === []) {
    return;
}
?>
<fieldset class="access-connection">
<legend><?= e(t('Which sites may this connection access?')) ?></legend>
<div class="cards-options">
<?php foreach ($selectableSites as $site): ?>
	<label class="card-option card-check"><input type="checkbox" name="sites[]" value="<?= e($site['public_id']) ?>"<?= in_array($site['public_id'], $selectedSites, true) ? ' checked' : '' ?>><span><strong><?= bdi($site['name']) ?><?= $site['current'] ? ' <span class="badge badge-plan">' . e(t('this site')) . '</span>' : '' ?></strong><?php if ($site['host'] !== null): ?><span><?= e($site['host']) ?></span><?php endif ?></span></label>
<?php endforeach ?>
</div>
<p class="help"><?= e(t($help)) ?></p>
</fieldset>
