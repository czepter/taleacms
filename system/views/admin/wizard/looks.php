<?php
/**
 * Full 14-looks gallery view (direct URL and no-JS fallback for "View all 14 looks").
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Wizard $module
 * @var array<string, mixed> $state
 * @var array<string, array<string, mixed>> $looks
 */
use Talea\Builder\DesignSystem;

$fontSlugs = [];
foreach ($looks as $l) {
    if (($font = DesignSystem::libraryFont((string) $l['design_system']['font_heading'])) !== null) {
        $fontSlugs[] = $font['slug'];
    }
}
?>
<style><?= DesignSystem::libraryFontFaces($fontSlugs, $app->request->basePath()) ?></style>
<div class="ob-form">
<h1><?= e(t('All %d looks', count($looks))) ?></h1>
<div class="ob-gallery-grid ob-gallery-inline">
<?php foreach ($looks as $key => $look):
    $ds = $look['design_system'];
    $fontCss = DesignSystem::fontFamily($ds, (string) $ds['font_heading'], true);
    $isOn = $key === ($state['look'] ?? '');
?>
	<a class="ob-gallery-card<?= $isOn ? ' on' : '' ?>" href="<?= e($module->url('look', ['key' => $key])) ?>"<?= $isOn ? ' aria-current="true"' : '' ?>>
		<span class="ob-look-sample" style="background:<?= e($ds['colors']['background']) ?>;color:<?= e($ds['colors']['text']) ?>;font-family:<?= e($fontCss) ?>">Aa</span>
		<strong><?= e($look['name']) ?></strong>
		<small><?= e(t($look['description'])) ?></small>
	</a>
<?php endforeach ?>
</div>
<div class="ob-acts">
	<a class="ob-link ob-link-center" href="<?= e($module->url('', ['step' => 3])) ?>"><?= e(t('Back')) ?></a>
</div>
</div>
