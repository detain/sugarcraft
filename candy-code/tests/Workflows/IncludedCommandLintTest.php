<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Workflows\WorkflowLinter;

/** What the lint says of a command in a workflow that the plan includes: which file, which stage, and why. */
final class IncludedCommandLintTest extends TestCase
{
    use DrivesPlansTrait {
        setUp as private drives;
    }

    private const REFUSED = "  - {name: build, type: command, command: [make, all]}\n";

    protected function setUp(): void
    {
        $this->gate = new PermissionGate(PermissionMode::Default);
        $this->drives();
    }

    private function saved(string $name, string $stages): void
    {
        file_put_contents("{$this->root}/workflows/{$name}.yaml", "name: {$name}\nstages:\n{$stages}");
    }

    /** @return iterable<string, array{string, array<string, string>, list<string>}> the stages, the workflows, and `<severity> <stage> <file> <stage in it>` of each finding */
    public static function places(): iterable
    {
        $quiet = "  - {name: ask, agent: coder, prompt: 'hello'}\n";
        yield 'in the one it includes' => ["  - {name: all, uses: inner}\n", ['inner' => $quiet . self::REFUSED], ['error all workflows/inner.yaml build']];
        yield 'a step of a map there' => ["  - {name: all, uses: inner}\n", ['inner' => "  - {name: each, type: map, from: {glob: '*.md'}, steps: [{name: make, type: command, command: [make, '{{path}}']}]}\n"], ['warning all workflows/inner.yaml each/make']];
        yield 'two levels down' => ["  - {name: all, uses: mid}\n", ['mid' => $quiet . "  - {name: deeper, uses: inner}\n", 'inner' => self::REFUSED], ['error all workflows/inner.yaml, included by stage "deeper" of workflows/mid.yaml build']];
        yield 'below a condition' => ["  - {name: ask, agent: coder, prompt: hello}\n  - {name: all, uses: inner, when: {stage: ask, contains: yes}}\n", ['inner' => self::REFUSED], ['warning all workflows/inner.yaml build']];
        yield 'reached twice' => ["  - {name: a, uses: inner}\n  - {name: b, uses: inner}\n", ['inner' => self::REFUSED], ['error a workflows/inner.yaml build', 'error b workflows/inner.yaml build']];
        yield 'nothing to refuse' => ["  - {name: all, uses: inner}\n", ['inner' => $quiet], []];
    }

    /**
     * @dataProvider places
     * @param array<string, string> $workflows
     * @param list<string> $expected
     */
    public function testARefusedCommandIsNamedWithItsFileAndItsStage(string $stages, array $workflows, array $expected): void
    {
        foreach ($workflows as $name => $inner) {
            $this->saved($name, $inner);
        }

        self::assertSame($expected, $this->refusedCommands($this->plan($stages)));
    }

    /** The run is refused for what the lint calls an error, before anything was asked, and starts with what it warns of. */
    public function testAnErrorIsWhatTheRunIsRefusedFor(): void
    {
        $this->saved('inner', self::REFUSED);
        $ask = "  - {name: ask, agent: coder, prompt: hello}\n";
        foreach (['error' => '', 'warning' => ', when: {stage: ask, contains: yes}'] as $severity => $when) {
            @unlink($this->root . '/prompts');
            $plan = $this->plan("{$ask}  - {name: all, uses: inner{$when}}\n");
            self::assertSame(["{$severity} all workflows/inner.yaml build"], $this->refusedCommands($plan));
            $this->runPlan($plan);
            self::assertSame($severity === 'error' ? [] : ['hello'], $this->prompts());
        }
    }

    /** An include that comes round to itself is said as that, and the walk ends. */
    public function testACycleEndsTheWalk(): void
    {
        $this->saved('one', self::REFUSED . "  - {name: on, uses: two}\n");
        $this->saved('two', "  - {name: back, uses: one}\n");

        self::assertSame(['error all workflows/one.yaml build'], $this->refusedCommands($this->plan("  - {name: all, uses: one}\n")));
        self::assertStringContainsString('uses-chain cycles', implode("\n", $this->lint($this->plan("  - {name: all, uses: one}\n"))));
    }

    /** A command that has run in the call before is not what stops the next. */
    public function testAResumeIsNotHeldUpByWhatIsDone(): void
    {
        $this->gate = null;
        $this->saved('inner', "  - {name: made, type: command, command: ['true']}\n  - {name: ask, agent: coder, prompt: hello}\n");
        $this->saved('mid', "  - {name: in, uses: inner}\n");
        $plan = $this->plan("  - {name: all, uses: mid}\n");
        $runId = $this->killedAt($plan, 'run hello');

        $this->gate = new PermissionGate(PermissionMode::Default, [new PermissionRule('Bash(true*)', PermissionAction::Deny)]);
        $workflow = $this->plans()->fromYamlString($plan, 'plan');
        $lint = function (array $done) use ($workflow): bool {
            $engine = $this->engine();

            return WorkflowLinter::lint($workflow, resolver: fn (string $name) => $this->plans()->load($name), around: $engine->surroundings([], carriedInside: $done))->hasErrors();
        };
        $done = $this->engine()->resumePreview($runId, $workflow)?->carriedInside;
        self::assertSame([0, 1], $done);
        self::assertTrue($lint([]));
        self::assertFalse($lint($done));
        self::assertSame('completed', $this->resumePlan($runId)->status->value);
    }

    /** One that runs again because a stage before it is handed another value is judged before the run starts. */
    public function testACommandThatRunsAgainIsJudgedAhead(): void
    {
        $this->gate = null;
        $this->saved('inner', "  - {name: one, agent: coder, prompt: 'one {{word}}'}\n  - {name: made, type: command, command: ['true']}\n  - {name: ask, agent: coder, prompt: hello}\n");
        $plan = static fn (string $word): string => "  - {name: first, agent: coder, prompt: first}\n  - {name: all, uses: inner, with: {word: {$word}}}\n";
        $runId = $this->killedAt($this->plan($plan('x')), 'run hello');
        unlink($this->root . '/prompts');

        $this->gate = new PermissionGate(PermissionMode::Default, [new PermissionRule('Bash(true*)', PermissionAction::Deny)]);
        $refused = $this->resumePlan($runId, $this->plan($plan('z')));
        self::assertSame(['failed', []], [$refused->status->value, $this->prompts()]);
        self::assertStringContainsString('inner', (string) $refused->firstFailure()?->error);
        self::assertSame([0], $this->engine()->resumePreview($runId, $this->plans()->fromYamlString($this->plan($plan('z')), 'plan'))?->carriedInside);
        self::assertSame('completed', $this->resumePlan($runId, $this->plan($plan('x')))->status->value, 'the old one has run');
    }

    /** @return list<string> `<severity> <stage> <file> <stage in it>` of each refused command */
    private function refusedCommands(string $plan): array
    {
        $found = [];
        foreach ($this->lint($plan) as $finding) {
            if (preg_match('/^(\w+) \[(.*?)\] in stage "(.*?)" of ([^:]+): (?:command refused|the permission gate would refuse)/', $finding, $m) === 1) {
                $found[] = "{$m[1]} {$m[2]} {$m[4]} {$m[3]}";
            }
        }

        return $found;
    }
}
