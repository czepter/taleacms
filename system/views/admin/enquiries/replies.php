<?php
/**
 * Saved replies for enquiries (#364): one list per language version, at most 30 each. Written by administrators and editors, used by
 * everyone with Enquiries; {name}, {topic} and {company} are filled in when a reply is used.
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Enquiries $module
 * @var string $csrf
 * @var string $language the language version shown ('' = the default language)
 * @var list<string> $languages
 * @var list<array<string, mixed>> $replies
 * @var bool $canWrite
 * @var int $max
 */
$name = fn (string $code): string => $code === '' ? (Talea\Core\Language::AVAILABLE[Talea\Core\Language::defaults($app->settings())][0] ?? t('Default language')) : (Talea\Core\Language::AVAILABLE[$code][0] ?? $code);
?>
<p class="navigation-row"><a class="navigation" href="<?= e($module->url()) ?>">← <?= e(t('All enquiries')) ?></a></p>
<p><?= e(t('Short answers you use again and again. Open an enquiry, choose one and it is put into the drafted reply, with the customer’s name, the topic and your company name filled in. Talea never sends it: you read it and reply by e-mail.')) ?></p>
<p class="help"><?= e(t('Write {name} for the customer’s name, {topic} for what the form was about and {company} for your company name.')) ?></p>
<?php if (count($languages) > 1): ?>
<p class="small-text navigation-row"><?= e(t('Language version:')) ?>
<?php foreach ($languages as $code): ?>
	<a class="navigation<?= $code === $language ? ' active' : '' ?>" href="<?= e($module->url('replies', array_filter(['language' => $code]))) ?>"<?= $code === $language ? ' aria-current="true"' : '' ?>><?= e($name($code)) ?></a>
<?php endforeach ?>
</p>
<?php endif ?>
<?php if (!$canWrite): ?>
<p class="notice notice-info"><?= e(t('Only administrators and editors can change the saved replies.')) ?></p>
<?php endif ?>
<?php foreach ($replies as $reply): ?>
<form class="form saved-reply" method="post" action="<?= e($module->url('reply_save')) ?>"><?= $csrf ?>
	<input type="hidden" name="language" value="<?= e($language) ?>"><input type="hidden" name="reply" value="<?= e($reply['public_id']) ?>">
	<div class="row"><label for="reply-name-<?= e($reply['public_id']) ?>"><?= e(t('Name')) ?></label><div><input class="textfield" id="reply-name-<?= e($reply['public_id']) ?>" name="name" value="<?= e($reply['name']) ?>" maxlength="120" required<?= $canWrite ? '' : ' readonly' ?>></div></div>
	<div class="row"><label for="reply-body-<?= e($reply['public_id']) ?>"><?= e(t('Text')) ?></label><div><textarea class="textbox" id="reply-body-<?= e($reply['public_id']) ?>" name="body" rows="5" maxlength="5000" required<?= $canWrite ? '' : ' readonly' ?>><?= e($reply['body']) ?></textarea></div></div>
<?php if ($canWrite): ?>
	<div class="row"><span></span><div><button class="btn" type="submit"><?= e(t('Save')) ?></button>
		<button class="btn danger" type="submit" formaction="<?= e($module->url('reply_delete')) ?>" formnovalidate data-confirm="<?= e(t('Delete this saved reply?')) ?>"><?= e(t('Delete')) ?></button></div></div>
<?php endif ?>
</form>
<?php endforeach ?>
<?php if ($replies === []): ?>
<p><?= e(t('No saved replies for this language version yet.')) ?></p>
<?php endif ?>
<?php if ($canWrite && count($replies) < $max): ?>
<h2><?= e(t('New saved reply')) ?></h2>
<form class="form saved-reply" method="post" action="<?= e($module->url('reply_save')) ?>"><?= $csrf ?>
	<input type="hidden" name="language" value="<?= e($language) ?>">
	<div class="row"><label for="reply-name-new"><?= e(t('Name')) ?></label><div><input class="textfield" id="reply-name-new" name="name" maxlength="120" required></div></div>
	<div class="row"><label for="reply-body-new"><?= e(t('Text')) ?></label><div><textarea class="textbox" id="reply-body-new" name="body" rows="5" maxlength="5000" required></textarea></div></div>
	<div class="row"><span></span><div><button class="btn" type="submit"><?= e(t('Add')) ?></button> <span class="help"><?= e(t('%d of %d', count($replies), $max)) ?></span></div></div>
</form>
<?php elseif ($canWrite): ?>
<p class="help"><?= e(t('There can be %d saved replies for each language version.', $max)) ?></p>
<?php endif ?>
