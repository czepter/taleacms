<?php
/**
 * Minimal auto-submitting POST page that delivers a one-time handoff token strictly in the POST body (never in URLs,
 * access logs or Referer headers). Works without JavaScript via the visible button.
 *
 * @var Talea\Core\App $app
 * @var string $action
 * @var string $token
 * @var string $targetName
 */
?>
<!doctype html>
<html lang="<?= e(Talea\Core\Language::code()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<script src="<?= e($app->url('image/theme.js')) ?>?v=<?= e(TALEA_VERSION) ?>"></script>
<title><?= e(t('Signing in')) ?> – Talea</title>
<link rel="preload" href="<?= e($app->url('image/fonts/schibsted-grotesk-latin.woff2')) ?>" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= e($app->url('image/admin.css')) ?>?v=<?= e(TALEA_VERSION) ?>">
</head>
<body class="login">
<div class="login-card">
<?= $app->view->render('admin/logo', ['height' => 36]) ?>
<h1><?= e(t('Continuing to %s', $targetName)) ?></h1>
<p><?= e(t('You are being signed in on %s.', $targetName)) ?></p>
<form method="post" action="<?= e($action) ?>" data-auto-submit>
<input type="hidden" name="token" value="<?= e($token) ?>">
<p><button class="btn" type="submit"><?= e(t('Continue to %s', $targetName)) ?></button></p>
</form>
</div>
<script src="<?= e($app->url('image/handoff.js')) ?>?v=<?= e(TALEA_VERSION) ?>" defer></script>
</body>
</html>
