<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Host\Commands\WorkflowCommand;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Workflows\BackgroundWorkflowRun;
use SugarCraft\Code\Workflows\StageResult;
use SugarCraft\Code\Workflows\Tasks;
use SugarCraft\Code\Workflows\Workflow;
use SugarCraft\Code\Workflows\WorkflowAnswer;
use SugarCraft\Code\Workflows\WorkflowBuilder;
use SugarCraft\Code\Workflows\WorkflowLoadException;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * What a run has to say in the end: `result:`, or the last stage's output, for
 * whoever started the run and for the workflow that includes it.
 */
final class WorkflowAnswerTest extends TestCase
{
    use DrivesPlansTrait {
        setUp as private makeRoot;
    }

    private const VERIFY = "  - {name: verify, prompt: verify, tools: [], outputSchema: {type: object, properties: {confirmed: {type: array}, sha: {type: string}}, required: [confirmed]}}\n";

    private const REPORT = "  - {name: report, prompt: report, tools: []}\n";

    protected function setUp(): void
    {
        $this->makeRoot();
        $this->answers = ['verify' => '{"confirmed":[{"id":1},{"id":2}],"sha":"abc"}', 'report' => 'All is well.'];
    }

    /** Save a workflow that others can include. */
    private function save(string $name, string $stages): void
    {
        if (!is_dir($this->root . '/workflows')) {
            mkdir($this->root . '/workflows');
        }
        file_put_contents($this->root . "/workflows/{$name}.yaml", "name: {$name}\nstages:\n" . $stages);
    }

    /** @return iterable<string, array{0: string, 1: mixed}> */
    public static function results(): iterable
    {
        $list = [['id' => 1], ['id' => 2]];
        yield 'none: the last stage' => ['', 'All is well.'];
        yield 'a place in an answer' => ['result: {stage: verify, pointer: /confirmed}', $list];
        yield 'a whole answer' => ['result: {stage: verify}', ['confirmed' => $list, 'sha' => 'abc']];
        yield 'the name of a stage' => ['result: verify', ['confirmed' => $list, 'sha' => 'abc']];
        yield 'a text' => ['result: "{{report.output}}"', 'All is well.'];
        yield 'a text around tokens' => ['result: "{{verify.sha}}: {{report.output}} {{run.status}}"', 'abc: All is well. completed'];
        yield 'one token of a list' => ['result: "{{verify.confirmed}}"', $list];
        yield 'one token of an answer' => ['result: "{{verify.output}}"', ['confirmed' => $list, 'sha' => 'abc']];
        yield 'one value' => ['result: "{{verify.sha}}"', 'abc'];
        yield 'gathered from a list' => ['result: {stage: verify, pointer: /confirmed/*/id}', [1, 2]];
    }

    #[DataProvider('results')]
    public function testARunAnswersWithItsResult(string $result, mixed $expected): void
    {
        $yaml = $this->plan(self::VERIFY . self::REPORT . $result . "\n");

        self::assertSame([], $this->lint($yaml));
        $ran = $this->runPlan($yaml);

        self::assertSame('completed', $ran->status->value, (string) $ran->firstFailure()?->error);
        self::assertSame($expected, json_decode((string) json_encode($ran->result?->value), true));
        self::assertSame([], $ran->announcements);
        self::assertEquals($ran->result, $this->resumePlan($ran->workflowId, $yaml)->result, 'and when it is asked again');
    }

    /** The text of a captured stage is the text, not the head of it a prompt gets. */
    public function testALongResultIsWhole(): void
    {
        $this->answers['report'] = str_repeat('0123456789', 5000);

        foreach (['', "result: '{{report.output}}'\n", "result: '>{{report.output}}'\n"] as $result) {
            $ran = $this->runPlan($this->plan("  - {name: report, prompt: report, capture: true}\n{$result}"));
            self::assertSame($this->answers['report'], ltrim((string) $ran->result?->value, '>'));
        }
    }

