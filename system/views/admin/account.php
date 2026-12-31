<?php
/**
 * My account.
 *
 * @var Talea\Core\App $app
 * @var array<string, mixed> $user
 * @var string $csrf
 * @var list<array<string, mixed>> $keys the account's sign-in keys (passkeys)
 * @var int $remembered other browsers of the account with a valid "stay signed in" token
 * @var list<string> $backupCodes  backup codes just created (shown only once)
 * @var string $newSecret      two-factor sign-in being turned on (in progress)
 * @var string $uri
 * @var int $codesLeft
 * @var bool $claude  the Claude connection extension is enabled
 * @var list<array<string, mixed>> $tokens  personal tokens
 * @var list<array<string, mixed>> $apps  apps connected via OAuth (Claude connector)
 * @var string $newToken  token just created (shown only once)
 * @var string $mcpUrl
 * @var string $tab  the open screen (Admin\Account::TABS): only its forms are shown
 */
$action = e($app->url('admin.php?action=account&tab=' . $tab));
?>
<?php if ($backupCodes !== []): ?>
<div class="notice notice-ok">
	<p><strong><?= e(t('Two-factor sign-in is on.')) ?></strong> <?= e(t('Save your backup codes – each works once when you do not have your phone. They will not be shown again.')) ?></p>
	<p class="backup-codes"><?= implode(' &nbsp; ', array_map(e(...), $backupCodes)) ?></p>
</div>
<?php endif ?>

<?php if ($tab === 'details'): ?>
<form class="form" method="post" action="<?= $action ?>">
<?= $csrf ?><input type="hidden" name="op" value="profile">
<fieldset><legend><?= e(t('My details')) ?></legend>
<div class="row"><span class="caption"><?= e(t('User name')) ?></span><div><?= e($username['username']) ?> <span class="help"><?= e(t('Changed by an administrator in Users.')) ?></span></div></div>
<div class="row"><label for="name"><?= e(t('Name')) ?></label><div><input class="textfield wide" type="text" id="name" name="name" value="<?= e($username['name']) ?>" maxlength="100"><span class="help"><?= e(t('Shown with news items on the site.')) ?></span></div></div>
<div class="row"><label for="email"><?= e(t('Email')) ?></label><input class="textfield wide" type="email" id="email" name="email" value="<?= e($username['email']) ?>" maxlength="190"></div>
<div class="row"><label for="url"><?= e(t('My website')) ?></label><input class="textfield wide" type="url" id="url" name="url" value="<?= e($username['url']) ?>" maxlength="255" placeholder="https://"></div>
<div class="row"><label for="position"><?= e(t('Position in the company')) ?></label><input class="textfield wide" type="text" id="position" name="position" value="<?= e($username['position']) ?>" maxlength="100" placeholder="<?= e(t('e.g. head of sales')) ?>"></div>
<div class="row"><label for="photo"><?= e(t('My photo')) ?></label><div><input class="textfield wide" type="text" id="photo" name="photo" value="<?= e($username['photo']) ?>" maxlength="255" data-image><span class="help"><?= e(t('A square photo, 300 × 300 px is enough.')) ?></span></div></div>
<div class="row"><label for="bio"><?= e(t('A few sentences about me')) ?></label><div><textarea class="textbox low" id="bio" name="bio" rows="4" maxlength="1200"><?= e((string) $username['bio']) ?></textarea><span class="help"><?= e(t('Shown as a short profile under your news items. What you do in the company and your background.')) ?></span></div></div>
<div class="row"><label for="language"><?= e(t('Administration language')) ?></label><div><select id="language" name="language">
<?php
// the selected language is the one the admin actually runs in (without an own choice, the site language, if the admin supports it)
$adminLanguage = Talea\Core\Language::base($username['language'] ?: Talea\Core\Language::defaults($app->settings()));
$adminLanguage = isset(Talea\Core\Language::ADMIN_LANGUAGES[$adminLanguage]) ? $adminLanguage : 'en';
foreach (Talea\Core\Language::ADMIN_LANGUAGES as $languageCode => $languageName): ?>
	<option value="<?= e($languageCode) ?>"<?= $adminLanguage === $languageCode ? ' selected' : '' ?>><?= e($languageName) ?></option>
