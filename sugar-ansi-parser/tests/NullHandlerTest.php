<?php

declare(strict_types=1);

namespace SugarCraft\AnsiParser\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\AnsiParser\Parser\BulkPrintHandler;
use SugarCraft\AnsiParser\Parser\HandlerAdapter;
use SugarCraft\AnsiParser\Parser\NullHandler;
use SugarCraft\AnsiParser\Parser\RecordingOscHandler;
use SugarCraft\AnsiParser\Parser\Parser;
use SugarCraft\AnsiParser\Support\RecordingCsiHandler;

/**
 * The partial-implementation shape the un-finaled base sells (finding
 * sugar-ansi-parser-011): one overridden CSI leg, every other leg left to
 * the inherited counting no-ops.
 */
final class CsiOnlySink extends NullHandler
{
    /** @var list<int> final bytes of every CSI dispatch the override saw */
    public array $finals = [];

    public function csiDispatch(int $final, array $params, int $prefix, int $intermediate): void
    {
        $this->finals[] = $final;
    }
}

/**
 * The shipped null sink (finding sugar-ansi-parser-005): seven no-ops that
 * count, exact per-event-family totals walked by a real stream, and the
 * documented decision to stay OUT of the bulk-print capability so the
 * counters keep rune truth.
 */
final class NullHandlerTest extends TestCase
{
    public function testCountersTrackEveryEventFamilyOfAFedStream(): void
    {
        $null = new NullHandler();
        $parser = new Parser($null);

        // 'a','b' prints; BEL executes; CSI 3A dispatches; ESC M dispatches;
        // OSC closes on BEL (in-string BEL is a terminator, not an execute);
        // DCS closed by C1 ST (an ESC-backslash ST would ALSO count its
        // backslash as an esc dispatch — the sap-12 discovery — so this leg
        // deliberately uses \x9c to keep the esc total unambiguous).
        $parser->feed("ab\x07\x1b[3A\x1bM\x1b]0;t\x07\x1bP1qd\x9c\x98x\x9c");

        $this->assertSame(2, $null->printCount());
        $this->assertSame(1, $null->executeCount());
        $this->assertSame(1, $null->csiCount());
        $this->assertSame(1, $null->escCount());
        $this->assertSame(1, $null->oscCount());
        $this->assertSame(1, $null->dcsCount());
        $this->assertSame(1, $null->sosPmApcCount());
    }

    public function testNullSinkStaysOutOfTheBulkCapabilitySoPrintCountsRunes(): void
    {
        // The documented choice (finding 005): a null sink wants byte-level
        // per-char truth, so it implements the classic Handler only. If it
        // ever gained printRun(), a bulk stream would count RUNS here and
        // silently change the accessor's meaning.
        $this->assertNotInstanceOf(BulkPrintHandler::class, new NullHandler());

        $null = new NullHandler();
        (new Parser($null))->feed("two words");
        $this->assertSame(9, $null->printCount(), 'every printable byte arrived per-char, space included');
    }

    public function testWorksAsTheAdapterFallbackCountingWhatTheSieveDrops(): void
    {
        // Dogfood pairing: the just-shipped RecordingCsiHandler on the typed
        // side, NullHandler as $fallback — the sieve's consumed leg records,
        // the dropped leg counts, and neither double sees the other's events.
        $rec = new RecordingCsiHandler();
        $null = new NullHandler();
        $parser = new Parser(new HandlerAdapter($rec, new RecordingOscHandler(), $null));

        $parser->feed("\x09ab\x07\x1bM");

        $this->assertSame([
            ['type' => 'cht', 'detail' => 1],
            ['type' => 'printable', 'detail' => 'a'],
            ['type' => 'printable', 'detail' => 'b'],
        ], $rec->log);
        $this->assertSame(1, $null->executeCount()); // BEL — dropped by the sieve, counted here
        $this->assertSame(1, $null->escCount());     // ESC M — same
        $this->assertSame(0, $null->printCount());   // prints were consumed, not dropped
    }

    public function testIsThePartialImplementationBaseNotAFinalSink(): void
    {
        // Finding sugar-ansi-parser-011: un-finaled so partial consumers
        // extend the shipped no-ops instead of hand-rolling stub bodies.
        $this->assertFalse((new \ReflectionClass(NullHandler::class))->isFinal());
        $this->assertInstanceOf(NullHandler::class, new CsiOnlySink());
    }

    public function testSubclassOverridesOneLegAndInheritsTheCountingNoOps(): void
    {
        // The cure's shape: handle the leg you care about, leave the rest to
        // the base. The override owes no parent() call — every parent body
        // is pure private counting — so the base's own csiCount() stays 0
        // while the un-overridden legs keep counting.
        $sink = new CsiOnlySink();
        $parser = new Parser($sink);

        // Same stream as the counter pin above (its \x9c ST choice included).
        $parser->feed("ab\x07\x1b[3A\x1bM\x1b]0;t\x07\x1bP1qd\x9c\x98x\x9c");

        $this->assertSame([ord('A')], $sink->finals, 'the overridden leg observed the CSI dispatch');
        $this->assertSame(0, $sink->csiCount(), 'an override that skips parent() keeps the base counter untouched');
        $this->assertSame(2, $sink->printCount());
        $this->assertSame(1, $sink->executeCount());
        $this->assertSame(1, $sink->escCount());
        $this->assertSame(1, $sink->oscCount());
        $this->assertSame(1, $sink->dcsCount());
        $this->assertSame(1, $sink->sosPmApcCount());
    }

    public function testSubclassAsAdapterFallbackStaysSilentOnOverriddenAndInheritedLegs(): void
    {
        // The sap-S16 prereq pin: with the subclass wired as $fallback,
        // sieve-dropped events route to it — the overridden CSI leg and the
        // inherited ESC leg alike — and the no-fallback deprecation never
        // fires on a NullHandler-overridden path.
        $rec = new RecordingCsiHandler();
        $sink = new CsiOnlySink();
        $parser = new Parser(new HandlerAdapter($rec, new RecordingOscHandler(), $sink));

        // VPA `9d` is outside the adapter's mapped finals and ESC M ends the
        // ESC family on the sieve — both drop through to the fallback.
        $raised = self::captureNotices(function () use ($parser): void {
            $parser->feed("\x1b[9d\x1bM");
        });

        $this->assertSame([], $raised, 'a wired fallback — subclass or not — never announces');
        $this->assertSame([ord('d')], $sink->finals, 'the overridden leg receives the sieve-dropped CSI');
        $this->assertSame(1, $sink->escCount(), 'the inherited leg receives the dropped ESC');
        $this->assertSame([], $rec->log, 'the typed side stays blind to what the sieve dropped');
    }

    /**
     * Run $fn with every E_USER_DEPRECATED it raises captured, so the
     * pins hold regardless of test ordering or the run's deprecation
     * display settings (same idiom as HandlerAdapterFallbackTest).
     *
     * @return list<string>
     */
    private static function captureNotices(callable $fn): array
    {
        $raised = [];
        set_error_handler(static function (int $severity, string $message) use (&$raised): bool {
            if ($severity === E_USER_DEPRECATED) {
                $raised[] = $message;

                return true;
            }

            return false;
        });

        try {
            $fn();
        } finally {
            restore_error_handler();
        }

        return $raised;
    }
}
