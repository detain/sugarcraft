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
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * Work that had ended when the user cancelled the run, but that the run had not
 * looked at yet, is done: a resume does not do it a second time.
 *
 * The run is driven in a Fiber, as the terminal drives it, and is not resumed
 * between the end of the work and the cancel. So it is always in that instant.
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
        file_put_contents($this->dir . '/workflows/ship.yaml', "name: ship\nstages:\n  - {name: build, " . str_replace('%s', $this->dir, $stage) . "}\n  - {name: check, agent: coder, prompt: 'check {{build.output}}'}\n");
        $cancel = CancellationSource::new();
        $engine = $this->engine();
        $run = new \Fiber(static fn (): WorkflowResult => $engine->run('ship', ['items' => ['quick a', 'slow b'], 'one' => ['a']], $cancel));
        $run->start();
        // Everything that starts together has started; it waits for this.
        $this->step($run, fn (): bool => array_diff($ended, $this->asked()) === []);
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
        file_put_contents($this->dir . '/workflows/ship.yaml', "name: ship\nstages:\n  - {name: build, {$stage}}\n  - {name: check, agent: coder, prompt: check}\n");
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

    private function engine(): WorkflowEngine
    {
        return new WorkflowEngine(new WorkflowRegistry($this->dir . '/workflows'), new AgentWorkerPool(null, forkedExecutor: new GatedExecutor($this->dir)));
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
        for ($i = 0; $i < 4_000; $i++) {
            if ($done()) {
                return;
            }
            usleep(5_000);
        }
        self::fail('it did not come to that; asked: ' . implode(', ', $this->asked()));
    }
}
