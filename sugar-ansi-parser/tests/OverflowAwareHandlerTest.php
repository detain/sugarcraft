<?php

declare(strict_types=1);

namespace SugarCraft\AnsiParser\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\AnsiParser\Parser\DebugHandler;
use SugarCraft\AnsiParser\Parser\Handler;
use SugarCraft\AnsiParser\Parser\OverflowAwareHandler;
use SugarCraft\AnsiParser\Parser\Parser;
use SugarCraft\AnsiParser\Parser\SosPmApcKind;

/**
 * The optional {@see OverflowAwareHandler} capability: the parser pushes the
 * string-buffer truncation signal to handlers that opted in, at the clip
 * point itself — before the dispatch whose payload the clip truncated
 * (finding sugar-ansi-parser-012, the overflow half of the door
 * SubparamsAwareHandlerTest pins for subparameters).
 *
 * Three properties carry the design, and all are pinned here:
 *
 *  - an overflow-clipped string pushes `stringOverflow(cap)` exactly once,
 *    pre-dispatch, edge-triggered across the flood;
 *  - the push rides the clip event, so it precedes its dispatch by
 *    construction and carries the cap as an argument — the handler never
 *    reaches back into the parser (no pull window to miss);
 *  - a handler that did not opt in is dispatched bit-for-bit as before.
 */
final class OverflowPushRecorder implements OverflowAwareHandler
{
    /** @var list<int> one entry per stringOverflow() push: the cap it carried */
    public array $pushes = [];

    /** @var list<string> ordered event log: pushes interleaved with dispatches */
    public array $events = [];

    public function stringOverflow(int $maxBytes): void
    {
        $this->pushes[] = $maxBytes;
        $this->events[] = 'push:' . $maxBytes;
    }

    public function printChar(string $rune): void
    {
    }

    public function execute(int $byte): void
    {
    }

    public function escDispatch(int $final, int $intermediate): void
    {
    }

    public function csiDispatch(int $final, array $params, int $prefix, int $intermediate): void
    {
        $this->events[] = 'csi';
    }

    public function oscDispatch(string $data): void
    {
        $this->events[] = 'osc:' . strlen($data);
    }

    public function dcsDispatch(int $final, array $params, int $prefix, int $intermediate, string $data): void
    {
        $this->events[] = 'dcs:' . strlen($data);
    }

    public function sosPmApcDispatch(string|SosPmApcKind $kind, string $data): void
    {
        $this->events[] = SosPmApcKind::wire($kind) . ':' . strlen($data);
    }
}

final class OverflowAwareHandlerTest extends TestCase
{
    private const CAP = 8;

    /** @return array<string, callable(string): string> one wrapper per string leg */
    private static function legs(): array
    {
        return [
            'osc' => static fn(string $p): string => "\x1b]" . $p . "\x07",
            'dcs' => static fn(string $p): string => "\x1bPq" . $p . "\x9c",
            'sos' => static fn(string $p): string => "\x1bX" . $p . "\x9c",
            'pm'  => static fn(string $p): string => "\x1b^" . $p . "\x9c",
            'apc' => static fn(string $p): string => "\x1b_" . $p . "\x9c",
        ];
    }

    /** @return array{OverflowPushRecorder, Parser} */
    private static function cappedPusher(int $cap = self::CAP): array
    {
        $handler = new OverflowPushRecorder();
        return [$handler, new Parser($handler, false, $cap)];
    }

    public function testOverflowClippedOscPushesCapOnceBeforeDispatch(): void
    {
        // The acceptance pin: a flooded OSC fires stringOverflow(cap) once,
        // pre-dispatch, and the consuming dispatch clears the pull latch.
        [$handler, $parser] = self::cappedPusher();
        $parser->parseComplete("\x1b]" . str_repeat('x', self::CAP + 250) . "\x07");

        self::assertSame([self::CAP], $handler->pushes, 'one push, carrying the configured cap');
        self::assertSame(
            ['push:' . self::CAP, 'osc:' . self::CAP],
            $handler->events,
            'the push lands before the dispatch that carries the clipped payload',
        );
        self::assertFalse(
            $parser->stringOverflowed(),
            'the consuming dispatch clears the pull latch, exactly as before',
        );
    }

