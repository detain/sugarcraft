<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Backend;

use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Hooks\HookEvent;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PolicyPathGrants;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Providers\EmbeddingsRequest;
use SugarCraft\Code\Providers\EmbeddingsResponse;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Tools\PathJail;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Backend\EngineBackend;
use PHPUnit\Framework\TestCase;

/**
 * The session's policy grants ride the turn, not the launch chain.
 *
 * A remembered answer ("allow changes to this file this session") lives in
 * PolicyPathGrants on Chat/SessionHost memory; each turn's backend carries a
 * snapshot of it, and the per-turn hook chain — never the shared launch
 * manager — receives that snapshot. These pins hold the three edges of that
 * contract: the snapshot survives withering, it reaches the question that
 * decides the ask, and the guard's lazy mode read follows the CLONE's gate
 * rather than the launch one it was built next to.
 */
final class EngineBackendPolicyGrantsSnapshotTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/u1bc-pgs-' . uniqid('r', true);
        mkdir($this->root . '/.candy-code/skills', 0777, true);
        mkdir($this->root . '/.candy-code/workflows', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (['.candy-code/skills', '.candy-code/workflows', '.candy-code', ''] as $dir) {
            @rmdir($this->root . ($dir === '' ? '' : '/' . $dir));
        }
    }

    /**
     * A snapshot is backend state: the wither set must carry it the way it
     * carries everything else the turn consults.
     */
    public function testTheSnapshotSurvivesUnrelatedWithering(): void
    {
        $grants = PolicyPathGrants::new()->withFile($this->canonical('.candy-code/skills/n.md'));

        $backend = (new EngineBackend($this->toolThenAnswerProvider(), 'test'))
            ->withPolicyGrants($grants)
            ->withMaxSteps(4);

        $this->assertSame($grants, $backend->policyGrants());
    }

    public function testAnAbsentSnapshotReadsAsNoGrants(): void
    {
        $this->assertNull((new EngineBackend($this->toolThenAnswerProvider(), 'test'))->policyGrants());
    }

    /**
     * The decision edge: a covered file answers the policy question without
     * ever putting it to the approver — through the engine, so the grants must
     * have reached the per-turn chain's ProtectFilesHook. Sibling paths keep
     * their question; coverage is per subject, never per directory by accident.
     */
    public function testAFileGrantAnswersThatFilesPolicyQuestionThroughTheEngine(): void
    {
        $covered = $this->canonical('.candy-code/skills/n.md');
        $grants = PolicyPathGrants::new()->withFile($covered);

        $asked = [];
        $tool = $this->recordingTool();
        $manager = new HookManager($registry = new HookRegistry());
        $manager->registerBuiltIns();
        $launchProtect = $registry->get(HookEvent::PreToolUse->value, ProtectFilesHook::NAME);

        (new EngineBackend($this->toolThenAnswerProvider('Edit', ['file_path' => $covered]), 'test'))
            ->withTools([$tool])
            ->withRoot($this->root)
            ->withHooks($manager)
            ->withPolicyGrants($grants)
            ->withPermissionApprover(static function (ToolCall $call, HookResult $ask) use (&$asked): bool {
                $asked[] = $ask->message;

                return true;
            })
            ->complete([Message::user('go')]);

        $this->assertSame([], $asked, 'the covered path answered without a question');
        $this->assertSame(1, $tool->calls);

        // The control: the very same shape without the snapshot still asks.
        $askedAgain = [];
        $untouched = $this->recordingTool();
        $control = new HookManager(new HookRegistry());
        $control->registerBuiltIns();

        (new EngineBackend($this->toolThenAnswerProvider('Edit', ['file_path' => $covered]), 'test'))
            ->withTools([$untouched])
            ->withRoot($this->root)
            ->withHooks($control)
            ->withPermissionApprover(static function (ToolCall $call, HookResult $ask) use (&$askedAgain): bool {
                $askedAgain[] = $ask->message;

                return false;
            })
            ->complete([Message::user('go')]);

        $this->assertCount(1, $askedAgain, 'without the snapshot the policy question stands');
        $this->assertStringContainsString('may change a policy file', $askedAgain[0]);
        $this->assertSame(0, $untouched->calls);

        // A sibling inside the same protected directory is NOT covered.
        $sibling = $this->canonical('.candy-code/skills/other.md');
        $askedSibling = [];
        $third = $this->recordingTool();
        $chain = new HookManager(new HookRegistry());
        $chain->registerBuiltIns();

        (new EngineBackend($this->toolThenAnswerProvider('Edit', ['file_path' => $sibling]), 'test'))
            ->withTools([$third])
            ->withRoot($this->root)
            ->withHooks($chain)
            ->withPolicyGrants($grants)
            ->withPermissionApprover(static function (ToolCall $call, HookResult $ask) use (&$askedSibling): bool {
                $askedSibling[] = $ask->message;

                return false;
            })
            ->complete([Message::user('go')]);

        $this->assertCount(1, $askedSibling, 'the grant answers exactly its own file');
        $this->assertSame(0, $third->calls);

        // The LAUNCH chain is never written to: the snapshot rode the clone.
        $this->assertNull($launchProtect->policyGrants(), 'the installed launch guard keeps no grants');
    }

    /**
     * The clone trap, cured: the guard's lazy mode read must follow the
     * TURN's gate. The launch chain held a bypass gate (a parent session that
     * waived the workflows question); this turn's gate says Default — the
     * turn does NOT hold bypass, so the workflows write must still be asked,
     * as a policy question. A stale read of the launch gate waived it silently.
     */
    public function testTheReboundGuardReadsTheTurnGateNotTheLaunchGate(): void
    {
        $manager = new HookManager($registry = new HookRegistry());
        $manager->registerBuiltIns();
        $registry->register(new PermissionGateHook(new PermissionGate(PermissionMode::BypassPermissions)));

        $asked = [];
        $tool = $this->recordingTool();

        (new EngineBackend($this->toolThenAnswerProvider('Edit', [
            'file_path' => $this->canonical('.candy-code/workflows/deploy.workflow.php'),
        ]), 'test'))
            ->withTools([$tool])
            ->withRoot($this->root)
            ->withHooks($manager)
            ->withPermissionGate(new PermissionGate(PermissionMode::Default))
            ->withPermissionApprover(static function (ToolCall $call, HookResult $ask) use (&$asked): bool {
                $asked[] = $ask->message;

                return false;
            })
            ->complete([Message::user('go')]);

        $this->assertCount(1, $asked);
        $this->assertStringContainsString(
            'may change a policy file',
            $asked[0],
            'the turn holds Default: the policy question stands, not the launch bypass',
        );
        $this->assertSame(0, $tool->calls);
    }

    /**
     * The waiver itself still rides the correct read: when the TURN holds
     * bypass, the workflows question is skipped and the gate's own answer
     * stands — the tool runs with nobody asked.
     */
    public function testATurnGateThatHoldsBypassStillWaivesTheWorkflowsQuestion(): void
    {
        $manager = new HookManager(new HookRegistry());
        $manager->registerBuiltIns();

        $asked = 0;
        $tool = $this->recordingTool();

        (new EngineBackend($this->toolThenAnswerProvider('Edit', [
            'file_path' => $this->canonical('.candy-code/workflows/deploy.workflow.php'),
        ]), 'test'))
            ->withTools([$tool])
            ->withRoot($this->root)
            ->withHooks($manager)
            ->withPermissionGate(new PermissionGate(PermissionMode::BypassPermissions))
            ->withPermissionApprover(static function () use (&$asked): bool {
                $asked++;

                return true;
            })
            ->complete([Message::user('go')]);

        $this->assertSame(0, $asked, 'a bypass turn keeps the owner ruling waiver');
        $this->assertSame(1, $tool->calls);
    }

    /**
     * Rebinding re-registers, never resurrects: a chain that carries no
     * built-in guards (a withoutHooks() turn, a bare manager) gains none from
     * the rebind step — the chain the caller built is the chain the caller
     * keeps.
     */
    public function testRebindLeavesAGuardlessChainGuardless(): void
    {
        $registry = new HookRegistry();
        $manager = new HookManager($registry);

        $manager->rebindBuiltInGuards(PolicyPathGrants::new());

        $this->assertNull($registry->get(HookEvent::PreToolUse->value, ProtectFilesHook::NAME));

        // And a withoutHooks() turn asks nobody about a policy path.
        $tool = $this->recordingTool();

        (new EngineBackend($this->toolThenAnswerProvider('Edit', [
            'file_path' => $this->canonical('.candy-code/skills/n.md'),
        ]), 'test'))
            ->withTools([$tool])
            ->withRoot($this->root)
            ->withoutHooks()
            ->withPolicyGrants(PolicyPathGrants::new())
            ->withPermissionApprover(static fn(): bool => false)
            ->complete([Message::user('go')]);

        $this->assertSame(1, $tool->calls, 'no guard chain, no policy question');
    }

    private function canonical(string $relative): string
    {
        $resolved = realpath($this->root) . '/' . ltrim($relative, '/');

        $this->assertIsString($resolved, 'fixture path must canonicalize');

        return $resolved;
    }

    private function toolThenAnswerProvider(string $tool = 'Edit', array $args = ['file_path' => 'a.txt']): ProviderInterface
    {
        return new class ($tool, $args) implements ProviderInterface {
            public int $calls = 0;

            /** @param array<string, mixed> $args */
            public function __construct(private string $tool, private array $args) {}

            public function name(): string { return 'test'; }
            public function supportsStreaming(): bool { return false; }
            public function supportsFunctionCalling(): bool { return true; }
            public function supportsVision(): bool { return false; }
            public function supportsDocuments(): bool { return false; }
            public function supportsJsonSchema(): bool { return false; }
            public function contextWindow(): int { return 1000; }
            public function costPer1kTokens(string $m, string $d): float { return 0.0; }

            public function complete(CompleteRequest $r): CompleteResponse
            {
                $this->calls++;

                return $this->calls === 1
                    ? new CompleteResponse(content: 'working', toolCalls: [new ToolCall('call_1', $this->tool, $this->args)])
                    : new CompleteResponse(content: 'done');
            }

            public function completeStream(CompleteRequest $r): \Generator { yield new CompleteResponse(content: ''); }
            public function embeddings(EmbeddingsRequest $r): EmbeddingsResponse { return new EmbeddingsResponse([]); }
        };
    }

    private function recordingTool(string $name = 'Edit'): Tool
    {
        return new class ($name) implements Tool {
            public int $calls = 0;

            public function __construct(private string $toolName) {}

            public function name(): string { return $this->toolName; }
            public function description(): string { return 'records that it ran'; }
            public function inputSchema(): array { return []; }

            public function execute(array $args): ToolResult
            {
                $this->calls++;

                return new ToolResult(toolCallId: 'call_1', content: 'ran');
            }
        };
    }
}
