<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Tests\History;

use PHPUnit\Framework\TestCase;
use SugarCraft\Readline\History\FileHistory;

/**
 * Short-write rollback on the append fast path (P2-10, ported from the
 * sugar-quickpick guard before that copy was deleted per the one-copy-kept
 * ruling).
 *
 * A partial fwrite rolls the file back to the length measured under the same
 * LOCK_EX and throws; persist-then-swap (finding 063) means memory never
 * advanced, so a caught throw leaves memory and disk agreeing. The rewrite
 * arm needs no rollback — it is atomic by construction (temp + rename).
 */
final class FileHistoryShortWriteTest extends TestCase
{
    private string $dir;
    private string $path;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/sugar_rl_shortwrite_' . \uniqid();
        mkdir($this->dir, 0700);
        $this->path = $this->dir . '/hist.jsonl';
        file_put_contents($this->path, "a\n");
    }

    protected function tearDown(): void
    {
        FileHistory::armWriteSeamForTests(null);
        foreach (glob($this->dir . '/*') ?: [] as $entry) {
            @unlink($entry);
        }
        @rmdir($this->dir);
    }

    public function testShortWriteRollsTheFileBackAndThrows(): void
    {
        FileHistory::armWriteSeamForTests(
            static fn ($fp, string $payload): int => fwrite($fp, substr($payload, 0, -1)),
        );

        $history = new FileHistory($this->path);

        try {
            $history->push('b');
            self::fail('a truncated append must fail loud');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('short write on history file', $e->getMessage());
        }

        self::assertSame("a\n", file_get_contents($this->path));
        self::assertSame(['a'], $history->entries());
    }

    /**
     * Finding 004, rewrite arm: the short-write law the append fast path has
     * run since P2-10 now covers rewriteLocked()'s temp legs too. A leg that
     * cannot be written whole never reaches the swap, so the target keeps the
     * bytes it had and the discarded temp leaves no litter behind.
     */
    public function testShortWriteInRewriteNeverReachesTheSwap(): void
    {
        file_put_contents($this->path, 'crash-fragment');    // refuses the append fast path
        FileHistory::armWriteSeamForTests(
            static fn ($fp, string $payload): int => (int) fwrite($fp, substr($payload, 0, -1)),
        );

        $history = new FileHistory($this->path, 0, $this->dir);

        try {
            $history->push('gamma');
            self::fail('a truncated rewrite leg must fail loud, not rename a half-written file into place');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('cannot replace history file', $e->getMessage());
        }

        self::assertSame('crash-fragment', file_get_contents($this->path), 'the swap never ran: the target keeps its bytes');
        self::assertSame([], $this->litter(), 'the refused temp is cleaned up');
        self::assertSame([], $history->entries(), 'persist-then-swap: memory never advanced');
    }

    /**
     * The bounded merge rewrite is the same promise: its format stamp is a
     * temp write like any other, and a short leg discards the temp before
     * anything can be renamed. setMaxHistory() rolls the cap back with the
     * failed commit, so the refused shrink leaves nothing adopted.
     */
    public function testShortWriteInBoundedRewriteKeepsCapAndFile(): void
    {
        $history = new FileHistory($this->path, 4, $this->dir);
        $history->push('x');

        FileHistory::armWriteSeamForTests(
            static fn ($fp, string $payload): int => (int) fwrite($fp, substr($payload, 0, -1)),
        );

        try {
            $history->setMaxHistory(1);
            self::fail('a truncated bounded rewrite must fail loud');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('cannot replace history file', $e->getMessage());
        }

        FileHistory::armWriteSeamForTests(null);

        self::assertSame("a\nx\n", file_get_contents($this->path), 'the file keeps every byte it had');

        $history->push('y');
        $history->push('z');
        self::assertCount(4, $history->entries(), 'the refused shrink never moved the live cap');
        self::assertSame("a\nx\ny\nz\n", file_get_contents($this->path), 'the store still writes through afterwards');
        self::assertSame([], $this->litter(), 'the refused temp is cleaned up');
    }

    /**
     * Everything in the scratch dir that is neither the history file nor its
     * lock sidecar — i.e. leftover temp files. The store's own name starts
     * with the temp prefix, so a bare `hist*` glob cannot tell them apart.
     *
     * @return list<string>
     */
    private function litter(): array
    {
        return \array_values(\array_filter(
            \glob($this->dir . '/*') ?: [],
            fn (string $file): bool => $file !== $this->path && $file !== $this->path . '.lock',
        ));
    }

    public function testUnarmedControlWritesThrough(): void
    {
        $history = new FileHistory($this->path);
        $history->push('b');

        self::assertSame("a\nb\n", file_get_contents($this->path));
        self::assertSame(['b', 'a'], $history->entries());
    }

    public function testDeferredBatchSurvivesAFailedFlushAndRetriesClean(): void
    {
        // Explicit unlimited: the append fast-path the seam replaces only
        // carries a deferred batch when no cap routes the flush through the
        // bounded merge rewrite (sr-S13 flipped the default cap).
        $history = new FileHistory($this->path, 0, deferWrites: true);
        $history->push('q1');
        $history->push('q2');

        FileHistory::armWriteSeamForTests(
            static fn ($fp, string $payload): int => fwrite($fp, substr($payload, 0, -2)),
        );

        try {
            $history->flush();
            self::fail('a truncated flush must fail loud');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('short write on history file', $e->getMessage());
        }

        self::assertSame("a\n", file_get_contents($this->path));

        FileHistory::armWriteSeamForTests(null);
        $history->flush();

        self::assertSame("a\nq1\nq2\n", file_get_contents($this->path));
    }
}
