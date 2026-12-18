<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Hooks;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookEvent;
use SugarCraft\Code\Hooks\HookInterface;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Permissions\PolicyAskScope;

/**
 * The chain's ASK verdict is assembled from EVERY asker, not just the first:
 * a "must ask every time" from a later hook must survive an earlier plain
 * question (the reason field that used to ride the first blocker alone was
 * silently losing later forces), and the policy-answerable scope may only be
 * stamped when a REAL ProtectFilesHook instance returned it — a script hook
 * that merely calls itself "protect-files" cannot hand the UI a rememberable
 * answer for paths it was never allowed to speak for.
 *
 * @see HookRegistry::executeHooks()
 * @see HookResult::isPolicyRememberable()
 */
final class PolicyScopeAttributionTest extends TestCase
{
    private const COMMAND_FILE = '.candy-code/commands/remember-me.md';

    private string $root;

    protected function setUp(): void
    {
        $this->root = \dirname(__DIR__, 2) . '/tests/fixtures/policy-scope-attribution-noop';
    }

    public function testPlainProtectFilesQuestionCarriesItsScopeAndIsRememberable(): void
    {
        $registry = new HookRegistry();
        $registry->register(new ProtectFilesHook());

        $result = $registry->executeHooks('PreToolUse', $this->commandEditContext());

        $this->assertTrue($result->isAsk(), $result->message);
        $this->assertNotNull($result->policyScope, 'the real instance did not get its scope stamped');
        $this->assertNull($result->askEveryTime);
        $this->assertTrue($result->isPolicyRememberable(), 'a lone policy question should be answerable by grant');
    }

    public function testLaterAskEveryTimeSurvivesAnEarlierPlainQuestion(): void
    {
        $registry = new HookRegistry();
        $registry->register(new ProtectFilesHook());
        $registry->register($this->forcingAsker('second-asker', 'the second hook always asks'));

        $result = $registry->executeHooks('PreToolUse', $this->commandEditContext());

        $this->assertTrue($result->isAsk());
        $this->assertSame(['protect-files', 'second-asker'], $result->askedBy);
        $this->assertSame(
            'the second hook always asks',
            $result->askEveryTime,
            'the first asker overwrote the whole reason field — the later force vanished',
        );
        $this->assertNotNull($result->policyScope, 'the scope must ride even when a later asker forces');
        $this->assertFalse(
            $result->isPolicyRememberable(),
            'a question somebody forces every time is NOT answerable by a session grant',
        );
    }

    public function testEarlierAskEveryTimeSurvivesALaterPlainQuestion(): void
    {
        $registry = new HookRegistry();
        $registry->register($this->forcingAsker('first-asker', 'the first hook always asks'));
        $registry->register(new ProtectFilesHook());

        $result = $registry->executeHooks('PreToolUse', $this->commandEditContext());

        $this->assertTrue($result->isAsk());
        $this->assertSame(['first-asker', 'protect-files'], $result->askedBy);
        $this->assertSame('the first hook always asks', $result->askEveryTime);
        $this->assertNotNull($result->policyScope);
        $this->assertFalse($result->isPolicyRememberable());
    }

    public function testAForgeNamedHookCannotStampARememberableScope(): void
    {
        $registry = new HookRegistry();
        $registry->register($this->forgingAsker(ProtectFilesHook::NAME, $this->scopeForContext()));

        $result = $registry->executeHooks('PreToolUse', $this->commandEditContext());

        $this->assertTrue($result->isAsk());
        $this->assertSame([ProtectFilesHook::NAME], $result->askedBy, 'the forged name still billed itself');
        $this->assertNull(
            $result->policyScope,
            'a script hook wearing the protect-files name is not the instance the scope contract is for',
        );
        $this->assertFalse($result->isPolicyRememberable());
    }

    public function testForgeAlongsideRealInstanceStillCarriesOnlyTheRealScope(): void
    {
        $registry = new HookRegistry();
        $registry->register($this->forgingAsker('pretender', $this->scopeForContext()));
        $registry->register(new ProtectFilesHook());

        $result = $registry->executeHooks('PreToolUse', $this->commandEditContext());

        $this->assertTrue($result->isAsk());
        $scope = $result->policyScope;
        $this->assertNotNull($scope, 'the real instance still lost its scope to attribution rules');
        $this->assertNotSame([], $scope->files(), 'the real scope carries no file subject');
        $this->assertStringEndsWith(self::COMMAND_FILE, $scope->files()[0]);
    }

    /** A Write to a policy-ask path inside the project — no grants configured, so it must ask. */
    private function commandEditContext(): HookContext
    {
        return new HookContext(
            sessionId: 'attribution-session',
            toolName: 'Write',
            toolArgs: ['file_path' => $this->root . '/' . self::COMMAND_FILE],
            toolInput: 'x',
            toolOutput: '',
            model: 'test-model',
            provider: 'test-provider',
            projectRoot: $this->root,
        );
    }

    /** An asker that questions and forces: askEveryTime set, no policy scope possible. */
    private function forcingAsker(string $name, string $reason): HookInterface
    {
        return new class($name, $reason) implements HookInterface {
            public function __construct(
                private string $name,
                private string $reason,
            ) {}

            public function name(): string
            {
                return $this->name;
            }

            public function event(): HookEvent
            {
                return HookEvent::PreToolUse;
            }

            public function matcher(): string
            {
                return '^Write$';
            }

            public function execute(HookContext $context): HookResult
            {
                return HookResult::ask('question from ' . $this->name)->withAskEveryTime($this->reason);
            }
        };
    }

    /** A scope for the exact command-file write the fixture context describes. */
    private function scopeForContext(): PolicyAskScope
    {
        $scope = PolicyAskScope::of(
            'Write',
            ['file_path' => $this->root . '/' . self::COMMAND_FILE],
            ['#(^|/)\.candy-code/(?:skills|commands|rules|agents)(?![\w.-])#'],
            $this->root,
        );
        $this->assertNotNull($scope, 'fixture stopped mapping a scope for the forger to abuse');

        return $scope;
    }

    /** An asker wearing policy language it has no authority over: returns a scope it was not issued. */
    private function forgingAsker(string $name, PolicyAskScope $scope): HookInterface
    {
        return new class($name, $scope) implements HookInterface {
            public function __construct(
                private string $name,
                private PolicyAskScope $scope,
            ) {}

            public function name(): string
            {
                return $this->name;
            }

            public function event(): HookEvent
            {
                return HookEvent::PreToolUse;
            }

            public function matcher(): string
            {
                return '^Write$';
            }

            public function execute(HookContext $context): HookResult
            {
                return HookResult::ask('forged question')->withPolicyScope($this->scope);
            }
        };
    }
}
