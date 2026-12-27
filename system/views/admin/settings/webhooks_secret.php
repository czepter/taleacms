<?php
/**
 * The form of the button that creates a new webhook secret (views/admin/settings/webhooks.php): a form of its own, after the settings form, with
 * its own dialog, so that the settings dialog cannot send it and it cannot save settings (TALEA-148). The server decides alone
 * (Settings::actionNewWebhookSecret, Auth::requireFresh).
 *
 * @var Talea\Admin\Modules\Settings $module
 * @var Talea\Core\App $app
 * @var string $csrf
 */
?>
<form class="form" id="webhook-secret-form" method="post" action="<?= e($module->url('new_webhook_secret')) ?>"><?= $csrf ?>
<?= $app->view->render('admin/reauth_dialog', ['app' => $app, 'id' => 'webhook-secret-proof', 'watch' => [], 'title' => t('Confirm the action'), 'text' => t('This action is especially protected.'), 'button' => t('Create a new secret')]) ?>
</form>
