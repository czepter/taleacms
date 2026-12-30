<?php
/**
 * The pages overview (TALEA-205): per page visible what is missing, filled in directly
 * inside the shared right-hand side panel via Pages::actionSettingsSave().
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Pages $module
 * @var string $csrf
 * @var list<array<string, mixed>> $pages
 * @var bool $trash     the trash is shown
 * @var string $status  '' | gaps | published | hidden | changes | layout | trash
 * @var string $search
 * @var int $inTrash    number of pages in the trash
 * @var array{total: int, gaps: int, published: int, hidden: int, changes: int, layout: int} $counts
 * @var array<int, int> $comments  unresolved comments from shared previews per page id
 * @var list<string> $siteLanguages
 * @var string $language
 * @var bool $scored  the Page check feature is on
 * @var string $score  the score filter: '' | good | mid | low | none | hidden
 * @var bool $seoEdit  "Edit titles in the list": an edit row under every page, saved together by the form #seo-bulk
 * @var int $pageCount  pages of rows in edit mode; 1 otherwise
 * @var int $pageNumber
 * @var bool $canPublish whether the signed-in user may edit/publish visible pages
 * @var array<string, mixed>|null $panelPage server-rendered page open in the side panel (?panel=<public_id>)
 * @var bool $loadError true when loading pages from the database failed
 */
use Talea\Admin\PageGaps;

$icon = require __DIR__ . '/../icons.php';
$home = $app->settings()->int('home_page');
$url = fn (array $s): string => ($s['language'] !== '' ? $s['language'] . '/' : '') . ((int) $s['page_id'] === $home ? '' : $s['slug']);
$keep = array_filter(['language' => $language, 'score' => $score]);
$listParams = $keep + ($status !== '' ? ['status' => $status] : []) + ($search !== '' ? ['search' => $search] : []);
$tab = fn (string $value, string $label, int $count): array => [
    'label' => $label,
    'count' => $count,
    'url' => $module->url('', ($value !== '' ? ['status' => $value] : []) + $keep),
    'active' => $status === $value,
];

$import = '<form class="inline" method="post" action="' . e($module->url('import')) . '" enctype="multipart/form-data">' . $csrf
    . '<label class="navigation">' . $icon('upload') . e(t('Import page (JSON)')) . ' <input type="file" name="file" accept="application/json,.json" data-submit-on-change></label></form>';
echo $app->view->render('admin/list/head', [
    'count' => $loadError || (!$trash && $counts['gaps'] > 0) ? null : (string) $counts['total'],
    'links' => [...$siteLanguages !== [] ? [[$module->url('translations'), t('Translations')]] : [],
        ...$trash || $seoEdit || $loadError ? [] : [[$module->url('', $keep + ($status !== '' ? ['status' => $status] : []) + ['seo_edit' => '1']), t('Edit titles in the list')]]],
    'secondary' => $import,
    'primary' => [$module->url('new'), t('New page')],
]);
?>
<div class="pages-screen">
<?php if ($loadError): ?>
<div class="pages-error" role="alert">
	<div class="pages-error-body">
		<h2><?= e(t('The pages could not be loaded.')) ?></h2>
		<p><?= e(t('Your website is not affected. Please try again.')) ?></p>
	</div>
	<a class="btn" href="<?= e($module->url('', $listParams)) ?>"><?= e(t('Reload')) ?></a>
