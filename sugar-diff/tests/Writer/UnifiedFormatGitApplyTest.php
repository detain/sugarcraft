<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests\Writer;

use PHPUnit\Framework\TestCase;
use SugarCraft\Diff\Diff;
use SugarCraft\Diff\DiffOptions;
use SugarCraft\Diff\Patch;
use SugarCraft\Diff\Writer\UnifiedFormat;

/**
 * Apply-oracle legs for sugar-diff-003: the creation and deletion patches the
 * {@see DiffOptions::gitStyle()} preset emits must be `git apply`-shapable —
 * git's own bytes for a created or deleted file. The dev-null pair the preset
 * emits is what candy-git had to hand-forge around (Git.php:723-726); here
 * the library emits it and the live binaries vouch for it. The ported
 * dev-null-free shape is pinned alongside: measured on git 2.43 the apply
 * binaries RESCUE it (a `@@ -0,0` range makes `git apply` create the target
 * whatever the old label claims), so the finding's divergence is in the
 * header's assertion of an old file that never existed — a lie `diff -u` and
 * `git diff` never tell — not in every tool's willingness to tolerate one.
 *
 * Scope of the apply legs: the hunks-bearing creation and deletion. The
 * hunk-less empty-file creation envelope (headers only) is deliberately NOT
 * offered to `git apply` — measured against git 2.43 it refuses a patch with
 * no hunk ("No valid patches in input") and prints no `--- /dev/null` pair at
 * all for a zero-line creation, so that envelope is the label-list shape for
 * viewers and staging lists, pinned as bytes in UnifiedFormatTest.
 *
 * Binaries are probed, not assumed: a missing tool skips its legs loudly
 * rather than false-green (the GnuTieApplyOracleTest discipline).
 */
final class UnifiedFormatGitApplyTest extends TestCase
{
    private const GIT_BINARY = '/usr/bin/git';
    private const PATCH_BINARY = '/usr/bin/patch';

    private const NEW_BYTES = "l1\nl2\nl3\n";
    private const OLD_BYTES = "d1\nd2\n";

    public function test_the_creation_patch_round_trips_through_the_parser(): void
    {
        $patch = $this->creationPatch();

        $parsed = Patch::fromRaw($patch);

        $this->assertSame(1, $parsed->hunks());
        $this->assertFalse($parsed->truncated());
        $this->assertSame($patch, $parsed->toPatch(), 'the git-shaped creation survives parse/print');
    }

    public function test_the_deletion_patch_round_trips_through_the_parser(): void
    {
        $patch = $this->deletionPatch();

        $parsed = Patch::fromRaw($patch);

        $this->assertSame(1, $parsed->hunks());
        $this->assertFalse($parsed->truncated());
        $this->assertSame($patch, $parsed->toPatch(), 'the git-shaped deletion survives parse/print');
    }

    public function test_git_apply_check_accepts_the_creation_patch(): void
    {
        $dir = self::scratchDir();
        try {
            file_put_contents($dir . '/p.patch', $this->creationPatch());
            $this->assertRunsCleanly($this->gitApply($dir, 'p.patch', check: true), 'git apply --check');
        } finally {
            self::removeDir($dir);
        }
    }

    public function test_git_apply_creates_the_file_byte_exact(): void
    {
        $dir = self::scratchDir();
        try {
            file_put_contents($dir . '/p.patch', $this->creationPatch());
            $this->assertRunsCleanly($this->gitApply($dir, 'p.patch'), 'git apply');
            $this->assertSame(self::NEW_BYTES, @file_get_contents($dir . '/fresh.txt'));
        } finally {
            self::removeDir($dir);
        }
    }

    public function test_git_apply_check_accepts_the_deletion_patch(): void
    {
        $dir = self::scratchDir();
        try {
            file_put_contents($dir . '/gone.txt', self::OLD_BYTES);
            file_put_contents($dir . '/p.patch', $this->deletionPatch());
            $this->assertRunsCleanly($this->gitApply($dir, 'p.patch', check: true), 'git apply --check');
        } finally {
            self::removeDir($dir);
        }
    }

    public function test_git_apply_removes_the_deleted_file(): void
    {
        $dir = self::scratchDir();
        try {
            file_put_contents($dir . '/gone.txt', self::OLD_BYTES);
            file_put_contents($dir . '/p.patch', $this->deletionPatch());
            $this->assertRunsCleanly($this->gitApply($dir, 'p.patch'), 'git apply');
            $this->assertFileDoesNotExist($dir . '/gone.txt');
        } finally {
            self::removeDir($dir);
        }
    }

