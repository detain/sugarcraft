<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Workflows\ClosingTime;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowResult;

/**
 * How long the `always` stages of a run can keep it from ending, and that
 * whoever waits for them can end them.
 */
final class CancelledClosingStagesTest extends TestCase
{
    use DrivesPlansTrait;

    private const LOOPED = "  - {name: say, always: true, prompt: say, loop: {max: 50, until: {stage: say, contains: never}}}\n  - {name: log, always: true, prompt: log}\n";

    /** Seconds on the clock of the closing stages. */
    private int $now = 0;

    private ?CancellationSource $cancel = null;

    private ?WorkflowEngine $running = null;

    /** @param array<string, string> $files other workflows by name */
    private function runSaved(string $stages, array $files = []): WorkflowResult
    {
        foreach (['saved' => $stages, ...$files] as $name => $yaml) {
            file_put_contents("{$this->root}/workflows/{$name}.yaml", "name: {$name}\nstages:\n{$yaml}");
        }
        $this->cancel ??= CancellationSource::new();
        $this->running = $engine = $this->engine();
        $engine->setClosingClock(fn (): int => $this->now * 1_000_000_000);

        return $engine->run('saved', [], $this->cancel);
    }

    /** Run $at when an agent with the prompt $on starts. */
    private function when(string $on, \Closure $at): void
    {
        $before = $this->observer;
        $this->observer = static function (string $reached) use ($before, $on, $at): void {
            $before?->__invoke($reached);
            if ($reached === "run {$on}") {
                $at();
            }
        };
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function firstCancels(): iterable
    {
        yield 'after a failure' => ['', 'failed'];
        yield 'after a spent budget' => ["config: {maxTokens: 5, finalTokens: 900}\n", 'paused'];
    }

    /** The run is over already, so what is cancelled is its closing stages. */
    #[DataProvider('firstCancels')]
    public function testTheFirstCancelInTheClosingStagesEndsThem(string $config, string $status): void
    {
        $this->cancel = CancellationSource::new();
        $this->answers = $config === '' ? ['build' => AgentStatus::Failed] : [];
        $this->when('say', $this->cancel->cancel(...));

        $result = $this->runSaved("  - {name: build, prompt: build}\n  - {name: ship, prompt: ship}\n" . self::LOOPED . $config);

        self::assertSame($status, $result->status->value);
        self::assertSame(['build', 'say'], $this->prompts());
        self::assertStringContainsString('Closing stages not run: log. The closing stages were cancelled too.', implode("\n", $result->announcements));
    }

    public function testASecondCancelEndsTheClosingStagesOfACancelledRun(): void
    {
        $this->cancel = CancellationSource::new();
        $asked = [];
        $this->when('build', function () use (&$asked): void {
            $asked[] = $this->live()->closingStagesAfterCancel();
            $this->cancel?->cancel();
            $asked[] = $this->live()->closingStagesAfterCancel();
        });
        $this->when('say', function () use (&$asked): void {
            $asked[] = $this->live()->closingStagesAfterCancel();
            $asked[] = $this->live()->endClosingStages();
            $asked[] = $this->live()->endClosingStages();
        });

        $result = $this->runSaved("  - {name: build, prompt: build}\n  - {name: ship, prompt: ship}\n" . self::LOOPED);

        self::assertSame('cancelled', $result->status->value);
        self::assertSame(['build', 'say'], $this->prompts());
        self::assertSame([['say', 'log'], [], [], true, false], $asked);
        self::assertSame(['build' => 'cancelled', 'say' => 'cancelled'], self::statuses($result));
        self::assertFalse($this->live()->endClosingStages(), 'nothing is left of the run');
    }

    /** Twice before the agent of the stage has stopped. */
    public function testASecondCancelBeforeTheClosingStagesLeavesThemOut(): void
    {
        $this->cancel = CancellationSource::new();
        $this->when('build', function (): void {
            $this->cancel?->cancel();
            self::assertTrue($this->live()->endClosingStages());
        });

        $result = $this->runSaved("  - {name: build, prompt: build}\n" . self::LOOPED);

        self::assertSame(['build'], $this->prompts());
        self::assertStringContainsString('Closing stages not run: say, log.', implode("\n", $result->announcements));
    }

    /** One span of time for all of them, whatever they are made of. */
    public function testTheClosingStagesOfACancelledRunShareTheirTime(): void
    {
        $this->cancel = CancellationSource::new();
        $this->when('build', $this->cancel->cancel(...));
        $this->when('say', function (): void {
            $this->now += 120;
        });

        $result = $this->runSaved("  - {name: build, prompt: build}\n" . self::LOOPED);

        self::assertSame(['build', 'say', 'say', 'say'], $this->prompts());
        self::assertSame('stopped: after a cancel the closing stages have 300 seconds, all together', array_column($result->stageResults, null, 'stageName')['say']->error);
        self::assertStringContainsString('Closing stages not run: log. Stopped: after a cancel', implode("\n", $result->announcements));
    }

    /** Also inside an included workflow, whose own closing stages count as well. */
    public function testAnIncludedWorkflowGetsNoTimeOfItsOwn(): void
    {
        $this->cancel = CancellationSource::new();
        $this->when('build', $this->cancel->cancel(...));
        foreach (['inner', 'report'] as $prompt) {
            $this->when($prompt, function (): void {
                $this->now += 160;
            });
        }

        $this->runSaved("  - {name: use, uses: work}\n  - {name: say, always: true, uses: report}\n  - {name: log, always: true, prompt: log}\n", [
            'work' => "  - {name: a, prompt: build}\n  - {name: b, always: true, prompt: inner}\n",
            'report' => "  - {name: a, prompt: report}\n  - {name: b, prompt: never}\n",
        ]);

        self::assertSame(['build', 'inner', 'report'], $this->prompts());
    }

    /** A command has what is left, not what the workflow gives each stage. */
    public function testACommandIsStoppedWhenTheTimeIsUp(): void
    {
        $this->cancel = CancellationSource::new();
        $this->when('build', function (): void {
            $this->cancel?->cancel();
        });
        $this->when('say', function (): void {
            $this->now += 299;
        });

        $result = $this->runSaved("  - {name: build, prompt: build}\n  - {name: say, always: true, prompt: say}\n  - {name: wait, always: true, type: command, command: [sleep, '60']}\n");

        self::assertStringContainsString('exceeded 1s', (string) array_column($result->stageResults, null, 'stageName')['wait']->error);
    }

    /** With only closing stages left, the first cancel is for them. */
    public function testACancelInTheLastStagesOfAGoodRunEndsIt(): void
    {
        $this->cancel = CancellationSource::new();
        $after = null;
        $this->when('say', function () use (&$after): void {
            $after = $this->live()->closingStagesAfterCancel();
            $this->cancel?->cancel();
        });

        $result = $this->runSaved("  - {name: build, prompt: build}\n" . self::LOOPED);

        self::assertSame('cancelled', $result->status->value);
        self::assertSame(['build', 'say'], $this->prompts());
        self::assertSame([], $after);
    }

    public function testTheTimeCountsFromTheCancelAndEndsOnce(): void
    {
        $time = new ClosingTime(fn (): int => $this->now * 1_000_000_000, 10);
        $this->now = 4;
        self::assertSame(6.0, $time->secondsLeft());
        self::assertFalse($time->isOver());
        $this->now = 11;
        self::assertSame(0.0, $time->secondsLeft());
        self::assertTrue($time->isOver());
        self::assertTrue($time->cancellation->isCancelled());
        self::assertNotNull($time->reason());

        $ended = new ClosingTime(fn (): int => $this->now * 1_000_000_000, 10);
        $ended->end();
        self::assertTrue($ended->isOver());
        self::assertSame(0.0, $ended->secondsLeft());
        self::assertNull($ended->reason());
    }

    private function live(): WorkflowEngine
    {
        self::assertNotNull($this->running);

        return $this->running;
    }
}
