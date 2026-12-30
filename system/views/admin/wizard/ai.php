<?php
/**
 * AI onboarding path (TALEA-205): business inputs, cancellable loading (up to 3 min), inline error with return path.
 * Nothing is sent to any provider until "Create plan" is clicked. Without an AI key, only a link to AI settings is shown.
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Wizard $module
 * @var string $csrf
 * @var bool $ready
 * @var bool $assistantEnabled
 * @var string $provider
 * @var array<string, array<string, mixed>> $blueprints
 * @var array<string, string> $languages
 * @var array<string, string> $values
 * @var array{topic: string, features: list<string>} $answers
 * @var bool $isFamilyChild
 * @var string $error
 */
use Talea\Core\Blueprint;
use Talea\Core\SiteWizard;

$groups = [];
foreach ($blueprints as $key => $m) {
    $groups[$m['group'] ?? 'other'][$key] = $m;
}
$backStep = $isFamilyChild ? 2 : 3;
?>
<div class="ob-form ob-ai-pane">
<h1><?= e(t('Let AI draft it')) ?></h1>

<?php if (!$isFamilyChild): ?>
<nav class="ob-mode" aria-label="<?= e(t('Setup mode')) ?>">
	<a class="ob-mode-item" href="<?= e($module->url('', ['step' => 3])) ?>"><?= e(t('Choose a look')) ?></a>
	<span class="ob-mode-item is-active" aria-current="page"><?= e(t('Let AI draft it')) ?></span>
</nav>
<?php endif ?>

<?php if (!$ready): ?>
<p class="notice notice-warning" role="status"><?= e(t('No AI key is set.')) ?>
	<a href="<?= e($app->url('admin.php?module=settings&tab=ai#assistant')) ?>"><?= e(t('AI settings')) ?></a>
	<a href="<?= e($app->url('admin.php?module=extensions')) ?>"><?= e(t('Features')) ?></a>
</p>
<div class="ob-acts">
	<a class="ob-btn-primary" href="<?= e($app->url('admin.php?module=settings&tab=ai#assistant')) ?>"><?= e(t('Set up AI key')) ?></a>
	<a class="ob-link ob-link-center" href="<?= e($module->url('', ['step' => $backStep])) ?>"><?= e($isFamilyChild ? t('Back') : t('Choose a look')) ?></a>
</div>
<?php else: ?>
<p class="ob-field-hint"><?= e(t('Your answers are sent to %s when you click "Create plan" – not before.', $provider)) ?></p>

<div class="ob-ai-error" role="alert" data-ob-ai-error<?= $error === '' ? ' hidden' : '' ?>>
	<p data-ob-ai-error-text><?= e($error) ?></p>
	<p class="ob-ai-error-links"><a class="ob-link" href="<?= e($module->url('', ['step' => $backStep])) ?>"><?= e($isFamilyChild ? t('Back') : t('Choose a look instead')) ?></a></p>
</div>

<div class="ob-ai-loading" role="status" aria-live="polite" data-ob-ai-loading hidden>
	<h2><?= e(t('Creating your plan')) ?></h2>
	<p class="ob-field-hint"><?= e(t('This can take up to 3 minutes.')) ?> <span data-ob-ai-elapsed>0:00</span></p>
	<button type="button" class="ob-btn-secondary" data-ob-ai-cancel><?= e(t('Cancel')) ?></button>
</div>

<form class="ob-ai-form" method="post" action="<?= e($module->url('plan')) ?>" data-ob-ai-form data-ob-ai-timeout="185">
<?= $csrf ?><?= $module->carry($answers) ?>
<div class="ob-field">
	<label for="w-name"><?= e(t('Name')) ?></label>
	<input id="w-name" name="name" type="text" maxlength="100" required value="<?= e((string) ($values['name'] ?? '')) ?>">
</div>
<div class="ob-field">
	<label for="w-blueprint"><?= e(t('Kind of business')) ?></label>
	<select id="w-blueprint" name="blueprint">
		<option value=""><?= e(t('Let AI choose')) ?></option>
