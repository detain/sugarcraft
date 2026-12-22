<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tests\Workflows\WorkflowPlanRunRecordTest;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowRunSidecars;

/**
 * wf-impl C5: the Workflow tool's resumable runs (P1-8), report-side capture
 * of every stage (P0-4), the `budget` input (P1-7), narration (P2-2) and the
 * session roster for `preset:` (P1-6).
 */
final class WorkflowToolResumeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/crush-workflow-tool-resume-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/workflows', 0o700, true);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($this->dir);
    }

    public function testARunReturnsItsRunIdAndLeavesARecordTheWorkflowCommandCanRead(): void
    {
        $result = $this->tool($this->provider())->execute(['plan' => WorkflowPlanRunRecordTest::PLAN]);

        $this->assertFalse($result->isError(), $result->content());
        $document = WorkflowToolTest::document($result->content());
        $runId = $document['runId'];
        $this->assertMatchesRegularExpression('/\Aplan-' . substr(hash('sha256', WorkflowPlanRunRecordTest::PLAN), 0, 8) . '-1\z/', $runId);
        $this->assertStringContainsString("Run ID {$runId} (resumeFrom).", strtok($result->content(), "\n"));
        $this->assertFileExists($this->dir . '/workflows/.running/' . $runId . '.json');
        $this->assertFileExists($this->dir . '/workflows/.running/' . $runId . '.plan');

        // The same record `/workflow status <runId>` reads through a registry engine.
        $engine = new WorkflowEngine(new WorkflowRegistry($this->dir . '/workflows'));
        $this->assertSame('completed', $engine->status($runId)->value);
    }

    public function testResumeFromWithAnEditedPlanCarriesTheUnchangedPrefixOnly(): void
    {
        $provider = $this->provider();
        $tool = $this->tool($provider);
        $runId = WorkflowToolTest::document($tool->execute(['plan' => WorkflowPlanRunRecordTest::PLAN])->content())['runId'];
        $this->assertCount(3, $provider->requests);

        $edited = str_replace('do c', 'do C better', WorkflowPlanRunRecordTest::PLAN);
        $result = $tool->execute(['plan' => $edited, 'resumeFrom' => $runId]);

        $this->assertFalse($result->isError(), $result->content());
        $this->assertCount(4, $provider->requests, 'only the edited last stage ran');
        $document = WorkflowToolTest::document($result->content());
        $this->assertSame($runId, $document['runId'], 'the run keeps its ID');
        $this->assertSame(2, $document['carried']);
        $this->assertTrue($document['stages'][0]['carried']);
        $this->assertTrue($document['stages'][1]['carried']);
        $this->assertArrayNotHasKey('carried', $document['stages'][2]);
        $this->assertStringContainsString('2 stages carried from the record at no cost.', $result->content());

        $same = $tool->execute(['plan' => $edited, 'resumeFrom' => $runId]);
        $this->assertCount(4, $provider->requests, 'same plan + same context: everything is carried');
        $this->assertSame(3, WorkflowToolTest::document($same->content())['carried']);
    }

    /** Both stages read the context; only the first has run. */
    private const TWO_KEYS = "name: two\nstages:\n  - {name: build, prompt: 'build {{version}}'}\n  - {name: note, prompt: note it}\n  - {name: ship, prompt: 'ship to {{target}}'}\n";

    public function testAContextThatWouldRepeatFinishedWorkIsRefusedUntilTheCallSaysRestart(): void
    {
        $provider = $this->provider();
        $tool = $this->tool($provider);
        $context = ['version' => '1', 'target' => 'here'];
        $runId = WorkflowToolTest::document($tool->execute(['plan' => self::TWO_KEYS, 'context' => $context])->content())['runId'];
        $this->assertCount(3, $provider->requests);

        foreach ([['context' => ['version' => '2'] + $context], ['context' => ['version' => '2', 'target' => 'here'], 'plan' => self::TWO_KEYS]] as $args) {
            $refused = $tool->execute($args + ['resumeFrom' => $runId]);
            $this->assertTrue($refused->isError());
            $this->assertStringContainsString("Error: the plan was not resumed: the context differs from the one run {$runId} was started with in \"version\"", $refused->content());
            $this->assertStringContainsString('`build`, `note`, `ship` would run again', $refused->content());
            $this->assertStringContainsString('or pass restart: true to repeat that work', $refused->content());

            $dry = $tool->execute($args + ['resumeFrom' => $runId, 'dryRun' => true]);
            $this->assertTrue($dry->isError());
            $this->assertStringContainsString('0 of 3 stages carried; first live stage: `build` (it reads the changed context key "version")', $dry->content());
            $this->assertStringContainsString('A real run would be refused: ', $dry->content());
        }
        // Leaving a key out changes it too, so a bare `context: {}` does not slip through.
        $this->assertStringContainsString('in "version", "target",', $tool->execute(['resumeFrom' => $runId, 'context' => []])->content());
        $this->assertCount(3, $provider->requests, 'nothing was dispatched');
        $this->assertSame('Error: "restart" must be true or false.', $tool->execute(['resumeFrom' => $runId, 'restart' => 'yes'])->content());

        $again = $tool->execute(['resumeFrom' => $runId, 'context' => ['version' => '2'] + $context, 'restart' => true]);
        $this->assertFalse($again->isError(), $again->content());
        $this->assertCount(6, $provider->requests);
        $this->assertStringContainsString('build 2', self::lastUserText($provider->requests[3]));
        $this->assertStringContainsString("\nResumed: 0 of 3 stages carried; first live stage: `build` (", $again->content());

        // The stages before the first one that reads the key stay.
        $moved = $tool->execute(['resumeFrom' => $runId, 'context' => ['version' => '2', 'target' => 'there'], 'restart' => true]);
        $this->assertSame(2, WorkflowToolTest::document($moved->content())['carried']);
        $this->assertCount(7, $provider->requests);
        $this->assertStringContainsString('ship to there', self::lastUserText($provider->requests[6]));
    }

    public function testAChangedKeyThatOnlyUnfinishedStagesReadCostsNothing(): void
    {
        $provider = $this->provider(tokens: 100);
        $tool = $this->tool($provider);
        $first = WorkflowToolTest::document($tool->execute(['plan' => self::TWO_KEYS, 'context' => ['version' => '1', 'target' => 'here', 'gone' => 1], 'budget' => 150])->content());
        $this->assertSame('paused', $first['status']);

        $resumed = $tool->execute(['resumeFrom' => $first['runId'], 'context' => ['version' => '1', 'target' => 'there', 'new' => 2]]);

        $this->assertFalse($resumed->isError(), $resumed->content());
        $this->assertSame(2, WorkflowToolTest::document($resumed->content())['carried']);
        $this->assertStringContainsString("\nResumed: 2 of 3 stages carried; first live stage: `ship`.\n", $resumed->content());
        $this->assertCount(3, $provider->requests);
        $this->assertStringContainsString('ship to there', self::lastUserText($provider->requests[2]));
    }

    /** The board is gone and the command would be asked about now, but both stages have done their work. */
    public function testAFinishedStageIsNotJudgedAgain(): void
    {
        file_put_contents($this->dir . '/board.tsv', "id\tstatus\nA\tpending\n");
        file_put_contents($this->dir . '/go.sh', '[ -f go ]');
        file_put_contents($this->dir . '/book.sh', 'exit 0');
        $plan = "name: board\nstages:\n"
            . "  - {name: rows, type: map, from: {queue: board.tsv}, steps: [{name: s, prompt: 'work {{item.id}}'}]}\n"
            . "  - {name: book, type: command, command: [sh, book.sh]}\n"
            . "  - {name: ship, type: command, command: [sh, go.sh]}\n";
        $provider = $this->provider();
        $run = $this->tool($provider, gate: new PermissionGate(PermissionMode::BypassPermissions))->execute(['plan' => $plan]);
        $first = WorkflowToolTest::document($run->content());
        $this->assertSame(['completed', 'completed', 'failed'], array_column($first['stages'], 'status'), $run->content());
        unlink($this->dir . '/board.tsv');
        touch($this->dir . '/go');

        $gate = new PermissionGate(PermissionMode::Default, [new PermissionRule('Bash(sh go.sh)', PermissionAction::Allow)]);
        $resumed = $this->tool($provider, gate: $gate)->execute(['resumeFrom' => $first['runId']]);

        $this->assertFalse($resumed->isError(), $resumed->content());
        $this->assertSame(2, WorkflowToolTest::document($resumed->content())['carried']);

        $anew = $this->tool($provider, gate: $gate)->execute(['plan' => $plan]);
        $this->assertStringContainsString(' [rows] from.queue "board.tsv" does not exist', $anew->content());
        $this->assertStringContainsString('- error [book] ', $anew->content());
    }

    public function testADryRunSaysWhatAResumeWouldCarry(): void
    {
        $provider = $this->provider();
        $tool = $this->tool($provider);
        $runId = WorkflowToolTest::document($tool->execute(['plan' => WorkflowPlanRunRecordTest::PLAN])->content())['runId'];

        $same = $tool->execute(['resumeFrom' => $runId, 'dryRun' => true]);
        $this->assertFalse($same->isError(), $same->content());
        $this->assertStringContainsString("Resume of {$runId}: 3 of 3 stages carried; nothing is left to run.", $same->content());

        $edited = str_replace('do b', 'do B', WorkflowPlanRunRecordTest::PLAN);
        $dry = $tool->execute(['plan' => $edited, 'resumeFrom' => $runId, 'dryRun' => true]);
        $this->assertFalse($dry->isError(), $dry->content());
        $this->assertStringContainsString('1 of 3 stages carried; first live stage: `b` (its declaration changed).', $dry->content());
        $this->assertCount(3, $provider->requests, 'a dry run dispatches nothing');
        $this->assertSame(WorkflowPlanRunRecordTest::PLAN, file_get_contents($this->planFile($runId)), 'and rewrites nothing');
    }

    public function testThePlanIsLeftAsAFileThatCanBeEditedAndHandedBack(): void
    {
        $provider = $this->provider();
        // The records are the user's, outside the project the tool works in.
        mkdir($this->dir . '/project');
        $tool = (new WorkflowTool($this->dir . '/project'))->withWorkflowsPath($this->dir . '/workflows')->withEngine(EngineBackend::new($provider, 'm'));
        $runId = WorkflowToolTest::document($tool->execute(['plan' => WorkflowPlanRunRecordTest::PLAN])->content())['runId'];
        $file = $this->planFile($runId);
        $this->assertSame(WorkflowPlanRunRecordTest::PLAN, file_get_contents($file));
        $this->assertSame(0o600, fileperms($file) & 0o777);

        file_put_contents($file, str_replace('do c', 'do C better', WorkflowPlanRunRecordTest::PLAN));
        $tool->execute(['resumeFrom' => $runId]);
        $this->assertStringContainsString('do C better', (string) file_get_contents($file), 'a resume of the stored plan leaves an edit alone');

        $result = $tool->execute(['workflow' => $file, 'resumeFrom' => $runId]);
        $this->assertFalse($result->isError(), $result->content());
        $this->assertCount(4, $provider->requests, 'only the edited last stage ran');

        // No other file outside the project is one.
        rename($file, \dirname($file) . '/other.yaml');
        $refused = $tool->execute(['workflow' => \dirname($file) . '/other.yaml', 'resumeFrom' => $runId]);
        $this->assertStringContainsString('is not a readable file inside the session root', $refused->content());

        WorkflowRunSidecars::remove($this->dir . '/workflows/.running', $runId, $this->dir . '/subagents');
        $this->assertDirectoryDoesNotExist(\dirname($file), 'the plan goes with the run');
    }

    private function planFile(string $runId): string
    {
        return $this->dir . '/workflows/.running/' . $runId . '.stages/plan.yaml';
    }

    public function testAnUnknownOrForeignRunIdIsAnErrorWithNothingDispatched(): void
    {
        $provider = $this->provider();
        foreach (['plan-00000000-1', 'deploy-1a2b3c4d'] as $id) {
            $result = $this->tool($provider)->execute(['plan' => WorkflowPlanRunRecordTest::PLAN, 'resumeFrom' => $id]);
            $this->assertTrue($result->isError());
            $this->assertStringStartsWith('Error: the plan was not resumed: ', $result->content());
        }
        $this->assertSame([], $provider->requests);

        $bad = $this->tool($provider)->execute(['plan' => WorkflowPlanRunRecordTest::PLAN, 'resumeFrom' => 7]);
        $this->assertSame('Error: "resumeFrom" must be a runId string an earlier Workflow call returned.', $bad->content());
    }

    /** Fails run `review` of three stages in its second, as `candy-code workflow run` does. @return string its ID */
    private function brokenOffInAShell(string $file = "name: review\nstages:\n  - {name: look, prompt: 'look at {{what}}'}\n  - {name: judge, type: command, command: [test, -f, mended]}\n  - {name: tell, prompt: 'tell {{look.output}}'}\n"): string
    {
        mkdir($this->dir . '/project');
        file_put_contents($this->dir . '/workflows/review.yaml', $file);
        $workflows = WorkflowTool::backgroundEngine(EngineBackend::new($this->provider(5), 'm'), $this->dir . '/project', new WorkflowRegistry($this->dir . '/workflows'));
        $run = \SugarCraft\Code\Workflows\WorkflowFeedAttachment::around($workflows, static fn () => $workflows->run('review', ['what' => 'the code']));
        $this->assertSame('failed', $run->status->value, $run->remark());
        $this->assertMatchesRegularExpression('/\Areview-[0-9a-f]{8}\z/', $run->workflowId);

        return $run->workflowId;
    }

    private function inProject(ScriptedProvider $provider): WorkflowTool
    {
        return (new WorkflowTool($this->dir . '/project'))
            ->withWorkflowsPath($this->dir . '/workflows')
            ->withEngine(EngineBackend::new($provider, 'm'));
    }

    public function testARunStartedFromAShellGoesOnByItsId(): void
    {
        $runId = $this->brokenOffInAShell();
        $provider = $this->provider(7);

        $look = $this->inProject($provider)->execute(['resumeFrom' => $runId, 'dryRun' => true]);
        $this->assertStringContainsString("Resume of {$runId}: 1 of 3 stages carried; first live stage: `judge`", $look->content());
        $this->assertStringNotContainsString('{{what}}', $look->content(), 'the context it was started with is known');
        $this->assertSame([], $provider->requests);

        touch($this->dir . '/project/mended');
        $result = $this->inProject($provider)->execute(['resumeFrom' => $runId]);

        $this->assertFalse($result->isError(), $result->content());
        $this->assertCount(1, $provider->requests, 'only what was left is run');
        $this->assertStringContainsString('tell answer 1', self::lastUserText($provider->requests[0]));
        $headline = (string) strtok($result->content(), "\n");
        $this->assertStringContainsString("Workflow 'review' completed", $headline);
        $this->assertStringContainsString("1 stage carried from the record at no cost. Run ID {$runId} (resumeFrom).", $headline);
        $this->assertSame($runId, WorkflowToolTest::document($result->content())['runId']);

        $again = $this->inProject($provider)->execute(['resumeFrom' => $runId]);
        $this->assertSame("Error: the plan was not resumed: Workflow run {$runId} completed, so there is nothing left to do", $again->content());
    }

    public function testARunFromAShellMayNoMoreThanTheSessionThatGoesOnWithIt(): void
    {
        $runId = $this->brokenOffInAShell("name: review\nstages:\n  - {name: judge, type: command, command: [test, -f, mended]}\n  - {name: mark, type: command, command: [touch, marked]}\n");
        touch($this->dir . '/project/mended');
        $gate = new PermissionGate(PermissionMode::DontAsk);

        $result = (new WorkflowTool($this->dir . '/project'))
            ->withWorkflowsPath($this->dir . '/workflows')
            ->withEngine(EngineBackend::new($this->provider(), 'm')->withPermissionGate($gate))
            ->execute(['resumeFrom' => $runId]);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('touch marked', $result->content());
        $this->assertFileDoesNotExist($this->dir . '/project/marked');
    }

    public function testARunFromAShellTakesNoPlanAndNoContextOfTheCall(): void
    {
        $runId = $this->brokenOffInAShell();
        touch($this->dir . '/project/mended');
        $provider = $this->provider();

        foreach ([['plan' => WorkflowPlanRunRecordTest::PLAN], ['workflow' => 'review'], ['context' => ['what' => 'another']]] as $beside) {
            $result = $this->inProject($provider)->execute(['resumeFrom' => $runId] + $beside);
            $this->assertTrue($result->isError());
            $this->assertStringContainsString('pass "resumeFrom" alone', $result->content());
        }
        $this->assertSame([], $provider->requests);
        foreach (['review' => 'is not a run ID', '../review-1a2b3c4d' => 'is not a run ID', 'review-1a2b3c4d' => "'review-1a2b3c4d'"] as $id => $why) {
            $result = $this->inProject($provider)->execute(['resumeFrom' => $id]);
            $this->assertTrue($result->isError());
            $this->assertStringStartsWith('Error: the plan was not resumed: ', $result->content());
            $this->assertStringContainsString($why, $result->content());
        }

        unlink($this->dir . '/workflows/review.yaml');
        file_put_contents($this->dir . '/workflows/review.php', "<?php\nthrow new \\LogicException('loaded');\n");
        $this->assertStringContainsString('"review" is a PHP workflow; resume it with `/workflow resume`.', $this->inProject($provider)->execute(['resumeFrom' => $runId])->content());
    }

    public function testEveryStageIsCapturedWithoutChangingWhatLaterStagesRead(): void
    {
        $provider = $this->provider();
        $result = $this->tool($provider)->execute(['plan' => WorkflowPlanRunRecordTest::PLAN]);
        $document = WorkflowToolTest::document($result->content());

        foreach ($document['stages'] as $index => $row) {
            $this->assertArrayHasKey('capture', $row);
            $this->assertStringEndsWith(sprintf('.stages/%d-%s.txt', $index, $row['name']), $row['capture']);
            $this->assertSame($row['output'], file_get_contents($row['capture']));
        }
        // Stage b's prompt got a's full text, not a capture envelope.
        $this->assertStringContainsString('do b after answer 1', self::lastUserText($provider->requests[1]));
    }

    public function testTheBudgetInputCapsTheRunAndTheHeadlineReportsSpendAgainstIt(): void
    {
        $provider = $this->provider(tokens: 100);
        $tool = $this->tool($provider);

        $paused = $tool->execute(['plan' => WorkflowPlanRunRecordTest::PLAN, 'budget' => 150]);
        $document = WorkflowToolTest::document($paused->content());
        $this->assertSame('paused', $document['status']);
        $this->assertSame(['tokens' => 150, 'spent' => 200], $document['budget']);
        $this->assertStringContainsString('200 tokens of a 150-token budget', $paused->content());
        $this->assertStringContainsString('The run is paused; call again with resumeFrom: ' . $document['runId'], $paused->content());
        $this->assertCount(2, $provider->requests);
        $this->assertNotSame([], $document['announcements'], 'a budget stop always announces');

        $resumed = $tool->execute(['plan' => WorkflowPlanRunRecordTest::PLAN, 'resumeFrom' => $document['runId'], 'budget' => 1000]);
        $this->assertSame('completed', WorkflowToolTest::document($resumed->content())['status']);
        $this->assertCount(3, $provider->requests, 'only the stage the budget stopped ran');

        // The tighter of budget and config.maxTokens wins.
        $plan = "config:\n  maxTokens: 120\n" . WorkflowPlanRunRecordTest::PLAN;
        $tight = WorkflowToolTest::document($tool->execute(['plan' => $plan, 'budget' => 5000])->content());
        $this->assertSame(['tokens' => 120, 'spent' => 200], $tight['budget']);

        // The plan's ceiling holds for the run ID, so its spend is the whole run's.
        $plan = str_replace('120', '250', $plan);
        $resumed = $tool->execute(['plan' => $plan, 'resumeFrom' => $tight['runId']])->content();
        $this->assertSame(['tokens' => 250, 'spent' => 300], WorkflowToolTest::document($resumed)['budget']);
        $this->assertStringContainsString('300 tokens of a 250-token budget (100 in this call)', $resumed);

        // A budget is this call's, and so is what is shown against it.
        $first = WorkflowToolTest::document($tool->execute(['plan' => $plan, 'budget' => 50])->content());
        $second = WorkflowToolTest::document($tool->execute(['plan' => $plan, 'resumeFrom' => $first['runId'], 'budget' => 60])->content());
        $this->assertSame(['tokens' => 60, 'spent' => 100], $second['budget']);
        $third = $tool->execute(['plan' => str_replace('250', '200', $plan), 'resumeFrom' => $first['runId']])->content();
        $this->assertSame(['tokens' => 200, 'spent' => 200], WorkflowToolTest::document($third)['budget']);
        $this->assertStringContainsString('raise config.maxTokens in the plan (its 200 tokens are spent)', $third);

        foreach ([0, -5, '100', 1.5] as $bad) {
            $refused = $tool->execute(['plan' => WorkflowPlanRunRecordTest::PLAN, 'budget' => $bad]);
            $this->assertSame('Error: "budget" must be a whole number of tokens, at least 1.', $refused->content());
        }
    }

    public function testAnnouncementsStreamOnTheLiveLineAndRideTheResult(): void
    {
        $beats = [];
        $plan = "name: talk\nstages:\n  - name: a\n    prompt: do a\n    announce: 'a said {{a.output}}'\n";
        $result = $this->tool($this->provider(), static function (SubAgentActivity $beat) use (&$beats): void {
            $beats[] = $beat;
        })->execute(['id' => 'call-7', 'plan' => $plan]);

        $document = WorkflowToolTest::document($result->content());
        $this->assertSame(['a said answer 1'], $document['announcements']);

        // The claim-time run-ID line is the second beat: the TUI's only live-line view of it.
        $this->assertSame([SubAgentActivity::OP_STARTED, SubAgentActivity::OP_PROGRESS, SubAgentActivity::OP_PROGRESS, SubAgentActivity::OP_FINISHED], array_map(static fn (SubAgentActivity $b): string => $b->op, $beats));
        $this->assertSame([1, 2, 3, 4], array_map(static fn (SubAgentActivity $b): int => $b->seq, $beats));
        $this->assertSame('call-7', $beats[0]->parentCallId);
        $this->assertMatchesRegularExpression('/^workflow run plan-[0-9a-f]{8}-1 started \(resume: candy-code workflow resume plan-[0-9a-f]{8}-1\)$/', $beats[1]->items[0]->delta);
        $this->assertSame('a said answer 1', $beats[2]->items[0]->delta);
        $this->assertSame(SubAgentActivity::OUTCOME_COMPLETE, $beats[3]->outcome);
        $this->assertCount(1, array_unique(array_map(static fn (SubAgentActivity $b): string => $b->id, $beats)));
    }

    /** The row under the call is read before the report, which is folded. */
    public function testTheFinishedLiveLineSaysThatAnOptionalStageFailed(): void
    {
        $last = null;
        $this->tool($this->provider(), static function (SubAgentActivity $beat) use (&$last): void {
            $last = $beat;
        })->execute(['id' => 'call-8', 'plan' => "name: p\nstages:\n  - {name: check, type: command, command: ['false'], optional: true}\n  - {name: go, prompt: go}\n"]);

        $this->assertSame([SubAgentActivity::OUTCOME_COMPLETE, '1 optional stage failed'], [$last?->outcome, $last?->error]);
    }

    public function testPresetsResolveAgainstTheSessionRosterAndLintNamesTheKnownOnes(): void
    {
        $provider = $this->provider();
        $roster = static fn (): array => [new Agent('reviewer', 'reviews', 'You review.', 'm', 'p', [], [], [], true)];

        $ok = $this->tool($provider)->withAgentRoster($roster)->execute(['plan' => "stages:\n  - name: a\n    prompt: x\n    preset: reviewer\n"]);
        $this->assertFalse($ok->isError(), $ok->content());

        $unknown = $this->tool($provider)->withAgentRoster($roster)->execute(['plan' => "stages:\n  - name: a\n    prompt: x\n    preset: ghost\n"]);
        $this->assertTrue($unknown->isError());
        $this->assertStringContainsString('lint found 1 error', $unknown->content());
        $this->assertStringContainsString('preset "ghost" is not an agent preset this session knows (known: reviewer)', $unknown->content());
    }

    /** @param ?\Closure(SubAgentActivity): void $emitter */
    private function tool(ScriptedProvider $provider, ?\Closure $emitter = null, ?PermissionGate $gate = null): WorkflowTool
    {
        return (new WorkflowTool($this->dir))
            ->withWorkflowsPath($this->dir . '/workflows')
            ->withEngine($gate === null ? EngineBackend::new($provider, 'm') : EngineBackend::new($provider, 'm')->withPermissionGate($gate), null, $emitter);
    }

    /** Answers `answer N` for the Nth request, spending $tokens each. */
    private function provider(int $tokens = 0): ScriptedProvider
    {
        $count = 0;

        return new ScriptedProvider([static function (CompleteRequest $request) use (&$count, $tokens): CompleteResponse {
            $count++;

            return new CompleteResponse(content: 'answer ' . $count, tokensUsed: $tokens);
        }]);
    }

    private static function lastUserText(CompleteRequest $request): string
    {
        return print_r($request->messages, true);
    }
}
