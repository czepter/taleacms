<?php
/**
 * The form of the Restore buttons of the Backups tab (views/admin/settings/backups.php): a form of its own, after the settings form, so that its
 * dialog confirms a restore and nothing else and the settings dialog cannot send one (TALEA-148). The buttons name it with form="restore-form" and
 * bring their file (name/value) and their question (data-confirm); the server decides alone (Settings::actionRestoreBackup, Auth::requireFresh).
 *
 * @var Talea\Admin\Modules\Settings $module
 * @var Talea\Core\App $app
 * @var string $csrf
 * @var list<array{file: string, size: int, time: int}> $backups
 */
?>
<form class="form" id="restore-form" method="post" action="<?= e($module->url('restore_backup')) ?>"><?= $csrf ?>
<?= $app->view->render('admin/reauth_dialog', ['app' => $app, 'id' => 'restore-proof', 'watch' => [], 'title' => t('Confirm the action'), 'text' => t('This action is especially protected.'), 'button' => t('Restore'), 'carry' => ['name' => 'file', 'allowed' => array_column($backups, 'file')]]) ?>
</form>
