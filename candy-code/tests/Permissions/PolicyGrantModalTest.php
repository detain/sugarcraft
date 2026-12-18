<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\PermissionRequestMsg;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionFlow;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionPrompt;
use SugarCraft\Code\Permissions\PolicyAskScope;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\ToolCall as WireToolCall;

/**
 * What the permission modal PROMISES on a protect-files policy question.
 *
 * A policy question is answered per file (`a`) or per directory (`d`, pressed
 * twice), never by a rule pattern: the pattern scope, the persist affordances
 * and the always-asks line must all disappear, and the remembered-label row
 * must name the SUBJECT the answer covered rather than the answer kind. The
 * gate-ask control arms prove each disappearance is the policy class at work,
 * not a broken surface — a session grant for the same call still shows its
 * pattern scope and its persist patterns next door.
 */
final class PolicyGrantModalTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/u1bc-modal-' . \bin2hex(\random_bytes(6));
        \mkdir($this->root . '/project/.candy-code/skills', 0700, true);
    }

    protected function tearDown(): void
    {
        \array_map('unlink', \glob($this->root . '/project/.candy-code/skills/*') ?: []);
        @\rmdir($this->root . '/project/.candy-code/skills');
        @\rmdir($this->root . '/project/.candy-code');
        @\rmdir($this->root . '/project');
        @\rmdir($this->root);
    }

    public function testAPolicyQuestionCarriesNoPatternScopeNoPersistAndNoAlwaysAsks(): void
    {
        $scope = PolicyAskScope::of(
            'Edit',
            ['file_path' => $this->root . '/project/.candy-code/skills/a.md'],
            ProtectFilesHook::POLICY_ASK_PATTERNS,
            $this->root . '/project',
        );
        $this->assertNotNull($scope, 'a skills file is a policy subject');
        $ask = PendingAsk::fromFrame(
            PendingAsk::describe(
                new WireToolCall('call_modal', 'Edit', ['file_path' => $this->root . '/project/.candy-code/skills/a.md']),
                HookResult::ask('may change a policy file (test)')
                    ->withPolicyScope($scope)
                    ->withAskedBy([ProtectFilesHook::NAME]),
                PermissionMode::Default->value,
                $this->root . '/project',
            ),
            static function (): void {
            },
        );
        $this->assertNotNull($ask);
        $this->assertTrue($ask->isPolicyAsk());

        $prompt = $this->promptHolding($ask, 'Edit', ['file_path' => $this->root . '/project/.candy-code/skills/a.md']);

        $this->assertNull($prompt->alwaysScope(), 'the pattern scope is not a policy question to answer');
        $this->assertNull($prompt->alwaysAsks(), 'a policy question names its a/d rows, not an always-asks line');
        $this->assertSame([], $prompt->persistPatterns(), 'nothing about a policy answer can be persisted as a rule');
        $this->assertSame($scope->files()[0], $prompt->policyFileScope());
        $this->assertSame($scope->roots()[0], $prompt->policyDirScope());
    }

    public function testTheRememberedLabelNamesTheSubjectTheAnswerCovered(): void
    {
        $scope = PolicyAskScope::of(
            'Edit',
            ['file_path' => $this->root . '/project/.candy-code/skills/a.md'],
            ProtectFilesHook::POLICY_ASK_PATTERNS,
            $this->root . '/project',
        );
        $this->assertNotNull($scope);
        $ask = PendingAsk::fromFrame(
            PendingAsk::describe(
                new WireToolCall('call_modal', 'Edit', ['file_path' => $this->root . '/project/.candy-code/skills/a.md']),
                HookResult::ask('may change a policy file (test)')
                    ->withPolicyScope($scope)
                    ->withAskedBy([ProtectFilesHook::NAME]),
                PermissionMode::Default->value,
                $this->root . '/project',
            ),
            static function (): void {
            },
        );
        $this->assertNotNull($ask);

        $prompt = $this->promptHolding($ask, 'Edit', ['file_path' => $this->root . '/project/.candy-code/skills/a.md']);

        // The wire's `dir`/`file` words name the ANSWER KIND; the transcript
        // row must still name the SUBJECT. scopeLabel('dir', ...) would have
        // treated them as patterns — the policy arm stands in front of it.
        $this->assertSame($scope->files()[0], $prompt->rememberedLabel($this->requestHolding($ask, 'Edit', ['file_path' => $this->root . '/project/.candy-code/skills/a.md']), 'dir'));
    }

    public function testAGateQuestionKeepsItsPatternScopeAndPersistRows(): void
    {
        $ask = PendingAsk::fromFrame(
            PendingAsk::describe(
                new WireToolCall('call_gate', 'Edit', ['file_path' => $this->root . '/project/plain.txt']),
                HookResult::ask('let this edit through?')
                    ->withAskedBy([PermissionGateHook::NAME]),
                PermissionMode::Default->value,
                $this->root . '/project',
            ),
            static function (): void {
            },
        );
        $this->assertNotNull($ask);
        $this->assertFalse($ask->isPolicyAsk());

        $prompt = $this->promptHolding($ask, 'Edit', ['file_path' => $this->root . '/project/plain.txt']);

        // The control arms prove the policy disappearance above is the policy
        // class itself: a gate-only question still reports a scope, still has
        // persist patterns, and the policy accessors stay silent on it.
        $this->assertNotNull($prompt->alwaysScope());
        $this->assertNotSame([], $prompt->persistPatterns());
        $this->assertNull($prompt->alwaysAsks());
        $this->assertNull($prompt->policyFileScope());
        $this->assertNull($prompt->policyDirScope());
    }

    public function testAGlobOnlyQuestionHasNoFileAnswerOnlyADirectoryOne(): void
    {
        // Assembled with chr(42) so the command literal never enters the
        // GlobDialect corpus. The whole word is a policy path with a wildcard:
        // it can only be answered by its directory.
        $command = 'cat ' . $this->root . '/project/.candy-code/skills/' . \chr(42) . '.md';
        $scope = PolicyAskScope::of('Bash', ['command' => $command], ProtectFilesHook::POLICY_ASK_PATTERNS, $this->root . '/project');
        $this->assertNotNull($scope, 'a skills glob is a policy subject');
        $this->assertSame([], $scope->files(), 'the glob has no single file to name');
        $ask = PendingAsk::fromFrame(
            PendingAsk::describe(
                new WireToolCall('call_glob', 'Bash', ['command' => $command]),
                HookResult::ask('may change a policy file (test)')
                    ->withPolicyScope($scope)
                    ->withAskedBy([ProtectFilesHook::NAME]),
                PermissionMode::Default->value,
                $this->root . '/project',
            ),
            static function (): void {
            },
        );
        $this->assertNotNull($ask);

        $prompt = $this->promptHolding($ask, 'Bash', ['command' => $command]);

        $this->assertNull($prompt->policyFileScope(), 'a glob-only question cannot promise one file');
        $this->assertSame($scope->roots()[0], $prompt->policyDirScope());
    }

    private function promptHolding(PendingAsk $ask, string $tool, array $arguments): PermissionPrompt
    {
        return new PermissionPrompt(
            new PermissionFlow(pendingPermission: $this->requestHolding($ask, $tool, $arguments)),
            $this->root . '/project',
        );
    }

    private function requestHolding(PendingAsk $ask, string $tool, array $arguments): PermissionRequestMsg
    {
        return new PermissionRequestMsg(
            Message::assistant(''),
            new ToolCall($tool, $arguments),
            'may change a policy file (test)',
            null,
            $ask,
        );
    }
}
