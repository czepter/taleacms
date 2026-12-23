<?php

declare(strict_types=1);

namespace Talea\Tests\Site\JobsFleetFacts;

use Talea\Tests\Site\Support\Response;

/** For tests of what the page cache keeps while the database fails. The class is a SiteTestCase. */
trait PageCacheProbe
{
    /** Runs the test code while a column has another name, so the queries on the table fail. */
    private function whileUnreadable(string $table, string $column, callable $test): void
    {
        $this->site()->exec("ALTER TABLE $table RENAME COLUMN $column TO {$column}_x");
        try {
            $test();
        } finally {
            $this->site()->exec("ALTER TABLE $table RENAME COLUMN {$column}_x TO $column");
        }
    }

    private function visit(string $path): Response
    {
        return $this->site()->client()->get($path);
    }

    private function assertNotStored(string $path, string $message): void
    {
        $this->assertArrayNotHasKey('x-cache', $this->visit($path)->headers, "$message: the page is not kept in the cache");
    }

    private function assertStored(string $path, string $message): Response
    {
        $this->site()->clearPageCache();
        $this->visit($path);
        $again = $this->visit($path);
        $this->assertArrayHasKey('x-cache', $again->headers, "$message: the page is cached");

        return $again;
    }

    private function errorLog(): string
    {
        return (string) @file_get_contents($this->site()->path('storage/log/errors.log'));
    }
}
