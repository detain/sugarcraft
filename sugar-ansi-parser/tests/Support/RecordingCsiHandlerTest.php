<?php

declare(strict_types=1);

namespace SugarCraft\AnsiParser\Tests\Support;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use SugarCraft\AnsiParser\Parser\CsiHandler;
use SugarCraft\AnsiParser\Parser\GridAwareCsiHandler;
use SugarCraft\AnsiParser\Support\RecordingCsiHandler;

/**
 * Pins the shipped recording double (finding sugar-ansi-parser-006): the
 * DebugHandler log vocabulary, the configured-grid answers, the filter
 * helper, and the maxRows ring whose batched drops are signalable through
 * the public $dropped counter (finding sugar-ansi-parser-017).
 */
final class RecordingCsiHandlerTest extends TestCase
{
    public function testRecordsTypedRowsInDebugHandlerVocabulary(): void
    {
        $rec = new RecordingCsiHandler();

        $rec->printable('x');
        $rec->cuu(3);
        $rec->cup(2, 10);
        $rec->decset(1000, 63);
        $rec->cr();

        $this->assertSame([
            ['type' => 'printable', 'detail' => 'x'],
            ['type' => 'cuu', 'detail' => 3],
            ['type' => 'cup', 'detail' => ['row' => 2, 'col' => 10]],
            ['type' => 'decset', 'detail' => ['mode' => 1000, 'prefix' => 63]],
            ['type' => 'cr', 'detail' => null],
        ], $rec->log);
    }

    public function testGridQueriesAnswerConfiguredGeometryAndAreRecorded(): void
    {
        // Defaults mirror the 25x80 dev grid every consumer double assumed;
        // a spy records its own queries too — "which geometry the adapter
        // asked for" is part of the observable truth.
        $default = new RecordingCsiHandler();
        $this->assertSame(25, $default->gridRows());
        $this->assertSame(80, $default->gridCols());

        $custom = new RecordingCsiHandler(10, 40);
        $this->assertSame(10, $custom->gridRows());
        $this->assertSame(40, $custom->gridCols());
        $this->assertSame([
            ['type' => 'gridRows', 'detail' => null],
            ['type' => 'gridCols', 'detail' => null],
        ], $custom->log);
    }

    public function testFilterReturnsOnlyMatchingRows(): void
    {
        $rec = new RecordingCsiHandler();
        $rec->cuu(3);
        $rec->cud(1);
        $rec->cuu(5);

        $this->assertSame([
            ['type' => 'cuu', 'detail' => 3],
            ['type' => 'cuu', 'detail' => 5],
        ], $rec->filter('cuu'));
        $this->assertSame([], $rec->filter('rep'));
    }

    public function testCapKeepsTheMostRecentRowsAndCountsEveryDrop(): void
    {
        $rec = new RecordingCsiHandler(maxRows: 3);
        foreach ([1, 2, 3, 4, 5] as $count) {
            $rec->cuu($count);
        }

        // Batched ring: below the transient ceiling (3 + min(4096, 3) = 6)
        // nothing has been trimmed yet — the old per-append shift would
        // already answer [3, 4, 5] with dropped=2 here.
        $this->assertSame([1, 2, 3, 4, 5], array_column($rec->log, 'detail'));
        $this->assertSame(5, count($rec->log));
        $this->assertSame(0, $rec->dropped);

        foreach ([6, 7] as $count) {
            $rec->cuu($count);
        }

        // The 7th append crosses the ceiling; ONE splice takes the whole
        // surplus (7 - 3 = 4 rows) so the ring rests at its target again.
        $this->assertSame([5, 6, 7], array_column($rec->log, 'detail'));
        $this->assertSame(3, count($rec->log));
        $this->assertSame(4, $rec->dropped);

        $rec->resetLog();
        $this->assertSame([], $rec->log);
        $this->assertSame(0, $rec->dropped);
    }

    public function testEvictionIsBatchedAtTheTransientCeiling(): void
    {
        $cap = 3;
        $grace = min(RecordingCsiHandler::EVICT_GRACE_ROWS, $cap);
        $rec = new RecordingCsiHandler(maxRows: $cap);

        // Fill exactly to the ceiling cap + grace: still zero drops, the
        // transient residency is documented shape, not drift.
        for ($i = 1; $i <= $cap + $grace; $i++) {
            $rec->cuu($i);
        }
        $this->assertSame($cap + $grace, count($rec->log));
        $this->assertSame(0, $rec->dropped);

        // One row past the ceiling evicts the whole surplus in a single
        // splice: >= grace rows at once, never the one-per-append shift.
        $rec->cuu($cap + $grace + 1);
        $this->assertSame($cap, count($rec->log));
        $this->assertGreaterThanOrEqual($grace, $rec->dropped);
        // Every evicted row is counted exactly: appended = remaining + dropped.
        $this->assertSame(7, count($rec->log) + $rec->dropped);
    }

