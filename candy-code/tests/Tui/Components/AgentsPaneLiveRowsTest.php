<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Components;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\Live\AgentLinger;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tui\Components\AgentsPane;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Code\Tui\Renderer as ShellRenderer;

/**
 * The sidebar's live-rows contract (replacing the old hardcoded stub): rows
 * come from AgentDashboardPane::entries(), so a Task-tool delegation mirrored
 * into the parent manager by a SubAgentActivity frame shows here with no
 * AgentsPane-specific knowledge — and "(no active agents)" survives only as
 * the honest empty state it was lying about before.
 *
 * The provider/agent/manager/app fixtures are byte-identical copies of the
 * AgentDashboardPaneTest helpers: same widget family, same fixtures, zero
 * drift surface.
 */
final class AgentsPaneLiveRowsTest extends TestCase
{
    private ProviderInterface $provider;

    protected function setUp(): void
    {
        $this->provider = $this->createMock(ProviderInterface::class);
        ShellRenderer::resetSizeCache();
    }

    protected function tearDown(): void
    {
        ShellRenderer::resetSizeCache();
    }

    private function agent(string $name = 'reviewer', bool $isActive = true): Agent
    {
        return new Agent(
            name: $name,
            description: 'Reviews code for bugs',
            prompt: 'You are a reviewer.',
            model: 'claude-sonnet-4-6',
            provider: 'anthropic',
            tools: [],
            skillNames: [],
            hooks: [],
            isActive: $isActive,
        );
    }

    /** @param list<Agent> $agents */
    private function manager(array $agents): AgentManager
    {
        $manager = new AgentManager($this->provider, new SkillRegistry());
        foreach ($agents as $agent) {
            $manager->register($agent);
        }

        return $manager;
    }

    private function app(?Chat $chat, Pane $pane = Pane::Agents): App
    {
        return App::new($this->provider, 'test-model')->withPane($pane)->withChat($chat);
    }

    private static function beat(
        string $op,
        string $id,
        string $name,
        string $task = '',
        int $seq = 1,
        string $tail = '',
    ): SubAgentActivity {
        return new SubAgentActivity($op, $id, $name, $task, $seq, $tail);
    }

    public function testAnIdleManagerStillRendersTheHonestEmptyState(): void
    {
        $out = AgentsPane::render($this->app(new Chat(agentManager: $this->manager([]))), 40, 12);

        $this->assertStringContainsString('(no active agents)', $out);
    }

