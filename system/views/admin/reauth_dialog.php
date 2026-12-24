<?php
/**
 * The confirmation of a protected change, asked for when the form is sent and only then: a modal with the current password (or the passkey,
 * or a backup code), inside the form it belongs to. image/admin-forms.js opens it on submit when one of the watched fields was changed, the
 * password is still empty and the proof of this session has run out (data-fresh = the seconds it still counts); the submit button that was
 * pressed is kept, and nothing the person chose (a file included) is lost, because nothing is sent before they confirm. Without a watched
 * field list it opens on every submit that needs the proof.
 *
 * The server decides alone (Auth::requireFresh); the dialog is only the way to give it the proof. When the server refused for want of one,
 * the page that shows the form again has the dialog open with the reason beside the field (Auth::refusalFor), the values that were refused
 * still in their fields (listed in $unsaved, so the next save asks again) and nothing else lost. Without JavaScript the dialog stays closed,
 * so the same field sits in <noscript> after it: the person types the password there and the one send carries it.
 *
 * @var Talea\Core\App $app
 * @var string $id  prefix of the html ids – unique on the page, one dialog per form
 * @var list<string>|null $watch  the field names whose change needs the proof (empty = every submit; none given = only $rules decide)
 * @var string $title
 * @var string $text  what the confirmation is for (already translated)
 * @var string|null $button  the text of the button that confirms (already translated; default "Save")
 * @var string|null $error  why the last attempt was refused (the untranslated reason); by default what Auth::refusalFor remembers for this dialog
 * @var list<string>|null $unsaved  the watched fields whose values were refused and stand in the form unsaved: the next save asks again
 * @var string|null $action  the action of the form this dialog belongs to, when a form has buttons for other actions (see Auth::refusalFor)
 * @var string|null $submitter  a CSS selector: only the buttons that match it ask (a form with other buttons, such as a download)
 * @var array<string, string>|null $rules  further rules of when to ask, as data attributes of the dialog (image/admin-forms.js)
 * @var array{name: string, allowed: list<string>}|null $carry  a form whose buttons name what they act on (the file of a restore): when the dialog comes back
 *     open after a refusal, the button that confirms names the file that was refused – only if it is one of $allowed – and the dialog
 *     says which; a file that cannot be carried on safely brings no open dialog, only the message of the refusal
 */
$fresh = $app->auth()->freshSeconds();
// why the last attempt was refused: the reason that came with the call (a form shown again in the same request) or the one the server
// remembered for this dialog (the page that follows a refusal). A wrong password reads the same everywhere in the dialog: short, at the field.
$remembered = $app->auth()->refusalFor($id, $action ?? ''); // always asked, so that what the server remembered is used up here even when the page brings the reason itself
$reason = ($error ?? null) ?? $remembered ?? '';
$error = $reason === '' ? null : ($reason === 'The current password is not correct.' ? t('The password is not correct.') : t($reason));
$carried = null;
if ($error !== null && !empty($carry)) {
    $item = $app->auth()->refusalItem();
    if (in_array($item, $carry['allowed'], true)) {
        $carried = $item;
    } else {
        $error = null; // which file it was cannot be told for sure: no open dialog, the next click on the button asks again
    }
}
$attributes = isset($watch) ? ['data-reauth' => implode(' ', $watch)] : []; // no list at all: only the rules below decide
if (!empty($unsaved)) {
    $attributes['data-reauth-unsaved'] = implode(' ', $unsaved);
}
if (!empty($submitter)) {
    $attributes['data-reauth-submitter'] = $submitter;
}
foreach ($rules ?? [] as $name => $value) {
    $attributes[$name] = $value;
}
if ($fresh > 0) {
    $attributes['data-fresh'] = (string) $fresh;
}
?>
<dialog class="confirmation reauth" id="<?= e($id) ?>-dialog"<?php foreach ($attributes as $name => $value): ?> <?= e($name) ?>="<?= e($value) ?>"<?php endforeach ?><?= $error !== null ? ' open' : '' ?> aria-labelledby="<?= e($id) ?>-title" aria-describedby="<?= e($id) ?>-text">
	<input type="hidden" name="reauth_dialog" value="<?= e($id) ?>">
	<h2 id="<?= e($id) ?>-title"><?= e($title) ?></h2>
	<p class="reauth-text" id="<?= e($id) ?>-text"><?= e($text) ?></p>
<?php if ($carried !== null): ?>
	<p class="reauth-detail"><code><?= e($carried) ?></code></p>
<?php endif ?>
	<?= $app->view->render('admin/fresh_proof', ['app' => $app, 'id' => $id, 'error' => $error]) ?>
	<div><button class="btn" type="submit"<?= $carried !== null ? ' name="' . e($carry['name']) . '" value="' . e($carried) . '"' : '' ?>><?= e($button ?? t('Save')) ?></button> <button class="navigation" type="button" commandfor="<?= e($id) ?>-dialog" command="close"><?= e(t('Cancel')) ?></button></div>
</dialog>
<?php if ($error === null): ?>
<noscript><?= $app->view->render('admin/fresh_proof', ['app' => $app, 'id' => $id . '-plain', 'error' => null]) ?></noscript>
<?php endif ?>
