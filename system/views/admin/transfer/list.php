<?php
/**
 * Import and export: step 1 of the WordPress import (file) and export of the whole site.
 *
 * @var Talea\Admin\Modules\Transfer $module
 * @var Talea\Core\App $app
 * @var string $csrf
 * @var string|null $emptyUrl  link to the Empty this site action (several sites, not the first), or null
 * @var list<array{file:string, size:int, time:int, state:array<string,mixed>|null}> $files  WordPress exports in storage/import/
 * @var int $uploadLimit  how many bytes the server allows to upload through a form
 * @var bool $missingXml  the server lacks the extension for reading XML
 * @var list<array{file:string, size:int, time:int}> $exports
 * @var bool $hasZip
 * @var string|null $taleaRefusal  why an archive cannot be imported (several sites), or null
 * @var list<array{file:string, size:int, time:int, state:array<string,mixed>|null}> $taleaFiles  Talea exports in storage/import/
 * @var array{empty: bool, pages: int, news: int, items: int, media: int} $siteContent
 * @var list<array<string, mixed>> $webImports  imports from a website (2.6)
 * @var bool $canDownload  the server can download from other sites and has GD
 * @var list<array{page_id: int, public_id: string, title: string, slug: string}> $starterPages  the installer's starter pages nobody has touched (the home page excepted)
 * @var list<string> $languages  additional language versions of the site
 * @var list<array<string, mixed>> $reports  migration parity reports (2.7)
 * @var array<string, class-string<Talea\Import\Source>> $sources  structured importers of other systems (3.0)
 * @var array<string, class-string<Talea\Import\Source&Talea\Import\Remote>> $remoteSources  those fetched from the site's API (Joomla, Drupal)
 * @var bool $canFetch  the server has curl, so it can read a site's API
 * @var list<array{file:string, source:string, size:int, time:int, state:array<string,mixed>|null}> $sourceFiles  their exports in storage/import/sources/
 */
$phase = [
    'download' => 'being fetched from the site', 'analysis' => 'being read', 'preview' => 'ready to import', 'import' => 'import in progress', 'done' => 'content imported',
    'images' => 'downloading images', 'images_done' => 'imported including images',
];
?>
<?php /* 5.2: one page – one drop zone that reads the kind of the file, files waiting on the server, export, a danger card; the other ways in stay folded below */ ?>
<section class="panel-card">
<h2><?= e(t('Import a file')) ?></h2>
<?php if ($taleaRefusal !== null): ?>
<p class="notice"><?= e(t($taleaRefusal)) ?></p>
<?php endif ?>
<p><?= e(t('Drop a file here and Talea recognises what it is. Nothing is imported before you have seen a preview and confirmed it.')) ?></p>
<form class="form" method="post" enctype="multipart/form-data" action="<?= e($module->url('upload')) ?>" data-dropzone-form>
<?= $csrf ?>
<label class="dropzone" data-dropzone for="<?= ($siteContent['empty'] && $taleaRefusal === null) ? 'file-talea' : 'import-file' ?>">
	<strong><?= e(t('Drop a file here or choose one')) ?></strong>
	<span class="chips"><span class="chip"><?= e(t('Talea export (.zip)')) ?></span><span class="chip"><?= e(t('WordPress export (.xml)')) ?></span></span>
	<input type="file" id="<?= ($siteContent['empty'] && $taleaRefusal === null) ? 'file-talea' : 'import-file' ?>" name="file" accept=".zip,.json,.xml,application/zip,application/json,text/xml,application/xml" required>
	<span class="help" data-dropzone-name><?= e(t('The server allows uploads of at most %s. Copy a larger file over FTP into the storage/import/ folder – it will appear in the list below.', Talea\Core\Files::size($uploadLimit))) ?></span>
</label>
<?php if ($missingXml): ?>
<p class="notice notice-error"><?= e(t('The PHP extension xmlreader or dom is missing on the server – a WordPress export cannot be read without them.')) ?></p>
<?php endif ?>
<?php if (!$siteContent['empty']): ?>
<p class="small-text"><?= e(t('A Talea export can only be imported into an empty site. This site already has content, so only a WordPress export can be added to it.')) ?></p>
<?php endif ?>
<p class="buttons"><input class="btn" type="submit" value="<?= e(t('Upload and show preview')) ?>"></p>
</form>
</section>

