<?php

declare(strict_types=1);

namespace SugarCraft\Testing\Dispatch;

use SugarCraft\Core\Model;

/**
 * The result of one {@see DispatchReducer::fold()} run: the finished model
 * plus every command the fold caught, in emission order.
 *
 * Public readonly properties follow the TestResult precedent — a fold result
 * is a value being inspected, not behavior being invoked, so it carries no
 * accessors. The command list is deliberately NOT executed: whether anything
 * runs is the caller's (or the simulator's) decision, and a fold that hides
 * side effects behind a convenience would be untestable in exactly the way
 * the hand-rolled loops it replaces were not.
 *
 * @see DispatchReducer
 */
final readonly class DispatchFold
{
    /**
     * @param list<\Closure> $cmds commands captured in emission order
     */
    public function __construct(
        public Model $model,
        public array $cmds,
    ) {
    }
}
