<?php

declare(strict_types=1);

namespace SugarCraft\Log\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Log\Formatter\JsonFormatter;
use SugarCraft\Log\Formatter\LogfmtFormatter;
use SugarCraft\Log\Formatter\TextFormatter;
use SugarCraft\Log\ByteWindow;
use SugarCraft\Log\Level;
use SugarCraft\Log\LineMode;
use SugarCraft\Log\LogCursor;
use SugarCraft\Log\LogFilter;
use SugarCraft\Log\LogFormat;
use SugarCraft\Log\Logger;
use SugarCraft\Log\LogReader;
use SugarCraft\Log\LogRecord;
use SugarCraft\Log\PartsOrder;
use SugarCraft\Log\Rotator;
use SugarCraft\Log\Tests\Support\CountingReadStream;

final class LogReaderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/sugar-log-reader-' . \getmypid() . '-' . \spl_object_id($this);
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

    public function testTailWithFewerLinesThanTheFileHasReturnsTheLastOnesOldestFirst(): void
    {
        $path = $this->file('five.log', "one\ntwo\nthree\nfour\nfive\n");

        $this->assertSame(['four', 'five'], self::lines(LogReader::new($path)->tail(2)));
    }

    public function testTailWithMoreLinesThanTheFileHasReturnsEveryLine(): void
    {
        $path = $this->file('three.log', "one\ntwo\nthree\n");

        $this->assertSame(['one', 'two', 'three'], self::lines(LogReader::new($path)->tail(10)));
        $this->assertSame(['one', 'two', 'three'], self::lines(LogReader::new($path)->tail(3)));
    }

    public function testTailOfAnEmptyFileIsEmpty(): void
    {
        $path = $this->file('empty.log', '');

        $this->assertSame([], LogReader::new($path)->tail(5));
        $this->assertSame([], LogReader::new($path, LogFormat::Json)->tail(5));
    }

    public function testTailOfAFileNobodyHasWrittenYetIsEmpty(): void
    {
        $this->assertSame([], LogReader::new($this->dir . '/missing.log')->tail(5));
    }

    public function testTailZeroIsEmptyAndNegativeIsRefused(): void
    {
        $path = $this->file('one.log', "one\n");
        $this->assertSame([], LogReader::new($path)->tail(0));

        $this->expectException(\InvalidArgumentException::class);
        LogReader::new($path)->tail(-1);
    }

    public function testTailOfADirectoryIsRefused(): void
    {
        \mkdir($this->dir . '/sub');

        $this->expectException(\RuntimeException::class);
        LogReader::new($this->dir . '/sub')->tail(1);
    }

    public function testBlankLinesDoNotCountAndCarriageReturnsAndAnUnterminatedLastLineAreHandled(): void
    {
        $path = $this->file('mixed.log', "one\r\n\n  \ntwo\r\n\nthree-in-flight");

        $this->assertSame(['two', 'three-in-flight'], self::lines(LogReader::new($path)->tail(2)));
        $this->assertSame(['one', 'two', 'three-in-flight'], self::lines(LogReader::new($path)->tail(9)));
    }

    public function testTailJoinsLinesAcrossChunkBoundaries(): void
    {
        $all = [];
        for ($i = 0; $i < 2000; ++$i) {
            $all[] = \sprintf('line %04d %s', $i, \str_repeat('x', $i % 37));
        }
        $long = \str_repeat('L', LogReader::CHUNK_BYTES * 2 + 5);
        $all[] = $long;
        $path = $this->file('big.log', \implode("\n", $all) . "\n");

        $this->assertSame(\array_slice($all, -1500), self::lines(LogReader::new($path)->tail(1500)));
        $this->assertSame([$long], self::lines(LogReader::new($path)->tail(1)));
        $this->assertSame($all, self::lines(LogReader::new($path)->tail(5000)));
    }

    public function testTailReadsTheEndOfTheFileNotTheWholeOfIt(): void
    {
        $line = \str_repeat('y', 99) . "\n";
        $path = $this->file('huge.log', \str_repeat($line, 20000) . "last\n"); // ~2 MB
        CountingReadStream::register();

        $records = LogReader::new(CountingReadStream::PROTOCOL . '://' . $path)->tail(3);

        $this->assertSame([\rtrim($line), \rtrim($line), 'last'], self::lines($records));
        $this->assertLessThan(4 * LogReader::CHUNK_BYTES, CountingReadStream::$bytesRead);
    }

    public function testJsonRecordsCarryTheEnvelopeAndTheContext(): void
    {
        $path = $this->dir . '/app.json';
        $logger = Logger::new(formatter: new JsonFormatter(), level: Level::Debug, stream: $path, prefix: 'svc');
        $logger->debug('booting', ['n' => 1]);
        $logger->with(['user' => 'chef'])->warn('slow', ['ms' => 950, 'level' => 'forged']);

        $records = LogReader::new($path, LogFormat::Json)->tail(10);

        $this->assertCount(2, $records);
        [$first, $second] = $records;
        $this->assertSame(Level::Debug, $first->level);
        $this->assertSame('booting', $first->message);
        $this->assertSame('svc', $first->prefix);
        $this->assertNotNull($first->time);
        $this->assertSame(['n' => 1], $first->fields);

        $this->assertSame(Level::Warn, $second->level);
        $this->assertSame('slow', $second->message);
        $this->assertSame(['user' => 'chef', 'ms' => 950, 'ctx_level' => 'forged'], $second->fields);
    }

    public function testLogfmtRecordsUnescapeQuotedValues(): void
    {
        $path = $this->dir . '/app.logfmt';
        $logger = Logger::new(formatter: new LogfmtFormatter(false), level: Level::Debug, stream: $path);
        $logger->error("two\nlines \"quoted\"", ['path' => 'C:\\tmp dir', 'n' => 42, 'ok' => true]);

        [$record] = LogReader::new($path, LogFormat::Logfmt)->tail(1);

        $this->assertSame(Level::Error, $record->level);
        $this->assertSame("two\nlines \"quoted\"", $record->message);
        $this->assertNull($record->time);
        $this->assertSame(['path' => 'C:\\tmp dir', 'n' => '42', 'ok' => 'true'], $record->fields);
    }

    public function testInferFromPathNamesTheFormatsWhoseExtensionIsTheShape(): void
    {
        $this->assertSame(LogFormat::Json, LogFormat::inferFromPath('/var/log/app.json'));
        $this->assertSame(LogFormat::Json, LogFormat::inferFromPath('APP.JSON'), 'the match is case-insensitive');
        $this->assertSame(LogFormat::Logfmt, LogFormat::inferFromPath('app.logfmt'));
    }

    public function testInferFromPathStaysSilentWhereTheExtensionVouchesForNothing(): void
    {
        // .log/.txt carry any formatter's bytes, so guessing there would
        // silently degrade every record to a null level; a rotated
        // generation's pathinfo extension is the generation number, not the
        // shape. All of them answer null and the caller keeps its default.
        $this->assertNull(LogFormat::inferFromPath('/var/log/app.log'));
        $this->assertNull(LogFormat::inferFromPath('notes.txt'));
        $this->assertNull(LogFormat::inferFromPath('no-extension'));
        $this->assertNull(LogFormat::inferFromPath(''));
        $this->assertNull(LogFormat::inferFromPath('app.json.1'));
        $this->assertNull(LogFormat::inferFromPath('app.ndjson'));
    }

    public function testJsonPresetRoundTripsWriterProducedRecords(): void
    {
        $path = $this->dir . '/app.json';
        $logger = Logger::new(formatter: new JsonFormatter(), level: Level::Debug, stream: $path);
        $logger->debug('booting', ['n' => 1]);
        $logger->warn('slow', ['ms' => 950]);

        $reader = LogReader::json($path);
        $this->assertSame(LogFormat::Json, $reader->format);

        $records = $reader->tail(10);
        $this->assertCount(2, $records);
        $this->assertSame(Level::Debug, $records[0]->level);
        $this->assertSame('booting', $records[0]->message);
        $this->assertSame(['n' => 1], $records[0]->fields);
        $this->assertSame(Level::Warn, $records[1]->level);
        $this->assertSame(['ms' => 950], $records[1]->fields);
    }

    public function testLogfmtPresetRoundTripsWriterProducedRecords(): void
    {
        $path = $this->dir . '/app.logfmt';
        $logger = Logger::new(formatter: new LogfmtFormatter(false), level: Level::Debug, stream: $path);
        $logger->error('crash', ['n' => 42]);

        $reader = LogReader::logfmt($path);
        $this->assertSame(LogFormat::Logfmt, $reader->format);

        [$record] = $reader->tail(1);
        $this->assertSame(Level::Error, $record->level);
        $this->assertSame('crash', $record->message);
        $this->assertSame(['n' => '42'], $record->fields);
    }

    public function testTextRecordsKeepTheLineAndLiftTheLevel(): void
    {
        $path = $this->dir . '/app.txt';
        $logger = Logger::new(formatter: new TextFormatter(useColors: false), level: Level::Debug, stream: $path);
        $logger->warn('disk info error words', ['free' => '2%']);
        \file_put_contents($path, "a plain line about info\n", \FILE_APPEND);

        [$warn, $plain] = LogReader::new($path, LogFormat::Text)->tail(2);

        $this->assertSame(Level::Warn, $warn->level);
        $this->assertStringContainsString('disk info error words', $warn->message);
        $this->assertSame($warn->line, $warn->message);
        $this->assertSame([], $warn->fields);
        $this->assertNull($plain->level, 'a lower-case message word is not a level');
    }

    public function testColoredTextRecordsStillLiftTheLevel(): void
    {
        $before = \getenv('CLICOLOR_FORCE');
        \putenv('CLICOLOR_FORCE=1');
        try {
            $path = $this->dir . '/colored.txt';
            $logger = Logger::new(formatter: new TextFormatter(useColors: true), level: Level::Debug, stream: $path);
            $logger->info('warming up');
            $logger->error('burnt', ['tray' => 2]);
        } finally {
            $before === false ? \putenv('CLICOLOR_FORCE') : \putenv("CLICOLOR_FORCE={$before}");
        }
        $this->assertStringContainsString("\x1b[", (string) \file_get_contents($path), 'the fixture must be colored');

        $records = LogReader::new($path, LogFormat::Text)->tail(50);

        $this->assertSame([Level::Info, Level::Error], \array_map(static fn (LogRecord $r): ?Level => $r->level, $records));
        $this->assertStringContainsString("\x1b[", $records[1]->line, 'the record keeps the line as written');
        $this->assertCount(1, LogFilter::new()->withMinLevel(Level::Warn)->apply($records));
    }

    public function testTextLevelIsLookedForWhereTheWritersPartsOrderPutsIt(): void
    {
        $messageFirst = PartsOrder::messageFirst();
        $path = $this->dir . '/message-first.txt';
        $logger = Logger::new(
            formatter: new TextFormatter(useColors: false),
            level: Level::Debug,
            stream: $path,
            partsOrder: $messageFirst,
        );
        $logger->warn('Upload ERR retry ERROR', ['n' => 1]);
        $this->assertStringStartsWith('Upload ERR retry ERROR WRN ', (string) \file_get_contents($path));

        [$record] = LogReader::new($path, LogFormat::Text, $messageFirst)->tail(1);
        $this->assertSame(Level::Warn, $record->level, 'a label word in the message precedes the level');
        $this->assertSame([], LogFilter::new()->withMinLevel(Level::Error)->apply([$record]));

        $default = $this->dir . '/default.txt';
        Logger::new(formatter: new TextFormatter(useColors: false), level: Level::Debug, stream: $default)
            ->info('FATAL ERROR FTL ERR in the message');
        [$info] = LogReader::new($default, LogFormat::Text)->tail(1);
        $this->assertSame(Level::Info, $info->level, 'the level written first wins; full labels are message words');

        $noLevel = new PartsOrder([PartsOrder::PART_TIMESTAMP, PartsOrder::PART_MESSAGE]);
        $bare = $this->dir . '/no-level.txt';
        Logger::new(formatter: new TextFormatter(useColors: false), level: Level::Debug, stream: $bare, partsOrder: $noLevel)
            ->error('disk ERR full');
        $reader = LogReader::new($bare, LogFormat::Text);
        $this->assertSame(Level::Error, $reader->tail(1)[0]->level, 'read with the wrong order, the message word is taken');
        $this->assertNull($reader->withPartsOrder($noLevel)->tail(1)[0]->level, 'no level part, no level');
    }

    public function testTailOfOneVeryLongLineCostsItsLengthNotItsSquare(): void
    {
        // About 1,000 chunks: re-joining the whole carry on every step took
        // seconds here; touching each byte a bounded number of times takes
        // tens of milliseconds.
        $long = \str_repeat('z', 8_000_000);
        $path = $this->file('long-line.log', "first\n{$long}\n");

        $started = \hrtime(true);
        $records = LogReader::new($path)->tail(1);
        $seconds = (\hrtime(true) - $started) / 1e9;

        $this->assertCount(1, $records);
        $this->assertSame($long, $records[0]->line);
        $this->assertLessThan(1.0, $seconds, 'tail(1) of one 8 MB line must not be quadratic in its length');
    }

    public function testLinesTheFormatCannotParseComeBackRaw(): void
    {
        $json = $this->file('torn.json', "{\"level\":\"INFO\",\"msg\":\"ok\"}\n{\"level\":\"IN\n[1,2]\n");
        $records = LogReader::new($json, LogFormat::Json)->tail(5);
        $this->assertSame([Level::Info, null, null], \array_map(static fn (LogRecord $r): ?Level => $r->level, $records));
        $this->assertSame('{"level":"IN', $records[1]->message);

        $logfmt = $this->file('foreign.logfmt', "not logfmt at all\nlevel=INFO msg=\"unterminated\n");
        foreach (LogReader::new($logfmt, LogFormat::Logfmt)->tail(5) as $record) {
            $this->assertNull($record->level);
            $this->assertSame($record->line, $record->message);
            $this->assertSame([], $record->fields);
        }
    }

    public function testTailWithAFilterScansBackUntilItHasTheMatches(): void
    {
        $lines = [];
        for ($i = 0; $i < 5000; ++$i) {
            $lines[] = $i === 10 || $i === 20 ? "ERR far {$i}" : "INF near {$i}";
        }
        $path = $this->file('sparse.log', \implode("\n", $lines) . "\n");
        $errors = LogFilter::new()->withMinLevel(Level::Error);

        $this->assertSame(['ERR far 10', 'ERR far 20'], self::lines(LogReader::new($path)->tail(5, $errors)));
        $this->assertSame(['ERR far 20'], self::lines(LogReader::new($path)->tail(1, $errors)));
        $this->assertSame([], LogReader::new($path)->tail(3, LogFilter::new()->withMinLevel(Level::Fatal)));
    }

    public function testFollowWithoutACursorReadsTheTailAndResumesFromItsCursor(): void
    {
        $path = $this->file('app.log', "INF a\nINF b\nINF c\n");
        $reader = LogReader::new($path);

        $first = $reader->follow(null, 2);
        $this->assertTrue($first->fresh);
        $this->assertSame(['INF b', 'INF c'], self::lines($first->records));
        $this->assertNotNull($first->cursor);
        $this->assertSame(\filesize($path), $first->cursor->offset);

        $idle = $reader->follow($first->cursor, 2);
        $this->assertFalse($idle->fresh);
        $this->assertSame([], $idle->records);
        $this->assertTrue($first->cursor->equals($idle->cursor));

        // More lines than $n since the cursor: a resumed read takes them all.
        \file_put_contents($path, "INF d\nERR e\nINF f\nINF g\n", \FILE_APPEND);
        $next = $reader->follow($first->cursor, 2);
        $this->assertFalse($next->fresh);
        $this->assertSame(['INF d', 'ERR e', 'INF f', 'INF g'], self::lines($next->records));
        $this->assertFalse($first->cursor->equals($next->cursor));

        $filtered = $reader->follow($first->cursor, 2, LogFilter::new()->withMinLevel(Level::Error));
        $this->assertSame(['ERR e'], self::lines($filtered->records));

        $capped = $reader->follow($first->cursor, 2, null, 3);
        $this->assertSame(['ERR e', 'INF f', 'INF g'], self::lines($capped->records), 'the limit keeps the newest');
    }

    public function testFollowFreshReadReturnsTheTornLineAndTheResumeServesItWhole(): void
    {
        // [sugar-log-035] The one torn-line rule: a fresh read answers
        // tail()'s records, the in-flight final line included; the cursor
        // sits at the last newline, so the whole line lands on resume.
        $path = $this->file('app.log', "INF a\nINF in-fli");
        $reader = LogReader::new($path);

        $first = $reader->follow(null, 5);
        $this->assertSame(['INF a', 'INF in-fli'], self::lines($first->records));
        $this->assertNotNull($first->cursor);
        $this->assertSame(6, $first->cursor->offset);

        \file_put_contents($path, "ght\n", \FILE_APPEND);
        $this->assertSame(['INF in-flight'], self::lines($reader->follow($first->cursor, 5)->records));
    }

    public function testColdTailAndFreshFollowReturnTheSameRecordsOnATornFinalLine(): void
    {
        // [sugar-log-035] Cross-reader pin: on a file ending mid-line, a
        // cold tail(n) and a fresh follow() from zero answer the SAME
        // records — the torn final fragment is a record for both readers,
        // in both line modes.
        $path = $this->file('agree.log', "INF a\nINF b\nINF in-fli");

        foreach ([LineMode::Trimmed, LineMode::Raw] as $mode) {
            $reader = LogReader::new($path)->withLineMode($mode);

            $this->assertSame(['INF a', 'INF b', 'INF in-fli'], self::lines($reader->tail(5)));
            $this->assertSame(
                self::lines($reader->tail(5)),
                self::lines($reader->follow(null, 5)->records),
                'cold tail and fresh follow agree on the in-flight line',
            );
        }
    }

    public function testFollowStartsOverWhenTheFileIsTruncatedOrReplaced(): void
    {
        $path = $this->file('app.log', "INF a\nINF b\nINF c\n");
        $reader = LogReader::new($path);
        $cursor = $reader->follow(null, 5)->cursor;

        \file_put_contents($path, "INF x\n");
        $truncated = $reader->follow($cursor, 5);
        $this->assertTrue($truncated->fresh);
        $this->assertSame(['INF x'], self::lines($truncated->records));

        // Same length again, but the line no longer ends at the cursor.
        \file_put_contents($path, "INF longer line\n");
        $shifted = $reader->follow($truncated->cursor, 5);
        $this->assertTrue($shifted->fresh);
        $this->assertSame(['INF longer line'], self::lines($shifted->records));

        // A new file under the path, longer and with a line ending at the
        // old cursor: only the inode tells it apart.
        $this->assertSame(16, $shifted->cursor?->offset);
        $other = $this->file('app.log.new', "INF p1234567890\nINF s\n");
        \rename($other, $path);
        $rotated = $reader->follow($shifted->cursor, 5);
        $this->assertTrue($rotated->fresh, 'a new file under the path is read from its tail');
        $this->assertSame(['INF p1234567890', 'INF s'], self::lines($rotated->records));
    }

    public function testFollowStartsOverWhenTheFileIsTruncatedInPlaceAndRegrownPastTheCursor(): void
    {
        // copytruncate: same inode, and by the next read the file is longer
        // than the cursor with a newline just before it again.
        $old = '';
        for ($i = 0; $i < 5; ++$i) {
            $old .= \sprintf("INF old%02d\n", $i);
        }
        $path = $this->file('app.log', $old);
        $reader = LogReader::new($path);
        $cursor = $reader->follow(null, 20)->cursor;
        $this->assertSame(50, $cursor?->offset);

        $new = [];
        for ($i = 0; $i < 10; ++$i) {
            $new[] = \sprintf('INF new%02d', $i);
        }
        $handle = \fopen($path, 'r+');
        $this->assertNotFalse($handle);
        \ftruncate($handle, 0);
        \fwrite($handle, \implode("\n", $new) . "\n");
        \fclose($handle);
        \clearstatcache();
        $this->assertSame($cursor?->inode, \fileinode($path), 'truncated in place, not replaced');

        $regrown = $reader->follow($cursor, 20);
        $this->assertTrue($regrown->fresh, 'a file truncated and regrown past the cursor is read from its tail');
        $this->assertSame($new, self::lines($regrown->records), 'the lines before the old offset are not lost');

        // The same head, rewritten after it, is still caught by the bytes
        // just before the cursor.
        $head = \str_repeat("INF same-head-line\n", 20);
        \file_put_contents($path, $head . "INF old-a\nINF old-b\n");
        $past = $reader->follow(null, 1)->cursor;
        \file_put_contents($path, $head . "INF new-a\nINF new-b\nINF new-c\n");
        $rewritten = $reader->follow($past, 3);
        $this->assertTrue($rewritten->fresh);
        $this->assertSame(['INF new-a', 'INF new-b', 'INF new-c'], self::lines($rewritten->records));

        // A plain append past that cursor still resumes.
        \file_put_contents($path, "INF new-d\n", \FILE_APPEND);
        $resumed = $reader->follow($rewritten->cursor, 3);
        $this->assertFalse($resumed->fresh);
        $this->assertSame(['INF new-d'], self::lines($resumed->records));
    }

    public function testFollowOfAMissingFileHasNoCursorAndBadCountsAreRefused(): void
    {
        $missing = LogReader::new($this->dir . '/none.log')->follow(new LogCursor(10, 1, 'f'), 5);
        $this->assertSame([], $missing->records);
        $this->assertNull($missing->cursor);
        $this->assertTrue($missing->fresh);

        $this->assertFalse((new LogCursor(1, 2, 'f'))->equals(null));
        $this->assertTrue((new LogCursor(1, 2, 'f'))->equals(new LogCursor(1, 2, 'f')));
        $this->assertFalse((new LogCursor(1, 2, 'f'))->equals(new LogCursor(1, 3, 'f')));
        $this->assertFalse((new LogCursor(1, 2, 'f'))->equals(new LogCursor(1, 2, 'g')));

        foreach ([[-1, null], [1, -1]] as [$n, $limit]) {
            try {
                LogReader::new($this->dir . '/none.log')->follow(null, $n, null, $limit);
                $this->fail('a negative count must be refused');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('-1', $e->getMessage());
            }
        }
    }

    public function testNewDefaultsToTextAndWithersReturnNewReaders(): void
    {
        $reader = LogReader::new('/a.log');
        $this->assertSame('/a.log', $reader->path);
        $this->assertSame(LogFormat::Text, $reader->format);

        $moved = $reader->withPath('/b.log');
        $json = $reader->withFormat(LogFormat::from('json'));

        $this->assertNotSame($reader, $moved);
        $this->assertNotSame($reader, $json);
        $this->assertSame('/a.log', $reader->path, 'withPath must not touch the original');
        $this->assertSame(LogFormat::Text, $reader->format, 'withFormat must not touch the original');
        $this->assertSame('/b.log', $moved->path);
        $this->assertSame(LogFormat::Text, $moved->format);
        $this->assertSame(LogFormat::Json, $json->format);
        $this->assertSame('/a.log', $json->path);

        $this->assertEquals(PartsOrder::new(), $reader->partsOrder);
        $syslog = PartsOrder::syslog();
        $reordered = $reader->withPartsOrder($syslog);
        $this->assertNotSame($reader, $reordered);
        $this->assertSame($syslog, $reordered->partsOrder);
        $this->assertEquals(PartsOrder::new(), $reader->partsOrder, 'withPartsOrder must not touch the original');
        $this->assertSame($syslog, LogReader::new('/c.log', LogFormat::Text, $syslog)->partsOrder);
    }

    public function testTheDefaultLineModeIsTrimmedAndWithLineModeReturnsANewReader(): void
    {
        $reader = LogReader::new('/a.log');
        $this->assertSame(LineMode::Trimmed, $reader->lineMode);

        $raw = $reader->withLineMode(LineMode::Raw);
        $this->assertNotSame($reader, $raw);
        $this->assertSame(LineMode::Raw, $raw->lineMode);
        $this->assertSame(LineMode::Trimmed, $reader->lineMode, 'withLineMode must not touch the original');
        $this->assertSame('/a.log', $raw->path);
        $this->assertSame(LineMode::Raw, $raw->withPath('/b.log')->lineMode, 'other withers keep the mode');
    }

    public function testTheDefaultFollowDropsCarriageReturnsAndSkipsWhitespaceOnlyLines(): void
    {
        $path = $this->file('app.log', "INF a\r\n");
        $reader = LogReader::new($path);
        $cursor = $reader->follow(null, 5)->cursor;

        \file_put_contents($path, "  \n\r\nINF b\r\n \t\n", \FILE_APPEND);
        $this->assertSame(['INF b'], self::lines($reader->follow($cursor, 5, null, 1)->records));
        $this->assertSame(['INF a', 'INF b'], self::lines($reader->follow(null, 2)->records));
    }

    public function testRawLineModeKeepsTheCarriageReturnOnEveryLine(): void
    {
        $path = $this->file('crlf.log', "INF a\r\nINF b\nINF c\r\n");
        $reader = LogReader::new($path)->withLineMode(LineMode::Raw);

        $this->assertSame(["INF a\r", 'INF b', "INF c\r"], self::lines($reader->tail(5)));

        $first = $reader->follow(null, 1);
        $this->assertSame(["INF c\r"], self::lines($first->records));
        \file_put_contents($path, "ERR d\r\n", \FILE_APPEND);
        $next = $reader->follow($first->cursor, 1);
        $this->assertFalse($next->fresh);
        $this->assertSame(["ERR d\r"], self::lines($next->records));
        $this->assertSame(Level::Error, $next->records[0]->level, 'the level is still lifted past the carriage return');
    }

    public function testRawLineModeParsesStructuredLinesThatKeepTheirCarriageReturn(): void
    {
        $path = $this->file('crlf.json', "{\"level\":\"warn\",\"msg\":\"hot\",\"t\":1}\r\n");

        $records = LogReader::new($path, LogFormat::Json)->withLineMode(LineMode::Raw)->tail(1);

        $this->assertCount(1, $records);
        $this->assertSame("{\"level\":\"warn\",\"msg\":\"hot\",\"t\":1}\r", $records[0]->line);
        $this->assertSame(Level::Warn, $records[0]->level);
        $this->assertSame('hot', $records[0]->message);
        $this->assertSame(['t' => 1], $records[0]->fields);
    }

    public function testRawLineModeCountsWhitespaceOnlyLinesTowardTheLimit(): void
    {
        $path = $this->file('blank-end.log', "INF a\nINF b\n  \n\r\n");
        $reader = LogReader::new($path)->withLineMode(LineMode::Raw);

        $this->assertSame(["\r"], self::lines($reader->tail(1)), 'a log ending in a blank line answers that line');
        $this->assertSame(['INF b', '  ', "\r"], self::lines($reader->tail(3)));

        $first = $reader->follow(null, 2);
        $this->assertSame(['  ', "\r"], self::lines($first->records));
        \file_put_contents($path, "INF c\n \t\n", \FILE_APPEND);
        $this->assertSame([" \t"], self::lines($reader->follow($first->cursor, 2, null, 1)->records));
        $this->assertSame(['INF c', " \t"], self::lines($reader->follow($first->cursor, 2)->records));
    }

    public function testRawLineModeStillSkipsLinesWithNoBytes(): void
    {
        $path = $this->file('gaps.log', "INF a\n\n\nINF b\n\n");
        $reader = LogReader::new($path)->withLineMode(LineMode::Raw);

        $this->assertSame(['INF a', 'INF b'], self::lines($reader->tail(2)));
        $this->assertSame(['INF a', 'INF b'], self::lines($reader->follow(null, 5)->records));
    }

    public function testRawLineModeKeepsTheTornFinalLineHandling(): void
    {
        $path = $this->file('torn.log', "INF a\r\nINF in-fli");
        $reader = LogReader::new($path)->withLineMode(LineMode::Raw);

        $this->assertSame(["INF a\r", 'INF in-fli'], self::lines($reader->tail(5)), 'tail returns a line in flight');

        $first = $reader->follow(null, 5);
        $this->assertSame(["INF a\r", 'INF in-fli'], self::lines($first->records), "the fresh read answers tail()'s torn line");
        $this->assertSame(7, $first->cursor?->offset);
        \file_put_contents($path, "ght\r\n", \FILE_APPEND);
        $this->assertSame(["INF in-flight\r"], self::lines($reader->follow($first->cursor, 5)->records));
    }

    public function testRawLineModeKeepsTheByteBound(): void
    {
        $line = \str_repeat('y', 98) . "\r\n";
        $path = $this->file('huge.log', \str_repeat($line, 20000) . " \r\n"); // ~2 MB
        CountingReadStream::register();

        $records = LogReader::new(CountingReadStream::PROTOCOL . '://' . $path)->withLineMode(LineMode::Raw)->tail(3);

        $this->assertSame([\rtrim($line, "\n"), \rtrim($line, "\n"), " \r"], self::lines($records));
        $this->assertLessThan(4 * LogReader::CHUNK_BYTES, CountingReadStream::$bytesRead);
    }

    public function testRawLineModeJoinsLinesAcrossChunkBoundaries(): void
    {
        $long = \str_repeat('L', LogReader::CHUNK_BYTES * 2 + 5) . "\r";
        $path = $this->file('long.log', "INF a\r\n" . $long . "\n \n");
        $reader = LogReader::new($path)->withLineMode(LineMode::Raw);

        $this->assertSame([$long, ' '], self::lines($reader->tail(2)));
        $this->assertSame(["INF a\r", $long, ' '], self::lines($reader->follow(null, 5)->records));
    }

    public function testTailReadsBackThroughARotatedGeneration(): void
    {
        $this->file('rot.log.1', "INF old-one\nINF old-two\n");
        $current = $this->file('rot.log', "INF new-one\n");

        $this->assertSame(
            ['INF old-one', 'INF old-two', 'INF new-one'],
            self::lines(LogReader::new($current)->tail(4)),
        );
        $this->assertSame(
            ['INF old-two', 'INF new-one'],
            self::lines(LogReader::new($current)->tail(2)),
        );
    }

    public function testTailStopsAtTheKeepCeilingWhenGenerationsAreMissing(): void
    {
        // Only `.2` exists and `.1` does not: the walk stops at the gap,
        // because a generation whose predecessor is gone is not a contiguous
        // history the caller can trust.
        $this->file('gap.log.2', "INF orphan\n");
        $current = $this->file('gap.log', "INF here\n");

        $this->assertSame(['INF here'], self::lines(LogReader::new($current)->tail(5)));
    }

    public function testFollowCrossesARenameIntoTheGeneration(): void
    {
        $path = $this->file('cycle.log', "INF one\nINF two\n");
        $reader = LogReader::new($path);

        $first = $reader->follow(null, 2);
        $this->assertTrue($first->fresh);

        \file_put_contents($path, "INF three\n", FILE_APPEND);
        Rotator::new(1)->rotate($path);
        \file_put_contents($path, "INF four\n");

        $second = $reader->follow($first->cursor, 2);
        $this->assertFalse($second->fresh);
        $this->assertSame(['INF three', 'INF four'], self::lines($second->records));
        $this->assertSame((int) (\stat($path)['ino'] ?? 0), $second->cursor?->inode);
    }

    public function testTruncateInPlaceStillRestartsFresh(): void
    {
        $path = $this->file('trunc.log', "INF one\nINF two\n");
        $reader = LogReader::new($path);

        $first = $reader->follow(null, 2);
        $this->assertTrue($first->fresh);

        \file_put_contents($path, "INF short\n");

        $second = $reader->follow($first->cursor, 2);
        $this->assertTrue($second->fresh);
        $this->assertSame(['INF short'], self::lines($second->records));
    }

    /**
     * [sugar-log-025] Install filters on the reader's private stat seams:
     * the unknown-inode and unknown-mode regimes are platform gaps Linux
     * does not reproduce natively, so they are pinned through the
     * constructor fields (class-scoped mutate() — the PanicFormatterTest
     * constructor-seam pattern).
     *
     * @param array<string, \Closure> $filters
     */
    private static function seamed(LogReader $reader, array $filters): LogReader
    {
        return \Closure::bind(
            static fn (LogReader $r): LogReader => $r->mutate($filters),
            null,
            LogReader::class,
        )($reader);
    }

    /** Drop the reported inode to 0, the way a FAT-family volume reads. */
    private static function noInode(): \Closure
    {
        return static fn (array $stat): array => ['ino' => 0] + $stat;
    }

    /** Clear the mode type bits, the way a blind legacy stat reads. */
    private static function noModeType(): \Closure
    {
        return static fn (array $stat): array => ['mode' => (int) $stat['mode'] & ~0o170000] + $stat;
    }

    public function testFollowResumesOnFingerprintAndSizeWhenThePlatformReportsNoInode(): void
    {
        $path = $this->file('blind.log', "INF a\nINF b\n");
        $reader = LogReader::new($path);
        $cursor = $reader->follow(null, 5)->cursor;
        $this->assertNotNull($cursor);
        $this->assertNotSame(0, $cursor->inode, 'Linux reports the inode; the seam hides it');

        $blind = self::seamed($reader, ['fstatFilter' => self::noInode()]);
        \file_put_contents($path, "INF c\n", \FILE_APPEND);

        $next = $blind->follow($cursor, 5);
        $this->assertFalse($next->fresh, 'an unknown inode never breaks continuity the fingerprint and size still vouch for');
        $this->assertSame(['INF c'], self::lines($next->records));
        $this->assertSame(0, $next->cursor?->inode, 'the cursor handed on carries the unknown');
    }

    public function testFollowRestartsOnAnInodeBlindPlatformWhenTheBytesBeforeTheCursorMoved(): void
    {
        // copytruncate on a platform that reports no inode: with zero read
        // as *equal* the old test `0 === 0` passed for every file, so the
        // fingerprint plus size continuity is the only thing left carrying
        // the verdict — and it must.
        $path = $this->file('blind2.log', "INF a\nINF b\n");
        $reader = self::seamed(LogReader::new($path), ['fstatFilter' => self::noInode()]);
        $cursor = $reader->follow(null, 5)->cursor;
        $this->assertSame(0, $cursor?->inode);

        $handle = \fopen($path, 'r+');
        $this->assertNotFalse($handle);
        \ftruncate($handle, 0);
        \fwrite($handle, "INF x\nINF y\n");
        \fclose($handle);
        \clearstatcache(true, $path);

        $rewritten = $reader->follow($cursor, 5);
        $this->assertTrue($rewritten->fresh, 'zero is unknown, not equal: the changed bytes before the cursor decide');
        $this->assertSame(['INF x', 'INF y'], self::lines($rewritten->records));
    }

    public function testZeroInodeCursorResumesBlindAndRestartsOnAKnownInode(): void
    {
        $path = $this->file('blind3.log', "INF a\nINF b\n");
        $reader = LogReader::new($path);
        $cursor = $reader->follow(null, 5)->cursor;
        // A cursor as taken on an inode-less platform: same offset, same
        // fingerprint, inode unknown.
        $zero = new LogCursor($cursor->offset, 0, $cursor->fingerprint);

        $blind = self::seamed($reader, ['fstatFilter' => self::noInode()]);
        \file_put_contents($path, "INF c\n", \FILE_APPEND);
        $resumed = $blind->follow($zero, 5);
        $this->assertFalse($resumed->fresh, 'both-zero falls to the fingerprint plus size continuity, which holds');
        $this->assertSame(['INF c'], self::lines($resumed->records));

        \file_put_contents($path, "INF d\n", \FILE_APPEND);
        $mixed = $reader->follow($zero, 5);
        $this->assertTrue($mixed->fresh, 'a known file inode cannot be matched against an unknown cursor one: start over');
        $this->assertSame(['INF a', 'INF b', 'INF c', 'INF d'], self::lines($mixed->records));
    }

    public function testZeroInodeCursorIsNeverMatchedToARotatedGeneration(): void
    {
        // The finding's mis-read: after a non-rotation replacement with a
        // stale `.1` present, a zero cursor inode must not be matched to
        // the first generation whose inode also reads 0 — that is an
        // unrelated lineage served as the cursor's own history.
        $path = $this->file('gen.log', "INF new-file\n");
        $this->file('gen.log.1', "INF old-lineage-a\nINF old-lineage-b\n");
        $reader = LogReader::new($path);
        $cursor = new LogCursor(4, 0, \str_repeat('f', 32));

        $blind = self::seamed($reader, ['statFilter' => self::noInode()]);
        $chunk = $blind->follow($cursor, 5);
        $this->assertTrue($chunk->fresh, 'an unknown cursor inode matches no generation');
        $this->assertSame(['INF new-file'], self::lines($chunk->records));
    }

    public function testTailWindowFallsThroughToTheHandleCheckWhenLstatReportsNoModeBits(): void
    {
        $path = $this->file('modeless.log', "INF a\nINF b\n");
        $reader = self::seamed(LogReader::new($path), ['lstatFilter' => self::noModeType()]);

        $tail = $reader->tailWindow(5, ByteWindow::new());

        $this->assertSame(['INF a', 'INF b'], self::lines($tail->records), 'zero type bits are unknown, not \'not a regular file\'');
    }

    public function testTailWindowStillRefusesAPositivelyKnownNonRegularMode(): void
    {
        $path = $this->file('fifoish.log', "INF a\n");
        $reader = self::seamed(LogReader::new($path), [
            'lstatFilter' => static fn (array $stat): array
                => ['mode' => ((int) $stat['mode'] & ~0o170000) | 0o010000] + $stat,
        ]);

        $this->expectException(\RuntimeException::class);
        $reader->tailWindow(5, ByteWindow::new());
    }

    /**
     * [sugar-log-033] The cap is additive: a reader out of `new()` has none,
     * and a line of any length still comes back whole.
     */
    public function testMaxLineBytesIsUnboundedUntilItIsSet(): void
    {
        $long = \str_repeat('L', 3 * LogReader::CHUNK_BYTES + 7);
        $path = $this->file('uncapped.log', "INF a\n{$long}\n");
        $reader = LogReader::new($path);

        $this->assertNull($reader->maxLineBytes);
        $this->assertSame(['INF a', $long], self::lines($reader->tail(2)));
    }

    public function testWithMaxLineBytesReturnsANewReaderAndLeavesTheOriginal(): void
    {
        $reader = LogReader::new($this->file('wither.log', "INF a\n"));

        $capped = $reader->withMaxLineBytes(64);

        $this->assertNotSame($reader, $capped);
        $this->assertNull($reader->maxLineBytes);
        $this->assertSame(64, $capped->maxLineBytes);
    }

    public function testMaxLineBytesMustBeGreaterThanZero(): void
    {
        $reader = LogReader::new($this->file('zero.log', "INF a\n"));

        foreach ([0, -5] as $bytes) {
            try {
                $reader->withMaxLineBytes($bytes);
                $this->fail("a cap of {$bytes} must be refused");
            } catch (\InvalidArgumentException $e) {
                $this->assertSame("maxLineBytes must be greater than zero; got {$bytes}", $e->getMessage());
            }
        }
    }

    /**
     * [sugar-log-024] The generation knob is additive: a reader out of
     * `new()` walks nothing, which is the shape tailWindow() had before, and
     * tail()'s own SL-ROT-1 walk is untouched by the number either way.
     */
    public function testGenerationsDefaultsToZeroUntilItIsSet(): void
    {
        $this->file('genoff.log.1', "INF old\n");
        $path = $this->file('genoff.log', "INF a\n");
        $reader = LogReader::new($path);

        $this->assertSame(0, $reader->generations);
        $this->assertSame(['INF a'], self::lines($reader->tailWindow(5, ByteWindow::new())->records));
        $this->assertSame(['INF old', 'INF a'], self::lines($reader->tail(4)), 'the knob not set does not cap tail()');
        $this->assertSame(['INF old', 'INF a'], self::lines($reader->withGenerations(1)->tail(4)), 'nor does setting it');
    }

    public function testWithGenerationsReturnsANewReaderAndLeavesTheOriginal(): void
    {
        $reader = LogReader::new('/a.log');

        $walking = $reader->withGenerations(3);

        $this->assertNotSame($reader, $walking);
        $this->assertSame(0, $reader->generations, 'withGenerations must not touch the original');
        $this->assertSame(3, $walking->generations);
        $this->assertSame('/a.log', $walking->path);
        $this->assertSame(3, $walking->withPath('/b.log')->generations, 'other withers keep the cap');
    }

    public function testGenerationsMustNotBeNegative(): void
    {
        try {
            LogReader::new('/a.log')->withGenerations(-1);
            $this->fail('withGenerations(-1) should throw');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('-1', $e->getMessage());
        }
    }

    public function testTailCutsAnOverlongLineToItsFirstBytes(): void
    {
        $long = \str_repeat('T', 4_000);
        $path = $this->file('clip.log', "INF a\nINF b\n{$long}\nINF d\n");

        $records = LogReader::new($path)->withMaxLineBytes(500)->tail(4);

        $this->assertSame(['INF a', 'INF b', \substr($long, 0, 500), 'INF d'], self::lines($records));
    }

    /**
     * The carry loop is where the finding bites: a line longer than one
     * chunk is joined out of several, and the cap bounds the join, not each
     * step of it.
     */
    public function testTailCutsALineSpanningSeveralChunksToTheCap(): void
    {
        $long = \str_repeat('M', 4 * LogReader::CHUNK_BYTES + 11);
        $path = $this->file('span.log', "INF a\n{$long}\nINF b\n");

        $records = LogReader::new($path)->withMaxLineBytes(1_000)->tail(3);

        $this->assertSame(['INF a', \substr($long, 0, 1_000), 'INF b'], self::lines($records));
    }

    /**
     * Truncating a line is not skipping it: the scan still walks back to
     * where the overlong line begins, so the records tail() promised are the
     * records it answers.
     */
    public function testTailStillAnswersThePromisedCountPastAnOverlongLine(): void
    {
        $path = $this->file('count.log', "INF 1\nINF 2\n" . \str_repeat('G', 200_000) . "\nINF 4\nINF 5\n");

        $records = LogReader::new($path)->withMaxLineBytes(64)->tail(3);

        $this->assertSame([\str_repeat('G', 64), 'INF 4', 'INF 5'], self::lines($records));
    }

    public function testTailCutsALineInARotatedGenerationToo(): void
    {
        $this->file('genclip.log.1', "INF old\n" . \str_repeat('O', 30_000) . "\n");
        $current = $this->file('genclip.log', "INF new\n");

        $records = LogReader::new($current)->withMaxLineBytes(200)->tail(4);

        $this->assertSame(['INF old', \str_repeat('O', 200), 'INF new'], self::lines($records));
    }

    public function testFollowCutsAnOverlongLineToTheCap(): void
    {
        $path = $this->file('followclip.log', "INF 1\n" . \str_repeat('F', 20_000) . "\n");
        $reader = LogReader::new($path)->withMaxLineBytes(300);

        $first = $reader->follow(null, 5);
        $this->assertSame(['INF 1', \str_repeat('F', 300)], self::lines($first->records));

        \file_put_contents($path, \str_repeat('H', 9_000) . "\nINF last\n", \FILE_APPEND);
        $next = $reader->follow($first->cursor, 5);
        $this->assertFalse($next->fresh);
        $this->assertSame([\str_repeat('H', 300), 'INF last'], self::lines($next->records));
    }

    public function testTheRawLineModeCapsTheLineAsWritten(): void
    {
        $long = \str_repeat('R', 3_000) . "\r";
        $path = $this->file('rawclip.log', "{$long}\nshort\r\n");

        $records = LogReader::new($path)->withLineMode(LineMode::Raw)->withMaxLineBytes(100)->tail(2);

        $this->assertSame([\substr($long, 0, 100), "short\r"], self::lines($records));
    }

    /**
     * The hostile file the finding describes: one oversized line with no
     * newline after it, pointed at by a TUI that tails it. Bounded here
     * means the record is the cap long and the read never peaked above the
     * cap. The probe is the peak usage since the last reset, not what the
     * call leaves held: the multi-chunk carry a neutered clip would build
     * is freed again before tail() returns, so only the peak sees it
     * [sugar-log-033].
     */
    public function testOneOversizedUnterminatedLineYieldsABoundedStringNotAMemoryGrab(): void
    {
        $path = $this->file('hostile.log', \str_repeat('X', 4 * 1024 * 1024));
        $reader = LogReader::new($path)->withMaxLineBytes(4_096);

        \gc_collect_cycles();
        $baseline = \memory_get_usage(true);
        \memory_reset_peak_usage();
        $records = $reader->tail(1);
        $peak = \memory_get_peak_usage(true) - $baseline;
        $this->assertSame(\str_repeat('X', 4_096), $records[0]->line);
        $this->assertLessThan(1_000_000, $peak, "a capped read peaked {$peak} bytes over baseline for a 4 MB line");

        unset($records);
        \gc_collect_cycles();
        $baseline = \memory_get_usage(true);
        \memory_reset_peak_usage();
        $whole = LogReader::new($path)->tail(1);
        $uncappedPeak = \memory_get_peak_usage(true) - $baseline;
        $this->assertSame(4 * 1024 * 1024, \strlen($whole[0]->line), 'the default is the grab the cap closes');
        $this->assertGreaterThan($peak, $uncappedPeak, "the uncapped read peaked at {$uncappedPeak} bytes, no grab over the capped {$peak}");
    }
}