<?php if ($files !== [] || $taleaFiles !== []): ?>
<section class="panel-card">
<h2><?= e(t('Files on the server')) ?></h2>
<div class="tab-wrap">
<table class="listing">
<thead><tr><th scope="col"><?= e(t('File')) ?></th><th scope="col"><?= e(t('Kind')) ?></th><th scope="col"><?= e(t('Size')) ?></th><th scope="col"><?= e(t('Uploaded')) ?></th><th scope="col"><?= e(t('Status')) ?></th><th scope="col"><?= e(t('Actions')) ?></th></tr></thead>
<tbody>
<?php foreach ($files as $s): $state = $s['status']; ?>
<tr>
	<td><?= e($s['file']) ?></td>
	<td><span class="chip"><?= e(t('WordPress export')) ?></span></td>
	<td class="number"><?= e(Talea\Core\Files::size($s['size'])) ?></td>
	<td class="number"><?= e(format_date(date('Y-m-d H:i:s', $s['time']), true)) ?></td>
	<td><?= $state === null ? '–' : e(t($phase[$state['phase']] ?? '–')) . ($state['phase'] === 'import' ? ' (' . (int) $state['position'] . ' / ' . (int) $state['total'] . ')' : '') ?></td>
	<td class="actions">
<?php if ($state !== null): ?>
		<a href="<?= e($module->url($state['phase'] === 'preview' ? 'preview' : 'progress', ['file' => $s['file']])) ?>"><?= e(t(in_array($state['phase'], ['done', 'images_done'], true) ? 'Result' : 'Continue')) ?></a>
<?php endif ?>
<?php if (!$missingXml): ?>
		<form class="inline" method="post" action="<?= e($module->url('select')) ?>"><?= $csrf ?><input type="hidden" name="file" value="<?= e($s['file']) ?>"><button class="navigation" type="submit"><?= e(t($state === null ? 'Show preview' : 'Read again')) ?></button></form>
<?php endif ?>
		<form class="inline" method="post" action="<?= e($module->url('delete_file')) ?>" data-confirm="<?= e(t('Delete the file %s? Content that has already been imported stays on the site.', $s['file'])) ?>"><?= $csrf ?><input type="hidden" name="file" value="<?= e($s['file']) ?>"><button class="navigation danger" type="submit"><?= e(t('Delete')) ?></button></form>
	</td>
</tr>
<?php endforeach ?>
<?php foreach ($taleaFiles as $s): $state = $s['status']; ?>
<tr>
	<td><?= e($s['file']) ?></td>
	<td><span class="chip"><?= e(t('Talea export')) ?></span></td>
	<td class="number"><?= e(Talea\Core\Files::size($s['size'])) ?></td>
	<td class="number"><?= e(format_date(date('Y-m-d H:i:s', $s['time']), true)) ?></td>
	<td><?= $state === null ? '–' : e(t(['preparing' => 'being read', 'preview' => 'ready to import', 'data' => 'import in progress', 'media' => 'import in progress', 'done' => 'imported'][$state['phase']] ?? '–')) ?></td>
	<td class="actions">
<?php if ($state !== null && $state['phase'] !== 'preparing'): ?>
		<a href="<?= e($module->url('talea', ['file' => $s['file']])) ?>"><?= e(t($state['phase'] === 'done' ? 'Result' : 'Continue')) ?></a>
<?php endif ?>
<?php if ($taleaRefusal === null && $siteContent['empty'] && ($state === null || $state['phase'] === 'preview')): ?>
		<form class="inline" method="post" action="<?= e($module->url('talea_select')) ?>"><?= $csrf ?><input type="hidden" name="file" value="<?= e($s['file']) ?>"><button class="navigation" type="submit"><?= e(t($state === null ? 'Show preview' : 'Read again')) ?></button></form>
