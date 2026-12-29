<?php
/**
 * Home, the admin entry screen (TALEA-206): shows a single "Up next" card, followed only
 * by remaining open items and what is new for the signed-in user, beside the website card.
 *
 * @var Talea\Core\App $app
 * @var array<string, class-string<Talea\Admin\Module>> $modules
 * @var array<string, mixed> $dashboard view model from Talea\Admin\Dashboard::load()
 */
$d = $dashboard;
$site = $d['site'];
$upNext = $d['up_next'];
$guideUrl = Talea\Admin\Guide::forScreen('', '', '', Talea\Core\Language::code());
$renderError = static function (string $reloadUrl): string {
    return '<div class="home-error" role="alert">'
        . '<div class="home-error-body">'
        . '<h2>' . e(t("That didn't work")) . '</h2>'
        . '<p>' . e(t('Your website is not affected. Please try again.')) . '</p>'
        . '</div>'
        . '<a class="btn home-error-action" href="' . e($reloadUrl) . '">' . e(t('Reload')) . '</a>'
        . '</div>';
};
$reloadUrl = $app->url('admin.php');
?>
<div class="home">
	<header class="home-header">
		<h1>
			<span><?= e($d['headline_status']) ?></span>
<?php if ($d['headline_detail'] !== ''): ?>
			<span><?= e($d['headline_detail']) ?></span>
<?php endif ?>
		</h1>
<?php if ($guideUrl !== null): ?>
		<a class="navigation home-guide" href="<?= e($guideUrl) ?>" target="_blank" rel="noopener"><svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H20v15H6.5A2.5 2.5 0 0 0 4 20.5zM4 20.5A2.5 2.5 0 0 0 6.5 23H20v-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/></svg><span><?= e(t('How to use this')) ?></span><span class="visually-hidden"> – <?= e(t('guide, opens in a new tab')) ?></span></a>
<?php endif ?>
	</header>

	<div class="home-grid">
		<div class="home-main">
<?php if ($d['errors']['tasks']): ?>
			<?= $renderError($reloadUrl) ?>
<?php elseif ($upNext !== null): ?>
			<section class="home-next" aria-labelledby="home-next-heading" data-task="<?= e($upNext['key']) ?>">
				<div class="home-next-body">
					<p class="home-next-label"><?= e(t('Up next')) ?></p>
					<h2 id="home-next-heading"><?= e($upNext['title']) ?></h2>
					<p class="home-next-desc"><?= e($upNext['description']) ?></p>
				</div>
				<a class="btn home-next-action" href="<?= e($upNext['url']) ?>"><?= e($upNext['action']) ?></a>
			</section>
<?php if ($d['open_items'] !== []): ?>
			<section class="home-open home-desktop-only" aria-label="<?= e(t('Still open')) ?>">
				<ul class="home-list">
<?php foreach ($d['open_items'] as $item): ?>
					<li class="home-row" data-task="<?= e($item['key']) ?>">
						<div class="home-row-body">
							<strong class="home-row-title"><?= e($item['title']) ?></strong>
							<span class="home-row-desc"><?= e($item['description']) ?></span>
						</div>
						<a class="navigation home-row-action" href="<?= e($item['url']) ?>"><?= e($item['action']) ?></a>
					</li>
<?php endforeach ?>
				</ul>
			</section>
<?php endif ?>
<?php endif ?>

			<section class="home-activity home-desktop-only" aria-labelledby="home-activity-heading" data-home-activity>
				<h2 id="home-activity-heading"><?= e(t('New for you')) ?></h2>
<?php if ($d['errors']['activity']): ?>
				<?= $renderError($reloadUrl) ?>
<?php else: ?>
<?php if ($d['activity'] !== []): ?>
				<ul class="home-list">
<?php foreach ($d['activity'] as $item): ?>
					<li class="home-row" data-kind="<?= e($item['kind']) ?>">
						<div class="home-row-body">
							<strong class="home-row-title"><?= e($item['title']) ?></strong>
							<span class="home-row-desc"><?= $item['kind'] === 'news_published' ? bdi($item['description']) : e($item['description']) ?></span>
						</div>
						<a class="navigation home-row-action" href="<?= e($item['url']) ?>"><?= e($item['action']) ?></a>
					</li>
<?php endforeach ?>
<?php if ($d['write_news'] !== null): $wn = $d['write_news']; ?>
					<li class="home-row" data-kind="write_news">
						<div class="home-row-body">
							<strong class="home-row-title"><?= e($wn['title']) ?></strong>
							<span class="home-row-desc"><?= e($wn['description']) ?></span>
						</div>
						<a class="navigation home-row-action" href="<?= e($wn['url']) ?>"><?= e($wn['action']) ?></a>
					</li>