    public function testAProjectedDelegationShowsAsALiveRowNotTheStub(): void
    {
        $manager = $this->manager([$this->agent('coder', isActive: false)]);
        $manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_STARTED, 'cid-1', 'coder', 'Audit sugar-core'));
        $manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_PROGRESS, 'cid-1', 'coder', '', 2, '-> grep'));

        $out = AgentsPane::render($this->app(new Chat(agentManager: $manager)), 40, 20);

        $this->assertStringContainsString('coder', $out, 'the delegation the parent projected is on the sidebar');
        $this->assertStringNotContainsString('(no active agents)', $out, 'a working session must never claim emptiness');
    }

    /**
     * A batch of Task calls is usually several runs of ONE roster agent. The
     * rows used to be per agent, so five `reviewer` audits showed as a single
     * `reviewer` line; each run is its own row now, carrying its own task.
     */
    public function testSeveralRunsOfOneAgentAreOneRowEach(): void
    {
        $now = 100.0;
        $live = AgentLiveRegistry::new(static function () use (&$now): float {
            return $now;
        });
        $manager = $this->manager([$this->agent('reviewer', isActive: false)]);
        foreach (['sugar-core', 'sugar-ansi-parser', 'sugar-constraints'] as $i => $lib) {
            $live->apply($manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_STARTED, 'rid-' . $i, 'reviewer', 'Audit ' . $lib)));
        }
        $live->apply($manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_FINISHED, 'rid-2', 'reviewer', '', 2, 'report')));

        $app = $this->app(new Chat(agentManager: $manager, workspace: WorkspaceContext::new()->withService(AgentLiveRegistry::class, $live)));
        $rows = \SugarCraft\Code\Tui\Components\AgentDashboardPane::entries($app);

        $this->assertCount(3, $rows, 'one row per run, the finished one included while it lingers');
        $this->assertSame(['reviewer', 'reviewer', 'reviewer'], array_map(static fn ($r): string => $r->name, $rows));
        $this->assertSame(['Audit sugar-core', 'Audit sugar-ansi-parser', 'Audit sugar-constraints'], array_map(static fn ($r): string => $r->operation, $rows));
        $this->assertSame(['working', 'working', 'completed'], array_map(static fn ($r): string => $r->status, $rows));
        $this->assertSame(['report'], $rows[2]->outputBuffer, 'a row shows its own run\'s output, not its siblings\'');

        $now += AgentLinger::DEFAULT_SECONDS + 1;
        $live->advance();
        $this->assertCount(2, \SugarCraft\Code\Tui\Components\AgentDashboardPane::entries($app), 'the finished run leaves after the linger, with no dispatch');

        $manager->clearProjectedSubAgents();
        $this->assertSame([], \SugarCraft\Code\Tui\Components\AgentDashboardPane::entries($app), 'the next dispatch clears the rest');
    }

    public function testTheRowBudgetTruncatesWithAnExplicitOverflowTrailer(): void
    {
        $names = ['alpha', 'beta', 'gamma', 'delta', 'epsilon'];
        $agents = [];
        $manager = $this->manager([]);
        foreach ($names as $name) {
            $manager->register($this->agent($name, isActive: false));
            $agents[] = $name;
        }
        foreach ($agents as $i => $name) {
            $manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_STARTED, 'cid-' . $i, $name, 'task', 1, 'running'));
        }

        // rows=4 → CHROME_ROWS=2 leaves a budget of 2 rows: one entry and
        // the trailer, which takes a row of the budget rather than one past it.
        $out = AgentsPane::render($this->app(new Chat(agentManager: $manager)), 40, 4);

        $this->assertStringContainsString('alpha', $out);
        $this->assertStringNotContainsString('beta', $out, 'over-budget rows do not silently displace the frame');
        $this->assertStringContainsString('+4 more', $out, 'the hidden count is stated, never dropped');
        $this->assertSame(4, substr_count($out, "\n") + 1, 'the box is exactly the rows it was given');
    }

    public function testANarrowSidebarTruncatesRowsWithoutFatal(): void
    {
        $manager = $this->manager([$this->agent('coder', isActive: false)]);
        $manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_STARTED, 'cid-1', 'coder', 'a task long enough to overflow a twelve column sidebar without mercy'));

        $out = AgentsPane::render($this->app(new Chat(agentManager: $manager)), 12, 10);

        $this->assertStringContainsString('agents', $out, 'the frame title survives any content squeeze');
        $this->assertStringNotContainsString('(no active agents)', $out);
    }

    /**
     * A background session's row used to carry no key, so it was the one
     * row in the pane that could be neither clicked nor expanded. It is
     * keyed `bg:<sessionId>` now: the click lands, and the row opens its
     * output tail like a run's.
     */
    public function testABackgroundSessionRowIsClickableAndExpands(): void
    {
        $supervisor = new \SugarCraft\Code\Background\BackgroundSupervisor();
        $supervisor->addSession(new \SugarCraft\Code\Background\BackgroundSession(
            id: 's1',
            name: 'Port it (@coder)',
            agent: $this->agent('coder', false),
            task: 'port the renderer',
            workingDirectory: '/tmp',
            status: \SugarCraft\Code\Background\BackgroundSessionStatus::Streaming,
            output: "BG-TAIL-LINE\n",
        ));
        $app = $this->app(new Chat(backgroundSupervisor: $supervisor), Pane::Chat);

        [$block, $keys] = AgentsPane::layout($app, 60, 12);
        $this->assertContains('bg:s1', $keys, 'the session row carries a click key');
        $this->assertStringNotContainsString('BG-TAIL-LINE', $block);

        $after = (new \ReflectionMethod(App::class, 'dispatchChromeClick'))
            ->invoke($app, \SugarCraft\Code\Renderer::SIDE_ROW_ZONE_PREFIX . 'agents:bg:s1')[0];
        $this->assertTrue($after->isAgentExpanded('bg:s1'));
        $this->assertStringContainsString('BG-TAIL-LINE', AgentsPane::layout($after, 60, 12)[0]);
    }
}
