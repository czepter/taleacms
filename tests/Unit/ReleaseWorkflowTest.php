<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** .github/workflows/release.yml: the rights each job's token gets */
final class ReleaseWorkflowTest extends TestCase
{
    /** job => its permissions block, as written (a job's block sets every right it leaves out to none) */
    private const RIGHTS = [
        'test' => ['contents' => 'read', 'actions' => 'read'],
        'postgres' => ['contents' => 'read'],
        'sqlite' => ['contents' => 'read'],
        'meta' => ['contents' => 'read'],
        'build' => ['contents' => 'read', 'packages' => 'write'],
        'image' => ['packages' => 'write', 'id-token' => 'write'],
        'release' => ['contents' => 'write'],
    ];

    public function testWorkflowDefaultReadsOnly(): void
    {
        $this->assertSame(['contents' => 'read'], $this->block($this->workflow(), ''));
    }

    public function testEveryJobNamesItsOwnRights(): void
    {
        $jobs = $this->jobs();
        $this->assertSame(array_keys(self::RIGHTS), array_keys($jobs), 'a new job gets its own permissions block here');
        foreach ($jobs as $name => $body) {
            $this->assertSame(self::RIGHTS[$name], $this->block($body, '    '), "permissions of the job $name");
        }
    }

    public function testCheckoutsKeepNoToken(): void
    {
        foreach ($this->jobs() as $name => $body) {
            $lines = explode("\n", $body);
            foreach ($lines as $i => $line) {
                if (!str_contains($line, 'uses: actions/checkout@')) {
                    continue;
                }
                $with = $lines[$i + 1] ?? '';
                $this->assertMatchesRegularExpression('/^\s+with: \{.*persist-credentials: false.*\}$/', $with, "checkout in the job $name");
            }
        }
    }

    private function workflow(): string
    {
        return (string) file_get_contents(TALEA_ROOT . '/.github/workflows/release.yml');
    }

    /** @return array<string, string> job name => its lines */
    private function jobs(): array
    {
        $jobs = substr($this->workflow(), (int) strpos($this->workflow(), "\njobs:\n"));
        preg_match_all('/^  ([a-z][a-z0-9_-]*):\n(.*?)(?=^  [a-z]|\z)/ms', $jobs, $matches, PREG_SET_ORDER);
        $out = [];
        foreach ($matches as $match) {
            $out[$match[1]] = $match[2];
        }
        return $out;
    }

    /** @return array<string, string> the rights of the permissions block at this indentation, comments left out */
    private function block(string $text, string $indent): array
    {
        $this->assertSame(1, preg_match('/^' . $indent . 'permissions:\n((?:' . $indent . '  .*\n)+)/m', $text, $match), 'a permissions block');
        $rights = [];
        foreach (explode("\n", trim($match[1])) as $line) {
            if (preg_match('/^\s*([a-z-]+): (read|write|none)$/', $line, $right) === 1) {
                $rights[$right[1]] = $right[2];
            }
        }
        return $rights;
    }
}
