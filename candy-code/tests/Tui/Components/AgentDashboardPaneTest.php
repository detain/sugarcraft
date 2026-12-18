<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Components;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\Live\AgentLinger;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer as LiveRenderer;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tui\AgentViewMode;
use SugarCraft\Code\Tui\Components\AgentDashboardPane;
use SugarCraft\Code\Tui\KeyboardHandler;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Code\Tui\StallDetector;
use SugarCraft\Code\Tui\Renderer as ShellRenderer;

/**
 * Covers the full-pane agent dashboard (§5 E5): its stable
 * slot ordering, status grouping, height budget, the Space peek overlay, the
 * Alt+1..9 jump chords, and the shell wiring that makes it reachable.
 */
final class AgentDashboardPaneTest extends TestCase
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

    // ── fixtures ─────────────────────────────────────────────────────────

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

    /**
     * Files a run for an agent the roster NEVER registered — exactly what
     * `AgentManager::executeAll()` does for workflow stages: the row goes
     * straight into the manager's id-keyed run store, and no `register()`
     * call ever names the per-stage Agent.
     */
    private function fileUnregisteredRun(AgentManager $manager, string $name): SubAgent
    {
        $run = new SubAgent(id: 'stage_' . $name, agent: $this->agent($name), task: 'explore the docs');
        $run->status = SubAgent::STATUS_RUNNING;
        $store = new \ReflectionProperty(AgentManager::class, 'subAgents');
        $current = $store->getValue($manager);
        $current[$run->id] = $run;
        $store->setValue($manager, $current);

        return $run;
    }

    private function session(
        string $id,
        string $name,
        BackgroundSessionStatus $status = BackgroundSessionStatus::Running,
        string $output = '',
    ): BackgroundSession {
        return new BackgroundSession(
            id: $id,
            name: $name,
            agent: $this->agent('bg-' . $id),
            task: 'port the renderer',
            workingDirectory: '/tmp',
            status: $status,
            output: $output,
        );
    }

    private function app(?Chat $chat, Pane $pane = Pane::Agents): App
    {
        return App::new($this->provider, 'test-model')->withPane($pane)->withChat($chat);
    }

    // ── entries(): ordering + telemetry ──────────────────────────────────

    public function testEntriesIsEmptyWithoutAHostedChat(): void
    {
        $this->assertSame([], AgentDashboardPane::entries($this->app(null)));
    }

    public function testEntriesIsEmptyWhenChatHasNeitherManagerNorSupervisor(): void
    {
        $this->assertSame([], AgentDashboardPane::entries($this->app(new Chat())));
    }

    public function testEntriesListsAgentsFirstThenSessionsInStableOrder(): void
    {
        $supervisor = new BackgroundSupervisor();
        $supervisor->addSession($this->session('s1', 'first-bg'));
        $supervisor->addSession($this->session('s2', 'second-bg'));

        $app = $this->app(new Chat(
            agentManager: $this->manager([$this->agent('alpha'), $this->agent('beta')]),
            backgroundSupervisor: $supervisor,
        ));

        $names = array_map(static fn($e) => $e->name, AgentDashboardPane::entries($app));

        $this->assertSame(['alpha', 'beta', 'first-bg', 'second-bg'], $names);
        // Stability: a second call in the same state must yield the same slots.
        $this->assertSame($names, array_map(static fn($e) => $e->name, AgentDashboardPane::entries($app)));
    }

    public function testEntriesCarryRealAgentTelemetryRatherThanZeros(): void
    {
        $manager = $this->manager([$this->agent('alpha')]);
        $subAgent = $manager->createSubAgent('alpha', 'do the thing');
        // ONE clock read, not two. `AgentManager::elapsedSeconds()` subtracts
        // these two timestamps whenever `completedAt` is set, so two separate
        // `time()` calls let a one-second boundary land BETWEEN them and the
        // exact-value assertion below reads 91 — a wall-clock race feeding an
        // assertSame. Pinning both ends to one captured second makes the
        // difference exactly 90 by construction, whatever second the test runs in.
        $now = time();
        $subAgent->startedAt = new \DateTimeImmutable('@' . ($now - 90));
        $subAgent->completedAt = new \DateTimeImmutable('@' . $now);
        $subAgent->tokensUsed = 1234;
        $subAgent->costUsd = 0.42;

        $entry = AgentDashboardPane::entries($this->app(new Chat(agentManager: $manager)))[0];

        $this->assertSame(90, $entry->elapsedSeconds);
        $this->assertSame(1234, $entry->tokensUsed);
        $this->assertSame(0.42, $entry->costUsd);
    }

    /**
     * THE owner-visible bug, pinned: a workflow stage runs as an agent the
     * roster never registered — executeAll() files its row straight into the
     * run store — while the list builder walked only registered agents, so
     * the row lived in the very store the pane reads and the list hid it. The
     * tile path had been fixed for this exact defect once already; the list
     * builders were left behind, and the tile showing the stage is what made
     * the bug survive its own test file.
     */
    public function testAnUnregisteredLiveStageRowIsListed(): void
    {
        $manager = $this->manager([]);
        $this->fileUnregisteredRun($manager, 'docs-explorer');

        $entries = AgentDashboardPane::entries($this->app(new Chat(agentManager: $manager)));
        $names = array_map(static fn($e) => $e->name, $entries);

        $this->assertContains('docs-explorer', $names, 'a running stage row is missing from the list');
        $this->assertSame('working', $entries[0]->status);
    }

    /**
     * The append is a second pass, not a re-shuffle: roster rows keep their
     * slots in registration order, leftover rows follow in run-creation
     * order (the stage is filed BEFORE the registered run here, and must
     * still land AFTER it), and dedupe by run id means every run appears
     * exactly once.
     */
    public function testUnregisteredRowsAppendAfterRosterRowsAndNeverDuplicate(): void
    {
        $manager = $this->manager([$this->agent('alpha')]);
        $this->fileUnregisteredRun($manager, 'stage-one');
        $manager->createSubAgent('alpha', 'do the thing');

        $names = array_map(
            static fn($e) => $e->name,
            AgentDashboardPane::entries($this->app(new Chat(agentManager: $manager)))
        );

        $this->assertSame(
            ['alpha', 'stage-one'],
            $names,
            'roster rows must keep the leading slots, leftover stage rows append after them, deduped by run id',
        );
    }

    /**
     * The append widens WHO is walked, not HOW LONG rows stay listed: an
     * ended leftover row with no linger stamp leaves the list at once, just
     * like an ended roster row outside its linger. Without this, a stage
     * could squat in the pane (and its slot) for the life of the process.
     */
    public function testAnEndedUnregisteredRowLeavesTheListWithoutALingerStamp(): void
    {
        $manager = $this->manager([]);
        $run = $this->fileUnregisteredRun($manager, 'docs-explorer');
        $run->status = SubAgent::STATUS_COMPLETE;

        $names = array_map(
            static fn($e) => $e->name,
            AgentDashboardPane::entries($this->app(new Chat(agentManager: $manager)))
        );

        $this->assertSame([], $names, 'an ended leftover row lingered without a registry stamp');
    }

    public function testEntriesCarryABoundedOutputTailForSessions(): void
    {
        $supervisor = new BackgroundSupervisor();
        // 400 lines: far more than the peek window, and long enough that an
        // unbounded read would show the first line rather than the last.
        $supervisor->addSession($this->session(
            's1',
            'noisy',
            output: implode("\n", array_map(static fn(int $i) => "line {$i}", range(1, 400))),
        ));

        $entry = AgentDashboardPane::entries($this->app(new Chat(backgroundSupervisor: $supervisor)))[0];

        $this->assertLessThanOrEqual(8, count($entry->outputBuffer));
        $this->assertSame('line 400', $entry->outputBuffer[array_key_last($entry->outputBuffer)]);
    }

    // ── untrusted-text boundary ──────────────────────────────────────────

    /**
     * A background session's output is byte-for-byte whatever the daemonised
     * child wrote to its IPC socket — i.e. raw model and tool output. The
     * shell reaches this pane without passing through the chat renderer's
     * sanitiser, so the pane itself must hold the boundary.
     */
    public function testHostileSessionOutputAndNamesNeverReachTheFrame(): void
    {
        $supervisor = new BackgroundSupervisor();
        $supervisor->addSession(new BackgroundSession(
            id: 's1',
            name: "n\x1b[5mBLINK\u{E000}zone",
            agent: $this->agent('bg-s1'),
            task: "task\x1b]0;TITLE\x07",
            workingDirectory: '/tmp',
            status: BackgroundSessionStatus::Running,
            output: "safe line\n\x1b]0;PWNED\x07\x1b[2J\x1b[31mINJECTED\x1b[0m\u{E000}",
        ));

        $app = $this->app(new Chat(backgroundSupervisor: $supervisor))
            ->withAgentViewMode(AgentViewMode::Peek)
            ->withSelectedAgentIndex(0);

        $frame = AgentDashboardPane::render($app, 100, 20);

        $this->assertStringNotContainsString("\x1b]0;", $frame, 'OSC title-set survived');
        $this->assertStringNotContainsString("\x1b[2J", $frame, 'erase-display survived');
        $this->assertStringNotContainsString("\x1b[5m", $frame, 'blink SGR survived');
        $this->assertStringNotContainsString("\u{E000}", $frame, 'private-use sentinel survived');
        // The visible text still gets through — this is a sanitiser, not a censor.
        $this->assertStringContainsString('INJECTED', $frame);
        $this->assertStringContainsString('BLINK', $frame);
    }

    public function testHostileOutputCannotSmuggleARowPastTheHeightBudget(): void
    {
        $supervisor = new BackgroundSupervisor();
        // Bare CRs and LFs inside ONE tailed line would each cost a row the
        // budget never reserved, or return the cursor over the pane border.
        $supervisor->addSession($this->session(
            's1',
            'noisy',
            output: "a\rb\rc" . str_repeat("\nx", 3),
        ));

        $entries = AgentDashboardPane::entries($this->app(new Chat(backgroundSupervisor: $supervisor)));

        foreach ($entries[0]->outputBuffer as $line) {
            $this->assertStringNotContainsString("\r", $line);
            $this->assertStringNotContainsString("\n", $line);
        }
    }

    // ── group() ──────────────────────────────────────────────────────────

    /**
     * @dataProvider statusGroups
     */
    public function testGroupMapsStatusKeywords(string $status, string $expected): void
    {
        $this->assertSame($expected, AgentDashboardPane::group($status));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function statusGroups(): array
    {
        return [
            'working'   => ['working', 'working'],
            'streaming' => ['streaming', 'working'],
            'waiting'   => ['waiting', 'needs-input'],
            'pending'   => ['pending', 'ready'],
            'completed' => ['completed', 'completed'],
            'stopped'   => ['stopped', 'completed'],
            'failed'    => ['failed', 'completed'],
            'unknown'   => ['who-knows', 'completed'],
            'cased'     => ['  WORKING ', 'working'],
        ];
    }

    /**
     * A timed-out session is listed, in the Completed group, only inside the
     * agent-list linger after it was seen to end — see
     * AgentDashboardPaneLingerTest for when it leaves.
     */
    public function testSessionStatusesLandInTheExpectedGroups(): void
    {
        $supervisor = new BackgroundSupervisor();
        $supervisor->addSession($this->session('s1', 'run', BackgroundSessionStatus::Running));
        $supervisor->addSession($this->session('s2', 'stall', BackgroundSessionStatus::Stalled));
        $supervisor->addSession($this->session('s3', 'queued', BackgroundSessionStatus::Pending));
        $supervisor->addSession($late = $this->session('s4', 'late', BackgroundSessionStatus::Running));
        $chat = new Chat(backgroundSupervisor: $supervisor);
        $linger = AgentLinger::of($chat->agentLive());
        $linger->stampSettled($chat->agentLive(), $supervisor);
        $supervisor->addSession($late->withStatus(BackgroundSessionStatus::TimedOut));
        $linger->stampSettled($chat->agentLive(), $supervisor);

        $entries = AgentDashboardPane::entries($this->app($chat));
        $groups = array_map(static fn($e) => AgentDashboardPane::group($e->status), $entries);

        $this->assertSame(['working', 'needs-input', 'ready', 'completed'], $groups);
    }

    /**
     * The screenshot's bug: a timed-out session read `[failed` in the pane
     * for the life of the process. Every ended session now shows how it
     * ended for the linger, keeping its slot — a Completed one the supervisor
     * no longer counts as active included — then leaves.
     */
    public function testEndedSessionsLingerInTheirSlotThenLeave(): void
    {
        $now = 100.0;
        $live = AgentLiveRegistry::new(static function () use (&$now): float {
            return $now;
        });
        $supervisor = new BackgroundSupervisor();
        foreach (['s1' => 'first', 's2' => 'timed', 's3' => 'done', 's4' => 'last'] as $id => $name) {
            $supervisor->addSession($this->session($id, $name));
        }
        $chat = new Chat(backgroundSupervisor: $supervisor, workspace: WorkspaceContext::new()->withService(AgentLiveRegistry::class, $live));
        $linger = AgentLinger::of($live);
        $linger->stampSettled($live, $supervisor);

        $supervisor->addSession($supervisor->session('s2')->withStatus(BackgroundSessionStatus::TimedOut));
        $supervisor->addSession($supervisor->session('s3')->withStatus(BackgroundSessionStatus::Completed));
        $linger->stampSettled($live, $supervisor);
        $app = $this->app($chat);
        $rows = static fn (): array => array_map(static fn ($e): string => $e->name . ':' . $e->status, AgentDashboardPane::entries($app));

        $this->assertSame(['first:working', 'timed:failed', 'done:completed', 'last:working'], $rows(), 'ended rows keep their slots while they linger');
        $this->assertSame(3, AgentDashboardPane::indexForSlot($app, 4), 'Alt+4 still means the same session');

        $now += AgentLinger::DEFAULT_SECONDS + 1;
        $live->advance();
        $this->assertSame(['first:working', 'last:working'], $rows(), 'past the linger, the timed-out one leaves like the completed one');
    }

    public function testAnOpenViewKeepsAnEndedSessionsOutputAfterItLeavesTheList(): void
    {
        $supervisor = new BackgroundSupervisor();
        $supervisor->addSession($this->session('s1', 'Port it', BackgroundSessionStatus::TimedOut, 'what it printed'));
        $manager = $this->manager([$this->agent('coder')]);
        $finished = $manager->createSubAgent('coder', 'done here');
        $finished->status = \SugarCraft\Code\Agents\SubAgent::STATUS_COMPLETE;
        $app = $this->app(new Chat(agentManager: $manager, backgroundSupervisor: $supervisor));
        $this->assertSame([], array_filter(AgentDashboardPane::entries($app), static fn ($e): bool => $e->name === 'Port it'), 'precondition: the ended session is not listed');

        $attach = $app->openAgentView(AgentDashboardPane::SESSION_KEY_PREFIX . 's1')->agentViewFrame()['attach'] ?? null;
        $this->assertSame('Port it', $attach?->name, 'its view still attaches the session');
        $this->assertSame(['what it printed'], $attach->outputBuffer);

        $this->assertNull(AgentDashboardPane::attachEntry($app, $finished->id), 'a finished run of this process shows its transcript instead');
    }

    public function testASessionThatEndsWhileAnotherTabIsInFrontLingersInBoth(): void
    {
        $now = 100.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $supervisor = new BackgroundSupervisor();
        $supervisor->addSession($this->session('s1', 'Port it'));
        [$first, $second] = [AgentLiveRegistry::new($clock), AgentLiveRegistry::new($clock)];
        $tab = static fn (AgentLiveRegistry $live): Chat => new Chat(backgroundSupervisor: $supervisor, workspace: WorkspaceContext::new()->withService(AgentLiveRegistry::class, $live));
        [$app] = App::new($this->provider, 'test-model')
            ->withChat($tab($first))
            ->withTabFactory(static fn (?string $sessionId): Chat => $tab($second))
            ->update(new \SugarCraft\Core\Msg\WindowSizeMsg(100, 30));
        [$app] = $app->update(new KeyMsg(KeyType::Char, 'n', ctrl: true));
        $this->assertSame($second, $app->chat?->agentLive(), 'precondition: the second tab is in front');
        [$app] = $app->update(new \SugarCraft\Code\App\BackgroundTickMsg());

        $supervisor->addSession($supervisor->session('s1')->withStatus(BackgroundSessionStatus::Completed));
        [$app] = $app->update(new \SugarCraft\Code\App\BackgroundTickMsg());

        $ended = $supervisor->session('s1');
        $this->assertTrue(AgentLinger::of($second)->sessionListed($second, $ended), 'the tab in front lists it for the linger');
        $this->assertTrue(AgentLinger::of($first)->sessionListed($first, $ended), 'and so does the parked tab it ended behind');

        $now += AgentLinger::DEFAULT_SECONDS + 1;
        $first->advance();
        $this->assertFalse(AgentLinger::of($first)->sessionListed($first, $ended), 'until the same linger is over');
    }

    // ── indexForSlot() ───────────────────────────────────────────────────

    public function testIndexForSlotResolvesOneBasedSlotsToZeroBasedIndices(): void
    {
        $app = $this->app(new Chat(agentManager: $this->manager([
            $this->agent('alpha'),
            $this->agent('beta'),
        ])));

        $this->assertSame(0, AgentDashboardPane::indexForSlot($app, 1));
        $this->assertSame(1, AgentDashboardPane::indexForSlot($app, 2));
    }

    public function testIndexForSlotRejectsSlotsOutsideTheRoster(): void
    {
        $app = $this->app(new Chat(agentManager: $this->manager([$this->agent('alpha')])));

        $this->assertSame(-1, AgentDashboardPane::indexForSlot($app, 0));
        $this->assertSame(-1, AgentDashboardPane::indexForSlot($app, 2));
        $this->assertSame(-1, AgentDashboardPane::indexForSlot($app, 10));
    }

    // ── render() ─────────────────────────────────────────────────────────

    public function testRenderShowsThePlaceholderBoxWhenThereAreNoAgents(): void
    {
        $out = AgentDashboardPane::render($this->app(new Chat()), 60, 12);

        $this->assertStringContainsString('(no active agents)', $out);
        $this->assertStringContainsString('agents', $out);
    }

    public function testRenderGroupsRowsAndLabelsEachSlot(): void
    {
        $supervisor = new BackgroundSupervisor();
        $supervisor->addSession($this->session('s1', 'stalled-one', BackgroundSessionStatus::Stalled));

        $out = AgentDashboardPane::render(
            $this->app(new Chat(
                agentManager: $this->manager([$this->agent('alpha')]),
                backgroundSupervisor: $supervisor,
            )),
            100,
            14,
        );

        $this->assertStringContainsString('Working (1)', $out);
        $this->assertStringContainsString('Needs input (1)', $out);
        // Slot labels are what Alt+1/Alt+2 address.
        $this->assertStringContainsString('[1]', $out);
        $this->assertStringContainsString('[2]', $out);
        $this->assertStringContainsString('alpha', $out);
        $this->assertStringContainsString('stalled-one', $out);
    }

    public function testRenderNeverExceedsTheRowBudget(): void
    {
        $supervisor = new BackgroundSupervisor();
        for ($i = 1; $i <= 40; $i++) {
            $supervisor->addSession($this->session("s{$i}", "bg-{$i}"));
        }

        foreach ([6, 10, 24] as $rows) {
            $out = AgentDashboardPane::render(
                $this->app(new Chat(backgroundSupervisor: $supervisor)),
                100,
                $rows,
            );

            $this->assertLessThanOrEqual(
                $rows,
                substr_count($out, "\n") + 1,
                "dashboard overflowed its {$rows}-row budget",
            );
        }
    }

    public function testRenderPrintsAMoreTrailerWhenRowsAreClipped(): void
    {
        $supervisor = new BackgroundSupervisor();
        for ($i = 1; $i <= 20; $i++) {
            $supervisor->addSession($this->session("s{$i}", "bg-{$i}"));
        }

        $out = AgentDashboardPane::render($this->app(new Chat(backgroundSupervisor: $supervisor)), 100, 8);

        $this->assertStringContainsString('more', $out);
    }

    // ── peekOverlay() ────────────────────────────────────────────────────

    public function testPeekOverlayIsEmptyOutsidePeekMode(): void
    {
        $app = $this->app(new Chat(agentManager: $this->manager([$this->agent('alpha')])))
            ->withSelectedAgentIndex(0);

        $this->assertSame('', AgentDashboardPane::peekOverlay($app, 100, 20));
    }

    public function testPeekOverlayIsEmptyWhenTheSelectionNoLongerResolves(): void
    {
        $app = $this->app(new Chat(agentManager: $this->manager([$this->agent('alpha')])))
            ->withAgentViewMode(AgentViewMode::Peek)
            ->withSelectedAgentIndex(7);

        $this->assertSame('', AgentDashboardPane::peekOverlay($app, 100, 20));
    }

    public function testPeekOverlayShowsTheSelectedSessionsLatestOutput(): void
    {
        $supervisor = new BackgroundSupervisor();
        $supervisor->addSession($this->session('s1', 'porter', output: "older line\nWaiting on your answer"));

        $app = $this->app(new Chat(backgroundSupervisor: $supervisor))
            ->withAgentViewMode(AgentViewMode::Peek)
            ->withSelectedAgentIndex(0);

        $overlay = AgentDashboardPane::peekOverlay($app, 100, 20);

        $this->assertStringContainsString('porter', $overlay);
        $this->assertStringContainsString('Waiting on your answer', $overlay);
    }

    public function testRenderCompositesThePeekOverlayOverTheList(): void
    {
        $supervisor = new BackgroundSupervisor();
        $supervisor->addSession($this->session('s1', 'porter', output: 'Waiting on your answer'));

        $app = $this->app(new Chat(backgroundSupervisor: $supervisor))
            ->withAgentViewMode(AgentViewMode::Peek)
            ->withSelectedAgentIndex(0);

        $out = AgentDashboardPane::render($app, 100, 20);

        $this->assertStringContainsString('Waiting on your answer', $out);
        $this->assertLessThanOrEqual(20, substr_count($out, "\n") + 1);
    }

    // ── keyboard: Alt+1..9 and Space ─────────────────────────────────────

    private function key(string $rune, bool $alt = false): KeyMsg
    {
        return new KeyMsg(KeyType::Char, $rune, alt: $alt);
    }

    public function testAltDigitJumpsToThatSlot(): void
    {
        $app = $this->app(new Chat(agentManager: $this->manager([
            $this->agent('alpha'),
            $this->agent('beta'),
            $this->agent('gamma'),
        ])));

        $handled = (new KeyboardHandler())->handleKeyMsg($this->key('3', alt: true), $app);

        $this->assertNotNull($handled);
        $this->assertSame(2, $handled[0]->selectedAgentIndex);
    }

    public function testAltDigitForAnEmptySlotIsAClaimedNoOp(): void
    {
        $app = $this->app(new Chat(agentManager: $this->manager([$this->agent('alpha')])));

        $handled = (new KeyboardHandler())->handleKeyMsg($this->key('9', alt: true), $app);

        // Claimed (not null) so the digit cannot leak into the chat input
        // behind the dashboard, but the selection is untouched.
        $this->assertNotNull($handled);
        $this->assertSame(-1, $handled[0]->selectedAgentIndex);
    }

    public function testSpaceOpensThePeekOnTheSelectedAgent(): void
    {
        $app = $this->app(new Chat(agentManager: $this->manager([$this->agent('alpha')])))
            ->withSelectedAgentIndex(0);

        $handled = (new KeyboardHandler())->handleKeyMsg(new KeyMsg(KeyType::Space, ''), $app);

        $this->assertNotNull($handled);
        $this->assertSame(AgentViewMode::Peek, $handled[0]->agentViewMode);
    }

    public function testSpaceWithoutASelectionDoesNotOpenThePeek(): void
    {
        $app = $this->app(new Chat(agentManager: $this->manager([$this->agent('alpha')])));

        $handled = (new KeyboardHandler())->handleKeyMsg(new KeyMsg(KeyType::Space, ''), $app);

        $this->assertNotNull($handled);
        $this->assertSame(AgentViewMode::List, $handled[0]->agentViewMode);
    }

    // ── shell wiring: reachable from Tui\Renderer ────────────────────────

    public function testShellRendersTheDashboardFullPaneAndDropsTheSidebars(): void
    {
        $app = $this->app(new Chat(agentManager: $this->manager([$this->agent('alpha')])));

        $frame = ShellRenderer::renderView($app, 120, 30)->body;

        $this->assertStringContainsString('Working (1)', $frame);
        $this->assertStringContainsString('[1]', $frame);
        // FilesPane is the always-on left sidebar of the chat layout; the
        // full-pane dashboard replaces the whole band, so it must be gone.
        $this->assertStringNotContainsString('files', $frame);
        $this->assertLessThanOrEqual(30, substr_count($frame, "\n") + 1);
    }

    public function testShellStillRendersTheChatLayoutForOtherPanes(): void
    {
        $app = $this->app(new Chat(agentManager: $this->manager([$this->agent('alpha')])), Pane::Chat);

        $frame = ShellRenderer::renderView($app, 120, 30)->body;

        $this->assertStringContainsString('files', $frame);
        $this->assertStringNotContainsString('Working (1)', $frame);
    }

    public function testDashboardFrameClearsTheHostedChatsStaleClickZones(): void
    {
        $chat = new Chat(agentManager: $this->manager([$this->agent('alpha')]));

        // Render the chat layout first so the live renderer records zones and
        // a non-zero origin, then switch to the dashboard.
        ShellRenderer::renderView($this->app($chat, Pane::Chat), 120, 30);
        ShellRenderer::renderView($this->app($chat, Pane::Agents), 120, 30);

        $this->assertSame([0, 0], LiveRenderer::zoneOrigin());
        $this->assertNull(LiveRenderer::scanner()->hit(1, 1));
    }

    // ── stall detection reaching the dashboard (Phase 8 item 3) ──────────

    /**
     * A supervisor whose detector has flagged a session hands the pane a real
     * StallWarning, keyed by the session id the detector tracks under.
     *
     * The rate here is genuinely below the minimum — two observations with no
     * tokens between them is 0 tok/s against a 0.5 floor — so the slow period
     * really does accumulate. The threshold is 0 only so the crossing happens
     * in milliseconds instead of the default 30 seconds; it is not what makes
     * the session look slow.
     */
    public function testAStalledSessionReachesThePaneAsARealWarning(): void
    {
        $supervisor = new BackgroundSupervisor(
            stallDetector: new StallDetector(thresholdSeconds: 0, minTokensPerSecond: 0.5),
        );
        $session = $this->session('s1', 'wedged');
        $supervisor->addSession($session);

        $supervisor->onSessionStreaming($session, '');
        usleep(20_000);
        $supervisor->onSessionStreaming($session, '');

        $entry = AgentDashboardPane::entries($this->app(new Chat(backgroundSupervisor: $supervisor)))[0];

        $this->assertNotNull($entry->stallWarning);
        $this->assertSame('s1', $entry->stallWarning->agentId);
    }

    /**
     * The counterpart, and the one that makes the test above mean something: a
     * session the detector has NOT flagged arrives with a null warning. Same
     * wiring, same two observations, same absent tokens — only the threshold
     * differs, and 20ms of slow period does not cross a 60-second one. Without
     * this, a builder that hardcoded a warning would pass the positive case.
     */
    public function testAnUnflaggedSessionArrivesWithNoWarning(): void
    {
        $supervisor = new BackgroundSupervisor(
            stallDetector: new StallDetector(thresholdSeconds: 60, minTokensPerSecond: 0.5),
        );
        $session = $this->session('s1', 'healthy-enough');
        $supervisor->addSession($session);

        $supervisor->onSessionStreaming($session, '');
        usleep(20_000);
        $supervisor->onSessionStreaming($session, '');

        $entry = AgentDashboardPane::entries($this->app(new Chat(backgroundSupervisor: $supervisor)))[0];

        $this->assertNull($entry->stallWarning);
    }

    /**
     * End to end: the warning does not merely reach the state object, it
     * changes what the user sees. AgentOutputPane appends "⚠ stalled" to the
     * header for a non-null warning, so this asserts on the rendered frame
     * rather than on the field that feeds it.
     */
    public function testTheRenderedDashboardShowsTheStallIndicator(): void
    {
        $supervisor = new BackgroundSupervisor(
            stallDetector: new StallDetector(thresholdSeconds: 0, minTokensPerSecond: 0.5),
        );
        $session = $this->session('s1', 'wedged');
        $supervisor->addSession($session);

        $supervisor->onSessionStreaming($session, '');
        usleep(20_000);
        $supervisor->onSessionStreaming($session, '');

        $stalled = AgentDashboardPane::render(
            $this->app(new Chat(backgroundSupervisor: $supervisor)),
            100,
            8,
        );

        $this->assertStringContainsString('stalled', $stalled);
    }

    /**
     * An agent registered through AgentManager carries no warning, because
     * nothing on that path ever calls StallDetector::track() — the detector is
     * fed only from BackgroundSupervisor::onSessionStreaming(). This pins the
     * null as the deliberate answer it is, so that if a later change starts
     * measuring AgentManager throughput, this test is the one that has to be
     * updated rather than a silent behaviour change.
     */
    public function testARegisteredAgentCarriesNoStallWarning(): void
    {
        $manager = $this->manager([$this->agent('reviewer')]);

        $entry = AgentDashboardPane::entries($this->app(new Chat(agentManager: $manager)))[0];

        $this->assertNull($entry->stallWarning);
    }
}
