<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Host\Runs\HostRuns;
use SugarCraft\Code\Host\Runs\RunAddress;
use SugarCraft\Code\Host\Runs\TranscriptPage;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Protocol\Schema\Definitions;
use SugarCraft\Code\Protocol\Schema\ProtocolSchema;
use SugarCraft\Code\Protocol\Schema\Schema;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;
use SugarCraft\Code\Workflows\StepLabel;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowRunLease;
use SugarCraft\Code\Workflows\WorkflowStep;

/**
 * What a client sees of the work a session runs outside its turns
 * ({@see HostRuns}): background agents, `/bg` sessions and workflow runs in
 * the subtree, the steps of a workflow with their transcripts
 * ({@see TranscriptPage}), and messages to all of them. Each run is the
 * business of the session that started it, and of no other.
 */
final class HostRunsMethodsTest extends TestCase
{
    private string $run;

    private string $agentRun;

    private string $root;

    private BackgroundSupervisor $supervisor;

    private WorkflowEngine $engine;

    private WorkflowProgressJournal $journal;

    private ProtocolFixture $fixture;

    private WireClient $client;

    private string $session;

    protected function setUp(): void
    {
        $this->run = 'plan-' . bin2hex(random_bytes(4)) . '-1';
        $this->agentRun = 'sess_20261222000000_' . bin2hex(random_bytes(4));
        $this->root = sys_get_temp_dir() . '/cc_host_runs_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/workflows', 0o700, true);
        $this->supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        $this->engine = new WorkflowEngine(new WorkflowRegistry($this->root . '/workflows'), new AgentWorkerPool(1));
        @mkdir($this->engine->runRecordDirectory(), 0o700, true);
        $this->journal = WorkflowProgressJournal::forRun($this->engine->runRecordDirectory(), $this->run);
        $this->fixture = ProtocolFixture::new(supervisor: $this->supervisor, workflows: $this->engine);
        $this->client = $this->fixture->client();
        $this->session = $this->fixture->session($this->client);
    }

    protected function tearDown(): void
    {
        WorkflowRunLease::release($this->engine->runRecordDirectory(), $this->run);
        $this->fixture->tearDown();
        ProtocolFixture::removeTree($this->root);
        foreach ([$this->run, $this->agentRun] as $scope) {
            ProtocolFixture::removeTree((string) SubAgentTranscriptLog::defaultRoot() . '/' . $scope);
            ProtocolFixture::removeTree(AgentInbox::directoryFor($scope, (string) AgentInbox::defaultRoot()));
        }
    }

    public function testTheSubtreeListsBackgroundAgentsSessionsAndWorkflowsOfItsOwnSessionOnly(): void
    {
        $other = $this->fixture->session($this->client);
        $this->background($this->agentRun, ['agent:coder']);
        $log = SubAgentTranscriptLog::forRun($this->agentRun, 'subagent_1');
        $log->user('port it');
        $log->toolCall('c1', 'Bash', ['command' => 'git status']);
        // The run's own id is random, and may end like one of these.
        [$bg, $wf, $foreign] = array_values(array_diff(
            array_map(fn (string $end): string => substr($this->agentRun, 0, -2) . $end, ['b1', 'b2', 'b3', 'b4']),
            [$this->agentRun],
        ));
        $this->background($bg, []);
        $this->background($wf, [WorkflowRunProjection::WORKFLOW_TAG, WorkflowRunProjection::RUN_TAG_PREFIX . $this->run]);
        $this->background($foreign, ['agent:coder'], session: $other);

        $rows = array_column($this->client->call('agents.subtree', ['sessionId' => $this->session])['items'], null, 'id');

        self::assertEqualsCanonicalizing([$this->agentRun, $bg, $wf], array_keys($rows));
        self::assertSame(
            [HostRuns::KIND_AGENT, HostRuns::KIND_SESSION, HostRuns::KIND_WORKFLOW],
            [$rows[$this->agentRun]['kind'], $rows[$bg]['kind'], $rows[$wf]['kind']],
        );
        self::assertSame([true, null], [$rows[$this->agentRun]['acceptsMessages'], $rows[$this->agentRun]['refusal']]);
        self::assertSame('Bash git status', $rows[$this->agentRun]['calls'][0]['label']);
        self::assertSame([false, RunAddress::STARTING], [$rows[$bg]['acceptsMessages'], $rows[$bg]['refusal']], 'its daemon has written nothing yet');
        self::assertSame([false, RunAddress::WORKFLOW, $this->run], [$rows[$wf]['acceptsMessages'], $rows[$wf]['refusal'], $rows[$wf]['workflowRunId']]);
        self::assertStringNotContainsString((string) SubAgentTranscriptLog::defaultRoot(), json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'no file path leaves the server');
        foreach (['agents.message' => ['text' => 'hi'], 'agents.control' => ['verb' => 'cancel']] as $method => $params) {
            self::assertSame('agent_not_found', $this->refusal($method, ['agentId' => $foreign, ...$params]), $method);
        }
        self::assertSame('transcript_not_found', $this->refusal('agents.transcript', ['agentId' => $foreign]));
    }

    /** What a client offers is what the run takes, said before anybody presses it. */
    public function testARowSaysWhichControlsItsRunTakesAndAsWhoseAMessageIsRead(): void
    {
        $earlier = substr($this->agentRun, 0, -2) . 'b1';
        $wf = substr($this->agentRun, 0, -2) . 'b2';
        $starting = substr($this->agentRun, 0, -2) . 'b3';
        $this->background($this->agentRun, ['agent:coder'], startedHere: true);
        $this->background($earlier, ['agent:coder']);
        foreach ([$this->agentRun, $earlier] as $id) {
            SubAgentTranscriptLog::forRun($id, 'subagent_1')->user('port it');
        }
        $this->background($wf, [WorkflowRunProjection::WORKFLOW_TAG, WorkflowRunProjection::RUN_TAG_PREFIX . $this->run]);
        $this->background($starting, []);
        $this->client->call('session.send', ['sessionId' => $this->session, 'text' => 'delegate it']);
        foreach (['run-1' => null, 'run-2' => 'run-1'] as $id => $parent) {
            $this->fixture->backend->emit(new SubAgentActivity(op: SubAgentActivity::OP_STARTED, id: $id, name: 'reviewer', task: 'fix it', seq: 1, tail: '', parentCallId: 'c1', parentAgentId: $parent));
        }
        $this->fixture->run(0.08);

        try {
            $all = array_column($this->client->call('agents.subtree', ['sessionId' => $this->session])['items'], null, 'id');
            self::assertSame(['cancel', 'pause', 'resume'], $all[$this->agentRun]['controls']);
            self::assertSame(['cancel'], $all[$wf]['controls']);
            self::assertSame(['cancel'], $all[$starting]['controls']);
            self::assertSame(['cancel', 'pause', 'resume', 'background'], $all['run-1']['controls']);
            self::assertSame(['cancel', 'pause', 'resume'], $all['run-2']['controls'], 'the run that made its call keeps it');
            self::assertSame(['user', 'parent', null, null, 'user'], array_map(static fn (string $id): ?string => $all[$id]['messagesAs'], [$this->agentRun, $earlier, $wf, $starting, 'run-1']));

            $background = $this->client->call('agents.subtree', ['sessionId' => $this->session, 'background' => true])['items'];
            self::assertEqualsCanonicalizing([$this->agentRun, $earlier, $wf, $starting], array_column($background, 'id'), 'what no event tells of');
        } finally {
            ProtocolFixture::removeTree((string) SubAgentTranscriptLog::defaultRoot() . '/' . $earlier);
        }
    }

    public function testABackgroundAgentIsReadMessagedPausedAndStoppedLikeADelegatedOne(): void
    {
        $this->background($this->agentRun, ['agent:coder'], startedHere: true);
        SubAgentTranscriptLog::forRun($this->agentRun, 'subagent_1')->user('port it');
        $target = ['sessionId' => $this->session, 'agentId' => $this->agentRun];

        self::assertSame('port it', $this->client->call('agents.transcript', $target)['items'][0]['text']);
        $sent = $this->client->call('agents.message', [...$target, 'text' => 'skip the changelog']);
        self::assertSame(['queued', 'user'], [$sent['status'], $sent['from']]);
        $this->client->call('agents.control', [...$target, 'verb' => 'pause']);
        $inbox = AgentInbox::forSession($this->agentRun, AgentInbox::daemonKey($this->agentRun));
        self::assertSame(['pause'], array_map(static fn (AgentMessage $m): string => $m->text, $inbox?->takeControls('subagent_1') ?? []));
        self::assertSame(['user:skip the changelog'], self::words($inbox?->drain('subagent_1') ?? []));
        self::assertSame('agent_control_refused', $this->refusal('agents.control', ['agentId' => $this->agentRun, 'verb' => 'background']));
        self::assertSame('stopping', $this->client->call('agents.control', [...$target, 'verb' => 'cancel'])['status']);
    }

    /** Nobody here has the key of a daemon an earlier launch started: the client is told whose word the message counts as. */
    public function testAMessageToARunOfAnEarlierLaunchIsReportedAsTheMainAgents(): void
    {
        $this->background($this->agentRun, ['agent:coder']);
        SubAgentTranscriptLog::forRun($this->agentRun, 'subagent_1')->user('port it');

        $sent = $this->client->call('agents.message', ['sessionId' => $this->session, 'agentId' => $this->agentRun, 'text' => 'skip the changelog']);

        self::assertSame('parent', $sent['from']);
        self::assertSame(['parent:skip the changelog'], self::words(AgentInbox::forSession($this->agentRun, str_repeat('k', 32))?->drain('subagent_1') ?? []));
    }

    /** A client was told `queued`; when nobody read the message, the conversation it came from says so. */
    public function testAMessageAKilledBackgroundRunDidNotReadIsToldToTheConversation(): void
    {
        $this->client->call('session.subscribe', ['sessionId' => $this->session]);
        $this->background($this->agentRun, ['agent:coder'], startedHere: true);
        SubAgentTranscriptLog::forRun($this->agentRun, 'subagent_1')->user('port it');
        $sent = $this->client->call('agents.message', ['sessionId' => $this->session, 'agentId' => $this->agentRun, 'text' => 'skip the changelog']);

        $this->background($this->agentRun, ['agent:coder'], status: BackgroundSessionStatus::Stopped);
        $this->fixture->context->runs()->poll();
        $this->fixture->context->runs()->poll();

        self::assertSame([Lang::t('host.runs.message_lost', ['name' => 'coder', 'text' => 'skip the changelog'])], $this->notices());
        $items = $this->client->call('agents.transcript', ['sessionId' => $this->session, 'agentId' => $this->agentRun])['items'];
        self::assertSame(['inbox', $sent['msgId']], [$items[1]['status'], $items[1]['msgId']], 'by the id the answer gave');
    }

    /** Whoever cancels a turn kills its runs, which then say nothing themselves. */
    public function testAMessageToARunThatIsKilledWithItsTurnIsToldToTheConversation(): void
    {
        $this->client->call('session.subscribe', ['sessionId' => $this->session]);
        $this->client->call('session.send', ['sessionId' => $this->session, 'text' => 'delegate it']);
        $this->fixture->backend->emit(new SubAgentActivity(op: SubAgentActivity::OP_STARTED, id: 'run-1', name: 'reviewer', task: 'fix it', seq: 1, tail: '', parentCallId: 'c1'));
        $this->fixture->run(0.08);
        $this->client->call('agents.message', ['sessionId' => $this->session, 'agentId' => 'run-1', 'text' => 'skip the changelog']);
        $this->fixture->context->runs()->poll();
        self::assertSame([], $this->notices());

        $this->fixture->backend->settle(Message::assistant('done'));
        $this->fixture->run(0.08);
        $this->fixture->context->runs()->poll();

        self::assertSame([Lang::t('host.runs.message_lost', ['name' => 'reviewer', 'text' => 'skip the changelog'])], $this->notices());
    }

    public function testAMessageToAStepOfARunThatStoppedIsKeptForTheResumedRun(): void
    {
        $this->client->call('session.subscribe', ['sessionId' => $this->session]);
        $this->startRun();
        $this->agent('step-a', 'docs');
        $this->client->call('workflow.message', ['sessionId' => $this->session, 'runId' => $this->run, 'stepId' => 'step-a', 'text' => 'only the docs']);
        $this->fixture->context->runs()->poll();
        self::assertSame([], $this->notices());

        WorkflowRunLease::release($this->engine->runRecordDirectory(), $this->run);
        $this->fixture->context->runs()->poll();

        self::assertSame([Lang::t('host.runs.message_kept', ['name' => 'port', 'text' => 'only the docs'])], $this->notices());
        self::assertCount(1, AgentInbox::forSession($this->run)?->unread('step-a') ?? []);
    }

    public function testAnEndedSessionSaysItIsOverAndAFinishedAgentIsContinued(): void
    {
        $bg = substr($this->agentRun, 0, -2) . 'b1';
        $this->background($bg, []);
        $this->fixture->context->runs()->poll();
        $this->background($bg, [], status: BackgroundSessionStatus::Completed);
        $this->fixture->context->runs()->poll();

        self::assertSame('run_' . RunAddress::SESSION_OVER, $this->refusal('agents.message', ['agentId' => $bg, 'text' => 'more']));
        $row = $this->client->call('agents.subtree', ['sessionId' => $this->session])['items'][0];
        self::assertSame(['finished', RunAddress::SESSION_OVER], [$row['op'], $row['refusal']]);
    }

    public function testAWorkflowsStepsAreListedInPagesWithWhatEachTakes(): void
    {
        $this->startRun();
        $this->agent('step-a', 'docs');
        $this->journal->agentSettled('step-a', 'port', WorkflowStep::COMPLETED, 120, 0.5, null, $this->log('step-a')->path(), self::label('docs'));
        $this->agent('step-b', 'tests');
        $this->journal->agentStarted('cmd-1', 'make', null, new StepLabel('check', role: 'command'), kind: WorkflowStep::KIND_COMMAND);

        $answer = $this->steps();

        self::assertSame([$this->run, 'release', 'running'], [$answer['run']['runId'], $answer['run']['name'], $answer['run']['status']]);
        self::assertSame([['port', 'started'], ['check', 'pending']], array_map(static fn (array $s): array => [$s['name'], $s['status']], $answer['run']['stages']));
        self::assertSame([[true, RunAddress::FINISHED], [true, null], [false, RunAddress::COMMAND]], array_map(static fn (array $s): array => [$s['hasTranscript'], $s['refusal']], $answer['items']));
        self::assertSame(['port', 1], [$answer['items'][0]['topStage'], $answer['items'][0]['topRound']]);
        self::assertSame(['port · docs', 120, 'completed'], [$answer['items'][0]['label'], $answer['items'][0]['tokens'], $answer['items'][0]['status']]);
        self::assertSame([3, false, 'user'], [$answer['cursor'], $answer['more'], $answer['messagesAs']]);
        self::assertSame(['tests', null], [$this->steps(['cursor' => 1])['items'][0]['item'], $this->steps(['cursor' => 3])['items'][0] ?? null]);
        self::assertStringNotContainsString($this->root, json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** What a client shows of a failure depends on whether the run went on without it. */
    public function testAnOptionalFailureIsMarkedInTheRowsOfTheRun(): void
    {
        $this->startRun();
        $this->agent('step-a', 'docs');
        $before = $this->steps();
        self::assertArrayNotHasKey('optional', $before['run']['stages'][0]);
        self::assertArrayNotHasKey('optional', $before['items'][0]);

        $this->journal->agentSettled('step-a', 'port', 'failed', 1, 0.0, 'it broke', $this->log('step-a')->path(), self::label('docs'));
        $this->journal->stage('port', 'failed', 1, 'it broke', optional: true);
        $this->journal->runEnded('completed', 7, 0.0, 1);
        $after = $this->steps();

        self::assertSame(['failed', true], [$after['run']['stages'][0]['status'], $after['run']['stages'][0]['optional']]);
        self::assertSame(['completed', 1], [$after['run']['status'], $after['run']['optionalFailed']]);
        self::assertTrue($after['items'][0]['optional']);
        self::assertArrayNotHasKey('optional', $after['run']['stages'][1]);
    }

    public function testAFinishedWorkflowHasNoTranscriptThatCouldHaveExpired(): void
    {
        $this->startRun();
        $this->journal->runEnded('completed', 7, 0.0);
        $row = $this->client->call('session.children', ['sessionId' => $this->session, 'runId' => $this->run])['items'][0];
        self::assertSame(['completed', 'none'], [$row['status'], $row['transcript']]);

        self::assertSame('transcript_not_found', $this->refusal('agents.transcript', ['agentId' => $this->run]));
    }

    public function testAStepsTranscriptIsReadAndAMessageReachesItsAgent(): void
    {
        $this->startRun();
        $this->agent('step-a', 'docs');
        $step = ['runId' => $this->run, 'stepId' => $this->steps()['items'][0]['stepId']];

        $page = $this->client->call('workflow.transcript', ['sessionId' => $this->session, ...$step]);
        self::assertSame(['port docs', false, false], [$page['items'][0]['text'], $page['more'], $page['finished']]);
        $sent = $this->client->call('workflow.message', ['sessionId' => $this->session, ...$step, 'text' => 'only the docs', 'mode' => 'interrupt']);
        self::assertSame(['queued', 'user'], [$sent['status'], $sent['from']]);
        self::assertSame(['user:only the docs'], self::words(AgentInbox::forSession($this->run)?->drain($step['stepId']) ?? []));

        $this->journal->agentSettled('step-a', 'port', WorkflowStep::COMPLETED, 1, 0.0, null, $this->log('step-a')->path(), self::label('docs'));
        self::assertSame('not_resumable', $this->refusal('workflow.message', [...$step, 'text' => 'more']));
        self::assertSame('step_not_found', $this->refusal('workflow.transcript', ['runId' => $this->run, 'stepId' => 'nobody']));
    }

    /** The journal is a file: a path in it that is no transcript is not opened, whoever wrote it. */
    public function testAJournalCannotPointAClientAtAnotherFile(): void
    {
        $this->startRun();
        file_put_contents($this->root . '/secret.jsonl', json_encode(['t' => 'user', 'text' => 'secret']) . "\n");
        $this->journal->agentStarted('step-x', 'port', $this->root . '/secret.jsonl', self::label('docs'));

        $row = $this->steps()['items'][0];

        self::assertFalse($row['hasTranscript']);
        self::assertSame('transcript_not_found', $this->refusal('workflow.transcript', ['runId' => $this->run, 'stepId' => $row['stepId']]));
    }

    public function testARunIsAnsweredOnlyToTheSessionThatStartedIt(): void
    {
        $this->startRun();
        $this->agent('step-a', 'docs');
        $this->session = $this->fixture->session($this->client);

        foreach (['workflow.steps' => [], 'workflow.transcript' => ['stepId' => 'step-a'], 'workflow.message' => ['stepId' => 'step-a', 'text' => 'hi']] as $method => $params) {
            self::assertSame('workflow_not_found', $this->refusal($method, ['runId' => $this->run, ...$params]), $method);
        }
        self::assertSame('workflow_not_found', $this->refusal('workflow.steps', ['runId' => '../../etc']));
    }

    public function testARunOnceAskedForReportsTheStepsThatChanged(): void
    {
        $this->client->call('session.subscribe', ['sessionId' => $this->session]);
        $this->fixture->run();
        $this->startRun();
        $this->agent('step-a', 'docs');
        $this->agent('step-b', 'tests');
        $runs = $this->fixture->context->runs();
        $runs->poll();
        self::assertSame([], $this->progress(), 'nobody asked for the run');

        $this->steps();
        $runs->poll();
        self::assertSame([], $this->progress(), 'nothing moved since the answer');

        $this->journal->agentSettled('step-b', 'port', WorkflowStep::COMPLETED, 7, 0.0, null, $this->log('step-b')->path(), self::label('tests'));
        $runs->poll();
        $runs->poll();
        $events = $this->progress();
        self::assertCount(1, $events);
        self::assertSame([['tests', 'completed', 7]], array_map(static fn (array $s): array => [$s['item'], $s['status'], $s['tokens']], $events[0]['data']['steps']));
        self::assertSame([], ProtocolSchema::errors($events[0], Schema::ref(Definitions::ENVELOPE)));

        $this->journal->runEnded('completed', 7, 0.0);
        $runs->poll();
        self::assertSame('completed', $this->progress()[1]['data']['run']['status']);
    }

    /** What one client reads between two polls is still news to the others, and to that client's own step list. */
    public function testAReadBetweenTwoPollsTakesNoChangeAwayFromTheEvent(): void
    {
        $this->client->call('session.subscribe', ['sessionId' => $this->session]);
        $this->fixture->run();
        $second = $this->fixture->client('c2');
        $this->startRun();
        $this->agent('step-open', 'docs');
        $runs = $this->fixture->context->runs();
        $open = ['sessionId' => $this->session, 'runId' => $this->run, 'stepId' => $this->steps()['items'][0]['stepId']];
        $reads = [
            'workflow.steps' => ['sessionId' => $this->session, 'runId' => $this->run],
            'workflow.transcript' => $open,
            'workflow.message' => [...$open, 'text' => 'only the docs'],
        ];

        foreach (array_keys($reads) as $n => $method) {
            foreach ([$this->client, $second] as $who => $reader) {
                $id = "step-{$n}-{$who}";
                $this->agent($id, $id);
                $reader->call($method, $reads[$method]);
                $before = \count($this->progress());
                $runs->poll();
                $runs->poll();
                $events = \array_slice($this->progress(), $before);
                self::assertSame([$id], array_column(array_merge(...array_column(array_column($events, 'data'), 'steps')), 'item'), $method);
            }
        }

        $this->journal->runEnded('completed', 7, 0.0);
        $second->call('workflow.steps', $reads['workflow.steps']);
        $runs->poll();
        $events = $this->progress();
        self::assertSame('completed', end($events)['data']['run']['status'], 'the first client hears that the run is over');
    }

    /** The server's loop waits for a poll, so a run with many steps must not make each one long. */
    public function testAPollMakesTheRowsOfTheStepsThatChangedAndOfNoOther(): void
    {
        $this->client->call('session.subscribe', ['sessionId' => $this->session]);
        $this->startRun();
        for ($n = 1; $n <= 40; $n++) {
            $this->journal->agentStarted("step-{$n}", 'port', null, self::label("item {$n}"));
        }
        $this->steps();
        $runs = $this->fixture->context->runs();
        $made = $runs->rowsBuilt();

        $runs->poll();
        self::assertSame(0, $runs->rowsBuilt() - $made, 'nothing moved');

        $this->journal->agentSettled('step-7', 'port', WorkflowStep::COMPLETED, 1, 0.0, null, null, self::label('item 7'));
        $runs->poll();
        self::assertSame(1, $runs->rowsBuilt() - $made);

        // Its process is gone: every step that still ran is over, and the one that had ended is not touched.
        WorkflowRunLease::release($this->engine->runRecordDirectory(), $this->run);
        $runs->poll();
        self::assertSame(40, $runs->rowsBuilt() - $made);
        $runs->poll();
        self::assertSame(40, $runs->rowsBuilt() - $made);
        $last = array_column($this->progress(), 'data')[1];
        self::assertSame(['interrupted', 39], [$last['run']['status'], \count(array_filter($last['steps'], static fn (array $s): bool => $s['status'] === WorkflowStep::INTERRUPTED))]);
        self::assertSame('interrupted', $last['run']['stages'][0]['status'], 'nobody works on the stage either');
    }

    /** Looking at other runs, however many, does not cost a run that still works its end. */
    public function testARunThatStillWorksIsFollowedToItsEndWhateverElseIsAskedFor(): void
    {
        $this->client->call('session.subscribe', ['sessionId' => $this->session]);
        $this->startRun();
        $this->agent('step-a', 'docs');
        $this->steps();
        $directory = $this->engine->runRecordDirectory();
        $stem = 'plan-' . bin2hex(random_bytes(4)) . '-';
        for ($n = 1; $n <= HostRuns::MAX_FOLLOWED + 2; $n++) {
            $journal = WorkflowProgressJournal::forRun($directory, $stem . $n);
            $journal->runStarted($stem . $n, 'old', ['port'], $this->session);
            $journal->runEnded('completed', 1, 0.0);
            $this->steps(['runId' => $stem . $n]);
        }

        $this->journal->runEnded('completed', 7, 0.0);
        $this->fixture->context->runs()->poll();

        self::assertSame([[$this->run, 'completed']], array_map(static fn (array $e): array => [$e['data']['run']['runId'], $e['data']['run']['status']], $this->progress()));
    }

    /** @param list<string> $tags */
    private function background(string $id, array $tags, ?string $session = null, bool $startedHere = false, BackgroundSessionStatus $status = BackgroundSessionStatus::Running): void
    {
        $this->supervisor->addSession(new BackgroundSession(
            id: $id,
            name: 'Port it',
            agent: new Agent(name: 'coder', description: '', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: false),
            task: 'port it',
            workingDirectory: $this->root,
            status: $status,
            tags: [...$tags, BackgroundSession::PARENT_TAG_PREFIX . ($session ?? $this->session)],
        ));
        if ($startedHere) {
            (new \ReflectionProperty(BackgroundSupervisor::class, 'sessionIpc'))->setValue($this->supervisor, [$id => [
                'socketPath' => '', 'bufferPath' => '', 'pid' => 0,
                'inboxKeyId' => AgentInbox::keyId(AgentInbox::daemonKey($id)),
            ]]);
        }
    }

    /** A run of this session that this process drives. */
    private function startRun(): void
    {
        WorkflowRunLease::acquire($this->engine->runRecordDirectory(), $this->run);
        $this->journal->runStarted($this->run, 'release', ['port', 'check'], $this->session);
        $this->journal->stage('port', 'started');
    }

    private function agent(string $id, string $item): void
    {
        $log = $this->log($id);
        $log->user('port ' . $item);
        $this->journal->agentStarted($id, 'port', $log->path(), self::label($item));
    }

    private function log(string $id): SubAgentTranscriptLog
    {
        return SubAgentTranscriptLog::forRun($this->run, $id);
    }

    private static function label(string $item): StepLabel
    {
        return new StepLabel('port', $item);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function steps(array $params = []): array
    {
        return $this->client->call('workflow.steps', ['sessionId' => $this->session, 'runId' => $this->run, ...$params]);
    }

    /** @return list<string> the notices the conversation got about messages */
    private function notices(): array
    {
        $this->fixture->run();
        $texts = array_map(static fn (array $event): string => (string) ($event['data']['message']['content'] ?? $event['data']['content'] ?? ''), $this->client->events('message.created'));

        return array_values(array_filter($texts, static fn (string $text): bool => str_contains($text, 'skip the changelog') || str_contains($text, 'only the docs')));
    }

    /** @return list<array<string, mixed>> */
    private function progress(): array
    {
        $this->fixture->run();

        return $this->client->events('workflow.progress');
    }

    /** @param array<string, mixed> $params */
    private function refusal(string $method, array $params): mixed
    {
        return $this->client->request($method, ['sessionId' => $this->session, ...$params])['error']['data']['kind'] ?? null;
    }

    /**
     * @param list<AgentMessage> $messages
     *
     * @return list<string>
     */
    private static function words(array $messages): array
    {
        return array_map(static fn (AgentMessage $m): string => $m->from . ':' . $m->text, $messages);
    }
}
