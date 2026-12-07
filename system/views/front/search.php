<?php
/**
 * Search results (/search): one ranked list of pages, collection items and news.
 *
 * @var string $heading
 * @var string $searched  the query as typed
 * @var bool $valid  the query is long enough to search
 * @var list<array{title: string, path: string, snippet: string, date: ?string}> $results  the results of this page; snippet is safe HTML made by Core\SearchSnippet
 * @var int $total  every row that matched
 * @var int $shown  the rows that are ranked and can be paged through
 * @var int $page
 * @var int $pagesCount
 * @var callable(int): string $pageUrl
 * @var callable(string): string $url
 */
?>
<header class="listing-header">
	<h1><?= e($heading) ?></h1>
	<form class="search" method="get" action="<?= e($url('search')) ?>" role="search">
		<input type="search" name="q" value="<?= e($searched) ?>" maxlength="100" aria-label="<?= e(t('Search text')) ?>" required>
		<button type="submit"><?= e(t('Search')) ?></button>
	</form>
<?php if ($searched !== ''): ?>
	<p role="status"><?php
	if (!$valid) {
		echo e(t('Enter at least 3 characters.'));
	} elseif ($total === 0) {
		echo e(t('Nothing found.'));
	} elseif ($shown < $total) {
		echo e(t('Showing the best %s of %s', $shown, $total));
	} else {
		echo e(t('Found: %s', $total));
	}
	?></p>
<?php endif ?>
</header>

<?php if ($results !== []): ?>
<ol class="search-results">
<?php foreach ($results as $r): ?>
	<li><a href="<?= e($url($r['path'])) ?>"><?= e($r['title']) ?></a><?php if ($r['date'] !== null): ?> <time datetime="<?= e(date('c', strtotime($r['date']))) ?>"><?= e(format_date($r['date'])) ?></time><?php endif ?><?php if ($r['snippet'] !== ''): ?>
		<p><?= $r['snippet'] ?></p><?php endif ?></li>
<?php endforeach ?>
</ol>
<?php endif ?>

<?php if ($pagesCount > 1): ?>
<nav class="pagination" aria-label="<?= e(t('Pagination')) ?>">
<?php if ($page > 1): ?>
	<a href="<?= e($pageUrl($page - 1)) ?>" rel="prev">&laquo; <?= e(t('Previous')) ?></a>
<?php endif ?>
	<span aria-current="page"><?= e(t('page %s of %s', $page, $pagesCount)) ?></span>
<?php if ($page < $pagesCount): ?>
	<a href="<?= e($pageUrl($page + 1)) ?>" rel="next"><?= e(t('Next')) ?> &raquo;</a>
<?php endif ?>
</nav>
<?php endif ?>
