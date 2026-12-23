<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Workflows\ResumableRuns;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowFeedAttachment;
use SugarCraft\Code\Workflows\WorkflowLoadException;
use SugarCraft\Code\Workflows\WorkflowNotRunningException;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowStatus;

/** A saved workflow's run that ended without having done everything can be resumed, by its ID and by its name. */
#[CoversClass(ResumableRuns::class)]
#[CoversClass(WorkflowEngine::class)]
final class SavedRunResumeTest extends TestCase
{
    use DrivesPlansTrait;

    private const THREE = <<<'YAML'
        name: review
        stages:
          - {name: look, agent: coder, prompt: look around}
          - {name: judge, agent: coder, prompt: "judge {{look.output}}"}
          - {name: tell, agent: coder, prompt: "tell {{judge.output}}"}
        YAML;

    private function save(string $yaml, string $name = 'review'): void
    {
        file_put_contents($this->root . "/workflows/{$name}.yaml", $yaml);
    }

    /** @param array<string, mixed> $context */
    private function launch(string $name = 'review', array $context = [], ?WorkflowEngine $engine = null): WorkflowResult
    {
        $engine ??= $this->engine();

        return WorkflowFeedAttachment::around($engine, static fn (): WorkflowResult => $engine->run($name, $context), transcriptRoot: $this->root . '/transcripts');
    }

    private function goOn(string $identifier, ?WorkflowEngine $engine = null): WorkflowResult
    {
        $engine ??= $this->engine();
        file_put_contents($this->root . '/prompts', '');

        return WorkflowFeedAttachment::around($engine, static fn (): WorkflowResult => $engine->resume($identifier), transcriptRoot: $this->root . '/transcripts');
    }

    private function refusal(string $identifier): string
    {
        try {
            $this->goOn($identifier);
        } catch (WorkflowNotRunningException $e) {
            self::assertSame([], $this->prompts(), 'nothing was started');

            return $e->getMessage();
        }
        self::fail("'{$identifier}' was resumed");
    }

    /** @return list<string> the records on the disk, by file name */
    private function recordNames(): array
    {
        return array_map(static fn (string $file): string => basename($file, '.json'), glob($this->root . '/workflows/.running/*.json') ?: []);
    }

    /** The ID of a run that was killed as it reached $point; it is the only one so far. */
    private function killedIn(string $point): string
    {
        $this->childKilledAt(fn (): WorkflowResult => $this->launch(), $point);

        return $this->engine()->runToResume('review');
    }

    /** Let run $runId have been started in $directory, or say nothing of it, $ago seconds before it was. */
    private function move(string $runId, ?string $directory, int $ago = 0): void
    {
        $journal = WorkflowProgressJournal::pathFor($this->root . '/workflows/.running', $runId);
        $lines = explode("\n", (string) file_get_contents($journal));
        $first = json_decode($lines[0], true);
        $first['t'] -= $ago;
        unset($first['dir']);
        $lines[0] = (string) json_encode($directory === null ? $first : [...$first, 'dir' => $directory], JSON_UNESCAPED_SLASHES);
        file_put_contents($journal, implode("\n", $lines));
    }

