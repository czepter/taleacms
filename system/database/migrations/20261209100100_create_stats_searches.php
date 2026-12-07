<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * What visitors search for on the site (Core\SearchStats): per day and term how often it was searched and how often it found nothing. The
 * term only – no address, no visitor; kept 400 days like the other statistics.
 */
final class CreateStatsSearches extends AbstractMigration
{
    public function change(): void
    {
        $this->table('stats_searches', ['id' => false, 'primary_key' => ['day', 'term']])
            ->addColumn('day', 'date', ['null' => false])
            ->addColumn('term', 'string', ['limit' => 100, 'null' => false, 'comment' => 'the query in the form of the search index (Core\\Search::normalize)'])
            ->addColumn('searches', 'integer', ['signed' => false, 'null' => false, 'default' => 0])
            ->addColumn('empty_searches', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => 'of the searches, those that found nothing'])
            ->create();
    }
}
