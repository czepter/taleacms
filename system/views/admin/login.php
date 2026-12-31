<?php
/**
 * Sign-in to the admin.
 *
 * @var Talea\Core\App $app
 * @var string|null $error
 * @var string $login
 * @var bool $remember  "stay signed in" was ticked (kept when the password was wrong)
 * @var bool $code  second step: the password is already correct, waiting for the code from the authenticator app
 * @var bool $appCode  second step: the account has an authenticator app (else it has passkeys only and the field takes a backup code)
 * @var bool $keys  show the passkey button: the account waiting for the second step has keys for this host, or on the first step any account has one
 * @var bool $legacyTargetKey  second step of central sign-in: the pending account has no passkey on the primary website, only an older local passkey on the target host
 * @var bool $local  true when signing in locally on a non-primary site (emergency access or legacy passkey)
 * @var ?string $primaryHost  confirmed primary host of site 1 in multisite mode
 * @var array{site_id: int, public_id: string, name: string, host: string, flow: string, to: ?string, local_url: string}|null $centralTarget
 */
$local = !empty($local);
$legacyTargetKey = !empty($legacyTargetKey);
$centralTarget = $centralTarget ?? null;
$formAction = $local ? $app->url('admin.php?action=local') : $app->url('admin.php');
?>
<!doctype html>
<html lang="<?= e(Talea\Core\Language::code()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<script src="<?= e($app->url('image/theme.js')) ?>?v=<?= e(TALEA_VERSION) ?>"></script>
<script src="<?= e($app->url('image/password.js')) ?>?v=<?= e(TALEA_VERSION) ?>" defer></script>
<title><?= e(t('Sign in')) ?> – Talea</title>
<?= Talea\Front\SiteIdentity::icons($app->settings(), $app->request->basePath(), true) ?>
<link rel="preload" href="<?= e($app->url('image/fonts/schibsted-grotesk-latin.woff2')) ?>" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= e($app->url('image/admin.css')) ?>?v=<?= e(TALEA_VERSION) ?>">
</head>
<body class="login">
<div class="login-card">
<?= $app->view->render('admin/logo', ['height' => 36]) ?>
<h1><?= e($centralTarget !== null ? t('Sign in to %s', $centralTarget['name']) : ($local ? t('Local sign-in') : t('Sign in to the administration'))) ?></h1>
<?php if ($centralTarget !== null): ?>
<p class="help"><?= e(t('Signing in via the primary website for %s.', $centralTarget['host'])) ?></p>
<?php elseif ($local && !empty($primaryHost)): ?>
<p class="help"><?= e(t('Local sign-in for this website (emergency access or an older passkey of this address). Normally you sign in via %s.', (string) $primaryHost)) ?></p>
<?php endif ?>
<?php if ($error !== null): ?>
<p class="notice notice-error" role="alert"><?= e($error) ?></p>
<?php elseif ($app->request->get('password') === 'changed'): ?>
<p class="notice notice-ok" role="status"><?= e(t('The password has been changed. Sign in with the new password.')) ?></p>
<?php endif ?>
<?php $demo = Talea\Core\Demo::account(); ?>
<?php if ($demo !== null && !$code): // the public demo (2.6): the shared account is filled in ?>
<p class="notice notice-ok"><?= e(t('This is the public demo of Talea. Sign in as %s with the password %s. Everything you change disappears at the next hourly reset.', $demo['username'], $demo['password'])) ?></p>
<?php endif ?>
<?php if ($code && $legacyTargetKey && $centralTarget !== null): ?>
<div class="notice notice-actions">
	<p><?= e(t('Your passkey is still registered only for %s. Sign in locally there and then register a new passkey on %s in My account so it works for all websites.', $centralTarget['host'], (string) $primaryHost)) ?></p>
	<p class="login-link"><a class="btn" href="<?= e($centralTarget['local_url']) ?>"><?= e(t('Sign in locally on %s', $centralTarget['host'])) ?></a></p>
