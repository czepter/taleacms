<?php
/**
 * Import from a website (2.6): finding the pages, the preview, the import in batches and the result. While it runs, the
 * form submits itself (data-auto-submit in image/admin.js) – each submission is one batch.
 *
 * @var Talea\Admin\Modules\Transfer $module
 * @var Talea\Core\App $app
 * @var string $csrf
 * @var array<string, mixed> $state  Core\WebImport
 * @var list<array<string, mixed>>|null $starters  the starter pages the pages found would meet (preview only; Core\StarterPages::choices)
 */
$v = $state['result'];
$urls = array_keys($state['urls']);
?>
<p><?= e(t('Site: %s', $state['web'])) ?></p>
<?php if ($state['phase'] === 'finding'): ?>
<p class="notice" role="status"><?= e(t('Finding pages: %s found so far. Keep this page open, it continues by itself.', count($urls))) ?></p>
<form method="post" action="<?= e($module->url('web_progress', ['id' => $state['id']])) ?>" data-auto-submit="400"><?= $csrf ?>
	<p><button class="btn" type="submit"><?= e(t('Continue')) ?></button></p></form>
<?php elseif ($state['phase'] === 'preview'): ?>
<?php if ($urls === []): ?>
<p class="notice notice-error"><?= e(t('No pages were found. Check the address – the site has to be reachable from this server.')) ?></p>
<?php else: ?>
<p class="notice notice-ok"><?= e(t('%s pages found. They will be imported as hidden pages; nothing changes for visitors until you publish them.', count($urls))) ?></p>
<div class="tab-wrap"><table class="listing"><thead><tr><th scope="col"><?= e(t('Address')) ?></th></tr></thead><tbody>
<?php foreach (array_slice($urls, 0, 40) as $url): ?>
	<tr><td><?= e('/' . Talea\Core\WebImport::path($url)) ?></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php if (count($urls) > 40): ?><p class="small-text"><?= e(t('… and %s more.', count($urls) - 40)) ?></p><?php endif ?>
<form class="form" method="post" action="<?= e($module->url('web_run')) ?>"><?= $csrf ?><input type="hidden" name="id" value="<?= e($state['id']) ?>">
<?= $app->view->render('admin/transfer/starters', ['choices' => $starters, 'result' => null]) ?>
<?= $app->view->render('admin/reauth_dialog', ['app' => $app, 'id' => 'import-proof', 'watch' => [], 'title' => t('Confirm the action'), 'text' => t('This action is especially protected.'), 'button' => t('Import %s pages', count($urls))]) ?>
	<p><button class="btn" type="submit"><?= e(t('Import %s pages', count($urls))) ?></button></p></form>
<?php endif ?>
<?php elseif ($state['phase'] === 'import'): ?>
<p class="notice" role="status"><?= e(t('Importing: %s of %s pages. Keep this page open, it continues by itself.', (int) $state['position'], count($urls))) ?></p>
<progress class="transfer-progress" max="<?= max(1, count($urls)) ?>" value="<?= (int) $state['position'] ?>"></progress>
<form method="post" action="<?= e($module->url('web_progress', ['id' => $state['id']])) ?>" data-auto-submit="400"><?= $csrf ?>
	<p><button class="btn" type="submit"><?= e(t('Continue')) ?></button></p></form>
<?php else: ?>
<p class="notice notice-ok"><?= e(t('The import is finished. The pages are hidden until you check and publish them.')) ?></p>
<div class="tiles">
	<div class="tiles-item"><strong><?= (int) $v['pages'] ?></strong><span><?= e(t('New pages')) ?></span></div>
	<div class="tiles-item"><strong><?= (int) $v['articles'] ?></strong><span><?= e(t('New news items')) ?></span></div>
	<div class="tiles-item"><strong><?= (int) $v['images'] ?></strong><span><?= e(t('Images in Media')) ?></span></div>
	<div class="tiles-item"><strong><?= (int) $v['redirects'] ?></strong><span><?= e(t('Redirects from old addresses')) ?></span></div>
<?php if (!empty($v['files'])): ?>
	<div class="tiles-item"><strong><?= (int) $v['files'] ?></strong><span><?= e(t('Documents in Media')) ?></span></div>
