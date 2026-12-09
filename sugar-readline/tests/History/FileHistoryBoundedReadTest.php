<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Tests\History;

use PHPUnit\Framework\TestCase;
use SugarCraft\Readline\History\FileHistory;

/**
 * Bounded-line law for FileHistory::load() (P2-10, ported from the
 * sugar-quickpick guard before that copy was deleted per the one-copy-kept
 * ruling).
 *
 * The read side never allocates a line buffer beyond the chunk window: a row
 * that fills READ_CHUNK_BYTES without a newline is drained undecoded, dropped
 * whole, and COUNTED — surfaced via droppedOversizedLines(), never silently.
 */
final class FileHistoryBoundedReadTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/sugar_rl_bounded_' . \uniqid();
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $entry) {
            @unlink($entry);
        }
        @rmdir($this->dir);
    }

    private function writeRaw(string $name, string $bytes): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $bytes);

        return $path;
    }

    public function testOversizedRowIsDroppedWholeAndCounted(): void
    {
        $body = "first\n" . str_repeat('X', 100000) . "\nlast\n";
        $path = $this->writeRaw('one.jsonl', $body);

        $history = new FileHistory($path);

        self::assertSame(['last', 'first'], $history->entries());
        self::assertSame(1, $history->droppedOversizedLines());
        self::assertSame($body, file_get_contents($path));
    }

    public function testTwoOversizedRowsCountTwo(): void
    {
        $path = $this->writeRaw(
            'two.jsonl',
            "one\n" . str_repeat('Y', 70000) . "\ntwo\n" . str_repeat('Z', 80000) . "\nend\n",
        );

        $history = new FileHistory($path);

        self::assertSame(['end', 'two', 'one'], $history->entries());
        self::assertSame(2, $history->droppedOversizedLines());
    }

    public function testUnterminatedOversizedTailCountsOneAndKeepsEarlierRows(): void
    {
        $path = $this->writeRaw('tail.jsonl', "ok\n" . str_repeat('W', 100000));

        $history = new FileHistory($path);

        self::assertSame(['ok'], $history->entries());
        self::assertSame(1, $history->droppedOversizedLines());
    }

    public function testRowsBelowTheWindowLoadIntactWithZeroDrops(): void
    {
        $path = $this->writeRaw('clean.jsonl', "short\n" . str_repeat('K', 60000) . "\ndone\n");

        $history = new FileHistory($path);

        self::assertSame(['done', str_repeat('K', 60000), 'short'], $history->entries());
        self::assertSame(0, $history->droppedOversizedLines());
    }

    public function testDropCountIsPerLoadPassNotAccumulated(): void
    {
        $path = $this->writeRaw('reset.jsonl', "a\n" . str_repeat('B', 90000) . "\nb\n");

        $first = new FileHistory($path);
        $second = new FileHistory($path);

        self::assertSame(1, $first->droppedOversizedLines());
        self::assertSame(1, $second->droppedOversizedLines());
    }
}