<?php endforeach ?>
</select><span class="help">Language</span></div></div>
<?php if ($adminLanguage === 'de'): ?>
<?php $adminRegister = Talea\Core\Language::adminRegister($username, $app->settings()); ?>
<div class="row"><label for="register"><?= e(t('Form of address in German')) ?></label><div><select id="register" name="register">
	<option value="formal"<?= $adminRegister === 'formal' ? ' selected' : '' ?>><?= e(t('Formal (Sie)')) ?></option>
	<option value="informal"<?= $adminRegister === 'informal' ? ' selected' : '' ?>><?= e(t('Informal (du)')) ?></option>
</select><span class="help"><?= e(t('How the German administration addresses you. The texts for visitors have their own setting in Settings.')) ?></span></div></div>
<?php endif ?>
</fieldset>
<p class="buttons"><input class="btn" type="submit" value="<?= e(t('Save details')) ?>"></p>
<?php // a changed e-mail asks for the current password in this dialog when the form is sent (image/admin.js, data-reauth) ?>
<dialog class="confirmation reauth" id="email-confirm" data-reauth="email" aria-labelledby="email-confirm-title" aria-describedby="email-confirm-text">
	<h2 id="email-confirm-title"><?= e(t('Change your e-mail address')) ?></h2>
	<p class="reauth-text" id="email-confirm-text"><?= str_replace('%s', '<strong data-reauth-value></strong>', e(t('Password resets will go to %s from now on, and the old address gets a notice.'))) ?></p>
	<?= $app->view->render('admin/fresh_proof', ['app' => $app, 'id' => 'email']) ?>
	<div><button class="btn" type="submit"><?= e(t('Change e-mail')) ?></button> <button class="navigation" type="button" commandfor="email-confirm" command="close"><?= e(t('Cancel')) ?></button></div>
</dialog>
</form>
<?php endif ?>

<?php if ($tab === 'password'): ?>
<form class="form" method="post" action="<?= $action ?>" autocomplete="off">
<?= $csrf ?><input type="hidden" name="op" value="password">
<fieldset><legend><?= e(t('Change password')) ?></legend>
<?= $app->view->render('admin/fresh_proof', ['app' => $app, 'id' => 'current']) ?>
<div class="row"><label for="new_password"><?= e(t('New password')) ?></label><div><input class="textfield" type="password" id="new_password" name="new_password" size="30" minlength="10" autocomplete="new-password" required><span class="help"><?= e(t('At least 10 characters.')) ?></span></div></div>
<div class="row"><label for="new_password_again"><?= e(t('New password again')) ?></label><div><input class="textfield" type="password" id="new_password_again" name="new_password_again" size="30" autocomplete="new-password" required></div></div>
<?php if ($tokens !== []): ?>
<div class="row"><span class="caption"><?= e(t('Connections')) ?></span><div class="options"><label><input type="checkbox" name="revoke_tokens" value="1" checked> <?= e(t('also revoke AI and API tokens')) ?></label>
	<span class="help"><?= e(t('A token works without the password and without two-factor sign-in. If you are changing the password because you suspect misuse, leave this ticked and create the connection again afterwards.')) ?></span></div></div>
<?php endif ?>
<?php if ($apps !== []): ?>
<p class="help"><?= e(t('AI apps connected to this account are disconnected with the new password – reconnect them afterwards.')) ?></p>
<?php endif ?>
</fieldset>
<p class="buttons"><input class="btn" type="submit" value="<?= e(t('Change password')) ?>"></p>
</form>

