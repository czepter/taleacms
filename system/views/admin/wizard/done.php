<?php
/**
 * AI onboarding result (TALEA-205): lists created draft pages (never published) and, on partial failure,
 * keeps created pages intact while offering a targeted retry for only the missing page(s).
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Wizard $module
 * @var string $csrf
 * @var array{session: int, blueprint: string, look: string, pages: list<array{id: string, title: string, url: string, placeholders: int, unknown_facts: list<string>}>, failed_pages?: list<array{title: string, brief: string, error: string}>, text: bool, saved: list<string>} $result
 * @var array<string, string> $answers
 * @var array{topic: string, features: list<string>} $onboarding
 * @var string $undo
 */
use Talea\Core\SiteWizard;

$failed = (array) ($result['failed_pages'] ?? []);
?>
<div class="ob-form ob-ai-pane">
<h1><?= e($failed === [] ? t('Your drafts are ready.') : t('Some drafts could not be created.')) ?></h1>
<p class="ob-field-hint"><?= e(t('Nothing is published yet.')) ?></p>

<?php if ($result['blueprint'] !== '' || $result['look'] !== '' || !$result['text']): ?>
<ul class="ob-meta-list">
<?php if ($result['blueprint'] !== ''): ?>
	<li><?= e(t('Blueprint: %s', $result['blueprint'])) ?></li>
<?php endif ?>
<?php if ($result['look'] !== ''): ?>
	<li><?= e(t('Look in draft: %s', $result['look'])) ?></li>
<?php endif ?>
<?php if (!$result['text']): ?>
	<li><?= e(t('No text was written.')) ?></li>
<?php endif ?>
</ul>
<?php endif ?>

<?php if ($result['pages'] !== []): ?>
<ul class="ob-done">
<?php foreach ($result['pages'] as $page): ?>
	<li>
		<div class="ob-done-info">
			<strong><?= e($page['title']) ?></strong>
<?php if (($page['placeholders'] ?? 0) > 0): ?>
			<small><?= e(t('%d placeholders to fill in', (int) $page['placeholders'])) ?></small>
<?php endif ?>
<?php if (($page['unknown_facts'] ?? []) !== []): ?>
			<small><?= e(t('Open facts: %s', implode(', ', $page['unknown_facts']))) ?></small>
<?php endif ?>
		</div>
		<a class="ob-link" href="<?= e($page['url']) ?>"><?= e(t('Edit')) ?></a>
	</li>
<?php endforeach ?>
</ul>
<?php endif ?>

<?php if ($failed !== []): ?>
<div class="ob-ai-error" role="alert" data-ob-ai-error>
	<p data-ob-ai-error-text><?= e(t('Created pages were kept as drafts. Retry only the missing pages below.')) ?></p>
	<ul class="ob-failed-list">
<?php foreach ($failed as $item): ?>
		<li><strong><?= e($item['title']) ?></strong><span><?= e($item['error']) ?></span></li>
<?php endforeach ?>
	</ul>
</div>

<div class="ob-ai-loading" role="status" aria-live="polite" data-ob-ai-loading hidden>
	<h2><?= e(t('Creating missing pages')) ?></h2>
	<p class="ob-field-hint"><?= e(t('This can take up to 3 minutes.')) ?> <span data-ob-ai-elapsed>0:00</span></p>
	<button type="button" class="ob-btn-secondary" data-ob-ai-cancel><?= e(t('Cancel')) ?></button>
</div>

<form class="ob-ai-form" method="post" action="<?= e($module->url('retry_pages')) ?>" data-ob-ai-form data-ob-ai-timeout="605">
<?= $csrf ?>
<?php foreach ($answers ?? [] as $key => $value): ?>
<input type="hidden" name="<?= e($key) ?>" value="<?= e($key === 'tone' ? (array_search($value, SiteWizard::TONES, true) ?: 'friendly') : $value) ?>">
<?php endforeach ?>
<?= $module->carry($onboarding ?? ['topic' => '', 'features' => []]) ?>
<input type="hidden" name="done_blueprint" value="<?= e($result['blueprint']) ?>">
<input type="hidden" name="done_look" value="<?= e($result['look']) ?>">
<?php foreach ($result['pages'] as $i => $created): ?>
<input type="hidden" name="created_pages[<?= $i ?>][id]" value="<?= e($created['id']) ?>">
<input type="hidden" name="created_pages[<?= $i ?>][placeholders]" value="<?= (int) ($created['placeholders'] ?? 0) ?>">
<?php endforeach ?>
<?php foreach ($failed as $i => $item): ?>
<input type="hidden" name="pages[<?= $i ?>][title]" value="<?= e($item['title']) ?>">
<input type="hidden" name="pages[<?= $i ?>][brief]" value="<?= e($item['brief']) ?>">
<?php endforeach ?>
<button type="submit" class="ob-btn-secondary"><?= e(count($failed) === 1 ? t('Create "%s" again', $failed[0]['title']) : t('Create missing pages again')) ?></button>
</form>
<?php endif ?>

<div class="ob-acts">
	<a class="ob-btn-primary" href="<?= e($app->url('admin.php')) ?>"><?= e(t('Go to overview')) ?></a>
	<a class="ob-link ob-link-center" href="<?= e($undo) ?>"><?= e(t('Undo in AI sessions')) ?></a>
</div>
</div>
