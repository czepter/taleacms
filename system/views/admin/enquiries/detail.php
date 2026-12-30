<?php
/**
 * Enquiry detail: the inbox column, the open enquiry (the message first, then the sender's details, where it came from and
 * the drafted reply with live mailto: + copy fallback) and its handling. One surface without cards.
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Enquiries $module
 * @var list<array<string, mixed>> $testimonials testimonial requests of this enquiry (2.12)
 * @var string $csrf
 * @var array<string, mixed> $p
 * @var list<array{0:string, 1:string, 2?:string}> $data  [label, value, attachment path]
 * @var array<string, string> $users  public id => name
 * @var string $assignedPublicId the public id of who handles it ('' = nobody)
 * @var list<array<string, mixed>> $inbox the latest enquiries (not spam) for the column beside this one
 * @var array<string, string> $kinds key => name of the site's kinds (Core\Triage::names)
 * @var list<array<string, mixed>> $savedReplies the saved replies of the enquiry's language version (Core\SavedReplies)
 * @var ?string $bookUrl a new booking with the sender filled in, null without Bookings
 */
use Talea\Admin\EnquiryInbox;
use Talea\Admin\Modules\Enquiries;

$icon = require __DIR__ . '/../icons.php';
$settings = $app->settings();
$extracted = EnquiryInbox::extractData($p, $settings);
$subject = EnquiryInbox::subjectFor($p);
$mailto = EnquiryInbox::mailto($extracted['email'], $subject, (string) ($p['suggested_reply'] ?? ''));
$templates = EnquiryInbox::templatesFor($app->db(), $settings, $p, $app->request->basePath());
$position = array_search($p['public_id'], array_column($inbox, 'public_id'), true);
$newer = $position !== false && $position > 0 ? $inbox[$position - 1]['public_id'] : null;
$older = $position !== false && isset($inbox[$position + 1]) ? $inbox[$position + 1]['public_id'] : null;
$resolved = (int) $p['status'] === 2;
$waiting = (int) $p['status'] === Talea\Core\EnquiryStatus::WAITING;
$anonymised = ($p['anonymised_at'] ?? null) !== null;
$sender = $extracted['sender'];
$today = date('Y-m-d');
$when = fn (string $at): string => str_starts_with($at, $today) ? substr($at, 11, 5) : format_date($at);
$message = $extracted['message_index'];
$pagePath = (string) ($p['page'] ?? '');
$pageHref = EnquiryInbox::localPageHref($pagePath, $app->request->basePath());
$pageLink = $pagePath === '' ? '' : ($pageHref !== '' ? '<a href="' . e($pageHref) . '" target="_blank" rel="noopener">' . e($pagePath) . '</a>' : e($pagePath));
?>
<div class="inbox" data-enquiry-reply-scope data-mailto-email="<?= e($extracted['email']) ?>" data-mailto-subject="<?= e($subject) ?>" data-mailto-limit="<?= EnquiryInbox::MAILTO_MAX_LENGTH ?>">
<nav class="inbox-list" aria-label="<?= e(t('Latest enquiries')) ?>">
	<p><a href="<?= e($module->url()) ?>"><?= e(t('All enquiries')) ?></a></p>
	<ul>
<?php foreach ($inbox as $row):
    $rowExtracted = EnquiryInbox::extractData($row, $settings);
    $here = $row['public_id'] === $p['public_id'];
?>
		<li<?= $here ? ' class="active"' : '' ?>><a href="<?= e($module->url('detail', ['id' => $row['public_id']])) ?>"<?= $here ? ' aria-current="page"' : '' ?>>
			<span class="inbox-who"><?php if ((int) $row['status'] === 0): ?><span class="unread-dot"><span class="visually-hidden"><?= e(t('New')) ?></span></span><?php endif ?><strong><?= bdi($rowExtracted['sender']) ?></strong><time datetime="<?= e(str_replace(' ', 'T', (string) $row['created_at'])) ?>"><?= e($when((string) $row['created_at'])) ?></time></span>
<?php if ($rowExtracted['summary'] !== ''): ?>
			<span class="inbox-text"><?= bdi($rowExtracted['summary']) ?></span>
<?php endif ?>
<?php if ($row['category'] !== '' || (int) $row['status'] === 2): ?>
			<span class="inbox-tags"><?= $row['category'] !== '' ? '<span class="tag">' . e($kinds[$row['category']] ?? $row['category']) . '</span>' : '' ?><?= (int) $row['status'] === 2 ? '<span class="tag">' . e(t('Resolved')) . '</span>' : '' ?></span>
