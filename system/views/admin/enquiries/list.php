<?php
/**
 * Enquiries inbox (TALEA-205): shows who has been waiting how long, with underline tabs,
 * longest-waiting-first order on To do / Waiting, desktop table + 390px mobile blocks,
 * empty/error states, and row triggers for the shared right-side reply panel.
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Enquiries $module
 * @var string $csrf
 * @var list<array<string, mixed>> $enquiries
 * @var int $total
 * @var int $todo
 * @var string $filter
 * @var int $pageNumber
 * @var int $perPage
 * @var string $kind the triage kind shown ('' = all but spam, '-' = not sorted yet; spam has its own tab)
 * @var int $spam enquiries marked as spam
 * @var int $inTrash enquiries in the trash
 * @var int $waiting enquiries waiting for the customer (Core\EnquiryStatus)
 * @var int $resolved resolved enquiries
 * @var string $search
 * @var array<int, string> $users
 * @var bool $loadError
 * @var string $openId optional public_id to open in the right-side panel on load
 * @var array<int, array<string, mixed>> $sites the sites of an "all sites" list by number (empty = this site only)
 * @var ?string $sitesFilter the "this site / all sites" select, null with one site
 */
use Talea\Admin\EnquiryInbox;

$icon = require __DIR__ . '/../icons.php';
$pageCount = $perPage > 0 ? (int) ceil($total / $perPage) : 0;
$all = $sites !== [];
$here = array_filter(['sites' => $all ? 'all' : '']); // kept by the tabs and the pages
$siteOf = fn (array $p): ?array => $all && !($sites[(int) $p['site_id']]['current'] ?? true) ? $sites[(int) $p['site_id']] : null;
$siteTag = fn (array $p): string => $all ? '<span class="tag">' . bdi($sites[(int) $p['site_id']]['name'] ?? '') . '</span> ' : '';
$openForeign = fn (array $s, string $to): string => $s['can_open'] ? '<form class="inline" method="post" action="' . e($app->url('admin.php?module=sites&action=handoff')) . '">' . $csrf . '<input type="hidden" name="id" value="' . e($s['public_id']) . '"><input type="hidden" name="to" value="' . e($to) . '"><button class="navigation" type="submit">' . e(t('Open on %s', $s['name'])) . '</button></form>' : '';
$trash = $filter === 'trash';
$spamTab = $filter === 'spam';
$waitingTab = $filter === 'waiting';
$todoTab = $filter === 'open';
$showWaitingColumn = $todoTab || $waitingTab;
$kindNames = Talea\Core\Triage::names($app->settings());
$settings = $app->settings();

$anyEnquiries = $todo + $waiting + $resolved + $spam + $inTrash > 0;
echo $app->view->render('admin/list/head', [
    'count' => null,
    'links' => [
        [$module->url('replies'), t('Saved replies')],
        ...($app->auth()->isAdmin() ? [[$module->url('personal'), t('Personal data request')], [$app->url('admin.php?module=settings&tab=enquiries'), t('Settings')]] : []),
    ],
    'secondary' => !$loadError && $anyEnquiries ? '<a class="navigation" href="' . e($module->url('csv')) . '">' . e(t('Export (CSV)')) . '</a>' : '',
]);

$reloadUrl = $module->url('', array_filter(['status' => $filter !== 'open' ? $filter : '', 'category' => $kind, 'search' => $search]) + $here);
?>
<div class="enquiries-inbox"
	data-enquiries-inbox
	data-panel-url="<?= e($module->url('panel')) ?>"
	data-filter="<?= e($filter) ?>"
	data-open-id="<?= e($openId) ?>"
	data-mailto-limit="<?= EnquiryInbox::MAILTO_MAX_LENGTH ?>">
<?php if ($loadError): ?>
<div class="home-error" role="alert">
	<div class="home-error-body">
		<h2><?= e(t('Enquiries could not be loaded.')) ?></h2>
		<p><?= e(t('Your website is not affected. Please try again.')) ?></p>
	</div>
	<a class="btn home-error-action" href="<?= e($reloadUrl) ?>"><?= e(t('Reload')) ?></a>
