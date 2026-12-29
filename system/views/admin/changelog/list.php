<?php
/**
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\ChangeLog $module
 * @var list<array<string, mixed>> $records
 * @var array<string, string> $users  public id => name
 * @var string $who  public id of the user the list is filtered by ('' = all)
 * @var string $by  people | claude | '' (everyone)
 * @var string $whereParts
 * @var string $search
 * @var list<string> $modules
 * @var int $pageNumber
 * @var int $pageCount
 * @var int $total
 */
// a few places outside modules (rows by Claude are 'claude', the module of the Claude connection too) and the names of the admin modules
$names = ['claude_settings' => 'AI settings', 'assistant' => 'Writing assistant (your own key)', 'mcp' => 'Claude (MCP)', 'claude' => 'Claude (MCP)', 'signed_in' => 'Sign in', 'account' => 'My account']
    + array_map(fn (string $class): string => $class::NAME, array_combine(array_map(fn (string $class): string => $class::IDENT, Talea\Admin\Kernel::MODULES), Talea\Admin\Kernel::MODULES));
?>
<p class="navigation-row"><a class="navigation" href="<?= e($module->url('sessions')) ?>"><?= e(t('AI sessions')) ?></a> – <?= e(t('undo everything one Claude session changed')) ?></p>
<form method="get" action="<?= e($app->url('admin.php')) ?>" class="center small-text">
	<input type="hidden" name="module" value="changelog">
	<label><?= e(t('User:')) ?> <select name="username" data-submit-on-change><option value="0"><?= e(t('all')) ?></option>
<?php foreach ($users as $userId => $displayName): ?>
		<option value="<?= e((string) $userId) ?>"<?= $who === (string) $userId ? ' selected' : '' ?>><?= e($displayName) ?></option>
<?php endforeach ?>
	</select></label>
	<label><?= e(t('Made by:')) ?> <select name="by" data-submit-on-change><option value=""><?= e(t('people and Claude')) ?></option>
		<option value="people"<?= $by === 'people' ? ' selected' : '' ?>><?= e(t('people in the admin')) ?></option>
		<option value="claude"<?= $by === 'claude' ? ' selected' : '' ?>><?= e(t('Claude')) ?></option>
	</select></label>
	<label><?= e(t('Where:')) ?> <select name="area" data-submit-on-change><option value=""><?= e(t('everywhere')) ?></option>
<?php foreach ($modules as $m): ?>
		<option value="<?= e($m) ?>"<?= $whereParts === $m ? ' selected' : '' ?>><?= e(isset($names[$m]) ? t($names[$m]) : $m) ?></option>
<?php endforeach ?>
	</select></label>
	<label><?= e(t('Detail contains:')) ?> <input class="textfield" type="search" name="search" value="<?= e($search) ?>" size="18"></label>
	<input class="btn" type="submit" value="<?= e(t('Filter')) ?>"> (<?= e(t('Total:')) ?> <?= $total ?>)
</form>
<div class="tab-wrap">
<table class="listing">
<thead><tr><th scope="col"><?= e(t('When')) ?></th><th scope="col"><?= e(t('Who')) ?></th><th scope="col"><?= e(t('Where')) ?></th><th scope="col"><?= e(t('What')) ?></th><th scope="col"><?= e(t('Detail')) ?></th></tr></thead>
<tbody>
<?php foreach ($records as $z): ?>
<tr<?= $z['action'] === 'failed_attempt' ? ' class="unpublished"' : '' ?>>
	<td class="number"><?= e(format_date($z['created_at'], true)) ?></td>
	<td><?= bdi($z['user_name'] !== '' ? $z['user_name'] : '–') ?><?php if (($z['via'] ?? '') !== ''): ?> <span class="badge" title="<?= e(t('Made by Claude through the connection %s', $z['via'])) ?>"><?= e(t('Claude: %s', $z['via'])) ?></span><?php endif ?></td>
	<td><?= e(isset($names[$z['module']]) ? t($names[$z['module']]) : $z['module']) ?></td>
	<td><?= e(Talea\Admin\ChangeLog::actionLabel((string) $z['action'])) ?></td>
	<td><?= bdi(Talea\Admin\ChangeLog::detailLabel((string) $z['module'], (string) $z['action'], (string) $z['description'])) ?><?php if (($z['reason'] ?? '') !== ''): ?><br><span class="small-text"><?= e(t('Why: %s', $z['reason'])) ?></span><?php endif ?></td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
<?php if ($pageCount > 1): ?>
<p class="pagination">
<?php for ($s = max(1, $pageNumber - 5); $s <= min($pageCount, $pageNumber + 5); $s++): ?>
	<?= $s === $pageNumber ? '<strong>[' . $s . ']</strong>' : '<a href="' . e($module->url('', array_filter(['username' => $who ?: null, 'by' => $by, 'area' => $whereParts, 'search' => $search, 'page' => $s]))) . '">' . $s . '</a>' ?>
<?php endfor ?>
</p>
<?php endif ?>
<p class="small-text"><?= e(t('The log is kept for six months.')) ?></p>
