<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\DrainsSharedLoopTrait;
use SugarCraft\Code\Tests\Workflows\Support\GatedExecutor;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * What had ended when the user cancelled the run is done: a resume does not do
 * it a second time. The run is driven in a Fiber, as the terminal drives it.
 */
final class FinishedBeforeCancelTest extends TestCase
{
    use DrainsSharedLoopTrait;

    private string $dir;

    protected function setUp(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill')) {
            self::markTestSkipped('needs ext-pcntl and ext-posix');
        }
        $this->dir = sys_get_temp_dir() . '/cc_done_cancel_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/workflows', 0o700, true);
    }

    protected function tearDown(): void
    {
        ProtocolFixture::removeTree($this->dir);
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