</div>
<?php else:
$tabs = [
    ['key' => 'open', 'label' => t('To do'), 'count' => $todo, 'url' => $module->url('', array_filter(['category' => $kind]) + $here), 'active' => $todoTab],
    ['key' => 'waiting', 'label' => t('Waiting for the customer'), 'count' => $waiting, 'url' => $module->url('', array_filter(['status' => 'waiting', 'category' => $kind]) + $here), 'active' => $waitingTab],
    ['key' => 'resolved', 'label' => t('Resolved'), 'count' => null, 'url' => $module->url('', array_filter(['status' => 'resolved', 'category' => $kind]) + $here), 'active' => $filter === 'resolved'],
    ['key' => 'spam', 'label' => $kindNames['spam'] ?? t('Spam'), 'count' => $spam, 'url' => $module->url('', ['status' => 'spam'] + $here), 'active' => $spamTab],
    ['key' => 'trash', 'label' => t('Trash'), 'count' => $inTrash, 'url' => $module->url('', ['status' => 'trash'] + $here), 'active' => $trash],
];
$kinds = '<select name="category" aria-label="' . e(t('Kind')) . '" data-submit-on-change>';
foreach (array_diff_key(['' => t('All kinds'), '-' => t('Not sorted')] + $kindNames, ['spam' => 1]) as $key => $name) {
    $kinds .= '<option value="' . e($key) . '"' . ($kind === $key ? ' selected' : '') . '>' . e($name) . '</option>';
}
$kinds .= '</select>';
?>
<div class="enquiries-toolbar">
	<nav class="enquiries-tabs" aria-label="<?= e(t('Enquiry status')) ?>">
<?php foreach ($tabs as $tab): ?>
		<a href="<?= e($tab['url']) ?>"<?= $tab['active'] ? ' aria-current="page"' : '' ?>><?= e($tab['label']) ?><?php if ($tab['count'] !== null): ?> <span class="list-tab-count" data-enquiry-tab-count="<?= e($tab['key']) ?>"><?= (int) $tab['count'] ?></span><?php endif ?></a>
<?php endforeach ?>
	</nav>
	<form class="list-filters" method="get" action="<?= e($app->url('admin.php')) ?>">
		<input type="hidden" name="module" value="enquiries">
<?php if ($filter !== 'open'): ?>
		<input type="hidden" name="status" value="<?= e($filter) ?>">
<?php endif ?>
		<?= ($trash || $spamTab ? '' : $kinds) . ($sitesFilter ?? '') ?>
		<label class="list-search"><span class="visually-hidden"><?= e(t('Search enquiries')) ?></span><?= $icon('b-search') ?><input type="search" name="search" value="<?= e($search) ?>" placeholder="<?= e(t('Name, e-mail or text')) ?>"></label>
		<button type="submit" class="visually-hidden"><?= e(t('Search')) ?></button>
	</form>
</div>

<?php if ($enquiries === [] && $trash && $search === ''): ?>
<?= $app->view->render('admin/empty', ['icon' => 'enquiries', 'heading' => t('The trash is empty.'), 'text' => t('Deleted enquiries stay here for 30 days, then they are deleted permanently with their attachments.'), 'action' => [$module->url(), t('Back to enquiries')]]) ?>
<?php elseif ($enquiries === [] && ($search !== '' || $kind !== '')): ?>
<?= $app->view->render('admin/empty', ['icon' => 'enquiries', 'heading' => t('No enquiry matches the filter.'), 'text' => t('Try another word or status.'), 'action' => [$module->url('', array_filter(['status' => $filter !== 'open' ? $filter : '']) + $here), t('Clear filter')]]) ?>
<?php elseif ($enquiries === [] && $todoTab): ?>
<div class="enquiries-empty" data-enquiries-empty>
	<p class="enquiries-empty-title"><?= e(t('Nobody is waiting for you')) ?></p>
<?php if ($waiting > 0): ?>
	<p><a class="navigation" href="<?= e($module->url('', ['status' => 'waiting'] + $here)) ?>"><?= e(t('Waiting for the customer')) ?></a></p>
<?php elseif ($resolved > 0): ?>
	<p><a class="navigation" href="<?= e($module->url('', ['status' => 'resolved'] + $here)) ?>"><?= e(t('Resolved')) ?></a></p>
<?php else: ?>
	<p><a class="navigation" href="<?= e($app->url('admin.php?module=pages')) ?>"><?= e(t('Open pages')) ?></a></p>
<?php endif ?>
</div>
<?php elseif ($enquiries === []): ?>
<div class="enquiries-empty" data-enquiries-empty>
	<p class="enquiries-empty-title"><?= e(t('No enquiries here.')) ?></p>
	<p><a class="navigation" href="<?= e($module->url('', $here)) ?>"><?= e(t('Back to enquiries')) ?></a></p>
</div>
<?php elseif ($trash): ?>
<div class="tab-wrap">
<table class="listing enquiries-table enquiries-table-trash">
<thead><tr>
	<th scope="col" class="cell-select"><input type="checkbox" data-select-all="bulk" form="bulk" aria-label="<?= e(t('Select all')) ?>"></th>
	<th scope="col"><?= e(t('From')) ?></th>
	<th scope="col"><?= e(t('In trash since')) ?></th>
	<th scope="col"><span class="visually-hidden"><?= e(t('Actions')) ?></span></th>
