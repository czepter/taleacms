<?php
/**
 * Primary host name and host names of the current site (single-site and multisite), after the main settings form because it holds forms of its own.
 * In multisite the actions belong to Modules\Sites (`return` brings the browser back here); in single-site the form posts to Modules\Settings (`primary_host`).
 *
 * @var array{
 *     multisite: bool,
 *     site: array<string, mixed>|null,
 *     host: string,
 *     dnsOnly: bool,
 *     locked: bool,
 *     siteUrl: string,
 *     primaryDomainHost: ?string,
 *     divergence: ?array{site_url: string, site_url_host: string, primary_host: string, primary_verified: bool},
 *     passkeyCount: int
 * } $address
 */
$multisite = (bool) $address['multisite'];
$site = $address['site'];
$host = $address['host'];
$locked = (bool) $address['locked'];
$siteUrl = (string) $address['siteUrl'];
$storedUrlHost = Talea\Core\SiteUrl::hostOf($siteUrl);
$primaryDomainHost = $address['primaryDomainHost'];
$divergence = $address['divergence'];
$passkeyCount = (int) $address['passkeyCount'];
?>
<h2 id="host-names"><?= e(t($multisite ? 'Host names' : 'Primary host name')) ?></h2>
<p class="small-text"><strong><?= e(t('Site address')) ?>:</strong> <code id="site_url"><?= e($siteUrl !== '' ? $siteUrl : '–') ?></code> — <?= e(t('Derived from the primary host name. Used for links in e-mails, feeds, the sitemap and canonical addresses.')) ?></p>
<?php if ($locked): ?>
<p class="notice notice-info"><?= e(t('The primary host name and site address are set by the server (TALEA_SITE_URL). They are applied when the site starts: change TALEA_SITE_URL in the hosting and restart the site.')) ?></p>
<?php endif ?>
<?php if ($divergence !== null): ?>
<?php
$alignFallbacks = Talea\Core\SiteUrl::passkeyFallbacksForHosts($app->db(), [$divergence['site_url_host']], $divergence['primary_host']);
$alignConfirm = $alignFallbacks > 0
    ? t('Use %s as the site address? %d account(s) have passkeys for %s that will stop working until registered again.', $divergence['primary_host'], $alignFallbacks, $divergence['site_url_host'])
    : '';
?>
<div class="notice notice-warning">
	<p><?= e(t('The stored site address (%s) does not match the primary host name (%s). Links in e-mails, feeds, the sitemap and canonical addresses still use %s until you confirm or change the primary host name.', $divergence['site_url'], $divergence['primary_host'], $divergence['site_url'])) ?></p>
<?php if ($multisite && !$locked && $site !== null && $divergence['primary_verified']): ?>
<?php $alignHidden = '<input type="hidden" name="id" value="' . e((string) $site['public_id']) . '"><input type="hidden" name="return" value="address">'; ?>
	<form class="inline" method="post" action="<?= e($app->url('admin.php?module=sites&action=domain_primary')) ?>"<?= $alignConfirm !== '' ? ' data-confirm="' . e($alignConfirm) . '"' : '' ?>><?= $csrf . $alignHidden ?><input type="hidden" name="host" value="<?= e($divergence['primary_host']) ?>"><button class="navigation" type="submit"><?= e(t('Use %s as the site address', $divergence['primary_host'])) ?></button><?= $app->view->render('admin/reauth_dialog', ['app' => $app, 'id' => 'align-site-url', 'action' => 'domain_primary', 'watch' => [], 'title' => t('Update the site address'), 'text' => $alignConfirm !== '' ? $alignConfirm : t('Update the site address to match the primary host name %s?', $divergence['primary_host']), 'button' => t('Confirm')]) ?></form>
<?php endif ?>
</div>
<?php endif ?>

<?php if ($multisite && $site !== null):
    $isSiteOne = (int) $site['site_id'] === 1;
    $currentPrimary = $isSiteOne ? Talea\Core\Sites::primaryLoginHost($app->db()) : $primaryDomainHost;
    $hidden = '<input type="hidden" name="id" value="' . e((string) $site['public_id']) . '"><input type="hidden" name="return" value="address">';
    $action = fn (string $name): string => e($app->url('admin.php?module=sites&action=' . $name));
    $domainRows = array_values(array_filter($site['domains'], static fn (array $row): bool => $row['kind'] === 'domain'));
    $needsVerification = Talea\Core\Domains::needsVerification($app->db(), $app->auth()->user());
    $addHostInput = $values['host'] ?? '';
    $addHostInvalid = in_array('host', $invalidFields ?? [], true);
    $addHostUnsaved = in_array('host', $proofFields ?? [], true);
