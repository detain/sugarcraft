<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host\Runs;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Host\Runs\RunAddress;
use SugarCraft\Code\Host\Runs\RunMessenger;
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

    public function testACommandAndAStepThatIsOverTakeNoMessage(): void
    {
        $messenger = $this->messenger();

        $command = $messenger->addressOfStep($this->root . '/runs', self::RUN, self::step(kind: WorkflowStep::KIND_COMMAND));
        $over = $messenger->addressOfStep($this->root . '/runs', self::RUN, self::step(status: WorkflowStep::COMPLETED));

        self::assertSame([RunAddress::COMMAND, RunAddress::FINISHED], [$command->refusal, $over->refusal]);
        self::assertSame(Lang::t('host.runs.refused.command'), $command->reason());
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

    private static function step(string $kind = WorkflowStep::KIND_AGENT, string $status = WorkflowStep::RUNNING): WorkflowStep
    {
        return new WorkflowStep('step-1', 'agent_1', new StepLabel('build'), kind: $kind, status: $status);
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
