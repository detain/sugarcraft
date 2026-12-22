<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\SafetyClassifier;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Workflows\WorkflowRegistry;

/**
 * Captures lie in `~/.candy-code/workflows/.running/`, and the session's own
 * guards ask about everything below `~/.candy-code/workflows`. A command stage
 * cannot ask. These tests run where a session runs: a home with that
 * directory, the built-in hooks and the permission gate.
 */
final class CapturesMeetTheSessionsGuardsTest extends TestCase
{
    use HomeSandboxTrait;
    use DrivesPlansTrait {
        setUp as private makeRoot;
        tearDown as private removeRoot;
    }

    protected function setUp(): void
    {
        $this->makeRoot();
        mkdir($this->root . '/home/.candy-code/workflows', 0o700, true);
        $this->useHomeSandbox($this->root . '/home');
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();
        $this->removeRoot();
    }

    protected function plans(): WorkflowRegistry
    {
        return new WorkflowRegistry($this->root . '/home/.candy-code/workflows');
    }

    /** @param list<string> $allowed Bash patterns the user has a rule for */
    private function guardedBy(PermissionMode $mode, array $allowed = []): void
    {
        $this->gate = new PermissionGate($mode, array_map(static fn (string $pattern): PermissionRule => new PermissionRule($pattern, PermissionAction::Allow), $allowed), new SafetyClassifier());
        $this->hooks = new HookManager(new HookRegistry());
        $this->hooks->registerBuiltIns();
        $this->hooks->register(new PermissionGateHook($this->gate));
    }

    /** @return iterable<string, array{PermissionMode}> */
    public static function modes(): iterable
    {
        foreach ([PermissionMode::Default, PermissionMode::AcceptEdits, PermissionMode::Auto, PermissionMode::BypassPermissions] as $mode) {
            yield $mode->value => [$mode];
        }
    }

    #[DataProvider('modes')]
    public function testACommandThatOnlyReadsACaptureNeedsNoRule(PermissionMode $mode): void
    {
        $this->guardedBy($mode);
        $this->answers = ['look' => 'one two three'];
        $plan = $this->plan("  - {name: report, prompt: look}\n  - {name: measure, type: command, command: [wc, -w, '{{report.capture}}']}\n");

        self::assertSame([], $this->lint($plan));
        $result = $this->runPlan($plan);

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        self::assertStringStartsWith('3 ', (string) self::outputOf($result, 'measure'));
    }

    public function testAProgramWithARuleTakesACaptureAndKeepsItsOwnFiles(): void
    {
        $this->guardedBy(PermissionMode::Default, ['Bash(cp *)']);
        $this->answers = ['look' => 'found'];
        $plan = $this->plan("  - {name: find, prompt: look}\n  - {name: keep, type: command, command: [cp, '{{find.capture}}', '{{run.dir}}/kept']}\n");

        self::assertSame([], $this->lint($plan));
        $result = $this->runPlan($plan);

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        self::assertSame('found', file_get_contents($this->engine()->runRecordDirectory() . "/{$result->workflowId}.stages/kept"));
    }

    /** The error of a run names such a path, and the closing command is given that error. */
    public function testAClosingCommandIsGivenAnErrorWithSuchAPath(): void
    {
        $this->guardedBy(PermissionMode::Default);

        $result = $this->runPlan($this->plan(
            "  - {name: look, prompt: look}\n  - {name: check, type: command, command: [cat, '{{look.capture}}.gone']}\n"
            . "  - {name: say, type: command, always: true, command: [echo, 'it said {{run.error}}']}\n",
        ));

        self::assertSame(['look' => 'completed', 'check' => 'failed', 'say' => 'completed'], self::statuses($result));
        self::assertStringContainsString('.stages/0-look.txt.gone', (string) self::outputOf($result, 'say'));
    }

    /** @return iterable<string, array{string, string}> a command and the start of what the lint says */
    public static function commandsAboutPolicy(): iterable
    {
        yield 'a workflow file' => ["[cp, a.yaml, '{home}/.candy-code/workflows/a.yaml']", 'error [go] command refused by the hook "protect-files" (ask): cp a.yaml '];
        yield 'a record of a run' => ["[cp, '{{find.capture}}', '{home}/.candy-code/workflows/.running/x.json']", 'warning [go] command refused by the hook "protect-files" (ask): cp '];
        yield 'the policy of the session' => ["[cp, a, '{home}/.candy-code/config.json']", 'error [go] command refused by the hook "protect-files" (deny): '];
    }

    /** No rule helps against that hook, so the lint names the hook and offers none. */
    #[DataProvider('commandsAboutPolicy')]
    public function testTheLintGoesThroughTheSameHook(string $command, string $says): void
    {
        $this->guardedBy(PermissionMode::Default, ['Bash(cp *)']);
        $plan = $this->plan("  - {name: find, prompt: look}\n  - {name: go, type: command, command: " . str_replace('{home}', $this->root . '/home', $command) . "}\n");

        $said = $this->lint($plan);
        self::assertCount(1, $said, implode("\n", $said));
        self::assertStringStartsWith($says, $said[0]);
        self::assertStringNotContainsString('permissionRules', $said[0]);

        $result = $this->runPlan($plan);
        self::assertStringContainsString('command refused by the hook "protect-files"', (string) $result->firstFailure()?->error);
    }

    /** An agent told to run one command is said to be a command stage, unless only an agent may run it. */
    public function testACommandStageIsNotSuggestedWhereItCannotRun(): void
    {
        $this->guardedBy(PermissionMode::Default);
        $plan = fn (string $path): string => $this->plan("  - {name: find, prompt: look, capture: true}\n  - {name: go, tools: [Bash], prompt: 'Run exactly this command: `php book.php {$path}`'}\n");

        self::assertStringContainsString('["php","book.php","{{find.capture}}"]', implode("\n", $this->lint($plan('<capture path>'))));
        self::assertStringNotContainsString('command stage', implode("\n", $this->lint($plan($this->root . '/home/.candy-code/workflows/a.yaml'))));
    }
}
