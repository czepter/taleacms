<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the job dependency graph and conditions of .github/workflows/release.yml:
 * skipping the MySQL test job when CI already passed must not skip build, image or release,
 * a failing test or gate must never build an image, and a run without a built image must fail.
 */
#[CoversNothing]
final class ReleaseWorkflowTest extends TestCase
{
    private const WORKFLOW = TALEA_ROOT . '/.github/workflows/release.yml';

    /**
     * Parses top-level jobs from release.yml into their `needs`, `if`, and raw block text.
     *
     * @return array<string, array{needs: list<string>, if: ?string, raw: string}>
     */
    private function parseJobs(): array
    {
        $source = file_get_contents(self::WORKFLOW);
        $this->assertIsString($source);

        $lines = preg_split('/\R/', $source);
        $this->assertIsArray($lines);

        $inJobs = false;
        $current = null;
        /** @var array<string, list<string>> $blocks */
        $blocks = [];

        foreach ($lines as $line) {
            if (!$inJobs) {
                if (preg_match('/^jobs:\s*$/', $line) === 1) {
                    $inJobs = true;
                }
                continue;
            }
            if ($line !== '' && !str_starts_with($line, ' ') && !str_starts_with($line, '#')) {
                break;
            }
            if (preg_match('/^  ([a-zA-Z0-9_-]+):\s*$/', $line, $m) === 1) {
                $current = $m[1];
                $blocks[$current] = [];
                continue;
            }
            if ($current !== null) {
                $blocks[$current][] = $line;
            }
        }

        $jobs = [];
        foreach ($blocks as $name => $jobLines) {
            $needs = [];
            $if = null;
            $count = count($jobLines);
            for ($i = 0; $i < $count; $i++) {
                $line = $jobLines[$i];
                if (preg_match('/^    needs:\s*\[([^\]]+)\]\s*$/', $line, $m) === 1) {
                    $needs = array_values(array_filter(array_map('trim', explode(',', $m[1]))));
                } elseif (preg_match('/^    needs:\s*([a-zA-Z0-9_-]+)\s*$/', $line, $m) === 1) {
                    $needs = [$m[1]];
                } elseif (preg_match('/^    if:\s*(.*)$/', $line, $m) === 1) {
                    $val = trim($m[1]);
                    if (in_array($val, ['>', '>-', '|', '|-'], true)) {
                        $parts = [];
                        while ($i + 1 < $count && (str_starts_with($jobLines[$i + 1], '      ') || trim($jobLines[$i + 1]) === '')) {
                            $i++;
                            $trimmed = trim($jobLines[$i]);
                            if ($trimmed !== '') {
                                $parts[] = $trimmed;
                            }
                        }
                        $if = implode(' ', $parts);
                    } else {
                        // A plain YAML scalar starting with `!` would be parsed as a YAML tag.
                        $this->assertFalse(
                            str_starts_with($val, '!'),
                            "Job {$name} has an unquoted `if:` starting with `!` (invalid YAML tag)."
                        );
                        if (
                            (str_starts_with($val, '"') && str_ends_with($val, '"'))
                            || (str_starts_with($val, "'") && str_ends_with($val, "'"))
                        ) {
                            $val = substr($val, 1, -1);
                        }
                        $if = $val;
                    }
                }
            }
            $jobs[$name] = [
                'needs' => $needs,
                'if' => $if,
                'raw' => implode("\n", $jobLines),
            ];
        }

        return $jobs;
    }

