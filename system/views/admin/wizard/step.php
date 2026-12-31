<?php
/**
 * Split-screen onboarding steps 1–3 (TALEA-205):
 * 1: Name (required), Logo (optional, PNG/JPG/SVG/WebP), Topic
 * 2: Features (for look-family children this is the final step)
 * 3: Look (3 top looks + All 14 looks gallery), Accent colour, Button corners, Button style, Font, AI path
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Wizard $module
 * @var string $csrf
 * @var int $step
 * @var int $totalSteps
 * @var bool $isFamilyChild
 * @var array<string, mixed> $state
 * @var array<string, array<string, mixed>> $allLooks
 * @var array<string, array<string, mixed>> $featuredLooks
 * @var array<string, mixed> $selectedLook
 * @var array<string, array{name: string}> $library
 * @var bool $ready
 * @var string $logoUrl
 * @var string $logoName
 * @var string $error
 */
use Talea\Builder\DesignSystem;
use Talea\Builder\Looks;
use Talea\Core\Onboarding;
use Talea\Core\OnboardingPreview;

$previewStateUrl = $module->url('preview_state');
$uploadLogoUrl = $module->url('upload_logo');
$removeLogoUrl = $module->url('remove_logo');
$isFinalStep = $step >= $totalSteps;
$formAction = $isFinalStep ? $module->url('use') : $module->url('step');
?>
<?php if ($step === 3 && !$isFamilyChild):
    $fontSlugs = [];
    foreach ($allLooks as $l) {
        if (($font = DesignSystem::libraryFont((string) $l['design_system']['font_heading'])) !== null) {
            $fontSlugs[] = $font['slug'];
        }
    }
?>
<style><?= DesignSystem::libraryFontFaces($fontSlugs, $app->request->basePath()) ?></style>
<?php endif ?>

<form class="ob-form" method="post" action="<?= e($formAction) ?>" data-ob-form data-ob-step-num="<?= $step ?>" data-ob-state-url="<?= e($previewStateUrl) ?>" data-ob-upload-url="<?= e($uploadLogoUrl) ?>" data-ob-remove-url="<?= e($removeLogoUrl) ?>">
<?= $csrf ?>
<input type="hidden" name="step" value="<?= $step ?>">

<?php if ($error !== ''): ?>
<p class="notice notice-error" role="alert"><?= e($error) ?></p>
<?php endif ?>

<?php if ($step === 1): ?>
<h1><?= e(t('What is your website called?')) ?></h1>
<div class="ob-field">
	<label for="ob-name"><?= e(t('Name')) ?></label>
	<input id="ob-name" name="name" type="text" required maxlength="100" autocomplete="organization" value="<?= e((string) $state['name']) ?>">
</div>

<div class="ob-field">
	<span class="ob-label" id="ob-logo-label"><?= e(t('Logo')) ?></span>
	<input id="ob-logo-input" class="visually-hidden" type="file" accept=".png,.jpg,.jpeg,.svg,.webp,image/png,image/jpeg,image/svg+xml,image/webp" aria-labelledby="ob-logo-label" data-ob-logo-input>
	<div class="ob-logo-control">
		<button type="button" class="ob-upload-btn" data-ob-logo-trigger<?= $logoUrl !== '' ? ' hidden' : '' ?>><?= e(t('Upload logo')) ?></button>
		<div class="ob-logo-active" data-ob-logo-active<?= $logoUrl === '' ? ' hidden' : '' ?>>
			<img src="<?= e($logoUrl) ?>" alt="" class="ob-logo-thumb" data-ob-logo-thumb>
			<span class="ob-logo-filename" data-ob-logo-filename><?= e($logoName) ?></span>
			<button type="button" class="ob-link-btn" data-ob-logo-remove><?= e(t('Remove')) ?></button>
		</div>
		<p class="ob-field-hint"><?= e(t('Optional. PNG, JPG, SVG or WebP.')) ?></p>
		<p class="ob-field-error" role="alert" data-ob-logo-error hidden></p>
	</div>
</div>

<div class="ob-field">
	<label for="ob-topic"><?= e(t('What is it about?')) ?></label>
	<select id="ob-topic" name="topic">
<?php foreach (Looks::TOPICS as $key => $label): ?>
		<option value="<?= e($key) ?>"<?= $state['topic'] === $key ? ' selected' : '' ?>><?= e(t($label)) ?></option>
<?php endforeach ?>
	</select>
