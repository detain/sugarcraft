<?php

declare(strict_types=1);

namespace SugarCraft\Testing\Dispatch;

use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;

/**
 * The canonical TEA dispatch fold: feed a list of messages to a Model,
 * thread each update's returned model forward, and catch the commands —
 * without running anything.
 *
 * WHY THIS EXISTS (P5-6). The same five lines were hand-rolled across fleet
 * test suites — `foreach ($messages as $msg) { [$next, $cmd] =
 * $model->update($msg); ... }` — with every copy making slightly different
 * choices about threading, capturing, and discarding commands. A shared
 * reducer gives that shape ONE tested home; consumer migration is future
 * work, so this surface ships additive and no existing call site changes.
 *
 * WHAT THIS IS NOT: a program runner. DispatchReducer never executes a
 * command, never feeds a command's produced Msg back to the model, and never
 * touches subscriptions, ticks, or the virtual clock — produced-message
 * threading is ProgramSimulator's job (its pump() is the full dispatch
 * ladder mirror of Program::dispatch). When a test needs the whole loop, it
 * wants the simulator; when it needs the fold, it wants this. Keeping the
 * two apart is what makes each cheap to reason about.
 *
 * Inputs are trusted as Msg instances per the iterable annotation; a wrong
 * type surfaces immediately as the model contract's own TypeError rather
 * than a second validation layer. Folds are bounded by the caller's list —
 * there is no re-feeding, so no unbounded cycle is possible here.
 *
 * @see DispatchFold
 * @see \SugarCraft\Testing\ProgramSimulator
 */
final class DispatchReducer
{
    private function __construct()
    {
    }

    /**
     * A fold is stateless — one instance safely folds any number of runs,
     * but the ::new() factory mirrors the house construction idiom so the
     * API never invites `new` of a eventually-final-with-seams class.
     */
    public static function new(): self
    {
        return new self();
    }

    /**
     * Fold $messages into $model, capturing every command along the way.
     *
     * @param iterable<Msg>                    $messages consumed in order; arrays
     *                                              and generators both qualify
     * @param ?\Closure(\Closure): void        $onCmd    called once per captured
     *                                              command, in emission order,
     *                                              for tests that want to run
     *                                              or inspect each leg as it
     *                                              lands instead of at the end
     */
    public function fold(Model $model, iterable $messages, ?\Closure $onCmd = null): DispatchFold
    {
        /** @var list<\Closure> $cmds */
        $cmds = [];

        foreach ($messages as $message) {
            /** @var array{0: Model, 1: ?\Closure} $step */
            $step = $model->update($message);
            [$model, $cmd] = $step;

            if ($cmd !== null) {
                $cmds[] = $cmd;
                if ($onCmd !== null) {
                    $onCmd($cmd);
                }
            }
        }

        return new DispatchFold($model, $cmds);
    }
}