</div>
<?php else: ?>
<?php if ($counts['total'] > 0 || $inTrash > 0): ?>
<div class="pages-toolbar">
<?= $app->view->render('admin/list/toolbar', [
    'tabsLabel' => t('Pages'),
    'tabs' => [
        $tab('', t('All'), $counts['total']),
        $tab('gaps', t('With gaps'), $counts['gaps']),
        $tab('published', t('Published'), $counts['published']),
        $tab('hidden', t('Hidden'), $counts['hidden']),
        $tab('changes', t('Unpublished changes'), $counts['changes']),
        ...($counts['layout'] > 0 || $status === 'layout' ? [$tab('layout', t('Layout not rebuilt'), $counts['layout'])] : []),
        $tab('trash', t('Trash'), $inTrash),
    ],
    'action' => $app->url('admin.php'),
    'hidden' => ['module' => 'pages'] + ($status !== '' ? ['status' => $status] : []) + ($seoEdit ? ['seo_edit' => '1'] : []),
    'filters' => $trash ? '' : $app->view->render('admin/language_filter', ['siteLanguages' => $siteLanguages, 'language' => $language, 'submitOnChange' => true]),
    'search' => $trash ? null : ['name' => 'search', 'value' => $search, 'placeholder' => t('Name or address'), 'label' => t('Search pages')],
]) ?>
</div>
<?php endif ?>
<?php if ($pages === [] && $trash): ?>
<?= $app->view->render('admin/empty', ['icon' => 'pages', 'heading' => t('The trash is empty.'), 'text' => t('Deleted pages stay here for 30 days, then they are deleted permanently.'), 'action' => [$module->url(), t('Back to pages')]]) ?>
<?php elseif ($pages === [] && $status === 'gaps' && $search === '' && $score === ''): ?>
<div class="pages-all-done" data-pages-empty>
	<h2><?= e(t('All pages are filled in')) ?></h2>
	<a class="btn" href="<?= e($module->url('', $keep)) ?>"><?= e(t('View all pages')) ?></a>
</div>
<?php elseif ($pages === [] && ($search !== '' || $status !== '' || $score !== '')): ?>
<?= $app->view->render('admin/empty', ['icon' => 'pages', 'heading' => t('No page matches the search.'), 'text' => t('Try another word.'), 'action' => [$module->url(), t('Clear search')]]) ?>
<?php elseif ($pages === []): ?>
<?= $app->view->render('admin/empty', ['icon' => 'pages', 'heading' => t('No pages yet.'), 'text' => t('A business website usually consists of Home, About us, Services and Contact.'), 'action' => [$module->url('new'), t('Create the first page')]]) ?>
<?php elseif ($trash): ?>
<p class="small-text"><?= e(t('Pages in the trash are not on the site. A restored page comes back hidden; after 30 days it is permanently deleted from the trash.')) ?></p>
<div class="tab-wrap">
<table class="listing pages-table">
<thead><tr><th scope="col"><?= e(t('Page')) ?></th><th scope="col"><?= e(t('In trash since')) ?></th><th scope="col"><span class="visually-hidden"><?= e(t('Actions')) ?></span></th></tr></thead>
<tbody>
<?php foreach ($pages as $s): $fields = ['page_id' => $s['public_id'], 'title' => $s['title']]; ?>
<tr>
	<td class="cell-main"><div class="cell-text"><span class="cell-title" title="<?= e($s['title']) ?>"><?= bdi($s['title']) ?></span><span class="cell-sub">/<?= e($s['slug']) ?></span></div></td>
	<td class="cell-weak"><?= e(format_date($s['deleted_at'], true)) ?></td>
	<td class="cell-actions"><?= $app->view->render('admin/list/actions', [
        'id' => $s['public_id'], 'name' => $s['title'], 'edit' => null, 'csrf' => $csrf,
        'quick' => ['action' => $module->url('restore'), 'fields' => $fields, 'label' => t('Restore'), 'icon' => 'restore'],
        'menu' => [['post' => $module->url('delete_permanently'), 'fields' => $fields, 'label' => t('Delete permanently'), 'confirm' => t('Delete the page permanently? This cannot be undone.'), 'danger' => true]],
    ]) ?></td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
<?php else: $columns = 5; ?>
<?php if ($seoEdit): $editFilters = array_filter(['status' => $status, 'search' => $search]) + $keep; ?>
<form class="seo-bulk" id="seo-bulk" method="post" action="<?= e($module->url('seo_bulk_save')) ?>"><?= $csrf ?>
<?php foreach ($editFilters + ['page' => (string) $pageNumber] as $name => $value): ?>
	<input type="hidden" name="<?= e($name) ?>" value="<?= e((string) $value) ?>">
<?php endforeach ?>
	<button class="btn" type="submit"><?= e(t('Save all changes')) ?></button>
	<a class="navigation" href="<?= e($module->url('', $keep + ($status !== '' ? ['status' => $status] : []))) ?>"><?= e(t('Cancel')) ?></a>
	<span class="help"><?= e(t('Only the rows you change are saved; nothing is published that was not before.')) ?></span>
