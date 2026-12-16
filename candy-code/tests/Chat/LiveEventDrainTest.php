<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Chat\LiveEventDrain;

/**
 * The loop behind Chat's live pump: fold until the step says stop or the
 * budget is spent, and hand back the LAST step's model and Cmd. The clock is
 * a fake, so the budget is exercised without sleeping.
 */
final class LiveEventDrainTest extends TestCase
{
    public function testItFoldsEveryEntryWhileTheStepMayContinue(): void
    {
        $queue = new \ArrayObject(['a', 'b', 'c', 'd']);

        [$folded, $cmd] = LiveEventDrain::new(clock: static fn (): float => 0.0)
            ->drain(new \ArrayObject([]), self::step($queue), self::whileQueued($queue));

        self::assertSame(['a', 'b', 'c', 'd'], $folded->getArrayCopy(), 'every entry, in queue order');
        self::assertNull($cmd, 'the last step found nothing left to re-arm for');
        self::assertCount(0, $queue);
    }

    public function testTheBudgetStopsTheDrainAndKeepsTheReArm(): void
    {
        $queue = new \ArrayObject(['a', 'b', 'c', 'd', 'e']);
        $now = 0.0;
        // Each step costs 3 ms of fake time; an 8 ms budget fits three.
        $step = self::step($queue, static function () use (&$now): void {
            $now += 0.003;
        });

        [$folded, $cmd] = LiveEventDrain::new(0.008, static function () use (&$now): float {
            return $now;
        })->drain(new \ArrayObject([]), $step, self::whileQueued($queue));

        self::assertSame(['a', 'b', 'c'], $folded->getArrayCopy());
        self::assertSame(['d', 'e'], array_values($queue->getArrayCopy()), 'the rest stays queued, in order');
        self::assertInstanceOf(\Closure::class, $cmd, 'the step\'s re-arm reaches the runtime so the rest drains next update');
    }

    public function testAStopAnswerEndsTheDrainAndKeepsThatStepsCmd(): void
    {
        $queue = new \ArrayObject(['a', 'modal', 'b']);
        $modalCmd = static fn (): null => null;
        $step = static function (\ArrayObject $model) use ($queue, $modalCmd): array {
            $pending = $queue->getArrayCopy();
            $entry = array_shift($pending);
            $queue->exchangeArray($pending);
            $next = new \ArrayObject([...$model->getArrayCopy(), $entry]);

            return [$next, $entry === 'modal' ? $modalCmd : static fn (): null => null];
        };
        $mayContinue = static fn (\ArrayObject $before, \ArrayObject $after, ?\Closure $cmd): bool => $cmd !== $modalCmd;

        [$folded, $cmd] = LiveEventDrain::new(clock: static fn (): float => 0.0)
            ->drain(new \ArrayObject([]), $step, $mayContinue);

        self::assertSame(['a', 'modal'], $folded->getArrayCopy());
        self::assertSame($modalCmd, $cmd);
        self::assertSame(['b'], array_values($queue->getArrayCopy()));
    }

    public function testAnExhaustedBudgetStillRunsOneStep(): void
    {
        $queue = new \ArrayObject(['a', 'b']);

        [$folded] = LiveEventDrain::new(0.0, static fn (): float => 0.0)
            ->drain(new \ArrayObject([]), self::step($queue), self::whileQueued($queue));

        self::assertSame(['a'], $folded->getArrayCopy(), 'the update that woke the pump always makes progress');
    }

    /**
     * A step shaped like Chat's: take the head, append it to a new model, and
     * return a re-arm Cmd while anything is left.
     *
     * @param \ArrayObject<int, string> $queue
     */
    private static function step(\ArrayObject $queue, ?\Closure $cost = null): \Closure
    {
        return static function (\ArrayObject $model) use ($queue, $cost): array {
            $pending = $queue->getArrayCopy();
            $entry = array_shift($pending);
            $queue->exchangeArray($pending);
            if ($cost !== null) {
                $cost();
            }

            return [
                new \ArrayObject([...$model->getArrayCopy(), $entry]),
                $pending === [] ? null : static fn (): string => 'rearm',
            ];
        };
    }

    /** @param \ArrayObject<int, string> $queue */
    private static function whileQueued(\ArrayObject $queue): \Closure
    {
        return static fn (\ArrayObject $before, \ArrayObject $after, ?\Closure $cmd): bool => $cmd !== null;
    }
}
