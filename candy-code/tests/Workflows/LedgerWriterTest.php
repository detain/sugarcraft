<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Workflows\ItemJournal;
use SugarCraft\Code\Workflows\LedgerWriter;

/**
 * What a stage's progress costs to keep, and what a reader finds: the record
 * folded with its journal is always the ledger as it last stood.
 */
final class LedgerWriterTest extends TestCase
{
    private string $dir;

    private string $record;

    private int $nowMs = 0;

    /** Whole writes of the record, and their bytes. */
    private int $writes = 0;

    private int $written = 0;

    private int $failing = 0;

    /** @var array<int, array<string, mixed>> */
    private array $items = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/candy_code_ledger_writer_' . uniqid('', true);
        mkdir($this->dir);
        $this->record = $this->dir . '/run.json';
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    public function testWhatIsWrittenGrowsWithWhatTheItemsProducedNotWithItsSquare(): void
    {
        $cost = [];
        foreach ([500, 2000] as $count) {
            [$this->items, $this->writes, $this->written] = [[], 0, 0];
            // Counted in bytes: thousands of waits for a busy disk took over a minute.
            $writer = $this->writer(new ItemJournal($this->record, static fn (): bool => true));
            for ($i = 0; $i < $count; ++$i) {
                $a = ['a' => ['status' => 'completed', 'output' => str_repeat('a', 2000)]];
                $this->put($writer, $i, ['status' => 'running', 'steps' => $a]);
                $this->put($writer, $i, ['status' => 'completed', 'steps' => $a + ['b' => ['status' => 'completed', 'output' => str_repeat('b', 2000)]]]);
            }
            self::assertSame($this->items, $this->read()['mapProgress']['items']);
            $cost[$count] = [$this->writes, $this->written];
        }

        self::assertLessThanOrEqual(8, $cost[2000][0], 'whole writes for 2000 items');
        self::assertLessThanOrEqual($cost[500][0] + 2, $cost[2000][0], 'four times the items are two doublings');
        self::assertLessThan(3 * 2000 * 4200, $cost[2000][1], 'and their bytes a small multiple of what was produced');
    }

    public function testAStepIsWrittenOnceHoweverManyFollow(): void
    {
        $writer = $this->writer();
        $steps = [];
        foreach (range('a', 'j') as $name) {
            $steps[$name] = ['status' => 'completed', 'output' => str_repeat($name, 1000)];
            $this->put($writer, 0, ['status' => 'running', 'steps' => $steps]);
        }

        self::assertSame(1, $this->writes);
        self::assertLessThan(11_000, $this->journalSize());
        self::assertSame($this->items, $this->read()['mapProgress']['items']);
    }

    /** An item that starts over in another way must not keep the steps of the first. */
    public function testAStepThatWentAwayIsGoneForTheReaderToo(): void
    {
        $writer = $this->writer();
        $this->put($writer, 0, ['status' => 'running', 'steps' => ['a' => ['output' => '1'], 'b' => ['output' => '2']]]);
        $this->put($writer, 0, ['status' => 'running', 'steps' => ['n' => ['output' => '3']]]);
        $this->put($writer, 0, ['status' => 'running', 'steps' => ['n' => ['output' => '3'], 'a' => ['output' => '4']]]);
        self::assertSame(['n' => ['output' => '3'], 'a' => ['output' => '4']], $this->read()['mapProgress']['items'][0]['steps']);
        self::assertSame(1, $this->writes);
    }

    public function testALineCutShortCostsOnlyItself(): void
    {
        $writer = $this->writer();
        $this->put($writer, 0, ['status' => 'completed', 'steps' => []]);
        $this->put($writer, 1, ['status' => 'completed', 'steps' => []]);
        $this->put($writer, 2, ['status' => 'completed', 'steps' => []]);
        $journal = ItemJournal::pathFor($this->record);
        file_put_contents($journal, substr((string) file_get_contents($journal), 0, -9));

        self::assertSame([0, 1], array_keys($this->read()['mapProgress']['items']));
        $read = $this->read();
        self::assertSame([2, 20, 0.5], [$read['agentsDispatched'], $read['totalTokens'], $read['totalCost']], 'the count and the spend of the last whole line');
    }

    /** Killed between the record's rename and the removal of the journal it replaced. */
    public function testAJournalOfAnotherWriteOfTheRecordIsNotRead(): void
    {
        $writer = $this->writer();
        $this->put($writer, 0, ['status' => 'running', 'steps' => []]);
        $this->put($writer, 0, ['status' => 'failed', 'steps' => []]);
        $record = json_decode((string) file_get_contents($this->record), true);

        self::assertSame('failed', $this->read()['mapProgress']['items'][0]['status']);
        self::assertSame('running', ItemJournal::fold($this->record, ['itemJournal' => 'later'] + $record)['mapProgress']['items'][0]['status']);
    }

