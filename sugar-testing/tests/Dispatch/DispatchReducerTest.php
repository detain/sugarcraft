<?php

declare(strict_types=1);

namespace SugarCraft\Testing\Tests\Dispatch;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Testing\Dispatch\DispatchFold;
use SugarCraft\Testing\Dispatch\DispatchReducer;
use SugarCraft\Testing\Tests\ReducerLogModel;

/**
 * Behavior pins for the canonical dispatch fold — the shape consumers were
 * hand-rolling as `foreach (...) { [$next, $cmd] = $model->update($msg); }`
 * across fleet suites (see the P5-6 duplication census in the lane report).
 *
 * The fold's contract in three sentences: it threads the returned model
 * (immutability is proven by the fixture returning new instances), it
 * captures commands in emission order WITHOUT executing them, and produced
 * messages are never re-fed (that threading is ProgramSimulator's job, not
 * this one's).
 */
final class DispatchReducerTest extends TestCase
{
    public function testFoldingNoMessagesReturnsTheSameModelUntouched(): void
    {
        $model = ReducerLogModel::start(['pre']);

        $fold = DispatchReducer::new()->fold($model, []);

        self::assertInstanceOf(DispatchFold::class, $fold);
        // Identity, not just equality: an empty fold must not mint a clone.
        self::assertSame($model, $fold->model);
        self::assertSame([], $fold->cmds);
    }

    public function testTheFoldThreadsEachReturnedModelForward(): void
    {
        $fold = DispatchReducer::new()->fold(
            ReducerLogModel::start(),
            self::keys(['a', 'b', 'c']),
        );

        // If any leg discarded the update()'s returned model, the log would
        // hold one entry (or none), not the whole threaded trail.
        self::assertSame(['a', 'b', 'c'], $fold->model->log);
        self::assertSame('a,b,c', $fold->model->view());
    }

    public function testCommandsAreCapturedInEmissionOrderAndNotExecuted(): void
    {
        $fold = DispatchReducer::new()->fold(
            ReducerLogModel::start(),
            self::keys(['a', 'b', 'c']),
        );

        self::assertCount(3, $fold->cmds);
        foreach ($fold->cmds as $index => $cmd) {
            self::assertIsCallable($cmd);
            // Calling them here — not the fold — is the point: the reducer
            // never runs what it catches.
            $produced = $cmd();
            self::assertInstanceOf(Msg::class, $produced);
            /** @var Msg $produced */
            self::assertSame(['A', 'B', 'C'][$index], $produced instanceof KeyMsg ? $produced->rune : 'wrong-shape');
        }

        // The produced capitals were never fed back: threading is the
        // simulator's job. Divergence pinned, not implied.
        self::assertSame(['a', 'b', 'c'], $fold->model->log);
    }

    public function testTheFoldRunsNothingItCatchesEvenWithObservableEffects(): void
    {
        ReducerLogModel::$executions = 0;

        $fold = DispatchReducer::new()->fold(
            ReducerLogModel::start(),
            self::keys(['e', 'e']),
        );

        // Two commands caught; neither executed by the fold itself.
        self::assertCount(2, $fold->cmds);
        self::assertSame(0, ReducerLogModel::$executions);

        // And they are still live: calling one now runs it exactly once.
        ($fold->cmds[0])();
        self::assertSame(1, ReducerLogModel::$executions);
    }

    public function testNullCommandsAreNeverCaptured(): void
    {
        $fold = DispatchReducer::new()->fold(
            ReducerLogModel::start(),
            self::keys(['a', 'z', 'b']),
        );

        // 'z' updates with no command; only the two armed legs show up.
        self::assertCount(2, $fold->cmds);
        self::assertSame(['a', 'z', 'b'], $fold->model->log);
    }

    public function testTheOnCmdHookSeesEachCapturedCommandExactlyOnce(): void
    {
        $seen = [];
        $fold = DispatchReducer::new()->fold(
            ReducerLogModel::start(),
            self::keys(['a', 'z', 'b', 'c']),
            static function (\Closure $cmd) use (&$seen): void {
                $seen[] = $cmd();
            },
        );

        self::assertSame(['A', 'B', 'C'], \array_map(
            static fn (Msg $msg): string => $msg instanceof KeyMsg ? $msg->rune : 'wrong-shape',
            $seen,
        ));
        // The hook observed the same closures the fold reports.
        self::assertCount(3, $fold->cmds);
    }

    public function testTheFoldConsumesAnyIterableIncludingAGenerator(): void
    {
        $generator = (function (): \Generator {
            foreach (['a', 'b'] as $rune) {
                yield new KeyMsg(KeyType::Char, $rune);
            }
        })();

        $fold = DispatchReducer::new()->fold(ReducerLogModel::start(), $generator);

        self::assertSame(['a', 'b'], $fold->model->log);
        self::assertCount(2, $fold->cmds);
    }

    public function testTheFoldIsReusableAcrossRuns(): void
    {
        $reducer = DispatchReducer::new();

        $first = $reducer->fold(ReducerLogModel::start(), self::keys(['a']));
        $second = $reducer->fold(ReducerLogModel::start(['x']), self::keys(['b', 'c']));

        // Stateless: neither run leaks into the other.
        self::assertSame(['a'], $first->model->log);
        self::assertSame(['x', 'b', 'c'], $second->model->log);
    }

    /**
     * @param list<string> $runes
     *
     * @return list<KeyMsg>
     */
    private static function keys(array $runes): array
    {
        return \array_map(static fn (string $rune): KeyMsg => new KeyMsg(KeyType::Char, $rune), $runes);
    }
}
