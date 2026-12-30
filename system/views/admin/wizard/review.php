<?php
/**
 * AI plan review (TALEA-205): review blueprint, look (hidden for look-family children) and planned pages.
 * Nothing is created or published until "Create the drafts" is clicked.
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Wizard $module
 * @var string $csrf
 * @var array<string, string> $answers
 * @var array{blueprint: string, look: string, pages: list<array{title: string, brief: string}>, generated: bool} $plan
 * @var array<string, array<string, mixed>> $blueprints
 * @var array<string, array<string, mixed>> $looks
 * @var array{topic: string, features: list<string>} $onboarding
 * @var bool $ready
 * @var bool $isFamilyChild
 * @var string $provider
 */
use Talea\Core\Blueprint;
use Talea\Core\SiteWizard;
?>
<div class="ob-form ob-ai-pane">
<h1><?= e(t('Review the plan')) ?></h1>
<p class="ob-field-hint"><?= e(t('Nothing is published yet. Change anything before creating the drafts.')) ?></p>

<div class="ob-ai-error" role="alert" data-ob-ai-error hidden>
	<p data-ob-ai-error-text></p>
	<p class="ob-ai-error-links"><a class="ob-link" href="<?= e($module->url('', ['step' => $isFamilyChild ? 2 : 3])) ?>"><?= e($isFamilyChild ? t('Back') : t('Choose a look instead')) ?></a></p>
</div>

<div class="ob-ai-loading" role="status" aria-live="polite" data-ob-ai-loading hidden>
	<h2><?= e(t('Creating drafts')) ?></h2>
	<p class="ob-field-hint"><?= e(t('This can take up to 3 minutes.')) ?> <span data-ob-ai-elapsed>0:00</span></p>
	<button type="button" class="ob-btn-secondary" data-ob-ai-cancel><?= e(t('Cancel')) ?></button>
</div>

<form class="ob-ai-form" method="post" action="<?= e($module->url('apply')) ?>" data-ob-ai-form data-ob-ai-timeout="605">
<?= $csrf ?>
<?php foreach ($answers as $key => $value): ?>
<input type="hidden" name="<?= e($key) ?>" value="<?= e($key === 'tone' ? (array_search($value, SiteWizard::TONES, true) ?: 'friendly') : $value) ?>">
<?php endforeach ?>
<?= $module->carry($onboarding) ?>

<div class="ob-field">
	<label for="p-blueprint"><?= e(t('Blueprint')) ?></label>
	<select id="p-blueprint" name="plan_blueprint">
		<option value=""><?= e(t('None')) ?></option>
<?php foreach ($blueprints as $key => $m): ?>
		<option value="<?= e($key) ?>"<?= $key === $plan['blueprint'] ? ' selected' : '' ?>><?= e(Blueprint::text($m['name'])) ?></option>
<?php endforeach ?>
	</select>
</div>

<?php if (!$isFamilyChild): ?>
<div class="ob-field">
	<label for="p-look"><?= e(t('Look')) ?></label>
	<select id="p-look" name="plan_look">
<?php foreach ($looks as $key => $look): ?>
		<option value="<?= e($key) ?>"<?= $key === $plan['look'] ? ' selected' : '' ?>><?= e($look['name']) ?></option>
<?php endforeach ?>
	</select>
</div>
<?php endif ?>

<?php if (!$ready): ?>
<p class="notice notice-warning"><?= e(t('No AI key is set, so no text is written and no pages are made.')) ?></p>
<?php else: ?>
<fieldset class="ob-control">
	<legend><?= e(t('Pages')) ?></legend>
	<p class="ob-field-hint"><?= e(t('Briefs are sent to %s when you create the drafts.', $provider)) ?></p>
<?php foreach ($plan['pages'] as $i => $page): ?>
	<div class="ob-plan-page">
		<label class="ob-opt ob-opt-compact"><input type="checkbox" name="pages[<?= $i ?>][use]" value="1" checked><span><?= e(t('Create this page')) ?></span></label>
		<div class="ob-field"><label for="p-title-<?= $i ?>"><?= e(t('Title')) ?></label><input id="p-title-<?= $i ?>" name="pages[<?= $i ?>][title]" type="text" maxlength="80" value="<?= e($page['title']) ?>"></div>
		<div class="ob-field"><label for="p-brief-<?= $i ?>"><?= e(t('What it should say')) ?></label><textarea id="p-brief-<?= $i ?>" name="pages[<?= $i ?>][brief]" rows="2" maxlength="500"><?= e($page['brief']) ?></textarea></div>
	</div>
<?php endforeach ?>
</fieldset>
<?php endif ?>

<div class="ob-acts">
	<button type="submit" class="ob-btn-primary"><?= e(t('Create the drafts')) ?></button>
	<a class="ob-link ob-link-center" href="<?= e($module->url('ai', $onboarding)) ?>"><?= e(t('Back')) ?></a>
</div>
</form>
</div>
