<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Backend;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Context\CompactorConfig;
use SugarCraft\Code\Context\InstructionFileLoader;
use SugarCraft\Code\Context\RulesState;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Memory\MemoryStore;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PolicyPathGrants;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Providers\EmbeddingsRequest;
use SugarCraft\Code\Providers\EmbeddingsResponse;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Support\SiblingSpendLedger;

/**
 * Audit B5: two withers rebuilt the backend with a hand-written POSITIONAL
 * argument list that stopped two parameters short, so `$spendCapUsd` and
 * `$sessionSpendAtStartUsd` fell back to their defaults — any
 * `withMemoryStore()` / `withPermissionApprover()` called after
 * `withSpendCap()` silently took the mid-turn spend cap off.
 *
 * The first test pins that exact chain. The sweep below pins the CLASS of
 * bug: every public wither must carry every constructor field it does not
 * own, measured against a backend whose every field holds a distinctive
 * non-default value (a default-valued baseline would let a dropped argument
 * read as "preserved"). The roster test makes a new wither that nobody adds
 * to the sweep go red rather than slip past it.
 */
final class EngineBackendWitherPreservesStateTest extends TestCase
{
    public function testSpendCapSurvivesMemoryStoreAndPermissionApproverWithers(): void
    {
        $backend = EngineBackend::new($this->provider(), 'm')
            ->withSpendCap(1.0, 0.25)
            ->withMemoryStore(null)
            ->withPermissionApprover(static fn(): bool => true);

        $state = $this->state($backend);
        $this->assertSame(1.0, $state['spendCapUsd']);
        $this->assertSame(0.25, $state['sessionSpendAtStartUsd']);
    }

