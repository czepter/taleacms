<?php
/**
 * Server-rendered body of the Pages side panel (progressive fallback & deep-link ?panel=<id>).
 * Uses Pages::actionSettingsSave() with tab=panel and expected_updated_at (no build content).
 *
 * @var Talea\Admin\Modules\Pages $module
 * @var string $csrf
 * @var array<string, mixed> $panelPage payload from Pages::panelItem()
 * @var string $status current list status filter
 * @var string $language current language filter
 * @var string $search current search query
 */
$canEdit = (bool) $panelPage['can_edit'];
$visible = (bool) $panelPage['visible'];
$dirAttr = ($panelPage['dir'] ?? '') === 'rtl' ? ' dir="rtl"' : '';
$desc = (string) $panelPage['description'];
$descLen = mb_strlen($desc);
$placeholders = (array) ($panelPage['placeholders'] ?? []);
$readonlyAttr = $canEdit ? '' : ' readonly aria-readonly="true"';
?>
<?php if (!$canEdit): ?>
<p class="pages-panel-note pages-panel-note-readonly"><?= e(t('View only – you cannot edit published pages.')) ?></p>
<?php elseif ($visible): ?>
<p class="pages-panel-note"><?= e(t('This page is published. Saved changes go live immediately.')) ?></p>
<?php else: ?>
<p class="pages-panel-note"><?= e(t('This page is hidden. Changes are not visible to visitors yet.')) ?></p>
<?php endif ?>
<?php if ($placeholders !== []): ?>
<div class="pages-panel-placeholders">
	<strong><?= e(t('Placeholders in square brackets')) ?></strong>
	<p><?= e(t('Replace %s in the editor.', implode(', ', $placeholders))) ?></p>
</div>
<?php endif ?>
<div class="pages-panel-group">
	<span class="pages-panel-label"><?= e(t('Roughly how it looks on Google')) ?></span>
	<div class="pages-panel-serp" data-panel-serp data-site-name="<?= e((string) $panelPage['site_name']) ?>" data-separator="<?= e((string) $panelPage['title_separator']) ?>" data-seo-title="<?= e((string) $panelPage['seo_title']) ?>">
		<span class="pages-panel-serp-title" data-panel-serp-title<?= $dirAttr ?>><?= e((string) $panelPage['serp_title']) ?></span>
		<span class="pages-panel-serp-desc<?= $panelPage['serp_description'] === '' ? ' is-empty' : '' ?>" data-panel-serp-desc<?= $dirAttr ?>><?= e($panelPage['serp_description'] !== '' ? (string) $panelPage['serp_description'] : t('Without a description, Google picks a snippet itself.')) ?></span>
	</div>
</div>
<form class="pages-panel-form" id="pages-panel-form" method="post" action="<?= e($module->url('settings_save')) ?>" data-track-dirty>
	<?= $csrf ?>
	<input type="hidden" name="id" value="<?= e((string) $panelPage['public_id']) ?>">
	<input type="hidden" name="tab" value="panel">
	<input type="hidden" name="expected_updated_at" value="<?= e((string) $panelPage['updated_at']) ?>">
<?php if ($status !== ''): ?><input type="hidden" name="return_status" value="<?= e($status) ?>"><?php endif ?>
<?php if ($language !== ''): ?><input type="hidden" name="return_language" value="<?= e($language) ?>"><?php endif ?>
<?php if ($search !== ''): ?><input type="hidden" name="return_search" value="<?= e($search) ?>"><?php endif ?>
	<div class="pages-panel-field">
		<label class="pages-panel-label" for="pp-description"><?= e(t('Description')) ?></label>
		<textarea class="textbox pages-panel-input" id="pp-description" name="description" rows="4" maxlength="300" placeholder="<?= e(t('What will visitors find on this page?')) ?>"<?= $readonlyAttr ?><?= $canEdit ? ' data-side-panel-focus' : '' ?><?= $dirAttr ?>><?= e($desc) ?></textarea>
		<p class="pages-panel-hint<?= $descLen > 160 ? ' is-over' : '' ?>" data-panel-char-count><?= e(t('%d of %d characters', $descLen, 160)) ?></p>
	</div>
	<div class="pages-panel-field">
		<label class="pages-panel-label" for="pp-keywords"><?= e(t('Search term')) ?></label>
		<input class="textfield pages-panel-input" id="pp-keywords" type="text" name="focus_keywords" maxlength="500" value="<?= e((string) $panelPage['focus_keywords']) ?>" placeholder="<?= e(t('e.g. wedding photographer Jena')) ?>"<?= $readonlyAttr ?><?= $dirAttr ?>>
	</div>
	<div class="pages-panel-field">
		<label class="pages-panel-label" for="pp-title"><?= e(t('Page title')) ?></label>
		<input class="textfield pages-panel-input" id="pp-title" type="text" name="title" maxlength="200" value="<?= e((string) $panelPage['title']) ?>" required<?= $readonlyAttr ?><?= $dirAttr ?>>
	</div>
</form>
