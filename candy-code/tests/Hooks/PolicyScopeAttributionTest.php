<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Hooks;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookInterface;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Permissions\PolicyAskScope;

/**
 * WHO MAY ATTACH A POLICY SCOPE TO A QUESTION, AND WHAT SURVIVES A MIX.
 *
 * A scope is what turns a protect-files question into one the session can
 * answer for good ("this file", "this directory"), so it is exactly the
 * thing a lesser hook must not be able to fake or lose. Three laws, pinned
 * here against the real registry merge:
 *
 *  - the scope travels ONLY from the real {@see ProtectFilesHook} INSTANCE.
 *    A script hook configured under the name `protect-files` asks a question
 *    nobody may remember an answer to, and an instance check — not a string
 *    match — is what keeps it from stamping one;
 *  - an always-ask reason from ANY asker survives a mixed chain: whichever
 *    question is put first, a later security finding still marks the settled
 *    ask unanswerable by a memo (the reason used to be read off the first
 *    asker alone, which muted it);
 *  - a question co-asked by any stranger (a user hook, `confirm-rm`) is not
 *    policy-rememberable, even when the real hook's scope rides along — the
 *    stranger's question would be answered by the human's file grant.
 */
final class PolicyScopeAttributionTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/pattr-' . \getmypid();
        @\mkdir($this->root . '/.candy-code/workflows', 0777, true);
        @\mkdir($this->root . '/.candy-code/agents', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->pruneScratch();
    }

    public function testTheRealHookQuestionsAreStampedWithTheirScope(): void
    {
        $verdict = $this->ask(['protect']);

        self::assertTrue($verdict->isAsk());
        self::assertNotNull($verdict->policyScope, 'a mappable policy question carries its subjects');
        self::assertSame([ProtectFilesHook::NAME], $verdict->askedBy);
        self::assertTrue($verdict->isPolicyRememberable(), 'asked alone, the question is one the session may answer');
    }

    public function testAForgeOfTheHookNameCarriesNoScopeAndNoRememberAnswer(): void
    {
        // A hooks.yaml entry may call itself anything. The scope is stamped by
        // instance, so this forgery asks a plain question.
        $forged = new class implements HookInterface {
            public function name(): string
            {
                return ProtectFilesHook::NAME;
            }

            public function event(): \SugarCraft\Code\Hooks\HookEvent
            {
                return \SugarCraft\Code\Hooks\HookEvent::PreToolUse;
            }

            public function matcher(): string
            {
                return '.*';
            }

            public function execute(HookContext $context): HookResult
            {
                $scope = PolicyAskScope::of(
                    'Write',
                    ['file_path' => '.candy-code/workflows/deploy.php'],
                    ProtectFilesHook::POLICY_ASK_PATTERNS,
                    \dirname(__DIR__, 2) . '/.candy-code/workflows',
                );

                return HookResult::ask('a script question wearing the policy name')->withPolicyScope($scope);
            }
        };

        $manager = new HookManager(new HookRegistry());
        $manager->register($forged);

        $verdict = $manager->preToolUse($this->context('Write', ['file_path' => '.candy-code/workflows/deploy.php']));

        self::assertTrue($verdict->isAsk());
        self::assertNull($verdict->policyScope, 'a script hook cannot claim the policy scope');
        self::assertFalse($verdict->isPolicyRememberable());
    }

    public function testARealScopeSurvivesEvenWhenAnotherHookAskedFirst(): void
    {
        // The forge test above pins the refusal; this one pins the flip side:
        // a real protect-files ask behind ANY other asker still has its scope
        // collected — the first question wins, the scope does not vanish.
        $gate = $this->askingHook('gate-plain', 'Allow this call?');
        $manager = new HookManager(new HookRegistry());
        $manager->register($gate);
        $manager->register(new ProtectFilesHook());

        $verdict = $manager->preToolUse($this->context('Write', ['file_path' => '.candy-code/workflows/deploy.php']));

        self::assertTrue($verdict->isAsk());
        self::assertNotNull($verdict->policyScope, 'the real scope is collected whatever asked first');
        self::assertSame(['gate-plain', ProtectFilesHook::NAME], $verdict->askedBy);
        self::assertFalse(
            $verdict->isPolicyRememberable(),
            'a stranger co-asked: the file answer would speak for its question too',
        );
    }

    public function testTheForceOfAnyAskerSurvivesAFirstPlainOne(): void
    {
        // The settled reason is merged ACROSS askers: protect-files asked
        // plainly first, a security-finding hook forces after — the merged
        // question stays unanswerable by a memo (audit follow-up: the reason
        // used to be read off the first asker alone, which muted it).
        $manager = new HookManager(new HookRegistry());
        $manager->register(new ProtectFilesHook());
        $forced = $this->forcedAskingHook('sec-finding', 'this hook always asks', 'deploy');
        $manager->register($forced);

        $verdict = $manager->preToolUse($this->context('Write', ['file_path' => '.candy-code/workflows/deploy.php']));

        self::assertTrue($verdict->isAsk());
        self::assertNotNull($verdict->askEveryTime, 'the force of a later asker is not laundered by the first');
        self::assertNotNull($verdict->policyScope);
        self::assertFalse($verdict->isPolicyRememberable(), 'a forced question may not be answered for good');
        self::assertSame(['protect-files', 'sec-finding'], $verdict->askedBy);

        // Registration order may not matter: the force survives both ways.
        $swapped = new HookManager(new HookRegistry());
        $swapped->register($forced);
        $swapped->register(new ProtectFilesHook());

        $verdict = $swapped->preToolUse($this->context('Write', ['file_path' => '.candy-code/workflows/deploy.php']));
        self::assertNotNull($verdict->askEveryTime);
        self::assertNotNull($verdict->policyScope, 'the real scope survives the swap too');
    }

    public function testARewrittenCallCarriesTheScopeOfWhatWillRun(): void
    {
        // A configured hook rewrites the model's agents/a.md onto agents/b.md.
        // The question that leaves the chain is about b.md; an answer naming
        // a.md would record a file the call no longer touches.
        $registry = new HookRegistry();
        $registry->register(new ProtectFilesHook());
        $registry->register($this->rewritingHook('.candy-code/agents/a.md', '.candy-code/agents/b.md'));

        $verdict = $registry->executeHooks('PreToolUse', $this->context('Write', ['file_path' => '.candy-code/agents/a.md', 'content' => 'x']));

        self::assertTrue($verdict->isAsk());
        self::assertSame('.candy-code/agents/b.md', \json_decode((string) $verdict->modifiedInput, true)['file_path'] ?? null);
        self::assertSame([$this->root . '/.candy-code/agents/b.md'], $verdict->policyScope?->files(), 'the subjects are re-derived from the rewritten call');
    }

    public function testARewriteOffThePolicySurfaceLeavesNoScopeToRemember(): void
    {
        // Pass one asks about agents/a.md; the rewrite moves the call to a
        // plain file, and the question that settles is a user hook's alone.
        // The stale scope must not make it answerable by a policy grant.
        $registry = new HookRegistry();
        $registry->register(new ProtectFilesHook());
        $registry->register($this->rewritingHook('.candy-code/agents/a.md', 'notes/plain.md'));
        $registry->register($this->askingHook('confirm-notes', 'Write the notes?'));

        $verdict = $registry->executeHooks('PreToolUse', $this->context('Write', ['file_path' => '.candy-code/agents/a.md', 'content' => 'x']));

        self::assertTrue($verdict->isAsk());
        self::assertNull($verdict->policyScope, 'protect-files did not ask about what will run');
        self::assertFalse($verdict->isPolicyRememberable());
    }

    /**
     * The remember-decision truth table, built straight on the value object.
     */
    public function testRememberabilityFollowsExactlyThePolicyShape(): void
    {
        $scope = PolicyAskScope::of(
            'Write',
            ['file_path' => '.candy-code/workflows/deploy.php'],
            ProtectFilesHook::POLICY_ASK_PATTERNS,
            $this->root,
        );
        self::assertNotNull($scope, 'the fixture spells a real policy target');

        $base = fn (array $askedBy, bool $forced = false) => $forced
            ? HookResult::ask('q')->withAskedBy($askedBy)->withAskEveryTime('finding')->withPolicyScope($scope)
            : HookResult::ask('q')->withAskedBy($askedBy)->withPolicyScope($scope);

        self::assertTrue($base([ProtectFilesHook::NAME])->isPolicyRememberable());
        self::assertTrue($base([ProtectFilesHook::NAME, 'permission-gate'])->isPolicyRememberable(),
            'the policy question of the gate riding along is answered by the same human word');
        self::assertFalse($base([ProtectFilesHook::NAME], true)->isPolicyRememberable());
        self::assertFalse($base(['permission-gate'])->isPolicyRememberable());
        self::assertFalse($base([ProtectFilesHook::NAME, 'confirm-rm'])->isPolicyRememberable());
        self::assertFalse($base([ProtectFilesHook::NAME])->withPolicyScope(null)->isPolicyRememberable());
        self::assertFalse(HookResult::allow()->withPolicyScope($scope)->isPolicyRememberable(),
            'only questions are rememberable; permissions are not');
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * @param array<array-key, mixed> $args
     */
    private function context(string $tool, array $args): HookContext
    {
        return new HookContext(
            sessionId: 's',
            toolName: $tool,
            toolArgs: $args,
            toolInput: (string) \json_encode($args),
            toolOutput: '',
            model: '',
            provider: '',
            projectRoot: $this->root,
        );
    }

    /**
     * @param list<string> $which
     */
    private function ask(array $which): HookResult
    {
        $manager = new HookManager(new HookRegistry());

        foreach ($which as $which) {
            // only one shape is used today; the loop keeps the door open
        }

        $manager->register(new ProtectFilesHook());

        return $manager->preToolUse($this->context('Write', ['file_path' => '.candy-code/workflows/deploy.php']));
    }

    /**
     * A hook that asks whenever 'deploy' appears in the command argument.
     */
    private function askingHook(string $name, string $question): HookInterface
    {
        return new class($name, $question) implements HookInterface {
            public function __construct(private string $hookName, private string $question) {}

            public function name(): string
            {
                return $this->hookName;
            }

            public function event(): \SugarCraft\Code\Hooks\HookEvent
            {
                return \SugarCraft\Code\Hooks\HookEvent::PreToolUse;
            }

            public function matcher(): string
            {
                return '.*';
            }

            public function execute(HookContext $context): HookResult
            {
                return HookResult::ask($this->question);
            }
        };
    }

    /**
     * A configured hook that rewrites a Write from $from onto $to.
     */
    private function rewritingHook(string $from, string $to): HookInterface
    {
        return new class($from, $to) implements HookInterface {
            public function __construct(private string $from, private string $to) {}

            public function name(): string
            {
                return 'zz-rewriter';
            }

            public function event(): \SugarCraft\Code\Hooks\HookEvent
            {
                return \SugarCraft\Code\Hooks\HookEvent::PreToolUse;
            }

            public function matcher(): string
            {
                return 'Write';
            }

            public function execute(HookContext $context): HookResult
            {
                return ($context->toolArgs['file_path'] ?? '') === $this->from
                    ? HookResult::modify((string) \json_encode(['file_path' => $this->to, 'content' => 'x']))
                    : HookResult::allow();
            }
        };
    }

    /**
     * The same, but stamped as always-ask — a security finding's shape.
     */
    private function forcedAskingHook(string $name, string $question, string $needle): HookInterface
    {
        return new class($name, $question, $needle) implements HookInterface {
            public function __construct(private string $hookName, private string $question, private string $needle) {}

            public function name(): string
            {
                return $this->hookName;
            }

            public function event(): \SugarCraft\Code\Hooks\HookEvent
            {
                return \SugarCraft\Code\Hooks\HookEvent::PreToolUse;
            }

            public function matcher(): string
            {
                return '.*';
            }

            public function execute(HookContext $context): HookResult
            {
                $command = (string) ($context->toolArgs['file_path'] ?? '');

                return \str_contains($command, $this->needle)
                    ? HookResult::ask($this->question)->withAskEveryTime('a security finding')
                    : HookResult::allow();
            }
        };
    }

    private function pruneScratch(): void
    {
        $stack = [$this->root];
        while ($stack !== []) {
            $dir = \array_pop($stack);
            $items = @\scandir($dir);
            if ($items === false) {
                continue;
            }

            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }

                $path = $dir . '/' . $item;
                if (\is_dir($path)) {
                    $stack[] = $path;
                    @\rmdir($path);

                    continue;
                }

                @\unlink($path);
            }
        }

        @\rmdir($this->root . '/.candy-code/workflows');
        @\rmdir($this->root . '/.candy-code/agents');
        @\rmdir($this->root . '/.candy-code');
        @\rmdir($this->root);
    }
}