<?php endif ?>
		</a></li>
<?php endforeach ?>
	</ul>
</nav>
<div class="inbox-open">
<div class="enquiry-bar">
<?php if ($mailto['href'] !== '' && !$anonymised): ?>
	<a class="btn" href="<?= e($mailto['href']) ?>" data-mailto-open><?= $icon('reply') ?><?= e(t('Open in email')) ?></a>
<?php endif ?>
	<button class="navigation" type="button" data-copy-reply="#suggested-reply"><?= $icon('copy') ?><?= e(t('Copy reply')) ?></button>
<?php if ($bookUrl !== null): ?>
	<a class="navigation" href="<?= e($bookUrl) ?>"><?= $icon('booking') ?><?= e(t('Book an appointment')) ?></a>
<?php endif ?>
<?php if ($waiting): ?>
	<form class="inline" method="post" action="<?= e($module->url('status')) ?>"><?= $csrf ?><input type="hidden" name="enquiry_id" value="<?= e($p['public_id']) ?>"><input type="hidden" name="status" value="1"><button class="navigation" type="submit" data-online-only><?= $icon('reply') ?><?= e(t('Customer answered')) ?></button></form>
<?php endif ?>
	<form class="inline" method="post" action="<?= e($module->url('status')) ?>"><?= $csrf ?><input type="hidden" name="enquiry_id" value="<?= e($p['public_id']) ?>"><input type="hidden" name="status" value="<?= $resolved ? 1 : 2 ?>"><button class="navigation" type="submit" data-online-only><?= $icon($resolved ? 'restore' : 'check') ?><?= e(t($resolved ? 'Reopen' : 'Mark as answered')) ?></button></form>
	<span class="enquiry-bar-end">
		<span class="status <?= $p['category'] === 'spam' ? 'status-error' : ($resolved ? 'status-live' : 'status-draft') ?>"><?= e($p['category'] === 'spam' ? ($kinds['spam'] ?? t('Spam')) : t(Enquiries::STATUSES[(int) $p['status']])) ?><?php if ($waiting): ?> <span class="status-note status-note-neutral"><?= e(EnquiryInbox::waitingDuration(EnquiryInbox::waitingSince($p))['text']) ?></span><?php endif ?></span>
<?php if ((string) ($p['seat_state'] ?? '') !== ''): [$stateKind, $stateLabel] = Talea\Core\Registrations::stateBadge((string) $p['seat_state']); ?>
		<span class="status status-<?= e($stateKind) ?>"><?= e($stateLabel) ?></span>
<?php endif ?>
<?php if ($position !== false): ?>
		<span class="enquiry-step">
			<?php if ($newer !== null): ?><a class="icon-btn" href="<?= e($module->url('detail', ['id' => $newer])) ?>" aria-label="<?= e(t('Newer enquiry')) ?>" title="<?= e(t('Newer enquiry')) ?>"><?= $icon('prev') ?></a><?php else: ?><span class="icon-btn" aria-hidden="true"><?= $icon('prev') ?></span><?php endif ?>
			<span class="small-text"><?= e(t('%d of %d', $position + 1, count($inbox))) ?></span>
			<?php if ($older !== null): ?><a class="icon-btn" href="<?= e($module->url('detail', ['id' => $older])) ?>" aria-label="<?= e(t('Older enquiry')) ?>" title="<?= e(t('Older enquiry')) ?>"><?= $icon('next') ?></a><?php else: ?><span class="icon-btn" aria-hidden="true"><?= $icon('next') ?></span><?php endif ?>
		</span>
<?php endif ?>
		<button class="icon-btn" type="button" popovertarget="enquiry-menu" aria-label="<?= e(t('More actions')) ?>" title="<?= e(t('More actions')) ?>"><?= $icon('more') ?></button>
		<div class="row-menu enquiry-menu" id="enquiry-menu" popover>
<?php if ($p['category'] !== 'spam'): ?>
			<form method="post" action="<?= e($module->url('triage')) ?>"><?= $csrf ?><input type="hidden" name="id" value="<?= e($p['public_id']) ?>"><button type="submit" name="category" value="spam" data-online-only><?= $icon('flag') ?><?= e(t('Mark as spam')) ?></button></form>
			<hr role="separator">
