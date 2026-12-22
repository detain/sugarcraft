<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host\Runs;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\Live\AgentRunCards;
use SugarCraft\Code\Agents\Live\BackgroundRunProjection;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Host\Runs\RunAddress;
use SugarCraft\Code\Host\Runs\RunMessenger;
use SugarCraft\Code\Host\Runs\RunOutlook;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Workflows\StepLabel;
use SugarCraft\Code\Workflows\WorkflowRunLease;
use SugarCraft\Code\Workflows\WorkflowStep;

/**
 * Whose mailbox a message to a run on screen goes to, and whether the run can
 * tell that the user wrote it. The terminal and the server both ask here.
 */
final class RunMessengerTest extends TestCase
{
    private const RUN = 'plan-0123abcd-1';

    private const DAEMON = 'sess_20261222000000_abcd1234';

    private string $root;

    private BackgroundSupervisor $supervisor;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/cc_run_messenger_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/runs', 0o700, true);
        $this->supervisor = new BackgroundSupervisor(tempRoot: $this->root);
    }

    protected function tearDown(): void
    {
        self::remove($this->root);
    }

    public function testARunOfTheTurnReadsTheConversationsMailbox(): void
    {
        $registry = $this->registry('subagent_1', SubAgentActivity::OP_STARTED);

        $address = $this->messenger()->addressOf($registry, $registry->get('subagent_1') ?? self::fail(), 'conversation');
        $address->send('look at the cookie');

        self::assertTrue($address->asUser && $address->takesControls);
        self::assertSame(['user:look at the cookie'], $this->read('conversation', 'subagent_1', AgentInbox::launchKey()));
    }

    public function testAFinishedRunIsContinuedByItsResumeIdAndRefusedWithoutOne(): void
    {
        $registry = $this->registry('kept', SubAgentActivity::OP_FINISHED, '0123456789abcdef');
        $registry->apply(self::frame('gone', SubAgentActivity::OP_FINISHED));
        $messenger = $this->messenger();

        self::assertSame('0123456789abcdef', $messenger->addressOf($registry, $registry->get('kept') ?? self::fail(), 'conversation')->resumeId);
        $gone = $messenger->addressOf($registry, $registry->get('gone') ?? self::fail(), 'conversation');
        self::assertSame(Lang::t('host.runs.refused.finished'), $gone->reason());
        self::assertFalse($gone->accepts());
        $this->expectException(\LogicException::class);
        $gone->send('hello');
    }

    /** What the box says before a message is written is what becomes of it. */
    public function testTheOutlookSaysWhatTheSendWouldDoAndWritesNothing(): void
    {
        $running = $this->registry('subagent_1', SubAgentActivity::OP_STARTED);
        $over = $this->registry('subagent_1', SubAgentActivity::OP_FINISHED);
        $kept = $this->registry('subagent_1', SubAgentActivity::OP_FINISHED, 'resume-1');
        $narrated = $this->registry('workflow-4711-call_1', SubAgentActivity::OP_STARTED);
        $starting = $this->registry(self::DAEMON, SubAgentActivity::OP_STARTED);
        $says = fn (AgentLiveRegistry $registry, ?string $session = 'conversation'): RunOutlook => $this->messenger()->outlook($registry, array_values($registry->all())[0], $session);

        self::assertEquals(RunOutlook::read(true), $says($running));
        self::assertEquals(RunOutlook::continues(), $says($kept));
        self::assertSame(Lang::t('host.runs.refused.no_mailbox'), $says($running, null)->reason);
        self::assertSame(Lang::t('host.runs.refused.finished'), $says($over)->reason);
        self::assertSame(Lang::t('host.runs.refused.starting'), $says($starting)->reason);
        // The row of the tool is there before its run has an id: a message would reach nobody.
        self::assertSame(Lang::t('host.runs.refused.workflow'), $says($narrated)->reason);
        self::assertSame(RunAddress::WORKFLOW, $this->messenger()->addressOf($narrated, $narrated->get('workflow-4711-call_1') ?? self::fail(), 'conversation')->refusal);
        self::assertSame([], glob($this->root . '/boxes/*') ?: []);
    }

    /** A run's steps verify the user by the run, so the daemon that resumes it still can. */
    public function testAStepOfADaemonsRunIsWrittenToWithTheRunsKey(): void
    {
        $this->daemon(startedHere: true);

        $address = $this->messenger()->addressOfStep($this->root . '/runs', self::RUN, self::step());
        $address->send('only the docs');

        self::assertTrue($address->asUser);
        self::assertFalse($address->takesControls, 'a step has no pause of its own');
        self::assertSame(['user:only the docs'], $this->read(self::RUN, 'step-1', AgentInbox::daemonKey(WorkflowRunProjection::RUN_TAG_PREFIX . self::RUN)));
    }

    public function testAStepOfAnEarlierLaunchsDaemonIsWrittenToAsTheMainAgent(): void
    {
        $this->daemon(startedHere: false);

        $address = $this->messenger()->addressOfStep($this->root . '/runs', self::RUN, self::step());
        $address->send('only the docs');

        self::assertFalse($address->asUser);
        self::assertSame(['parent:only the docs'], $this->read(self::RUN, 'step-1', str_repeat('k', 32)));
    }

    public function testAStepOfARunThisProcessDrivesHasTheLaunchKey(): void
    {
        WorkflowRunLease::acquire($this->root . '/runs', self::RUN);
        try {
            $this->messenger()->addressOfStep($this->root . '/runs', self::RUN, self::step())->send('only the docs');
        } finally {
            WorkflowRunLease::release($this->root . '/runs', self::RUN);
        }

        self::assertSame(['user:only the docs'], $this->read(self::RUN, 'step-1', AgentInbox::launchKey()));
    }

    /** The box of a step says what sending to it does. */
    public function testTheOutlookOfAStepIsWhatTheSendDoes(): void
    {
        $says = fn (WorkflowStep $step): RunOutlook => $this->messenger()->outlookOfStep($this->root . '/runs', self::RUN, $step);

        self::assertEquals(RunOutlook::read(false), $says(self::step()));
        WorkflowRunLease::acquire($this->root . '/runs', self::RUN);
        try {
            self::assertEquals(RunOutlook::read(true), $says(self::step()));
        } finally {
            WorkflowRunLease::release($this->root . '/runs', self::RUN);
        }
        $over = static fn (string $status): WorkflowStep => new WorkflowStep('step-1', 'agent-1', new StepLabel('build'), status: $status);
        self::assertSame(Lang::t('host.runs.refused.finished'), $says($over(WorkflowStep::COMPLETED))->reason);
        self::assertSame(Lang::t('host.runs.refused.finished'), $says($over(WorkflowStep::INTERRUPTED))->reason, 'cancelled: there is no record to resume');
        @mkdir($this->root . '/runs', 0o700, true);
        file_put_contents($this->root . '/runs/' . self::RUN . '.json', json_encode(['workflowId' => self::RUN]));
        self::assertSame(Lang::t('host.runs.step_stopped'), $says($over(WorkflowStep::INTERRUPTED))->reason);
    }

    /**
     * A lease that does not name our key: of another launch, of one that said
     * nothing about it, of a process that is gone; and no lease at all.
     */
    public function testAStepOfARunNobodyShowsToBeOursIsWrittenToAsTheMainAgent(): void
    {
        $lease = WorkflowRunLease::pathFor($this->root . '/runs', self::RUN);
        WorkflowRunLease::acquire($this->root . '/runs', self::RUN);
        $ours = json_decode((string) file_get_contents($lease), true);
        self::assertSame(AgentInbox::keyId(AgentInbox::launchKey()), $ours['inboxKeyId']);

        foreach ([
            ['inboxKeyId' => AgentInbox::keyId(random_bytes(32))] + $ours,
            array_diff_key($ours, ['inboxKeyId' => true]),
            ['pid' => 0] + $ours,
            [],
        ] as $n => $stamp) {
            file_put_contents($lease, json_encode($stamp));
            $address = $this->messenger()->addressOfStep($this->root . '/runs', self::RUN, self::step());
            self::assertTrue($address->accepts());
            self::assertFalse($address->asUser, 'lease ' . $n);
        }
        unlink($lease);
        self::assertFalse($this->messenger()->addressOfStep($this->root . '/runs', self::RUN, self::step())->asUser, 'no lease');
    }

    public function testACommandAndAStepThatIsOverTakeNoMessage(): void
    {
        $messenger = $this->messenger();

        $command = $messenger->addressOfStep($this->root . '/runs', self::RUN, self::step(kind: WorkflowStep::KIND_COMMAND));
        $over = $messenger->addressOfStep($this->root . '/runs', self::RUN, self::step(status: WorkflowStep::COMPLETED));

        $unrecorded = $messenger->addressOfStep($this->root . '/runs', self::RUN, self::step(transcript: null));

        self::assertSame([RunAddress::COMMAND, RunAddress::FINISHED, RunAddress::NO_MAILBOX], [$command->refusal, $over->refusal, $unrecorded->refusal]);
        self::assertSame(Lang::t('host.runs.refused.command'), $command->reason());
    }

    public function testASessionThatIsItsOwnAgentReadsMessagesWhileItWorksAndSaysWhereItWentAfterwards(): void
    {
        $registry = AgentLiveRegistry::new();
        $ids = ['bg' => 'sess_20261222000000_aaaa0001', 'fork' => 'sess_20261222000000_aaaa0002'];
        foreach ($ids as $name => $id) {
            $this->supervisor->addSession(self::session($id, $name === 'fork' ? ['session:conversation'] : []));
        }
        $logs = $this->root . '/logs';
        foreach ($ids as $id) {
            SubAgentTranscriptLog::forRun($id, AgentRunCards::MAIN, $logs)->user('do it');
        }
        $sync = fn (): bool => BackgroundRunProjection::of($registry)->sync($registry, $this->supervisor, [], 'conversation', $logs, $this->root . '/boxes');
        $sync();

        $address = $this->messenger()->addressOf($registry, $registry->get($ids['bg']) ?? self::fail(), 'conversation');
        self::assertSame([true, AgentRunCards::MAIN, false], [$address->accepts(), $address->agentId, $address->takesControls]);
        self::assertSame(Lang::t('host.runs.no_controls'), $address->controlRefusal('pause'));

        foreach ($ids as $id) {
            $this->supervisor->addSession(self::session($id, [], BackgroundSessionStatus::Completed));
        }
        $sync();
        self::assertSame(
            [RunAddress::SESSION_OVER, RunAddress::FORK_OVER],
            array_map(fn (string $id): ?string => $this->messenger()->addressOf($registry, $registry->get($id) ?? self::fail(), 'conversation')->refusal, array_values($ids)),
        );
    }

    private function messenger(): RunMessenger
    {
        return RunMessenger::new($this->supervisor, root: $this->root . '/boxes');
    }

    /** @return list<string> "<from>:<text>" of what an agent with $key reads */
    private function read(string $scope, string $agent, string $key): array
    {
        $messages = AgentInbox::forSession($scope, $key, $this->root . '/boxes')?->drain($agent) ?? [];

        return array_map(static fn (AgentMessage $m): string => $m->from . ':' . $m->text, $messages);
    }

    private function daemon(bool $startedHere): void
    {
        $tag = WorkflowRunProjection::RUN_TAG_PREFIX . self::RUN;
        $this->supervisor->addSession(new BackgroundSession(
            id: self::DAEMON,
            name: 'release',
            agent: new Agent(name: 'workflow', description: '', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: false),
            task: 'release',
            workingDirectory: $this->root,
            tags: [$tag],
        ));
        (new \ReflectionProperty(BackgroundSupervisor::class, 'sessionIpc'))->setValue($this->supervisor, [self::DAEMON => [
            'socketPath' => '', 'bufferPath' => '', 'pid' => (int) getmypid(),
            'inboxKeyId' => AgentInbox::keyId($startedHere ? AgentInbox::daemonKey($tag) : random_bytes(32)),
        ]]);
    }

    /** @param list<string> $tags */
    private static function session(string $id, array $tags, BackgroundSessionStatus $status = BackgroundSessionStatus::Running): BackgroundSession
    {
        return new BackgroundSession(
            id: $id,
            name: 'job',
            agent: new Agent(name: 'coder', description: '', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: false),
            task: 'do it',
            workingDirectory: '/',
            status: $status,
            tags: $tags,
        );
    }

    private function registry(string $id, string $op, ?string $resumeId = null): AgentLiveRegistry
    {
        $registry = AgentLiveRegistry::new();
        $registry->apply(self::frame($id, $op, $resumeId));

        return $registry;
    }

    private static function frame(string $id, string $op, ?string $resumeId = null): SubAgentActivity
    {
        return new SubAgentActivity($op, $id, 'explore', 'look', 1, '', 0, 0.0, resumeId: $resumeId);
    }

    private static function step(string $kind = WorkflowStep::KIND_AGENT, string $status = WorkflowStep::RUNNING, ?string $transcript = '/logs/run/step-1.jsonl'): WorkflowStep
    {
        return new WorkflowStep('step-1', 'agent_1', new StepLabel('build'), kind: $kind, status: $status, transcript: $transcript);
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
                self::remove($path . '/' . $entry);
            }
            @rmdir($path);

            return;
        }
        @unlink($path);
    }
}
