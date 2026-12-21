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
