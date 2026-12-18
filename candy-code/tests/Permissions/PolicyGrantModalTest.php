<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\AssistantMsg;
use SugarCraft\Code\App\PermissionRequestMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionFlow;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionPrompt;
use SugarCraft\Code\Permissions\PolicyAskScope;
use SugarCraft\Code\Permissions\PolicyPathGrants;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\ToolCall as WireToolCall;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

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
        // row must still name the SUBJECT — the one that answer RECORDED:
        // the protected root for `dir`, the file for `file`. scopeLabel('dir',
        // ...) would have treated them as patterns — the policy arm stands in
        // front of it.
        $request = $this->requestHolding($ask, 'Edit', ['file_path' => $this->root . '/project/.candy-code/skills/a.md']);
        $this->assertSame($scope->roots()[0], $prompt->rememberedLabel($request, 'dir'));
        $this->assertSame($scope->files()[0], $prompt->rememberedLabel($request, 'file'));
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

    public function testTheFileKeyAnswersThePromptAndTheNextSamePathCallPasses(): void
    {
        [$chat] = $this->blockedModalChat();
        $subjects = $chat->permissionPolicyScope();
        $this->assertNotNull($subjects, 'the policy question carries its subjects');
        $file = (string) ($subjects['files'][0] ?? '');
        $this->assertNotSame('', $file, 'a skills file has its own subject');

        [$answered, $released] = $chat->update(new KeyMsg(KeyType::Char, 'a'));
        $this->assertNull($answered->pendingPermission(), 'the file answer clears the prompt');
        $this->assertSame([], $answered->permissionGrants(), 'a policy answer never rides the session memo');
        $granted = $this->policyStoreOf($answered);
        $this->assertNotNull($granted, 'the answer records a grant');
        $this->assertTrue($granted->covers($file), 'the recorded grant covers the answered file');

        [$again] = $answered->update($this->modalCall('Edit', ['file_path' => $file], 'call_p2'));
        $this->assertNull($again->pendingPermission(), 'the answered path must not ask again');
    }

    public function testTheDirectoryKeyAnswersOnlyOnItsSecondPress(): void
    {
        [$chat] = $this->blockedModalChat();
        $subjects = $chat->permissionPolicyScope();
        $root = (string) ($subjects['dirs'][0] ?? '');
        $this->assertNotSame('', $root, 'a skills file has a protected root to answer');

        [$armed] = $chat->update(new KeyMsg(KeyType::Char, 'd'));
        $this->assertNotNull($armed->pendingPermission(), 'the first press arms; it answers nothing');
        $this->assertTrue($armed->permissionPolicyDirArmed());

        [$committed] = $armed->update(new KeyMsg(KeyType::Char, 'd'));
        $this->assertNull($committed->pendingPermission(), 'the second press commits the directory');
        $this->assertFalse($committed->permissionPolicyDirArmed(), 'the marker clears with the prompt');
        $granted = $this->policyStoreOf($committed);
        $this->assertNotNull($granted);
        $this->assertTrue($granted->covers($root . '/b.md'), 'a sibling under the protected root is answered');

        [$again] = $committed->update($this->modalCall('Edit', ['file_path' => $root . '/c.md'], 'call_p3'));
        $this->assertNull($again->pendingPermission(), 'the directory answer holds for later siblings');
    }

    public function testAnsweringOnceAfterArmingDoesNotGrantTheDirectory(): void
    {
        [$chat] = $this->blockedModalChat();

        [$armed] = $chat->update(new KeyMsg(KeyType::Char, 'd'));
        $this->assertTrue($armed->permissionPolicyDirArmed(), 'the first press armed the directory answer');

        [$done] = $armed->update(new KeyMsg(KeyType::Char, 'y'));
        $this->assertNull($done->pendingPermission(), '`y` answers this one call and clears the prompt');
        $this->assertFalse($done->permissionPolicyDirArmed(), 'the marker does not outlive the prompt');
        $this->assertNull($this->policyStoreOf($done), 'arming alone records nothing');
    }

    public function testAQuestionUnderANewSessionStartsWithNoPolicyAnswers(): void
    {
        [$chat] = $this->blockedModalChat();

        [$answered] = $chat->update(new KeyMsg(KeyType::Char, 'a'));
        $this->assertNotNull($this->policyStoreOf($answered), 'the answer recorded its grant');

        $mutate = new \ReflectionMethod($answered, 'mutate');
        $mutate->setAccessible(true);
        /** @var Chat $switched */
        $switched = $mutate->invoke($answered, ['currentSessionId' => 'some-other-session']);
        $this->assertNull($this->policyStoreOf($switched), 'the grants belong to the transcript they answered');
    }

    public function testAFreshFileAnswerReleasesTheSameFileLaterInTheBatch(): void
    {
        $file = $this->root . '/project/.candy-code/skills/a.md';
        [$blocked] = $this->nativeChat()->update(new AssistantMsg(Message::assistant('running')->withToolCalls([
            new ToolCall('Edit', ['file_path' => $file], 'call_b1'),
            new ToolCall('Edit', ['file_path' => $file], 'call_b2'),
        ])));
        $this->assertSame('call_b1', $blocked->pendingPermission()?->toolCall->id, 'the first call asks');

        // The grant `a` just recorded answers the queued sibling too: the
        // batch is released against the NEW grants, not the ones held when
        // the question went up.
        [$answered] = $blocked->update(new KeyMsg(KeyType::Char, 'a'));
        $this->assertNull($answered->pendingPermission(), 'the same file is not asked about again in the same batch');
    }

    public function testTheFileKeyOnAGlobOnlyQuestionGrantsNothing(): void
    {
        $command = 'rm -f ' . $this->root . '/project/.candy-code/skills/' . \chr(42) . '.md';
        [$blocked] = $this->nativeChat()->update($this->modalCall('Bash', ['command' => $command], 'call_g1'));
        $this->assertNotNull($blocked->pendingPermission(), 'the policy guard asks');
        $this->assertSame([], $blocked->permissionPolicyScope()['files'] ?? null, 'fixture: a glob-only question');

        [$pressed] = $blocked->update(new KeyMsg(KeyType::Char, 'a'));
        $this->assertNotNull($pressed->pendingPermission(), '`a` is not an answer here; the question stays up');
        $this->assertTrue($this->policyStoreOf($pressed)?->isEmpty() ?? true, 'one keystroke never grants the directory');
    }

    public function testEveryRowNamesEveryPathItsAnswerRecords(): void
    {
        \mkdir($this->root . '/project/.candy-code/agents', 0700);
        try {
            $skills = $this->root . '/project/.candy-code/skills';
            $agents = $this->root . '/project/.candy-code/agents';
            [$blocked] = $this->nativeChat()->update($this->modalCall('Bash', ['command' => 'cp ' . $skills . '/a.md ' . $agents . '/b.md'], 'call_r1'));
            $subjects = $blocked->permissionPolicyScope();
            $this->assertSame([$skills, $agents], $subjects['dirs'] ?? null, 'fixture: a question under two protected roots');

            $rows = [];
            foreach (\SugarCraft\Code\Tui\PermissionModal\PermissionAnswers::for(
                \SugarCraft\Code\Permissions\PermissionPromptStage::Armed,
                null,
                [],
                null,
                false,
                null,
                $subjects,
            ) as $answer) {
                $rows[$answer->keys] = $answer->text();
            }
            foreach ([$skills . '/a.md', $agents . '/b.md'] as $file) {
                $this->assertStringContainsString($file, $rows['a'] ?? '', 'the `a` row names every file it records');
            }
            foreach ([$skills, $agents] as $dir) {
                $this->assertStringContainsString($dir, $rows['d'] ?? '', 'the `d` row names every root it records');
            }

            [$armed] = $blocked->update(new KeyMsg(KeyType::Char, 'd'));
            [$committed] = $armed->update(new KeyMsg(KeyType::Char, 'd'));
            $granted = $this->policyStoreOf($committed);
            $this->assertNotNull($granted);
            $this->assertSame([$skills, $agents], \array_column($granted->entries(), 'path'), 'and records exactly what it named');
            $notice = '';
            foreach ($committed->history as $message) {
                if (\str_contains($message->content, $skills . ', ' . $agents)) {
                    $notice = $message->content;
                }
            }
            $this->assertNotSame('', $notice, 'the transcript row names every root the answer recorded');
        } finally {
            @\rmdir($this->root . '/project/.candy-code/agents');
        }
    }

    private function nativeChat(): Chat
    {
        $hooks = new HookManager(new HookRegistry());
        $hooks->register(new ProtectFilesHook());

        return (new Chat(
            history: [Message::user('write the skill')],
            inputBuf: '',
            backend: new EchoBackend(),
            projectRoot: $this->root . '/project',
        ))
            ->withSize(100, 30)
            ->registerTool('Edit', static fn (array $args): string => 'written')
            ->registerTool('Bash', static fn (array $args): string => 'ran')
            ->withHooks($hooks);
    }

    /**
     * A real Chat blocked on a real protect-files question about a skills
     * file, built exactly like the key-binding drift fixture: the prompt
     * arrives through the hook chain, not from a hand-made frame.
     *
     * @return array{0: Chat, 1: string}
     */
    private function blockedModalChat(): array
    {
        $hooks = new HookManager(new HookRegistry());
        $hooks->register(new ProtectFilesHook());

        [$blocked] = (new Chat(
            history: [Message::user('write the skill')],
            inputBuf: '',
            backend: new EchoBackend(),
            projectRoot: $this->root . '/project',
        ))
            ->withSize(100, 30)
            ->registerTool('Edit', static fn (array $args): string => 'written')
            ->withHooks($hooks)
            ->update($this->modalCall('Edit', ['file_path' => $this->root . '/project/.candy-code/skills/a.md'], 'call_p1'));

        $this->assertNotNull($blocked->pendingPermission(), 'the policy guard must ask');

        return [$blocked, $this->root];
    }

    private function modalCall(string $tool, array $arguments, string $id): AssistantMsg
    {
        return new AssistantMsg(Message::assistant('running')->withToolCalls([new ToolCall($tool, $arguments, $id)]));
    }

    private function policyStoreOf(Chat $chat): ?PolicyPathGrants
    {
        $property = new \ReflectionProperty($chat, 'policySessionGrants');
        $property->setAccessible(true);

        return $property->getValue($chat);
    }
}