</div>

<?php elseif ($step === 2): ?>
<h1><?= e(t('What should your website be able to do?')) ?></h1>
<input type="hidden" name="features_present" value="1">
<div class="ob-opts" role="group" aria-label="<?= e(t('Features')) ?>">
<?php foreach (Onboarding::FEATURES as $key => $feature): ?>
	<label class="ob-opt">
		<input type="checkbox" name="features[]" value="<?= e($key) ?>"<?= in_array($key, (array) $state['features'], true) ? ' checked' : '' ?>>
		<span><?= e(t($feature[0])) ?></span>
	</label>
<?php endforeach ?>
</div>
<?php if ($isFamilyChild): ?>
<p class="ob-field-hint"><?= e(t('The look comes from the parent site.')) ?></p>
<?php if ($ready): ?>
<p class="ob-inline-link"><a class="ob-link" href="<?= e($module->url('ai')) ?>"><?= e(t('Let AI draft it')) ?></a></p>
<?php else: ?>
<p class="ob-inline-link"><a class="ob-link" href="<?= e($app->url('admin.php?module=settings&tab=ai#assistant')) ?>"><?= e(t('Set up AI key')) ?></a></p>
<?php endif ?>
<?php endif ?>

<?php else: ?>
<h1><?= e(t('How should it look?')) ?></h1>

<?php if ($ready): ?>
<nav class="ob-mode" aria-label="<?= e(t('Setup mode')) ?>">
	<span class="ob-mode-item is-active" aria-current="page"><?= e(t('Choose a look')) ?></span>
	<a class="ob-mode-item" href="<?= e($module->url('ai')) ?>"><?= e(t('Let AI draft it')) ?></a>
</nav>
<?php endif ?>

<input type="hidden" name="look" value="<?= e((string) $state['look']) ?>" data-ob-look-input>
<input type="hidden" name="palette" value="<?= (int) $state['palette'] ?>" data-ob-palette-input>
<input type="hidden" name="button_radius" value="<?= e((string) $state['button_radius']) ?>" data-ob-radius-input>
<input type="hidden" name="button_style" value="<?= e((string) $state['button_style']) ?>" data-ob-style-input>
<input type="hidden" name="font_choice" value="<?= e((string) $state['font_choice']) ?>" data-ob-font-input>

<div class="ob-looks" data-ob-looks role="group" aria-label="<?= e(t('Looks')) ?>">
<?php foreach ($featuredLooks as $key => $look):
    $ds = $look['design_system'];
    $fontCss = DesignSystem::fontFamily($ds, (string) $ds['font_heading'], true);
    $isOn = $key === $state['look'];
    $palColors = array_map(fn (array $p): string => (string) $p['colors']['primary'], $look['palettes']);
?>
	<button type="button" class="ob-look<?= $isOn ? ' on' : '' ?>" data-ob-look="<?= e($key) ?>" data-palettes="<?= e((string) json_encode($palColors)) ?>" aria-pressed="<?= $isOn ? 'true' : 'false' ?>">
		<span class="ob-look-sample" style="background:<?= e($ds['colors']['background']) ?>;color:<?= e($ds['colors']['text']) ?>;font-family:<?= e($fontCss) ?>">Aa</span>
		<span class="ob-look-name"><?= e($look['name']) ?></span>
	</button>
<?php endforeach ?>
</div>

<fieldset class="ob-control">
	<legend><?= e(t('Accent colour')) ?></legend>
	<div class="ob-pals" data-ob-palettes role="group" aria-label="<?= e(t('Accent colour')) ?>">
<?php foreach ((array) ($selectedLook['palettes'] ?? []) as $i => $pal): $isOn = $i === (int) $state['palette']; ?>
		<button type="button" class="ob-pal<?= $isOn ? ' on' : '' ?>" data-ob-palette="<?= $i ?>" style="background:<?= e((string) $pal['colors']['primary']) ?>" aria-pressed="<?= $isOn ? 'true' : 'false' ?>" aria-label="<?= e(t('Colour %d', $i + 1)) ?>"></button>
<?php endforeach ?>
	</div>
</fieldset>

<fieldset class="ob-control">
	<legend><?= e(t('Button corners')) ?></legend>
	<div class="ob-seg" role="group" aria-label="<?= e(t('Button corners')) ?>">