    /**
     * Simulates GitHub Actions job scheduling over the parsed workflow graph.
     *
     * Without an explicit status-check function (`always()`, `failure()`, `cancelled()`, `success()`),
     * GitHub Actions implicitly requires `success()` across all transitive ancestor jobs — meaning any
     * skipped upstream job causes downstream jobs without an explicit status-check function to be skipped.
     *
     * @param array<string, array{needs: list<string>, if: ?string, raw: string}> $jobs
     * @param array<string, string> $outcomes Desired outcome (`success` | `failure` | `skipped` | `cancelled`) for jobs that run
     * @param array<string, array<string, string>> $outputs Job outputs keyed by job name
     * @return array<string, string> Final job result (`success` | `failure` | `skipped` | `cancelled`) per job
     */
    private function simulate(array $jobs, array $outcomes, array $outputs = [], bool $runCancelled = false): array
    {
        $results = [];
        $ancestorsCache = [];

        $getAncestors = function (string $job) use (&$getAncestors, $jobs, &$ancestorsCache): array {
            if (isset($ancestorsCache[$job])) {
                return $ancestorsCache[$job];
            }
            $all = [];
            foreach ($jobs[$job]['needs'] as $dep) {
                $all[$dep] = true;
                foreach ($getAncestors($dep) as $up) {
                    $all[$up] = true;
                }
            }
            return $ancestorsCache[$job] = array_keys($all);
        };

        foreach ($jobs as $name => $job) {
            $ancestors = $getAncestors($name);
            $allAncestorsSucceeded = true;
            foreach ($ancestors as $up) {
                if (($results[$up] ?? 'skipped') !== 'success') {
                    $allAncestorsSucceeded = false;
                    break;
                }
            }

            $expr = $job['if'];
            if ($expr === null) {
                $shouldRun = $allAncestorsSucceeded && !$runCancelled;
            } else {
                $normalized = preg_replace('/^\$\{\{\s*(.*?)\s*\}\}$/', '$1', trim($expr)) ?? trim($expr);
                $hasStatusFn = preg_match('/\b(always|success|failure|cancelled)\s*\(\s*\)/', $normalized) === 1;
                $evalExpr = $hasStatusFn ? $normalized : "success() && ({$normalized})";
                $shouldRun = $this->evalCondition($evalExpr, $job['needs'], $results, $outputs, $allAncestorsSucceeded, $runCancelled);
            }

            if (!$shouldRun) {
                $results[$name] = 'skipped';
                continue;
            }

            if ($name === 'verify') {
                $allBuilt = ($results['meta'] ?? '') === 'success'
                    && ($results['build'] ?? '') === 'success'
                    && ($results['image'] ?? '') === 'success'
                    && ($results['release'] ?? '') === 'success';
                $results[$name] = $allBuilt ? 'success' : 'failure';
                continue;
            }

            $results[$name] = $outcomes[$name] ?? 'success';
        }

        return $results;
    }

    /**
     * Evaluates a GitHub Actions boolean expression without eval(): supports `||`, `&&`, `!`,
     * parentheses, `==`, `!=`, string/bool literals, status functions, `needs.<job>.result`,
     * and `needs.<job>.outputs.<key>`.
     *
     * @param list<string> $directNeeds
     * @param array<string, string> $results
     * @param array<string, array<string, string>> $outputs
     */
    private function evalCondition(
        string $expr,
        array $directNeeds,
        array $results,
        array $outputs,
        bool $allAncestorsSucceeded,
        bool $runCancelled
    ): bool {
        $tokens = $this->tokenize($expr);
        $pos = 0;

        $resolveValue = function (string $tok) use ($directNeeds, $results, $outputs, $allAncestorsSucceeded, $runCancelled): string|bool {
            if (str_starts_with($tok, "'") && str_ends_with($tok, "'")) {
                return substr($tok, 1, -1);
            }
            if ($tok === 'always()') {
                return true;
            }
            if ($tok === 'cancelled()') {
                return $runCancelled;
            }
            if ($tok === 'success()') {
                return $allAncestorsSucceeded && !$runCancelled;
            }
            if ($tok === 'true') {
                return true;
            }
            if ($tok === 'false') {
                return false;
            }
            if (preg_match('/^needs\.([a-zA-Z0-9_-]+)\.outputs\.([a-zA-Z0-9_-]+)$/', $tok, $m) === 1) {
                $this->assertContains($m[1], $directNeeds, "Condition references output of non-needed job {$m[1]}");
                return $outputs[$m[1]][$m[2]] ?? '';
            }
            if (preg_match('/^needs\.([a-zA-Z0-9_-]+)\.result$/', $tok, $m) === 1) {
                $this->assertContains($m[1], $directNeeds, "Condition references result of non-needed job {$m[1]}");
                return $results[$m[1]] ?? 'skipped';
            }
            $this->fail("Unsupported token in release.yml condition: {$tok}");
        };

        $parseOr = null;
        $parsePrimary = null;
        $parsePrimary = function () use (&$tokens, &$pos, &$parseOr, &$parsePrimary, $resolveValue): bool {
            $tok = $tokens[$pos] ?? null;
            if ($tok === '!') {
                $pos++;
                return !$parsePrimary();
            }
            if ($tok === '(') {
                $pos++;
                $val = $parseOr();
                $this->assertSame(')', $tokens[$pos] ?? null, 'Missing closing parenthesis in release.yml condition');
                $pos++;
                return $val;
            }
            $this->assertIsString($tok, 'Unexpected end of release.yml condition');
            $left = $resolveValue($tok);
            $pos++;
            $op = $tokens[$pos] ?? null;
            if ($op === '==' || $op === '!=') {
                $pos++;
                $rightTok = $tokens[$pos] ?? null;
                $this->assertIsString($rightTok, 'Missing right-hand operand in release.yml condition');
                $right = $resolveValue($rightTok);
                $pos++;
                return $op === '==' ? $left === $right : $left !== $right;
            }
            return (bool) $left;
        };

        $parseAnd = function () use (&$tokens, &$pos, $parsePrimary): bool {
            $val = $parsePrimary();
            while (($tokens[$pos] ?? null) === '&&') {
                $pos++;
                $right = $parsePrimary();
                $val = $val && $right;
            }
            return $val;
        };

        $parseOr = function () use (&$tokens, &$pos, $parseAnd): bool {
            $val = $parseAnd();
            while (($tokens[$pos] ?? null) === '||') {
                $pos++;
                $right = $parseAnd();
                $val = $val || $right;
            }
            return $val;
        };

        $value = $parseOr();
        $this->assertSame(count($tokens), $pos, "Unparsed trailing tokens in release.yml condition: {$expr}");

        return $value;
    }