<?php endif ?>
<?php if ($p['email'] !== ''): ?>
			<p class="row-menu-note"><?= e(t('Testimonial')) ?></p>
			<form method="post" action="<?= e($module->url('testimonial')) ?>"><?= $csrf ?><input type="hidden" name="id" value="<?= e($p['public_id']) ?>"><input type="hidden" name="send" value="1"><button type="submit" data-online-only><?= $icon('b-contact') ?><?= e(t('Ask for a testimonial by e-mail')) ?></button></form>
			<form method="post" action="<?= e($module->url('testimonial')) ?>"><?= $csrf ?><input type="hidden" name="id" value="<?= e($p['public_id']) ?>"><input type="hidden" name="send" value="0"><button type="submit" data-online-only><?= $icon('copy') ?><?= e(t('Only create the link')) ?></button></form>
			<p class="row-menu-note"><?= e(t('The customer gets a personal link for 30 days; what they write arrives as a hidden draft in References, with the consent they gave.')) ?></p>
			<hr role="separator">
<?php endif ?>
<?php if (!$anonymised): ?>
			<form method="post" action="<?= e($module->url('anonymise')) ?>" data-confirm="<?= e(t('Blank the name, e-mail, phone, message and attachments of this enquiry? The row stays for statistics.')) ?>"><?= $csrf ?><input type="hidden" name="enquiry_id" value="<?= e($p['public_id']) ?>"><button type="submit" data-online-only><?= $icon('eye-off') ?><?= e(t('Anonymise')) ?></button></form>
<?php endif ?>
			<form method="post" action="<?= e($module->url('delete')) ?>" data-confirm="<?= e(t('Move the enquiry to the trash? You can restore it for 30 days.')) ?>"><?= $csrf ?><input type="hidden" name="enquiry_id" value="<?= e($p['public_id']) ?>"><button class="danger" type="submit" data-online-only><?= $icon('trash') ?><?= e(t('Move to trash')) ?></button></form>
		</div>
	</span>
</div>
<p class="notice notice-info enquiry-mailto-hint" role="status" data-mailto-hint hidden></p>
<p class="notice notice-warning enquiry-offline-hint" role="status" data-offline-hint hidden><?= e(t('Offline – opening email works, marking requires a connection.')) ?></p>
<?php if ($p['category'] === 'spam' && in_array($p['triaged_by'], ['claude', 'assistant', 'rule'], true)): ?>
<div class="notice notice-warning notice-actions enquiry-spam" role="status">
	<p><?= e($p['triaged_by'] === 'claude' ? t('The AI sorted this enquiry as spam.') : t('%s sorted this enquiry as spam.', $p['triaged_by'] === 'assistant' ? t('The writing assistant') : t('A rule'))) ?></p>
	<form class="navigation-row" method="post" action="<?= e($module->url('triage')) ?>"><?= $csrf ?><input type="hidden" name="id" value="<?= e($p['public_id']) ?>"><button class="navigation" type="submit" name="category" value="" data-online-only><?= e(t('Not spam')) ?></button></form>
</div>
<?php endif ?>
<div class="enquiry-body">
<div class="enquiry-message">
<article class="enquiry-text">
	<header>
		<span class="cell-icon avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($sender, 0, 1))) ?></span>
		<span class="enquiry-from"><strong><?= bdi($sender) ?></strong><span class="enquiry-from-meta"><?php if ($extracted['email'] !== '' && strcasecmp($extracted['email'], $sender) !== 0): ?><span><?= bdi($extracted['email']) ?></span><?php endif ?><span><?= e($p['form']) ?></span><?php if ($pageLink !== ''): ?><span><?= $pageLink ?></span><?php endif ?></span></span>
		<time datetime="<?= e(str_replace(' ', 'T', (string) $p['created_at'])) ?>"><?= e(format_date($p['created_at'], true)) ?></time>
	</header>
<?php if ($message !== null): ?>
	<p dir="auto"><?= nl2br(e((string) $data[$message][1])) ?></p>
<?php endif ?>
</article>
<div class="enquiry-facts">
<?php if (count($data) > ($message === null ? 0 : 1)): ?>
<section>
	<h2><?= e(t('Details')) ?></h2>
	<dl class="enquiry">
