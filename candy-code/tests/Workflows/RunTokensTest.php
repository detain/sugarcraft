<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Workflows\ContextKeyReads;
use SugarCraft\Code\Workflows\RunTokens;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * `{{<stage>.capture}}` and `{{run.id}}`, `{{run.name}}`, `{{run.dir}}`: a
 * command can be handed the file of a stage's output, which used to take an
 * agent that looked for the path in prose.
 */
final class RunTokensTest extends TestCase
{
    use DrivesPlansTrait;

    private const BOOK = "  - {name: find, prompt: look}\n  - {name: book, type: command, command: [cat, \"{{find.capture}}\"]}\n";

    public function testACommandReadsTheFileOfAnEarlierStage(): void
    {
        $this->answers = ['look' => $long = str_repeat("line\n", 4000)];

        $result = $this->runPlan($this->plan(self::BOOK));

        self::assertSame(['find' => 'completed', 'book' => 'completed'], self::statuses($result));
        self::assertSame(rtrim($long), rtrim((string) self::outputOf($result, 'book')));
    }

    /** Reading the path does not turn the output into a preview, as `capture: true` does. */
    public function testReadingACaptureLeavesTheOutputWhole(): void
    {
        $this->answers = ['look' => $long = str_repeat('x', 9000)];

        $this->runPlan($this->plan("  - {name: find, prompt: look}\n  - {name: use, prompt: 'at {{find.capture}}: {{find.output}}'}\n"));

        self::assertSame(1, preg_match('~^at (/\S+/0-find\.txt): (x+)$~', $this->prompts()[1], $said));
        self::assertSame($long, $said[2]);
        self::assertSame($long, file_get_contents($said[1]));
    }

    /** With the key as well, both name one file. */
    public function testACapturedStageKeepsItsPreview(): void
    {
        $this->answers = ['look' => str_repeat('x', 9000)];

        $this->runPlan($this->plan("  - {name: find, prompt: look, capture: true}\n  - {name: use, prompt: 'at {{find.capture}}: {{find.output}}'}\n"));

        self::assertSame(1, preg_match('~^at (\S+): \[output captured to (\S+)\]~', $this->prompts()[1], $said));
        self::assertSame($said[1], $said[2]);
        self::assertStringContainsString('prompt preview only', $this->prompts()[1]);
    }

    public function testTheRunIsNamed(): void
    {
        $result = $this->runPlan($this->plan("  - {name: note, type: command, command: [sh, -c, 'echo kept > \"\$1/note\"', sh, '{{run.dir}}']}\n  - {name: say, prompt: '{{run.id}} {{run.name}} {{run.dir}} {{run}}'}\n"), ['run' => 'mine']);

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        [$id, $name, $dir, $key] = explode(' ', $this->prompts()[0]);
        self::assertSame([$result->workflowId, 'plan', 'mine'], [$id, $name, $key]);
        self::assertStringEndsWith("/{$id}.stages", $dir);
        self::assertSame("kept\n", file_get_contents($dir . '/note'));
    }

    /** An included workflow is part of the run that includes it. */
    public function testAnIncludedWorkflowSeesTheRunItIsPartOf(): void
    {
        file_put_contents($this->root . '/workflows/inner.yaml', "name: inner\nstages:\n  - {name: a, prompt: 'inner {{run.id}} {{run.name}}'}\n  - {name: b, prompt: 'read {{a.capture}}'}\n");

        $result = $this->runPlan($this->plan("  - {name: go, uses: inner}\n"));

        self::assertSame("inner {$result->workflowId} plan", $this->prompts()[0]);
        self::assertSame('ok', file_get_contents(substr($this->prompts()[1], 5)));
    }

    /** @return iterable<string, array{string, string}> a stage, and what the last prompt then says */
    public static function namesTakenBefore(): iterable
    {
        yield 'a stage called run' => ["  - {name: run, prompt: typed, outputSchema: {type: object, properties: {id: {type: string}}}}\n  - {name: use, prompt: 'use {{run.id}}'}\n", 'use r7'];
        yield 'a stage called run without that member' => ["  - {name: run, prompt: typed, outputSchema: {type: object}}\n  - {name: use, prompt: 'use {{run.dir}}'}\n", 'use {{run.dir}}'];
        yield 'an answer with a member called capture' => ["  - {name: find, prompt: typed, outputSchema: {type: object, properties: {capture: {type: string}}}}\n  - {name: use, prompt: 'use {{find.capture}}'}\n", 'use the flag'];
    }