<?php if ($remembered > 0): ?>
<form class="form" method="post" action="<?= $action ?>">
<?= $csrf ?><input type="hidden" name="op" value="remember_end">
<fieldset><legend><?= e(t('Stay signed in')) ?></legend>
<p><?= e(t('Other devices where you ticked “Stay signed in”: %d. They sign in again without the password until the 30 days are over.', $remembered)) ?></p>
<p class="buttons"><button class="navigation danger" type="submit" data-confirm="<?= e(t('End “Stay signed in” on all other devices? They will have to sign in again once their current session ends.')) ?>"><?= e(t('End on all other devices')) ?></button></p>
</fieldset>
</form>
<?php endif ?>
<?php endif ?>

<?php if ($tab === 'sign-in'): ?>
<form class="form" method="post" action="<?= $action ?>" autocomplete="off">
<?= $csrf ?>
<fieldset><legend><?= e(t('Two-factor sign-in')) ?></legend>
<?php if ($username['totp_secret'] !== ''): ?>
<p><span class="badge badge-published"><?= e(t('on')) ?></span> <?= e($keys !== []
	? t('Your passkeys and authenticator app protect the sign-in.')
	: t('Your authenticator app protects the sign-in.')) ?></p>
<input type="hidden" name="op" value="totp_off">
<?= $app->view->render('admin/fresh_proof', ['app' => $app, 'id' => 'off']) ?>
<p class="buttons"><button class="navigation" type="submit"><?= e(t($keys !== [] ? 'Turn off the code from the app' : 'Turn off two-factor sign-in')) ?></button></p>
<?php elseif ($newSecret !== ''): ?>
<input type="hidden" name="op" value="totp_confirm">
<ol>
	<li><?= e(t('In your authenticator app (Google Authenticator, Microsoft Authenticator, 1Password, Aegis…) add a new account by scanning the QR code:')) ?><br>
		<span class="totp-qr"><?= Talea\Core\Qr::svg($uri, t('QR code for the authenticator app')) ?></span><br>
		<?= e(t('Cannot scan it? Add the account by typing the key:')) ?><br><code class="totp-key"><?= e(trim(chunk_split($newSecret, 4, ' '))) ?></code><br><small><a href="<?= e($uri) ?>"><?= e(t('On a phone you can tap here – the link opens your authenticator app.')) ?></a></small></li>
	<li><?= e(t('Enter the six-digit code shown by the app:')) ?></li>
</ol>
<div class="row"><label for="code"><?= e(t('Code from the app')) ?></label><div><input class="textfield" type="text" id="code" name="code" size="12" maxlength="7" inputmode="numeric" autocomplete="one-time-code" required autofocus></div></div>
<p class="buttons"><input class="btn" type="submit" value="<?= e(t('Confirm and turn on')) ?>"></p>
<?php else: ?>
<?php if ($keys !== []): ?>
<p><span class="badge badge-published"><?= e(t('on')) ?></span> <?= e(t('Your passkeys protect the sign-in.')) ?></p>
<?php else: ?>
<p><?= e(t('Your account is protected by a password only. With two-factor sign-in, nobody can sign in without your phone – even if they guess or steal the password.')) ?></p>
<?php endif ?>
<input type="hidden" name="op" value="totp_start">
<p class="buttons"><input class="btn" type="submit" value="<?= e(t($keys !== [] ? 'Add an authenticator app' : 'Turn on two-factor sign-in')) ?>"></p>
<?php // the current password is asked for in this dialog when the form is sent (image/admin.js, data-reauth) ?>
<dialog class="confirmation reauth" id="start-confirm" data-reauth="" aria-labelledby="start-confirm-title" aria-describedby="start-confirm-text">
	<h2 id="start-confirm-title"><?= e(t('Turn on two-factor sign-in')) ?></h2>
	<p class="reauth-text" id="start-confirm-text"><?= e(t('This starts the setup of an authenticator app. Confirm with the current password.')) ?></p>
	<?= $app->view->render('admin/fresh_proof', ['app' => $app, 'id' => 'start']) ?>
	<div><button class="btn" type="submit"><?= e(t('Turn on two-factor sign-in')) ?></button> <button class="navigation" type="button" commandfor="start-confirm" command="close"><?= e(t('Cancel')) ?></button></div>
</dialog>
<?php endif ?>
</fieldset>
</form>

