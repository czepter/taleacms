<?php
/**
 * Full-screen page builder. All controls are assembled by the ES modules in image/builder/ (entry main.js, which imports the rest) from the
 * data below; without JavaScript it only explains why.
 * The canvas is a real page of the site (?build=draft&editor=1) – what the editor shows is exactly what the visitor will see.
 *
 * @var Talea\Core\App $app
 * @var array<string, mixed> $data  build, schema, library, classes, action urls (Modules\Pages::actionBuilder)
 * @var string $title
 * @var ?string $texts  "Change the texts" for a screen the builder does not fit (pages only)
 */
$version = rawurlencode(TALEA_VERSION);
$language = Talea\Core\Language::code();
?>
<!doctype html>
<html lang="<?= e($language) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<script src="<?= e($app->url('image/theme.js')) ?>?v=<?= $version ?>"></script>
<?php if (Talea\Core\ErrorReport::enabled()): // browser errors to the error tracking (TALEA_ERROR_DSN), before the builder's modules run ?>
<script src="<?= e($app->url('image/errors.js')) ?>?v=<?= $version ?>" data-errors="<?= e($app->url('js-error')) ?>" data-errors-area="builder"></script>
<?php endif ?>
<title><?= e(t('Builder')) ?>: <?= e($title) ?> – Talea</title>
<?= Talea\Front\SiteIdentity::icons($app->settings(), $app->request->basePath(), true) ?>
<link rel="preload" href="<?= e($app->url('image/fonts/schibsted-grotesk-latin.woff2')) ?>" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= e($app->url('image/admin.css')) ?>?v=<?= $version ?>">
<link rel="stylesheet" href="<?= e($app->url('image/editor.css')) ?>?v=<?= $version ?>">
<link rel="stylesheet" href="<?= e($app->url('image/builder.css')) ?>?v=<?= $version ?>">
</head>
<body class="builder-body">
<?= $app->session->csrfField() ?>
<noscript><p class="notice notice-error"><?= e(t('The builder needs JavaScript. The page content can also be edited without it in the page form.')) ?></p></noscript>
<div class="bd-narrow" role="note"><p><strong><?= e(t('The builder needs a larger screen.')) ?></strong> <?= e(t($texts !== null ? 'Build pages on a computer or tablet. On a phone you can change the texts of this page.' : 'Build pages on a computer or tablet. On a phone, edit texts with the “Edit here” button right on the website.')) ?></p>
<?php if ($texts !== null): ?>
	<p><a class="btn" href="<?= e($texts) ?>"><?= e(t('Change the texts')) ?></a></p>
<?php endif ?>
	<p><a href="<?= e($app->url('admin.php')) ?>"><?= e(t('Back to the administration')) ?></a></p></div>
<div class="bd" id="builder" hidden></div>
<script type="application/json" id="builder-data"><?= json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?php foreach (Talea\Core\Language::scriptDictionaries() as $dictionary): ?>
<script src="<?= e($app->url($dictionary)) ?>?v=<?= $version ?>"></script>
<?php endforeach ?>
<script src="<?= e($app->url('image/admin.js')) ?>?v=<?= $version ?>" defer></script>
<script src="<?= e($app->url('image/editor.js')) ?>?v=<?= $version ?>" data-admin-url="<?= e($app->url('admin.php')) ?>" data-max-file="<?= Talea\Core\Files::limit() ?>" data-max-file-text="<?= e(Talea\Core\Files::limitText()) ?>" data-max-page="<?= Talea\Core\Images::MAX_SIDE ?>" defer></script>
<script src="<?= e($app->url('image/picker.js')) ?>?v=<?= $version ?>" defer></script>
<script type="module" src="<?= e($app->url('image/builder/main.js')) ?>?v=<?= $version ?>"></script>
</body>
</html>