</tr></thead>
<tbody>
<?php foreach ($enquiries as $p):
    $extracted = EnquiryInbox::extractData($p, $settings);
    $who = $extracted['sender'];
    $one = ['selected[]' => $p['public_id']];
?>
<tr>
	<td class="cell-select"><?php if ($siteOf($p) === null): ?><input type="checkbox" name="selected[]" value="<?= e($p['public_id']) ?>" form="bulk" aria-label="<?= e(t('Select %s', $who)) ?>"><?php endif ?></td>
	<td class="cell-main">
		<div class="enquiries-row-main">
			<span class="enquiries-row-who"><?= $siteTag($p) ?><strong class="enquiries-sender"><?= bdi($who) ?></strong></span>
<?php if ($extracted['email'] !== '' && strcasecmp($extracted['email'], $who) !== 0): ?>
			<span class="enquiries-row-meta"><?= bdi($extracted['email']) ?></span>
<?php endif ?>
<?php if ($extracted['summary'] !== ''): ?>
			<span class="enquiries-row-summary"><?= bdi($extracted['summary']) ?></span>
<?php endif ?>
		</div>
	</td>
	<td class="enquiries-col-time"><time datetime="<?= e(str_replace(' ', 'T', (string) $p['deleted_at'])) ?>"><?= e(format_date((string) $p['deleted_at'], true)) ?></time></td>
	<td class="cell-actions"><?php if (($s = $siteOf($p)) !== null): ?><?= $openForeign($s, 'module=enquiries&status=trash') ?><?php else: ?><?= $app->view->render('admin/list/actions', ['id' => $p['public_id'], 'name' => $who, 'edit' => null, 'csrf' => $csrf,
        'quick' => ['action' => $module->url('restore'), 'fields' => $one, 'label' => t('Restore'), 'icon' => 'restore'],
        'menu' => [['post' => $module->url('delete_permanently'), 'fields' => $one, 'label' => t('Delete permanently'), 'confirm' => t('Delete the enquiry and its attachments permanently? This cannot be undone.'), 'danger' => true]]]) ?><?php endif ?></td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
<?= $app->view->render('admin/list/selection', ['form' => 'bulk', 'action' => $module->url('restore'), 'csrf' => $csrf, 'actions' => [
    ['label' => t('Restore'), 'kind' => 'primary'],
    ['label' => t('Delete permanently'), 'kind' => 'danger', 'formaction' => $module->url('delete_permanently'), 'confirm' => t('Delete the selected enquiries and their attachments permanently? This cannot be undone.')],
]]) ?>
<?php else: ?>
<div class="tab-wrap">
<table class="listing enquiries-table" data-enquiries-list>
<thead><tr>
	<th scope="col" class="cell-select"><input type="checkbox" data-select-all="bulk" form="bulk" aria-label="<?= e(t('Select all')) ?>"></th>
	<th scope="col"><?= e(t('From')) ?></th>
	<th scope="col"><?= e($showWaitingColumn ? t('Waiting') : t('Received')) ?></th>
	<th scope="col"><span class="visually-hidden"><?= e(t('Actions')) ?></span></th>
</tr></thead>
<tbody>
<?php foreach ($enquiries as $p):
    $detail = $module->url('detail', ['id' => $p['public_id']]);
    $status = (int) $p['status'];
    $extracted = EnquiryInbox::extractData($p, $settings);
    $who = $extracted['sender'];
    $wait = EnquiryInbox::waitingDuration(EnquiryInbox::waitingSince($p));
    $foreignSite = $siteOf($p);
    $one = ['selected[]' => $p['public_id']];
    $assignee = $p['assigned_to'] && isset($users[(int) $p['assigned_to']]) ? $users[(int) $p['assigned_to']] : '';
?>
<tr data-enquiry-row="<?= e($p['public_id']) ?>"<?= $status === 0 ? ' class="unread"' : '' ?>>
	<td class="cell-select"><?php if ($foreignSite === null): ?><input type="checkbox" name="selected[]" value="<?= e($p['public_id']) ?>" form="bulk" aria-label="<?= e(t('Select %s', $who)) ?>"><?php endif ?></td>
	<td class="cell-main">
		<div class="enquiries-row-main">
			<div class="enquiries-row-head">
<?php if ($status === 0): ?><span class="unread-dot"><span class="visually-hidden"><?= e(t('New')) ?></span></span><?php endif ?>
				<?= $siteTag($p) ?>
<?php if ($foreignSite !== null): ?>
				<span class="enquiries-sender"><?= bdi($who) ?></span>