<?php endif ?>
		<form class="inline" method="post" action="<?= e($module->url('talea_delete')) ?>" data-confirm="<?= e(t('Delete the file %s? Content that has already been imported stays on the site.', $s['file'])) ?>"><?= $csrf ?><input type="hidden" name="file" value="<?= e($s['file']) ?>"><button class="navigation danger" type="submit"><?= e(t('Delete')) ?></button></form>
	</td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
<p class="small-text"><?= e(t('You can import the same file repeatedly – whatever has already been imported is skipped. Delete the file when the import is finished; it contains e-mail addresses of authors and commenters from the old site.')) ?></p>
</section>
<?php endif ?>

<?php if ($starterPages !== []): ?>
<section class="panel-card">
<h2><?= e(t('Starter pages of the installation')) ?></h2>
<p><?= e(t('These starter pages are unchanged since the installation. Move them to the trash in one step (the home page stays).')) ?></p>
<ul>
<?php foreach ($starterPages as $p): ?><li><?= e($p['title'] . ' (/' . $p['slug'] . ')') ?></li><?php endforeach ?>
</ul>
<form method="post" action="<?= e($module->url('starter_trash')) ?>" data-confirm="<?= e(t('Move the unchanged starter pages to the trash? You can restore them for 30 days.')) ?>"><?= $csrf ?><p><button class="btn" type="submit"><?= e(t('Move the starter pages to the trash')) ?></button></p></form>
</section>
<?php endif ?>

<section class="panel-card">
<h2><?= e(t('Export of the whole site')) ?></h2>
<p><?= e(t('One archive gives you the whole site in an open format (JSON): pages, news, categories, tags, redirects, menus, collections, pop-ups, site parts, components, shared classes and uploaded files – as a content backup or for moving elsewhere. Enquiries, passwords, keys and accounts are not included.')) ?></p>
<?php if (!$hasZip): ?>
<p class="notice"><?= e(t('The PHP zip extension is missing on the server, so the export contains data only (JSON). Download the media/ folder over FTP.')) ?></p>
<?php endif ?>
<form class="form" method="post" action="<?= e($module->url('export')) ?>"><?= $csrf ?>
<?= $app->view->render('admin/reauth_dialog', ['app' => $app, 'id' => 'export-proof', 'watch' => [], 'title' => t('Confirm the action'), 'text' => t('This action is especially protected.'), 'button' => t('Create export')]) ?>
<p><button class="btn" type="submit"><?= e(t('Create export')) ?></button></p></form>
<?php if ($exports !== []): ?>
<?php /* the Download buttons send a form of their own, so that its dialog downloads and the Delete buttons never ask in it */ ?>
<form id="export-download-form" method="post" action="<?= e($module->url('download')) ?>"><?= $csrf ?>
<?= $app->view->render('admin/reauth_dialog', ['app' => $app, 'id' => 'export-download-proof', 'watch' => [], 'rules' => ['data-reauth-download' => ''], 'title' => t('Confirm the action'), 'text' => t('This action is especially protected.'), 'button' => t('Download'), 'carry' => ['name' => 'file', 'allowed' => array_column($exports, 'file')]]) ?>
</form>
<div class="tab-wrap">
<table class="listing">
<thead><tr><th scope="col"><?= e(t('File')) ?></th><th scope="col"><?= e(t('Size')) ?></th><th scope="col"><?= e(t('Created')) ?></th><th scope="col"><?= e(t('Actions')) ?></th></tr></thead>
<tbody>
<?php foreach ($exports as $x): ?>
<tr>
	<td><?= e($x['file']) ?></td>
	<td class="number"><?= e(Talea\Core\Files::size($x['size'])) ?></td>
	<td class="number"><?= e(format_date(date('Y-m-d H:i:s', $x['time']), true)) ?></td>
	<td class="actions"><button class="navigation" type="submit" form="export-download-form" formaction="<?= e($module->url('download')) ?>" name="file" value="<?= e($x['file']) ?>"><?= e(t('Download')) ?></button>
		<form class="inline" method="post" action="<?= e($module->url('delete_export')) ?>" data-confirm="<?= e(t('Delete the export %s?', $x['file'])) ?>"><?= $csrf ?><input type="hidden" name="file" value="<?= e($x['file']) ?>"><button class="navigation danger" type="submit"><?= e(t('Delete')) ?></button></form></td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
