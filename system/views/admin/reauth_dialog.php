<?php
/**
 * The confirmation of a sensitive change, asked for when the form is sent and only then: a modal with the current password (or the passkey,
 * or a backup code), inside the form it belongs to. image/admin.js opens it on submit when one of the watched fields was changed, the password
 * is still empty and the proof of this session has run out (data-fresh = the seconds it still counts); the submit button that was pressed is
 * kept. Without a watched field list it opens on every submit that needs the proof.
 *
 * @var Talea\Core\App $app
 * @var string $id  prefix of the html ids
 * @var list<string> $watch  the field names whose change needs the proof (empty = every submit)
 * @var string $title
 * @var string $text  what the confirmation is for (already translated)
 * @var string|null $error  why the last attempt was refused (already translated)
 */
$fresh = $app->auth()->freshSeconds();
?>
<dialog class="confirmation reauth" id="<?= e($id) ?>-dialog" data-reauth="<?= e(implode(' ', $watch)) ?>"<?= !empty($error) ? ' open' : '' ?><?= $fresh > 0 ? ' data-fresh="' . $fresh . '"' : '' ?> aria-labelledby="<?= e($id) ?>-title" aria-describedby="<?= e($id) ?>-text">
	<h2 id="<?= e($id) ?>-title"><?= e($title) ?></h2>
	<p class="reauth-text" id="<?= e($id) ?>-text"><?= e($text) ?></p>
	<?= $app->view->render('admin/fresh_proof', ['app' => $app, 'id' => $id, 'error' => $error ?? null]) ?>
	<div><button class="btn" type="submit"><?= e(t('Save')) ?></button> <button class="navigation" type="button" commandfor="<?= e($id) ?>-dialog" command="close"><?= e(t('Cancel')) ?></button></div>
</dialog>