    /**
     * @return array<string, array{\Closure(EngineBackend): EngineBackend, list<string>}>
     */
    public static function withers(): array
    {
        return [
            'withTools' => [static fn(EngineBackend $b): EngineBackend => $b->withTools([]), ['tools']],
            'withSkills' => [static fn(EngineBackend $b): EngineBackend => $b->withSkills([]), ['skills']],
            'withSkillRegistry' => [
                static fn(EngineBackend $b): EngineBackend => $b->withSkillRegistry(self::blank(SkillRegistry::class)),
                ['skillRegistry'],
            ],
            'withInstructionLoader' => [
                static fn(EngineBackend $b): EngineBackend => $b->withInstructionLoader(self::blank(InstructionFileLoader::class)),
                ['instructionLoader'],
            ],
            'withHooks' => [
                static fn(EngineBackend $b): EngineBackend => $b->withHooks(new HookManager(new HookRegistry())),
                ['hookManager', 'hooksDisabled'],
            ],
            'withPermissionGate' => [
                static fn(EngineBackend $b): EngineBackend => $b->withPermissionGate(new PermissionGate(PermissionMode::Default)),
                ['permissionGate'],
            ],
            // The session policy snapshot rides every clone like the gate does:
            // a turn built from an approved write must not lose it.
            'withPolicyGrants' => [
                static fn(EngineBackend $b): EngineBackend => $b->withPolicyGrants(PolicyPathGrants::new()->withFile('/populated-policy-file')),
                ['policyGrants'],
            ],
            'withPermissionApprover' => [
                static fn(EngineBackend $b): EngineBackend => $b->withPermissionApprover(static fn(): bool => false),
                ['permissionApprover'],
            ],
            // C-TOOL-6.h: the parent's client-call route and the child's
            // channel caller, each carried exactly like the approver.
            'withClientCallSink' => [
                static fn(EngineBackend $b): EngineBackend => $b->withClientCallSink(static function (): void {}),
                ['clientCallSink'],
            ],
            'withClientCaller' => [
                static fn(EngineBackend $b): EngineBackend => $b->withClientCaller(static fn(): bool => true),
                ['clientCaller'],
            ],
            'withoutHooks' => [
                static fn(EngineBackend $b): EngineBackend => $b->withoutHooks(),
                ['hookManager', 'hooksDisabled'],
            ],
            'withoutRepositoryContext' => [
                static fn(EngineBackend $b): EngineBackend => $b->withoutRepositoryContext(),
                ['repositoryContext'],
            ],
            'withRoot' => [static fn(EngineBackend $b): EngineBackend => $b->withRoot('/other'), ['root']],
            // N-P3b: `/model <provider> <model>` pins the engine's wire model.
            'withModel' => [static fn(EngineBackend $b): EngineBackend => $b->withModel('other-model'), ['model']],
            'withMemoryStore' => [
                static fn(EngineBackend $b): EngineBackend => $b->withMemoryStore(null),
                ['memoryStore'],
            ],
            'withRulesState' => [
                static fn(EngineBackend $b): EngineBackend => $b->withRulesState(null),
                ['rulesState'],
            ],
            'withMaxSteps' => [static fn(EngineBackend $b): EngineBackend => $b->withMaxSteps(3), ['maxSteps']],
            // AUT-4 (w3h): the JSON Answer Contract a --json-schema turn asks for.
            'withJsonSchema' => [
                static fn(EngineBackend $b): EngineBackend => $b->withJsonSchema(['type' => 'object']),
                ['jsonSchema'],
            ],
            'withSpendCap' => [
                static fn(EngineBackend $b): EngineBackend => $b->withSpendCap(9.0, 4.0),
                ['spendCapUsd', 'sessionSpendAtStartUsd'],
            ],
            // Audit B4-rem: the forked group member's shared spend file.
            'withSiblingSpend' => [
                static fn(EngineBackend $b): EngineBackend => $b->withSiblingSpend(self::blank(SiblingSpendLedger::class)),
                ['siblingSpend'],
            ],
            'withStepUsageObserver' => [
                static fn(EngineBackend $b): EngineBackend => $b->withStepUsageObserver(static function (): void {}),
                ['stepUsageObserver'],
            ],
            'withChunkUsageObserver' => [
                static fn(EngineBackend $b): EngineBackend => $b->withChunkUsageObserver(static function (): void {}),
                ['chunkUsageObserver'],
            ],
            // Step 4.2: a delegated turn's argument-scoped preset grant.
            'withPrimaryGrant' => [
                static fn(EngineBackend $b): EngineBackend => $b->withPrimaryGrant(
                    self::blank(\SugarCraft\Code\Hooks\BuiltIn\SubAgentGrantHook::class),
                ),
                ['primaryGrant'],
            ],
            'withSubAgentGrant' => [
                static fn(EngineBackend $b): EngineBackend => $b->withSubAgentGrant(
                    self::blank(\SugarCraft\Code\Hooks\BuiltIn\SubAgentGrantHook::class),
                ),
                ['subAgentGrant'],
            ],
            // Roadmap P-D1: a delegated run's mailbox, drained per step.
            'withTurnInbox' => [
                static fn(EngineBackend $b): EngineBackend => $b->withTurnInbox(null),
                ['turnInbox'],
            ],
            // Roadmap 4.7-2: the context share a run is told to wrap up at.
            'withWrapUpAt' => [
                static fn(EngineBackend $b): EngineBackend => $b->withWrapUpAt(70),
                ['wrapUpAtPercent'],
            ],
            // Step 0.16: the per-turn cap on concurrent delegated runs.
            'withMaxConcurrentDelegations' => [
                static fn(EngineBackend $b): EngineBackend => $b->withMaxConcurrentDelegations(9),
                ['maxConcurrentDelegations'],
            ],
            // Step 0.13-a: the session every turn's App and request carry.
            'withSessionId' => [
                static fn(EngineBackend $b): EngineBackend => $b->withSessionId('other-session'),
                ['sessionId'],
            ],
            // A delegated run's own session-affinity seed.
            'withAffinityKey' => [
                static fn(EngineBackend $b): EngineBackend => $b->withAffinityKey('other-affinity'),
                ['affinityKey'],
            ],
            // The configured provider name a spawned daemon resolves from.
            'withProviderName' => [
                static fn(EngineBackend $b): EngineBackend => $b->withProviderName('other-provider-name'),
                ['providerName'],
            ],
            // ISS-021: the prompt memo a restricted background turn swaps out.
            'withSessionPromptMemo' => [
                static fn(EngineBackend $b): EngineBackend => $b->withSessionPromptMemo(\SugarCraft\Code\Context\SessionPromptMemo::new()),
                ['sessionPromptMemo'],
            ],
            // Roadmap 2.4-2: the launch-time model every summary goes to.
            'withSummaryModel' => [
                static fn(EngineBackend $b): EngineBackend => $b->withSummaryModel('other-summary-model'),
                ['summaryModel'],
            ],
            // Roadmap 2.2-2: the session ledger the next turn starts from.
            'withContextLedger' => [
                static fn(EngineBackend $b): EngineBackend => $b->withContextLedger(\SugarCraft\Code\Context\Pruning\ContextLedger::new()->withRefsAssigned([new \SugarCraft\Code\Messages\ToolResultMessage('other', 'x')])),
                ['contextLedger'],
            ],
            // Roadmap 4.1-1: a delegated run's preset reasoning effort.
            'withReasoningEffort' => [
                static fn(EngineBackend $b): EngineBackend => $b->withReasoningEffort('low'),
                ['reasoningEffort'],
            ],
            // C-PRV-3.a: the service tier word. The sweep's provider is a plain
            // ProviderInterface, so no ShapesServiceTier leg fires and the
            // provider field is preserved, not owned.
            'withServiceTier' => [
                static fn(EngineBackend $b): EngineBackend => $b->withServiceTier('fast'),
                ['serviceTier'],
            ],
            // C-PRV-4.a: the host gate's mode, threaded into the provider when
            // it honours one. The sweep's provider is a plain
            // ProviderInterface, so the stand-down leg copies the engine with
            // the SAME provider object in hand — preserved, not owned.
            'withJailAllow' => [
                static fn(EngineBackend $b): EngineBackend => $b->withJailAllow([['path' => '/tmp/x', 'mode' => 'r']]),
                ['tools'],
            ],
            'withHostPermissionMode' => [
                static fn(EngineBackend $b): EngineBackend => $b->withHostPermissionMode(PermissionMode::Plan),
                [],
            ],
            // C-AGT-4.a: the applied primary agent's body section (null = slot shut).
            'withAgentInstructions' => [
                static fn(EngineBackend $b): EngineBackend => $b->withAgentInstructions('You review.'),
                ['agentInstructions'],
            ],
            // C-CTX-4.g: the headless --append-system-prompt rules text
            // carried to the one Runtime construction site (null = no append).
            'withAppendedSystemPrompt' => [
                static fn(EngineBackend $b): EngineBackend => $b->withAppendedSystemPrompt('append the standing rules'),
                ['appendedSystemPrompt'],
            ],
            // Audit R1: the per-turn App's compaction budgets.
            'withCompactorConfig' => [
                static fn(EngineBackend $b): EngineBackend => $b->withCompactorConfig(new CompactorConfig(skillBudgetPerSkill: 7)),
                ['compactorConfig'],
            ],
            // Registers onto a CLONE of the manager (audit F-J5), so it owns
            // hookManager; it owns hooksDisabled too (re-asserted false), and
            // tools, whose path-resolving members it re-jails to the worktree,
            // and root (roadmap 4.9), so the run is told where it works.
            'withWorktreeRoot' => [
                static fn(EngineBackend $b): EngineBackend => $b->withWorktreeRoot('/wt'),
                ['hookManager', 'hooksDisabled', 'tools', 'root', 'worktreeJail'],
            ],
        ];
    }

