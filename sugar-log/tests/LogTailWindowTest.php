<?php

declare(strict_types=1);

namespace SugarCraft\Log\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Log\LogTailWindow;
use SugarCraft\Log\Support\ExactRead;
use SugarCraft\Log\Tests\Support\CountingReadStream;
use SugarCraft\Log\Tests\Support\ShortReadStream;
use SugarCraft\Log\Tests\Support\StderrNoticeCapture;

/**
 * Pins the rules LogTailWindow shares with candy-code's server log tail
 * (`candy-code/src/Server/LogTail.php`): blank lines kept and counted, the
 * offset is the file size, the read is capped at the window with its first
 * line dropped, carriage returns stay, and a path that cannot be opened is
 * no lines at offset 0.
 */
final class LogTailWindowTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/sugar-log-tailwindow-' . \getmypid() . '-' . \spl_object_id($this);
        \mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (\scandir($this->dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $this->dir . '/' . $entry;
            @\chmod($path, 0700);
            \is_dir($path) && !\is_link($path) ? @\rmdir($path) : @\unlink($path);
        }
        @\rmdir($this->dir);
    }

    private function file(string $name, string $bytes): string
    {
        $path = $this->dir . '/' . $name;
        \file_put_contents($path, $bytes);

        return $path;
    }

    public function testNewUsesTheServerLogTailWindow(): void
    {
        $tail = LogTailWindow::new('/some/log');

        self::assertSame('/some/log', $tail->path);
        self::assertSame(256 * 1024, LogTailWindow::WINDOW_BYTES);
        self::assertSame(LogTailWindow::WINDOW_BYTES, $tail->windowBytes);
    }

    public function testBlankAndWhitespaceOnlyLinesAreKeptAndCountTowardN(): void
    {
        $path = $this->file('blank.log', "a\n\n  \n\t\nb\n");

        self::assertSame([['', '  ', "\t", 'b'], 10], LogTailWindow::new($path)->lines(4));
        self::assertSame([["\t", 'b'], 10], LogTailWindow::new($path)->lines(2));
        self::assertSame([['a', '', '  ', "\t", 'b'], 10], LogTailWindow::new($path)->lines(50));
    }

    public function testTrailingNewlinesAtTheEndOfTheFileAreNotLines(): void
    {
        $path = $this->file('trailing.log', "a\nb\n\n\n");

        self::assertSame([['a', 'b'], 6], LogTailWindow::new($path)->lines(10));
    }

    public function testOffsetIsTheFileSizeWhateverNIs(): void
    {
        $bytes = "one\ntwo\nthree\n";
        $path = $this->file('offset.log', $bytes);

        foreach ([0, 1, 2, 3, 99] as $n) {
            [, $offset] = LogTailWindow::new($path)->lines($n);
            self::assertSame(\strlen($bytes), $offset, "n = $n");
        }
    }

    public function testOffsetCoversAFinalLineStillMissingItsNewline(): void
    {
        $path = $this->file('partial.log', "a\nb");

        self::assertSame([['a', 'b'], 3], LogTailWindow::new($path)->lines(5));
        self::assertSame([['b'], 3], LogTailWindow::new($path)->lines(1));
    }

    public function testZeroLinesAnswersNoLinesButStillTheOffset(): void
    {
        $path = $this->file('zero.log', "a\nb\n");

        self::assertSame([[], 4], LogTailWindow::new($path)->lines(0));
    }

    public function testWindowDropsTheFirstPartialLine(): void
    {
        // 15 bytes; a 7-byte window starts at byte 8, inside "bbbb".
        $path = $this->file('window.log', "aaaa\nbbbb\ncccc\n");

        self::assertSame([['cccc'], 15], LogTailWindow::new($path)->withWindowBytes(7)->lines(10));
    }

    public function testWindowStartingOnALineBoundaryStillDropsItsFirstLine(): void
    {
        // A 10-byte window starts at byte 5, exactly the start of "bbbb". The
        // server log tail drops that line too; one byte more would be needed
        // to tell it is whole.
        $path = $this->file('aligned.log', "aaaa\nbbbb\ncccc\n");

        self::assertSame([['cccc'], 15], LogTailWindow::new($path)->withWindowBytes(10)->lines(10));
    }

    public function testWindowCoveringTheWholeFileKeepsTheFirstLine(): void
    {
        $path = $this->file('whole.log', "aaaa\nbbbb\ncccc\n");

        self::assertSame([['aaaa', 'bbbb', 'cccc'], 15], LogTailWindow::new($path)->withWindowBytes(15)->lines(10));
        self::assertSame([['aaaa', 'bbbb', 'cccc'], 15], LogTailWindow::new($path)->withWindowBytes(1000)->lines(10));
    }

    public function testWindowWithNoNewlineAnswersNoLines(): void
    {
        $path = $this->file('oneline.log', \str_repeat('x', 100) . "\n");

        self::assertSame([[], 101], LogTailWindow::new($path)->withWindowBytes(20)->lines(10));
    }

    public function testDefaultWindowCapsTheRead(): void
    {
        // One line longer than the default window, then a short one: read in
        // full, the long line would come back; read through the window, its
        // start lies outside, so it is the dropped partial line.
        $long = \str_repeat('x', LogTailWindow::WINDOW_BYTES + 1024);
        $path = $this->file('big.log', "first\n" . $long . "\nlast\n");

        [$lines, $offset] = LogTailWindow::new($path)->lines(10);

        self::assertSame(['last'], $lines);
        self::assertSame(\strlen($long) + 12, $offset);
    }

    public function testDefaultWindowKeepsLinesWhollyInsideIt(): void
    {
        $line = \str_repeat('y', 1023);
        $count = (int) (LogTailWindow::WINDOW_BYTES / 1024) + 10;
        $path = $this->file('many.log', \str_repeat($line . "\n", $count));

        [$lines] = LogTailWindow::new($path)->lines(1000);

        // The window holds exactly 256 whole 1024-byte lines; the first is
        // dropped as the window's first line.
        self::assertCount((int) (LogTailWindow::WINDOW_BYTES / 1024) - 1, $lines);
        self::assertSame([$line], \array_values(\array_unique($lines)));
    }

    public function testTrailingCarriageReturnIsKept(): void
    {
        $path = $this->file('crlf.log', "a\r\nb\r\n\r\nc\r");

        self::assertSame([["a\r", "b\r", "\r", "c\r"], 10], LogTailWindow::new($path)->lines(10));
    }

    public function testEmptyFileHasNoLinesAtOffsetZero(): void
    {
        $path = $this->file('empty.log', '');

        self::assertSame([[], 0], LogTailWindow::new($path)->lines(10));
    }

    public function testFileOfOnlyNewlinesHasNoLines(): void
    {
        $path = $this->file('newlines.log', "\n\n\n");

        self::assertSame([[], 3], LogTailWindow::new($path)->lines(10));
    }

    public function testMissingFileHasNoLinesAtOffsetZero(): void
    {
        self::assertSame([[], 0], LogTailWindow::new($this->dir . '/absent.log')->lines(10));
    }

    public function testExistingFileThatCannotBeOpenedHasNoLinesAtOffsetZero(): void
    {
        $path = $this->file('locked.log', "secret\n");
        \chmod($path, 0000);
        \clearstatcache(true, $path);
        if (\is_readable($path)) {
            self::markTestSkipped('This user can read a mode 0000 file (root), so the open cannot fail.');
        }

        self::assertSame([[], 0], LogTailWindow::new($path)->lines(10));
    }

    public function testDirectoryHasNoLinesAtOffsetZero(): void
    {
        \mkdir($this->dir . '/sub');

        self::assertSame([[], 0], LogTailWindow::new($this->dir . '/sub')->lines(10));
    }

    public function testFifoIsNeverOpened(): void
    {
        if (!\function_exists('posix_mkfifo')) {
            self::markTestSkipped('posix_mkfifo is not available.');
        }
        $path = $this->dir . '/pipe';
        self::assertTrue(\posix_mkfifo($path, 0600));

        // Opening a fifo with no writer blocks, so reaching the assertion at
        // all shows it was refused before the open.
        self::assertSame([[], 0], LogTailWindow::new($path)->lines(10));
    }

    public function testSymlinkToARegularFileIsRefusedNotFollowed(): void
    {
        $target = $this->file('target.log', "a\nb\n");
        $link = $this->dir . '/link.log';
        \symlink($target, $link);

        self::assertSame([[], 0], LogTailWindow::new($link)->lines(10));
    }

    public function testNegativeCountThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('-1');

        LogTailWindow::new($this->dir . '/absent.log')->lines(-1);
    }

    public function testNonPositiveWindowThrows(): void
    {
        foreach ([0, -5] as $bytes) {
            try {
                LogTailWindow::new('/some/log')->withWindowBytes($bytes);
                self::fail("withWindowBytes($bytes) should throw");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString((string) $bytes, $e->getMessage());
            }
        }
    }

    public function testWithWindowBytesReturnsANewInstance(): void
    {
        $tail = LogTailWindow::new('/some/log');
        $smaller = $tail->withWindowBytes(64);

        self::assertNotSame($tail, $smaller);
        self::assertSame(LogTailWindow::WINDOW_BYTES, $tail->windowBytes);
        self::assertSame(64, $smaller->windowBytes);
        self::assertSame('/some/log', $smaller->path);
    }

    public function testWithPathReturnsANewInstance(): void
    {
        $tail = LogTailWindow::new('/some/log')->withWindowBytes(64);
        $moved = $tail->withPath('/other/log');

        self::assertNotSame($tail, $moved);
        self::assertSame('/some/log', $tail->path);
        self::assertSame('/other/log', $moved->path);
        self::assertSame(64, $moved->windowBytes);
    }

    public function testReadingDoesNotChangeTheInstance(): void
    {
        $path = $this->file('stable.log', "a\nb\n");
        $tail = LogTailWindow::new($path)->withWindowBytes(3);
        $before = clone $tail;

        $tail->lines(10);

        self::assertEquals($before, $tail);
    }

    public function testLinesReadBackThroughARotatedGeneration(): void
    {
        $older = $this->file('rot.log.1', "a1\na2\n");
        $this->assertSame($older !== '', true, 'the generation fixture exists');

        $current = $this->file('rot.log', "b\n");

        self::assertSame([['a1', 'a2', 'b'], 2], LogTailWindow::new($current)->lines(3));
        self::assertSame([['a2', 'b'], 2], LogTailWindow::new($current)->lines(2));
    }

    public function testGenerationWalkStopsAtTheFirstMissingGeneration(): void
    {
        $this->file('gap.log.2', "far\n");
        $current = $this->file('gap.log', "here\n");

        // `.1` was never kept (or is beyond the ceiling): the walk stops at
        // the first missing generation rather than skipping ahead to `.2`.
        self::assertSame([['here'], 5], LogTailWindow::new($current)->lines(3));
    }

    public function testWindowRuleDropsHeadLineOfAGenerationTheSameWay(): void
    {
        $this->file('big.log.1', "head\nmid\ntail\n");
        $current = $this->file('big.log', "now\n");

        // The 6-byte window into the generation starts at its byte 8 (the
        // newline ending 'mid'), so the partial head row is dropped exactly
        // as it is for the current file: only 'tail' survives.
        self::assertSame(
            [['tail', 'now'], 4],
            LogTailWindow::new($current)->withWindowBytes(6)->lines(3),
        );
    }

    public function testWithMaxGenerationsReturnsANewInstance(): void
    {
        $tail = LogTailWindow::new('/some/log');
        $capped = $tail->withMaxGenerations(2);

        self::assertNotSame($tail, $capped);
        self::assertSame(\PHP_INT_MAX, $tail->maxGenerations);
        self::assertSame(2, $capped->maxGenerations);
        self::assertSame('/some/log', $capped->path);
        self::assertSame(LogTailWindow::WINDOW_BYTES, $capped->windowBytes);
    }

    public function testWithMaxGenerationsRejectsANegativeCeiling(): void
    {
        try {
            LogTailWindow::new('/some/log')->withMaxGenerations(-1);
            self::fail('withMaxGenerations(-1) should throw');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('-1', $e->getMessage());
        }
    }

    public function testMaxGenerationsBoundsTheWalkFromTheCurrentFile(): void
    {
        $this->file('keep.log.2', "deep\n");
        $this->file('keep.log.1', "mid\n");
        $current = $this->file('keep.log', "now\n");

        self::assertSame(
            [['mid', 'now'], 4],
            LogTailWindow::new($current)->withMaxGenerations(1)->lines(3),
        );
        self::assertSame(
            [['deep', 'mid', 'now'], 4],
            LogTailWindow::new($current)->withMaxGenerations(2)->lines(3),
        );
        // 0 is the shape before SL-ROT-1: the current file alone.
        self::assertSame(
            [['now'], 4],
            LogTailWindow::new($current)->withMaxGenerations(0)->lines(3),
        );
        self::assertSame([['deep', 'mid', 'now'], 4], LogTailWindow::new($current)->lines(3));
    }

    public function testMaxGenerationsCeilingKeepsAForgottenGenerationUnread(): void
    {
        $this->file('wall.log.3', "gone\n");
        $this->file('wall.log.2', "deep\n");
        $this->file('wall.log.1', "mid\n");
        $current = $this->file('wall.log', "now\n");

        // Asking past the ceiling still does not reach past it: `.3` is a
        // generation the writer's retention policy no longer keeps.
        self::assertSame(
            [['deep', 'mid', 'now'], 4],
            LogTailWindow::new($current)->withMaxGenerations(2)->lines(10),
        );
    }

    /**
     * [SL-034] shape: both windowed read sites go through the shared
     * exact-read loop, and the loop lives in exactly one place in src/.
     * The raw `(string) stream_get_contents(...)` shape (which hid a false
     * answer as '') must not return to LogTailWindow, and LogReader's
     * private readExactly must stay a delegation, not a second copy.
     */
    public function testTheWindowedReadsUseTheSharedExactReadLoopNotARawCast(): void
    {
        $tail = $this->ownSource('src/LogTailWindow.php');
        self::assertStringNotContainsString('stream_get_contents', $tail);
        self::assertSame(2, substr_count($tail, 'ExactRead::read('), 'both window sites must read through the helper');

        $reader = $this->ownSource('src/LogReader.php');
        self::assertStringContainsString('ExactRead::read($handle, $length)', $reader);
        self::assertStringNotContainsString('while (\strlen($bytes) < $length)', $reader);

        $loop = $this->ownSource('src/Support/ExactRead.php');
        self::assertStringContainsString('while (\strlen($bytes) < $length)', $loop);
    }

    /**
     * [SL-034] helper contract on a real handle: the budget is exact, a
     * zero length answers '', and a stream with fewer bytes than asked
     * answers what it has (the truncation law LogReader always applied).
     */
    public function testTheSharedHelperAnswersTheBudgetAndHonoursTruncation(): void
    {
        $path = $this->file('exact.log', "alpha\nbravo\ncharlie\n");
        $handle = fopen($path, 'rb');
        self::assertIsResource($handle);
        try {
            fseek($handle, 6);
            self::assertSame("bravo\n", ExactRead::read($handle, 6));
            self::assertSame('', ExactRead::read($handle, 0));
            // Past the real end: partial answer, never an error.
            self::assertSame("charlie\n", ExactRead::read($handle, 4096));
            self::assertSame('', ExactRead::read($handle, 4096));
        } finally {
            fclose($handle);
        }
    }

    /**
     * [SL-034] truncation boundary through the stall double: when the
     * stream truly stops yielding bytes mid-window, the window answers
     * the bytes actually read and the offset is still the file size —
     * the documented boundary, pinned so a future "optimisation" cannot
     * silently turn a short read into a wrong answer.
     */
    public function testAStalledWindowAnswersTheBytesItGotAndKeepsTheSizeOffset(): void
    {
        $path = $this->file('stall.log', "alpha\nbravo\ncharlie\ndelta\n");
        ShortReadStream::register($path, 3);
        try {
            // from = 26 - 16 = 10; the stall answers 3 bytes ("o\nc") and the
            // stream then runs out, so the window is that partial head plus
            // nothing else — the head line is dropped, the truncated stub of
            // "charlie" is what the read actually got, and the offset is the
            // size regardless [SL-034].
            self::assertSame([['c'], 26], LogTailWindow::new(ShortReadStream::url($path))->withWindowBytes(16)->lines(5));
            self::assertSame(1, ShortReadStream::$shortReads, 'the stall arm must be exercised');
        } finally {
            ShortReadStream::unregister();
        }
    }

    /**
     * [SL-034] byte budget: the window read consumes no more than the
     * budget, proven through the counting wrapper that already guards
     * LogReader's budget law.
     */
    public function testTheWindowReadConsumesNoMoreBytesThanItsBudget(): void
    {
        $path = $this->file('budget.log', str_repeat("l\n", 100));
        CountingReadStream::register();
        try {
            $window = LogTailWindow::new(CountingReadStream::PROTOCOL . '://' . $path)->withWindowBytes(10);
            self::assertSame([['l', 'l', 'l', 'l'], 200], $window->lines(10));
            self::assertSame(10, CountingReadStream::$bytesRead, 'a 10-byte window may not slurp the whole file');
        } finally {
            CountingReadStream::unregister();
        }
    }

    /**
     * [SL-034] offset arithmetic re-pinned after the helper swap: for
     * every window size, the returned offset is the file's size and the
     * head-drop rule still applies exactly at the window boundary.
     */
    public function testTheOffsetStaysTheFileSizeAcrossEveryWindowSize(): void
    {
        $data = str_repeat("x\n", 50); // 100 bytes, one line per 2 bytes
        $path = $this->file('offsets.log', $data);
        foreach ([1, 16, 64, 100, 200] as $bytes) {
            $window = LogTailWindow::new($path)->withWindowBytes($bytes);
            [, $offset] = $window->lines(100);
            self::assertSame(100, $offset, "offset must be the file size for a {$bytes}-byte window");
            [$lines, ] = $window->lines(100);
            $from = max(0, 100 - $bytes);
            $expected = explode("\n", rtrim(substr($data, $from), "\n"));
            if ($from > 0) {
                array_shift($expected);
            }
            self::assertSame($expected, $lines, "window content at {$bytes} bytes");
        }
    }

    /**
     * [sugar-log-025] Install a filter on the tail window's private lstat
     * seam (class-scoped mutate() — the PanicFormatterTest constructor-seam
     * pattern), so the mode-bit-less stat regime is pinned on Linux.
     */
    private static function seamed(LogTailWindow $tail, \Closure $lstatFilter): LogTailWindow
    {
        return \Closure::bind(
            static fn (LogTailWindow $t): LogTailWindow => $t->mutate(['lstatFilter' => $lstatFilter]),
            null,
            LogTailWindow::class,
        )($tail);
    }

    public function testZeroModeBitsFallThroughToTheHandleCheck(): void
    {
        $path = $this->file('modeless.log', "a\nb\n");
        $tail = self::seamed(
            LogTailWindow::new($path),
            static fn (array $stat): array => ['mode' => (int) $stat['mode'] & ~0o170000] + $stat,
        );

        self::assertSame([['a', 'b'], 4], $tail->lines(10), 'a blind lstat must not answer the silent cannot-open contract');
    }

    public function testUnreadableTailIsAnnouncedOnStderr(): void
    {
        $path = $this->file('locked.log', "secret\n");
        \chmod($path, 0000);
        \clearstatcache(true, $path);
        if (\is_readable($path)) {
            self::markTestSkipped('This user can read a mode 0000 file (root), so the open cannot fail.');
        }

        $childPath = \var_export($path, true);
        $result = StderrNoticeCapture::run(<<<PHP
            echo json_encode(SugarCraft\Log\LogTailWindow::new({$childPath})->lines(10));
            PHP);
        \chmod($path, 0600);

        self::assertSame(0, $result['exitCode']);
        self::assertSame('[[],0]', $result['stdout'], 'the documented cannot-open answer is unchanged');
        self::assertSame(
            1,
            StderrNoticeCapture::lineCount($result['stderr']),
            'the silently-empty arm is never silent: exactly one notice line, got ' . $result['stderr'],
        );
        self::assertStringContainsString('[sugar-log] log tail unreadable:', $result['stderr']);
        self::assertStringContainsString($path, $result['stderr']);
    }

    public function testEmptyAndMissingTailsStaySilent(): void
    {
        $empty = $this->file('s-empty.log', '');
        $missing = $this->dir . '/s-absent.log';
        $childEmpty = \var_export($empty, true);
        $childMissing = \var_export($missing, true);

        $result = StderrNoticeCapture::run(<<<PHP
            echo json_encode(SugarCraft\Log\LogTailWindow::new({$childEmpty})->lines(10)), PHP_EOL;
            echo json_encode(SugarCraft\Log\LogTailWindow::new({$childMissing})->lines(10)), PHP_EOL;
            PHP);

        self::assertSame(0, $result['exitCode']);
        self::assertSame("[[],0]\n[[],0]\n", $result['stdout']);
        self::assertSame('', $result['stderr'], 'a log nobody has written yet is an answer, not a fault — no notice');
    }

    /**
     * Read one of this library's own source files, for the shape pins.
     */
    private function ownSource(string $relative): string
    {
        $src = \dirname(__DIR__) . '/' . $relative;
        $text = file_get_contents($src);
        self::assertIsString($text, $src);

        return $text;
    }
}