</form>
<?php endif ?>
<div class="tab-wrap pages-table-wrap" data-pages-list-wrap>
<table class="listing pages-table">
<thead><tr><th scope="col" class="cell-select"><input type="checkbox" data-select-all="bulk" form="bulk" aria-label="<?= e(t('Select all')) ?>"></th><th scope="col"><?= e(t('Page')) ?></th><th scope="col"><?= e(t('Status')) ?></th><th scope="col"><?= e(t('What is missing')) ?></th><th scope="col"><span class="visually-hidden"><?= e(t('Actions')) ?></span></th></tr></thead>
<tbody>
<?php foreach ($pages as $s):
    $isHome = (int) $s['page_id'] === $home;
    $builder = $module->url('builder', ['id' => $s['public_id']]);
    $settings = $module->url('edit', ['id' => $s['public_id']]);
    $hasBuild = $s['build'] !== null || $s['build_draft'] !== null;
    $open = $hasBuild ? $builder : $settings;
    $panelUrl = $module->url('', $listParams + ['panel' => $s['public_id']]);
    $address = $app->url($url($s)) . ($s['visible'] ? '' : '?build=draft');
    $fields = ['page_id' => $s['public_id'], 'title' => $s['title']];
    $scheduled = !$s['visible'] && $s['publish_at'];
    $gaps = (array) ($s['gaps'] ?? []);
    $gapSummary = PageGaps::summary($gaps);
    $isSelected = $panelPage !== null && $panelPage['public_id'] === $s['public_id'];
    $notes = [];
    if ($s['build_draft'] !== null) {
        $notes[] = ['text' => t('Changes not published'), 'url' => $builder];
    }
    if ($s['layout_pending']) {
        $notes[] = ['text' => t('Layout not rebuilt yet'), 'url' => $builder];
    }
    if ($s['publish_at'] && !$scheduled) {
        $notes[] = ['text' => t('from %s', format_date($s['publish_at'], true))];
    }
    if ($s['valid_until']) {
        $notes[] = ['text' => t('visible until %s', format_date($s['valid_until']))];
    }
    if ($s['review_by']) {
        $notes[] = ['text' => t('review by %s', format_date($s['review_by']))];
    }
    if (!empty($comments[(int) $s['page_id']])) {
        $notes[] = ['text' => t('%d comments', $comments[(int) $s['page_id']]), 'url' => $builder];
    }
    $menu = [
        ['url' => $open, 'label' => t('Open in editor')],
        ['url' => $settings, 'label' => t('Settings and SEO')],
        ['url' => $address, 'label' => t('View on the site'), 'external' => true],
        ['url' => $module->url('new', ['parent' => $s['public_id']]), 'label' => t('New page under this one'), 'icon' => 'subpage'],
        ['post' => $module->url('duplicate'), 'fields' => $fields, 'label' => t('Duplicate'), 'icon' => 'copy'],
        ...($s['layout_pending'] ? [['post' => $module->url('layout_done'), 'fields' => $fields, 'label' => t('Layout done')]] : []),
        ...($hasBuild ? [['post' => $app->url('admin.php?module=page_templates&action=save'), 'fields' => $fields, 'label' => t('Save as template'), 'icon' => 'copy']] : []),
        '-',
        $isHome ? ['note' => t('The home page cannot be deleted.')]
            : ['post' => $module->url('delete'), 'fields' => $fields, 'label' => t('Move to trash'), 'confirm' => t('Move the page to the trash? It disappears from the site; you can restore it for 30 days.'), 'danger' => true],
    ];
?>
<tr data-page-row="<?= e($s['public_id']) ?>" data-page-title="<?= e($s['title']) ?>" data-page-has-gaps="<?= $gaps !== [] ? '1' : '0' ?>"<?= $isSelected ? ' class="is-selected" aria-current="true"' : '' ?>>
	<td class="cell-select"><input type="checkbox" name="selected[]" value="<?= e($s['public_id']) ?>" form="bulk" aria-label="<?= e(t('Select %s', $s['title'])) ?>"></td>
	<td class="cell-main"><div class="cell-row"<?= !empty($s['level']) ? ' style="padding-inline-start:' . ((int) $s['level'] - 1) * 20 . 'px"' : '' ?>>
		<?php if (!empty($s['level'])): ?><span class="cell-tree"><?= $icon('subpage') ?></span><?php endif ?>
		<?php if ($isHome): ?><span class="cell-icon" title="<?= e(t('home')) ?>"><?= $icon('home') ?><span class="visually-hidden"><?= e(t('home')) ?></span></span><?php endif ?>
		<div class="cell-text">
			<span class="cell-row">
