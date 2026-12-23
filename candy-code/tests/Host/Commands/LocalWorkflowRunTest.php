<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host\Commands;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\EngineExecutor;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\AgentLiveState;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Host\Commands\CommandContext;
use SugarCraft\Code\Host\Commands\LocalWorkflowRun;
use SugarCraft\Code\Host\Commands\WorkflowCommand;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tests\Workflows\Support\ReviewFixHarness;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowProgressTail;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowRunCatalog;
use SugarCraft\Code\Workflows\WorkflowRunEntry;
use SugarCraft\Code\Workflows\WorkflowStepFeed;

/**
 * `/workflow run` leaves what a run the model started leaves: a journal and
 * transcripts to read, a row on the screen while it works, and an answer to
 * "where does it stand?".
 */
final class LocalWorkflowRunTest extends TestCase
{
    private ReviewFixHarness $h;

    private AgentLiveRegistry $registry;

    protected function setUp(): void
    {
        $this->h = new ReviewFixHarness();
        $this->registry = AgentLiveRegistry::new();
    }

    protected function tearDown(): void
    {
        $this->h->cleanUp();
    }

    public function testTheRunHasARowFollowingItsJournalWhileItWorks(): void
    {
        $local = null;
        $during = [];
        $statusDuring = null;
        $engine = $this->engine(function () use (&$local, &$during, &$statusDuring, &$engine): string {
            for ($i = 0; $i < 10; $i++) {
                $local->step();
            }
            $during = $this->registry->all();
            $statusDuring = WorkflowCommand::progressLine($engine, 'demo');

            return 'done';
        });
        $this->save("name: demo\nstages:\n  - {name: one, prompt: go}\n");
        $local = LocalWorkflowRun::on($engine, $this->context($engine), CancellationSource::new());

        $result = $local->execute(static fn (): WorkflowResult => $engine->run('demo'));

        self::assertTrue($result->isSuccess());
        self::assertCount(1, $during);
        $row = array_values($during)[0];
        self::assertSame($result->workflowId, $row->workflowRunId);
        self::assertStringContainsString('1 running', $row->description, 'the row was fed from the journal, mid-stage');
        self::assertStringContainsString('one 1/1 · 1 running', (string) $statusDuring, 'status knows the stage in flight before it settles');
        $feed = WorkflowStepFeed::at((string) $row->workflowJournal)->drain();
        self::assertSame(['one', 'completed'], [$feed->steps()[0]->name, $feed->ended()]);
        $after = $this->registry->get($row->id);
        self::assertInstanceOf(AgentLiveState::class, $after);
        self::assertTrue($after->status === AgentLiveState::STATUS_FINISHED, 'the row ends with the run');
    }

    public function testTheCommandItselfRunsItThatWay(): void
    {
        $engine = $this->engine(static fn (): string => 'done');
        $this->save("name: demo\nstages:\n  - {name: one, prompt: go}\n");
        $context = $this->context($engine);

        self::settle((new WorkflowCommand())->run($context, '/workflow run demo'));

        $rows = array_values($this->registry->all());
        self::assertCount(1, $rows);
        self::assertFileExists((string) $rows[0]->workflowJournal);
        $status = (new WorkflowCommand())->run($context, '/workflow status ' . $rows[0]->workflowRunId);
        self::assertStringContainsString('1 ok', $status->rows[1]->content);
        self::assertStringNotContainsString('running', $status->rows[1]->content);
    }

    /** The row's last word covers the whole journal, however much of it came since the last look. */
    public function testTheFinishedRowSaysAllTheJournalSays(): void
    {
        $journal = WorkflowProgressJournal::forRun($this->h->dir, 'plan-0000000a-1');
        $runs = WorkflowRunProjection::of($this->registry);
        $runs->openLocal($this->registry, 'plan-0000000a-1', 'demo', $journal->path(), null);
        $journal->runStarted('plan-0000000a-1', 'demo', ['one']);
        $journal->stage('one', 'started', 1);
        for ($i = 0; $i < 300; $i++) {
            $journal->agentStarted('a-' . $i, 'one');
            $journal->agentSettled('a-' . $i, 'one', 'completed', 1, 0.0, str_repeat('x', 200));
        }
        $journal->agentStarted('killed', 'one');
        self::assertGreaterThan(WorkflowProgressTail::POLL_BYTES, filesize($journal->path()));

        $runs->closeLocal($this->registry, 'plan-0000000a-1', SubAgentActivity::OUTCOME_CANCELLED);

        $row = $this->registry->get('plan-0000000a-1');
        self::assertStringContainsString('300 ok', (string) $row?->description);
        self::assertStringNotContainsString('running', (string) $row?->description);
    }