    /**
     * @param \Closure(EngineBackend): EngineBackend $wither
     * @param list<string>                         $owned
     */
    #[DataProvider('withers')]
    public function testWitherPreservesEveryFieldItDoesNotOwn(\Closure $wither, array $owned): void
    {
        $before = $this->populated();
        $after = $wither($before);

        $this->assertNotSame($before, $after, 'a wither must return a new instance');

        $expected = $this->state($before);
        $actual = $this->state($after);
        $this->assertSame(array_keys($expected), array_keys($actual));

        foreach ($expected as $field => $value) {
            if (in_array($field, $owned, true)) {
                continue;
            }
            $this->assertSame($value, $actual[$field], "wither dropped or altered `\${$field}`");
        }
    }

    /** The specific values each wither is contracted to write. */
    public function testWitherOwnedFieldSemantics(): void
    {
        $base = $this->populated();

        $hooks = new HookManager(new HookRegistry());
        $s = $this->state($base->withoutHooks()->withHooks($hooks));
        $this->assertSame($hooks, $s['hookManager']);
        $this->assertFalse($s['hooksDisabled']);

        $s = $this->state($base->withoutHooks());
        $this->assertNull($s['hookManager']);
        $this->assertTrue($s['hooksDisabled']);

        $this->assertSame(1, $this->state($base->withMaxSteps(0))['maxSteps']);
        $this->assertSame(1, $this->state($base->withMaxSteps(-5))['maxSteps']);
        $this->assertSame(3, $this->state($base->withMaxSteps(3))['maxSteps']);

        $this->assertSame(1, $this->state($base->withMaxConcurrentDelegations(0))['maxConcurrentDelegations']);
        $this->assertSame(7, $this->state($base->withMaxConcurrentDelegations(7))['maxConcurrentDelegations']);
        $this->assertNull($this->state($base->withMaxConcurrentDelegations(null))['maxConcurrentDelegations']);

        $this->assertSame('s-2', $this->state($base->withSessionId('s-2'))['sessionId']);
        $this->assertNull($this->state($base->withSessionId(''))['sessionId'], 'a blank id is no session');
        $this->assertNull($this->state($base->withSessionId(null))['sessionId']);
        $this->assertSame('k-2', $this->state($base->withAffinityKey('k-2'))['affinityKey']);
        $this->assertNull($this->state($base->withAffinityKey(''))['affinityKey'], 'a blank key is no key');
        $this->assertNull($this->state($base->withAffinityKey(null))['affinityKey']);

        $s = $this->state($base->withSpendCap(null));
        $this->assertNull($s['spendCapUsd']);
        $this->assertSame(0.0, $s['sessionSpendAtStartUsd']);

        // With hooks off, the worktree still re-jails the tools (audit F-J5)
        // but registers no hook: the opt-out is kept, not re-armed.
        $disabled = $base->withoutHooks();
        $s = $this->state($disabled->withWorktreeRoot('/wt'));
        $this->assertNull($s['hookManager']);
        $this->assertTrue($s['hooksDisabled']);

        $s = $this->state(EngineBackend::new($this->provider(), 'm')->withWorktreeRoot('/wt'));
        $this->assertInstanceOf(HookManager::class, $s['hookManager']);
        $this->assertFalse($s['hooksDisabled']);
    }

