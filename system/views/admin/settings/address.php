<?php /** The "Address and visibility" tab: who can see the site. For the variables and the $field function see list.php. */
$siteRow = is_array($address['site'] ?? null) ? $address['site'] : null;
$siteStatus = $siteRow !== null ? (string) $siteRow['status'] : 'live';
$maintenance = ($values['maintenance'] ?? '0') === '1';
$effectiveStatus = Talea\Core\Sites::effectiveStatus($siteStatus, $maintenance);
$canManageSites = (bool) ($canManageSites ?? false);
$siteEditUrl = $canManageSites && $siteRow !== null && (string) ($siteRow['public_id'] ?? '') !== ''
    ? $app->url('admin.php?' . http_build_query(['module' => 'sites', 'action' => 'edit', 'id' => (string) $siteRow['public_id']]))
    : '';
?>
<fieldset>
<legend><?= e(t('Status')) ?></legend>
<?php if ($siteStatus === 'paused'): ?>
<div class="notice notice-warning">
<p><span class="badge badge-draft"><?= e(t('Paused')) ?></span> <?= e($siteEditUrl !== ''
    ? t('This site is paused in Sites. Visitors see a notice instead of the site until you set it live there.')
    : t('This site is paused in Sites. Visitors see a notice instead of the site until an administrator sets it live there.')) ?><?= $maintenance ? ' ' . e(t('Maintenance mode is also switched on.')) : '' ?></p>
<?php if ($siteEditUrl !== ''): ?>
<p class="navigation-row"><a class="navigation" href="<?= e($siteEditUrl) ?>"><?= e(t('Change site status')) ?></a></p>
<?php endif ?>
</div>
<input type="hidden" name="maintenance" value="<?= $maintenance ? '1' : '0' ?>">
<?php elseif ($siteStatus === 'archived'): ?>
<div class="notice notice-warning">
<p><span class="badge"><?= e(t('Archived')) ?></span> <?= e($siteEditUrl !== ''
    ? t('This site is archived in Sites. You can change its status there.')
    : t('This site is archived in Sites. Only an administrator can change its status there.')) ?><?= $maintenance ? ' ' . e(t('Maintenance mode is also switched on.')) : '' ?></p>
<?php if ($siteEditUrl !== ''): ?>
<p class="navigation-row"><a class="navigation" href="<?= e($siteEditUrl) ?>"><?= e(t('Change site status')) ?></a></p>
<?php endif ?>
</div>
<input type="hidden" name="maintenance" value="<?= $maintenance ? '1' : '0' ?>">
<?php else: ?>
<div class="cards-options cards-options-text">
<?php foreach (['0' => ['Live', 'Visitors see the site.'], '1' => ['Paused', 'Visitors see the notice below; signed-in users still see the site.']] as $value => [$label, $help]): ?>
	<label class="card-option"><input type="radio" name="maintenance" value="<?= $value ?>"<?= ($effectiveStatus === 'paused' ? '1' : '0') === (string) $value ? ' checked' : '' ?>><strong><?= e(t($label)) ?></strong><span><?= e(t($help)) ?></span></label>
<?php endforeach ?>
</div>
<?php endif ?>
<?php $field('maintenance_text', 'Notice text', 'text', '', 'maxlength="300"'); ?>
</fieldset>
<fieldset>
<legend><?= e(t('Search engines')) ?></legend>
<?php $field('indexing', 'Allow the site in search engines', 'flag', 'Turn off only for a site under construction.'); ?>
</fieldset>
<fieldset>
<legend><?= e(t('Redirect')) ?></legend>
<?php $field('redirect_to_site_url', 'Redirect other addresses to the site address', 'flag', 'Redirects other addresses (with or without www, an old domain) to the site address. The administration, the Claude connection and preview links are excluded.'); ?>
</fieldset>
<?php if (Talea\Core\Extensions::isEnabled($app->settings(), 'short_links')): ?>
<?php $storedDomain = Talea\Core\ShortLinks::normalizeDomain($app->settings()->get('short_link_domain'), $app->settings()->get('site_url'));
$domainProblem = Talea\Core\ShortLinks::domainError($app, $storedDomain); ?>
<fieldset>
<legend><?= e(t('Short links')) ?></legend>
<?php $field('short_link_domain', 'Short-link domain', 'text', 'A second host name for short links and QR codes, e.g. go.example.com. It must point to this installation. Empty = none.', 'maxlength="260" placeholder="go.example.com" autocapitalize="none" spellcheck="false"'); ?>
<?php if ($domainProblem !== null): ?>
<p class="notice notice-warning"><?= e(t('The stored short-link domain %s is not in use: %s', $storedDomain, t($domainProblem))) ?></p>
<?php endif ?>
</fieldset>
<?php endif ?>
