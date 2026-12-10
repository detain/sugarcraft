<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use SugarCraft\Vterm\Buffer\Buffer;
use SugarCraft\Vterm\Cell;
use SugarCraft\Vterm\Handler\ScreenHandler;
use SugarCraft\Vterm\Screen\Screen;
use SugarCraft\Vterm\Snapshot;
use SugarCraft\Vterm\Terminal;

/**
 * Pins for the ranked hot-path work (ranks 75 to 77): the reply ring's
 * resident-bytes counter must equal the sum it replaced, the full-grid
 * compares must stay identical under the row-hoist + identity fastpath,
 * and snapshot capture must keep freezing an independent grid.
 */
final class PerfHotRanksTest extends TestCase
{
    public function testReplyResidentCounterTracksTheRingSum(): void
    {
        $handler = new ScreenHandler(new Buffer(80, 24));
        $counter = new ReflectionProperty(ScreenHandler::class, 'replyResidentBytes');
        $counter->setAccessible(true);
        $ring = new ReflectionProperty(ScreenHandler::class, 'replies');
        $ring->setAccessible(true);
        $push = new ReflectionMethod(ScreenHandler::class, 'reply');
        $push->setAccessible(true);

        for ($i = 0; $i < 2000; $i++) {
            $push->invoke($handler, str_repeat('x', 1 + $i % 37));
            // Reflection hands the ring back as mixed; its declared contract is
            // list<string> (ScreenHandler::$replies). print_r(x, true) returns
            // string input verbatim, so the summed lengths match strlen-exactly
            // for every real entry while staying analysable from mixed.
            $ringBytes = array_sum(array_map(
                static fn(mixed $reply): int => strlen(print_r($reply, true)),
                (array) $ring->getValue($handler),
            ));
            self::assertSame(
                $ringBytes,
                $counter->getValue($handler),
                'the counter must equal the summed ring length after every push (rank 75)'
            );
        }
        self::assertGreaterThan(0, $handler->replyOverflowCount());
    }

    public function testResidentCounterSelfHealsAfterExternalDrain(): void
    {
        $handler = new ScreenHandler(new Buffer(80, 24));
        $counter = new ReflectionProperty(ScreenHandler::class, 'replyResidentBytes');
        $counter->setAccessible(true);
        $push = new ReflectionMethod(ScreenHandler::class, 'reply');
        $push->setAccessible(true);

        $push->invoke($handler, 'first');
        $push->invoke($handler, 'second');
        self::assertSame(11, $counter->getValue($handler));

        // The documented full-clear drain: consumers set the public ring
        // to [] without (and never able to) decrement the counter.
        $handler->replies = [];
        $push->invoke($handler, 'abc');
        self::assertSame(3, $counter->getValue($handler), 're-seed on the first push into a drained ring');
        $push->invoke($handler, 'de');
        self::assertSame(5, $counter->getValue($handler));
    }

    public function testRowHoistedDiffMatchesExpectedChangeList(): void
    {
        $a = new Buffer(40, 8);
        $b = new Buffer(40, 8);
        $b->put(0, 2, new Cell('x'));
        $b->put(3, 5, new Cell('y'));

        $changes = Screen::fromBuffer($a)->diff(Screen::fromBuffer($b));
        self::assertCount(2, $changes);
        self::assertSame(0, $changes[0]['row']);
        self::assertSame(2, $changes[0]['col']);
        self::assertTrue($changes[0]['prev']->equals(Cell::empty()));
        self::assertSame('x', $changes[0]['next']->char);
        self::assertSame(3, $changes[1]['row']);
        self::assertSame(5, $changes[1]['col']);
        self::assertSame('y', $changes[1]['next']->char);
    }

    public function testDiffOfCopiedGridsIsAlwaysEmpty(): void
    {
        $a = new Buffer(24, 6);
        $a->put(1, 1, new Cell('q'));
        $b = clone $a;
        self::assertSame([], Screen::fromBuffer($a)->diff(Screen::fromBuffer($b)));
        self::assertTrue($a->equals($b));
    }

    public function testBufferEqualsFindsASingleDifference(): void
    {
        $a = new Buffer(32, 6);
        $b = new Buffer(32, 6);
        self::assertTrue($a->equals($b));
        $b->put(1, 1, new Cell('q'));
        self::assertFalse($a->equals($b));
        self::assertFalse($b->equals($a));
    }

    public function testFacadeSnapshotStillFreezesIndependentGrid(): void
    {
        $term = Terminal::new(20, 4);
        $term->feed('one');
        $snap = $term->snapshot(1.0);
        // No assertInstanceOf here: snapshot() declares Snapshot as its
        // return type, so the check would be tautological (PHPStan 2.4
        // flags it). The freeze pin below is the live check.
        $term->feed('two');

        $screen = Screen::fromBuffer($snap->grid);
        self::assertSame('o', $screen->cell(0, 0)->char);
        self::assertSame('e', $screen->cell(0, 2)->char);
        self::assertSame(' ', $screen->cell(0, 3)->char, 'later feed must not leak into the frozen snapshot');
        self::assertSame(1, $snap->revision);
        self::assertSame(2, $term->revision());
    }
}