<?php $primaryHost = $primaryHost ?? null; $isPrimarySite = $isPrimarySite ?? true; ?>
<form class="form" method="post" action="<?= $action ?>"<?= $isPrimarySite ? ' data-passkey="' . $action . '"' : '' ?>>
<?= $csrf ?>
<fieldset><legend><?= e(t('Passkeys')) ?></legend>
<p><?= e($username['totp_secret'] !== ''
	? t('Fingerprint, face recognition or a security key instead of a code. The code and the backup codes keep working.')
	: t('With it you sign in without a password. The first passkey turns on two-factor sign-in, and you get backup codes.')) ?></p>
<?php if ($primaryHost !== null): ?>
<p class="help"><?= e(t('A passkey registered on the primary website (%s) works for signing in to all websites.', $primaryHost)) ?></p>
<?php endif ?>
<?php if ($keys !== []): ?>
<div class="tab-wrap">
<table class="listing">
<thead><tr><th scope="col"><?= e(t('Devices')) ?></th><th scope="col"><?= e(t('Added')) ?></th><th scope="col"><?= e(t('Last used')) ?></th><th scope="col"><?= e(t('Actions')) ?></th></tr></thead>
<tbody>
<?php foreach ($keys as $k): ?>
<tr>
	<td><?= e($k['name']) ?></td>
	<td class="number"><?= e(format_date((string) $k['created_at'])) ?></td>
	<td class="number"><?= $k['used_at'] !== null ? e(format_date((string) $k['used_at'])) : '–' ?></td>
	<td class="actions">
<?php if ($primaryHost !== null && $k['rp_id'] === $primaryHost): ?>
		<span class="badge badge-published"><?= e(t('All websites')) ?></span>
<?php elseif ($primaryHost !== null && $k['rp_id'] !== ''): ?>
		<span class="help"><?= e(t('Only for %s – register a new passkey on %s so it works for all websites.', (string) $k['rp_id'], $primaryHost)) ?></span>
<?php elseif ($k['rp_id'] !== '' && $k['rp_id'] !== Talea\Core\Passkey::rpId($app->settings()->get('site_url'))): ?>
		<span class="help"><?= e(t('For %s – it works only there.', (string) $k['rp_id'])) ?></span>
<?php endif ?>
<?php if ($isPrimarySite && (int) ($k['discoverable'] ?? 0) !== 1): ?>
		<button class="navigation" type="button" data-passkey-add data-passkey-replace="<?= e($k['public_id']) ?>"><?= e(t('Register again')) ?></button>
		<span class="help"><?= e(t('It may work only after the password. Register it again to sign in with it alone.')) ?></span>
<?php endif ?>
		<button class="navigation danger" type="submit" name="passkey_id" value="<?= e($k['public_id']) ?>" data-confirm="<?= e($username['totp_secret'] !== '' ? t('Remove this passkey? You can still sign in with the code from the app.') : t('Remove this passkey? Without another passkey or the code from the app, two-factor sign-in turns off.')) ?>"><?= e(t('Delete')) ?></button></td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
<input type="hidden" name="op" value="passkey_delete">
<?php endif ?>
<div class="row"><label for="passkey-name"><?= e(t('Device name')) ?></label><div><input class="textfield" type="text" id="passkey-name" name="name" size="30" maxlength="80" placeholder="<?= e(t('e.g. MacBook, phone')) ?>"></div></div>
<?= $app->view->render('admin/fresh_proof', ['app' => $app, 'id' => 'passkey', 'passkeyAdd' => $isPrimarySite, 'help' => t('Needed to add or remove a passkey.')]) ?>
<?php if (!$isPrimarySite && $primaryHost !== null): ?>
<p class="buttons"><button class="navigation" type="submit" name="op" value="passkey_primary_start"><?= e(t('Add a passkey on %s', $primaryHost)) ?></button></p>
<?php else: ?>
<p class="buttons"><button class="navigation" type="button" data-passkey-add><?= e(t('Add a passkey from this device')) ?></button></p>
<p class="notice notice-error" data-passkey-error hidden role="alert"></p>
<p class="help" data-passkey-unsupported hidden><?= e(t('This browser does not support passkeys, or the site is not running on HTTPS.')) ?></p>
<?php endif ?>
</fieldset>
</form>

