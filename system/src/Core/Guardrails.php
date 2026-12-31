<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Guardrails for Claude (2.15): limits the site owner sets on what any Claude connection may do, on top of the access
 * a connection has (read, drafts, full). They hold for every tool call, so an agent working through a long list of
 * requests cannot run away with the site.
 *
 *  - At most claude_change_limit changes per connection in an hour (0 = no limit).
 *  - claude_destructive = 0: no destructive tool at all (deleting, trashing, discarding drafts, restoring old versions) –
 *    the user does those in the admin. Since 3.3.2 also the deleting, overwriting or sending calls of write tools
 *    (DESTRUCTIVE_CALLS).
 *  - claude_protected_pages: pages Claude must not change – neither their settings nor their build, draft or published.
 *
 * Every refusal says why, so Claude can tell the user instead of trying another way.
 *
 * One exception: a call that only stops a mailing (onlyStops) is held by none of these limits, because a sent e-mail cannot be taken back.
 */
final class Guardrails
{
    /** Tools whose `id` is a page – unless another build target (a site part, a pop-up, a component, a collection) is named. */
    private const array PAGE_TOOLS = ['update_page', 'trash_page', 'save_build', 'edit_build', 'build_from_html', 'insert_section', 'publish_build',
        'restore_build_version', 'discard_draft'];

    /**
     * Calls of write tools that delete, overwrite or send (3.3.2, N32): with claude_destructive = 0 they are refused like
     * a destructive tool. tool => the parameter that makes the call destructive ('' = the tool always overwrites), or a list of
     * them ('action=undo_promotion': that value). The tools read these parameters with !empty().
     */
    private const array DESTRUCTIVE_CALLS = ['save_redirect' => 'delete', 'save_part_variant' => 'delete', 'restore_item_version' => '', 'create_form_link' => 'send',
        'create_experiment' => ['auto_promote'], 'update_experiment' => ['auto_promote', 'action=undo_promotion']]; // auto_promote: the scheduler publishes later; undo_promotion publishes into the page

    /** The other build targets: with one of them the `id` does not name a page. */
    private const array OTHER_TARGETS = ['part', 'popup', 'component', 'collection'];

    /** The change log action of a call that only stops a mailing (Mcp\Server writes it); the hourly limit does not count it. */
    public const string STOP_ACTION = 'stop_newsletter';

    /**
     * Does this call only stop a mailing: pause_newsletter, or send_newsletter that takes the schedule back and asks for nothing else?
     * Anything that also says when, to whom or how many (or a parameter nobody knows) is treated like sending.
     *
     * @param array<string, mixed> $arguments
     */
    public static function onlyStops(string $tool, array $arguments): bool
    {
        if ($tool === 'pause_newsletter') {
            return true;
        }
        if ($tool !== 'send_newsletter' || empty($arguments['unschedule'])) {
            return false;
        }
        unset($arguments['id'], $arguments['unschedule'], $arguments['reason'], $arguments['confirmation'], $arguments['site']);

        return array_filter($arguments, fn (mixed $value): bool => $value !== null) === [];
    }

    /** The pages protected in the setting ("12, 15 18" – any separators). @return list<int> */
    public static function protectedPages(Settings $settings): array
    {
        preg_match_all('/\d+/', $settings->get('claude_protected_pages'), $m);

        return array_values(array_unique(array_filter(array_map('intval', $m[0]))));
    }

