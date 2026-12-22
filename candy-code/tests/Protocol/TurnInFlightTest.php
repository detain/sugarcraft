<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Protocol;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Protocol\TurnInFlight;

/** What a feed keeps of the running turn for a client that loads the session mid-turn. */
final class TurnInFlightTest extends TestCase
{
    private function stream(TurnInFlight $turn, string $text): void
    {
        $event = SessionEvent::new(SessionEvent::ASSISTANT_DELTA, ['text' => $text], 's1', 't1');
        $turn->place($event);
        $turn->hear($event);
    }

    private function hear(TurnInFlight $turn, string $type): void
    {
        $turn->hear(SessionEvent::new($type, [], 's1', 't1'));
    }

    public function testTextAlreadyInARowIsNotRepeatedAndTheOffsetStillCountsIt(): void
    {
        $turn = TurnInFlight::new();
        self::assertSame([], $turn->facts());
        $this->hear($turn, SessionEvent::TURN_STARTED);
        self::assertSame(['turnStartedAt'], \array_keys($turn->facts()), 'nothing has streamed yet');

        $this->stream($turn, 'before');
        $this->hear($turn, SessionEvent::TOOL_STARTED);
        self::assertSame(['partId' => 't1:text', 'offset' => 6, 'text' => ''], $turn->facts()['live'], 'the next delta still continues the part');
        $this->stream($turn, ' after');
        self::assertSame(['partId' => 't1:text', 'offset' => 6, 'text' => ' after'], $turn->facts()['live']);

        $this->hear($turn, SessionEvent::TURN_COMPLETED);
        self::assertSame([], $turn->facts());
        self::assertSame('', $turn->tail(100)['text'], 'a cancelled reply is not handed out as live');
    }

    /** A workflow run holds the session without a turn. */
    public function testAStopOfARunIsToldUntilTheSessionIsFree(): void
    {
        $turn = TurnInFlight::new();
        $status = static fn (string $status): SessionEvent => SessionEvent::new(SessionEvent::SESSION_STATUS, ['status' => $status], 's1');
        $turn->hear($status('busy'));
        self::assertSame([], $turn->facts());

        $turn->hear(SessionEvent::new(SessionEvent::TURN_STOPPING, [], 's1'));
        $turn->hear($status('waiting_permission'));
        self::assertSame(['stopping' => true], $turn->facts());

        $turn->hear($status('idle'));
        self::assertSame([], $turn->facts());
    }

    public function testEarlierStepsAreKeptWithinABoundThatDropsTheOldest(): void
    {
        $turn = TurnInFlight::new();
        $this->hear($turn, SessionEvent::TURN_STARTED);
        for ($i = 0; $i < 12; ++$i) {
            $this->stream($turn, \str_repeat('ü', 40_000));
            $turn->hear(SessionEvent::new(SessionEvent::TOOL_STARTED, ['toolCallId' => 'c' . $i], 's1', 't1'));
            // A second call of the same step has nothing of its own ahead of it.
            $turn->hear(SessionEvent::new(SessionEvent::TOOL_STARTED, ['toolCallId' => 'd' . $i], 's1', 't1'));
        }

        $steps = $turn->facts()['steps'];
        self::assertSame(['c8', 'c9', 'c10', 'c11'], \array_column($steps, 'toolCallId'));
        foreach ($steps as $n => $step) {
            self::assertSame(TurnInFlight::MAX_STEP_BYTES, \strlen($step['text']));
            self::assertSame(80_000 * (9 + $n), $step['offset'] + \strlen($step['text']), 'the text still ends where the call came');
        }
    }

    public function testAVeryLongReplyKeepsItsEndAndSaysItWasCut(): void
    {
        $turn = TurnInFlight::new();
        $this->hear($turn, SessionEvent::TURN_STARTED);
        $chunk = \str_repeat('ü', 50_000);
        for ($i = 0; $i < 7; ++$i) {
            $this->stream($turn, $chunk);
        }
        $live = $turn->facts()['live'];
        self::assertTrue($live['truncated']);
        self::assertLessThanOrEqual(TurnInFlight::MAX_TEXT_BYTES, \strlen($live['text']));
        self::assertSame(700_000, $live['offset'] + \strlen($live['text']), 'the text still ends where the next delta starts');
        self::assertSame(1, \preg_match('//u', $live['text']), 'cut on a character boundary');
        self::assertSame(['partId' => 't1:text', 'offset' => 699_998, 'text' => 'ü'], $turn->tail(3));
    }
}