<?php if ($keys !== []): ?>
<form class="form" method="post" action="<?= $action ?>" autocomplete="off">
<?= $csrf ?><input type="hidden" name="op" value="passkey_only">
<fieldset><legend><?= e(t('Passkey-only sign-in')) ?></legend>
<div class="row"><span class="caption"></span><div class="options"><label><input type="checkbox" name="passkey_only" value="1"<?= $passkeyOnlyWanted ? ' checked' : '' ?>> <?= e(t('Sign in with a passkey only')) ?></label>
	<span class="help"><?= e(t('Your password alone or with the app code is then no longer enough. You need the passkey, or password and backup code.')) ?></span></div></div>
<?php if ($siteRequires): ?>
<p class="help"><?= e(t('The site requires passkey-only sign-in for every account that has a passkey.')) ?></p>
<?php endif ?>
<?php if ($passkeyOnlyWanted && $workingKeys === 0): ?>
<p class="help"><?= e(t('Not in force yet: add a passkey for this site.')) ?></p>
<?php endif ?>
<?= $app->view->render('admin/fresh_proof', ['app' => $app, 'id' => 'only']) ?>
<p class="buttons"><input class="btn" type="submit" value="<?= e(t('Save')) ?>"></p>
</fieldset>
</form>
<?php endif ?>
<?php if ($username['totp_secret'] !== '' || $keys !== []): ?>
<form class="form" method="post" action="<?= $action ?>" autocomplete="off">
<?= $csrf ?><input type="hidden" name="op" value="backup_codes_new">
<fieldset><legend><?= e(t('Backup codes')) ?></legend>
<p><?= e(t('Backup codes left: %d.', $codesLeft)) ?><?php if ($codesLeft <= 3): ?> <strong><?= e(t('They are running low. Create new ones – the old ones stop working.')) ?></strong><?php endif ?></p>
<?= $app->view->render('admin/fresh_proof', ['app' => $app, 'id' => 'codes']) ?>
<p class="buttons"><button class="navigation" type="submit" data-confirm="<?= e(t('Create new backup codes? The ones you have stop working.')) ?>"><?= e(t('New backup codes')) ?></button></p>
</fieldset>
</form>
<?php endif ?>
<script src="<?= e($app->url('image/passkeys.js')) ?>?v=<?= e(TALEA_VERSION) ?>" defer></script>
<?php endif ?>

<?php if ($claude && $tab === 'claude'): ?>
<?php // the buttons of the listed connections (switch, disconnect, revoke) belong to this form through their form attribute;
// per-connection site selection uses its own form inside <details>, and the new-token form below has "Create token" as its only button ?>
<form id="claude-connections" method="post" action="<?= $action ?>"><?= $csrf ?></form>
<div class="form">
<fieldset id="claude"><legend><?= e(t('AI connections')) ?></legend>
<?php if ($newToken !== ''): ?>
<div class="notice notice-ok">
	<p><strong><?= e(t('The token has been created.')) ?></strong> <?= e(t('Copy it now – it will not be shown again.')) ?></p>
	<p><code class="totp-key"><?= e($newToken) ?></code></p>
	<p><?= e(t('In Claude Code, run:')) ?></p>
	<p><code class="totp-key" style="font-size:12px">claude mcp add --transport http talea <?= e($mcpUrl) ?> --header "Authorization: Bearer <?= e($newToken) ?>"</code></p>
	<p class="help"><?= e(t('For tools with automatic sign-in (such as the Claude app), add a custom connector with the address %s – no token needed.', $mcpUrl)) ?></p>