<?php if ($seoEdit): ?>
				<a class="cell-title" href="<?= e($open) ?>" title="<?= e($s['title']) ?>"><?= bdi($s['title']) ?></a>
<?php else: ?>
				<a class="cell-title pages-row-trigger" href="<?= e($panelUrl) ?>" data-page-panel="<?= e($s['public_id']) ?>" aria-controls="pages-panel" title="<?= e($s['title']) ?>"><?= bdi($s['title']) ?></a>
<?php endif ?>
				<?= $hasBuild ? '' : ' <span class="tag" title="' . e(t('A text page without the builder.')) . '">' . e(t('Text')) . '</span>' ?>
				<?= $s['noindex'] ? ' <span class="tag">noindex</span>' : '' ?>
				<?= $s['in_menu'] ? ' <span class="tag">' . e(t('In navigation')) . '</span>' : '' ?>
			</span>
			<span class="cell-row"><a class="cell-sub" href="<?= e($address) ?>" target="_blank" rel="noopener"<?= $s['visible'] ? '' : ' title="' . e(t('Preview hidden page')) . '"' ?>>/<?= e($url($s)) ?> <?= $icon('out') ?></a><?php foreach ($notes as $n): ?><?php if (!empty($n['url'])): ?><a class="status-note status-note-warning" href="<?= e($n['url']) ?>"><?= e($n['text']) ?></a><?php else: ?><span class="status-note status-note-warning"><?= e($n['text']) ?></span><?php endif ?><?php endforeach ?></span>
		</div>
	</div></td>
	<td class="pages-status-cell"><span class="status status-<?= $s['visible'] ? 'live' : ($scheduled ? 'planned' : 'hidden') ?>"><?= e($s['visible'] ? t('Published') : ($scheduled ? t('from %s', format_date($s['publish_at'], true)) : t('Hidden'))) ?></span></td>
	<td class="pages-gap-cell" data-page-gaps><?php if ($gapSummary !== ''): ?><?= e($gapSummary) ?><?php else: ?><span class="pages-gap-ok"><?= e(t('Complete')) ?></span><?php endif ?></td>
	<td class="cell-actions"><?= $app->view->render('admin/list/actions', ['id' => $s['public_id'], 'name' => $s['title'], 'edit' => null, 'menu' => $menu, 'csrf' => $csrf]) ?></td>
</tr>
<?php if ($seoEdit): $field = fn (string $name): string => 'form="seo-bulk" name="rows[' . e($s['public_id']) . '][' . $name . ']"'; ?>
<tr class="seo-edit-row"><td colspan="<?= $columns ?>"><div class="seo-edit-grid">
	<label><?= e(t('Title in search results')) ?><input class="textfield" type="text" <?= $field('seo_title') ?> value="<?= e((string) $s['seo_title']) ?>" maxlength="200" placeholder="<?= e($s['title']) ?>"></label>
	<label><?= e(t('Description')) ?><textarea class="textbox" rows="2" <?= $field('description') ?> maxlength="300"><?= e((string) $s['description']) ?></textarea></label>
	<div class="seo-edit-options">
		<label><?= e(t('Focus keyword')) ?><input class="textfield" type="text" <?= $field('focus_keywords') ?> value="<?= e(implode(', ', Talea\Core\SeoFields::keywords((string) $s['focus_keywords']))) ?>"></label>
		<input type="hidden" <?= $field('key_page') ?> value="0"><label class="option"><input type="checkbox" <?= $field('key_page') ?> value="1"<?= $s['key_page'] ? ' checked' : '' ?>> <?= e(t('Key page')) ?></label>
		<input type="hidden" <?= $field('noindex') ?> value="0"><label class="option"><input type="checkbox" <?= $field('noindex') ?> value="1"<?= $s['noindex'] ? ' checked' : '' ?>> <?= e(t('Hide from search engines')) ?></label>
	</div>