?>
<p class="small-text"><?= e(t('The site answers to these host names. Point each one to this installation in the DNS. The primary one determines the site address and is where people are sent when they open the site from here.')) ?></p>
<?php if (!$locked && $isSiteOne): ?>
<p class="notice notice-warning"><?= e(t('The primary host name of this website is used for signing in across all websites. Changing or removing it means existing passkeys stop working until users register them again.')) ?></p>
<?php elseif (!$locked && $passkeyCount > 0): ?>
<p class="notice notice-warning"><?= e(t('Passkeys are bound to the host name. %d account(s) have passkeys for the current host name that will stop working if you change it, until they register them again.', $passkeyCount)) ?></p>
<?php endif ?>
<?php if ($site['domains'] === []): ?>
<p class="small-text"><?= e(t('No host name yet.')) ?></p>
<?php else: ?>
<div class="tab-wrap"><table class="listing">
<thead><tr><th scope="col"><?= e(t('Host name')) ?></th><th scope="col"><?= e(t('Role')) ?></th><th scope="col"><?= e(t('Status')) ?></th><th scope="col"><span class="visually-hidden"><?= e(t('Actions')) ?></span></th></tr></thead>
<tbody>
<?php
    foreach ($site['domains'] as $d):
        $field = '<input type="hidden" name="host" value="' . e($d['host']) . '">';
        $oldHosts = array_values(array_filter([$currentPrimary ?? '', $storedUrlHost]));
        $primaryFallbacks = !$d['is_primary']
            ? Talea\Core\SiteUrl::passkeyFallbacksForHosts($app->db(), $oldHosts, (string) $d['host'])
            : 0;
        $isVerified = Talea\Core\Domains::isVerified($app->db(), $d);
        $nextHost = '';
        if (!empty($d['is_primary'])) {
            foreach ($domainRows as $candidate) {
                if ((int) $candidate['domain_id'] !== (int) $d['domain_id'] && Talea\Core\Domains::isVerified($app->db(), $candidate)) {
                    $nextHost = (string) $candidate['host'];
                    break;
                }
            }
            if ($nextHost === '' && $isSiteOne) {
                foreach ($site['domains'] as $candidate) {
                    if ($candidate['kind'] === 'preview' && Talea\Core\Domains::isVerified($app->db(), $candidate)) {
                        $nextHost = (string) $candidate['host'];
                        break;
                    }
                }
            }
        }
        $removeFallbacks = !empty($d['is_primary'])
            ? Talea\Core\SiteUrl::passkeyFallbacksForHosts($app->db(), array_values(array_unique(array_filter([(string) $d['host'], $currentPrimary ?? '', $storedUrlHost]))), $nextHost)
            : 0;
        $primaryConfirm = $isSiteOne
            ? ($primaryFallbacks > 0
                ? t('Make %s the primary sign-in address for all websites? %d account(s) have passkeys for the current address that will stop working until registered again.', (string) $d['host'], $primaryFallbacks)
                : t('Make %s the primary sign-in address for all websites? Existing passkeys of the current address will stop working.', (string) $d['host']))
            : ($primaryFallbacks > 0
                ? t('Make %s the primary host name? %d account(s) have passkeys for the current address that will stop working until registered again.', (string) $d['host'], $primaryFallbacks)
                : '');
        $removeConfirm = $isSiteOne && !empty($d['is_primary'])
            ? ($removeFallbacks > 0
                ? t('Remove the primary sign-in address? %d account(s) have passkeys for it that will stop working across all websites.', $removeFallbacks)
                : t('Remove the primary sign-in address? Another host name will become primary and existing passkeys will stop working.'))
            : (!empty($d['is_primary']) && $removeFallbacks > 0
                ? t('Remove the primary host name? %d account(s) have passkeys for the current address that will stop working until registered again.', $removeFallbacks)
                : t('Remove this host name? The site stops answering on it.'));
