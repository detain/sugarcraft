<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Events\ToolFinished;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Message;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;
use SugarCraft\Code\Tests\Support\SleeperChild;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowRunLease;
use SugarCraft\Code\Workflows\WorkflowRunSidecars;

/**
 * What a client is told of a workflow run that goes on after the call that
 * started it: it works until the daemon says it stopped, it can be paused
 * meanwhile, and its report is the one it leaves.
 */
final class SessionWorkflowRunsTest extends TestCase
{
    private const DAEMON_SESSION = 'sess_20261222120000_aaaaaaa1';

    private const SURVEY = "name: survey\nstages:\n  - name: look\n    prompt: look";

    private string $root;

    private string $run;

    private WorkflowEngine $engine;

    private ProtocolFixture $fixture;

    private WireClient $client;

    private string $session;

    private ?SleeperChild $daemon = null;

    protected function setUp(): void
    {
        $this->run = 'plan-' . bin2hex(random_bytes(4)) . '-1';
        $this->root = sys_get_temp_dir() . '/cc_wf_runs_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/workflows', 0o700, true);
        $this->engine = new WorkflowEngine(new WorkflowRegistry($this->root . '/workflows'), new AgentWorkerPool(1));
        @mkdir($this->engine->runRecordDirectory(), 0o700, true);
        $this->fixture = ProtocolFixture::new(supervisor: new BackgroundSupervisor(tempRoot: $this->root), workflows: $this->engine);
        $this->client = $this->fixture->client();
        $this->session = $this->fixture->session($this->client);
    }

    protected function tearDown(): void
    {
        $this->daemon?->stop();
        WorkflowRunLease::release($this->engine->runRecordDirectory(), $this->run);
        $this->fixture->tearDown();
        ProtocolFixture::removeTree($this->root);
    }

    public function testARunHandedToTheDaemonWorksUntilTheDaemonStops(): void
    {
        $this->daemonWorks();
        $this->toolCall($this->launch());

        self::assertSame([[
            'source' => 'tool',
            'toolCallId' => 'w1',
            'name' => 'survey',
            'status' => 'running',
            'running' => true,
            'workflowId' => $this->run,
            'bgId' => self::DAEMON_SESSION,
            'pausable' => true,
        ]], $this->runs());
        self::assertSame('running', $this->client->call('workflow.status', ['sessionId' => $this->session, 'workflowId' => $this->run])['status']);
    }

    public function testASettledRunShowsHowItEndedAndTheReportItLeft(): void
    {
        $this->daemonSettled('completed');
        $this->report("Workflow 'survey' completed: 1 of 1 stage succeeded, 10 tokens, \$0.0000. Run ID {$this->run} (resumeFrom).\n\nall good");
        $this->toolCall($this->launch());

        [$row] = $this->runs();

        self::assertSame(['completed', false, $this->run], [$row['status'], $row['running'], $row['workflowId']]);
        self::assertStringEndsWith('all good', $row['report']);
        self::assertArrayNotHasKey('pausable', $row);
        self::assertSame('completed', $this->client->call('workflow.status', ['sessionId' => $this->session, 'workflowId' => $this->run])['status']);
    }

    public function testARunWhoseDaemonFailedBeforeItReportedSaysWhy(): void
    {
        $this->daemonSettled('failed', 'no backend');
        $this->toolCall($this->launch());

        [$row] = $this->runs();

        self::assertSame(['failed', false, 'no backend'], [$row['status'], $row['running'], $row['report']]);
    }

    /** Whether a run can go on is its record's to say, not how it ended. */
    public function testAFailedRunIsSaidToBeResumableOnlyWithARecordToGoOnFrom(): void
    {
        $this->daemonSettled('failed', 'no backend');
        $this->toolCall($this->launch());
        self::assertArrayNotHasKey('resumable', $this->runs()[0]);

        $directory = $this->engine->runRecordDirectory();
        file_put_contents("{$directory}/{$this->run}.json", json_encode(['workflowId' => $this->run, 'planRun' => true, 'status' => 'failed']));
        self::assertArrayNotHasKey('resumable', $this->runs()[0], 'its plan is gone');
        file_put_contents("{$directory}/{$this->run}.plan", json_encode(['plan' => self::SURVEY]));
        self::assertTrue($this->runs()[0]['resumable'] ?? null);

        file_put_contents("{$directory}/{$this->run}.json", json_encode(['workflowId' => $this->run, 'planRun' => true, 'status' => 'completed']));
        self::assertArrayNotHasKey('resumable', $this->runs()[0]);
    }

    public function testPauseReachesARunOfTheDaemon(): void
    {
        $this->daemonWorks();
        $this->toolCall($this->launch());

        $answer = $this->client->call('workflow.pause', ['sessionId' => $this->session, 'workflowId' => $this->run]);

        self::assertSame(['workflowId' => $this->run, 'status' => 'paused'], $answer);
        self::assertSame(SIGTERM, $this->daemon?->endedBySignal(), 'the daemon was told to stop');
    }

    /** The views of one run agree on it, however its process went. */
    public function testAPausedRunIsPausedInItsStepsTooAndADeadOneInterrupted(): void
    {
        $this->client->call('session.subscribe', ['sessionId' => $this->session]);
        $directory = $this->engine->runRecordDirectory();
        WorkflowProgressJournal::forRun($directory, $this->run)->runStarted($this->run, 'survey', ['look'], $this->session);
        $this->daemonWorks();
        WorkflowRunLease::acquire($directory, $this->run);
        $this->toolCall($this->launch());
        $named = ['sessionId' => $this->session];
        $steps = fn (): string => $this->client->call('workflow.steps', [...$named, 'runId' => $this->run])['run']['status'];
        $told = function (): array {
            $this->fixture->context->runs()->poll();
            $this->fixture->run();

            return array_map(static fn (array $event): string => $event['data']['run']['status'], $this->client->events('workflow.progress'));
        };
        self::assertSame('running', $steps());

        $this->client->call('workflow.pause', [...$named, 'workflowId' => $this->run]);
        // The daemon's last words: the record of a clean pause, the lease, and its own end.
        $record = ['workflowId' => $this->run, 'pid' => $this->daemon?->pid, 'status' => 'paused'];
        file_put_contents($directory . '/' . $this->run . '.json', (string) json_encode([...$record, 'pausedCleanly' => true]));
        WorkflowRunLease::release($directory, $this->run);
        self::assertSame(SIGTERM, $this->daemon?->endedBySignal());
        $this->daemonSettled('stopped');

        self::assertSame(['paused'], $told());
        self::assertSame('paused', $steps());
        self::assertSame('paused', $this->client->call('workflow.status', [...$named, 'workflowId' => $this->run])['status']);

        // The record of a run whose process died says at most that it worked.
        file_put_contents($directory . '/' . $this->run . '.json', (string) json_encode([...$record, 'pid' => 0, 'status' => 'running']));
        self::assertSame(['paused', 'interrupted'], $told());
        self::assertSame('interrupted', $steps());
    }

    /** Two windows show the same run: the second pause finds it as it was asked for. */
    public function testPauseOfAPausedRunAnswersThatItIsPaused(): void
    {
        WorkflowProgressJournal::forRun($this->engine->runRecordDirectory(), $this->run)->runStarted($this->run, 'survey', ['look'], $this->session);
        $record = $this->engine->runRecordDirectory() . '/' . $this->run . '.json';
        file_put_contents($record, '{"status":"paused"}');

        $answer = $this->client->call('workflow.pause', ['sessionId' => $this->session, 'workflowId' => $this->run]);

        self::assertSame(['workflowId' => $this->run, 'status' => 'paused'], $answer);
        self::assertSame('{"status":"paused"}', file_get_contents($record), 'and nothing is written again');
        file_put_contents($record, '{"status":"completed"}');
        $over = $this->client->request('workflow.pause', ['sessionId' => $this->session, 'workflowId' => $this->run]);
        self::assertSame('workflow_not_running', $over['error']['data']['kind'] ?? null);
    }

    /** Reading never stops a run, and nobody stops one of another session by its id. */
    public function testPauseReachesNoRunOfAnotherSession(): void
    {
        $this->daemonWorks();
        $this->toolCall($this->launch());
        $this->runs();
        $other = $this->fixture->session($this->client);

        foreach ([['sessionId' => $other], []] as $named) {
            $refused = $this->client->request('workflow.pause', [...$named, 'workflowId' => $this->run]);
            self::assertSame('workflow_not_running', $refused['error']['data']['kind'] ?? null);
        }
        $asked = $this->client->request('workflow.status', ['sessionId' => $other, 'workflowId' => $this->run]);
        self::assertSame('workflow_not_found', $asked['error']['data']['kind'] ?? null, 'nor is it told how that one stands');
        self::assertSame([], $this->client->call('workflow.runs', ['sessionId' => $other])['items']);
        self::assertNull($this->daemon?->endedBySignal(0.1));
    }

    /** The engine of this process knows a run whichever session started it. */
    public function testARunOfThisProcessIsPausedAndAskedForOnlyByItsOwnSession(): void
    {
        $other = $this->fixture->session($this->client);
        WorkflowProgressJournal::forRun($this->engine->runRecordDirectory(), $this->run)->runStarted($this->run, 'survey', ['look'], $this->session);
        file_put_contents($this->engine->runRecordDirectory() . '/' . $this->run . '.json', '{"status":"paused"}');
        self::assertSame('paused', $this->client->call('workflow.status', ['sessionId' => $this->session, 'workflowId' => $this->run])['status']);

        $asked = $this->client->request('workflow.status', ['sessionId' => $other, 'workflowId' => $this->run]);

        self::assertSame('workflow_not_found', $asked['error']['data']['kind'] ?? null);
    }

    /** `/compact` takes the call out of the transcript, and `/workflow resume` never had one. */
    public function testARunWithNoRowInTheTranscriptIsListedWhileItWorks(): void
    {
        WorkflowProgressJournal::forRun($this->engine->runRecordDirectory(), $this->run)->runStarted($this->run, 'survey', ['look'], $this->session);
        $this->daemonWorks();

        self::assertSame([['tool', 'survey', self::DAEMON_SESSION, true]], array_map(
            static fn (array $row): array => [$row['source'], $row['name'], $row['bgId'], $row['running']],
            $this->runs(),
        ));
    }

    /** `/workflow run` hands a saved workflow to the daemon and leaves a sentence in the transcript, and no call. */
    public function testASavedWorkflowOfTheBackgroundStaysInTheListOnceItIsOver(): void
    {
        $this->savedRun();
        $this->daemonWorks();
        self::assertSame([['command', 'running', self::DAEMON_SESSION]], array_map(static fn (array $row): array => [$row['source'], $row['status'], $row['bgId']], $this->runs()));

        $this->daemonSettled('completed');
        $this->report("Workflow 'survey' completed, 1 optional stage failed: 1 of 2 stages succeeded, 10 tokens, \$0.0000.\n\nall good");

        [$row] = $this->runs();
        self::assertSame(
            ['command', 'survey', 'completed', false, 1, $this->run],
            [$row['source'], $row['name'], $row['status'], $row['running'], $row['optionalFailed'], $row['workflowId']],
        );
        self::assertStringEndsWith('all good', $row['report']);
        self::assertArrayNotHasKey('at', $row);
        self::assertSame('survey', $this->client->call('workflow.steps', ['sessionId' => $this->session, 'runId' => $this->run])['run']['name'], 'and it can be opened');
    }

    /** The panel offers a resume by this, also of a run that has no more than a message in the transcript. */
    public function testAFailedSavedWorkflowOfTheBackgroundStaysAndCanBeResumed(): void
    {
        $this->savedRun();
        file_put_contents("{$this->engine->runRecordDirectory()}/{$this->run}.json", json_encode(['workflowId' => $this->run, 'planRun' => true, 'savedAs' => 'survey', 'status' => 'failed']));
        $this->report("Workflow 'survey' failed: 0 of 1 stage succeeded, 10 tokens, \$0.0000.");
        $row = ['command', 'survey', 'failed', false, true, $this->run];
        $shown = fn (): array => array_map(static fn (array $row): array => [$row['source'], $row['name'], $row['status'], $row['running'], $row['resumable'] ?? null, $row['workflowId']], $this->runs());

        $this->daemonSettled('failed');
        self::assertSame([$row], $shown());

        @unlink($this->indexFile());
        self::assertSame([$row], $shown(), 'once the index has forgotten the session too');
    }

    /** The daemon's index forgets a session it announced; what the run left is kept with it. */
    public function testItStaysThereAfterARestartOfTheServer(): void
    {
        $this->savedRun();
        $this->report("Workflow 'survey' completed: 1 of 1 stage succeeded, 10 tokens, \$0.0000.\n\nall good");

        $other = $this->fixture->session($this->client);

        self::assertSame([['survey', 'completed']], array_map(static fn (array $row): array => [$row['name'], $row['status']], $this->runs()));
        self::assertSame([], $this->client->call('workflow.runs', ['sessionId' => $other])['items'], 'in its own session only');
    }

    public function testASettledRunStandsWhereItEnded(): void
    {
        $this->savedRun();
        $this->report("Workflow 'survey' completed: 1 of 1 stage succeeded, 10 tokens, \$0.0000.");
        foreach (glob($this->engine->runRecordDirectory() . '/' . $this->run . '.*') ?: [] as $file) {
            is_file($file) && touch($file, time() - 3600);
        }
        $this->toolCall("Workflow 'later' completed: 1 of 1 stage succeeded, 10 tokens, \$0.0000. Run ID plan-00000000-1 (resumeFrom).");

        self::assertSame(['survey', 'later'], array_column($this->runs(), 'name'));
    }

    /** The row of the call says what came of it, also when it names no run. */
    public function testARunOfATurnIsNotListedFromItsRecord(): void
    {
        WorkflowProgressJournal::forRun($this->engine->runRecordDirectory(), $this->run)->runStarted($this->run, 'survey', ['look'], $this->session);
        $this->toolCall('the turn was cancelled');

        self::assertSame(['w1'], array_column($this->runs(), 'toolCallId'));
        self::assertCount(1, $this->runs());
    }

    /** A `Workflow` call for a saved workflow that was stopped with its turn: its row says so. */
    public function testARunThatWasCutOffWithItsTurnIsNotListedAsACommand(): void
    {
        $this->savedRun(byUser: false);

        self::assertSame([], $this->runs());
    }

    /** Stopped inside a stage, its record still says that it works; the daemon's index has forgotten it. */
    public function testARunOfTheUserThatWasStoppedInsideAStageStaysInTheList(): void
    {
        $this->savedRun();
        $record = $this->engine->runRecordDirectory() . '/' . $this->run . '.json';
        $says = fn (string $status): int|false => file_put_contents($record, (string) json_encode(['workflowId' => $this->run, 'pid' => 0, 'status' => $status, 'pausedCleanly' => $status === 'paused']));

        foreach (['running' => 'orphaned', 'paused' => 'paused'] as $recorded => $told) {
            $says($recorded);
            self::assertSame(
                [['command', 'survey', $this->run, $told, false]],
                array_map(static fn (array $row): array => [$row['source'], $row['name'], $row['workflowId'], $row['status'], $row['running']], $this->runs()),
            );
        }
    }

    public function testARunThatWasResumedIsListedOnceAsItStands(): void
    {
        WorkflowProgressJournal::forRun($this->engine->runRecordDirectory(), $this->run)->runStarted($this->run, 'survey', ['look'], $this->session);
        $this->toolCall("Workflow 'survey' paused: 0 of 1 stage succeeded, 10 tokens, \$0.0000. Run ID {$this->run} (resumeFrom).\nThe run is paused.", 'w0');
        self::assertSame([['paused', $this->run]], array_map(static fn (array $row): array => [$row['status'], $row['workflowId']], $this->runs()));

        $this->daemonWorks();
        $this->toolCall($this->launch(), 'w1');

        self::assertSame([['w1', 'running']], array_map(static fn (array $row): array => [$row['toolCallId'], $row['status']], $this->runs()));
    }

    /** As the replies of older transcripts have it. */
    public function testARunCalledByItsIdKeepsTheNameOfItsWorkflow(): void
    {
        WorkflowProgressJournal::forRun($this->engine->runRecordDirectory(), $this->run)->runStarted($this->run, 'survey', ['look'], $this->session);
        $this->toolCall("Workflow '{$this->run}' completed: 1 of 1 stage succeeded, 10 tokens, \$0.0000. Run ID {$this->run} (resumeFrom).");

        self::assertSame([['survey', $this->run]], array_map(static fn (array $row): array => [$row['name'], $row['workflowId']], $this->runs()));
    }

    public function testARunInsideATurnIsNamedAsSoonAsItSaysItsId(): void
    {
        $this->client->call('session.send', ['sessionId' => $this->session, 'text' => 'go']);
        $this->fixture->backend->emit(new ToolStarted('w1', 'Workflow', ['plan' => self::SURVEY]));
        $this->fixture->backend->emit(new SubAgentActivity(op: SubAgentActivity::OP_STARTED, id: 'workflow-1-w1', name: 'workflow', task: 'survey', seq: 1, tail: '', parentCallId: 'w1', workflowRunId: $this->run));
        $this->fixture->run(0.08);

        [$row] = $this->runs();

        self::assertSame([$this->run, true], [$row['workflowId'], $row['running']]);
        self::assertArrayNotHasKey('pausable', $row, 'the turn that runs it is another process');
    }

    public function testAWorkflowCommandIsListedWhileItRuns(): void
    {
        $registry = $this->fixture->hub->workspace()->service(AgentLiveRegistry::class);
        self::assertInstanceOf(AgentLiveRegistry::class, $registry);
        WorkflowRunProjection::of($registry)->openLocal($registry, $this->run, 'survey', $this->root . '/j', $this->session);
        self::assertSame([['command', $this->run, true]], array_map(static fn (array $row): array => [$row['source'], $row['workflowId'], $row['pausable']], $this->runs()));

        WorkflowRunProjection::of($registry)->closeLocal($registry, $this->run, SubAgentActivity::OUTCOME_COMPLETE, null);
        self::assertSame([], $this->runs(), 'its report is the row from here on');
    }

    /** A forked session's transcript tells of runs of the session it came from: not its to open or stop. */
    public function testARunOfAnotherSessionTheTranscriptTellsOfIsNotOffered(): void
    {
        WorkflowProgressJournal::forRun($this->engine->runRecordDirectory(), $this->run)->runStarted($this->run, 'survey', ['look'], 'another');
        WorkflowRunLease::acquire($this->engine->runRecordDirectory(), $this->run);
        $this->toolCall($this->launch());

        [$row] = $this->runs();

        self::assertSame(['running', true], [$row['status'], $row['running']]);
        self::assertSame([], array_intersect(['workflowId', 'bgId', 'pausable'], array_keys($row)));
    }

    /** The same for a run that ended inside the turn that called it. */
    public function testAnEndedRunOfAnotherSessionTheTranscriptTellsOfIsNotOffered(): void
    {
        $journal = WorkflowProgressJournal::forRun($this->engine->runRecordDirectory(), $this->run);
        $journal->runStarted($this->run, 'survey', ['look'], 'another');
        $this->toolCall("Workflow 'survey' paused: 0 of 1 stage succeeded, 10 tokens, \$0.0000. Run ID {$this->run} (resumeFrom).\nThe run is paused.");

        [$row] = $this->runs();

        self::assertSame('paused', $row['status']);
        self::assertStringEndsWith('The run is paused.', $row['report'], 'what the transcript says of it stays');
        self::assertArrayNotHasKey('workflowId', $row);
    }

    // ── fixtures ────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    private function runs(): array
    {
        return $this->client->call('workflow.runs', ['sessionId' => $this->session])['items'];
    }

    private function launch(): string
    {
        return sprintf('Workflow run %s is executing in the background as %s. Do not sleep or poll for it: when it settles, its summary arrives.', $this->run, self::DAEMON_SESSION);
    }

    /** A turn whose Workflow call answered $answer. */
    private function toolCall(string $answer, string $id = 'w1'): void
    {
        $this->client->call('session.send', ['sessionId' => $this->session, 'text' => 'go']);
        $this->fixture->backend->emit(new ToolStarted($id, 'Workflow', ['plan' => self::SURVEY]));
        $this->fixture->backend->emit(new ToolFinished($id, 'Workflow', new ToolResult($id, $answer)));
        $this->fixture->run(0.08);
        $this->fixture->backend->settle(Message::assistant('started'));
        $this->fixture->run();
    }

    /** What `/workflow run` leaves of a workflow in the directory of runs: the claim, and the journal of the daemon. */
    private function savedRun(bool $byUser = true): void
    {
        $this->engine->setSession($this->session);
        $this->run = $this->engine->claimPlanRun(self::SURVEY, saved: 'survey', byUser: $byUser);
        WorkflowProgressJournal::forRun($this->engine->runRecordDirectory(), $this->run)->runStarted($this->run, 'survey', ['look'], $this->session);
    }

    private function report(string $text): void
    {
        file_put_contents(WorkflowRunSidecars::reportPath($this->engine->runRecordDirectory(), $this->run), $text);
    }

    private function daemonWorks(): void
    {
        $this->daemon = SleeperChild::start();
        $startTime = BackgroundSupervisor::procStartTime($this->daemon->pid);
        if ($startTime === null) {
            self::markTestSkipped('no /proc start time to prove a daemon alive with');
        }
        $this->record(['pid' => $this->daemon->pid, 'startTime' => $startTime]);
    }

    private function daemonSettled(string $status, ?string $error = null): void
    {
        $this->record(['pid' => 0, 'settled' => ['status' => $status, 'output' => '', 'error' => $error]]);
    }

    private function indexFile(): string
    {
        return $this->root . '/' . BackgroundSupervisor::IPC_DIR_PREFIX . posix_getuid() . BackgroundSupervisor::INDEX_DIR_SUFFIX . '/' . self::DAEMON_SESSION . '.json';
    }

    /** @param array<string, mixed> $state */
    private function record(array $state): void
    {
        $directory = \dirname($this->indexFile());
        if (!is_dir($directory)) {
            mkdir($directory, 0o700);
        }
        file_put_contents($this->indexFile(), (string) json_encode([
            'id' => self::DAEMON_SESSION,
            'name' => 'workflow: survey',
            'tags' => [WorkflowRunProjection::WORKFLOW_TAG, WorkflowRunProjection::RUN_TAG_PREFIX . $this->run, BackgroundSession::PARENT_TAG_PREFIX . $this->session],
            'createdAt' => 1_766_000_000,
            ...$state,
        ]));
    }
}
