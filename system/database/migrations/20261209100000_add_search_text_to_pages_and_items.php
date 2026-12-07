<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;
use Talea\Core\MigrationSupport;

/**
 * A stored search text for pages and collection items (as news have had): the text in lowercase without diacritics, filled by publishing
 * and saving and, for what was there before, by the background fill (Core\Search::complete – NULL means "not indexed yet"). The folding
 * got wider (ł ę ą ğ ş ı ă ș ț …, Cyrillic, Greek and CJK letters stay), so the news index is emptied too and filled again. Pages whose
 * published build hides elements behind a display condition get their text from the build again (the fill does it; Build::asText no
 * longer reads what a condition hides).
 */
final class AddSearchTextToPagesAndItems extends AbstractMigration
{
    public function up(): void
    {
        foreach (['pages', 'collection_items'] as $table) {
            $this->table($table)
                ->addColumn('search_text', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => true, 'comment' => 'text without diacritics for the site search (Core\\Search); NULL = not indexed yet'])
                ->update();
            MigrationSupport::addFulltext($this, $table, 'ft_' . $table . '_search_text', ['search_text']);
        }
        $this->getUpdateBuilder()
            ->update((string) $this->getAdapter()->getOption('table_prefix') . 'news')
            ->set('search_text', null)
            ->execute();
    }

    public function down(): void
    {
        foreach (['pages', 'collection_items'] as $table) {
            $this->table($table)->removeColumn('search_text')->update();
        }
    }
}