<?php endif ?>
<?php if (!empty($v['parents'])): ?>
	<div class="tiles-item"><strong><?= (int) $v['parents'] ?></strong><span><?= e(t('Empty parent pages')) ?></span></div>
<?php endif ?>
	<div class="tiles-item"><strong><?= (int) $v['skipped'] ?></strong><span><?= e(t('Skipped (already imported earlier)')) ?></span></div>
</div>
<?php $kept = array_filter((array) ($state['kept'] ?? [])); ?>
<?php if ($kept !== []): ?>
<div class="tiles">
<?php foreach (['form' => 'Forms', 'faq' => 'Questions and answers', 'tabs' => 'Tabs', 'video' => 'Videos', 'map' => 'Maps', 'embed' => 'Embedded pages', 'counter' => 'Counters'] as $type => $label): ?>
<?php if (!empty($kept[$type])): ?>	<div class="tiles-item"><strong><?= (int) $kept[$type] ?></strong><span><?= e(t($label)) ?></span></div>
<?php endif ?>
<?php endforeach ?>
</div>
<?php endif ?>
<?php if (!empty($state['attention'])): ?>
<div class="notice notice-warning"><p><strong><?= e(t('Needs your attention')) ?></strong></p><ul>
<?php foreach ($state['attention'] as $a): ?><li><?= e($a['path'] . ' – ' . t(Talea\Core\WebImportWidgets::ATTENTION[$a['kind']] ?? $a['kind'], $a['host'])) ?></li><?php endforeach ?>
</ul></div>
<?php endif ?>
<?php if (!empty($state['stalled'])): ?>
<div class="notice notice-warning"><p><strong><?= e(t('%s pages kept stopping the import and were skipped. The rest of the site came in; add these pages by hand or import them again later.', (int) ($v['stalled'] ?? count($state['stalled'])))) ?></strong></p><ul>
<?php foreach ($state['stalled'] as $row): ?><li><?= e($row['path']) ?></li><?php endforeach ?>
</ul></div>
<?php endif ?>
<?= $app->view->render('admin/transfer/starters', ['choices' => null, 'result' => $state['starters'] ?? null]) ?>
<?php if (!empty($state['moved'])): ?>
<details class="advanced"><summary><?= e(t('Redirects written (%s)', (int) $v['redirects'])) ?></summary><ul>
<?php foreach ($state['moved'] as $r): ?><li><?= e($r['from'] . ' → ' . $r['to']) ?></li><?php endforeach ?>
</ul></details>
<?php endif ?>
<?php if (!empty($state['in_use'])): ?>
<details class="advanced"><summary><?= e(t('Old addresses already in use on this site: no redirect was added (%s)', (int) ($v['in_use'] ?? count($state['in_use'])))) ?></summary>
<p class="small-text"><?= e(t('Something on this site already answers at these addresses (a page, news item, category, tag, collection item, redirect or system address), so they stay as they are. The imported page is at the address after the arrow; decide whether one of them should take the old address.')) ?></p><ul>
<?php foreach ($state['in_use'] as $r): ?><li><?= e($r['old'] . ' → ' . $r['new']) ?></li><?php endforeach ?>
</ul></details>
<?php endif ?>
<?php if (!empty($state['parents'])): ?>
<details class="advanced"><summary><?= e(t('Empty parent pages created for nested addresses: %s', (int) $v['parents'])) ?></summary><ul>
<?php foreach ($state['parents'] as $r): ?><li><?= e($r['old'] . ' → ' . $r['new']) ?></li><?php endforeach ?>
</ul></details>
<?php endif ?>
<?php if ($state['errors'] !== []): ?>
<details class="advanced"><summary><?= e(t('%s pages could not be imported', (int) $v['failed'])) ?></summary><ul>
<?php foreach ($state['errors'] as $row): ?><li><?= e($row) ?></li><?php endforeach ?>
</ul></details>
<?php endif ?>
<p><?= e(t('Next: check the pages, put the ones you keep into the menu and publish them. Claude can match their look to the design system and tidy the texts through the connection.')) ?></p>
<p class="navigation-row"><a class="navigation" href="<?= e($app->url('admin.php?module=pages')) ?>"><?= e(t('Show pages')) ?></a> <a class="navigation" href="<?= e($module->url()) ?>"><?= e(t('Back to Import and export')) ?></a></p>
<?php endif ?>
