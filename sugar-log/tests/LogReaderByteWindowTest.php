<?php

declare(strict_types=1);

namespace SugarCraft\Log\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Log\ByteWindow;
use SugarCraft\Log\LineMode;
use SugarCraft\Log\LogReader;
use SugarCraft\Log\LogRecord;
use SugarCraft\Log\Tests\Support\CountingReadStream;
use SugarCraft\Log\WindowBoundary;
use SugarCraft\Log\WindowTail;

/**
 * The byte-window mode: `LogReader::tailWindow($n, ByteWindow::new())`, and
 * the rules it shares with candy-code's audit log reader
 * (`candy-code/src/Hooks/BuiltIn/AuditLogReader.php`): a 64 KiB first
 * window grown by 4 until it starts just after a newline or at offset 0,
 * the last $n complete lines inside it, the torn final line dropped.
 */
final class LogReaderByteWindowTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/sugar-log-bytewindow-' . \getmypid() . '-' . \spl_object_id($this);
        \mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        CountingReadStream::unregister();
        foreach (\scandir($this->dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $this->dir . '/' . $entry;
            \is_dir($path) ? @\rmdir($path) : @\unlink($path);
        }
        @\rmdir($this->dir);
    }

    private function file(string $name, string $bytes): string
    {
        $path = $this->dir . '/' . $name;
        \file_put_contents($path, $bytes);

        return $path;
    }

    /**
     * @param list<LogRecord> $records
     * @return list<string>
     */
    private static function lines(array $records): array
    {
        return \array_map(static fn (LogRecord $r): string => $r->line, $records);
    }

    /** One audit-shaped record, padded so the line and its newline are exactly $bytes long. */
    private static function record(string $session, int $bytes): string
    {
        $head = '[2026-10-28 09:00:00] ' . $session . ' Read ';
        $tail = " => done\n";

        return $head . \str_repeat('x', $bytes - \strlen($head) - \strlen($tail)) . $tail;
    }

    private static function session(string $line): string
    {
        return \explode(' ', $line)[2];
    }

    public function testNewIsTheAuditLogReaderWindow(): void
    {
        $window = ByteWindow::new();

        self::assertSame(65_536, ByteWindow::FIRST_BYTES);
        self::assertSame(4, ByteWindow::GROWTH);
        self::assertSame(ByteWindow::FIRST_BYTES, $window->firstBytes);
        self::assertSame(ByteWindow::GROWTH, $window->growth);
        self::assertSame(WindowBoundary::LineStart, $window->boundary);
    }

    public function testWithSettersReturnNewWindowsAndLeaveTheOriginal(): void
    {
        $window = ByteWindow::new();
        $changed = $window->withFirstBytes(10)->withGrowth(2)->withBoundary(WindowBoundary::LineStart);

        self::assertNotSame($window, $changed);
        self::assertSame([10, 2, WindowBoundary::LineStart], [$changed->firstBytes, $changed->growth, $changed->boundary]);
        self::assertSame([65_536, 4], [$window->firstBytes, $window->growth]);
    }

    public function testFirstBytesMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('firstBytes must be greater than zero; got 0');

        ByteWindow::new()->withFirstBytes(0);
    }

    public function testGrowthMustBeAtLeastTwo(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('growth must be 2 or more; got 1');

        ByteWindow::new()->withGrowth(1);
    }

    /**
     * The pinned audit case: 300 records of 1024 bytes and a limit of 200.
     * The 64 KiB window starts just after a newline, so it never grows and
     * holds 64 records; the mode answers those 64, not 200, and reports the
     * cut. A caller that fills its limit from the rotated generation then
     * answers 65 rows, oldest first, which is what AuditLogReader::tail()
     * answers for the same two files.
     */
    public function testThreeHundredKibiByteRecordsAtLimitTwoHundredAnswerTheWindowNotTheLimit(): void
    {
        $body = '';
        for ($i = 1; $i <= 300; $i++) {
            $body .= self::record(\sprintf('s-%03d', $i), 1024);
        }
        $current = $this->file('audit.log', $body);
        $rotated = $this->file('audit.log.1', "[2026-10-28 08:00:00] s-old Read r => done\n");
        $reader = LogReader::new($current)->withLineMode(LineMode::Raw);

        $tail = $reader->tailWindow(200, ByteWindow::new());

        $expected = [];
        for ($i = 237; $i <= 300; $i++) {
            $expected[] = \sprintf('s-%03d', $i);
        }
        self::assertCount(64, $tail->records);
        self::assertSame($expected, \array_map(self::session(...), self::lines($tail->records)));
        self::assertSame(300 * 1024 - 65_536, $tail->start);
        self::assertTrue($tail->cut());

        $older = $reader->withPath($rotated)->tailWindow(200 - \count($tail->records), ByteWindow::new());
        self::assertFalse($older->cut());

        $rows = \array_map(self::session(...), self::lines([...$older->records, ...$tail->records]));
        self::assertCount(65, $rows);
        self::assertSame(['s-old', ...$expected], $rows);

        // The default tail() is untouched by the mode: it reads back for all 200.
        self::assertCount(200, LogReader::new($current)->withLineMode(LineMode::Raw)->tail(200));
    }

    /**
     * [sugar-log-024] The knob is off by default: with a rotated generation
     * on disk, the read is still the single file it always was.
     */
    public function testTheDefaultWindowReadIgnoresTheRotatedGeneration(): void
    {
        $this->file('walk.log.1', "o1\no2\no3\n");
        $current = $this->file('walk.log', "c1\nc2\n");

        $tail = LogReader::new($current)->withLineMode(LineMode::Raw)->tailWindow(5, ByteWindow::new());

        self::assertSame(['c1', 'c2'], self::lines($tail->records));
        self::assertSame(0, $tail->start);
        self::assertFalse($tail->cut());
    }

    /**
     * The fill rule tail() applies, now honored by the window mode: the
     * current file first, the remainder of the count from `.1`, oldest
     * first across the join.
     */
    public function testGenerationsFillTheRemainderFromTheRotatedGeneration(): void
    {
        $this->file('fill.log.1', "o1\no2\no3\n");
        $current = $this->file('fill.log', "c1\nc2\n");
        $reader = LogReader::new($current)->withLineMode(LineMode::Raw)->withGenerations(1);

        self::assertSame(['o2', 'o3', 'c1', 'c2'], self::lines($reader->tailWindow(4, ByteWindow::new())->records));
        self::assertSame(['o1', 'o2', 'o3', 'c1', 'c2'], self::lines($reader->tailWindow(5, ByteWindow::new())->records));
        // The same answer tail() gives for the same two files.
        self::assertSame(
            self::lines(LogReader::new($current)->withLineMode(LineMode::Raw)->tail(5)),
            self::lines($reader->tailWindow(5, ByteWindow::new())->records),
        );
    }

    /**
     * The other half of the audit reader's loop: when the current file's
     * tail already fills the count, `.1` is never opened at all. The
     * counting stream proves the open, not just the answer.
     */
    public function testTheRotatedGenerationIsNeverOpenedWhenTheTailFillsTheCount(): void
    {
        $this->file('full.log.1', "o1\no2\no3\n");
        $current = $this->file('full.log', "c1\nc2\nc3\n");
        CountingReadStream::register();

        $tail = LogReader::new(CountingReadStream::PROTOCOL . '://' . $current)
            ->withLineMode(LineMode::Raw)
            ->withGenerations(1)
            ->tailWindow(3, ByteWindow::new());

        self::assertSame(['c1', 'c2', 'c3'], self::lines($tail->records));
        self::assertSame(\strlen("c1\nc2\nc3\n"), CountingReadStream::$bytesRead, 'the rotated file cost no bytes');
    }

    /**
     * The cap is a ceiling on generations walked, and the walk still stops
     * at a gap: a generation whose predecessor is gone is not contiguous
     * history — the keep-ceiling law tail() pins.
     */
    public function testTheWalkStopsAtTheCapAndAtAGap(): void
    {
        $this->file('cap.log.1', "a1\n");
        $this->file('cap.log.2', "a2\n");
        $current = $this->file('cap.log', "c1\n");
        $reader = LogReader::new($current)->withLineMode(LineMode::Raw);

        self::assertSame(
            ['a1', 'c1'],
            self::lines($reader->withGenerations(1)->tailWindow(5, ByteWindow::new())->records),
        );
        self::assertSame(
            ['a2', 'a1', 'c1'],
            self::lines($reader->withGenerations(2)->tailWindow(5, ByteWindow::new())->records),
        );

        // `.1` gone: `.2` is never reached.
        $this->assertTrue(\unlink($this->dir . '/cap.log.1'));
        self::assertSame(
            ['c1'],
            self::lines($reader->withGenerations(2)->tailWindow(5, ByteWindow::new())->records),
        );
    }

    /**
     * The audit case the knob exists for: the pinned 300-records window
     * answers 64 rows and a cut, and with the walk on the same two files it
     * answers the 65 rows AuditLogReader's hand-rolled loop answers today.
     */
    public function testTheWalkReproducesTheAuditLogReaderComposition(): void
    {
        $body = '';
        for ($i = 1; $i <= 300; $i++) {
            $body .= self::record(\sprintf('s-%03d', $i), 1024);
        }
        $current = $this->file('audit.log', $body);
        $this->file('audit.log.1', "[2026-10-28 08:00:00] s-old Read r => done\n");

        $tail = LogReader::new($current)
            ->withLineMode(LineMode::Raw)
            ->withGenerations(1)
            ->tailWindow(200, ByteWindow::new());

        $expected = ['s-old'];
        for ($i = 237; $i <= 300; $i++) {
            $expected[] = \sprintf('s-%03d', $i);
        }
        self::assertSame($expected, \array_map(self::session(...), self::lines($tail->records)));
        self::assertSame(300 * 1024 - 65_536, $tail->start);
        self::assertTrue($tail->cut());
    }

    /**
     * The walk keeps the mode's no-follow law: a generation that is not a
     * plain regular file stops it — the link is not followed, and nothing
     * throws the way the current file's refusal would.
     */
    public function testASymlinkedGenerationStopsTheWalkWithoutThrowing(): void
    {
        $target = $this->file('elsewhere.log', "x1\n");
        $current = $this->file('sym.log', "c1\n");
        $this->assertTrue(\symlink($target, $this->dir . '/sym.log.1'));

        $tail = LogReader::new($current)
            ->withLineMode(LineMode::Raw)
            ->withGenerations(1)
            ->tailWindow(5, ByteWindow::new());

        self::assertSame(['c1'], self::lines($tail->records));
    }

    public function testTheReadIsBoundedByTheWindowNotTheFile(): void
    {
        $body = '';
        for ($i = 1; $i <= 300; $i++) {
            $body .= self::record(\sprintf('s-%03d', $i), 1024);
        }
        $path = $this->file('bounded.log', $body);
        CountingReadStream::register();

        $tail = LogReader::new(CountingReadStream::PROTOCOL . '://' . $path)->tailWindow(200, ByteWindow::new());

        self::assertCount(64, $tail->records);
        self::assertLessThan(2 * ByteWindow::FIRST_BYTES, CountingReadStream::$bytesRead);
    }

    /**
     * AuditLogReader's own long-line case: one record longer than the first
     * window, so the walk must grow to the file start to begin on a whole
     * line, and the long record reads back in full above the short ones.
     */
    public function testALineLongerThanTheWindowGrowsItToTheFileStart(): void
    {
        $filler = '[2026-10-28 09:00:00] s-0 Read ' . \str_repeat('x', 70_000) . " => done\n";
        $path = $this->file('long.log', $filler . "s-1 short\ns-2 short\n");

        $tail = LogReader::new($path)->withLineMode(LineMode::Raw)->tailWindow(50, ByteWindow::new());

        self::assertSame([\rtrim($filler, "\n"), 's-1 short', 's-2 short'], self::lines($tail->records));
        self::assertSame(0, $tail->start);
        self::assertFalse($tail->cut());
    }

    public function testGrowthStopsAtTheFirstWindowThatStartsJustAfterANewline(): void
    {
        // 25 bytes, lines starting at 0, 9, 15 and 20. A 4-byte first window
        // starts at 21 (mid-line), the 8-byte one at 17 (mid-line), the 16-byte
        // one at 9, just after the newline that ends "aaaaaaaa", where it stops.
        $path = $this->file('grow.log', "aaaaaaaa\nbbbbb\ncccc\ndddd\n");
        $window = ByteWindow::new()->withFirstBytes(4)->withGrowth(2);

        $tail = LogReader::new($path)->tailWindow(10, $window);

        self::assertSame(['bbbbb', 'cccc', 'dddd'], self::lines($tail->records));
        self::assertSame(9, $tail->start);
        self::assertTrue($tail->cut());
    }

    public function testAWindowThatAlreadyStartsOnALineDoesNotGrow(): void
    {
        $path = $this->file('aligned.log', "one\ntwo\nthree\n");

        $tail = LogReader::new($path)->tailWindow(10, ByteWindow::new()->withFirstBytes(6));

        self::assertSame(['three'], self::lines($tail->records));
        self::assertSame(8, $tail->start);
        self::assertTrue($tail->cut());
    }

    public function testTheGrowthFactorSetsHowFarEachStepReaches(): void
    {
        // 30 bytes, newlines at offsets 9, 19 and 29. From a 5-byte window
        // at 25, growth 3 tries 15 (starts at 15, mid-line) then 45, capped at
        // the whole file; growth 4 tries 20 (starts at 10, just after a newline).
        $path = $this->file('factor.log', "aaaaaaaaa\nbbbbbbbbb\nccccccccc\n");
        $reader = LogReader::new($path);

        $byThree = $reader->tailWindow(10, ByteWindow::new()->withFirstBytes(5)->withGrowth(3));
        $byFour = $reader->tailWindow(10, ByteWindow::new()->withFirstBytes(5)->withGrowth(4));

        self::assertSame(0, $byThree->start);
        self::assertSame(['aaaaaaaaa', 'bbbbbbbbb', 'ccccccccc'], self::lines($byThree->records));
        self::assertSame(10, $byFour->start);
        self::assertSame(['bbbbbbbbb', 'ccccccccc'], self::lines($byFour->records));
    }

    public function testTheLastNLinesInsideTheWindowComeBackOldestFirst(): void
    {
        $path = $this->file('five.log', "one\ntwo\nthree\nfour\nfive\n");

        $tail = LogReader::new($path)->tailWindow(2, ByteWindow::new());

        self::assertSame(['four', 'five'], self::lines($tail->records));
        self::assertSame(0, $tail->start);
        self::assertFalse($tail->cut());
    }

    public function testAFinalLineMissingItsNewlineIsDroppedUnlikeTail(): void
    {
        $path = $this->file('torn.log', "one\ntwo\nthr");

        self::assertSame(['one', 'two'], self::lines(LogReader::new($path)->tailWindow(5, ByteWindow::new())->records));
        self::assertSame(['two', 'thr'], self::lines(LogReader::new($path)->tail(2)));
    }

    public function testTheRawLineModeKeepsCarriageReturnsAndWhitespaceOnlyLines(): void
    {
        $path = $this->file('raw.log', "boot\r\n\n  \nready\r\n");

        $raw = LogReader::new($path)->withLineMode(LineMode::Raw)->tailWindow(10, ByteWindow::new());

        self::assertSame(["boot\r", '  ', "ready\r"], self::lines($raw->records));
    }

    public function testTheTrimmedLineModeDropsCarriageReturnsAndSkipsBlankLines(): void
    {
        $path = $this->file('trimmed.log', "boot\r\n\n  \nready\r\n");

        $trimmed = LogReader::new($path)->tailWindow(10, ByteWindow::new());

        self::assertSame(['boot', 'ready'], self::lines($trimmed->records));
    }

    public function testZeroLinesReadsNoRecordsButStillReportsTheWindow(): void
    {
        $path = $this->file('zero.log', "one\ntwo\nthree\n");

        $tail = LogReader::new($path)->tailWindow(0, ByteWindow::new()->withFirstBytes(6));

        self::assertSame([], $tail->records);
        self::assertSame(8, $tail->start);
    }

    public function testAMissingFileIsNoRecordsAndAnUncutWindow(): void
    {
        $tail = LogReader::new($this->dir . '/absent.log')->tailWindow(10, ByteWindow::new());

        self::assertEquals(new WindowTail([], 0), $tail);
        self::assertFalse($tail->cut());
    }

    public function testAnEmptyFileIsNoRecords(): void
    {
        $tail = LogReader::new($this->file('empty.log', ''))->tailWindow(10, ByteWindow::new());

        self::assertSame([], $tail->records);
        self::assertSame(0, $tail->start);
    }

    public function testAPathThatIsNotARegularFileThrows(): void
    {
        \mkdir($this->dir . '/a-directory');

        $this->expectException(\RuntimeException::class);

        LogReader::new($this->dir . '/a-directory')->tailWindow(10, ByteWindow::new());
    }

    public function testASymlinkToARegularFileIsRefusedNotFollowed(): void
    {
        $target = $this->file('target.log', "r1\nr2\n");
        $link = $this->dir . '/audit.log';
        \symlink($target, $link);

        // The audit log reader answers this path unreadable; tailWindow()
        // throws so the caller can say the same, where tail() follows it.
        self::assertSame(['r1', 'r2'], self::lines(LogReader::new($link)->tail(10)));
        $this->expectException(\RuntimeException::class);

        LogReader::new($link)->tailWindow(10, ByteWindow::new());
    }

    public function testADanglingSymlinkIsRefusedNotMissing(): void
    {
        $link = $this->dir . '/audit.log';
        \symlink($this->dir . '/absent.log', $link);

        // The audit log reader answers this path no rows, not unreadable:
        // it sizes the file through the link and finds nothing there.
        $this->expectException(\RuntimeException::class);

        LogReader::new($link)->tailWindow(10, ByteWindow::new());
    }

    public function testASymlinkToAnEmptyFileIsRefused(): void
    {
        $link = $this->dir . '/audit.log';
        \symlink($this->file('empty.log', ''), $link);

        // The audit log reader answers this path no rows, not unreadable.
        $this->expectException(\RuntimeException::class);

        LogReader::new($link)->tailWindow(10, ByteWindow::new());
    }

    public function testAFifoIsRefused(): void
    {
        if (!\function_exists('posix_mkfifo')) {
            self::markTestSkipped('posix_mkfifo() is not available.');
        }
        $fifo = $this->dir . '/audit.log';
        self::assertTrue(\posix_mkfifo($fifo, 0o600));

        // The audit log reader answers this path no rows, not unreadable;
        // the refusal comes before any open, so this never blocks.
        $this->expectException(\RuntimeException::class);

        LogReader::new($fifo)->tailWindow(10, ByteWindow::new());
    }

    public function testANegativeCountThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        LogReader::new($this->dir . '/absent.log')->tailWindow(-1, ByteWindow::new());
    }

    public function testCutIsWhetherTheWindowStartsPastTheFileStart(): void
    {
        self::assertFalse((new WindowTail([], 0))->cut());
        self::assertTrue((new WindowTail([], 1))->cut());
    }

    /**
     * [sugar-log-033] The cap bounds the growth: one first window plus the
     * cap is as far back as a line that long can begin, and the window stops
     * there. What it leaves at its start is a fragment of a longer line, and
     * the mode answers whole lines only, so that fragment goes.
     */
    public function testTheCapStopsTheWindowGrowthOneFirstWindowPlusTheCap(): void
    {
        $path = $this->file('capped.log', \str_repeat('B', 1_000_000) . "\ns-1 short\ns-2 short\n");
        $size = (int) \filesize($path);
        CountingReadStream::register();

        $tail = LogReader::new(CountingReadStream::PROTOCOL . '://' . $path)
            ->withLineMode(LineMode::Raw)
            ->withMaxLineBytes(8_192)
            ->tailWindow(50, ByteWindow::new());

        self::assertSame(['s-1 short', 's-2 short'], self::lines($tail->records));
        self::assertSame($size - (ByteWindow::FIRST_BYTES + 8_192), $tail->start);
        self::assertTrue($tail->cut());
        self::assertLessThan(2 * (ByteWindow::FIRST_BYTES + 8_192), CountingReadStream::$bytesRead);
    }

    /**
     * The other arm of the same rule: when the capped window does reach the
     * start of the long line, the line is read and answered cut to the cap,
     * not dropped.
     */
    public function testACapThatReachesTheLineStartCutsTheLineInsteadOfDroppingIt(): void
    {
        $long = \str_repeat('C', 100_000);
        $path = $this->file('reaches.log', $long . "\ns-1 short\ns-2 short\n");

        $tail = LogReader::new($path)->withLineMode(LineMode::Raw)->withMaxLineBytes(40_000)->tailWindow(50, ByteWindow::new());

        self::assertSame([\substr($long, 0, 40_000), 's-1 short', 's-2 short'], self::lines($tail->records));
        self::assertSame(0, $tail->start);
        self::assertFalse($tail->cut());
    }

    /**
     * The hostile file for this mode: no newline anywhere near the end, so
     * the uncapped read is the whole file and the capped one is the window.
     */
    public function testAFileWithNoNewlineNearItsEndIsNotReadWholeUnderACap(): void
    {
        $path = $this->file('noeol.log', \str_repeat('X', 300_000));
        $size = (int) \filesize($path);
        $ceiling = ByteWindow::FIRST_BYTES + 4_096;
        CountingReadStream::register();

        $reader = LogReader::new(CountingReadStream::PROTOCOL . '://' . $path)->withLineMode(LineMode::Raw);
        $uncapped = $reader->tailWindow(5, ByteWindow::new());
        self::assertSame(0, $uncapped->start, 'with no cap the window grows to the file start');
        self::assertGreaterThanOrEqual($size, CountingReadStream::$bytesRead, 'and reads it whole');

        CountingReadStream::register();
        $capped = $reader->withMaxLineBytes(4_096)->tailWindow(5, ByteWindow::new());
        self::assertSame([], $capped->records, 'the fragment the capped window stops on is no line');
        self::assertSame($size - $ceiling, $capped->start);
        self::assertTrue($capped->cut());
        // The boundary probes ride the stream's own read-ahead, so the
        // budget is the window plus a few chunks, never the file.
        self::assertLessThan($ceiling + 4 * LogReader::CHUNK_BYTES, CountingReadStream::$bytesRead);
    }
}
