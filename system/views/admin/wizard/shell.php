<?php
/**
 * Standalone split-screen shell for site onboarding (TALEA-205): header with Talea logo and step counter,
 * two-column card with the current question on the left and live website preview on the right.
 * Mobile (390 px) toggles between questions and live preview. Supports light and dark themes.
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Wizard $module
 * @var string $heading
 * @var string $pane rendered HTML of the left column
 * @var int $step 1..3 (or 4 when done)
 * @var int $totalSteps 2 (look-family child) or 3
 * @var bool $isDone
 * @var string $previewUrl
 * @var list<array{type: string, text: string}> $flashes
 */
$lang = Talea\Core\Language::code();
$totalSteps = max(1, (int) ($totalSteps ?? 3));
$step = max(1, (int) ($step ?? 1));
$isDone = !empty($isDone);
?>
<!doctype html>
<html lang="<?= e($lang) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<script src="<?= e($app->url('image/theme.js')) ?>?v=<?= e(TALEA_VERSION) ?>"></script>
<title><?= e($heading) ?> – Talea</title>
<?= Talea\Front\SiteIdentity::icons($app->settings(), $app->request->basePath(), true) ?>
<link rel="preload" href="<?= e($app->url('image/fonts/schibsted-grotesk-latin.woff2')) ?>" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= e($app->url('image/admin.css')) ?>?v=<?= e(TALEA_VERSION) ?>">
</head>
<body class="ob-page" data-ob-step="<?= $isDone ? 'done' : $step ?>">
<a class="skip" href="#ob-main"><?= e(t('Skip to content')) ?></a>
<div class="ob-shell" data-ob-shell data-ob-view="form" data-ob-preview-base="<?= e($previewUrl) ?>">
	<header class="ob-header">
		<a class="ob-brand" href="<?= e($app->url('admin.php')) ?>" aria-label="<?= e(t('Back to overview')) ?>"><?= $app->view->render('admin/logo', ['height' => 28]) ?></a>
<?php if (!$isDone): ?>
		<span class="ob-step-counter"><?= e(t('Step %d of %d', min($step, $totalSteps), $totalSteps)) ?></span>
<?php endif ?>
	</header>
	<main class="ob-card" id="ob-main" tabindex="-1">
		<section class="ob-form-pane" data-ob-pane aria-label="<?= e(t('Setup')) ?>">
<?php if (!$isDone): ?>
			<div class="ob-bars" aria-hidden="true">
<?php for ($i = 1; $i <= $totalSteps; $i++): ?>
				<span class="<?= $i <= $step ? 'on' : '' ?>"></span>
<?php endfor ?>
			</div>
<?php endif ?>
<?php foreach ($flashes ?? [] as $message): ?>
			<p class="notice notice-<?= e($message['type']) ?>" role="status"><?= e(t($message['text'])) ?></p>
<?php endforeach ?>
			<?= $pane ?>
		</section>
		<section class="ob-stage" data-ob-stage aria-label="<?= e(t('Preview')) ?>">
			<div class="ob-browser">
				<div class="ob-browser-bar">
					<span class="ob-dots" aria-hidden="true"><i></i><i></i><i></i></span>
					<span class="ob-browser-title"><?= e(t('Preview')) ?></span>
					<span class="ob-preview-status" data-ob-preview-status aria-live="polite"></span>
				</div>
				<div class="ob-browser-frame" data-ob-frame>
					<iframe src="<?= e($previewUrl) ?>" title="<?= e(t('Website preview')) ?>" data-ob-preview></iframe>
				</div>
			</div>
			<div class="ob-stage-mobile-bar">
				<button type="button" class="ob-btn-secondary" data-ob-mobile-toggle aria-expanded="true"><?= e(t('Back to questions')) ?></button>
			</div>
		</section>
	</main>
</div>
<?php foreach (Talea\Core\Language::scriptDictionaries() as $dictionary): ?>
<script src="<?= e($app->url($dictionary)) ?>?v=<?= e(TALEA_VERSION) ?>" defer></script>
<?php endforeach ?>
<script src="<?= e($app->url('image/onboarding.js')) ?>?v=<?= e(TALEA_VERSION) ?>" defer></script>
</body>
</html>