    /** @return iterable<string, array{0: string, 1: ?string, 2: string}> the end of the plan, the result, the last announcement */
    public static function endings(): iterable
    {
        yield 'no such member' => [self::VERIFY . 'result: {stage: verify, pointer: /confirmde}', null, "The run has no result: the answer of stage 'verify' has nothing at \"/confirmde\""];
        yield 'a member of a text' => [self::REPORT . 'result: {stage: report, pointer: /x}', null, "The run has no result: stage 'report' answered in plain text, which has nothing at \"/x\""];
        yield 'a stage that was skipped' => ["  - {name: skip, prompt: p, when: {stage: run, pointer: /status, equals: failed}}\n" . self::REPORT . 'result: {stage: skip}', null, "The run has no result: stage 'skip' left no answer"];
        yield 'the text of one' => ["  - {name: skip, prompt: p, when: {stage: run, pointer: /status, equals: failed}}\n" . self::REPORT . "result: '{{skip.output}} {{skip.sha}}'", null, 'The run has no result: what it reads is empty'];
        yield 'the last one was skipped' => [self::REPORT . '  - {name: skip, prompt: p, when: {stage: run, pointer: /status, equals: failed}}', 'All is well.', ''];
        yield 'the last one is optional and failed' => [self::REPORT . '  - {name: bad, prompt: bad, optional: true}', 'All is well.', "Stage 'bad' failed and is optional, so the run goes on without it: it broke"];
        yield 'the last one only cleans up' => [self::REPORT . '  - {name: clean, prompt: clean, always: true}', 'All is well.', ''];
        yield 'a run that fails' => [self::REPORT . "  - {name: bad, prompt: bad}\nresult: {stage: report}", null, ''];
        yield 'one that fails and says so' => ["  - {name: bad, prompt: bad}\n  - {name: report, prompt: report, always: true}\nresult: '{{run.status}}: {{report.output}}'", 'failed: All is well.', ''];
        yield 'no word on a failure' => [self::REPORT . '  - {name: bad, prompt: bad}', null, ''];
    }

    #[DataProvider('endings')]
    public function testARunWithoutAnAnswerSaysWhy(string $plan, ?string $result, string $announced): void
    {
        $this->answers['bad'] = AgentStatus::Failed;

        $ran = $this->runPlan($this->plan($plan . "\n"));

        self::assertSame($result, $ran->result?->text());
        self::assertSame($announced, $ran->announcements[array_key_last($ran->announcements) ?? 0] ?? '');
    }

    public function testAnIncludedWorkflowAnswersWithItsResult(): void
    {
        $this->save('check', self::VERIFY . self::REPORT . 'result: {stage: verify}');
        $this->save('say', self::REPORT . "result: 'It says: {{report.output}}'");
        $this->save('old', self::REPORT);
        $yaml = $this->plan("  - {name: sub, uses: check}\n  - {name: text, uses: say}\n  - {name: old, uses: old}\n"
            . "  - {name: fix, type: parallel, from: {stage: sub, pointer: /confirmed}, prompt: 'fix {{item.id}} {{sub.sha}}', tools: []}\n"
            . "  - {name: end, prompt: 'end {{sub.output}} {{text.output}} {{text.results}} {{old.output}}', tools: [], when: {stage: sub, pointer: /sha, equals: abc}}\n");

        self::assertSame([], $this->lint($yaml));
        $ran = $this->runPlan($yaml);

        self::assertSame('completed', $ran->status->value, (string) $ran->firstFailure()?->error);
        self::assertSame(['verify', 'report', 'report', 'report', 'fix 1 abc', 'fix 2 abc', 'end {"confirmed":[{"id":1},{"id":2}],"sha":"abc"} It says: All is well. It says: All is well. report: completed'], $this->prompts());
    }

