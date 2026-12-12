<?php

use Talea\Builder\PageTexts;

/**
 * Change the texts (Builder\PageTexts): the texts of the builder's draft in one form, by the sections of the page. Made for a
 * phone and works without JavaScript; a formatted text needs the small editor (image/editor.js), without it the field stays
 * hidden (image/admin.css) and goes back unchanged, so nobody is shown HTML.
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Pages $module
 * @var string $csrf
 * @var string $id     the public id of the page
 * @var string $title  the name of the page
 * @var list<array{number: int, name: string, fields: list<array<string, mixed>>}> $sections  PageTexts::sections, each field with its mark
 * @var bool $all  false = the page has more texts than one form takes
 * @var string $version  the version of the draft the form is based on
 * @var array<string, string> $errors  key of the field => what is wrong
 * @var bool $conflict  someone changed the draft meanwhile, nothing was saved
 * @var array<string, string> $now  after a conflict: what the other person wrote into a text edited here too
 * @var list<string> $lost  after a conflict: typed texts whose place is no longer on the page
 * @var bool $changed  the form holds texts that are not saved
 * @var bool $waiting  the draft has changes that are not on the site
 * @var bool $canPublish
 * @var string $preview  the saved draft; the page on the site when nothing waits for publishing
 * @var string $dir  dir="rtl" for a right-to-left page
 * @var list<array{id: string, name: string}> $versions  the language versions of this page built in the builder
 */
$marks = [];
$tokens = false;
foreach ($sections as $section) {
    foreach ($section['fields'] as $f) {
        if ($f['kind'] !== 'locked') {
            $marks[$f['key']] = $f['mark'];
            $tokens = $tokens || str_contains($f['value'], '{{');
        }
    }
}
?>
<p class="navigation-row"><a class="navigation" href="<?= e($module->url()) ?>"><?= e(t('Back to overview')) ?></a>
	<a class="navigation" href="<?= e($module->url('website', ['id' => $id, 'tab' => 'page'])) ?>"><?= e(t('Page settings')) ?></a>
	<a class="navigation" href="<?= e($preview) ?>" target="_blank" rel="noopener"><?= e(t(str_contains($preview, 'build=draft') ? 'Preview of the saved draft' : 'View on site')) ?></a></p>
<?php if (count($versions) > 1): ?>
<nav class="tabs" aria-label="<?= e(t('Language')) ?>">
<?php foreach ($versions as $v): ?>
	<a href="<?= e($module->url('texts', ['id' => $v['id']])) ?>"<?= $v['id'] === $id ? ' class="active" aria-current="page"' : '' ?>><?= e($v['name']) ?></a>
<?php endforeach ?>
</nav>
<?php endif ?>
<?php if ($conflict): ?>
<div class="notice notice-error" role="alert"><p><?= e(t('Someone else has edited this page in the meantime (or you opened it in another window).')) ?> <?= e(t('Nothing was saved yet. Your texts are still in the form, the others are up to date – check them and save again.')) ?></p>
<?php if ($lost !== []): ?>
	<p><?= e(t('These texts of yours no longer have a place on the page – copy them if you need them:')) ?></p>
<?php foreach ($lost as $text): ?>
	<blockquote class="page-texts-now"<?= $dir ?>><?= nl2br(e($text), false) ?></blockquote>