<?php foreach (OnboardingPreview::BUTTON_CORNERS as $val => $label): $isOn = (string) $state['button_radius'] === (string) $val; ?>
		<button type="button" data-ob-button-radius="<?= e((string) $val) ?>" aria-pressed="<?= $isOn ? 'true' : 'false' ?>"><?= e(t($label)) ?></button>
<?php endforeach ?>
	</div>
</fieldset>

<fieldset class="ob-control">
	<legend><?= e(t('Button style')) ?></legend>
	<div class="ob-seg" role="group" aria-label="<?= e(t('Button style')) ?>">
<?php foreach (DesignSystem::BUTTON_STYLES as $val => $label): $isOn = (string) $state['button_style'] === (string) $val; ?>
		<button type="button" data-ob-button-style="<?= e($val) ?>" aria-pressed="<?= $isOn ? 'true' : 'false' ?>"><?= e(t($label)) ?></button>
<?php endforeach ?>
	</div>
</fieldset>

<fieldset class="ob-control">
	<legend><?= e(t('Font')) ?></legend>
	<div class="ob-seg" role="group" aria-label="<?= e(t('Font')) ?>">
<?php foreach (OnboardingPreview::FONT_CHOICES as $val => $label): $isOn = (string) $state['font_choice'] === (string) $val; ?>
		<button type="button" data-ob-font-choice="<?= e($val) ?>" aria-pressed="<?= $isOn ? 'true' : 'false' ?>"><?= e(t($label)) ?></button>
<?php endforeach ?>
	</div>
</fieldset>

<div class="ob-extra-links">
	<a class="ob-link" href="<?= e($module->url('looks')) ?>" data-ob-gallery-open><?= e(t('View all %d looks', count($allLooks))) ?></a>
<?php if (!$ready): ?>
	<a class="ob-link" href="<?= e($app->url('admin.php?module=settings&tab=ai#assistant')) ?>"><?= e(t('Set up AI key')) ?></a>
<?php endif ?>
</div>
<?php endif ?>

<div class="ob-acts">
	<button type="button" class="ob-btn-secondary ob-mobile-only" data-ob-mobile-toggle aria-expanded="false"><?= e(t('View preview')) ?></button>
	<button type="submit" class="ob-btn-primary" name="go" value="next"><?= e($isFinalStep ? t('Create drafts') : t('Continue')) ?></button>
<?php if ($step > 1): ?>
	<button type="submit" class="ob-link-btn" name="go" value="back" formnovalidate><?= e(t('Back')) ?></button>
<?php else: ?>
	<a class="ob-link ob-link-center" href="<?= e($app->url('admin.php')) ?>"><?= e(t('Set up later')) ?></a>
<?php endif ?>
</div>
</form>

<?php if ($step === 3 && !$isFamilyChild): ?>
<dialog class="ob-gallery-dialog" data-ob-gallery aria-labelledby="ob-gallery-title">
	<div class="ob-gallery-head">
		<h2 id="ob-gallery-title"><?= e(t('All %d looks', count($allLooks))) ?></h2>
		<button type="button" class="ob-gallery-close" data-ob-gallery-close aria-label="<?= e(t('Close')) ?>">×</button>
	</div>
	<div class="ob-gallery-grid">
<?php foreach ($allLooks as $key => $look):
    $ds = $look['design_system'];
    $fontCss = DesignSystem::fontFamily($ds, (string) $ds['font_heading'], true);
    $isOn = $key === $state['look'];
    $palColors = array_map(fn (array $p): string => (string) $p['colors']['primary'], $look['palettes']);
?>
		<button type="button" class="ob-gallery-card<?= $isOn ? ' on' : '' ?>" data-ob-gallery-pick="<?= e($key) ?>" data-look-name="<?= e($look['name']) ?>" data-bg="<?= e($ds['colors']['background']) ?>" data-tx="<?= e($ds['colors']['text']) ?>" data-font="<?= e($fontCss) ?>" data-palettes="<?= e((string) json_encode($palColors)) ?>" aria-pressed="<?= $isOn ? 'true' : 'false' ?>">
			<span class="ob-look-sample" style="background:<?= e($ds['colors']['background']) ?>;color:<?= e($ds['colors']['text']) ?>;font-family:<?= e($fontCss) ?>">Aa</span>
			<strong><?= e($look['name']) ?></strong>
			<small><?= e(t($look['description'])) ?></small>
		</button>
<?php endforeach ?>
	</div>
</dialog>
<?php endif ?>
