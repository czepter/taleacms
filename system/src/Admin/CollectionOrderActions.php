<?php

declare(strict_types=1);

namespace Talea\Admin;

use Talea\Builder\Collections as KolekceObsahu;
use Talea\Core\Response;

/**
 * The order of collection items, typed in the list and saved with one button. Used by Admin\Modules\Collections.
 */
trait CollectionOrderActions
{
    /**
     * The order numbers typed right in the list, saved with one button. Only numbers that differ are written, to items of
     * this collection outside the trash; a role that does not publish moves hidden items only. The content stays as it
     * was, so neither updated_at (it would mark the translations as outdated) nor a version is written.
     */
    protected function actionSaveOrder(): Response
    {
        $k = $this->request->isPost() ? KolekceObsahu::byId($this->db, $this->idParam('collection_id')) : null;
        if ($k === null) {
            return $this->back();
        }
        $posted = self::postedOrder($_POST['order'] ?? null);
        $this->db->preloadInternalIds('collection_items', array_keys($posted));
        $wanted = [];
        foreach ($posted as $uuid => $number) {
            $itemId = $this->db->internalId('collection_items', $uuid);
            if ($itemId > 0) {
                $wanted[$itemId] = $number;
            }
        }
        $rows = [];
        foreach (array_chunk(array_keys($wanted), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->db->all("SELECT item_id, sort_order, visible, publish_at FROM {collection_items} WHERE item_id IN ({$in}) AND collection_id = ? AND deleted_at IS NULL", [...$chunk, $k['collection_id']]) as $row) {
                $rows[(int) $row['item_id']] = $row;
            }
        }
        $changed = 0;
        foreach ($wanted as $itemId => $number) {
            $p = $rows[$itemId] ?? null;
            if ($p === null || (int) $p['sort_order'] === $number || self::publishedRefusal($this->app->auth(), $p) !== null) {
                continue;
            }
            $this->db->update('collection_items', ['sort_order' => $number], ['item_id' => $itemId]);
            $changed++;
        }
        // back to the list as it was filtered
        $list = ['id' => $k['public_id']];
        foreach (['language', ...array_map(fn (array $f): string => 'field_' . $f['key'], $k['fields'])] as $name) {
            if ($this->request->get($name) !== '') {
                $list[$name] = $this->request->get($name);
            }
        }
        if ($changed === 0) {
            return $this->back('No order number was changed.', 'items', $list, 'error');
        }
        \Talea\Front\Cache::clear();

        return $this->back('The order of the items was saved.', 'items', $list);
    }

    /**
     * The order fields of the list (order[<item public id>] = number), within the limits of the item form. An emptied field
     * or one that is not a whole number is left out: it changes nothing.
     *
     * @return array<string, int>
     */
    public static function postedOrder(mixed $posted): array
    {
        $order = [];
        foreach (is_array($posted) ? $posted : [] as $uuid => $value) {
            if (is_string($value) && preg_match('/^-?\d{1,9}$/D', trim($value))) {
                $order[(string) $uuid] = max(-9999, min(9999, (int) trim($value)));
            }
        }

        return $order;
    }
}