<?php foreach ($groups as $group => $items): ?>
		<optgroup label="<?= e(t(Blueprint::GROUPS[$group] ?? Blueprint::GROUPS['other'])) ?>">
<?php foreach ($items as $key => $m): ?>
			<option value="<?= e($key) ?>"<?= ($values['blueprint'] ?? '') === $key ? ' selected' : '' ?>><?= e(Blueprint::text($m['name'])) ?></option>
<?php endforeach ?>
		</optgroup>
<?php endforeach ?>
	</select>
</div>
<div class="ob-field">
	<label for="w-type"><?= e(t('In your own words')) ?></label>
	<input id="w-type" name="type" type="text" maxlength="100" placeholder="<?= e(t('E.g.: family bakery in Leipzig')) ?>" value="<?= e((string) ($values['type'] ?? '')) ?>">
</div>
<div class="ob-field">
	<label for="w-services"><?= e(t('Services or products')) ?></label>
	<textarea id="w-services" name="services" rows="3" maxlength="600" placeholder="<?= e(t('E.g.: kitchens, wardrobes and stairs made to measure')) ?>"><?= e((string) ($values['services'] ?? '')) ?></textarea>
</div>
<div class="ob-field">
	<label for="w-tone"><?= e(t('Tone of the texts')) ?></label>
	<select id="w-tone" name="tone">
<?php $currentTone = (string) ($values['tone'] ?? 'friendly');
if (!isset(SiteWizard::TONES[$currentTone])) {
    $currentTone = (string) (array_search($currentTone, SiteWizard::TONES, true) ?: 'friendly');
}
foreach (array_keys(SiteWizard::TONES) as $tone): ?>
		<option value="<?= e($tone) ?>"<?= $tone === $currentTone ? ' selected' : '' ?>><?= e(t(ucfirst($tone))) ?></option>
<?php endforeach ?>
	</select>
</div>
<?php if (count($languages) > 1): ?>
<div class="ob-field">
	<label for="w-language"><?= e(t('Language of the texts')) ?></label>
	<select id="w-language" name="language">
<?php foreach ($languages as $code => $name): ?>
		<option value="<?= e($code) ?>"<?= $code === ($values['language'] ?? '') ? ' selected' : '' ?>><?= e($name) ?></option>
<?php endforeach ?>
	</select>
</div>
<?php endif ?>

<details class="ob-details">
	<summary><?= e(t('Contact details (optional)')) ?></summary>
	<div class="ob-details-body">
		<div class="ob-field"><label for="w-email"><?= e(t('Email')) ?></label><input id="w-email" name="company_email" type="email" maxlength="150" value="<?= e((string) ($values['company_email'] ?? '')) ?>"></div>
		<div class="ob-field"><label for="w-phone"><?= e(t('Phone')) ?></label><input id="w-phone" name="company_phone" type="text" maxlength="50" value="<?= e((string) ($values['company_phone'] ?? '')) ?>"></div>
		<div class="ob-field"><label for="w-street"><?= e(t('Street')) ?></label><input id="w-street" name="company_street" type="text" maxlength="150" value="<?= e((string) ($values['company_street'] ?? '')) ?>"></div>
		<div class="ob-field"><label for="w-postcode"><?= e(t('Postcode')) ?></label><input id="w-postcode" name="company_postcode" type="text" maxlength="20" value="<?= e((string) ($values['company_postcode'] ?? '')) ?>"></div>
		<div class="ob-field"><label for="w-city"><?= e(t('City')) ?></label><input id="w-city" name="company_city" type="text" maxlength="100" value="<?= e((string) ($values['company_city'] ?? '')) ?>"></div>
	</div>
</details>

<div class="ob-acts">
	<button type="submit" class="ob-btn-primary"><?= e(t('Create plan')) ?></button>
	<a class="ob-link ob-link-center" href="<?= e($module->url('', ['step' => $backStep])) ?>"><?= e(t('Back')) ?></a>
</div>
</form>
<?php endif ?>
</div>