?>
<tr>
	<td class="cell-main"><div class="cell-text"><span class="cell-title"><?= bdi($d['host']) ?></span><?= $d['host'] === $host ? '<span class="cell-sub">' . e(t('You are using this host name')) . '</span>' : '' ?></div></td>
	<td><?= $d['kind'] === 'preview' ? '<span class="badge">' . e(t('Preview address')) . '</span>' : ($d['is_primary'] ? '<span class="badge badge-published">' . e(t('Primary')) . '</span>' : ($d['redirect_to_primary'] ? '<span class="badge">' . e(t('Redirects to the primary')) . '</span>' : '<span class="badge">' . e(t('Alias')) . '</span>')) ?></td>
	<td><?= $d['verified_at'] !== null ? '<span class="badge badge-published">' . e(t('Verified')) . '</span>' : '<span class="badge">' . e(t('Not verified')) . '</span>' ?></td>
	<td class="cell-actions">
<?php if ($d['kind'] === 'preview'): ?>
		<span class="small-text"><?= e(t('Never indexed by search engines')) ?></span>
<?php else: ?>
<?php if ($d['verified_at'] === null): ?>
		<form class="inline" method="post" action="<?= $action('domain_check') ?>"><?= $csrf . $hidden . $field ?><button class="navigation" type="submit"><?= e(t('Check now')) ?></button><?php if (!$locked && !empty($d['is_primary'])): ?><?= $app->view->render('admin/reauth_dialog', ['app' => $app, 'id' => 'check-primary-' . (int) $d['domain_id'], 'action' => 'domain_check', 'watch' => [], 'title' => $isSiteOne ? t('Change the primary sign-in website') : t('Verify the primary host name'), 'text' => t('Verifying the primary host name activates it and sets the site address.'), 'button' => t('Check now')]) ?><?php endif ?></form>
<?php endif ?>
<?php if (!$d['is_primary']): ?>
<?php if (!$locked && $isVerified): ?>
		<form class="inline" method="post" action="<?= $action('domain_primary') ?>"<?= $primaryConfirm !== '' ? ' data-confirm="' . e($primaryConfirm) . '"' : '' ?>><?= $csrf . $hidden . $field ?><button class="navigation" type="submit"><?= e(t('Make primary')) ?></button><?= $app->view->render('admin/reauth_dialog', ['app' => $app, 'id' => 'primary-host-' . (int) $d['domain_id'], 'action' => 'domain_primary', 'watch' => [], 'title' => $isSiteOne ? t('Change the primary sign-in website') : t('Change the primary host name'), 'text' => $primaryConfirm !== '' ? $primaryConfirm : t('Changing the primary host name changes the site address.'), 'button' => t('Make primary')]) ?></form>
<?php endif ?>
		<form class="inline" method="post" action="<?= $action('domain_redirect') ?>"><?= $csrf . $hidden . $field ?><input type="hidden" name="redirect" value="<?= $d['redirect_to_primary'] ? '0' : '1' ?>"><button class="navigation" type="submit"><?= e($d['redirect_to_primary'] ? t('Answer on its own') : t('Redirect to the primary')) ?></button></form>
<?php endif ?>
<?php if (!($locked && !empty($d['is_primary']))): ?>
		<form class="inline" method="post" action="<?= $action('domain_remove') ?>" data-confirm="<?= e($removeConfirm) ?>"><?= $csrf . $hidden . $field ?><button class="navigation" type="submit"><?= e(t('Remove')) ?></button><?php if (!empty($d['is_primary'])): ?><?= $app->view->render('admin/reauth_dialog', ['app' => $app, 'id' => 'remove-primary-' . (int) $d['domain_id'], 'action' => 'domain_remove', 'watch' => [], 'title' => $isSiteOne ? t('Remove the primary sign-in website') : t('Remove the primary host name'), 'text' => $removeConfirm, 'button' => t('Remove')]) ?><?php endif ?></form>
<?php endif ?>
<?php endif ?>
	</td>
</tr>
<?php if ($d['verified_at'] === null && $d['kind'] === 'domain'): ?>
<tr>
	<td colspan="4" class="small-text">
<?php if ($address['dnsOnly']): ?>
		<?= e(t('Point the host name to this installation in the DNS. Then show that it is yours with this TXT record:')) ?>
		<ul>
			<li><code>_talea.<?= e($d['host']) ?></code> = <code><?= e(Talea\Core\Domains::txtValue((string) $d['token'])) ?></code></li>
		</ul>
