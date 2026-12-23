<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Support\ProcessTree;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\DrainsSharedLoopTrait;
use SugarCraft\Code\Tests\Workflows\Support\GatedExecutor;
use SugarCraft\Code\Tests\Workflows\Support\LateExecutor;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowStatus;
use SugarCraft\Core\Util\Proc\BoundedShutdown;

/**
 * Work that had ended when the user cancelled the run, but that the run had not
 * looked at yet, is done: a resume does not do it a second time.
 *
 * The run is driven in a Fiber, as the terminal drives it, and is not resumed
 * between the end of the work and the cancel. So it is always in that instant.
 * Its plans say how many work at once, which else depends on the machine.
 */
final class FinishedBeforeCancelTest extends TestCase
{
    use DrainsSharedLoopTrait;

    private string $dir;

    protected function setUp(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill') || !ProcessTree::available()) {
            self::markTestSkipped('needs ext-pcntl, ext-posix and /proc');
        }
        $this->dir = sys_get_temp_dir() . '/cc_done_cancel_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/workflows', 0o700, true);
    }

    protected function tearDown(): void
    {
        ProtocolFixture::removeTree($this->dir);
    }

    /** @return iterable<string, array{0: string, 1: list<string>, 2: list<string>}> the first stage, what of it had ended, and what the resume still has to do */
    public static function stages(): iterable
    {
        yield 'one agent' => ['agent: coder, prompt: quick a', ['quick a'], []];
        yield 'parallel agents' => ['type: parallel, agents: [{prompt: quick a}, {prompt: slow b}, {prompt: quick c}]', ['quick a', 'quick c'], ['slow b']];
        yield 'the last step of an item' => ["type: map, from: {context: items}, steps: [{name: x, agent: coder, prompt: '{{item}}'}]", ['quick a'], ['slow b']];
        yield 'a step in the middle of an item' => ["type: map, from: {context: one}, steps: [{name: x, agent: coder, prompt: 'quick {{item}}'}, {name: y, agent: coder, prompt: 'then {{item}}'}]", ['quick a'], ['then a']];
        yield 'parallel agents in a step of an item' => ['type: map, from: {context: one}, steps: [{name: x, type: parallel, agents: [{name: l, prompt: quick a}, {name: r, prompt: slow b}]}]', ['quick a'], ['slow b']];
        yield 'the first step of a pipeline, whose others never ran' => ["type: pipeline, stages: [{agent: coder, prompt: quick a}, {agent: coder, prompt: 'then {{prevResult}}'}]", ['quick a'], ['quick a', 'then done quick a']];
        yield 'the last step of a pipeline' => ["type: pipeline, stages: [{agent: coder, prompt: now z}, {agent: coder, prompt: quick a}]", ['quick a'], []];
        yield 'the task of a verification' => ["type: verification, task: {prompt: quick a}, verifier: {prompt: 'look at {{prevResult}}'}", ['quick a'], ['quick a', 'look at done quick a']];
        yield 'the verifier of a verification' => ['type: verification, task: {prompt: now z}, verifier: {prompt: quick a}', ['quick a'], []];
        yield 'such a pipeline in an included workflow' => ['uses: inner', ['quick a'], ['quick a', 'then done quick a']];
        yield 'a command' => ["type: command, command: [sh, '%s/work', quick a]", ['quick a'], []];
        yield 'a command in a step of an item' => ["type: map, from: {context: one}, steps: [{name: x, type: command, command: [sh, '%s/work', quick a]}, {name: y, agent: coder, prompt: 'then {{x.output}}'}]", ['quick a'], ['then done quick a']];
    }

    /**
     * @param list<string> $ended
     * @param list<string> $left
     */
    #[DataProvider('stages')]
    public function testWhatHadEndedIsNotDoneAgain(string $stage, array $ended, array $left): void
    {
        file_put_contents($this->dir . '/work', <<<SH
            echo "\$1" >> '{$this->dir}/asked'
            echo \$\$ > '{$this->dir}/pid.command'
            while [ ! -e '{$this->dir}/go' ]; do sleep 0.01; done
            echo "done \$1"
            SH);
        file_put_contents($this->dir . '/workflows/ship.yaml', "name: ship\nconfig: {maxConcurrent: 4}\nstages:\n  - {name: build, " . str_replace('%s', $this->dir, $stage) . "}\n  - {name: check, agent: coder, prompt: 'check {{build.output}}'}\n");
        file_put_contents($this->dir . '/workflows/inner.yaml', "name: inner\nstages:\n  - {name: p, type: pipeline, stages: [{agent: coder, prompt: quick a}, {agent: coder, prompt: 'then {{prevResult}}'}]}\nresult: '{{p.output}}'\n");
        $cancel = CancellationSource::new();
        $engine = $this->engine();
        $run = new \Fiber(static fn (): WorkflowResult => $engine->run('ship', ['items' => ['quick a', 'slow b'], 'one' => ['a']], $cancel));
        $run->start();
        // Everything that starts together has started; it waits for this. What is slow
        // too: one that finds the file `go` when it starts is not slow any more.
        $together = [...$ended, ...array_filter($left, static fn (string $work): bool => str_starts_with($work, 'slow'))];
        $this->step($run, fn (): bool => array_diff($together, $this->asked()) === []);
        touch($this->dir . '/go');
        $this->waitFor(fn (): bool => $this->running($ended) === []);

        $cancel->cancel();
        $this->step($run, static fn (): bool => $run->isTerminated());
        $cancelled = $run->getReturn();
        self::assertSame(WorkflowStatus::Cancelled, $cancelled->status);

        file_put_contents($this->dir . '/asked', '');
        $resumed = $this->engine()->resume($cancelled->workflowId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        $asked = $this->asked();
        self::assertStringStartsWith('check ', (string) array_pop($asked));
        self::assertSame($left, $asked);
        foreach ($ended as $work) {
            self::assertStringContainsString("done {$work}", (string) $resumed->stageResults[0]->output, 'its answer is kept');
        }
    }

    /** @return iterable<string, array{0: string, 1: list<string>}> the first stage, and what the resume still has to do */
    public static function longBefore(): iterable
    {
        yield 'parallel agents' => ['type: parallel, agents: [{prompt: quick a}, {prompt: slow b}, {prompt: quick c}]', ['slow b']];
        yield 'parallel agents of which one is enough' => ['type: parallel, minSuccess: 1, agents: [{prompt: quick a}, {prompt: slow b}, {prompt: quick c}]', ['slow b']];
        yield 'the items of a map' => ["type: map, from: {context: items}, steps: [{name: x, agent: coder, prompt: '{{item}}'}]", ['slow b']];
        yield 'the items of a map of which one is enough' => ["type: map, from: {context: items}, minSuccess: 1, steps: [{name: x, agent: coder, prompt: '{{item}}'}]", ['slow b']];
    }

    /**
     * The run has their answers when it is cancelled over the one that still works.
     *
     * @param list<string> $left
     */
    #[DataProvider('longBefore')]
    public function testTheAnswersTheRunHasAreKept(string $stage, array $left): void
    {
        file_put_contents($this->dir . '/workflows/ship.yaml', "name: ship\nconfig: {maxConcurrent: 4}\nstages:\n  - {name: build, {$stage}}\n  - {name: check, agent: coder, prompt: check}\n");
        $cancel = CancellationSource::new();
        $engine = $this->engine();
        $recorded = 0;
        $engine->setCheckpointObserver(static function (string $at) use (&$recorded): void {
            $recorded += in_array($at, ['agent-recorded', 'item-recorded'], true) ? 1 : 0;
        });
        $run = new \Fiber(static fn (): WorkflowResult => $engine->run('ship', ['items' => ['quick a', 'slow b', 'quick c']], $cancel));
        $run->start();
        $this->step($run, fn (): bool => count($this->asked()) === 3);
        touch($this->dir . '/go');
        $this->step($run, static function () use (&$recorded): bool {
            return $recorded === 2;
        });

        $cancel->cancel();
        $this->step($run, static fn (): bool => $run->isTerminated());
        file_put_contents($this->dir . '/asked', '');
        $resumed = $this->engine()->resume($run->getReturn()->workflowId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame([...$left, 'check'], $this->asked());
    }

    /** @return iterable<string, array{0: string, 1: list<string>, 2: list<string>}> the first stage, what had been asked at the cancel, and what the resume has to do */
    public static function killed(): iterable
    {
        $verified = "steps: [{name: x, type: verification, task: {prompt: 'work {{item}}'}, verifier: {prompt: 'look at {{prevResult}}'}}]";
        yield 'items at a verification' => ["type: map, from: {context: items}, {$verified}", ['work p', 'work q'], ['look at done work p', 'look at done work q', 'work p', 'work q']];
        yield 'items at a verification of which one is enough' => ["type: map, minSuccess: 1, from: {context: items}, {$verified}", ['work p', 'work q'], ['look at done work p', 'look at done work q', 'work p', 'work q']];
        yield 'items at a verification that are rows of a board' => ["type: map, from: {queue: board.tsv}, " . str_replace('{{item}}', '{{item.id}}', $verified), ['work p', 'work q'], ['look at done work p', 'look at done work q', 'work p', 'work q']];
        $half = "{name: x, type: verification, task: {prompt: 'now work'}, verifier: {prompt: look}}";
        yield 'the verifier of an item' => ["type: map, from: {context: one}, steps: [{$half}]", ['look', 'now work'], ['look', 'now work']];
        yield 'the verifier of an item with another step' => ["type: map, from: {context: one}, steps: [{$half}, {name: y, agent: coder, prompt: then}]", ['look', 'now work'], ['look', 'now work', 'then']];
        yield 'a verifier' => ['type: verification, task: {prompt: now work}, verifier: {prompt: look}', ['look', 'now work'], ['look', 'now work']];
        yield 'the second step of a pipeline' => ['type: pipeline, stages: [{agent: coder, prompt: now a}, {agent: coder, prompt: b}, {agent: coder, prompt: c}]', ['b', 'now a'], ['b', 'c', 'now a']];
        $panel = "type: verification, task: {prompt: now work}, verifier: {prompt: '{{lens}}', reject: '/REJECT/', votes: 3, quorum: 1, lenses: [now a, b, c]}";
        yield 'two votes of a panel whose quorum is there' => [$panel, ['b', 'c', 'now a', 'now work'], ['b', 'c', 'now a', 'now work']];
        yield 'two votes of such a panel in an item' => ["type: map, from: {context: one}, steps: [{name: x, {$panel}}]", ['b', 'c', 'now a', 'now work'], ['b', 'c', 'now a', 'now work']];
        yield 'one agent of the second round of a gathering loop' => ["type: parallel, loop: {max: 3, until: {dry: 9}, accumulate: {pointer: /items}}, agents: [{prompt: 'now a{{round}}', outputSchema: {type: object}}, {prompt: '{{round}} b', outputSchema: {type: object}}]", ['1 b', '2 b', 'now a1', 'now a2'], ['2 b', '3 b', 'now a3']];
    }

    /**
     * What the cancel killed is not finished: not on the record, not in the
     * report and not on the board, whatever had been enough without it.
     *
     * @param list<string> $asked
     * @param list<string> $left
     */
    #[DataProvider('killed')]
    public function testWhatTheCancelKilledIsNotFinished(string $stage, array $asked, array $left): void
    {
        file_put_contents($this->dir . '/board.tsv', "id\tprereqs\tlocks\tstatus\np\t-\t-\tpending\nq\t-\t-\tpending\n");
        touch($this->dir . '/go.1_b');
        [$run, $cancel] = $this->started($stage);
        $this->step($run, fn (): bool => $this->sorted() === $asked);
        // Those that answer at once have been asked, and on a busy host may still be at it.
        $this->waitFor(fn (): bool => $this->running(array_values(array_filter($asked, static fn (string $work): bool => str_starts_with($work, 'now')))) === []);

        $cancel->cancel();
        $this->step($run, static fn (): bool => $run->isTerminated());
        $cancelled = $run->getReturn();

        self::assertSame(WorkflowStatus::Cancelled, $cancelled->status);
        self::assertSame(WorkflowStatus::Cancelled, $cancelled->stageResults[0]->status);
        self::assertStringNotContainsString('done', (string) file_get_contents($this->dir . '/board.tsv'));
        self::assertStringNotContainsString('rejected\":true', implode('', array_map(file_get_contents(...), glob($this->dir . '/workflows/.*/*.json') ?: [])), 'a vote nobody gave');

        touch($this->dir . '/go');
        file_put_contents($this->dir . '/asked', '');
        $resumed = $this->engine()->resume($cancelled->workflowId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        $all = $this->asked();
        self::assertSame('check', array_pop($all));
        sort($all, SORT_STRING);
        self::assertSame($left, $all);
        foreach (array_unique([...$asked, ...$left]) as $work) {
            self::assertStringContainsString($work, (string) $resumed->stageResults[0]->output);
        }
        self::assertStringNotContainsString('pending', str_contains($stage, 'board') ? (string) file_get_contents($this->dir . '/board.tsv') : '');
    }

    /** @return iterable<string, array{0: string}> */
    public static function stoppedFirst(): iterable
    {
        yield 'a pipeline' => ['type: pipeline, stages: [{agent: coder, prompt: quick a}, {agent: coder, prompt: b}]'];
        yield 'items at a verification' => ["type: map, from: {context: one}, steps: [{name: x, type: verification, task: {prompt: quick a}, verifier: {prompt: b}}]"];
    }

    /** "Stop after this step", and then Esc Esc over what was under way. */
    #[DataProvider('stoppedFirst')]
    public function testAStopAndThenACancelLeaveTheRestToTheResume(string $stage): void
    {
        [$run, $cancel] = $this->started($stage);
        $this->step($run, fn (): bool => $this->asked() === ['quick a']);
        $cancel->cancelSoft();
        touch($this->dir . '/go');
        $this->waitFor(fn (): bool => $this->running(['quick a']) === []);
        $cancel->cancel();
        $this->step($run, static fn (): bool => $run->isTerminated());

        file_put_contents($this->dir . '/asked', '');
        $resumed = $this->engine()->resume($run->getReturn()->workflowId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['quick a', 'b', 'check'], $this->asked());
    }

    /** @return iterable<string, array{0: string, 1: int, 2: list<string>, 3: list<string>}> the agents, how many work at once, what had been asked at the stop, and what the resume has to do */
    public static function roundsStopped(): iterable
    {
        yield 'one that waited for its place' => ['agents: [{prompt: "l{{round}}", outputSchema: {type: object}}, {prompt: "r{{round}}", outputSchema: {type: object}}]', 1, ['l1'], ['r1', 'l2', 'r2']];
        yield 'one that was refused' => ['minSuccess: 1, agents: [{prompt: "l{{round}}", outputSchema: {type: object}}, {prompt: "refused r{{round}}", outputSchema: {type: object}}]', 2, ['l1', 'refused r1'], ['refused r1', 'l2', 'refused r2']];
    }

    /**
     * A round of a gathering loop that a stop left short of an agent is not done:
     * what that one would have found was missing in the end, and nothing said so.
     *
     * @param list<string> $asked
     * @param list<string> $left
     */
    #[DataProvider('roundsStopped')]
    public function testARoundThatAStopCutShortIsGatheredWhole(string $agents, int $width, array $asked, array $left): void
    {
        file_put_contents($this->dir . '/workflows/ship.yaml', "name: ship\nconfig: {maxConcurrent: {$width}}\nstages:\n  - {name: build, type: parallel, loop: {max: 2, until: {dry: 9}, accumulate: {pointer: /items}}, {$agents}}\n  - {name: check, agent: coder, prompt: check}\n");
        [$run, $cancel] = $this->started(null);
        $this->step($run, fn (): bool => $this->sorted() === $asked);
        $cancel->cancelSoft();
        touch($this->dir . '/go');
        $this->step($run, static fn (): bool => $run->isTerminated());
        self::assertSame(WorkflowStatus::Cancelled, $run->getReturn()->status);
        self::assertSame($asked, $this->sorted(), 'nothing started after the stop');

        file_put_contents($this->dir . '/asked', '');
        $resumed = $this->engine()->resume($run->getReturn()->workflowId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        sort($left, SORT_STRING);
        $again = array_values(array_diff($this->sorted(), ['check']));
        self::assertSame($left, $again);
        $gathered = json_decode((string) $resumed->stageResults[0]->output, true)['items'];
        sort($gathered, SORT_STRING);
        $all = array_values(array_unique([...$asked, ...$left]));
        sort($all, SORT_STRING);
        self::assertSame($all, $gathered);
    }

    /** Nothing was left to cancel. */
    public function testARunWhoseLastWorkHadEndedIsCompleted(): void
    {
        file_put_contents($this->dir . '/workflows/ship.yaml', "name: ship\nconfig: {maxConcurrent: 4}\nstages:\n  - {name: build, agent: coder, prompt: quick a}\n");
        [$run, $cancel] = $this->started(null);
        $this->step($run, fn (): bool => $this->asked() === ['quick a']);
        touch($this->dir . '/go');
        $this->waitFor(fn (): bool => $this->running(['quick a']) === []);
        $cancel->cancel();
        $this->step($run, static fn (): bool => $run->isTerminated());

        self::assertSame(WorkflowStatus::Completed, $run->getReturn()->status);
        self::assertSame('done quick a', $run->getReturn()->stageResults[0]->output);
    }

    /** @return iterable<string, array{0: string}> */
    public static function answeredLate(): iterable
    {
        yield 'one agent' => ['agent: coder, prompt: a'];
        yield 'parallel agents' => ['type: parallel, agents: [{prompt: a}]'];
        yield 'an item' => ['type: map, from: {context: one}, steps: [{name: x, agent: coder, prompt: a}]'];
        yield 'parallel agents in an item' => ['type: map, from: {context: one}, steps: [{name: x, type: parallel, agents: [{prompt: a}]}]'];
        yield 'the last step of a pipeline' => ['type: pipeline, stages: [{agent: coder, prompt: a}]'];
        yield 'a verifier' => ['type: verification, task: {prompt: now z}, verifier: {prompt: a}'];
    }

    /** What an agent says once it was told to stop is not its answer. */
    #[DataProvider('answeredLate')]
    public function testAnAnswerGivenAfterTheCancelIsNone(string $stage): void
    {
        [$run, $cancel] = $this->started($stage, new WorkflowEngine(new WorkflowRegistry($this->dir . '/workflows'), new AgentWorkerPool(null, new LateExecutor($this->dir))));
        self::assertFalse($run->isTerminated());
        $asked = $this->asked();
        self::assertSame('a', end($asked));
        $cancel->cancel();
        $this->step($run, static fn (): bool => $run->isTerminated());

        self::assertSame(WorkflowStatus::Cancelled, $run->getReturn()->status);
        touch($this->dir . '/go');
        file_put_contents($this->dir . '/asked', '');
        $resumed = $this->engine()->resume($run->getReturn()->workflowId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame([...$asked, 'check'], $this->asked());
    }

    /** @return iterable<string, array{0: string}> */
    public static function stoppedByItself(): iterable
    {
        yield 'parallel agents' => ['type: parallel, agents: [{prompt: now a}, {prompt: ended b}]'];
        yield 'parallel agents that must all succeed' => ['type: parallel, minSuccess: 2, agents: [{prompt: now a}, {prompt: ended b}]'];
        yield 'a pipeline' => ['type: pipeline, stages: [{agent: coder, prompt: ended a}, {agent: coder, prompt: now b}]'];
        yield 'the task of a verification' => ['type: verification, task: {prompt: ended a}, verifier: {prompt: now b}'];
    }

    /** An agent that was stopped has no work to go on with, also when the run was not cancelled. */
    #[DataProvider('stoppedByItself')]
    public function testAStoppedAgentIsNoSuccess(string $stage): void
    {
        [$run] = $this->started($stage, new WorkflowEngine(new WorkflowRegistry($this->dir . '/workflows'), new AgentWorkerPool(null, new LateExecutor($this->dir))));

        $this->step($run, fn (): bool => $run->isTerminated() || in_array('check', $this->asked(), true));

        self::assertNotContains('check', $this->asked());
        self::assertSame(WorkflowStatus::Failed, $run->getReturn()->status);
    }

    /** @return array{0: \Fiber<mixed, mixed, WorkflowResult, mixed>, 1: CancellationSource} a run whose first stage is $stage, null for the plan that is there */
    private function started(?string $stage, ?WorkflowEngine $engine = null): array
    {
        if ($stage !== null) {
            file_put_contents($this->dir . '/workflows/ship.yaml', "name: ship\nconfig: {maxConcurrent: 4}\nstages:\n  - {name: build, {$stage}}\n  - {name: check, agent: coder, prompt: check}\n");
        }
        $cancel = CancellationSource::new();
        $engine ??= $this->engine();
        $run = new \Fiber(static fn (): WorkflowResult => $engine->run('ship', ['items' => ['p', 'q'], 'one' => ['a']], $cancel));
        $run->start();

        return [$run, $cancel];
    }

    /** @return list<string> */
    private function sorted(): array
    {
        $asked = $this->asked();
        sort($asked, SORT_STRING);

        return $asked;
    }

    private function engine(): WorkflowEngine
    {
        return new WorkflowEngine(new WorkflowRegistry($this->dir . '/workflows'), new AgentWorkerPool(null, forkedExecutor: new GatedExecutor($this->dir)), environmentRoot: $this->dir);
    }

    /** @return list<string> */
    private function asked(): array
    {
        return is_file($this->dir . '/asked') ? (array) file($this->dir . '/asked', FILE_IGNORE_NEW_LINES) : [];
    }

    /**
     * @param list<string> $of
     * @return list<string> the files of those whose process has not ended
     */
    private function running(array $of): array
    {
        return array_values(array_filter(
            glob($this->dir . '/pid.*') ?: [],
            static function (string $file) use ($of): bool {
                $what = strtr(substr(basename($file), 4), '_', ' ');
                $state = ProcessTree::stat((int) file_get_contents($file))['state'] ?? 'X';

                return ($what === 'command' || in_array($what, $of, true)) && $state !== 'Z' && $state !== 'X';
            },
        ));
    }

    /** Let the run go on until $done, as the loop's timer does. */
    private function step(\Fiber $run, \Closure $done): void
    {
        $this->waitFor(static function () use ($run, $done): bool {
            if ($done()) {
                return true;
            }
            if (!$run->isTerminated()) {
                $run->resume();
            }

            return false;
        });
    }

    private function waitFor(\Closure $done): void
    {
        if (!BoundedShutdown::waitBounded($done, 20.0)) {
            self::fail('it did not come to that; asked: ' . implode(', ', $this->asked()));
        }
    }
}