    /** Until the resumed run has written the record itself, the killed one's journal is all there is. */
    public function testDetachingLeavesTheFileAndDroppingRemovesIt(): void
    {
        $journal = new ItemJournal($this->record);
        $writer = $this->writer($journal);
        $this->put($writer, 0, ['status' => 'running', 'steps' => []]);
        $this->put($writer, 1, ['status' => 'running', 'steps' => []]);

        $journal->detach();
        self::assertFalse($journal->append(2, [], ['dispatched' => 0, 'tokens' => 0, 'cost' => 0.0]));
        self::assertSame([0, 1], array_keys($this->read()['mapProgress']['items']));

        $journal->drop();
        self::assertSame(0, $this->journalSize());
    }

    public function testAFailedWriteIsOwedAndPaidByTheNextOneOrAfterAWhile(): void
    {
        $this->failing = 2;
        $writer = $this->writer();
        $this->put($writer, 0, ['status' => 'completed', 'steps' => []]);
        $writer->tick();
        self::assertSame(1, $this->failing, 'not tried again at once');
        $this->nowMs = 1000;
        $writer->tick();
        self::assertSame([0, 0], [$this->failing, $this->writes]);
        $this->nowMs = 1500;
        $this->put($writer, 1, ['status' => 'completed', 'steps' => []]);
        self::assertSame($this->items, $this->read()['mapProgress']['items']);
        $this->nowMs = 9000;
        $writer->tick();
        self::assertSame(1, $this->writes, 'and is owed no more');
    }

    /** @return iterable<string, array{int, bool, int}> how long an item takes, whether it must be safe at once, and the waits of 300 */
    public static function paces(): iterable
    {
        yield 'items that take longer than ten waits' => [40, false, 300];
        yield 'items of no time' => [1, false, 12];
        yield 'items of no time on a plan board' => [1, true, 300];
    }

    /**
     * The disk is waited for, 3 ms each time, for each finished item where that
     * is a small part of the time, and for several together where it is not.
     *
     * @dataProvider paces
     */
    public function testAFinishedItemIsSafeFromACrashOfTheMachineAtASmallPartOfTheTime(int $itemMs, bool $atOnce, int $atMost): void
    {
        $waits = 0;
        $safe = 0;
        $journal = new ItemJournal($this->record, function ($file) use (&$waits, &$safe): bool {
            ++$waits;
            $this->nowMs += 3;
            $safe = (int) fstat($file)['size'];

            return true;
        });
        $writer = $this->writer($journal);
        $this->put($writer, 0, ['status' => 'completed', 'steps' => []]);
        $worked = 0;
        for ($i = 1; $i <= 300; ++$i) {
            $this->nowMs += $itemMs;
            $worked += $itemMs;
            $this->put($writer, $i, ['status' => 'completed', 'steps' => []], $atOnce);
            if ($atMost === 300) {
                self::assertSame($this->journalSize(), $safe);
            }
        }
        self::assertLessThanOrEqual($atMost, $waits);
        self::assertGreaterThan(0, $waits);
        self::assertTrue($atOnce || $waits * 3 * 10 <= $worked + 30, 'a tenth of the time, and the first wait');

        $this->nowMs += 30;
        $writer->tick();
        self::assertSame($this->journalSize(), $safe, 'and the last ones soon after');
        $before = $waits;
        $this->nowMs += 1000;
        $writer->tick();
        self::assertSame($before, $waits, 'nothing new, nothing to wait for');
    }

    /** @param array<string, mixed> $row */
    private function put(LedgerWriter $writer, int $index, array $row, bool $atOnce = false): void
    {
        $this->items[$index] = $row;
        $writer->item($index, $row, ['dispatched' => \count($this->items), 'tokens' => 10 * \count($this->items), 'cost' => 0.5], atOnce: $atOnce);
    }

    /** Not through the seam: what the system itself is asked for. */
    public function testTheDiskItselfIsWaitedFor(): void
    {
        $journal = new ItemJournal($this->record);
        $of = static fn (string $property): mixed => (new \ReflectionProperty(ItemJournal::class, $property))->getValue($journal);
        $writer = $this->writer($journal);
        $this->put($writer, 0, ['status' => 'running', 'steps' => []]);
        $this->put($writer, 1, ['status' => 'completed', 'steps' => []], atOnce: true);

        self::assertTrue($of('placed'), 'the file, and the directory that names it');
        self::assertTrue($of('waitForDisk')($of('handle')), 'the system can do it for such a file');
        self::assertSame($this->items, $this->read()['mapProgress']['items']);
    }

    private function writer(?ItemJournal $journal = null): LedgerWriter
    {
        $journal ??= new ItemJournal($this->record);

        return new LedgerWriter(function () use ($journal): void {
            if ($this->failing > 0) {
                --$this->failing;
                throw new \RuntimeException('disk full');
            }
            $base = ItemJournal::newBase();
            $bytes = file_put_contents($this->record, json_encode(['mapProgress' => ['items' => $this->items], 'itemJournal' => $base]));
            $journal->rebase($base, $this->items);
            ++$this->writes;
            $this->written += (int) $bytes;
        }, $journal, fn (): int => $this->nowMs * 1_000_000);
    }

    /** @return array<string, mixed> */
    private function read(): array
    {
        return ItemJournal::fold($this->record, json_decode((string) file_get_contents($this->record), true));
    }

    private function journalSize(): int
    {
        clearstatcache();

        return (int) @filesize(ItemJournal::pathFor($this->record));
    }
}