    /** @return list<string> */
    private function tokenize(string $expr): array
    {
        $pattern = "/\s*(&&|\|\||==|!=|[!()]|'[^']*'|[a-zA-Z0-9_.-]+(?:\(\))?)\s*/";
        $offset = 0;
        $length = strlen($expr);
        $tokens = [];

        while ($offset < $length) {
            if (preg_match($pattern, $expr, $m, 0, $offset) !== 1 || $m[0] === '') {
                $this->fail('Cannot tokenize release.yml condition near: ' . substr($expr, $offset));
            }
            $tokens[] = $m[1];
            $offset += strlen($m[0]);
        }

        return $tokens;
    }

    public function testBuildImageAndReleaseRunWhenCiAlreadyTested(): void
    {
        $jobs = $this->parseJobs();
        $results = $this->simulate($jobs, [], ['gate' => ['tested' => 'true']]);

        $this->assertSame('success', $results['gate']);
        $this->assertSame('skipped', $results['test']);
        $this->assertSame('success', $results['postgres']);
        $this->assertSame('success', $results['sqlite']);
        $this->assertSame('success', $results['meta']);
        $this->assertSame('success', $results['build']);
        $this->assertSame('success', $results['image']);
        $this->assertSame('success', $results['release']);
        $this->assertSame('success', $results['verify']);
    }

    public function testBuildImageAndReleaseRunWhenMysqlTestsRunAndPass(): void
    {
        $jobs = $this->parseJobs();
        $results = $this->simulate($jobs, [], ['gate' => ['tested' => 'false']]);

        $this->assertSame('success', $results['test']);
        $this->assertSame('success', $results['meta']);
        $this->assertSame('success', $results['build']);
        $this->assertSame('success', $results['image']);
        $this->assertSame('success', $results['release']);
        $this->assertSame('success', $results['verify']);
    }

    public function testFailingTestBlocksBuildAndMarksRunFailed(): void
    {
        $jobs = $this->parseJobs();

        foreach ([
            ['tested' => 'false', 'fail' => 'test'],
            ['tested' => 'false', 'fail' => 'postgres'],
            ['tested' => 'false', 'fail' => 'sqlite'],
            ['tested' => 'true', 'fail' => 'postgres'],
            ['tested' => 'true', 'fail' => 'sqlite'],
            ['tested' => 'true', 'fail' => 'gate'],
        ] as $case) {
            $results = $this->simulate(
                $jobs,
                [$case['fail'] => 'failure'],
                ['gate' => ['tested' => $case['tested']]]
            );

            $this->assertSame('skipped', $results['build'], "build must not run when {$case['fail']} fails");
            $this->assertSame('skipped', $results['image'], "image must not run when {$case['fail']} fails");
            $this->assertSame('skipped', $results['release'], "release must not run when {$case['fail']} fails");
            $this->assertContains('failure', $results, "workflow must fail when {$case['fail']} fails");
        }
    }

    public function testVerifyJobFailsRunWhenNoImageWasPublished(): void
    {
        $jobs = $this->parseJobs();

        $this->assertArrayHasKey('verify', $jobs, 'release.yml must include a final verify job');
        $this->assertSame(['meta', 'build', 'image', 'release'], $jobs['verify']['needs']);
        $this->assertStringContainsString('always()', (string) $jobs['verify']['if']);
        $this->assertStringContainsString('!cancelled()', (string) $jobs['verify']['if']);
        $this->assertStringContainsString('needs.image.outputs.digest', $jobs['verify']['raw']);

        // If any publishing stage is silently skipped without failing, verify must fail the run.
        foreach (['meta', 'build', 'image', 'release'] as $skippedStage) {
            $results = $this->simulate($jobs, [$skippedStage => 'skipped'], ['gate' => ['tested' => 'true']]);
            $this->assertSame('failure', $results['verify'], "verify must fail when {$skippedStage} is skipped");
        }
    }

    public function testCancelledRunDoesNotRunBuildOrVerify(): void
    {
        $jobs = $this->parseJobs();
        $results = $this->simulate($jobs, [], ['gate' => ['tested' => 'true']], runCancelled: true);

        $this->assertSame('skipped', $results['build']);
        $this->assertSame('skipped', $results['image']);
        $this->assertSame('skipped', $results['release']);
        $this->assertSame('skipped', $results['verify']);
    }
}