<?php endif ?>
				</ul>
<?php else: ?>
				<p class="home-empty-note"><?= e(t('Nothing new yet. Enquiries and published updates appear here.')) ?></p>
<?php if ($d['write_news'] !== null): $wn = $d['write_news']; ?>
				<ul class="home-list">
					<li class="home-row" data-kind="write_news">
						<div class="home-row-body">
							<strong class="home-row-title"><?= e($wn['title']) ?></strong>
							<span class="home-row-desc"><?= e($wn['description']) ?></span>
						</div>
						<a class="navigation home-row-action" href="<?= e($wn['url']) ?>"><?= e($wn['action']) ?></a>
					</li>
				</ul>
<?php endif ?>
<?php endif ?>
<?php endif ?>
			</section>

			<div class="home-mobile-only">
<?php if ($d['mobile_items'] !== [] || $d['write_news'] !== null): ?>
<?php if ($d['is_empty'] && !$d['errors']['activity'] && $d['activity'] === []): ?>
				<p class="home-empty-note"><?= e(t('Nothing new yet. Enquiries and published updates appear here.')) ?></p>
<?php endif ?>
				<ul class="home-mobile-list" aria-label="<?= e(t('More items')) ?>">
<?php foreach ($d['mobile_items'] as $item): ?>
					<li>
						<a class="home-mobile-row" href="<?= e($item['url']) ?>">
							<span class="home-mobile-row-body">
								<strong class="home-mobile-row-title"><?= e($item['short_title']) ?></strong>
								<span class="home-mobile-row-meta"><?= ($item['kind'] ?? '') === 'news_published' ? bdi($item['short_meta']) : e($item['short_meta']) ?></span>
							</span>
							<svg class="home-mobile-chevron" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
						</a>
					</li>
<?php endforeach ?>
<?php if ($d['write_news'] !== null): $wn = $d['write_news']; ?>
					<li>
						<a class="home-mobile-row" href="<?= e($wn['url']) ?>">
							<span class="home-mobile-row-body">
								<strong class="home-mobile-row-title"><?= e($wn['short_title']) ?></strong>
								<span class="home-mobile-row-meta"><?= e($wn['short_meta']) ?></span>
							</span>
							<svg class="home-mobile-chevron" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
						</a>
					</li>
<?php endif ?>
				</ul>
<?php elseif ($d['is_empty'] && !$d['errors']['activity']): ?>
				<p class="home-empty-note"><?= e(t('Nothing new yet. Enquiries and published updates appear here.')) ?></p>
<?php endif ?>
<?php if ($d['errors']['activity'] && !$d['errors']['tasks']): ?>
				<?= $renderError($reloadUrl) ?>
<?php endif ?>
				<a class="navigation home-mobile-site" href="<?= e($site['view_url']) ?>" target="_blank" rel="noopener"><?= e(t('View site')) ?></a>
			</div>
		</div>

		<aside class="home-site" aria-label="<?= e(t('Your website')) ?>">
			<div class="home-site-preview" aria-hidden="true">
				<iframe src="<?= e($site['view_url']) ?>" title="<?= e(t('Home page preview')) ?>" loading="lazy" tabindex="-1" inert></iframe>
			</div>
			<div class="home-site-body">
				<p class="home-site-status home-site-status-<?= e($site['state']) ?>">
					<span class="home-status-dot" aria-hidden="true">●</span>
					<span><?= e($site['status_label']) ?></span>
				</p>
				<p class="home-site-domain"><?= bdi($site['domain']) ?></p>
<?php if ($site['visits_30d'] !== null): ?>
				<p class="home-site-visits">
					<a href="<?= e((string) $site['stats_url']) ?>">
						<span><?= e(t('Visits, last 30 days:')) ?></span>
						<strong><?= $site['visits_30d'] > 0 ? format_count($site['visits_30d']) : e(t('None yet')) ?></strong>
					</a>
				</p>
<?php if ($site['counting_note'] !== null): ?>
				<p class="home-site-note"><?= e($site['counting_note']) ?></p>
<?php endif ?>
<?php elseif ($d['errors']['site']): ?>
				<p class="home-site-error" role="alert"><?= e(t('Visit figures could not be loaded.')) ?></p>
<?php endif ?>
				<div class="home-site-actions">
<?php if ($site['can_edit']): ?>
					<a class="btn" href="<?= e($site['edit_url']) ?>"><?= e(t('Edit website')) ?></a>
<?php endif ?>
					<a class="navigation" href="<?= e($site['view_url']) ?>" target="_blank" rel="noopener"><?= e(t('View site')) ?></a>
				</div>
			</div>
		</aside>
	</div>
</div>