    public function testPushFiresOnEveryStringLeg(): void
    {
        foreach (self::legs() as $kind => $leg) {
            [$handler, $parser] = self::cappedPusher();
            $parser->parseComplete($leg(str_repeat('x', self::CAP + 250)));

            self::assertSame([self::CAP], $handler->pushes, "$kind leg pushes once");
            self::assertSame(
                ['push:' . self::CAP, $kind . ':' . self::CAP],
                $handler->events,
                "$kind leg pushes pre-dispatch",
            );
        }
    }

    public function testPushIsEdgeTriggeredAcrossTheFlood(): void
    {
        // One episode, one call — not one per dropped byte. The 500-byte
        // flood past a 4-byte cap drops 496 bytes and pushes once.
        [$handler, $parser] = self::cappedPusher(4);
        $parser->parseComplete("\x1b]" . str_repeat('x', 500) . "\x07");

        self::assertCount(1, $handler->pushes, 'the drop edge, not the drop count, carries the push');
    }

    public function testEachFloodingStringArmsAFreshEpisode(): void
    {
        // The latch resets at every consuming dispatch, so two flooded OSCs
        // in one feed are two episodes and two pushes.
        [$handler, $parser] = self::cappedPusher();
        $parser->parseComplete(
            "\x1b]" . str_repeat('a', 40) . "\x07" . "\x1b]" . str_repeat('b', 40) . "\x07",
        );

        self::assertSame([self::CAP, self::CAP], $handler->pushes, 'one push per overflow episode');
        self::assertSame(
            ['push:8', 'osc:8', 'push:8', 'osc:8'],
            $handler->events,
            'each push precedes its own dispatch',
        );
    }

    public function testNoPushWithoutOverflow(): void
    {
        // The other way round: a payload that never crosses the cap must not
        // push — an always-firing capability would be noise. Cap-exact is the
        // edge case: it fills the buffer and still pushes nothing.
        [$handler, $parser] = self::cappedPusher();
        $parser->parseComplete("\x1b]" . str_repeat('x', self::CAP) . "\x07");

        self::assertSame([], $handler->pushes);
        self::assertSame(['osc:8'], $handler->events);
    }

    public function testPushCarriesTheConfiguredCapNotAConstant(): void
    {
        [$handler, $parser] = self::cappedPusher(16);
        $parser->parseComplete("\x1b_" . str_repeat('x', 64) . "\x9c");

        self::assertSame([16], $handler->pushes, "the argument is this parser's cap");
    }

    public function testAbandonedPreludeAlreadyPushedAtTheClip(): void
    {
        // The deliberate asymmetry with the pull window: a flooded APC
        // cancelled by a cross-type OSC introducer never dispatches, and the
        // pull latch dies unread (pinned in ParserOverflowTest) — but the
        // bytes really were dropped at the clip, so the push already landed.
        // The fresh OSC then dispatches with no push of its own.
        [$handler, $parser] = self::cappedPusher();
        $parser->parseComplete("\x9f" . str_repeat('x', 40) . "\x9d" . 'clean' . "\x9c");

        self::assertSame(['push:8', 'osc:5'], $handler->events);
        self::assertFalse($parser->stringOverflowed(), 'the pull window contract is unchanged');
    }

    public function testPlainHandlerKeepsThePullOnlyContractByteIdentical(): void
    {
        // Zero behaviour change for a non-opted sink: a plain Handler sees
        // the same truncated dispatch it always saw — the capability must not
        // reach handlers that did not ask for it. (The pull-window truth
        // inside that dispatch is pinned by ParserOverflowTest.)
        $handler = new DebugHandler();
        (new Parser($handler, false, self::CAP))->parseComplete(
            "\x1b]" . str_repeat('x', self::CAP + 250) . "\x07",
        );

        $oscs = $handler->filter('osc');
        self::assertCount(1, $oscs);
        self::assertSame(self::CAP, strlen($oscs[0]['detail']), 'the dispatch still carries the clipped payload');
    }

    public function testCapabilityExtendsHandlerSoNonOptInIsComplete(): void
    {
        // The sink law: OverflowAwareHandler is a Handler, so every capable
        // handler is a valid Parser constructor argument, and a plain
        // Handler constructs the parser with zero push wiring.
        self::assertInstanceOf(Handler::class, new OverflowPushRecorder());
        $parser = new Parser(new OverflowPushRecorder(), false, self::CAP);
        self::assertInstanceOf(Parser::class, $parser);
    }
}