<?php endforeach ?>
<?php endif ?></div>
<?php elseif ($errors !== []): ?>
<p class="notice notice-error" role="alert"><a href="#text-<?= e(str_replace('.', '-', (string) array_key_first($errors))) ?>-field"><?= e(t('Nothing was saved yet – correct the marked texts.')) ?></a></p>
<?php endif ?>
<?php if ($waiting): ?>
<p class="notice notice-warning"><?= e(t('The page has changes that are not on the site yet.')) ?><?= $canPublish ? ' ' . e(t('Publishing puts all of them on the site, not only the texts you change here.')) : '' ?></p>
<?php endif ?>
<p class="page-texts-intro"><strong><?= bdi($title) ?></strong><br><?= e(t('Pictures, the links of buttons, forms, components, collection lists and the layout are changed in the builder on a computer.')) ?><?= $tokens ? ' ' . e(t('The site fills in what is in double curly brackets – leave {{…}} as it is.')) : '' ?></p>
<?php if ($sections === []): ?>
<p><?= e(t('This page has no texts to change here.')) ?></p>
<?php else: ?>
<form class="form page-texts" method="post" action="<?= e($module->url('texts', ['id' => $id])) ?>"<?= $changed ? ' data-unsaved-changed' : '' ?>>
<?= $csrf ?><input type="hidden" name="version" value="<?= e($version) ?>"><input type="hidden" name="seen" value="<?= e((string) json_encode($marks)) ?>"><input type="hidden" name="title" value="<?= e($title) ?>">
<noscript><p class="notice"><?= e(t('Texts with formatting (bold, links, lists) need JavaScript; they stay as they are.')) ?></p></noscript>
<?php foreach ($sections as $s => $section): ?>
<section aria-labelledby="page-texts-<?= $s ?>">
<h2 id="page-texts-<?= $s ?>"><span class="page-texts-number"><?= e(t('Section %d', $section['number'])) ?></span> <?= bdi(mb_strimwidth($section['name'], 0, 80, '…')) ?></h2>
<?php foreach ($section['fields'] as $f):
    $field = 'text-' . str_replace('.', '-', $f['key']);
    [$name, $hint] = PageTexts::label($f['label'] !== '' ? t($f['label']) : '');
    $label = t($f['element']) . ($f['item'] > 0 ? ' ' . $f['item'] : '') . ($name !== '' ? ' – ' . $name : '');
    $hint = $f['optional'] ? t('Saved empty, this text is no longer offered here; it can be added again in the builder on a computer.') : $hint;
    $notes = ($hint !== '' ? ' ' . $field . '-hint' : '') . (isset($errors[$f['key']]) ? ' ' . $field . '-error' : '') . (isset($now[$f['key']]) ? ' ' . $field . '-now' : '');
    $attributes = ' id="' . e($field) . '" name="texts[' . e($f['key']) . ']"' . ($notes !== '' ? ' aria-describedby="' . e(trim($notes)) . '"' : '') . (isset($errors[$f['key']]) ? ' aria-invalid="true"' : '') . $dir;
?>
<?php if ($f['kind'] === 'locked'): ?>
<div class="page-texts-field"><p class="page-texts-label"><?= e($label) ?></p>
	<p class="page-texts-elsewhere"<?= $dir ?>><?= e($f['value']) ?>…</p><span class="help"><?= e(t('This text has a table, a picture or other content that is changed in the builder on a computer.')) ?></span></div>
<?php else: ?>
<div class="page-texts-field<?= $f['kind'] === 'rich' ? ' page-texts-rich' : '' ?>"<?= isset($errors[$f['key']]) ? ' id="' . e($field) . '-field"' : '' /* a formatted field itself is hidden behind its editor */ ?>><label for="<?= e($field) ?>"><?= e($label) ?></label>
<?php if ($f['kind'] === 'rich'): ?>
	<textarea class="textbox" data-editor="<?= $f['type'] === 'html' ? 'texts' : 'line' ?>"<?= $attributes ?>><?= e($f['value']) ?></textarea>
<?php elseif ($f['type'] === 'text'): ?>
	<input class="textfield wide" type="text"<?= $f['optional'] ? ' placeholder=" "' : '' ?> maxlength="<?= (int) $f['max'] ?>" value="<?= e($f['value']) ?>"<?= $attributes ?>>
<?php else: ?>
	<textarea class="textbox" rows="<?= $f['type'] === 'inline_text' ? 2 : 4 ?>"<?= $f['type'] === 'html' ? '' : ' maxlength="' . (int) $f['max'] . '"' ?><?= $attributes ?>><?= e($f['value']) ?></textarea>
<?php endif ?>
<?php if ($hint !== ''): ?>
	<span class="help<?= $f['optional'] ? ' page-texts-empty' : '' ?>" id="<?= e($field) ?>-hint"><?= e($hint) ?></span>
<?php endif ?>
<?php if (isset($errors[$f['key']])): ?>
	<span class="error-field" id="<?= e($field) ?>-error" role="alert"><?= e($errors[$f['key']]) ?></span>
<?php endif ?>
<?php if (isset($now[$f['key']])): ?>
	<div class="page-texts-now" id="<?= e($field) ?>-now"><strong><?= e(t('Someone changed this text too. It now reads:')) ?></strong> <span<?= $dir ?>><?= nl2br(e($now[$f['key']]), false) ?></span></div>
<?php endif ?>
</div>
<?php endif ?>
<?php endforeach ?>
</section>
<?php endforeach ?>
<?php if (!$all): ?>
<p class="notice"><?= e(t('The page has more texts than fit here – change the rest in the builder on a computer.')) ?></p>
<?php endif ?>
<div class="page-texts-save">
	<button class="btn" type="submit"><?= e(t('Save draft')) ?></button>
<?php if ($canPublish): ?>
	<button class="navigation" type="submit" name="publish" value="1"><?= e(t('Save and publish')) ?></button>
<?php if ($waiting): ?>
	<span class="help"><?= e(t('Publishes the other unpublished changes too.')) ?></span>
<?php endif ?>
<?php endif ?>
</div>
</form>
<?php endif ?>
