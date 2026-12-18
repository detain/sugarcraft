<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Hooks;

use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The one ask-class waiver, on the owner's ruling of 2026-12-17: the
 * .candy-code/workflows directory is not asked about under bypass mode —
 * workflow files are the scripts bypass mode exists to run. Every other
 * policy entry keeps its question in every mode, and every mode that
 * refuses asking (plan, dont-ask) still refuses these calls through the
 * gate, exactly as it refuses every other question.
 */
final class ProtectFilesWorkflowsBypassWaiverTest extends TestCase
{
    private const WORKFLOWS_PATTERN = '#(?<![\w.-])\.candy-code/workflows(?![\w.-])#';

    /** @return array<string, array{string, array<string, string>}> */
    public static function workflowWrites(): array
    {
        return [
            'a workflow file' => ['Write', ['file_path' => '.candy-code/workflows/deploy.workflow.php', 'content' => '<?php']],
            'an edit to one' => ['Edit', ['file_path' => '.candy-code/workflows/deploy.workflow.php', 'old_string' => 'a', 'new_string' => 'b']],
            'a running scratch file' => ['Write', ['file_path' => '/home/u/.candy-code/workflows/.running/abc123.php', 'content' => '<?php']],
            'a Bash append' => ['Bash', ['command' => 'cat y >> .candy-code/workflows/deploy.workflow.php']],
        ];
    }

    /** @param array<string, string> $args */
    #[DataProvider('workflowWrites')]
    public function testBypassModeRunsWorkflowWritesWithoutAsking(string $tool, array $args): void
    {
        $verdict = self::chainVerdict($tool, $args, PermissionMode::BypassPermissions);
        self::assertTrue($verdict->permitsExecution(), (string) json_encode([$tool, $args]));
    }

    /** @return array<string, array{string, array<string, string>}> */
    public static function otherModes(): array
    {
        $rows = [];
        foreach (PermissionMode::cases() as $mode) {
            if ($mode === PermissionMode::BypassPermissions) {
                continue;
            }

            $rows[$mode->value] = [$mode];
        }

        return $rows;
    }

    #[DataProvider('otherModes')]
    public function testEveryOtherModeStillAsksOrRefuses(PermissionMode $mode): void
    {
        $verdict = self::chainVerdict('Write', ['file_path' => '.candy-code/workflows/deploy.workflow.php', 'content' => '<?php'], $mode);

        if ($verdict->isDenied()) {
            // Only the mode itself may turn the question into a refusal.
            self::assertStringStartsWith("Permission mode '{$mode->value}'", (string) $verdict->message);

            return;
        }

        self::assertTrue($verdict->isAsk(), $mode->value);
        self::assertStringContainsString('may change a policy file', (string) $verdict->message);
    }

    public function testTheWaiverIsExactlyTheWorkflowsEntry(): void
    {
        self::assertSame([self::WORKFLOWS_PATTERN], ProtectFilesHook::BYPASS_WAIVED_ASK_PATTERNS, 'the waiver stays this one pattern and no wider');
        self::assertContains(self::WORKFLOWS_PATTERN, ProtectFilesHook::POLICY_ASK_PATTERNS, 'the waived entry is still a member of the ask class');
    }

    public function testANameThatOnlyLooksLikeTheDirectoryIsNeitherAskedNorDenied(): void
    {
        // The boundary is exact: these names are neither the protected
        // directories nor siblings below them, so this hook's own verdict
        // ignores them entirely. (The gate may still ask about the write —
        // that is the mode's question, not a policy one.)
        foreach (['.candy-code/workflow-old/pwn.php', '/home/u/.candy-code/agents-archive/x.md'] as $path) {
            $verdict = (new ProtectFilesHook())->execute(new HookContext(
                sessionId: 'test-session',
                toolName: 'Write',
                toolArgs: ['file_path' => $path, 'content' => 'x'],
                toolInput: '',
                toolOutput: '',
                model: 'test-model',
                provider: 'test-provider',
                projectRoot: '/tmp/test-project',
            ));

            self::assertTrue($verdict->permitsExecution(), $path);
        }
    }

    /** @param array<string, string> $args */
    private static function chainVerdict(string $tool, array $args, PermissionMode $mode): HookResult
    {
        $manager = new HookManager(new HookRegistry());
        $manager->registerBuiltIns();
        $manager->register(new PermissionGateHook(new PermissionGate($mode)));

        return $manager->preToolUse(new HookContext(
            sessionId: 'test-session',
            toolName: $tool,
            toolArgs: $args,
            toolInput: (string) json_encode($args),
            toolOutput: '',
            model: 'test-model',
            provider: 'test-provider',
            projectRoot: '/tmp/test-project',
        ));
    }
}
