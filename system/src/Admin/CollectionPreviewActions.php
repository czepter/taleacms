<?php

declare(strict_types=1);

namespace Talea\Admin;

use Talea\Builder\Collections as KolekceObsahu;
use Talea\Core\Preview;
use Talea\Core\Response;

/**
 * The preview link of a collection item that is not on the site (views/admin/collections/item.php, image/admin-forms.js). Used by
 * Admin\Modules\Collections; MCP makes the same link with preview_link and an item.
 */
trait CollectionPreviewActions
{
    /**
     * "Preview link" of an item that is not on the site: a signed link (Core\Preview target item:<public id>:<language>) that shows the item
     * as saved, with the published item template, to anyone who has it, for 1–7 days (Front\CollectionPages). image/admin-forms.js asks for JSON;
     * without the script the link comes back as a message.
     */
    protected function actionPreviewItem(): Response
    {
        $k = $this->request->isPost() ? KolekceObsahu::byId($this->db, $this->idParam('collection_id')) : null;
        $item = $k !== null ? $this->db->one('SELECT item_id, public_id, name, slug, language, visible FROM {collection_items} WHERE item_id = ? AND collection_id = ? AND deleted_at IS NULL', [$this->idParam('item_id', 'collection_items'), $k['collection_id']]) : null;
        $json = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        if ($k === null || $item === null || !$k['detail']) {
            $error = t($item === null ? 'The item does not exist.' : 'The collection has no item pages, so its items have no address to preview.');

            return $json ? Response::json(['ok' => false, 'error' => $error], $item === null ? 404 : 422)
                : $this->back($error, $item === null ? 'items' : 'item', $item === null ? ($k !== null ? ['id' => $k['public_id']] : []) : ['id' => $k['public_id'], 'item' => $item['public_id']], 'error');
        }
        $days = max(1, min(7, $this->request->postInt('days', 7)));
        $language = (string) $item['language'];
        $key = Preview::key($this->db, $this->app->settings(), Preview::itemTarget((string) $item['public_id'], $language), $days * 24 * 60);
        $link = $this->request->origin() . $this->app->url(($language !== '' ? $language . '/' : '') . $k['slug'] . '/' . $item['slug']) . '?preview_key=' . $key;
        ChangeLog::write($this->app, static::IDENT, 'preview shared', mb_substr((string) $item['name'], 0, 80) . ' (' . $days . ' d)');
        if ($json) {
            return Response::json(['ok' => true, 'link' => $link, 'valid_until' => time() + $days * 86400]);
        }

        return $this->back(t('The preview link: %s', $link), 'item', ['id' => $k['public_id'], 'item' => $item['public_id']]);
    }
}