</div>
<?php endif ?>
<form method="post" action="<?= e($formAction) ?>">
<?= $app->session->csrfField() ?>
<?php if ($local): ?><input type="hidden" name="local_login" value="1"><?php endif ?>
<?php if ($centralTarget !== null): ?>
<input type="hidden" name="central_target" value="<?= e($centralTarget['public_id']) ?>">
<input type="hidden" name="central_host" value="<?= e($centralTarget['host']) ?>">
<input type="hidden" name="central_flow" value="<?= e($centralTarget['flow']) ?>">
<?php if ($centralTarget['to'] !== null): ?><input type="hidden" name="central_to" value="<?= e($centralTarget['to']) ?>"><?php endif ?>
<?php endif ?>
<?php if ($code): ?>
<input type="hidden" name="step" value="code">
<?php if ($appCode): ?>
<p><?= e(t('Enter the six-digit code from your authenticator app. No phone? Use one of your backup codes.')) ?></p>
<?php elseif ($legacyTargetKey): ?>
<p><?= e(t('Alternatively, enter one of your backup codes.')) ?></p>
<?php else: ?>
<p><?= e(t('Confirm with your passkey. No passkey at hand? Enter one of your backup codes.')) ?></p>
<?php endif ?>
<div class="login-field"><label for="code"><?= e(t($appCode ? 'Verification code:' : 'Backup code:')) ?></label> <input class="textfield" type="text" id="code" name="code" size="20" maxlength="24"<?= $appCode ? ' inputmode="numeric"' : ' autocapitalize="off" spellcheck="false"' ?> autocomplete="one-time-code" required<?= $appCode ? ' autofocus' : '' ?>></div>
<?php else: ?>
<div class="login-field"><label for="user"><?= e(t('User name or e-mail')) ?></label> <input class="textfield" type="text" id="user" name="username" value="<?= e($demo !== null && $login === '' ? $demo['username'] : $login) ?>" size="20" maxlength="190" autocomplete="username" required autofocus></div>
<div class="login-field"><label for="password"><?= e(t('Password')) ?></label> <span class="password-field"><input class="textfield" type="password" id="password" name="password" size="20" autocomplete="current-password" required<?= $demo !== null ? ' value="' . e($demo['password']) . '"' : '' ?>><?= $app->view->render('admin/password_toggle', ['for' => 'password']) ?></span></div>
<p class="login-remember"><label><input type="checkbox" name="remember" value="1"<?= $remember ? ' checked' : '' ?>> <?= e(t('Stay signed in for %s days', (string) Talea\Core\Auth::REMEMBER_DAYS)) ?></label></p>
<?php endif ?>
<p><input class="btn" type="submit" value="<?= e(t($code ? 'Verify code' : 'Sign in')) ?>"></p>
</form>
<?php if (!empty($keys)): // the first step: any passkey kept on the device; after the password: the account's keys ?>
<form method="post" action="<?= e($formAction) ?>" data-passkey="<?= e($formAction) ?>"<?= $code ? '' : ' data-passkey-optional' ?>>
<?= $app->session->csrfField() ?>
<?php if ($local): ?><input type="hidden" name="local_login" value="1"><?php endif ?>
<?php if ($centralTarget !== null): ?>
<input type="hidden" name="central_target" value="<?= e($centralTarget['public_id']) ?>">
<input type="hidden" name="central_host" value="<?= e($centralTarget['host']) ?>">
<input type="hidden" name="central_flow" value="<?= e($centralTarget['flow']) ?>">
<?php if ($centralTarget['to'] !== null): ?><input type="hidden" name="central_to" value="<?= e($centralTarget['to']) ?>"><?php endif ?>
<?php endif ?>
<p class="login-or"><?= e(t('or')) ?></p>
<p><button class="btn" type="button" data-passkey-signin><?= e(t('Sign in with fingerprint or passkey')) ?></button></p>
<p class="notice notice-error" data-passkey-error hidden role="alert"></p>
<p class="small-text" data-passkey-unsupported hidden><?= e(t('This browser does not support passkeys, or the site is not running on HTTPS.')) ?></p>
</form>
<script src="<?= e($app->url('image/passkeys.js')) ?>?v=<?= e(TALEA_VERSION) ?>" defer></script>
<?php endif ?>
<?php if (!$code): ?>
<p class="login-link"><a href="<?= e($app->url('admin.php?action=password')) ?>"><?= e(t('Forgotten your password?')) ?></a></p>
<?php if ($local && !empty($primaryHost)): ?>
<p class="login-link"><a href="<?= e($app->url('admin.php')) ?>"><?= e(t('Sign in via %s instead', (string) $primaryHost)) ?></a></p>
<?php endif ?>
<?php endif ?>
<?php if ($centralTarget !== null && !($code && $legacyTargetKey)): ?>
<p class="login-link"><a href="<?= e($centralTarget['local_url']) ?>"><?= e(t('Have an older passkey for %s? Sign in locally there', $centralTarget['host'])) ?></a></p>
<?php endif ?>
<?= $app->view->render('admin/agency', ['app' => $app, 'withLogo' => true]) ?>
</div>
</body>
</html>