</div>
<?php endif ?>
<p><?= e(t('Tools with automatic sign-in (such as the Claude app) connect with the address %s – no token to copy. Create a personal token below for Claude Code and other tools.', $mcpUrl)) ?></p>
<?php $accessLabel = array_map(fn (string $label): string => t($label), Talea\Front\OAuth::ACCESS_LABELS); ?>
<?php
// the tool set of a connection and the button that switches it ("<set>:token:<public id>" or "<set>:app:<client_id>")
$offeredSets = Talea\Mcp\Catalog::offered($app->settings());
$toolSetName = fn (string $set): string => match ($set) { 'essentials' => t('essentials'), 'migration' => t('migration'), 'fleet' => t('fleet console'), default => t('all tools') };
$toolSetLabel = fn (string $set): string => '<span class="badge">' . e($toolSetName($set)) . '</span>';
$toolSetSwitch = fn (string $set, string $target): string => '<details><summary>' . e(t('Change the tool set')) . '</summary><div class="navigation-row">'
    . implode('', array_map(fn (string $other): string => '<button class="navigation" type="submit" form="claude-connections" name="tool_set_switch" value="' . e($other . ':' . $target) . '">' . e(t('Use %s', $toolSetName($other))) . '</button>',
        array_values(array_diff($offeredSets, [$set])))) . '</div></details>';
$sitesList = $selectableSites ?? [];
$siteBadge = function (?string $raw) use ($sitesList): string {
    if ($sitesList === []) {
        return '';
    }
    $summary = Talea\Core\ClaudeConnection::siteSummary($raw, $sitesList);
    if ($summary['unrestricted']) {
        return ' <span class="badge">' . e(t('all allowed sites')) . '</span>';
    }
    if ($summary['names'] === []) {
        return ' <span class="badge badge-error">' . e(t('no sites')) . '</span>';
    }
    $shown = array_slice($summary['names'], 0, 2);
    $more = count($summary['names']) - count($shown);

    return ' <span class="badge">' . implode(', ', array_map(bdi(...), $shown)) . ($more > 0 ? ' (+' . $more . ')' : '') . '</span>';
};
$ownFresh = (int) ($ownFresh ?? 0);
$siteSwitch = function (?string $raw, string $target, ?array $commonAllowed) use ($app, $sitesList, $action, $csrf, $ownFresh): string {
    if ($sitesList === []) {
        return '';
    }
    $summary = Talea\Core\ClaudeConnection::siteSummary($raw, $sitesList);
    $allowedPublicIds = $commonAllowed === null
        ? array_column($sitesList, 'public_id')
        : array_values(array_map(static fn (array $s): string => $s['public_id'], array_filter($sitesList, static fn (array $s): bool => in_array($s['site_id'], $commonAllowed, true))));
    $dialogId = 'sites-confirm-' . preg_replace('/[^a-zA-Z0-9_-]/', '-', $target);
    $checks = '';
    foreach ($sitesList as $site) {
        $checked = in_array($site['public_id'], $summary['selected_public_ids'], true) ? ' checked' : '';
        $checks .= '<label class="connection-site-option"><input type="checkbox" name="sites[]" value="' . e($site['public_id']) . '"' . $checked . '><span>'
            . bdi($site['name']) . ($site['current'] ? ' <span class="badge badge-plan">' . e(t('this site')) . '</span>' : '')
            . ($site['host'] !== null ? ' <span class="help">' . e($site['host']) . '</span>' : '') . '</span></label>';
    }

    return '<details class="connection-sites"><summary>' . e(t('Change sites')) . '</summary>'
        . '<form class="connection-sites-form" method="post" action="' . $action . '">' . $csrf
        . '<input type="hidden" name="op" value="connection_sites"><input type="hidden" name="target" value="' . e($target) . '">'
        . '<div class="connection-sites-list">' . $checks . '</div>'
        . '<p class="help">' . e(t('Changes take effect from the next call without creating a new token.')) . '</p>'
        . '<noscript>' . $app->view->render('admin/fresh_proof', ['app' => $app, 'id' => $dialogId . '-plain', 'help' => t('Only needed when adding sites.')]) . '</noscript>'
        . '<div class="navigation-row"><button class="navigation" type="submit">' . e(t('Save sites')) . '</button></div>'
        . '<dialog class="confirmation reauth" id="' . e($dialogId) . '" data-reauth-adds="sites[]" data-reauth-allowed="' . e(implode(' ', $allowedPublicIds)) . '"' . ($ownFresh > 0 ? ' data-fresh="' . $ownFresh . '"' : '') . ' aria-labelledby="' . e($dialogId) . '-title" aria-describedby="' . e($dialogId) . '-text">'
        . '<h2 id="' . e($dialogId) . '-title">' . e(t('Allow additional sites')) . '</h2>'
        . '<p class="reauth-text" id="' . e($dialogId) . '-text">' . e(t('Allowing additional sites expands what this connection can reach. Confirm with your current password or passkey.')) . '</p>'
        . $app->view->render('admin/fresh_proof', ['app' => $app, 'id' => $dialogId])
        . '<div><button class="btn" type="submit">' . e(t('Save sites')) . '</button> <button class="navigation" type="button" commandfor="' . e($dialogId) . '" command="close">' . e(t('Cancel')) . '</button></div>'
        . '</dialog>'
        . '</form></details>';
};
$defaultSelectedSites = array_values(array_map(static fn (array $s): string => $s['public_id'], array_filter($sitesList, static fn (array $s): bool => $s['current'])));
?>
<?php if ($apps === [] && $tokens === []): ?>
<p><?= e(t('No AI connected yet.')) ?></p>
<?php endif ?>
<?php if ($apps !== []): ?>
<h2><?= e(t('Connected applications')) ?></h2>
<?php foreach ($apps as $a):
    $appAllowedRaw = array_key_exists('allowed_sites', $a) && $a['allowed_sites'] !== null ? (string) $a['allowed_sites'] : null;
    $appCommon = array_key_exists('common_allowed_sites', $a) ? $a['common_allowed_sites'] : Talea\Core\ClaudeConnection::parseAllowedSites($appAllowedRaw); ?>