    public function test_the_dev_null_free_default_is_rescued_by_git_apply_and_says_so_in_its_header(): void
    {
        // Disclosure pin (measured git 2.43 / patch 2.7.6, the probe recorded
        // in the landing commit): the ported creation header APPLIES because
        // the `@@ -0,0` range tells git apply to create the target regardless
        // of what the old label asserts. The preset's reason to exist is the
        // header's TRUTH (git-shaped bytes for a git-shaped event), not a
        // tool-acceptance gap — pinning the rescue keeps that distinction
        // from drifting back into folklore either way.
        $dir = self::scratchDir();
        try {
            $patch = UnifiedFormat::write(Diff::compute('', self::NEW_BYTES), 'fresh.txt');
            $this->assertStringStartsWith("--- a/fresh.txt\n+++ b/fresh.txt\n@@ -0,0", $patch);
            file_put_contents($dir . '/p.patch', $patch);
            $this->assertRunsCleanly($this->gitApply($dir, 'p.patch', check: true), 'git apply --check');
            $this->assertRunsCleanly(
                $this->gnuPatchDryRun($dir, 'fresh.txt', 'p.patch'),
                'patch --dry-run',
            );
        } finally {
            self::removeDir($dir);
        }
    }

    public function test_gnu_patch_dry_run_accepts_the_creation_shape(): void
    {
        $dir = self::scratchDir();
        try {
            file_put_contents($dir . '/p.patch', $this->creationPatch());
            // GNU patch takes an absent target as the empty old side.
            $this->assertRunsCleanly(
                $this->gnuPatchDryRun($dir, 'fresh.txt', 'p.patch'),
                'patch --dry-run',
            );
        } finally {
            self::removeDir($dir);
        }
    }

    public function test_gnu_patch_dry_run_accepts_the_deletion_shape(): void
    {
        $dir = self::scratchDir();
        try {
            file_put_contents($dir . '/gone.txt', self::OLD_BYTES);
            file_put_contents($dir . '/p.patch', $this->deletionPatch());
            $this->assertRunsCleanly(
                $this->gnuPatchDryRun($dir, 'gone.txt', 'p.patch'),
                'patch --dry-run',
            );
        } finally {
            self::removeDir($dir);
        }
    }

    private function creationPatch(): string
    {
        return UnifiedFormat::write(Diff::compute('', self::NEW_BYTES, DiffOptions::gitStyle()), 'fresh.txt');
    }

    private function deletionPatch(): string
    {
        return UnifiedFormat::write(Diff::compute(self::OLD_BYTES, '', DiffOptions::gitStyle()), 'gone.txt');
    }

    /**
     * `git apply` on $dir; `check: true` runs the --check leg.
     *
     * @return array{0:int,1:string,2:string} rc, stdout, stderr
     */
    private function gitApply(string $dir, string $patchFile, bool $check = false): array
    {
        if (!is_file(self::GIT_BINARY)) {
            $this->markTestSkipped('git is not installed at ' . self::GIT_BINARY);
        }

        $argv = [self::GIT_BINARY, 'apply'];
        if ($check) {
            $argv[] = '--check';
        }
        $argv[] = $patchFile;

        return self::spawn($argv, $dir);
    }

    /** @return array{0:int,1:string,2:string} rc, stdout, stderr */
    private function gnuPatchDryRun(string $dir, string $target, string $patchFile): array
    {
        if (!is_file(self::PATCH_BINARY)) {
            $this->markTestSkipped('GNU patch is not installed at ' . self::PATCH_BINARY);
        }

        return self::spawn([self::PATCH_BINARY, '--quiet', '--dry-run', $target, $patchFile], $dir);
    }

    /**
     * One child with its pipes drained. No verdict here: the refusal arm
     * consumes a non-zero rc too, so each caller asserts the rc IT expects,
     * with the captured streams in its failure message.
     *
     * @param list<string> $argv
     *
     * @return array{0:int,1:string,2:string} rc, stdout, stderr
     */
    private static function spawn(array $argv, string $dir): array
    {
        $descriptors = [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']];
        $process = proc_open($argv, $descriptors, $pipes, $dir);
        self::assertIsResource($process, 'oracle binary must start: ' . $argv[0]);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    /** @param array{0:int,1:string,2:string} $result */
    private function assertRunsCleanly(array $result, string $label): void
    {
        [$rc, $stdout, $stderr] = $result;

        $this->assertSame(0, $rc, "$label must accept the emitted patch; rc=$rc stdout=$stdout stderr=$stderr");
    }

    private static function scratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/sugar-diff-gitapply-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o700, true);

        return $dir;
    }

    private static function removeDir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
}