<?php else: ?>
				<a class="enquiries-sender enquiries-open-trigger" href="<?= e($detail) ?>" data-enquiry-open="<?= e($p['public_id']) ?>"><?= bdi($who) ?></a>
<?php endif ?>
			</div>
<?php if ($extracted['summary'] !== ''): ?>
			<span class="enquiries-row-summary"><?= bdi($extracted['summary']) ?></span>
<?php endif ?>
<?php if (($extracted['email'] !== '' && strcasecmp($extracted['email'], $who) !== 0) || $p['category'] !== '' || (int) $p['priority'] === 3 || (string) $p['seat_state'] !== '' || $assignee !== ''): ?>
			<div class="enquiries-row-tags">
<?php if ($extracted['email'] !== '' && strcasecmp($extracted['email'], $who) !== 0): ?>
				<span class="enquiries-row-meta"><?= bdi($extracted['email']) ?></span>
<?php endif ?>
<?php if ($p['category'] !== ''): ?>
				<span class="tag"><?= e($kindNames[$p['category']] ?? $p['category']) ?></span>
<?php endif ?>
<?php if ((int) $p['priority'] === 3): ?>
				<span class="tag tag-warning"><?= e(t('urgent')) ?></span>
<?php endif ?>
<?php if ((string) $p['seat_state'] !== ''): [$stateKind, $stateLabel] = Talea\Core\Registrations::stateBadge((string) $p['seat_state']); ?>
				<?= $app->view->render('admin/list/status', ['kind' => $stateKind, 'label' => $stateLabel]) ?>
<?php endif ?>
<?php if ($assignee !== ''): ?>
				<span class="enquiries-row-meta"><?= bdi($assignee) ?></span>
<?php endif ?>
			</div>
<?php endif ?>
		</div>
	</td>
	<td class="enquiries-col-time">
<?php if ($showWaitingColumn): ?>
		<span class="enquiries-wait<?= $wait['urgent'] ? ' enquiries-wait-urgent' : '' ?>"><?= e($wait['text']) ?></span>
<?php else: ?>
		<time class="enquiries-time" datetime="<?= e(str_replace(' ', 'T', (string) $p['created_at'])) ?>"><?= e(format_ago($p['created_at'])) ?></time>
<?php endif ?>
	</td>
	<td class="cell-actions"><?php if ($foreignSite !== null): ?><?= $openForeign($foreignSite, 'module=enquiries&action=detail&id=' . $p['public_id']) ?><?php else: ?><?= $app->view->render('admin/list/actions', ['id' => $p['public_id'], 'name' => $who, 'edit' => null, 'csrf' => $csrf,
        'quick' => $status !== 2 ? ['action' => $module->url('bulk'), 'fields' => $one + ['bulk' => 'vyridit'], 'label' => t('Mark as answered'), 'icon' => 'check'] : null,
        'menu' => [['url' => $detail, 'label' => t('Open'), 'icon' => 'eye'], '-',
            ['post' => $module->url('bulk'), 'fields' => $one + ['bulk' => 'delete'], 'label' => t('Move to trash'), 'confirm' => t('Move the enquiry to the trash? You can restore it for 30 days.'), 'danger' => true]]]) ?><?php endif ?></td>
</tr>
<?php endforeach ?>
</tbody>
</table>
</div>
<?= $app->view->render('admin/list/selection', ['form' => 'bulk', 'action' => $module->url('bulk'), 'csrf' => $csrf, 'actions' => [
    ['value' => 'vyridit', 'label' => t('Mark as answered'), 'kind' => 'primary'],
    $spamTab ? ['value' => 'not_spam', 'label' => t('Not spam')] : ['value' => 'spam', 'label' => t('Mark as spam')],
    ['value' => 'delete', 'label' => t('Move to trash'), 'kind' => 'danger', 'confirm' => t('Move the selected enquiries to the trash?')],
]]) ?>
<?php endif ?>
<?php if ($pageCount > 1): ?>
<p class="pagination">
<?php for ($s = 1; $s <= $pageCount; $s++): ?>
	<?= $s === $pageNumber ? '<strong>[' . $s . ']</strong>' : '<a href="' . e($module->url('', array_filter(['status' => $filter !== 'open' ? $filter : '']) + $here + ['page' => $s])) . '">' . $s . '</a>' ?>
<?php endfor ?>
</p>
<?php endif ?>
<?php endif ?>
</div>
<?= $app->view->render('admin/side_panel', [
    'id' => 'enquiry-panel',
    'class' => 'enquiry-panel',
    'offlineText' => t('Offline – opening email works, marking requires a connection.'),
]) ?>
<script src="<?= e($app->url('image/enquiries.js')) ?>?v=<?= e(TALEA_VERSION) ?>" defer></script>