<?php foreach ($data as $i => $d): if ($i === $message) { continue; } [$labelText, $value] = $d; ?>
		<dt><?= e($labelText) ?></dt><dd><?= $value === '' ? '<span class="help">—</span>' : (isset($d[2]) ? '<a href="' . e($module->url('attachment', ['id' => $p['public_id'], 'field' => $i])) . '">' . e($value) . '</a>' : nl2br(bdi($value))) ?></dd>
<?php endforeach ?>
	</dl>
</section>
<?php endif ?>
<section>
	<h2><?= e(t('Origin')) ?></h2>
	<dl class="enquiry">
		<dt><?= e(t('Received')) ?></dt><dd class="enquiry-origin-line"><span><?= e(format_date($p['created_at'], true)) ?></span><span><?= e($p['form']) ?></span><?php if ($pageLink !== ''): ?><span><?= $pageLink ?></span><?php endif ?></dd>
<?php if (($p['topic'] ?? '') !== ''): ?>
		<dt><?= e(t('Topic')) ?></dt><dd><?= $pageHref !== '' ? '<a href="' . e($pageHref) . '" target="_blank" rel="noopener">' . e($p['topic']) . '</a>' : e($p['topic']) ?></dd>
<?php endif ?>
<?php if (($p['landing_page'] ?? '') !== ''): ?>
		<dt><?= e(t('First page of the visit')) ?></dt><dd><?= e($p['landing_page']) ?></dd>
<?php endif ?>
<?php if (($p['referrer'] ?? '') !== ''): ?>
		<dt><?= e(t('Came from')) ?></dt><dd><?= e($p['referrer']) ?></dd>
<?php endif ?>
<?php if (($p['campaign'] ?? '') !== ''): ?>
		<dt><?= e(t('Campaign')) ?></dt><dd><?= e(Talea\Front\Forms::campaignText($p['campaign'])) ?></dd>
<?php endif ?>
<?php if ($anonymised): ?>
		<dt><?= e(t('Anonymised')) ?></dt><dd class="enquiry-origin-line"><span><?= e(format_date((string) $p['anonymised_at'], true)) ?></span><span><?= e(t('the row stays for statistics without the person')) ?></span></dd>
<?php endif ?>
	</dl>
</section>
</div>
<?php if ($templates !== [] && !$anonymised): ?>
<form class="enquiry-after" method="post" action="<?= e($module->url('reply_use')) ?>" data-replaces-draft<?= trim((string) ($p['suggested_reply'] ?? '')) !== '' ? ' data-confirm="' . e(t('Replace the drafted reply with the saved reply?')) . '"' : '' ?>><?= $csrf ?><input type="hidden" name="id" value="<?= e($p['public_id']) ?>">
	<label for="saved-reply"><?= e(t('Template')) ?></label>
	<select id="saved-reply" name="reply" data-reply-template="#suggested-reply">
		<option value=""><?= e(t('Choose a template')) ?></option>
<?php foreach ($templates as $reply): ?>
		<option value="<?= e($reply['id']) ?>" data-reply-text="<?= e($reply['body']) ?>"><?= e($reply['name']) ?></option>
<?php endforeach ?>
	</select>
	<button class="navigation" type="submit"><?= e(t('Fill the drafted reply')) ?></button>
</form>
<?php endif ?>
<div class="enquiry-draft">
	<label for="suggested-reply"><?= e(t('Reply')) ?></label>
	<textarea class="textbox low" id="suggested-reply" name="suggested_reply" rows="6" form="enquiry-handling" data-mailto-body><?= e((string) ($p['suggested_reply'] ?? '')) ?></textarea>
	<span class="help"><?= e(t('You send the email in your email app.')) ?></span>
</div>
<?php if ($p['email'] !== '' && !$anonymised): ?>
<form class="enquiry-after" method="post" action="<?= e($module->url('status')) ?>"><?= $csrf ?><input type="hidden" name="enquiry_id" value="<?= e($p['public_id']) ?>">
	<label for="after-reply"><?= e(t('After replying')) ?></label>
	<select id="after-reply" name="status">
		<option value="2"><?= e(t('Resolved')) ?></option>
		<option value="3"<?= $waiting ? ' selected' : '' ?>><?= e(t('Waiting for the customer’s answer')) ?></option>
		<option value="1"><?= e(t('Still open')) ?></option>
	</select>
	<button class="navigation" type="submit" data-online-only><?= e(t('Apply')) ?></button>