<?php else: ?>
		<?= e(t('Point the host name to this installation in the DNS. Then show that it is yours, in one of two ways:')) ?>
		<ul>
			<li><?= e(t('Let this address answer on the host name:')) ?> <code>http://<?= e($d['host']) ?>/.well-known/talea-domain/<?= e($d['token']) ?></code> <?= e(t('(it does as soon as the host name points here)')) ?></li>
			<li><?= e(t('Or add this TXT record:')) ?> <code>_talea.<?= e($d['host']) ?></code> = <code><?= e(Talea\Core\Domains::txtValue((string) $d['token'])) ?></code></li>
		</ul>
<?php endif ?>
	</td>
</tr>
<?php endif ?>
<?php endforeach ?>
</tbody>
</table></div>
<?php endif ?>
<form class="form" method="post" action="<?= $action('domain_add') ?>" data-no-page-save>
<?= $csrf . $hidden ?>
<div class="row">
	<label for="host"><?= e(t('Add a host name')) ?></label>
	<div><input class="textfield" type="text" id="host" name="host" value="<?= e($addHostInput) ?>" maxlength="253" placeholder="www.example.com" required autocapitalize="none" spellcheck="false"<?= $addHostInvalid ? ' aria-invalid="true"' : '' ?>><span class="help"><?= e(t('Only the name: no http://, no port, no path.')) ?></span></div>
</div>
<?php if (!$locked && $domainRows === [] && !$needsVerification): ?>
<?= $app->view->render('admin/reauth_dialog', ['app' => $app, 'id' => 'add-primary-host', 'action' => 'domain_add', 'watch' => ['host'], 'unsaved' => $addHostUnsaved ? ['host'] : [], 'title' => $isSiteOne ? t('Change the primary sign-in website') : t('Set the primary host name'), 'text' => $isSiteOne ? t('The first host name becomes the primary sign-in address for all websites and sets the site address.') : t('The first host name becomes the primary host name and sets the site address.'), 'button' => t('Add')]) ?>
<?php endif ?>
<p class="buttons"><input class="btn" type="submit" value="<?= e(t('Add')) ?>"></p>
</form>

<?php elseif (!$locked):
    $primaryHostInput = $values['primary_host'] ?? ($primaryDomainHost ?? $storedUrlHost);
    $primaryHostInvalid = in_array('primary_host', $invalidFields, true);
    $primaryHostConfirm = in_array('primary_host_confirm', $invalidFields, true);
    $primaryHostConfirmChecked = ($values['primary_host_confirm'] ?? '') === '1';
    $primaryHostUnsaved = in_array('primary_host', $proofFields ?? [], true) || $primaryHostConfirm || $divergence !== null;
?>
<?php if ($passkeyCount > 0): ?>
<p class="notice notice-warning"><?= e(t('Passkeys are bound to the host name. %d account(s) have passkeys for the current host name that will stop working if you change it, until they register them again.', $passkeyCount)) ?></p>
<?php endif ?>
<form class="form" method="post" action="<?= e($module->url('primary_host')) ?>" data-no-page-save>
<?= $csrf ?>
<div class="row">
	<label for="primary_host"><?= e(t('Primary host name')) ?></label>
	<div><input class="textfield wide" type="text" id="primary_host" name="primary_host" value="<?= e($primaryHostInput) ?>" maxlength="253" placeholder="www.example.com" required autocapitalize="none" spellcheck="false"<?= $primaryHostInvalid ? ' aria-invalid="true"' : '' ?>><span class="help"><?= e(t('Only the name: no http://, no port, no path.')) ?></span></div>
</div>
<?php if ($primaryHostConfirm): ?>
<div class="row"><span class="caption"></span><div><input type="hidden" name="primary_host_confirm_shown" value="1"><label><input type="checkbox" name="primary_host_confirm" value="1"<?= $primaryHostConfirmChecked ? ' checked' : '' ?>> <?= e(t('Change the primary host name anyway')) ?></label></div></div>
<?php endif ?>
<?= $app->view->render('admin/reauth_dialog', ['app' => $app, 'id' => 'primary-host-single', 'action' => 'primary_host', 'watch' => ['primary_host', 'primary_host_confirm'], 'unsaved' => $primaryHostUnsaved ? ['primary_host'] : [], 'title' => t('Change the primary host name'), 'text' => t('Changing the primary host name changes the site address.'), 'button' => t('Change primary host name')]) ?>
<p class="buttons"><input class="btn" type="submit" value="<?= e(t('Change primary host name')) ?>"></p>
</form>
<?php endif ?>