    /**
     * Audit F-J5: `withWorktreeRoot()` registered its worktree-scoped Bash
     * guard on the receiver's own manager, so the PARENT backend's chain also
     * started denying paths outside the sub-agent's worktree.
     */
    public function testWithWorktreeRootLeavesTheReceiversHookChainAlone(): void
    {
        $shared = new HookManager(new HookRegistry());
        $parent = EngineBackend::new($this->provider(), 'm')->withHooks($shared);

        $child = $parent->withWorktreeRoot('/wt');

        $this->assertNull(
            $shared->hook('PreToolUse', 'bash-escape-deny'),
            'the parent backend\'s manager gained the worktree guard',
        );
        $this->assertNull($shared->hook('PreToolUse', 'protect-files'));
        $this->assertSame($shared, $this->state($parent)['hookManager']);

        $childManager = $this->state($child)['hookManager'];
        $this->assertInstanceOf(HookManager::class, $childManager);
        $this->assertNotSame($shared, $childManager);
        $this->assertNotNull($childManager->hook('PreToolUse', 'bash-escape-deny'));
    }

    /**
     * C-CTX-4.g: the carrier must not just STORE the rules text — the ONE
     * Runtime construction site must READ it, or the splice leg in
     * systemPromptSections() stays dead code behind a green wither sweep.
     */
    public function testWithAppendedSystemPromptFeedsTheRuntimeItConstructs(): void
    {
        $hooks = new HookManager(new HookRegistry());
        $backend = EngineBackend::new($this->provider(), 'm')->withAppendedSystemPrompt('be terse');

        $newRuntime = new \ReflectionMethod(EngineBackend::class, 'newRuntime');
        $property = new \ReflectionProperty(\SugarCraft\Code\Runtime::class, 'appendedSystemPrompt');

        $this->assertSame('be terse', $property->getValue($newRuntime->invoke($backend, $hooks)));
        $this->assertNull(
            $property->getValue($newRuntime->invoke(EngineBackend::new($this->provider(), 'm'), $hooks)),
            'no wither, no append — the flag-absent prompt stays byte-identical',
        );
    }