    #[DataProvider('namesTakenBefore')]
    public function testANameThatMeantSomethingStillDoes(string $stages, string $prompt): void
    {
        $this->answers = ['typed' => '{"id":"r7","capture":"the flag"}'];

        $this->runPlan($this->plan($stages));

        self::assertSame($prompt, $this->prompts()[1]);
        self::assertSame([], preg_grep('/capture/', $this->lint($this->plan($stages))) ?: []);
    }

    public function testAResumeReadsTheCaptureAStageLeftBefore(): void
    {
        $this->answers = ['look' => 'found it'];
        $plan = $this->plan("  - {name: find, prompt: look}\n  - {name: wait, prompt: wait}\n  - {name: book, type: command, command: [cat, '{{find.capture}}']}\n");
        $runId = $this->killedAt($plan, 'run wait');

        $result = $this->resumePlan($runId);

        self::assertSame(['look', 'wait', 'wait'], $this->prompts());
        self::assertStringContainsString('found it', (string) self::outputOf($result, 'book'));
    }

    /** The plan is edited to read the file of a stage that is not run again. */
    public function testAResumeWritesTheCaptureOnlyTheEditedPlanReads(): void
    {
        $this->answers = ['look' => 'found it', 'use' => AgentStatus::Failed];
        $runId = $this->runPlan($this->plan("  - {name: find, prompt: look}\n  - {name: book, prompt: use}\n"))->workflowId;

        $result = $this->resumePlan($runId, $this->plan(self::BOOK));

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(['look', 'use'], $this->prompts());
        self::assertStringContainsString('found it', (string) self::outputOf($result, 'book'));
    }

    /** The stage whose file is lost keeps its work; the one that needs the file says so. */
    public function testAFileThatCannotBeWrittenStopsTheStageThatReadsIt(): void
    {
        $plan = $this->plan(self::BOOK);
        $this->answers = ['look' => function () use ($plan): string {
            $id = 'plan-' . substr(hash('sha256', $plan), 0, 8) . '-1';
            mkdir($this->engine()->runRecordDirectory() . "/{$id}.stages/0-find.txt", 0o700, true);

            return 'found it';
        }];

        $result = $this->runPlan($plan);

        self::assertSame(['find' => 'completed', 'book' => 'failed'], self::statuses($result));
        self::assertStringContainsString('{{find.capture}} has no file: ', (string) $result->firstFailure()?->error);
        rmdir($this->engine()->runRecordDirectory() . "/{$result->workflowId}.stages/0-find.txt");
        self::assertSame(WorkflowStatus::Completed, $this->resumePlan($result->workflowId)->status);
        self::assertSame(['look'], $this->prompts());
    }

    /** @return iterable<string, array{string, string}> the stages and what the lint says */
    public static function missingCaptures(): iterable
    {
        $use = static fn (string $token): string => "  - {name: use, prompt: 'read {{{$token}}}'}\n";
        yield 'no such stage' => ["  - {name: find, prompt: look}\n" . $use('fidn.capture'), 'error [use] {{fidn.capture}} names no stage of this plan, so there is no file and the braces are passed on as they are. Did you mean {{find.capture}}?'];
        yield 'a later stage' => [$use('find.capture') . "  - {name: find, prompt: look}\n", 'error [use] {{find.capture}} names a stage that runs only after this one'];
        yield 'itself' => [$use('use.capture'), 'error [use] {{use.capture}} is read by the stage it belongs to'];
        yield 'a step' => ["  - {name: each, type: map, from: {context: rows}, steps: [{name: scan, prompt: 'p {{item}}'}]}\n" . $use('scan.capture'), 'error [use] {{scan.capture}} names a part of the stage "each", and only a whole stage has a file. Write {{each.capture}}.'];
        yield 'a step of its own map' => ["  - {name: each, type: map, from: {context: rows}, steps: [{name: scan, prompt: 'p {{item}}'}, {name: next, prompt: 'r {{scan.capture}}'}]}\n", 'error [each] {{scan.capture}} names a part of the stage "each", and only a whole stage has a file. Read {{scan.output}}.'];
        yield 'a command and a later stage' => ["  - {name: use, type: command, command: [cat, '{{find.capture}}']}\n  - {name: find, prompt: look}\n", 'error [use] {{find.capture}} names a stage that runs only after this one'];
        yield 'braces of a command' => ["  - {name: use, type: command, command: [echo, '{{other.capture}}']}\n", 'warning [use] {{other.capture}} names no stage of this plan'];
    }