    /**
     * The page a tool call would change, by the tool name and its arguments, or null.
     *
     * @param array<string, mixed> $arguments
     */
    public static function targetPage(string $tool, array $arguments): ?int
    {
        // 3.3.2 (N31): another target counts only when the tools would use it – the same non-empty test as
        // Tools::loadBuildTarget ("popup": 0 still edits the page); update_page and trash_page have no other target
        if (!in_array($tool, self::PAGE_TOOLS, true) || (!in_array($tool, ['update_page', 'trash_page'], true) && self::otherTarget($arguments))) {
            return null;
        }
        $id = $arguments['id'] ?? null;

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    /**
     * Every page a call can affect (T-14): targetPage(), plus what reaches a page by another door – an experiment (a page tool on a live test's variant page; create: the page
     * and variant_page; update, promote, delete: the experiment's page and variant page; a build tool with the component that is
     * an experiment's variant B), and the access of a page (set_content_groups).
     *
     * @param array<string, mixed> $arguments the ids are row numbers (Mcp\PublicIds::in)
     * @return list<int>
     */
    public static function targetPages(Db $db, string $tool, array $arguments): array
    {
        $pages = [];
        $page = self::targetPage($tool, $arguments);
        if ($page !== null) {
            $pages[] = $page;
            // a draft or running page test shows this page (variant B) at the protected page's address
            foreach ($db->all("SELECT page_id FROM {experiments} WHERE variant_page_id = ? AND status IN ('draft', 'running')", [$page]) as $row) {
                $pages[] = (int) $row['page_id'];
            }
        }
        $id = is_numeric($arguments['id'] ?? null) ? (int) $arguments['id'] : 0;
        if ($tool === 'create_experiment') {
            foreach (['page', 'variant_page'] as $key) {
                $pages[] = is_numeric($arguments[$key] ?? null) ? (int) $arguments[$key] : 0;
            }
        } elseif (in_array($tool, ['update_experiment', 'promote_experiment_winner', 'delete_experiment'], true) && $id > 0) {
            $row = $db->one('SELECT page_id, variant_page_id FROM {experiments} WHERE experiment_id = ?', [$id]);
            $pages = array_merge($pages, [(int) ($row['page_id'] ?? 0), (int) ($row['variant_page_id'] ?? 0)]);
        } elseif (in_array($tool, ['save_component', 'delete_component'], true) || (in_array($tool, self::PAGE_TOOLS, true) && is_numeric($arguments['component'] ?? null))) {
            $component = in_array($tool, ['save_component', 'delete_component'], true) ? $id : (int) $arguments['component'];
            foreach ($component > 0 ? $db->all('SELECT page_id FROM {experiments} WHERE variant_component_id = ?', [$component]) : [] as $row) {
                $pages[] = (int) $row['page_id'];
            }
        } elseif ($tool === 'set_content_groups' && ($arguments['type'] ?? '') === 'page') {
            $pages[] = $id;
        }

        return array_values(array_unique(array_filter($pages)));
    }

    /** @param array<string, mixed> $arguments */
    private static function otherTarget(array $arguments): bool
    {
        foreach (self::OTHER_TARGETS as $key) {
            $value = $arguments[$key] ?? null;
            if (in_array($key, ['popup', 'component'], true) ? is_scalar($value) && (int) $value > 0 : $value !== null && $value !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Why the call is refused, or null when the guardrails allow it. $access is the tool's kind from Mcp\Catalog
     * (read | draft | write | destructive). The change limit counts what the signed-in person's Claude connections changed together.
     *
     * @param array<string, mixed> $arguments
     */
    public static function refusal(App $app, string $tool, string $access, array $arguments): ?string
    {
        if ($access === 'read' || self::onlyStops($tool, $arguments)) {
            return null;
        }
        $settings = $app->settings();
        foreach ((array) (self::DESTRUCTIVE_CALLS[$tool] ?? []) as $trigger) {
            [$key, $value] = explode('=', $trigger, 2) + [1 => null];
            if ($key === '' || ($value === null ? !empty($arguments[$key]) : ($arguments[$key] ?? null) === $value)) {
                $access = 'destructive';
            }
        }
        if ($access === 'destructive' && !$settings->bool('claude_destructive')) {
            return 'The site owner switched off deleting and discarding for AI connections (Settings → AI → Guardrails for the AI). Tell the user what you wanted to remove – they can do it in the admin.';
        }
        $page = array_values(array_intersect(self::targetPages($app->db(), $tool, $arguments), self::protectedPages($settings)))[0] ?? null;
        if ($page !== null) {
            return 'Page ' . $page . ' is protected from changes by AI connections (Settings → AI → Guardrails for the AI). Suggest the change to the user instead.';
        }
        $limit = $settings->int('claude_change_limit');
        if ($limit > 0 && (int) $app->db()->value("SELECT COUNT(*) FROM {change_log} WHERE module = 'claude' AND via <> '' AND action <> ? AND user_id = ? AND created_at > NOW() - INTERVAL 1 HOUR", [self::STOP_ACTION, $app->auth()->id()]) >= $limit) {
            return 'Your AI connections reached the limit of ' . $limit . ' changes an hour that the site owner set (Settings → AI → Guardrails for the AI). Stop here and tell the user what is done and what is left.';
        }

        return null;
    }

    /**
     * The same limits for the in-admin assistant (#31: the wizard and the builder's Ask box): the site owner's protected pages
     * and the change limit per hour (counted per person). Returns why the request is refused, or null. The assistant never
     * deletes (Builder\AskBox allows no delete operation unless claude_destructive is on).
     */
    public static function assistantRefusal(App $app, ?int $page = null): ?string
    {
        $settings = $app->settings();
        if ($page !== null && in_array($page, self::protectedPages($settings), true)) {
            return t('This page is protected from changes by the assistant (Settings → AI → Guardrails for the AI).');
        }
        $limit = $settings->int('claude_change_limit');
        $user = $app->auth()->id();
        if ($limit > 0 && (int) $app->db()->value("SELECT COUNT(*) FROM {change_log} WHERE module = 'assistant' AND action IN ('ask', 'wizard') AND user_id = ? AND created_at > ?",
            [$user, date('Y-m-d H:i:s', time() - 3600)]) >= $limit) {
            return t('You reached the limit of %d changes an hour that the site owner set (Settings → AI → Guardrails for the AI).', $limit);
        }

        return null;
    }

    /** The reason Claude gave for a change: one line of plain text, at most 255 characters ('' = none). */
    public static function reason(mixed $reason): string
    {
        return is_string($reason) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($reason))), 0, 255) : '';
    }
}