<p class="small-text"><?= e(t('The last three exports are kept. To restore this site, use the database backup in Settings → Backups.')) ?></p>
<?php endif ?>
</section>

<section class="panel-card">
<h2><?= e(t('Clean up files')) ?></h2>
<p><?= e(t('Delete every import file and every export from the server. They contain the whole content and e-mail addresses of authors. The content of this site is not touched.')) ?></p>
<form method="post" action="<?= e($module->url('purge_files')) ?>" data-confirm="<?= e(t('Delete all import files and exports from the server? This cannot be undone.')) ?>"><?= $csrf ?><p><button class="btn" type="submit"><?= e(t('Delete all import files and exports')) ?></button></p></form>
</section>

<?php if ($emptyUrl !== null): ?>
<section class="panel-card panel-danger">
<h2><?= e(t('Danger zone')) ?></h2>
<p><?= e(t('Deletes the pages, news, collections, forms, enquiries, bookings, statistics and import files of this site. The site, its host names, users, media, components and facts stay. An export of the site is made first.')) ?></p>
<p><a class="btn danger" href="<?= e($emptyUrl) ?>"><?= e(t('Empty this site')) ?></a></p>
</section>
<?php endif ?>

<p class="small-text"><?= e(t('Other ways to bring content in:')) ?></p>
<?php /* 3.2: one panel per task, folded until it is opened or has work in progress – the screen no longer stacks seven forms */ ?>
<details class="panel-collapsed"<?= $webImports !== [] ? ' open' : '' ?>>
<summary><h2><?= e(t('Import from a website')) ?></h2></summary>
<p><?= e(t('Enter the address of a site on any platform – Wix, Webnode, Jimdo, Squarespace, Joomla, Drupal or WordPress without an export. Its pages become builder pages with their images, and the old addresses redirect to the new ones. The pages stay hidden until you check and publish them; the design is not copied – the pages take this site’s look.')) ?></p>
<?php if (!$canDownload): ?>
<p class="notice notice-error"><?= e(t('This server cannot download from other sites (both curl and allow_url_fopen are missing, or the GD extension).')) ?></p>
<?php else: ?>
<form class="form" method="post" action="<?= e($module->url('web_start')) ?>">
<?= $csrf ?>
<div class="row"><label for="url"><?= e(t('Address of the site')) ?></label><div><input class="textfield wide" type="url" id="url" name="url" placeholder="https://www.example.com" required maxlength="300">
	<span class="help"><?= e(t('Talea reads the sitemap, or follows the site’s links when there is none – at most %s pages.', Talea\Core\WebImport::MAX_PAGES)) ?></span></div></div>
<?php if ($languages !== []): ?>
<div class="row"><label for="site_language"><?= e(t('Language version')) ?></label><div><select id="site_language" name="language"><option value=""><?= e(t('the main language')) ?></option>
<?php foreach ($languages as $code): ?><option value="<?= e($code) ?>"><?= e(Talea\Core\Language::AVAILABLE[$code][0] ?? $code) ?></option><?php endforeach ?></select></div></div>
<?php endif ?>
<div class="row"><span></span><div>
	<label><input type="checkbox" name="images" value="1" checked> <?= e(t('Download images and linked documents into Media')) ?></label><br>
	<label><input type="checkbox" name="redirects" value="1" checked> <?= e(t('Redirect the old addresses to the new pages')) ?></label><br>
	<label><input type="checkbox" name="news" value="1" checked> <?= e(t('Import blog posts as news (addresses like /blog/…, or with a publication date)')) ?></label>
