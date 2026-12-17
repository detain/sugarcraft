<?php

declare(strict_types=1);

/**
 * Guard for `scripts/test-merge-clover.php` (tooling-014).
 *
 * THE POINT OF THIS FILE is the repo's own checker doctrine, stated at the
 * two CI seats beside it in .github/workflows/ci.yml: "tools/tests/
 * OneTypePerFileToolTest.php guards the checker itself" and
 * "tools/tests/CrossFileTestTypesToolTest.php guards the checker". A checker
 * that only has a seat inside one expensive downstream job can rot silently —
 * until today `test-merge-clover.php` was verified ONLY by the candy-code
 * sharded-coverage step (`php scripts/test-merge-clover.php`, the line
 * immediately before `scripts/parallel-tests.sh` in ci.yml), a job that runs
 * on master pushes, not on every PR that touches the merger. This arm adds a
 * seat inside the fast guarded tools/tests suite; it does NOT replace the CI
 * step, which stays as the pre-flight that fails in seconds on real runs.
 *
 * WHY THE SUBPROCESS ROUTE RATHER THAN PORTING DOCTRINE CASES IN-SUITE (the
 * seat allows either): the self-check carries 69 hand-computed union
 * assertions over synthetic two-shard fixtures. Porting a subset would copy
 * the fixture XML into this file and fork it from the canonical copy — the
 * exact duplicated-fixture drift the façade law in AGENTS.md exists to
 * prevent. Subprocessing certifies the whole 69-check body from the suite,
 * pins the exit path AND the summary line (a self-check that stopped failing
 * loudly is the rot mode here), and adds one planted-corruption control of
 * its own: a merger whose fail-closed exit(2) became exit(0) must make the
 * self-check go red, proving the self-check is still wired to the verdict.
 *
 * HOW TO RUN: `phpunit --no-configuration tools/tests/` (CI), or locally
 * `sugar-core/vendor/bin/phpunit --no-configuration tools/tests/`.
 */

namespace SugarCraft\Tools\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/_bootstrap.php';

final class MergeCloverSelfCheckTest extends TestCase
{
    use TmpTree;

    /**
     * Census pin: the self-check's check count as measured at landing
     * (tooling-STEP-13). A new doctrine case in scripts/test-merge-clover.php
     * must re-pin the numeral here — the same convention the sibling guards
     * use for their figures, so a check that quietly stopped being counted
     * cannot pass.
     */
    private const SELF_CHECK_COUNT = 69;

    protected function setUp(): void
    {
        $this->tmpDir = $this->makeTmpTree('merge_clover_selfcheck_');
    }

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '') {
            $this->removeDir($this->tmpDir);
        }
    }

    public function testTheSelfCheckPassesFromTheSuite(): void
    {
        [$out, $err, $code] = $this->runScript(\dirname(__DIR__, 2) . '/scripts/test-merge-clover.php');

        $this->assertSame(0, $code, "self-check was red against the real merger:\nout: {$out}\nerr: {$err}");
        // The summary line is the CI-visible verdict; pin it byte-exact so a
        // self-check that printed something plausible but exited elsewhere,
        // or lost checks off the end, reddens here instead of riding green.
        $this->assertSame(
            "test-merge-clover: OK (" . self::SELF_CHECK_COUNT . " checks)",
            trim($out),
            "unexpected summary line (full stdout:\n{$out}\nstderr:\n{$err})"
        );
    }

    public function testPlantedCorruptionMakesTheSelfCheckFailClosed(): void
    {
        // Copy BOTH scripts into the fixture tree: the self-check resolves
        // the merger as `__DIR__ . '/merge-clover.php'`, so a pair sitting in
        // one tmp dir is fully self-contained and the real repo is untouched.
        $root = \dirname(__DIR__, 2);
        $merger = "{$this->tmpDir}/merge-clover.php";
        $selfCheck = "{$this->tmpDir}/test-merge-clover.php";
        copy("{$root}/scripts/merge-clover.php", $merger);
        copy("{$root}/scripts/test-merge-clover.php", $selfCheck);

        // The corruption: the fail-closed contract (merger header, "a missing
        // or unparseable shard clover exits 2 and writes nothing") downgraded
        // to a silent success. The first `exit(2)` in the merger is the
        // missing-shard branch the self-check's negative control drives.
        $src = (string) \file_get_contents($merger);
        $corrupt = \preg_replace('/exit\(2\);/', 'exit(0);', $src, 1);
        $this->assertNotSame($src, $corrupt, 'the planted corruption did not land — fixture is stale');
        \file_put_contents($merger, $corrupt);

        [$out, $err, $code] = $this->runScript($selfCheck);

        $this->assertNotSame(0, $code, "self-check passed over a merger that no longer fails closed:\nout: {$out}\nerr: {$err}");
        $this->assertStringContainsString('FAILED — missing shard clover exits 2', $err, "self-check reddened on the wrong leg:\nout: {$out}\nerr: {$err}");
    }

    public function testTheCiSeatStillRunsTheSelfCheck(): void
    {
        // This arm ADDS a seat, it does not replace one — the workflow step is
        // the seconds-cheap pre-flight on the real sharded run. If a future
        // workflow edit drops it, the suite gate says so on the PR that does.
        $yml = (string) \file_get_contents(\dirname(__DIR__, 2) . '/.github/workflows/ci.yml');

        $this->assertStringContainsString('php scripts/test-merge-clover.php', $yml, 'the candy-code coverage job no longer pre-flights the merger');
    }

    /**
     * @return array{0:string,1:string,2:int} stdout, stderr, exit code
     */
    private function runScript(string $path): array
    {
        $process = \proc_open(
            [\PHP_BINARY, $path],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);

        $out = (string) \stream_get_contents($pipes[1]);
        $err = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);

        return [$out, $err, \proc_close($process)];
    }
}