<div class="connection"><p><span class="badge"><?= e($a['name']) ?></span> <span class="badge"><?= e($accessLabel[$a['access']] ?? $accessLabel['read']) ?></span> <?= $toolSetLabel((string) $a['tool_set']) ?><?= $siteBadge($appAllowedRaw) ?> <?= e(t('connected %s', format_date($a['created_at']))) ?>, <?= e($a['used_at'] ? t('last used %s', format_date($a['used_at'], true)) : t('not used yet')) ?></p>
	<div class="navigation-row"><a class="navigation" href="<?= e($app->url('admin.php?module=claude&action=edit&kind=app&id=' . $a['client_id'])) ?>"><?= e(t('Edit')) ?></a><?= $toolSetSwitch((string) $a['tool_set'], 'app:' . $a['client_id']) ?><?= $siteSwitch($appAllowedRaw, 'app:' . $a['client_id'], $appCommon) ?>
	<button class="navigation danger" type="submit" form="claude-connections" name="disconnect_client" value="<?= e($a['client_id']) ?>" data-confirm="<?= e(t('%s loses access immediately. Revoke?', (string) $a['name'])) ?>"><?= e(t('Revoke')) ?></button></div></div>
<?php endforeach ?>
<?php endif ?>
<p><?= e(t('An AI connection works with the site')) ?> <strong><?= e(t('in your name and with your permissions')) ?></strong>: <?= e(t((int) $username['admin'] === 2 ? 'write and edit pages and news, and manage categories, collections and the look of the site.' : 'write and edit news.')) ?> <?= e(t('It creates new news items as drafts and new pages as hidden. All its changes are in the Change log. Protect the token like a password.')) ?></p>
<?php foreach ($tokens as $t):
    $tokenAllowedRaw = array_key_exists('allowed_sites', $t) && $t['allowed_sites'] !== null ? (string) $t['allowed_sites'] : null; ?>