    #[DataProvider('missingCaptures')]
    public function testAMissingCaptureIsFoundBeforeTheRun(string $stages, string $says): void
    {
        self::assertStringContainsString($says, implode("\n", $this->lint($this->plan($stages), ['rows' => ['a']])));
    }

    public function testAPlanThatReadsThemIsClean(): void
    {
        self::assertSame([], $this->lint($this->plan(
            "  - {name: find, prompt: 'look in {{run.dir}}', announce: 'at {{find.capture}}'}\n"
            . "  - {name: again, prompt: 'round {{round}} after {{again.capture}}', loop: {max: 2, until: {stage: again, contains: DONE}}}\n"
            . "  - {name: book, type: command, command: [cat, '{{find.capture}}', '{{run.id}}', '{{run.name}}']}\n",
        )));
    }

    /** @return iterable<string, array{string, string}> */
    public static function otherWords(): iterable
    {
        foreach (['run_id', 'runId', 'workflow.id', 'github.run_id', 'run.ID'] as $word) {
            yield $word => [$word, '{{run.id}}'];
        }
        yield 'workflow.name' => ['workflow.name', '{{run.name}}'];
        yield 'run_dir' => ['run_dir', '{{run.dir}}'];
        yield 'run.path' => ['run.path', '{{run.dir}}'];
        foreach (['find.path', 'find.file', 'find.capture_path', 'find.captureFile', 'find.output_file', 'find.outputPath'] as $word) {
            yield $word => [$word, '{{find.capture}}'];
        }
    }

    #[DataProvider('otherWords')]
    public function testWhatOtherToolsWriteIsCorrected(string $word, string $right): void
    {
        $plan = fn (string $token): string => $this->plan("  - {name: find, prompt: look}\n  - {name: use, prompt: 'Use {$token}'}\n");

        self::assertStringContainsString($right, implode("\n", $this->lint($plan("{{{$word}}}"))));
        self::assertSame([], $this->lint($plan($right)));
    }

    /** The plan's own context key `run` is another thing. */
    public function testAMemberTheRunDoesNotHaveIsAnsweredWithThoseItHas(): void
    {
        foreach (['run.bogus', 'run.output', 'run.results'] as $word) {
            self::assertStringContainsString('Of the run itself there are {{run.id}}, {{run.name}}, {{run.dir}}, {{run.status}}, {{run.error}}.', implode("\n", $this->lint($this->plan("  - {name: a, prompt: 'p {{{$word}}}'}\n"))), $word);
        }
    }

    public function testAChangedContextKeyOfThatNameRepeatsNothingForTheRunsTokens(): void
    {
        self::assertSame([], ContextKeyReads::of(['prompt' => 'in {{run.id}} at {{run.dir}}'], ['run']));
        self::assertSame(['run'], ContextKeyReads::of(['prompt' => 'in {{run}}'], ['run']));
    }

    public function testAnAgentThatOnlyLooksUpThePathIsToldTheToken(): void
    {
        $said = implode("\n", $this->lint($this->plan(
            "  - {name: drive, prompt: go, capture: true}\n"
            . "  - {name: book, tools: [Bash], prompt: 'Run exactly: php board.php book --from-capture <path> and answer with its stdout.'}\n",
        )));

        self::assertStringContainsString('- {"name":"book","type":"command","command":["php","board.php","book","--from-capture","{{drive.capture}}"]}', $said);
    }

    public function testTheMembersAreDescribed(): void
    {
        foreach (array_keys(RunTokens::MEMBERS) as $member) {
            self::assertTrue(RunTokens::isRunToken("run.{$member}"));
        }
        self::assertFalse(RunTokens::isRunToken('run.output'));
    }
}