    public function testDefaultIsTheBoundedRingAndNullOptsOut(): void
    {
        // STEP-19 posture flip: the shipped default is the bounded ring
        // (same rationale as DebugHandler's MAX_LOG_ROWS recommendation), and
        // unbounded is an explicit maxRows: null opt-in.
        $maxRows = (new ReflectionMethod(RecordingCsiHandler::class, '__construct'))->getParameters()[2];
        $this->assertSame(RecordingCsiHandler::MAX_ROWS, $maxRows->getDefaultValue());

        $bounded = new RecordingCsiHandler();
        $bounded->cuu(1);
        $this->assertCount(1, $bounded->log);
        $this->assertSame(0, $bounded->dropped);

        $unbounded = new RecordingCsiHandler(maxRows: null);
        for ($i = 1; $i <= 7; $i++) {
            $unbounded->cuu($i);
        }
        $this->assertCount(7, $unbounded->log);
        $this->assertSame(0, $unbounded->dropped);
    }

    public function testBareAccessorsMirrorThePublicPropsAndCopyByValue(): void
    {
        // (finding 033) the accessors are read-only doors: the array
        // crosses by value, so forging a returned row never forges the
        // sink, and dropped() agrees with the public counter it shadows.
        $rec = new RecordingCsiHandler(maxRows: 2);
        foreach ([1, 2, 3, 4, 5] as $count) {
            $rec->cuu($count);
        }

        // Batched ring (STEP-19 shape): the 5th append crosses the
        // transient ceiling 2 + min(4096, 2) = 4; ONE splice takes the
        // surplus, leaving [4, 5] with 3 rows counted as dropped.
        $log = $rec->log();
        $this->assertSame($rec->log, $log);
        $log[0]['detail'] = 'forged';
        $this->assertSame(4, $rec->log[0]['detail']);
        $this->assertSame($rec->dropped, $rec->dropped());
        $this->assertSame(3, $rec->dropped());

        $rec->resetLog();
        $this->assertSame([], $rec->log());
        $this->assertSame(0, $rec->dropped());
    }

    public function testRosterCoversEveryInterfaceMethod(): void
    {
        // The compile-time guarantee (final class implements
        // GridAwareCsiHandler, which extends CsiHandler) breaks THIS roster
        // pin too, so a future interface addition forces a deliberate
        // update here rather than silent default-return drift. The geometry
        // pair lives on the capability side ever since finding
        // sugar-ansi-parser-028, so it is pinned against its own interface.
        $interface = array_map(
            static fn (object $m): string => $m->getName(),
            (new ReflectionClass(CsiHandler::class))->getMethods()
        );
        sort($interface);

        $expected = [
            'cbt', 'cht', 'cr', 'cub', 'cud', 'cuf', 'cup', 'cuu', 'dch',
            'decrst', 'decset', 'decstbm', 'dl', 'ed', 'el',
            'hvp', 'ich', 'il', 'lf', 'printable', 'rep', 'scorc', 'scosc', 'sd',
            'sgr', 'su', 'tbc',
        ];
        $this->assertSame($expected, $interface);

        // getMethods() on an interface also lists the inherited contract, so
        // the capability's OWN surface is filtered to its declaring class.
        $capability = array_map(
            static fn (object $m): string => $m->getName(),
            array_filter(
                (new ReflectionClass(GridAwareCsiHandler::class))->getMethods(),
                static fn (object $m): bool => $m->getDeclaringClass()->getName() === GridAwareCsiHandler::class,
            ),
        );
        sort($capability);
        $this->assertSame(['gridCols', 'gridRows'], $capability);
        $this->assertInstanceOf(GridAwareCsiHandler::class, new RecordingCsiHandler());

        $classMethods = array_map(
            static fn (object $m): string => $m->getName(),
            (new ReflectionClass(RecordingCsiHandler::class))->getMethods()
        );
        foreach ($interface as $method) {
            $this->assertContains($method, $classMethods, "recorder must define {$method}");
        }
    }
}