</form>
<?php endif ?>
<?php if ($testimonials !== []): ?>
<div class="enquiry-testimonials">
	<h2><?= e(t('Testimonial')) ?></h2>
<?php foreach ($testimonials as $req): ?>
	<p class="small-text enquiry-origin-line"><span><?= e(format_date((string) $req['created_at'], true)) ?></span><span><?= $req['used_at'] !== null
    ? e(t('Answered')) . ($req['item_id'] !== null ? ' – <a href="' . e($app->url('admin.php?module=collections&action=item&id=' . $app->db()->publicId('collections', (int) $app->db()->value('SELECT collection_id FROM {collection_items} WHERE item_id = ?', [(int) $req['item_id']])) . '&item=' . $app->db()->publicId('collection_items', (int) $req['item_id']))) . '">' . e(t('the draft reference')) . '</a>' : '')
    : e(strtotime((string) $req['expires_at']) < time() ? t('Expired') : t('Waiting for the answer')) ?></span></p>
<?php endforeach ?>
</div>
<?php endif ?>
</div>
<form class="enquiry-side" id="enquiry-handling" method="post" action="<?= e($module->url('triage')) ?>" data-autosave data-keep-text="enquiry:<?= e($p['public_id']) ?>" data-keep-fields="note suggested_reply">
	<?= $csrf ?><input type="hidden" name="id" value="<?= e($p['public_id']) ?>">
	<div class="enquiry-side-head"><h2><?= e(t('Handling')) ?></h2><span class="small-text" data-autosave-state aria-live="polite"></span></div>
	<div class="enquiry-field"><span class="enquiry-field-head"><label for="category"><?= e(t('Kind')) ?></label><?php if ($app->auth()->isAdmin()): ?><a href="<?= e($app->url('admin.php?module=settings&tab=enquiries#kinds')) ?>"><?= e(t('Edit kinds')) ?></a><?php endif ?></span>
	<select id="category" name="category"><option value=""><?= e(t('Not sorted yet')) ?></option>
<?php foreach ($kinds as $key => $name): ?>
		<option value="<?= e($key) ?>"<?= $p['category'] === $key ? ' selected' : '' ?>><?= e($name) ?></option>
<?php endforeach ?>
<?php if ($p['category'] !== '' && !isset($kinds[$p['category']])): ?>
		<option value="<?= e($p['category']) ?>" selected><?= e($p['category']) ?></option>
<?php endif ?>
	</select>
	<?php if ($p['triaged_by'] !== ''): ?><span class="help"><?= e($p['triaged_by'] === 'claude' ? t('Sorted by the AI') : t('Sorted by %s', match ($p['triaged_by']) { 'assistant' => t('the writing assistant'), 'rule' => t('a rule'), default => $p['triaged_by'] })) ?></span><?php endif ?></div>
	<fieldset class="enquiry-field"><legend><?= e(t('Priority')) ?></legend><div class="segmented">
<?php foreach (Talea\Core\Triage::PRIORITIES as $value => $name): ?>
		<label><input type="radio" name="priority" value="<?= $value ?>"<?= (int) $p['priority'] === $value ? ' checked' : '' ?>><span><?= e(t($name)) ?></span></label>
<?php endforeach ?>
	</div></fieldset>
	<div class="enquiry-field"><label for="assigned_to"><?= e(t('Handled by')) ?></label><select id="assigned_to" name="assigned_to"><option value="0"><?= e(t('Nobody')) ?></option>
<?php foreach ($users as $userId => $displayName): ?>
		<option value="<?= e((string) $userId) ?>"<?= $assignedPublicId === (string) $userId ? ' selected' : '' ?>><?= e($displayName) ?></option>
<?php endforeach ?>
	</select></div>
	<div class="enquiry-field"><label for="note"><?= e(t('Internal note')) ?></label><textarea class="textbox low" id="note" name="note" rows="4"><?= e((string) ($p['note'] ?? '')) ?></textarea>
		<span class="help"><?= e(t('Only your team sees this note. Write down what you offered, for example.')) ?></span></div>
	<p class="enquiry-save"><button class="navigation" type="submit" data-online-only><?= e(t('Save')) ?></button></p>
</form>
</div>
</div>
</div>
<script src="<?= e($app->url('image/enquiries.js')) ?>?v=<?= e(TALEA_VERSION) ?>" defer></script>
