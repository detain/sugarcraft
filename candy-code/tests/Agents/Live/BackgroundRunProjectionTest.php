<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents\Live;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\AgentLiveState;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\Live\AgentRunCards;
use SugarCraft\Code\Agents\Live\AgentTranscriptTail;
use SugarCraft\Code\Agents\Live\BackgroundRunProjection;
use SugarCraft\Code\Agents\Live\RunHome;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Tui\AgentStrip;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;

/**
 * Background `Task` runs, read from their transcript logs on the background
 * poll into the live-agent registry: they show while they run, move with each
 * poll's new log lines, end when their session settles, and are read a
 * bounded slice at a time.
 */
final class BackgroundRunProjectionTest extends TestCase
{
    private const PARENT = 'parent-session-1';

    private string $root = '';

    private string $logs = '';

    private string $cards = '';

    private float $clock = 1000.0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/cc-bgproj-' . bin2hex(random_bytes(6));
        $this->logs = $this->root . '/subagents';
        $this->cards = $this->root . '/mailboxes';
        mkdir($this->logs, 0o700, true);
        mkdir($this->cards, 0o700, true);
    }

    protected function tearDown(): void
    {
        if ($this->root !== '' && is_dir($this->root)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->root);
        }
        parent::tearDown();
    }

    public function testARunningBackgroundTaskShowsInTheStripUnderItsParentSession(): void
    {
        $id = self::sessionId();
        $supervisor = $this->supervisorWith($id);
        $log = $this->log($id, 'subagent_1_aa');
        $log->user('port the renderer');
        $log->toolCall('c1', 'Bash', ['command' => 'git status']);
        AgentRunCards::recordRun(self::PARENT, ['runId' => 'subagent_1_aa', 'agent' => 'coder', 'parent' => 'main', 'inboxSession' => $id, 'background' => $id], $this->cards);
        $registry = $this->registry();

        self::assertTrue($this->sync($registry, $supervisor));

        $state = $registry->get($id);
        self::assertNotNull($state);
        self::assertTrue($state->isBackground());
        self::assertTrue($state->isRunning());
        self::assertSame('coder', $state->name);
        self::assertSame('Port it', $state->description);
        self::assertSame(self::PARENT, $state->parentSessionId, 'the card names the session that started it');
        self::assertSame($log->path(), $state->transcriptLog, 'the Agent View reads the same log');
        self::assertSame('Bash', $state->currentCall()?->tool);
        self::assertSame([$id], array_map(static fn ($s): string => $s->id, AgentStrip::itemsFor($registry, [], self::PARENT)));
        self::assertSame(['Bash git status'], BackgroundRunProjection::of($registry)->recentLines($id));
    }

    public function testEachPollFoldsOnlyTheNewLogLines(): void
    {
        $id = self::sessionId();
        $supervisor = $this->supervisorWith($id);
        $log = $this->log($id, 'subagent_2_bb');
        $log->toolCall('c1', 'Read', ['file_path' => '/tmp/src/A.php']);
        $registry = $this->registry();
        $this->sync($registry, $supervisor);
        self::assertSame(1, $registry->get($id)?->toolCount);
        self::assertSame('src/A.php', $registry->get($id)->currentCall()?->summary, 'named from the session\'s directory');

        self::assertFalse($this->sync($registry, $supervisor), 'nothing new, nothing folded');

        $log->toolResult('c1', 'Read', true, 'ok');
        $log->toolCall('c2', 'Grep', ['pattern' => 'Foo']);
        $log->assistant("Looking at it\nfound the bug");
        self::assertTrue($this->sync($registry, $supervisor));

        $state = $registry->get($id);
        self::assertSame(2, $state?->toolCount, 'the first call is not counted twice');
        self::assertSame('Grep', $state?->currentCall()?->tool);
        self::assertSame(['Read src/A.php', 'Grep "Foo"', 'found the bug'], BackgroundRunProjection::of($registry)->recentLines($id));
    }

    public function testTheRunFinishesWhenItsSessionSettlesWithTheOutcomeItsLogRecorded(): void
    {
        $id = self::sessionId();
        $supervisor = $this->supervisorWith($id);
        $log = $this->log($id, 'subagent_3_cc');
        $log->toolCall('c1', 'Bash', ['command' => 'make']);
        $registry = $this->registry();
        $this->sync($registry, $supervisor);

        $log->status('complete', SubAgentActivity::OUTCOME_COMPLETE, null);
        $this->sync($registry, $supervisor);
        self::assertTrue($registry->get($id)?->isRunning(), 'the log ending is not the result: the session still runs');

        $supervisor->addSession($supervisor->session($id)->withStatus(BackgroundSessionStatus::Completed));
        $this->sync($registry, $supervisor);

        $state = $registry->get($id);
        self::assertTrue($state?->isFinished());
        self::assertSame(SubAgentActivity::OUTCOME_COMPLETE, $state?->outcome);
        self::assertFalse(BackgroundRunProjection::of($registry)->follows($id));
    }

    /** A process that stopped giving signs of life must not keep the screen ticking for good. */
    public function testAStalledRunStopsDrivingTheClockUntilItComesBack(): void
    {
        $task = self::sessionId();
        $workflow = self::sessionId();
        $supervisor = $this->supervisorWith($task);
        $supervisor->addSession(self::session($workflow, tags: ['workflow', 'workflow-run:wf-9', 'parent:' . self::PARENT]));
        $registry = $this->registry();
        $poll = function () use ($registry, $supervisor): void {
            $this->sync($registry, $supervisor);
            WorkflowRunProjection::of($registry)->sync($registry, $supervisor);
        };
        $poll();
        self::assertTrue($registry->hasRunGoing());

        $supervisor->addSession($supervisor->session($task)->withStatus(BackgroundSessionStatus::Stalled));
        $poll();
        self::assertTrue($registry->hasRunGoing(), 'the workflow still works');
        $supervisor->addSession($supervisor->session($workflow)->withStatus(BackgroundSessionStatus::Stalled));
        $poll();
        self::assertFalse($registry->hasRunGoing());
        self::assertFalse($registry->get($task)?->isFinished(), 'it is not over either');

        $supervisor->addSession($supervisor->session($task)->withStatus(BackgroundSessionStatus::Running));
        $poll();
        self::assertTrue($registry->hasRunGoing(), 'a sign of life starts it again');
    }

    public function testAStoppedSessionWithNoLogStatusEndsCancelled(): void
    {
        $id = self::sessionId();
        $supervisor = $this->supervisorWith($id);
        $registry = $this->registry();
        $this->sync($registry, $supervisor);
        self::assertTrue($registry->get($id)?->isRunning(), 'a run shows before its log exists');

        $supervisor->addSession($supervisor->session($id)->withStatus(BackgroundSessionStatus::Stopped));
        $this->sync($registry, $supervisor);

        self::assertSame(SubAgentActivity::OUTCOME_CANCELLED, $registry->get($id)?->outcome);
    }

    /** A daemon that was killed cannot say which messages it never read: the parent agent's count as well. */
    public function testAKilledRunsLogNamesTheMessagesItDidNotRead(): void
    {
        $id = self::sessionId();
        $supervisor = $this->supervisorWith($id);
        $log = $this->log($id, 'subagent_9_ff');
        $log->toolCall('c1', 'Bash', ['command' => 'vendor/bin/phpunit']);
        $registry = $this->registry();
        $this->sync($registry, $supervisor);
        $inbox = AgentInbox::forSession($id, null, $this->cards);
        $message = $inbox?->send('subagent_9_ff', AgentMessage::fromParent('only the docs'));

        $supervisor->addSession($supervisor->session($id)->withStatus(BackgroundSessionStatus::Stopped));
        $this->sync($registry, $supervisor);

        $last = array_slice(AgentTranscriptTail::readAll($log->path()), -1)[0];
        self::assertSame(['inbox', $message?->msgId], [$last['status'] ?? null, $last['msgId'] ?? null]);
        self::assertSame([], $inbox?->unread('subagent_9_ff'));
    }

    /**
     * A daemon killed at its time limit writes no status to its log, so the
     * run never settled its own card, which then read "running" (and "lost"
     * to the Subagents tool) for good. Its settle now writes the outcome its
     * session gave; a card the run settled itself is left as it is.
     */
    public function testATimedOutRunWithNoLogStatusSettlesItsCard(): void
    {
        $id = self::sessionId();
        $supervisor = $this->supervisorWith($id);
        $log = $this->log($id, 'subagent_9_ff');
        $log->toolCall('c1', 'Bash', ['command' => 'vendor/bin/phpunit']);
        AgentRunCards::recordRun(self::PARENT, ['runId' => 'subagent_9_ff', 'agent' => 'coder', 'parent' => 'main', 'inboxSession' => $id, 'background' => $id, 'status' => AgentRunCards::STATUS_RUNNING], $this->cards);
        $registry = $this->registry();
        $this->sync($registry, $supervisor);

        $supervisor->addSession($supervisor->session($id)->withStatus(BackgroundSessionStatus::TimedOut));
        $this->sync($registry, $supervisor);

        $card = AgentRunCards::runs(self::PARENT, $this->cards)[0] ?? null;
        self::assertSame(SubAgentActivity::OUTCOME_FAILED, $card['status'] ?? null, 'the card says how the run ended');
        self::assertGreaterThan(0, $card['finishedAt'] ?? 0);
        self::assertSame(SubAgentActivity::OUTCOME_FAILED, $registry->get($id)?->outcome);
    }

    /** `/bg` and `/fork` are their own agent: the log to follow is `main`'s, not one of their sub-agents'. */
    public function testABgOrForkSessionIsFollowedThroughItsOwnLog(): void
    {
        $registry = $this->registry();
        foreach (['bg' => [], 'fork' => ['fork', 'session:copy-1']] as $name => $tags) {
            $id = self::sessionId();
            $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
            $supervisor->addSession(self::session($id, tags: [...$tags, 'parent:' . self::PARENT]));
            $this->log($id, 'a_sub_agent')->toolCall('c9', 'Read', ['file_path' => 'x']);
            $this->sync($registry, $supervisor);
            self::assertSame('', BackgroundRunProjection::of($registry)->runIdOf($id), 'its own log is not there yet');

            $own = $this->log($id, AgentRunCards::MAIN);
            $own->toolCall('c1', 'Bash', ['command' => 'make']);
            $this->sync($registry, $supervisor);

            $state = $registry->get($id);
            self::assertSame([$name, self::PARENT, $own->path()], [$state?->name, $state?->parentSessionId, $state?->transcriptLog]);
            self::assertSame(['Bash make'], BackgroundRunProjection::of($registry)->recentLines($id));
            self::assertSame(AgentRunCards::MAIN, BackgroundRunProjection::of($registry)->runIdOf($id));
        }
    }

    /**
     * A resumed run writes on in the log of the run it continues, which lies
     * under another session: its own directory then has only its sub-agents'.
     */
    public function testAResumedRunIsFollowedInTheLogItsCardNamesFromWhereItBegan(): void
    {
        $id = self::sessionId();
        $supervisor = $this->supervisorWith($id);
        $earlier = $this->log(self::PARENT, 'subagent_1_old');
        $earlier->toolCall('c1', 'Read', ['file_path' => 'old.php']);
        $earlier->status('cancelled', SubAgentActivity::OUTCOME_CANCELLED, 'stopped');
        clearstatcache();
        $from = (int) filesize($earlier->path());
        $this->log($id, 'a_sub_agent')->toolCall('c9', 'Grep', ['pattern' => 'x']);
        $earlier->toolCall('c2', 'Bash', ['command' => 'make']);
        $this->card($id, 'subagent_2_new', ['log' => $earlier->path(), 'logFrom' => $from]);
        $registry = $this->registry();

        $this->sync($registry, $supervisor);

        self::assertSame($earlier->path(), $registry->get($id)?->transcriptLog);
        self::assertSame(['Bash make'], BackgroundRunProjection::of($registry)->recentLines($id), 'not what the run before it did');
        self::assertSame('subagent_2_new', BackgroundRunProjection::of($registry)->runIdOf($id), 'its mailbox goes by its own id');
        $supervisor->addSession($supervisor->session($id)->withStatus(BackgroundSessionStatus::Completed));
        $this->sync($registry, $supervisor);
        self::assertSame(SubAgentActivity::OUTCOME_COMPLETE, $registry->get($id)?->outcome, 'the earlier end is not this one\'s');
    }

    public function testACardCannotPointAtAFileThatIsNoTranscript(): void
    {
        $id = self::sessionId();
        $supervisor = $this->supervisorWith($id);
        file_put_contents($this->root . '/private.jsonl', '{"t":"assistant","text":"secret"}' . "\n");
        $this->card($id, 'subagent_1', ['log' => $this->root . '/private.jsonl']);
        $registry = $this->registry();

        $this->sync($registry, $supervisor);

        self::assertNull($registry->get($id)?->transcriptLog);
        self::assertSame([], BackgroundRunProjection::of($registry)->recentLines($id));
    }

    public function testAFinishedRunKeepsTheIdThatContinuesIt(): void
    {
        $id = self::sessionId();
        $supervisor = $this->supervisorWith($id);
        $log = $this->log($id, 'subagent_1');
        $log->toolCall('c1', 'Bash', ['command' => 'make']);
        $this->card($id, 'subagent_1', ['log' => $log->path()]);
        $registry = $this->registry();
        $this->sync($registry, $supervisor);

        // The run writes the id as it ends, and a dropped message is no end.
        $log->status('complete', SubAgentActivity::OUTCOME_COMPLETE, null);
        $log->append(SubAgentTranscriptLog::T_STATUS, ['status' => 'inbox', 'outcome' => 'dropped a message', 'error' => 'too late']);
        AgentRunCards::updateRun(self::PARENT, 'subagent_1', static fn (array $card): array => ['resumeId' => '0123456789abcdef', 'status' => 'complete'] + $card, $this->cards);
        $supervisor->addSession($supervisor->session($id)->withStatus(BackgroundSessionStatus::Completed));
        $this->sync($registry, $supervisor);

        $state = $registry->get($id);
        self::assertSame([SubAgentActivity::OUTCOME_COMPLETE, null, '0123456789abcdef'], [$state?->outcome, $state?->error, $state?->resumeId]);
    }

    public function testALongLogIsCaughtUpABoundedSliceAtATime(): void
    {
        $id = self::sessionId();
        $supervisor = $this->supervisorWith($id);
        $log = $this->log($id, 'subagent_4_dd');
        $calls = 0;
        do {
            $log->toolCall('c' . $calls, 'Bash', ['command' => str_repeat('x', 400)]);
            $calls++;
            clearstatcache();
        } while (filesize($log->path()) < 3 * BackgroundRunProjection::MAX_BYTES_PER_POLL);
        $registry = $this->registry();

        $this->sync($registry, $supervisor);
        $first = $registry->get($id)?->toolCount ?? 0;
        self::assertGreaterThan(0, $first);
        self::assertLessThan($calls, $first, 'one poll reads one bounded slice');

        for ($i = 0; $i < 5; $i++) {
            $this->sync($registry, $supervisor);
        }
        self::assertSame($calls, $registry->get($id)?->toolCount, 'later polls catch up, each call counted once');
    }

    public function testAWorkflowRunShowsInTheStripUnderItsParentSession(): void
    {
        $id = self::sessionId();
        $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        $supervisor->addSession(self::session($id, tags: ['workflow', 'workflow-run:wf-1', 'parent:' . self::PARENT]));
        $registry = $this->registry();

        self::assertTrue(WorkflowRunProjection::of($registry)->sync($registry, $supervisor));

        $state = $registry->get($id);
        self::assertNotNull($state);
        self::assertTrue($state->isBackground());
        self::assertTrue($state->isRunning());
        self::assertSame('workflow', $state->name);
        self::assertSame('Port it (@coder)', $state->description);
        self::assertSame(self::PARENT, $state->parentSessionId);
        self::assertSame('', $state->transcriptLog);
        self::assertNull($state->currentCall());
        self::assertSame(
            [$id],
            array_map(static fn (AgentLiveState $s): string => $s->id, AgentStrip::itemsFor($registry, [], self::PARENT)),
        );
        self::assertSame(0, WorkflowRunProjection::of($registry)->reads());
        self::assertFalse(
            WorkflowRunProjection::of($registry)->sync($registry, $supervisor),
            'an active run folds once; later polls add nothing',
        );
    }

    /** A run belongs to the conversation that started it while that is open, else to one that is, and stays with it. */
    public function testARunIsShownInOneOpenConversation(): void
    {
        foreach ([['bg'], ['workflow', 'workflow-run:wf-1']] as $tags) {
            $id = self::sessionId();
            $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
            $supervisor->addSession(self::session($id, tags: [...$tags, 'parent:' . self::PARENT]));
            $registry = $this->registry();
            $shown = function (array $open, ?string $current) use ($registry, $supervisor, $id): ?string {
                BackgroundRunProjection::of($registry)->sync($registry, $supervisor, $open, $current, $this->logs, $this->cards);
                WorkflowRunProjection::of($registry)->sync($registry, $supervisor, $open, $current);

                return $registry->get($id)?->parentSessionId;
            };

            self::assertSame(self::PARENT, $shown(['one', self::PARENT], 'one'), 'its own tab is open beside this one');
            self::assertSame('one', $shown(['one', 'two'], 'one'), 'that tab was closed');
            self::assertSame('one', $shown(['one', 'two'], 'two'), 'a look at another tab does not move it');
            self::assertSame('two', $shown(['two'], 'two'));
            self::assertSame(self::PARENT, $shown(['two', self::PARENT], 'two'));
            self::assertSame(self::PARENT, $shown([], null), 'a host shows each only where it was started');
        }
        self::assertSame('two', RunHome::of(null, null, ['one', 'two'], 'two'), 'a schedule names no conversation');
        self::assertNull(RunHome::of(null, null, [], null));
    }

    public function testAWorkflowRowFollowsItsStagesFromTheRunsJournal(): void
    {
        $id = self::sessionId();
        $journal = WorkflowProgressJournal::at($this->root . '/plan-00000001-1' . WorkflowProgressJournal::SUFFIX);
        $journal->runStarted('plan-00000001-1', 'demo', ['scan', 'fix']);
        $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        $supervisor->addSession(self::session($id, tags: ['workflow', 'workflow-run:plan-00000001-1', 'workflow-journal:' . $journal->path(), 'parent:' . self::PARENT]));
        $registry = $this->registry();
        $projection = WorkflowRunProjection::of($registry);
        self::assertTrue($projection->sync($registry, $supervisor));

        $journal->stage('scan', 'started');
        $journal->agentStarted('scan-1', 'coder');
        self::assertTrue($projection->sync($registry, $supervisor), 'a stage that moved is a new frame');
        self::assertSame('Port it (@coder) · scan 1/2 · 1 running', $registry->get($id)?->description);
        self::assertSame('scan 1/2 · 1 running', \SugarCraft\Code\Tui\WorkflowChip::progressText($projection->progress()[$id]['progress']));

        $journal->agentSettled('scan-1', 'coder', 'completed', 2500, 0.01);
        $journal->stage('scan', 'completed');
        $journal->stage('fix', 'started');
        self::assertTrue($projection->sync($registry, $supervisor));
        self::assertSame('Port it (@coder) · fix 2/2 · 2.5k tokens', $registry->get($id)?->description);
        self::assertSame(2500, $registry->get($id)?->tokensUsed);

        self::assertFalse($projection->sync($registry, $supervisor), 'an unchanged journal adds nothing');
        self::assertGreaterThan(0, $projection->reads());
    }

    public function testAJournalTagOutsideTheRunRecordShapeIsNotFollowed(): void
    {
        self::assertNull(WorkflowRunProjection::journalPath(['workflow-journal:relative/x.progress.jsonl']));
        self::assertNull(WorkflowRunProjection::journalPath(['workflow-journal:/tmp/../etc/x.progress.jsonl']));
        self::assertNull(WorkflowRunProjection::journalPath(['workflow-journal:/etc/passwd']));
        self::assertSame('/tmp/a/plan-1.progress.jsonl', WorkflowRunProjection::journalPath(['workflow', 'workflow-journal:/tmp/a/plan-1.progress.jsonl']));
    }

    public function testAWorkflowRunEndsCancelledWhenItsSessionStops(): void
    {
        $id = self::sessionId();
        $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        $supervisor->addSession(self::session($id, tags: ['workflow', 'workflow-run:wf-2', 'parent:' . self::PARENT]));
        $registry = $this->registry();
        WorkflowRunProjection::of($registry)->sync($registry, $supervisor);

        $supervisor->addSession($supervisor->session($id)->withStatus(BackgroundSessionStatus::Stopped));
        self::assertTrue(WorkflowRunProjection::of($registry)->sync($registry, $supervisor));

        $state = $registry->get($id);
        self::assertTrue($state?->isFinished());
        self::assertSame(SubAgentActivity::OUTCOME_CANCELLED, $state?->outcome);
        self::assertFalse(WorkflowRunProjection::of($registry)->follows('wf-2'));
        self::assertFalse(WorkflowRunProjection::of($registry)->sync($registry, $supervisor));
    }

    public function testAWorkflowRunEndsCompleteOrFailedWithItsSession(): void
    {
        $registry = $this->registry();
        $done = self::sessionId();
        $bad = self::sessionId();
        $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        $supervisor->addSession(self::session($done, tags: ['workflow', 'workflow-run:wf-3', 'parent:' . self::PARENT]));
        $supervisor->addSession(self::session($bad, tags: ['workflow', 'workflow-run:wf-4', 'parent:' . self::PARENT]));
        WorkflowRunProjection::of($registry)->sync($registry, $supervisor);

        $supervisor->addSession($supervisor->session($done)->withStatus(BackgroundSessionStatus::Completed));
        $supervisor->addSession($supervisor->session($bad)->withStatus(BackgroundSessionStatus::Failed));
        self::assertTrue(WorkflowRunProjection::of($registry)->sync($registry, $supervisor));

        self::assertSame(SubAgentActivity::OUTCOME_COMPLETE, $registry->get($done)?->outcome);
        self::assertSame(SubAgentActivity::OUTCOME_FAILED, $registry->get($bad)?->outcome);
    }

    public function testAWorkflowProjectionIgnoresSessionsThatAreNotRuns(): void
    {
        $registry = $this->registry();
        $task = self::sessionId();
        $bare = self::sessionId();
        $plain = self::sessionId();
        $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        $supervisor->addSession(self::session($task, tags: ['task', 'agent:coder']));
        $supervisor->addSession(self::session($bare, tags: ['workflow']));
        $supervisor->addSession(self::session($plain, tags: ['bg']));

        self::assertFalse(WorkflowRunProjection::of($registry)->sync($registry, $supervisor));
        self::assertNull($registry->get($task));
        self::assertNull($registry->get($bare));
        self::assertNull($registry->get($plain));
    }

    private function sync(AgentLiveRegistry $registry, BackgroundSupervisor $supervisor): bool
    {
        return BackgroundRunProjection::of($registry)->sync($registry, $supervisor, [self::PARENT], 'fallback-session', $this->logs, $this->cards);
    }

    private function registry(): AgentLiveRegistry
    {
        return AgentLiveRegistry::new(fn (): float => $this->clock += 1.0);
    }

    private function supervisorWith(string $id): BackgroundSupervisor
    {
        $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        $supervisor->addSession(self::session($id));

        return $supervisor;
    }

    /** @param array<string, mixed> $more */
    private function card(string $id, string $runId, array $more): void
    {
        AgentRunCards::recordRun(self::PARENT, ['runId' => $runId, 'agent' => 'coder', 'parent' => 'main', 'inboxSession' => $id, 'background' => $id] + $more, $this->cards);
    }

    private function log(string $id, string $runId): SubAgentTranscriptLog
    {
        return SubAgentTranscriptLog::forRun($id, $runId, $this->logs);
    }

    private static function sessionId(): string
    {
        return 'sess_20261216222328_' . bin2hex(random_bytes(4));
    }

    /**
     * @param list<string> $tags
     */
    private static function session(string $id, array $tags = ['task', 'agent:coder']): BackgroundSession
    {
        return new BackgroundSession(
            id: $id,
            name: 'Port it (@coder)',
            agent: new Agent(name: 'coder', description: 'codes', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: false),
            task: 'port the renderer',
            workingDirectory: '/tmp',
            tags: $tags,
            status: BackgroundSessionStatus::Running,
        );
    }

    /**
     * The fold ships its wiring in the app, not only in the class:
     * projectBackgroundRuns() must consume WorkflowRunProjection right
     * after the task projection and before the linger stamps — delete the
     * hook there and the chips quietly lose every workflow row, which is
     * exactly how this feature would regress without a single red test.
     */
    public function testTheAppHookFoldsWorkflowRunsIntoTheLiveProjection(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 3) . '/src/App/App.php');
        $method = strpos($source, 'private function projectBackgroundRuns(): void');
        $tasks = strpos($source, 'BackgroundRunProjection::of($registry)');
        $workflows = strpos($source, 'WorkflowRunProjection::of($registry)');
        $linger = strpos($source, 'AgentLinger::of($tab->agentLive())');

        self::assertIsInt($method, 'projectBackgroundRuns() is the fold\'s only consumer');
        self::assertIsInt($tasks);
        self::assertIsInt($workflows, 'the app never folds workflow runs; the live strip and chips are blind to daemon plans');
        self::assertIsInt($linger);
        self::assertGreaterThan($method, $tasks, 'the task projection must be consumed inside projectBackgroundRuns()');
        self::assertGreaterThan($tasks, $workflows, 'the workflow fold must ride right behind the task fold');
        self::assertLessThan($linger, $workflows, 'workflow rows must reach the registry before the tabs linger-stamp');
    }
}