    public function testARunWithoutItsOptionalStageSaysSoOnItsRow(): void
    {
        $engine = $this->engine(static fn (): string => 'done');
        $this->save("name: demo\nstages:\n  - {name: check, type: command, command: ['false'], optional: true}\n  - {name: one, prompt: go}\n");

        LocalWorkflowRun::on($engine, $this->context($engine), CancellationSource::new())->execute(static fn (): WorkflowResult => $engine->run('demo'));

        $row = array_values($this->registry->all())[0];
        self::assertSame([SubAgentActivity::OUTCOME_COMPLETE, '1 optional stage failed'], [$row->outcome, $row->error]);
        self::assertStringContainsString('1 optional failed', $row->description);
    }

    public function testAFailedRunEndsItsRowWithTheReason(): void
    {
        $engine = $this->engine(static fn (): string => throw new \RuntimeException('no route to the model'));
        $this->save("name: demo\nstages:\n  - {name: one, prompt: go}\n");
        $local = LocalWorkflowRun::on($engine, $this->context($engine), CancellationSource::new());

        $local->execute(static fn (): WorkflowResult => $engine->run('demo'));

        $row = array_values($this->registry->all())[0];
        self::assertSame([AgentLiveState::STATUS_FINISHED, 'failed'], [$row->status, $row->outcome]);
        self::assertStringContainsString('no route to the model', (string) $row->error);
    }

    /** A saved workflow's run is found under the session it was typed in, and a resume from another leaves it there. */
    public function testTheRunIsWrittenDownUnderItsSession(): void
    {
        $engine = $this->engine(static fn (): string => throw new \RuntimeException('down'));
        $this->save("name: demo\nstages:\n  - {name: one, prompt: go}\n");
        $first = LocalWorkflowRun::on($engine, $this->context($engine, 'first'), CancellationSource::new())->execute(static fn (): WorkflowResult => $engine->run('demo'));
        $engine->pause('demo');

        LocalWorkflowRun::on($engine, $this->context($engine, 'second'), CancellationSource::new())->execute(static fn (): WorkflowResult => $engine->resume('demo'));

        $runs = WorkflowRunCatalog::in($engine->runRecordDirectory());
        self::assertSame([$first->workflowId], array_map(static fn (WorkflowRunEntry $run): string => $run->id, $runs->ofSession('first')));
        self::assertSame([], $runs->ofSession('second'));
        self::assertSame('first', WorkflowStepFeed::at($runs->runs()[0]->journal)->drain()->session());
    }

    private function save(string $yaml): void
    {
        $this->h->registry->register($this->h->registry->fromYamlString($yaml));
    }

    /** @param \Closure(): string $answer */
    private function engine(\Closure $answer): WorkflowEngine
    {
        $provider = new ScriptedProvider([static fn (): CompleteResponse => new CompleteResponse(content: $answer())]);

        return new WorkflowEngine($this->h->registry, new AgentWorkerPool(1, new EngineExecutor(EngineBackend::new($provider, 'm')->withTools([]))));
    }

    private function context(WorkflowEngine $engine, ?string $sessionId = null): CommandContext
    {
        return CommandContext::new(
            workflowEngine: $engine,
            root: $this->h->dir,
            sessionId: $sessionId,
            workspace: WorkspaceContext::new(root: $this->h->dir)->withService(AgentLiveRegistry::class, $this->registry),
        );
    }

    private static function settle(\SugarCraft\Code\Host\Commands\CommandResult $result): string
    {
        self::assertCount(1, $result->effects);
        $out = null;
        $guard = Loop::addTimer(10.0, static fn () => Loop::stop());
        ($result->effects[0]->run())()->then(static function (mixed $value) use (&$out, $guard): void {
            $out = $value instanceof Message ? $value->content : $value;
            Loop::cancelTimer($guard);
            Loop::stop();
        });
        Loop::run();
        self::assertIsString($out);

        return $out;
    }
}