</div></div>
<p class="buttons"><input class="btn" type="submit" value="<?= e(t('Find the pages')) ?>"></p>
</form>
<?php endif ?>
<?php if ($webImports !== []): ?>
<ul class="list-import">
<?php foreach ($webImports as $w): ?>
	<li><a href="<?= e($module->url('web_progress', ['id' => $w['id']])) ?>"><?= e($w['web']) ?></a> – <?= e(t(['finding' => 'finding pages', 'preview' => 'ready to import', 'import' => 'import in progress', 'done' => 'content imported'][$w['phase']] ?? '–')) ?>
		<form class="inline" method="post" action="<?= e($module->url('web_delete')) ?>"><?= $csrf ?><input type="hidden" name="id" value="<?= e($w['id']) ?>"><button class="navigation" type="submit"><?= e(t('Remove from the list')) ?></button></form></li>
<?php endforeach ?>
</ul>
<?php endif ?>
</details>

<details class="panel-collapsed"<?= $reports !== [] ? ' open' : '' ?>>
<summary><h2><?= e(t('Check the move before going live')) ?></h2></summary>
<p><?= e(t('Before you point the domain to this site, check the old site against it: every old address must lead somewhere, and no page may lose its search engine description, its form or most of its images. Nothing is changed – the check only reads.')) ?></p>
<?php if ($canDownload): ?>
<form class="form" method="post" action="<?= e($module->url('report_start')) ?>">
<?= $csrf ?>
<div class="row"><label for="old_site"><?= e(t('Address of the old site')) ?></label><div><input class="textfield wide" type="url" id="old_site" name="url" placeholder="https://www.example.com" required maxlength="300"></div></div>
<p class="buttons"><input class="btn" type="submit" value="<?= e(t('Check the move')) ?>"></p>
</form>
<?php endif ?>
<?php if ($reports !== []): ?>
<ul class="list-import">
<?php foreach ($reports as $r): ?>
	<li><a href="<?= e($module->url('report', ['id' => $r['id']])) ?>"><?= e($r['web']) ?></a> – <?= e($r['phase'] === 'done' ? t('checked %s', substr((string) ($r['completed'] ?? $r['created']), 0, 16)) : t('check in progress')) ?>
		<form class="inline" method="post" action="<?= e($module->url('report_delete')) ?>"><?= $csrf ?><input type="hidden" name="id" value="<?= e($r['id']) ?>"><button class="navigation" type="submit"><?= e(t('Remove from the list')) ?></button></form></li>
<?php endforeach ?>
</ul>
<?php endif ?>
</details>


<details class="panel-collapsed"<?= $sourceFiles !== [] ? ' open' : '' ?>>
<summary><h2><?= e(t('From another system')) ?></h2></summary>
<p><?= e(t('Moving from a system with its own export: posts become news items, pages become pages, categories and tags come along, old addresses redirect to the new ones. In the next step you see what the file contains and choose what becomes what; nothing changes on the site until you confirm.')) ?></p>
<form class="form" method="post" enctype="multipart/form-data" action="<?= e($module->url('source_upload')) ?>">
<?= $csrf ?>
<div class="row"><label for="system"><?= e(t('System')) ?></label><div><select id="system" name="system">
	<option value="wordpress">WordPress</option>
<?php foreach (array_diff_key($sources, $remoteSources) as $key => $class): ?>
	<option value="<?= e($key) ?>"><?= e($class::name()) ?></option>
<?php endforeach ?>
</select><span class="help"><?php foreach (array_diff_key($sources, $remoteSources) as $class): ?><?= e($class::name() . ': ' . t($class::hint())) ?> <?php endforeach ?></span></div></div>
<div class="row"><label for="file-system"><?= e(t('Export file')) ?></label><div><input type="file" id="file-system" name="file" accept=".xml,.json,.csv,text/xml,application/xml,application/json,text/csv" required>
	<span class="help"><?= e(t('The server allows uploads of at most %s. Copy a larger file over FTP into the storage/import/sources/ folder, named system-name.extension (for example ghost-blog.json) – it will appear in the list below.', Talea\Core\Files::size($uploadLimit))) ?></span></div></div>