    /** Let the journal of run $runId begin at $time. */
    private function begin(string $runId, float $time): void
    {
        $journal = WorkflowProgressJournal::pathFor($this->root . '/workflows/.running', $runId);
        $lines = explode("
", (string) file_get_contents($journal));
        $lines[0] = (string) json_encode(['t' => $time] + json_decode($lines[0], true), JSON_UNESCAPED_SLASHES);
        file_put_contents($journal, implode("
", $lines));
    }

    /** @return iterable<string, array{bool}> */
    public static function spellings(): iterable
    {
        yield 'by its ID' => [true];
        yield 'by its name' => [false];
    }

    #[DataProvider('spellings')]
    public function testAFailedRunGoesOnWithTheStageThatFailed(bool $byId): void
    {
        $this->save(self::THREE);
        $this->answers = ['look' => 'a leak', 'judge' => AgentStatus::Failed];
        $run = $this->launch();
        self::assertSame(WorkflowStatus::Failed, $run->status);
        self::assertSame(WorkflowStatus::Failed, $this->engine()->status($run->workflowId), 'another process can say so');

        $this->answers['judge'] = 'bad';
        $resumed = $this->goOn($byId ? $run->workflowId : 'review');

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['judge a leak', 'tell bad'], $this->prompts());
        self::assertSame($run->workflowId, $resumed->workflowId);
        self::assertSame(40, $resumed->totalTokens, 'the failed attempt was paid for too');
        self::assertCount(3, $resumed->stageResults);
        self::assertSame([], $this->recordNames(), 'it has done all it had to');
        $done = "{$run->workflowId} completed, so there is nothing left to do";
        self::assertSame("Workflow run {$done}", $this->refusal($run->workflowId));
        self::assertSame("The last run of 'review', {$run->workflowId}, completed, so there is nothing left to do", $this->refusal('review'));
        self::assertSame(WorkflowStatus::Completed, $this->engine()->status($run->workflowId));
    }

    public function testARunThatFailsAgainCanBeResumedAgain(): void
    {
        $this->save(self::THREE);
        $this->answers = ['tell' => AgentStatus::Failed];
        $runId = $this->launch()->workflowId;

        for ($again = 0; $again < 2; $again++) {
            self::assertSame(WorkflowStatus::Failed, $this->goOn($runId)->status);
            self::assertSame(['tell ok'], $this->prompts());
        }
        $this->answers = [];
        self::assertSame(WorkflowStatus::Completed, $this->goOn($runId)->status);
    }

    public function testACancelledRunCanBeResumed(): void
    {
        $this->save(self::THREE);
        $engine = $this->engine();
        $cancel = CancellationSource::new();
        $this->answers = ['judge' => static function () use ($cancel): string {
            $cancel->cancel();

            return 'bad';
        }];
        $run = WorkflowFeedAttachment::around($engine, static fn (): WorkflowResult => $engine->run('review', [], $cancel), transcriptRoot: $this->root . '/transcripts');
        self::assertSame(WorkflowStatus::Cancelled, $run->status);

        $this->answers = [];
        self::assertSame(WorkflowStatus::Completed, $this->goOn($run->workflowId)->status);
        self::assertSame(['judge ok', 'tell ok'], $this->prompts());
    }

    public function testAFinishedStageThatWasEditedRunsAgainWithAllThatFollow(): void
    {
        $this->save(self::THREE);
        $this->answers = ['look' => 'a leak', 'tell' => AgentStatus::Failed];
        $runId = $this->launch()->workflowId;

        $this->save(str_replace('judge {{look.output}}', 'judge again {{look.output}}', self::THREE));
        $this->answers['tell'] = 'told';

        self::assertSame(WorkflowStatus::Completed, $this->goOn($runId)->status);
        self::assertSame(['judge again a leak', 'tell ok'], $this->prompts());
    }

    public function testAStageThatIsSkippedThisTimeLeavesNoOldAnswer(): void
    {
        $this->save(self::THREE);
        $this->answers = ['judge' => 'the old word', 'tell' => AgentStatus::Failed];
        $runId = $this->launch()->workflowId;

        $this->save(str_replace('"judge {{look.output}}"}', '"judge {{look.output}}", when: {stage: look, contains: a leak}}', self::THREE));
        $this->answers = [];

        self::assertSame(WorkflowStatus::Completed, ($run = $this->goOn($runId))->status, (string) $run->firstFailure()?->error);
        self::assertCount(1, $this->prompts());
        self::assertStringNotContainsString('the old word', $this->prompts()[0]);
    }

    public function testTheItemsAMapHadFinishedAreKept(): void
    {
        $this->save(<<<'YAML'
            name: review
            stages:
              - name: fix
                type: map
                from: {context: files}
                steps:
                  - {name: do, agent: coder, prompt: "fix {{item}}"}
            YAML);
        $this->answers = ['fix b' => AgentStatus::Failed];
        $runId = $this->launch(context: ['files' => ['a', 'b', 'c']])->workflowId;
        self::assertSame(['fix a', 'fix b', 'fix c'], $this->prompts());

        $this->answers = [];
        self::assertSame(WorkflowStatus::Completed, $this->goOn($runId)->status);
        self::assertSame(['fix b'], $this->prompts());
    }

    public function testTheStagesAnIncludedWorkflowHadFinishedAreKept(): void
    {
        $this->save(str_replace('name: review', 'name: inner', self::THREE), 'inner');
        $this->save("name: review\nstages:\n  - {name: all, uses: inner}\n");
        $this->answers = ['tell' => AgentStatus::Failed];
        $runId = $this->launch()->workflowId;

        $this->answers = [];
        self::assertSame(WorkflowStatus::Completed, $this->goOn($runId)->status);
        self::assertSame(['tell ok'], $this->prompts());
    }

    public function testACompletedRunGoesOnOnlyWhenTheOptionalStageThatFailedIsEdited(): void
    {
        $plan = str_replace('"judge {{look.output}}"}', '"judge {{look.output}}", optional: true}', self::THREE);
        $this->save($plan);
        $this->answers = ['judge ok' => AgentStatus::Failed];
        $run = $this->launch();
        self::assertSame(WorkflowStatus::Completed, $run->status);
        $said = "Workflow run {$run->workflowId} completed, so there is nothing left to do: what failed in 'judge' was optional and is not tried again unless you edit the stage";
        self::assertSame($said, $this->refusal($run->workflowId));
        self::assertSame($said, $this->refusal('review'));
        self::assertFalse(ResumableRuns::canResume($this->root . '/workflows/.running', $run->workflowId, 'review'));

        $this->save(str_replace('"judge {{', '"judge gently {{', $plan));
        self::assertSame(WorkflowStatus::Completed, $this->goOn('review')->status);
        self::assertSame(['judge gently ok', 'tell ok'], $this->prompts());
        self::assertSame([], $this->recordNames());
    }

    public function testAResumeThatIsRefusedBeforeItStartsLosesNothing(): void
    {
        $this->save(self::THREE);
        $this->answers = ['judge' => AgentStatus::Failed];
        $runId = $this->launch()->workflowId;

        $this->save(str_replace('{name: tell, agent: coder', '{name: tell, preset: nobody', self::THREE));
        self::assertSame(WorkflowStatus::Failed, $this->goOn($runId)->status);
        self::assertSame([], $this->prompts());

        $this->save(self::THREE);
        $this->answers = [];
        self::assertSame(WorkflowStatus::Completed, $this->goOn($runId)->status);
        self::assertSame(['judge ok', 'tell ok'], $this->prompts());
    }

    public function testARunRefusedBeforeItsFirstStageIsNoRunToResume(): void
    {
        $this->save(str_replace('{name: tell, agent: coder', '{name: tell, preset: nobody', self::THREE));
        $runId = $this->launch()->workflowId;

        self::assertSame([], $this->recordNames());
        self::assertSame("Workflow run {$runId} failed and left no record to go on from, so start the workflow again", $this->refusal($runId));
        self::assertSame("The last run of 'review', {$runId}, failed and left no record to go on from, so start the workflow again", $this->refusal('review'));
    }

    public function testAnOldFailureIsNotTakenUpByNameOnceTheWorkflowHasRunAgain(): void
    {
        $this->save(self::THREE);
        $this->answers = ['judge' => AgentStatus::Failed];
        $old = $this->launch()->workflowId;
        $this->answers = [];
        $new = $this->launch()->workflowId;

        $said = $this->refusal('review');
        self::assertStringStartsWith("'review' was not resumed: the last run of it here, {$new}, completed. Name the run to go on with by its ID:\n- {$old}, started ", $said);
        self::assertStringEndsWith(', failed after 1 of 3 stages', $said);
        self::assertSame(WorkflowStatus::Completed, $this->engine()->status('review'), 'the old record is no answer for the last run');

        self::assertSame(WorkflowStatus::Completed, $this->goOn($old)->status);
    }

    public function testALaterRunInAnotherDirectoryDoesNotCount(): void
    {
        $this->save(self::THREE);
        $this->answers = ['judge' => AgentStatus::Failed];
        $here = $this->launch()->workflowId;
        $there = $this->launch()->workflowId;
        $this->move($there, '/somewhere/else');
        $this->answers = [];

        self::assertSame($here, $this->goOn('review')->workflowId);
    }

    public function testAFailureInAnotherDirectoryIsNamedButNotTakenUp(): void
    {
        $this->save(self::THREE);
        $this->answers = ['judge' => AgentStatus::Failed];
        $runId = $this->launch()->workflowId;
        $this->move($runId, '/somewhere/else', 5);

        $said = $this->refusal('review');
        self::assertStringStartsWith("'review' was not resumed: none of its runs that can be was started in this directory. Name", $said);
        self::assertStringEndsWith(', failed after 1 of 3 stages, in /somewhere/else', $said);

        // One from before a run said where it was started may be from here.
        $this->move($runId, null);
        self::assertSame($runId, $this->goOn('review')->workflowId);
    }

    /** @return iterable<string, array{bool, bool}> whether it was killed, not failed, and whether the daemon had it */
    public static function runsElsewhere(): iterable
    {
        yield 'it failed' => [false, false];
        yield 'it was killed' => [true, false];
        yield 'the daemon had it' => [false, true];
    }

    /** Its first stages were done there, and a workflow of the same name may be another one here. */
    #[DataProvider('runsElsewhere')]
    public function testARunOfAnotherDirectoryGoesOnOnlyThere(bool $killed, bool $daemon): void
    {
        $this->save(self::THREE);
        $this->answers = ['judge' => AgentStatus::Failed];
        $runId = match (true) {
            $daemon => $this->failedInTheDaemon(),
            $killed => $this->killedIn('run judge ok'),
            default => $this->launch()->workflowId,
        };
        $this->answers = [];
        $there = $this->root . '/the other';
        mkdir($there);
        $this->move($runId, $there);

        $said = $this->refusal('review');
        self::assertStringStartsWith("'review' was not resumed: none of its runs that can be was started in this directory. Go on with one in its own directory, with its ID:", $said);
        self::assertStringEndsWith(($killed ? ', interrupted' : ', failed') . " after 1 of 3 stages, in {$there}", $said);
        $told = "Workflow run {$runId} was started in {$there} and goes on only there: cd '{$there}' && candy-code workflow resume {$runId}";
        self::assertSame($told, $this->refusal($runId));
        self::assertSame($told, $this->engine()->resumeObstacle($runId));

        // The project was moved: whoever names the run means this directory.
        rmdir($there);
        self::assertStringContainsString('. Name the run to go on with by its ID:', $this->refusal('review'));
        self::assertNull($this->engine()->resumeObstacle($runId));
        self::assertSame($runId, $this->goOn($runId)->workflowId);
        self::assertSame(['judge ok', 'tell ok'], $this->prompts());
    }

    public function testARunOfThisDirectoryIsTakenBeforeANewerOneOfAnother(): void
    {
        $this->save(self::THREE);
        $here = $this->killedIn('run judge ok');
        $this->childKilledAt(fn (): WorkflowResult => $this->launch(), 'run judge ok');
        $there = array_values(array_diff($this->recordNames(), [$here, 'review']));
        self::assertCount(1, $there);
        $this->move($there[0], $this->root . '/workflows');

        self::assertSame($here, $this->goOn('review')->workflowId);
    }

    /** A record has whole seconds only, and on a busy machine the journal begins a little after it. */
    public function testARunIsNoOlderThanItIsBecauseItsJournalBeganLate(): void
    {
        $this->save(self::THREE);
        $this->answers = ['judge' => AgentStatus::Failed];
        $first = $this->launch()->workflowId;
        $last = $this->launch()->workflowId;
        $began = (int) strtotime(json_decode((string) file_get_contents($this->root . "/workflows/.running/{$last}.json"), true)['startedAt']);
        $this->begin($first, $began + 0.95);
        $this->begin($last, $began + 3.01);
        $this->answers = [];

        self::assertSame($last, $this->goOn('review')->workflowId);
    }

    public function testAStoppedRunComesBeforeAFailedOne(): void
    {
        $this->save(self::THREE);
        $stopped = $this->killedIn('run judge ok');
        $this->answers = ['judge' => AgentStatus::Failed];
        $failed = $this->launch()->workflowId;
        self::assertNotSame($stopped, $failed);
        $this->answers = [];

        self::assertSame($stopped, $this->goOn('review')->workflowId);
        self::assertSame($failed, $this->goOn('review')->workflowId);
    }

    /** The ID of a run of the workflow in the file $file that the daemon had and that failed in its second stage. */
    private function failedInTheDaemon(string $file = 'review'): string
    {
        $this->save(self::THREE, $file);
        $this->answers = ['judge' => AgentStatus::Failed];
        $engine = $this->engine();
        $plan = $engine->claimPlanRun(self::THREE, [], $file);
        WorkflowFeedAttachment::around($engine, static fn (): WorkflowResult => $engine->resumePlan($plan), transcriptRoot: $this->root . '/transcripts');
        $this->answers = [];

        return $plan;
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function edits(): iterable
    {
        yield 'the stage that failed' => ['"judge {{look.output}}"', ['weigh ok', 'tell ok']];
        yield 'one that had finished' => ['look around', ['weigh', 'judge ok', 'tell ok']];
    }

    /** @param list<string> $prompts */
    #[DataProvider('edits')]
    public function testARunTheDaemonHadGoesOnWithTheFileAsItIsNow(string $stage, array $prompts): void
    {
        $plan = $this->failedInTheDaemon();
        $this->save(str_replace($stage, str_replace(['judge', 'look around'], 'weigh', $stage), self::THREE));

        $resumed = $this->goOn($plan);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame($prompts, $this->prompts());
        self::assertSame(['The file of the workflow "review" was edited since this run last started; the run goes on with it as it is now.'], $resumed->announcements);
    }

    public function testARunTheDaemonHadIsRefusedWithoutItsFileAndKept(): void
    {
        $plan = $this->failedInTheDaemon();
        $file = $this->root . '/workflows/review.yaml';
        self::assertNull($this->engine()->resumeObstacle($plan));
        unlink($file);
        self::assertStringStartsWith("Workflow run {$plan} cannot go on: ", (string) $this->engine()->resumeObstacle($plan));
        self::assertStringContainsString('its workflow\'s file was called "review", and no workflow has that name here any more', $this->refusal($plan));

        file_put_contents($file, "name: review\nstages: [\n");
        try {
            $this->goOn($plan);
            self::fail('a broken file was taken');
        } catch (WorkflowLoadException $e) {
            self::assertStringContainsString($file, $e->getMessage());
        }

        $this->save(self::THREE);
        $resumed = $this->goOn($plan);
        self::assertSame(['judge ok', 'tell ok'], $this->prompts(), 'nothing of it was lost');
        self::assertSame([], $resumed->announcements);
    }

    /** The name in the file says nothing of what the file is called. */
    public function testARunTheDaemonHadIsKnownByTheNameOfItsFile(): void
    {
        $plan = $this->failedInTheDaemon('weekly');

        self::assertSame($plan, $this->goOn('weekly')->workflowId);
    }

    /** A plan that was written in a call has no file, also when a workflow is called the same. */
    public function testAPlanOfTheModelGoesOnAsItWasStored(): void
    {
        $this->answers = ['judge' => AgentStatus::Failed];
        $engine = $this->engine();
        $workflow = $this->plans()->fromYamlString(self::THREE);
        $plan = $engine->runPlan($workflow, self::THREE)->workflowId;
        $this->answers = [];
        $this->save(str_replace('tell', 'say', self::THREE));

        $this->goOn($plan);

        self::assertSame(['judge ok', 'tell ok'], $this->prompts());
    }

    public function testAWorkflowTheDaemonRanAsAPlanIsKnownByItsNameToo(): void
    {
        $plan = $this->failedInTheDaemon();
        self::assertSame(WorkflowStatus::Failed, $this->engine()->status('review'));
        self::assertSame($plan, $this->engine()->resumableAs('review'));
        self::assertSame(1, $this->engine()->runProgress('review')?->failed);

        self::assertSame($plan, $this->goOn('review')->workflowId);
        self::assertSame(['judge ok', 'tell ok'], $this->prompts());
        self::assertSame("Workflow run {$plan} completed, so there is nothing left to do", $this->refusal($plan));
    }

    public function testAPlanOfTheModelIsNotKnownByAName(): void
    {
        $this->answers = ['judge' => AgentStatus::Failed];
        $engine = $this->engine();
        $workflow = $this->plans()->fromYamlString(self::THREE);
        WorkflowFeedAttachment::around($engine, static fn (): WorkflowResult => $engine->runPlan($workflow, self::THREE), transcriptRoot: $this->root . '/transcripts');

        $this->refusal('review');
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function ends(): iterable
    {
        yield 'it failed' => ['failed', true];
        yield 'it was paused' => ['paused', true];
        yield 'its process died' => ['killed', true];
        yield 'it completed' => [null, false];
    }

    #[DataProvider('ends')]
    public function testAListOffersAResumeOnlyWhereItWouldDoSomething(?string $end, bool $can): void
    {
        $this->save(self::THREE);
        $directory = $this->root . '/workflows/.running';
        if ($end === 'killed') {
            $runId = $this->killedIn('run judge ok');
        } else {
            $engine = $this->engine();
            $live = null;
            $this->answers = ['judge' => static function () use ($engine, $end, $directory, &$live): string|AgentStatus {
                $live = ResumableRuns::canResume($directory, $engine->runToResume('review'), 'review');
                $end === 'paused' && $engine->pause('review');

                return 'bad';
            }] + ($end === 'failed' ? ['tell' => AgentStatus::Failed] : []);
            $runId = $this->launch(engine: $engine)->workflowId;
            self::assertFalse($live, 'not while it runs');
        }

        self::assertSame($can, ResumableRuns::canResume($directory, $runId, 'review'));
    }
}