    public function testSweepCoversEveryPublicWither(): void
    {
        $declared = [];
        foreach ((new \ReflectionClass(EngineBackend::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
            if (!$m->isStatic() && preg_match('/^with(out)?[A-Z]/', $m->getName()) === 1) {
                $declared[] = $m->getName();
            }
        }
        sort($declared);
        $covered = array_keys(self::withers());
        sort($covered);

        $this->assertSame($declared, $covered, 'add every new EngineBackend wither to withers()');
    }

    /** Every constructor field set to a distinctive, non-default value. */
    private function populated(): EngineBackend
    {
        return new EngineBackend(
            provider: $this->provider(),
            model: 'populated-model',
            tools: ['tool-sentinel'],
            skills: ['skill-sentinel'],
            hookManager: new HookManager(new HookRegistry()),
            maxSteps: 5,
            hooksDisabled: false,
            skillRegistry: self::blank(SkillRegistry::class),
            instructionLoader: self::blank(InstructionFileLoader::class),
            root: '/populated',
            permissionGate: new PermissionGate(PermissionMode::BypassPermissions),
            permissionApprover: static fn(): bool => true,
            clientCallSink: static function (): void {},
            clientCaller: static fn(): bool => true,
            memoryStore: self::blank(MemoryStore::class),
            rulesState: RulesState::new(),
            spendCapUsd: 2.5,
            sessionSpendAtStartUsd: 0.75,
            siblingSpend: self::blank(SiblingSpendLedger::class),
            compactorConfig: new CompactorConfig(skillBudgetPerSkill: 3),
            stepUsageObserver: static function (): void {},
            maxConcurrentDelegations: 3,
            sessionId: 'populated-session',
            summaryModel: 'populated-summary-model',
            contextLedger: \SugarCraft\Code\Context\Pruning\ContextLedger::new()->withRefsAssigned([new \SugarCraft\Code\Messages\ToolResultMessage('populated', 'x')]),
            reasoningEffort: 'xhigh',
            turnInbox: self::blank(\SugarCraft\Code\Backend\MailboxTurnInbox::class),
            wrapUpAtPercent: 50,
            chunkUsageObserver: static function (): void {},
            affinityKey: 'populated-affinity',
            policyGrants: PolicyPathGrants::new()->withFile('/baseline-policy-file'),
            providerName: 'populated-provider-name',
        );
    }

    /**
     * Every constructor-promoted field, keyed by name — the constructor's own
     * parameter list is the roster, so a new parameter joins the sweep
     * without anyone editing this test.
     *
     * @return array<string, mixed>
     */
    private function state(EngineBackend $backend): array
    {
        $out = [];
        $ctor = (new \ReflectionClass(EngineBackend::class))->getConstructor();
        self::assertNotNull($ctor);
        foreach ($ctor->getParameters() as $param) {
            $out[$param->getName()] = (new \ReflectionProperty(EngineBackend::class, $param->getName()))->getValue($backend);
        }

        return $out;
    }

    /**
     * Identity is all the sweep compares, so collaborators whose constructors
     * touch the filesystem are built without running them.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private static function blank(string $class): object
    {
        return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    private function provider(): ProviderInterface
    {
        return new class implements ProviderInterface {
            public function name(): string { return 'stub'; }
            public function supportsStreaming(): bool { return false; }
            public function supportsFunctionCalling(): bool { return false; }
            public function supportsVision(): bool { return false; }
            public function supportsDocuments(): bool { return false; }
            public function supportsJsonSchema(): bool { return false; }
            public function contextWindow(): int { return 1000; }
            public function costPer1kTokens(string $model, string $direction): ?float { return null; }
            public function complete(CompleteRequest $request): CompleteResponse
            {
                throw new \LogicException('not called');
            }
            public function completeStream(CompleteRequest $request): \Generator
            {
                yield from [];
            }
            public function embeddings(EmbeddingsRequest $request): EmbeddingsResponse
            {
                throw new \LogicException('not called');
            }
        };
    }
}
