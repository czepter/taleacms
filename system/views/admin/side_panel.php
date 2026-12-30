<?php
/**
 * Shared right-hand side panel for admin list views (Pages, Enquiries, TALEA-205).
 *
 * Renders an accessible dialog drawer docked on the right on desktop and full-screen on
 * mobile (<= 760px). Works with server-rendered open state (progressive enhancement) and
 * dynamically via image/side-panel.js (window.TaleaSidePanel).
 *
 * Consumer HTML hooks recognised by image/side-panel.js:
 * - data-side-panel-focus: optional initial focus target inside the panel (defaults to title)
 * - data-track-dirty: on a <form> to track unsaved changes and confirm before closing
 * - data-requires-online: on buttons that must be disabled while the browser is offline
 *
 * @var string $id            unique panel id (default: 'side-panel')
 * @var string $heading       initial title text
 * @var string $sub           optional subtitle / status line under the title
 * @var string $subClass      optional CSS class(es) on the subtitle element
 * @var string $body          initial raw HTML of the scrollable body
 * @var string $footStart     initial raw HTML for the left footer slot
 * @var string $footEnd       initial raw HTML for the right footer slot
 * @var bool $open            whether the panel starts open
 * @var string $closeUrl      optional non-JS fallback URL for the close control
 * @var string $closeLabel    accessible label for the close control
 * @var string $offlineText   notice shown when the browser is offline
 * @var string $class         optional extra CSS class(es) on the panel element
 * @var array<string, string> $attrs optional extra HTML attributes on the panel element
 */
$id ??= 'side-panel';
$heading ??= '';
$sub ??= '';
$subClass ??= '';
$body ??= '';
$footStart ??= '';
$footEnd ??= '';
$open ??= false;
$closeUrl ??= '';
$closeLabel ??= t('Close');
$offlineText ??= t('You are offline. Saving is disabled until the connection returns.');
$class ??= '';
$attrs ??= [];

$extraAttrs = '';
foreach ($attrs as $attrName => $attrValue) {
    if (preg_match('/^[a-z][a-z0-9-]*$/i', (string) $attrName) === 1) {
        $extraAttrs .= ' ' . $attrName . '="' . e((string) $attrValue) . '"';
    }
}
$hasFooter = trim($footStart) !== '' || trim($footEnd) !== '';
?>
<div class="side-panel-scrim" data-side-panel-scrim="<?= e($id) ?>"<?= $open ? '' : ' hidden' ?>></div>
<aside id="<?= e($id) ?>" class="side-panel<?= $class !== '' ? ' ' . e($class) : '' ?>" role="dialog" aria-labelledby="<?= e($id) ?>-title" aria-modal="false" data-side-panel<?= $open ? ' data-open="true"' : ' hidden' ?><?= $extraAttrs ?>>
	<div class="visually-hidden" role="status" aria-live="polite" aria-atomic="true" data-side-panel-live></div>
	<header class="side-panel-head">
		<div class="side-panel-head-text">
			<h2 id="<?= e($id) ?>-title" class="side-panel-title" tabindex="-1" data-side-panel-title><?= e($heading) ?></h2>
			<p class="side-panel-sub<?= $subClass !== '' ? ' ' . e($subClass) : '' ?>" data-side-panel-sub<?= $sub === '' ? ' hidden' : '' ?>><?= e($sub) ?></p>
		</div>
<?php if ($closeUrl !== ''): ?>
		<a class="side-panel-close" href="<?= e($closeUrl) ?>" data-side-panel-close aria-label="<?= e($closeLabel) ?>" title="<?= e($closeLabel) ?>"><svg class="icon" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg></a>
<?php else: ?>
		<button class="side-panel-close" type="button" data-side-panel-close aria-label="<?= e($closeLabel) ?>" title="<?= e($closeLabel) ?>"><svg class="icon" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg></button>
<?php endif ?>
	</header>
	<div class="side-panel-banners">
		<p class="side-panel-banner side-panel-banner-offline" role="status" data-side-panel-offline hidden><?= e($offlineText) ?></p>
		<div class="side-panel-banner side-panel-banner-error" role="alert" data-side-panel-alert hidden></div>
	</div>
	<div class="side-panel-body" data-side-panel-body><?= $body ?></div>
	<footer class="side-panel-foot" data-side-panel-foot<?= $hasFooter ? '' : ' hidden' ?>>
		<div class="side-panel-foot-start" data-side-panel-foot-start><?= $footStart ?></div>
		<div class="side-panel-foot-end" data-side-panel-foot-end><?= $footEnd ?></div>
	</footer>
</aside>
