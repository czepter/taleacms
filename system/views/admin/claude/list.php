<?php
/**
 * AI connections (Modules\Claude, every signed-in user): list of connections at the top with Edit and Revoke on each of the
 * user's own rows, and a collapsible guide below for Claude app, Claude Code and other AI tools. Administrators also see the
 * site-wide status panel and other users' connections (read-only).
 *
 * @var Talea\Core\App $app
 * @var Talea\Admin\Modules\Claude $module
 * @var string $csrf
 * @var bool $isAdmin
 * @var bool $isOperator
 * @var list<array<string, mixed>> $connections
 * @var list<array{site_id: int, public_id: string, name: string, host: ?string, current: bool}> $selectableSites
 */
$mcpUrl = $app->request->origin() . $app->url('mcp');
$accessNames = array_map(fn (string $label): string => t($label), Talea\Front\OAuth::ACCESS_LABELS);
$toolSetName = fn (string $set): string => match ($set) { 'essentials' => t('essentials'), 'migration' => t('migration'), 'fleet' => t('fleet console'), default => t('all tools') };
$sitesList = $selectableSites ?? [];
$siteBadge = function (?string $raw) use ($sitesList): string {
    if ($sitesList === []) {
        return '';
    }
    $summary = Talea\Core\ClaudeConnection::siteSummary($raw, $sitesList);
    if ($summary['unrestricted']) {
        return ' <span class="badge">' . e(t('all allowed sites')) . '</span>';
    }
    if ($summary['names'] === []) {
        return ' <span class="badge badge-error">' . e(t('no sites')) . '</span>';
    }
    $shown = array_slice($summary['names'], 0, 2);
    $more = count($summary['names']) - count($shown);

    return ' <span class="badge">' . implode(', ', array_map(bdi(...), $shown)) . ($more > 0 ? ' (+' . $more . ')' : '') . '</span>';
};
$now = date('Y-m-d H:i:s');
?>
<?php if ($isAdmin): ?>
<?= $app->view->render('admin/claude_panel', ['app' => $app]) ?>
<?php endif ?>
<h2><?= e(t('Connections')) ?></h2>
<?php if ($connections === []): ?>
<p><?= e(t('No AI connected yet.')) ?></p>
<?php else: ?>
<div class="tab-wrap"><table class="listing listing-cards connections-table">
<thead><tr><th scope="col"><?= e(t('Connection')) ?></th><?php if ($isAdmin): ?><th scope="col"><?= e(t('User')) ?></th><?php endif ?><th scope="col"><?= e(t('Access')) ?></th><th scope="col"><?= e(t('Last used')) ?></th><th scope="col"><?= e(t('Expires')) ?></th><th scope="col"><span class="visually-hidden"><?= e(t('Actions')) ?></span></th></tr></thead>
<tbody>
<?php foreach ($connections as $c):
    $expired = $c['expires_at'] !== null && (string) $c['expires_at'] < $now;
    $allowedRaw = array_key_exists('allowed_sites', $c) && $c['allowed_sites'] !== null ? (string) $c['allowed_sites'] : null; ?>
<tr<?= $expired ? ' class="inactive"' : '' ?>>
	<td><strong><?= e((string) $c['name']) ?></strong><?= $c['kind'] === 'token' ? ' <span class="badge">' . e(t('personal token')) . '</span>' : '' ?></td>
<?php if ($isAdmin): ?>
	<td data-caption="<?= e(t('User')) ?>"><?= e((string) $c['username']) ?></td>
<?php endif ?>
	<td data-caption="<?= e(t('Access')) ?>"><?= e($accessNames[(string) $c['access']] ?? (string) $c['access']) ?> <span class="badge"><?= e($toolSetName((string) ($c['tool_set'] ?? 'all'))) ?></span><?= $siteBadge($allowedRaw) ?></td>
	<td class="cell-weak" data-caption="<?= e(t('Last used')) ?>"><?= $c['used_at'] !== null ? e(format_date((string) $c['used_at'], true)) : '–' ?></td>
	<td class="cell-weak" data-caption="<?= e(t('Expires')) ?>"><?php if ($c['expires_at'] === null): ?><?= e(t('never')) ?><?php elseif ($expired): ?><strong><?= e(t('expired %s', format_date((string) $c['expires_at']))) ?></strong><?php else: ?><?= e(format_date((string) $c['expires_at'])) ?><?php endif ?></td>
	<td class="cell-actions">
<?php if ((!empty($c['is_own']) && empty($isOperator)) || !empty($c['can_revoke'])): ?>
		<div class="connection-actions">
<?php if (!empty($c['is_own']) && empty($isOperator)): ?>
			<a class="navigation" href="<?= e($module->url('edit', ['kind' => (string) $c['kind'], 'id' => (string) $c['id']])) ?>"><?= e(t('Edit')) ?></a>
<?php endif ?>
<?php if (!empty($c['can_revoke'])): ?>
			<form class="inline" method="post" action="<?= e($module->url('revoke')) ?>"><?= $csrf ?><input type="hidden" name="kind" value="<?= e((string) $c['kind']) ?>"><input type="hidden" name="id" value="<?= e((string) $c['id']) ?>"><?php if (!empty($c['owner_id'])): ?><input type="hidden" name="owner" value="<?= e((string) $c['owner_id']) ?>"><?php endif ?><button class="navigation danger" type="submit" data-confirm="<?= e(t('%s loses access immediately. Revoke?', (string) $c['name'])) ?>"><?= e(t('Revoke')) ?></button></form>
<?php endif ?>
		</div>
<?php endif ?>
	</td>
</tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>

<details class="advanced claude-guide">
	<summary><?= e(t('How to connect')) ?></summary>
	<div class="claude-guide-body">
		<h3><?= e(t('Claude app and Claude Code')) ?></h3>
		<ol class="guide">
			<li><?= e(t('In the Claude app open Settings → Connectors → Add custom connector.')) ?></li>
			<li><?= e(t('Enter this address:')) ?> <code class="totp-key" id="mcp-url"><?= e($mcpUrl) ?></code> <button class="navigation" type="button" data-copy="#mcp-url"><?= e(t('Copy')) ?></button></li>
			<li><?= e(t('Sign in when asked and choose what it may do: save drafts (recommended), also publish, or read only.')) ?></li>
		</ol>
		<p class="help"><?= e(t('In Claude Code, run:')) ?> <code>claude mcp add --transport http talea <?= e($mcpUrl) ?></code></p>
		<h3><?= e(t('Other AI tools')) ?></h3>
		<p><?= e(t('Use the address above. If the tool does not sign in automatically, create a personal token in')) ?> <a href="<?= e($app->url('admin.php?action=account&tab=claude')) ?>"><?= e(t('My account')) ?></a>.</p>
		<p class="help"><?= e(t('Sign-in over OAuth requires HTTPS. For tools without automatic sign-in, use a personal token.')) ?></p>
	</div>
</details>

<p class="help"><?= e(t('Each person manages their own connections and creates personal tokens in')) ?> <a href="<?= e($app->url('admin.php?action=account&tab=claude')) ?>"><?= e(t('My account')) ?></a>.<?php if ($isAdmin): ?> <?= e(t('Instructions and guardrails for all connections are in')) ?> <a href="<?= e($app->url('admin.php?module=settings&tab=ai')) ?>"><?= e(t('AI settings')) ?></a>.<?php endif ?></p>
