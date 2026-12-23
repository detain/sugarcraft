<?php

declare(strict_types=1);

namespace SugarCraft\Code\Chat;

use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Events\PermissionResolved;

/**
 * Runs a one-entry fold step over and over inside ONE `update()`, until the
 * step says stop or a time budget is spent.
 *
 * {@see \SugarCraft\Code\Chat::pumpLiveToolEvents()} is the caller. Folding
 * one inbox entry per `update()` meant one full frame per entry, and a frame
 * costs time proportional to the session, not to the entry: on a long session
 * a burst of tool events drained at one event per multi-second paint while it
 * filled at several a second. Folding the burst first costs one frame for all
 * of it. The budget is the other half: a backlog of thousands still hands the
 * loop back for a frame and the keyboard every few milliseconds, and the step's
 * own re-arm Cmd picks up the rest on the next `update()`.
 *
 * Kept apart from Chat because the loop is policy with no Chat state, and an
 * injectable clock is what lets a test drive the budget without sleeping.
 */
final class LiveEventDrain
{
    /**
     * How long one drain may keep folding (seconds). Half a 60 fps frame:
     * long enough that an ordinary burst folds whole, short enough that the
     * frame after it is not visibly late.
     */
    public const BUDGET_SECONDS = 0.008;

    /** @param \Closure(): float $clock monotonic seconds */
    private function __construct(
        private readonly float $budget,
        private readonly \Closure $clock,
    ) {
    }

    /**
     * A drain bounded by $budget seconds, measured by $clock (monotonic
     * seconds; `hrtime()` when null).
     *
     * @param ?\Closure(): float $clock
     */
    public static function new(float $budget = self::BUDGET_SECONDS, ?\Closure $clock = null): self
    {
        return new self($budget, $clock ?? static fn (): float => hrtime(true) / 1e9);
    }

    /**
     * Apply $step to $model at least once, then again while
     * `$mayContinue($before, $after, $cmd)` holds and the budget lasts, and
     * return the last step's model and Cmd.
     *
     * A continued step's Cmd is DROPPED, so $mayContinue must answer true only
     * when that Cmd is nothing but the re-arm the next step re-issues for
     * itself; anything more (a modal's wait, a stall that must not re-arm)
     * has to stop the drain so the Cmd reaches the runtime.
     *
     * @template T of object
     * @param T $model
     * @param \Closure(T): array{0: T, 1: ?\Closure} $step
     * @param \Closure(T, T, ?\Closure): bool $mayContinue
     * @return array{0: T, 1: ?\Closure}
     */
    public function drain(object $model, \Closure $step, \Closure $mayContinue): array
    {
        $started = ($this->clock)();
        do {
            $before = $model;
            [$model, $cmd] = $step($model);
        } while ($mayContinue($before, $model, $cmd) && ($this->clock)() - $started < $this->budget);

        return [$model, $cmd];
    }

    /**
     * The inbox with $question back at its head, because the prompt for
     * another one ($open) is up. If that one's settlement (another client's
     * answer, the end of the turn) is already waiting in $queue, it goes
     * first: behind the question it would be reached only after the prompt it
     * takes down had been answered by hand.
     *
     * @param array{0: int, 1: object} $question
     * @param array<int, array{0: int, 1: object}> $queue
     * @return array{0: list<array{0: int, 1: object}>, 1: bool} the inbox, and whether the settlement leads it
     */
    public static function requeue(array $question, array $queue, ?string $open): array
    {
        foreach ($queue as $at => [, $event]) {
            if ($open !== null && $event instanceof PermissionResolved && $event->askId === $open) {
                $settlement = $queue[$at];
                unset($queue[$at]);

                return [[$settlement, $question, ...\array_values($queue)], true];
            }
        }

        return [[$question, ...\array_values($queue)], false];
    }

    /**
     * Where a workflow run that holds the turn of $generation puts its
     * permission questions: on the inbox a model turn's come through, so the
     * same prompt shows them and the same rules answer them.
     *
     * @param \ArrayObject<int, contravariant array{0: int, 1: PermissionAsked|PermissionResolved}> $inbox
     *
     * @return \Closure(PermissionAsked|PermissionResolved): void
     */
    public static function questionsInto(\ArrayObject $inbox, int $generation): \Closure
    {
        return static function (PermissionAsked|PermissionResolved $event) use ($inbox, $generation): void {
            $inbox[] = [$generation, $event];
        };
    }
}
