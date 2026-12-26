<?php
/**
 * The forms of the Restore, Download and media backup buttons of the Backups tab (views/admin/settings/backups.php): forms of their own, after the
 * settings form, so that each dialog confirms its action and nothing else and the settings dialog cannot send one (TALEA-148). The buttons name
 * them with form="restore-form" / form="download-form" / form="media-download-form" and bring their file (name/value), a restore its question
 * (data-confirm); the server decides alone (Settings::actionRestoreBackup, actionDownloadBackup, actionMediaBackup, Auth::requireFresh). The
 * answer to a download is the file: the page stays.
 *
 * @var Talea\Admin\Modules\Settings $module
 * @var Talea\Core\App $app
 * @var string $csrf
 * @var list<array{file: string, size: int, time: int}> $backups
 */
?>
<?php if ($backups !== []): ?>
<form class="form" id="restore-form" method="post" action="<?= e($module->url('restore_backup')) ?>"><?= $csrf ?>
<?= $app->view->render('admin/reauth_dialog', ['app' => $app, 'id' => 'restore-proof', 'watch' => [], 'title' => t('Confirm the action'), 'text' => t('This action is especially protected.'), 'button' => t('Restore'), 'carry' => ['name' => 'file', 'allowed' => array_column($backups, 'file')]]) ?>
</form>
<form class="form" id="download-form" method="post" action="<?= e($module->url('download_backup')) ?>"><?= $csrf ?>
<?= $app->view->render('admin/reauth_dialog', ['app' => $app, 'id' => 'download-proof', 'watch' => [], 'rules' => ['data-reauth-download' => ''], 'title' => t('Confirm the action'), 'text' => t('This action is especially protected.'), 'button' => t('Download'), 'carry' => ['name' => 'file', 'allowed' => array_column($backups, 'file')]]) ?>
</form>
<?php endif ?>
<form class="form" id="media-download-form" method="post" action="<?= e($module->url('media_backup')) ?>"><?= $csrf ?>
<?= $app->view->render('admin/reauth_dialog', ['app' => $app, 'id' => 'media-download-proof', 'watch' => [], 'rules' => ['data-reauth-download' => ''], 'title' => t('Confirm the action'), 'text' => t('This action is especially protected.'), 'button' => t('Download')]) ?>
</form>