</div></td></tr>
<?php endif ?>
<?php endforeach ?>
</tbody>
</table>
</div>
<?php if ($status === 'gaps'): ?>
<div class="pages-all-done" data-pages-empty hidden>
	<h2><?= e(t('All pages are filled in')) ?></h2>
	<a class="btn" href="<?= e($module->url('', $keep)) ?>"><?= e(t('View all pages')) ?></a>
</div>
<?php endif ?>
<?php if ($seoEdit && $pageCount > 1): ?>
<p class="pagination">
<?php for ($n = 1; $n <= $pageCount; $n++): ?>
	<?= $n === $pageNumber ? '<strong>[' . $n . ']</strong>' : '<a href="' . e($module->url('', $editFilters + ['seo_edit' => '1', 'page' => $n])) . '">' . $n . '</a>' ?>
<?php endfor ?>
</p>
<?php endif ?>
<?php
$languageSelect = '';
if ($siteLanguages !== []) {
    $languageSelect = '<select name="language" aria-label="' . e(t('Language version')) . '">';
    foreach ($siteLanguages as $i => $code) {
        $languageSelect .= '<option value="' . ($i === 0 ? '' : e($code)) . '">' . e(Talea\Core\Language::AVAILABLE[$code][0]) . ($i === 0 ? ' (' . e(t('default')) . ')' : '') . '</option>';
    }
    $languageSelect .= '</select>';
}
?>
<?= $app->view->render('admin/list/selection', ['form' => 'bulk', 'action' => $module->url('bulk'), 'csrf' => $csrf, 'extra' => $languageSelect, 'actions' => array_merge(
    [['value' => 'visible', 'label' => t('Publish'), 'kind' => 'primary'], ['value' => 'hide', 'label' => t('Hide')]],
    $counts['layout'] > 0 ? [['value' => 'layout_done', 'label' => t('Layout done')]] : [],
    $siteLanguages !== [] ? [['value' => 'language', 'label' => t('Move to this language version')]] : [],
    [['value' => 'trash', 'label' => t('Move to trash'), 'kind' => 'danger', 'confirm' => t('Move the selected pages to the trash?')]],
)]) ?>
<?php if (!$seoEdit):
    $panelBody = '';
    $panelFootStart = '';
    $panelFootEnd = '';
    $panelHeading = '';
    $panelSub = '';
    $panelSubClass = '';
    if ($panelPage !== null) {
        $panelHeading = (string) $panelPage['title'];
        $panelSub = (string) $panelPage['status_label'];
        $panelSubClass = $panelPage['status_kind'] === 'live' ? 'is-ok' : 'is-warn';
        $panelBody = $app->view->render('admin/pages/panel_content', [
            'module' => $module,
            'csrf' => $csrf,
            'panelPage' => $panelPage,
            'status' => $status,
            'language' => $language,
            'search' => $search,
        ]);
        if ($panelPage['can_edit']) {
            $panelFootStart = '<a class="pages-panel-editor-link" href="' . e((string) $panelPage['editor_url']) . '" data-panel-editor-link>' . e(t('Open in editor')) . '</a>';
            $panelFootEnd = '<button class="btn" type="submit" form="pages-panel-form" data-requires-online data-panel-save>' . e(t('Save')) . '</button>';
        } else {
            $panelFootEnd = '<button class="navigation" type="button" data-side-panel-close>' . e(t('Close')) . '</button>';
        }
    }
?>
<?= $app->view->render('admin/side_panel', [
    'id' => 'pages-panel',
    'open' => $panelPage !== null,
    'heading' => $panelHeading,
    'sub' => $panelSub,
    'subClass' => $panelSubClass,
    'body' => $panelBody,
    'footStart' => $panelFootStart,
    'footEnd' => $panelFootEnd,
    'closeUrl' => $module->url('', $listParams),
    'attrs' => [
        'data-pages-panel' => $module->url('panel'),
        'data-pages-save' => $module->url('settings_save'),
        'data-pages-status' => $status,
        'data-pages-all-url' => $module->url('', $keep),
        'data-pages-gap-count' => (string) $counts['gaps'],
    ],
]) ?>
<script src="<?= e($app->url('image/pages-panel.js')) ?>?v=<?= e(TALEA_VERSION) ?>" defer></script>
<?php endif ?>
<?php endif ?>
<?php endif ?>
</div>
