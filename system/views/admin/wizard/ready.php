<?php
/**
 * Onboarding completion screen (TALEA-205, matches design ob4):
 * drafts are ready, nothing is published yet, direct links to edit each created draft page.
 *
 * @var Talea\Core\App $app
 * @var array{look: string, extensions: list<string>, pages: list<array{title: string, url: string}>} $result
 * @var string $preview signed link to the whole-site preview
 */
?>
<div class="ob-form">
<h1><?= e(t('Your drafts are ready.')) ?></h1>
<p class="ob-field-hint"><?= e(t('Nothing is published yet.')) ?></p>

<?php if ($result['pages'] !== []): ?>
<ul class="ob-done">
<?php foreach ($result['pages'] as $page): ?>
	<li>
		<strong><?= e($page['title']) ?></strong>
		<a class="ob-link" href="<?= e($page['url']) ?>"><?= e(t('Edit')) ?></a>
	</li>
<?php endforeach ?>
</ul>
<?php endif ?>

<div class="ob-acts">
	<a class="ob-btn-primary" href="<?= e($app->url('admin.php')) ?>"><?= e(t('Go to overview')) ?></a>
<?php if ($result['look'] !== ''): ?>
	<a class="ob-link ob-link-center" href="<?= e($preview) ?>" target="_blank" rel="noopener"><?= e(t('Preview the whole site')) ?></a>
<?php endif ?>
</div>
</div>