    public function testAResumeKeepsTheAnswerOfAnInclude(): void
    {
        $this->save('check', self::VERIFY . 'result: {stage: verify, pointer: /confirmed}');
        $yaml = $this->plan("  - {name: sub, uses: check}\n  - {name: fix, type: parallel, from: {stage: sub, pointer: ''}, prompt: 'fix {{item.id}}'}\nresult: {stage: sub, pointer: /0}\n");

        $ran = $this->resumePlan($this->killedAt($yaml, 'run fix 2'), $yaml);

        self::assertSame(['verify', 'fix 1', 'fix 2', 'fix 2'], $this->prompts());
        self::assertSame(['id' => 1], $ran->result?->value);
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function refusals(): iterable
    {
        yield 'another name for it' => ['outputs: {sha: "{{verify.sha}}"}', 'unknown top-level key "outputs" (did you mean "result"?)'];
        yield 'several values' => ['result: {sha: "{{verify.sha}}"}', '"result" has unknown key "sha"; supported keys: stage, pointer. A result is one value: write `result: {stage: verify}`'];
        yield 'another name for the place' => ['result: {stage: verify, path: /sha}', '"path" (did you mean "pointer"?)'];
        yield 'no such stage' => ['result: {stage: verfy, pointer: /sha}', 'reads "verfy", which is no stage of this workflow. Did you mean `result: {stage: verify, pointer: /sha}`?'];
        yield 'no stage' => ['result: {pointer: /sha}', '"result" needs the name of a stage; write `result: {stage: verify}`'];
        yield 'a list' => ['result: [verify]', 'got a list; write `result: {stage: verify}`'];
        yield 'nothing' => ['result:', '"result" must be a map with a stage, or a text, got null'];
        yield 'an empty text' => ["result: ' '", '"result" is empty'];
        yield 'no pointer' => ["result: {stage: verify, pointer: 'a~b'}", 'must be an RFC 6901 pointer'];
    }

    #[DataProvider('refusals')]
    public function testWhatIsRefused(string $result, string $says): void
    {
        $this->expectException(WorkflowLoadException::class);
        $this->expectExceptionMessage($says);

        $this->plans()->fromYamlString($this->plan(self::VERIFY . $result . "\n"), 'plan');
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function mentions(): iterable
    {
        yield 'a member it does not have' => [self::VERIFY . 'result: {stage: verify, pointer: /confirmd}', 'warning [result] result reads "confirmd", which the answer of "verify" does not have there, so the run would end without a result. Did you mean "/confirmed"?'];
        yield 'a member of a text' => [self::REPORT . 'result: {stage: report, pointer: /x}', 'warning [result] result reads "/x" of "report", which declares no outputSchema and answers in plain text, so the run would end without a result. Write result: {stage: report}, or give "report" an outputSchema with that member.'];
        yield 'a token of nobody' => [self::REPORT . "result: '{{reprot.output}}'", 'error [result] {{reprot.output}} names no stage or pipeline step in this plan, so the token survives interpolation. Did you mean {{report.output}}?'];
        yield 'always the same' => [self::REPORT . 'result: done', 'warning [result] the result says the same after every run, because it reads no stage. Write result: {stage: <name>}, or a text with a token like {{<name>.output}}.'];
        yield 'a member of an include' => ["  - {name: sub, uses: check}\n  - {name: a, prompt: '{{sub.shaa}}', tools: []}", 'warning [a] {{sub.shaa}} reads "shaa", which the outputSchema of "sub" does not declare, so it would find nothing. Did you mean {{sub.sha}}?'];
        yield 'a member of an include that has no result' => ["  - {name: sub, uses: old}\n  - {name: a, prompt: '{{sub.sha}}', tools: []}", 'warning [a] {{sub.sha}} reads a member of a JSON answer, but the workflow "old" declares no result:, so all that comes back is how each of its stages went, and the braces are passed on as they are. Give old a top-level `result: {stage: verify}`.'];
        yield 'a list of one' => ["  - {name: sub, uses: old}\n  - {name: a, type: parallel, from: {stage: sub, pointer: /confirmed}, prompt: '{{item}}', tools: []}", 'warning [a] from.pointer "/confirmed" reads the answer of "sub", but the workflow "old" declares no result:, so all that comes back is how each of its stages went, and this stage would fail once "sub" is paid for. Give old a top-level `result: {stage: verify}`.'];
    }

    #[DataProvider('mentions')]
    public function testWhatTheLintSays(string $plan, string $says): void
    {
        $this->save('check', self::VERIFY . 'result: {stage: verify}');
        $this->save('old', self::VERIFY);

        self::assertSame([$says], $this->lint($this->plan($plan . "\n")));
    }

    public function testThePhpSpelling(): void
    {
        $yaml = $this->plans()->fromYamlString($this->plan(self::REPORT . 'result: {stage: report}'), 'plan');
        $stage = static fn (): WorkflowBuilder => (new WorkflowBuilder('plan'))->stage('report', [Tasks::agent('coder')->prompt('p')]);

        self::assertSame(['stage' => 'report', 'pointer' => ''], $yaml->result);
        self::assertSame($yaml->result, $stage()->result(['stage' => 'report'])->build()->result);
        self::assertSame('{{report.output}}', $stage()->result('{{report.output}}')->build()->withStages([])->result);
        self::assertNull($stage()->build()->result);
    }

    /** @return array{0: string, 1: string, 2: string} the tool's report, the background message and the slash command's reply */
    private function told(mixed $value): array
    {
        $result = new WorkflowResult('plan-12345678-1', WorkflowStatus::Completed, [new StageResult('report', WorkflowStatus::Completed, 'x')], result: new WorkflowAnswer($value));
        $workflow = new Workflow('plan', '', [['name' => 'report', 'type' => 'stage']]);

        return [
            WorkflowTool::fullReport($workflow, $result, $this->root),
            BackgroundWorkflowRun::summary($workflow, $result, $this->root . '/r.md', $this->root),
            WorkflowCommand::describeWorkflowResult('plan', $result),
        ];
    }

    /** @return array<string, mixed> */
    private static function document(string $report): array
    {
        self::assertSame(1, preg_match('/```json\n(.*)\n```/s', $report, $found));

        return json_decode($found[1], true, 512, \JSON_THROW_ON_ERROR);
    }

    public function testEverybodyIsToldTheResult(): void
    {
        [$tool, $message, $reply] = $this->told(['confirmed' => [1, 2]]);

        self::assertSame(['confirmed' => [1, 2]], self::document($tool)['result']);
        self::assertStringContainsString("\nResult:\n{\"confirmed\":[1,2]}\nStages:\n", $message);
        self::assertStringContainsString("Result:\n\n{\"confirmed\":[1,2]}", $reply);
        self::assertDirectoryDoesNotExist($this->root . '/plan-12345678-1.stages/result.json');
    }

    public function testALongResultIsAFile(): void
    {
        $file = $this->root . '/plan-12345678-1.stages/result.md';
        $middle = str_repeat('é', 10_000);
        [$tool, $message] = $this->told($middle);

        self::assertSame($middle, self::document($tool)['result']);
        self::assertStringContainsString("[… the first 8192 of 20000 bytes; the whole result: {$file}]", $message);
        self::assertStringEqualsFile($file, $middle);
        self::assertSame(0o600, fileperms($file) & 0o777);

        $long = array_fill(0, 40_000, 7);
        $json = self::document($this->told($long)[0]);
        self::assertSame($this->root . '/plan-12345678-1.stages/result.json', $json['resultFile']);
        self::assertStringEndsWith("the whole result: {$json['resultFile']}]", $json['result']);
        self::assertStringEqualsFile($json['resultFile'], (string) json_encode($long));
        self::assertFileDoesNotExist($file, 'what it said before');

        $this->told('short');
        self::assertFileDoesNotExist($json['resultFile']);
    }
}
