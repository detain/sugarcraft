<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Commands;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Commands\TasksCommand;
use SugarCraft\Code\Host\Commands\CommandContext;
use SugarCraft\Code\Host\Commands\CommandResult;
use SugarCraft\Code\Lang;

/**
 * `/tasks` (#3): the list of background work, its tail and stop verbs, and the
 * read-only judgement the session gate applies. A session with nothing running
 * answers the empty line; the verbs answer their usage line without a registry.
 */
final class TasksCommandTest extends TestCase
{
    private function slash(string $text): CommandResult
    {
        return (new TasksCommand())->run(CommandContext::new(sessionId: 'ses_probe'), $text);
    }

    public function testBareTasksWithNothingRunningSaysSo(): void
    {
        $result = $this->slash('/tasks');

        self::assertSame(Lang::t('host.tasks.none'), $this->replyText($result));
    }

    public function testTheVerbsAnswerTheirUsageWithoutARegistry(): void
    {
        $tail = $this->slash('/tasks tail');
        $stop = $this->slash('/tasks stop');

        self::assertSame(Lang::t('host.shells.usage'), $this->replyText($tail));
        self::assertSame(Lang::t('host.shells.usage'), $this->replyText($stop));
    }

    public function testAnUnknownVerbIsRefusedWithTheUsageLine(): void
    {
        self::assertSame(Lang::t('host.shells.usage'), $this->replyText($this->slash('/tasks frobnicate')));
    }

    public function testListAndTailAreTheReadOnlyVerbs(): void
    {
        self::assertTrue(TasksCommand::isReadOnlyVerb('list'));
        self::assertTrue(TasksCommand::isReadOnlyVerb('TAIL'));
        self::assertFalse(TasksCommand::isReadOnlyVerb('stop'), 'stop kills a live child, so a read-only window must refuse it');
    }

    /**
     * A session past its deadline has ended: `/tasks` shows it as ended, with
     * its final status — never as running, next to one that really is.
     */
    public function testATimedOutSessionIsListedAsEndedNotRunning(): void
    {
        $supervisor = new \SugarCraft\Code\Background\BackgroundSupervisor();
        $supervisor->addSession(self::session('sess_live', 'still going', \SugarCraft\Code\Background\BackgroundSessionStatus::Running));
        $supervisor->addSession(self::session('sess_late', 'ran out of time', \SugarCraft\Code\Background\BackgroundSessionStatus::TimedOut));

        $groups = TasksCommand::groups(null, $supervisor, null, null, 0.0);

        self::assertCount(2, $groups['sessions']);
        $rows = implode("\n", $groups['sessions']);
        self::assertMatchesRegularExpression('/sess_live · still going · running · /', $rows);
        $ended = Lang::t('host.tasks.ended_state', ['status' => 'timed_out']);
        self::assertStringContainsString('sess_late · ran out of time · ' . $ended . ' · ', $rows, 'a timed-out session is shown as settled');
        self::assertDoesNotMatchRegularExpression('/sess_late[^\n]*· running/', $rows);
    }

    /**
     * A background workflow run is its own group, named by its run id with the
     * stage it is on — not a bare session row, and not a second agent row.
     */
    public function testAWorkflowRunIsListedInItsOwnGroupWithItsStage(): void
    {
        $dir = sys_get_temp_dir() . '/cc-tasks-wf-' . bin2hex(random_bytes(5));
        mkdir($dir, 0o700);
        try {
            $journal = \SugarCraft\Code\Workflows\WorkflowProgressJournal::at($dir . '/plan-00000001-1.progress.jsonl');
            $journal->runStarted('plan-00000001-1', 'demo', ['scan', 'fix']);
            $journal->stage('scan', 'started');
            $supervisor = new \SugarCraft\Code\Background\BackgroundSupervisor(tempRoot: $dir);
            $supervisor->addSession(self::session('sess_plain', 'a plain run', \SugarCraft\Code\Background\BackgroundSessionStatus::Running));
            $supervisor->addSession(self::session('sess_wf', 'workflow: demo', \SugarCraft\Code\Background\BackgroundSessionStatus::Running, [
                'workflow',
                'workflow-run:plan-00000001-1',
                'workflow-journal:' . $journal->path(),
            ]));
            $agents = \SugarCraft\Code\Agents\Live\AgentLiveRegistry::new();
            \SugarCraft\Code\Agents\Live\WorkflowRunProjection::of($agents)->sync($agents, $supervisor);

            $groups = TasksCommand::groups(null, $supervisor, $agents, null, 0.0);

            self::assertSame(['shells', 'sessions', 'workflows', 'agents'], TasksCommand::KINDS);
            self::assertCount(1, $groups['workflows']);
            self::assertStringStartsWith('  ' . explode(' ', trim(Lang::t('host.tasks.workflow_row', ['id' => 'x', 'name' => '', 'progress' => '', 'session' => '', 'age' => ''])))[0] . ' plan-00000001-1 · demo · scan 1/2 · ', $groups['workflows'][0]);
            self::assertStringContainsString('sess_wf', $groups['workflows'][0]);
            self::assertCount(1, $groups['sessions'], 'the run is not listed again as a session');
            self::assertStringContainsString('sess_plain', $groups['sessions'][0]);
            self::assertSame([], $groups['agents'], 'nor again as an agent');
        } finally {
            @unlink($dir . '/plan-00000001-1.progress.jsonl');
            @rmdir($dir);
        }
    }

    /** @param list<string> $tags */
    private static function session(string $id, string $name, \SugarCraft\Code\Background\BackgroundSessionStatus $status, array $tags = []): \SugarCraft\Code\Background\BackgroundSession
    {
        return new \SugarCraft\Code\Background\BackgroundSession(
            id: $id,
            name: $name,
            agent: new \SugarCraft\Code\Agents\Agent(
                name: 'bg',
                description: 'probe',
                prompt: 'go',
                model: 'm',
                provider: 'p',
                tools: [],
                skillNames: [],
                hooks: [],
                isActive: true,
            ),
            task: 'go',
            workingDirectory: '/tmp',
            tags: $tags,
            status: $status,
        );
    }

    /** The text a reply carries. */
    private function replyText(CommandResult $result): string
    {
        // The echo of the typed command comes first; the answer is the last row.
        $rows = $result->rows;
        $last = end($rows);

        return $last === false ? '' : $last->content;
    }
}