<div class="connection"><p><span class="badge"><?= e($t['name']) ?></span> <span class="badge"><?= e($accessLabel[$t['access']] ?? $accessLabel['read']) ?></span> <?= $toolSetLabel((string) $t['tool_set']) ?><?= $siteBadge($tokenAllowedRaw) ?> <?= e(t('created %s', format_date($t['created_at']))) ?>, <?= e($t['used_at'] ? t('last used %s', format_date($t['used_at'], true)) : t('not used yet')) ?>,
	<?= $t['expires_at'] === null ? e(t('no expiry')) : ($t['expires_at'] < date('Y-m-d H:i:s') ? '<strong>' . e(t('expired %s', format_date($t['expires_at']))) . '</strong>' : e(t('valid until %s', format_date($t['expires_at'])))) ?></p>
	<div class="navigation-row"><a class="navigation" href="<?= e($app->url('admin.php?module=claude&action=edit&kind=token&id=' . $t['public_id'])) ?>"><?= e(t('Edit')) ?></a><?= $toolSetSwitch((string) $t['tool_set'], 'token:' . $t['public_id']) ?><?= $siteSwitch($tokenAllowedRaw, 'token:' . $t['public_id'], Talea\Core\ClaudeConnection::parseAllowedSites($tokenAllowedRaw)) ?>
	<button class="navigation danger" type="submit" form="claude-connections" name="delete_token" value="<?= e($t['public_id']) ?>" data-confirm="<?= e(t('%s loses access immediately. Revoke?', (string) $t['name'])) ?>"><?= e(t('Revoke')) ?></button></div></div>
<?php endforeach ?>
<form method="post" action="<?= $action ?>">
<?= $csrf ?>
<div class="row"><label for="token-name"><?= e(t('Name of the new token')) ?></label><div><input class="textfield" type="text" id="token-name" name="name" maxlength="100" size="30" placeholder="<?= e(t('e.g. AI on my laptop')) ?>"></div></div>
<div class="row"><label for="token-lifetime"><?= e(t('Valid for')) ?></label><div><select id="token-lifetime" name="lifetime">
<?php foreach (Talea\Admin\Account::TOKEN_LIFETIMES as $days): ?>
	<option value="<?= $days ?>"<?= $days === 365 ? ' selected' : '' ?>><?= e($days === 0 ? t('no expiry') : ($days === 365 ? t('1 year') : t('%d days', $days))) ?></option>
<?php endforeach ?>
</select><span class="help"><?= e(t('An expired token stops working on its own; you then create a new one. A token nobody uses for %d days is reported in System status.', Talea\Core\SecurityHygiene::CONNECTION_DAYS)) ?></span></div></div>
<?= $app->view->render('admin/connection-access', ['role' => t(Talea\Core\Auth::TYPES[(int) $username['admin']] ?? ''), 'selected' => 'drafts', 'toolSet' => 'all', 'offered' => $offeredSets]) ?>
<?= $app->view->render('admin/connection-sites', ['selectableSites' => $sitesList, 'selectedSites' => $defaultSelectedSites, 'help' => 'Choose at least one site. The token can only reach the sites you tick here (and never more than your account allows).']) ?>
<p class="buttons"><button class="btn" type="submit" name="op" value="token_new"><?= e(t('Create token')) ?></button></p>
<?php // the current password is asked for in this dialog when the form is sent (image/admin.js, data-reauth) ?>
<dialog class="confirmation reauth" id="token-confirm" data-reauth="" aria-labelledby="token-confirm-title" aria-describedby="token-confirm-text">
	<h2 id="token-confirm-title"><?= e(t('Create a token')) ?></h2>
	<p class="reauth-text" id="token-confirm-text"><?= e(t('A token gives a connection lasting access to this site. Confirm with the current password.')) ?></p>
	<?= $app->view->render('admin/fresh_proof', ['app' => $app, 'id' => 'token']) ?>
	<div><button class="btn" type="submit" name="op" value="token_new"><?= e(t('Create token')) ?></button> <button class="navigation" type="button" commandfor="token-confirm" command="close"><?= e(t('Cancel')) ?></button></div>
</dialog>
</form>
</fieldset>
</div>
<?php endif ?>