<p class="buttons"><input class="btn" type="submit" value="<?= e(t('Upload and show preview')) ?>"></p>
</form>
<?php foreach ($remoteSources as $key => $class): ?>
<h3><?= e(t('From %s', $class::name())) ?></h3>
<p><?= e(t($class::hint())) ?></p>
<?php if (!$canFetch): ?>
<p class="notice notice-error"><?= e(t('The PHP extension curl is missing on the server – the site’s API cannot be read without it.')) ?></p>
<?php else: ?>
<form class="form" method="post" action="<?= e($module->url('source_fetch')) ?>" autocomplete="off">
<?= $csrf ?>
<input type="hidden" name="system" value="<?= e($key) ?>">
<div class="row"><label for="adresa-<?= e($key) ?>"><?= e(t('Site address')) ?></label><div><input class="textfield wide" type="url" id="adresa-<?= e($key) ?>" name="url" placeholder="https://www.example.com" maxlength="300" required></div></div>
<div class="row"><label for="token-<?= e($key) ?>"><?= e(t('API token')) ?></label><div><input class="textfield wide" type="password" id="token-<?= e($key) ?>" name="token" maxlength="500" autocomplete="off">
	<span class="help"><?= e(t($class::tokenHint())) ?> <?= e(t('The token is used only for this fetch and is not stored anywhere.')) ?></span></div></div>
<div class="row"><span class="caption"><?= e(t('What to fetch')) ?></span><div class="options">
<?php foreach ($class::steps() as $i => $label): ?>
	<label><input type="checkbox" name="steps[]" value="<?= e($i) ?>" checked<?= array_key_first($class::steps()) === $i ? ' disabled' : '' ?>> <?= e(t($label)) ?></label>
<?php endforeach ?>
</div></div>
<p class="buttons"><input class="btn" type="submit" value="<?= e(t('Fetch and show preview')) ?>"></p>
</form>
<?php endif ?>
<?php endforeach ?>
<?php if ($sourceFiles !== []): ?>
<div class="tab-wrap">
<table class="listing">
<thead><tr><th scope="col"><?= e(t('File')) ?></th><th scope="col"><?= e(t('System')) ?></th><th scope="col"><?= e(t('Size')) ?></th><th scope="col"><?= e(t('Uploaded')) ?></th><th scope="col"><?= e(t('Status')) ?></th><th scope="col"><?= e(t('Actions')) ?></th></tr></thead>
<tbody>
<?php foreach ($sourceFiles as $s): $state = $s['status']; ?>
<tr>
	<td><?= e($s['file']) ?></td>
	<td><?= e($sources[$s['source']]::name()) ?></td>
	<td class="number"><?= e(Talea\Core\Files::size($s['size'])) ?></td>
	<td class="number"><?= e(format_date(date('Y-m-d H:i:s', $s['time']), true)) ?></td>
	<td><?= $state === null ? '–' : e(t($phase[$state['phase']] ?? '–')) . ($state['phase'] === 'import' ? ' (' . (int) $state['position'] . ' / ' . (int) $state['total'] . ')' : '') ?></td>
	<td class="actions">
<?php if ($state !== null): ?>
		<a href="<?= e($module->url($state['phase'] === 'preview' ? 'source_preview' : 'source_progress', ['file' => $s['file']])) ?>"><?= e(t(in_array($state['phase'], ['done', 'images_done'], true) ? 'Result' : 'Continue')) ?></a>
<?php endif ?>
		<form class="inline" method="post" action="<?= e($module->url('source_select')) ?>"><?= $csrf ?><input type="hidden" name="file" value="<?= e($s['file']) ?>"><button class="navigation" type="submit"><?= e(t($state === null ? 'Show preview' : 'Read again')) ?></button></form>
		<form class="inline" method="post" action="<?= e($module->url('source_delete')) ?>" data-confirm="<?= e(t('Delete the file %s? Content that has already been imported stays on the site.', $s['file'])) ?>"><?= $csrf ?><input type="hidden" name="file" value="<?= e($s['file']) ?>"><button class="navigation danger" type="submit"><?= e(t('Delete')) ?></button></form>
	</td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
<p class="small-text"><?= e(t('You can import the same file repeatedly – whatever has already been imported is skipped. Delete the file when the import is finished; it contains e-mail addresses of authors from the old site.')) ?></p>
<?php endif ?>
</details>


