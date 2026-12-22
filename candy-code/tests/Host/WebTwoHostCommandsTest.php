<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Commands\InitCommand;
use SugarCraft\Code\Context\CompactorConfig;
use SugarCraft\Code\Commands\Specs\BuiltInCommands;
use SugarCraft\Code\Context\Compaction\HistoryFingerprint;
use SugarCraft\Code\Context\Pruning\PruningMode;
use SugarCraft\Code\Host\Commands\CommandContext;
use SugarCraft\Code\Host\Commands\CommandEffectKind;
use SugarCraft\Code\Host\Commands\CompressHostCommand;
use SugarCraft\Code\Host\Commands\GoalHostCommand;
use SugarCraft\Code\Host\Commands\GrindHostCommand;
use SugarCraft\Code\Host\Commands\InitHostCommand;
use SugarCraft\Code\Host\Commands\ModelHostCommand;
use SugarCraft\Code\Host\Commands\NewRuleHostCommand;
use SugarCraft\Code\Host\Commands\NewRulePrompt;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\CompactionService;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Providers\EmbeddingsRequest;
use SugarCraft\Code\Providers\EmbeddingsResponse;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Providers\RebindsModel;
use SugarCraft\Code\Role;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\Compress;
use SugarCraft\Code\Usage;

/**
 * WEB-2: compact, model, init, goal and grind gained host bodies, so the
 * served session runs them for real instead of answering -32030.
 *
 * The admission mechanism is pinned from both ends: the five spellings now
 * carry a body (the wire's runsIn marker derives from exactly that field —
 * CommandMethods::runsIn is quoted as source to prove the DERIVATION, not a
 * hand-copied roster), and a body-less built-in still answers client. The
 * behaviours mirror what the TUI's handlers do, through the host's own
 * machinery: /compact folds through CompactionService (typed HOLD refuses,
 * the exact branch Chat lands), /model rebinds the session's backend without
 * touching settings, and init/goal/grind start a real turn by having the
 * host submit the same prompt the TUI types into its buffer.
 */
final class WebTwoHostCommandsTest extends TestCase
{
    use \SugarCraft\Code\Tests\Support\HomeSandboxTrait;

    private string $dir;

    private EnhancedSessionStore $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/crush-webtwo-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
        $this->store = new EnhancedSessionStore($this->dir . '/session.db');
        $this->store->createSession('s', 'p', 'm');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $path) {
            @unlink($path);
        }
        @rmdir($this->dir);
    }

    public function testTheFiveWebTwoSpellingsCarryHostBodies(): void
    {
        foreach (['compact', 'model', 'init', 'goal', 'grind'] as $spelling) {
            $command = BuiltInCommands::forSpelling($spelling);
            self::assertNotNull($command, "/{$spelling} is a built-in spelling");
            self::assertNotNull($command->hostCommand, "/{$spelling} must be admitted to the server");
        }
    }

    public function testTheRunsInMarkerDerivesFromTheHostBodyAlone(): void
    {
        $fixture = ProtocolFixture::new();
        try {
            $client = $fixture->client();
            $rows = array_column($client->call('command.list', ['sessionId' => $fixture->session($client)])['items'], 'runsIn', 'name');
        } finally {
            $fixture->tearDown();
        }

        $checked = [];
        foreach ($rows as $name => $runsIn) {
            $spec = BuiltInCommands::forSpelling(ltrim((string) $name, '/'));
            if ($spec === null) {
                continue;
            }
            self::assertSame($spec->hostCommand !== null ? 'server' : 'client', $runsIn, (string) $name);
            $checked[$runsIn] = true;
        }
        self::assertCount(2, $checked, 'the catalogue has commands of both kinds');
    }

    public function testAPlainCompactFoldsThroughTheSharedEngine(): void
    {
        $host = $this->host();
        self::setHistory($host, $this->heavyBand());

        $result = $host->runCommand('compact');
        self::assertFalse($result->isClientOnly(), 'WEB-2 admits /compact to the server');

        $rows = $host->history();
        $echoes = array_values(array_filter(
            $rows,
            static fn (Message $m): bool => $m->uiOnly && $m->content === '/compact',
        ));
        $reports = array_values(array_filter(
            $rows,
            static fn (Message $m): bool => str_contains($m->content, 'Context compacted: was'),
        ));
        $boundaries = array_values(array_filter(
            $rows,
            static fn (Message $m): bool => str_contains($m->content, 'summary of the messages above this line'),
        ));
        self::assertCount(1, $echoes, 'the fold carries its own echo row');
        self::assertCount(1, $reports, 'the fold reports through the shared engine sentence');
        self::assertCount(1, $boundaries, 'the boundary marker is what tells the model the top is summarized');
        self::assertMatchesRegularExpression(
            '/was \d+ messages, now \d+ messages \(saved \d+% tokens\)/',
            $reports[0]->content,
            'the engine report counts the wire, the way the terminal route spells it',
        );
    }

    public function testAHeldVerdictRefusesTheFoldAndKeepsTheHistory(): void
    {
        $host = $this->host();
        $history = $this->heavyBand();
        self::setHistory($host, $history);

        $fingerprint = CompactionService::new()->historyFingerprint(
            new \SugarCraft\Code\Context\ContextCompactor(CompactorConfig::new()),
            $history,
        );
        self::setAheadOfNeed($host, [
            'id' => 'held-1',
            'fingerprint' => $fingerprint,
            'summaries' => [],
            'safeguardHold' => 'the state block collapsed: 0 of 3 records',
        ]);

        $host->runCommand('compact');

        $refusals = array_values(array_filter(
            $host->history(),
            static fn (Message $m): bool => str_contains($m->content, 'Compaction refused'),
        ));
        self::assertCount(1, $refusals, 'CTX-4: a HOLD on the typed route refuses, it does not fold');
        self::assertStringContainsString('state block collapsed', $refusals[0]->content);
        self::assertCount(
            count($history) + 2,
            $host->history(),
            'only the echo and refusal rows were appended — nothing was condensed',
        );
        self::assertNull(self::aheadOfNeed($host), 'the refused verdict is consumed');
    }

    public function testCompactSelfStaysOnTheInteractiveClient(): void
    {
        $host = $this->host();
        $before = count($host->history());

        $result = $host->runCommand('compact', '--self');

        self::assertCount($before + 2, $host->history(), 'the refusal pair (echo + answer) changes nothing else');
        $rows = $host->history();
        $row = end($rows);
        self::assertStringContainsString('interactive TUI route', $row->content);
    }

    public function testBareModelListsTheSelectableProviders(): void
    {
        $host = $this->host();

        $host->runCommand('model');

        $contents = array_map(static fn (Message $m): string => $m->content, $host->history());
        $listing = implode("\n", $contents);
        self::assertStringContainsString('Current model: no provider', $listing, 'EchoBackend names no provider');
        self::assertStringContainsString('anthropic', $listing, 'the listing rides availableProviders()');
    }

    public function testModelTooManyArgumentsAnswersUsageWithoutTouchingAnything(): void
    {
        $host = $this->host();
        $before = count($host->history());

        $host->runCommand('model', 'openai gpt extra');

        self::assertCount($before + 2, $host->history());
        $rows = $host->history();
        self::assertStringContainsString('Usage', end($rows)->content);
    }

    public function testModelSwitchRebindsTheSessionBackendOnly(): void
    {
        $engine = EngineBackend::new(new RebindingProbeProvider('old-model'), 'old-model');
        $host = $this->host(backendFactory: static fn (string $provider): \SugarCraft\Code\Backend => $engine);
        $workspace = self::workspace($host);

        $host->runCommand('model', 'rebindable new-model');

        self::assertInstanceOf(EngineBackend::class, self::backend($host));
        self::assertSame('new-model', self::backend($host)->model());
        self::assertInstanceOf(EchoBackend::class, $workspace->backend,
            'the launch workspace is untouched: the switch is session-scoped, settings stay whole');
        $rows = $host->history();
        $row = end($rows);
        // W7a-2: the reply is the native sentence pair. This fixture has no
        // SettingsWriter service, so the switch reports itself as session-only.
        self::assertStringContainsString("Switched to provider 'rebindable', model 'new-model'", $row->content);
    }

    /**
     * The served `/model` dials the model word through `modelAliases` as the
     * terminal's does: a mapped name switches to its target, and an unmapped
     * tier name keeps the provider's own model and says so.
     */
    public function testTheModelWordIsDialedThroughTheAliasMap(): void
    {
        $this->useHomeSandbox($this->dir . '/home');
        try {
            \SugarCraft\Code\Cli\Bootstrap::writeUserConfig(['modelAliases' => ['cheap' => 'mapped-model']]);
            $host = $this->host(backendFactory: static fn (string $provider): \SugarCraft\Code\Backend
                => EngineBackend::new(new ScriptedProvider([]), 'launch-' . $provider));

            $host->runCommand('model', 'openai cheap');
            self::assertSame('mapped-model', self::backend($host)->model());

            $host->runCommand('model', 'openai opus');
            self::assertSame('launch-openai', self::backend($host)->model(), 'the tier name is not dialed');
            $rows = $host->history();
            self::assertStringContainsString(
                (string) \SugarCraft\Code\Agents\ModelAliases::none()->tierNotice('opus', '/model'),
                end($rows)->content,
            );
        } finally {
            $this->restoreHomeSandbox();
            $tree = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->dir . '/home', \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($tree as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->dir . '/home');
        }
    }

    /**
     * C-WEB-1.a: a second served `/model` REPLACES the recorded override —
     * the pair the summary overlays is always the newest switch, never the
     * first. The override is the web picker's truth while the session lives;
     * a stale first choice would misname the model answering.
     */
    public function testTheModelOverrideTracksTheNewestSwitch(): void
    {
        $host = $this->host(backendFactory: static fn (string $provider): \SugarCraft\Code\Backend
            => EngineBackend::new(new ScriptedProvider([]), 'launch-' . $provider));

        self::assertNull($host->modelOverride(), 'no switch, no override');

        $host->runCommand('model', 'openai gpt-first');
        self::assertSame(['provider' => 'openai', 'model' => 'gpt-first'], $host->modelOverride());

        $host->runCommand('model', 'openai gpt-second');
        self::assertSame(['provider' => 'openai', 'model' => 'gpt-second'], $host->modelOverride(),
            'the override is the newest choice, not the first one kept alive');
    }

    /**
     * C-WEB-1.a: a provider-only switch (`/model <provider>`, no model named)
     * records the model the built engine actually resolved, rather than
     * blanking the pair the web reads.
     */
    public function testAProviderOnlySwitchRecordsTheEnginesResolvedModel(): void
    {
        $host = $this->host(backendFactory: static fn (string $provider): \SugarCraft\Code\Backend
            => EngineBackend::new(new ScriptedProvider([]), 'launch-' . $provider));

        $host->runCommand('model', 'openai');

        self::assertSame(['provider' => 'openai', 'model' => 'launch-openai'], $host->modelOverride(),
            "the engine's own model fills the pair when the wire named none");
    }

    /**
     * W7a-2: the RebindsModel door is gone — the native engine takes a model
     * by label — so the only loud refusal left is the native one: a backend
     * that is not an engine has no model to switch.
     */
    public function testAModelOnANonEngineBackendIsRefusedWithTheNativeVerdict(): void
    {
        $host = $this->host(backendFactory: static fn (string $provider): \SugarCraft\Code\Backend => new EchoBackend());

        $host->runCommand('model', 'echo other-model');

        $flagged = array_values(array_filter($host->history(), static fn (Message $m): bool => $m->error));
        self::assertCount(1, $flagged);
        self::assertStringContainsString('does not take a model choice', $flagged[0]->content);
    }

    /**
     * W7a-1: the serve path's durable ledger row must carry the model that
     * ACTUALLY answered. Before this, the sink read the workspace backend —
     * the launch provider — while turns after `/model` run on the session
     * override, so a served switch mis-stamped every later usage row.
     */
    public function testTheSinkStampsTheSessionBackendAfterAModelSwitch(): void
    {
        $pdo = $this->recordModelForSessionBackend(
            static function (SessionHost $host): void {
                (new \ReflectionProperty(SessionHost::class, 'sessionBackend'))->setValue(
                    $host,
                    EngineBackend::new(new ScriptedProvider([]), 'switched-model'),
                );
            },
        );

        self::assertSame('switched-model', $pdo->query("SELECT model FROM usage_records WHERE session_id = 's'")->fetchColumn(),
            'the fallback reads the session backend, not the launch provider');
    }

    public function testTheSinkPrefersTheThreadedModelOverAnyBackend(): void
    {
        $pdo = $this->recordModelForSessionBackend(threaded: 'judge-9');

        self::assertSame('judge-9', $pdo->query("SELECT model FROM usage_records WHERE session_id = 's'")->fetchColumn());
    }

    /** Without a session override, the plain launch path stamps exactly as before. */
    public function testTheSinkOnAnUnswitchedSessionStampsTheWorkspaceModel(): void
    {
        $pdo = $this->recordModelForSessionBackend();

        self::assertSame('launch-model', $pdo->query("SELECT model FROM usage_records WHERE session_id = 's'")->fetchColumn(),
            'no thread and no override: byte-identical to the pre-W7a answer');
    }

    public function testAnUnknownProviderAnswersWhereTheBackendFactoryRefusesIt(): void
    {
        $host = $this->host(backendFactory: static function (string $provider): \SugarCraft\Code\Backend {
            throw new \RuntimeException("no backend for {$provider}");
        });

        $host->runCommand('model', 'nosuchprovider');

        $flagged = array_values(array_filter($host->history(), static fn (Message $m): bool => $m->error));
        self::assertCount(1, $flagged);
        self::assertStringContainsString('No backend for provider', $flagged[0]->content);
    }

    public function testInitEchoesThenStartsThePromptedTurn(): void
    {
        $host = $this->host();

        $host->runCommand('init');
        $this->drain($host);

        $contents = array_map(static fn (Message $m): string => $m->content, $host->history());
        self::assertContains('/init', $contents, 'the draft echoes first');
        $needle = substr(InitCommand::prompt(''), 0, 24);
        self::assertNotEmpty($needle);
        $carried = array_values(array_filter(
            $contents,
            static fn (string $c): bool => str_contains($c, $needle),
        ));
        self::assertNotEmpty($carried, 'the host submitted the same prompt the TUI types');
        self::assertFalse($host->isBusy());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function promptedCommands(): iterable
    {
        yield 'compress' => ['compress', 'the failed attempts', Compress::triggerPrompt('the failed attempts')];
        yield 'newrule' => ['newrule', 'how we name tests', NewRulePrompt::prompt('how we name tests')];
    }

    #[DataProvider('promptedCommands')]
    public function testACommandThatStartsATurnSendsTheTerminalsPrompt(string $name, string $focus, string $prompt): void
    {
        $host = $this->host();

        $result = $host->runCommand($name, $focus);
        self::assertFalse($result->isRefused(), (string) $result->error);
        $this->drain($host);

        $rows = array_values(array_filter($host->history(), static fn (Message $m): bool => $m->role === Role::User));
        self::assertSame(["/{$name} {$focus}", $prompt], array_map(static fn (Message $m): string => $m->content, $rows));
        self::assertTrue($rows[0]->uiOnly, 'the echo is not sent to the model');
        self::assertFalse($rows[1]->uiOnly);
        self::assertFalse($host->isBusy());
    }

    public function testCompressSaysWhyInAModeThatCannotAndStartsNoTurn(): void
    {
        $host = $this->host();
        $host->runCommand('pruning', 'off');

        $result = $host->runCommand('compress');

        self::assertFalse($host->isBusy());
        self::assertSame(Compress::refusalFor(PruningMode::Off), $result->rows[1]->content);
        self::assertNull($result->effect(CommandEffectKind::SubmitPrompt));
    }

    public function testGoalSetsMarksAndKicksOffWithoutATitleModelRefusal(): void
    {
        $host = $this->host(title: true);

        $host->runCommand('goal', 'ship the demo');
        $this->drain($host);

        $listing = implode("\n", array_map(static fn (Message $m): string => $m->content, $host->history()));
        self::assertStringContainsString('ship the demo', $listing);
        self::assertStringContainsString('/goal', $listing, 'the set row names the command');
        self::assertStringContainsString('Goal check stopped', $listing, 'W7a-3: the kickoff turn was judged — the echo judge never answers in JSON, so the goal stops with that verdict');
        self::assertFalse($host->isBusy());
    }

    public function testGoalWithoutATitleModelRefusesToStartALoop(): void
    {
        $host = $this->host();

        $host->runCommand('goal', 'ship the demo');

        $listing = implode("\n", array_map(static fn (Message $m): string => $m->content, $host->history()));
        self::assertStringContainsString('needs a title model', $listing);
        self::assertSame([], array_values(array_filter(
            $host->history(),
            static fn (Message $m): bool => str_contains($m->content, \SugarCraft\Code\Goal\GoalState::MARKER_PREFIX),
        )), 'neither a goal marker nor a kickoff turn was written — the loop never armed');
    }

    public function testGoalBareAfterSetAnswersStatusAndClearTakesItBack(): void
    {
        $host = $this->host(title: true);
        // W7a-3: a served /goal judges the instant its kickoff turn settles —
        // the echo judge stops it in the same breath as set above. The status
        // and clear arms therefore run against the state a RESUMED session
        // carries: the live marker row, exactly as the transcript holds it.
        self::setHistory($host, [\SugarCraft\Code\Goal\GoalState::new(\SugarCraft\Code\Goal\GoalMode::Goal, 'ship the demo')->toMessage()]);

        $host->runCommand('goal');
        $listing = implode("\n", array_map(static fn (Message $m): string => $m->content, $host->history()));
        self::assertStringContainsString('round', strtolower($listing));

        $host->runCommand('goal', 'clear');
        $listing = implode("\n", array_map(static fn (Message $m): string => $m->content, $host->history()));
        self::assertStringContainsString('cleared', strtolower($listing));
        $this->drain($host);
    }

    public function testGrindRidesTheGoalBodyAtItsOwnRoundCeiling(): void
    {
        $host = $this->host(title: true);

        $host->runCommand('grind', 'fix every red');
        $this->drain($host);

        $listing = implode("\n", array_map(static fn (Message $m): string => $m->content, $host->history()));
        self::assertStringContainsString('50', $listing, 'grind means maxRounds 50, not goal\'s 10');
        self::assertStringContainsString('fix every red', $listing);
    }

    public function testReadOnlyBodiesRefuseTheirMutatingArmsAndKeepTheirListings(): void
    {
        $context = CommandContext::new(history: [], readOnly: true);

        self::assertTrue((new ModelHostCommand())->run($context, '/model openai gpt')->isRefused());
        self::assertTrue((new GoalHostCommand())->run($context, '/goal aim')->isRefused());
        self::assertTrue((new InitHostCommand())->run($context, '/init')->isRefused());
        self::assertTrue((new GrindHostCommand())->run($context, '/grind aim')->isRefused());
        self::assertTrue((new CompressHostCommand())->run($context, '/compress')->isRefused());
        self::assertTrue((new NewRuleHostCommand())->run($context, '/newrule')->isRefused());

        $listing = (new ModelHostCommand())->run($context, '/model');
        self::assertFalse($listing->isRefused(), 'a bare listing writes nothing and stays answerable');
    }

    public function testServeStatusPrintsLiveSpendAndCap(): void
    {
        // C-SES-9.b: serve builds StatusHostCommand with `new $class()` (no
        // arguments), so the live-spend row must ride the context's spend
        // pair — the tracker reseeded from the durable ledger and the
        // configured cap — instead of degrading to the untracked sentence.
        self::assertTrue($this->store->appendUsageRecord('s', Usage::new(
            totalTokens: 500,
            costUsd: 0.02,
            unpricedModel: 'mystery',
        )));

        $host = SessionHost::new(
            's',
            WorkspaceContext::new(
                sessionStore: $this->store,
                backend: new EchoBackend(),
                maxCostUsd: 5.0,
            ),
            history: [],
            customCommands: [],
        );

        $result = $host->runCommand('status');
        self::assertFalse($result->isClientOnly(), '/status is admitted to the server');

        $pages = array_values(array_filter(
            $host->history(),
            static fn (Message $m): bool => str_contains($m->content, 'Spend:'),
        ));
        self::assertNotEmpty($pages, 'the status page carries the Spend: section');

        $lines = explode("\n", $pages[array_key_last($pages)]->content);
        $shapes = array_map(static fn (string $l): string => trim($l), $lines);
        $index = array_search('Spend:', $shapes, true);
        self::assertIsInt($index, 'Spend: stands as its own section header');
        $row = $lines[$index + 1] ?? '';

        self::assertStringNotContainsString('not measured', $row, 'the serve path must print the live tracker, not the untracked row');
        self::assertStringContainsString('≥$', $row, 'the unpriced model renders its lower bound on the spend row');
        self::assertStringContainsString('cap $5.0000', $row, 'the configured cap rides the same row');
    }

    // ------------------------------------------------------------------

    /** @param (\Closure(string): \SugarCraft\Code\Backend)|null $backendFactory */
    private function host(?\Closure $backendFactory = null, bool $title = false): SessionHost
    {
        return SessionHost::new(
            's',
            WorkspaceContext::new(
                sessionStore: $this->store,
                backend: new EchoBackend(),
                backendFactory: $backendFactory,
                titleBackend: $title ? new EchoBackend() : null,
            ),
            history: [],
            customCommands: [],
        );
    }

    /** @return list<Message> one heavy pair past any band plus ten trivial exchanges */
    private function heavyBand(): array
    {
        $rows = [Message::user(str_repeat('a', 4_000)), Message::assistant(str_repeat('b', 4_000))];
        for ($i = 0; $i < 10; $i++) {
            $rows[] = Message::user("q{$i}");
            $rows[] = Message::assistant("r{$i}");
        }

        return $rows;
    }

    private static function setHistory(SessionHost $host, array $history): void
    {
        (new \ReflectionProperty(SessionHost::class, 'history'))->setValue($host, $history);
    }

    private static function aheadOfNeed(SessionHost $host): ?array
    {
        return (new \ReflectionProperty(SessionHost::class, 'aheadOfNeed'))->getValue($host);
    }

    /** @param array{id:string,fingerprint:HistoryFingerprint,summaries:?array<string,string>,safeguardHold:?string} $slot */
    private static function setAheadOfNeed(SessionHost $host, array $slot): void
    {
        (new \ReflectionProperty(SessionHost::class, 'aheadOfNeed'))->setValue($host, $slot);
    }

    private static function workspace(SessionHost $host): WorkspaceContext
    {
        return (new \ReflectionProperty(SessionHost::class, 'workspace'))->getValue($host);
    }

    private static function backend(SessionHost $host): \SugarCraft\Code\Backend
    {
        return (new \ReflectionMethod(SessionHost::class, 'backend'))->invoke($host);
    }

    /**
     * Drive the host's real sink closure once and hand back a PDO on the
     * session db, so each test asserts on the model the durable row carries.
     *
     * @param (\Closure(SessionHost): void)|null $applySessionBackend
     */
    private function recordModelForSessionBackend(?\Closure $applySessionBackend = null, ?string $threaded = null): PDO
    {
        $launch = EngineBackend::new(new ScriptedProvider([]), 'launch-model');
        $host = SessionHost::new(
            's',
            WorkspaceContext::new(sessionStore: $this->store, backend: $launch),
            history: [],
            customCommands: [],
        );
        if ($applySessionBackend !== null) {
            $applySessionBackend($host);
        }

        $sink = (new \ReflectionMethod(SessionHost::class, 'usageRecordSink'))->invoke($host);
        self::assertNotNull($sink, 'a host on the enhanced store carries a sink');
        $sink(Usage::new(totalTokens: 10, costUsd: 0.05), $threaded);

        return new PDO('sqlite:' . $this->dir . '/session.db');
    }

    /** Run the shared loop until the host lets go of the session — bounded. */
    private function drain(SessionHost $host): void
    {
        $loop = \React\EventLoop\Loop::get();
        $poll = $loop->addPeriodicTimer(0.01, static function () use ($host, $loop): void {
            if (!$host->isBusy()) {
                $loop->stop();
            }
        });
        // rev-w7a MAJOR: the ceiling is a bounded drain guard, not a product
        // timeout — a real forked turn is ~0.1s, but the ten-round host goal grind
        // measured ~15.6s under load ~4.5, so 15s reddened deterministically.
        $guard = $loop->addTimer(60.0, static fn () => $loop->stop());
        $loop->run();
        $loop->cancelTimer($poll);
        $loop->cancelTimer($guard);

        self::assertFalse($host->isBusy(), 'the turn settled');
    }
}

/**
 * A provider that answers for any model on request (the double only has to
 * satisfy the switch's type tests — no turn is ever run against it).
 */
final class RebindingProbeProvider implements ProviderInterface, RebindsModel
{
    public function __construct(private string $model = 'old-model')
    {
    }

    public function name(): string
    {
        return 'rebindable';
    }

    public function supportsStreaming(): bool
    {
        return false;
    }

    public function supportsFunctionCalling(): bool
    {
        return false;
    }

    public function supportsVision(): bool
    {
        return false;
    }

    public function supportsDocuments(): bool
    {
        return false;
    }

    public function supportsJsonSchema(): bool
    {
        return false;
    }

    public function contextWindow(): int
    {
        return 100_000;
    }

    public function costPer1kTokens(string $model, string $direction): ?float
    {
        return null;
    }

    public function complete(CompleteRequest $request): CompleteResponse
    {
        throw new \LogicException('the probe never answers a turn');
    }

    public function completeStream(CompleteRequest $request): \Generator
    {
        yield from [];
    }

    public function embeddings(EmbeddingsRequest $request): EmbeddingsResponse
    {
        throw new \LogicException('the probe never embeds');
    }

    public function withModel(string $model): static
    {
        return new self($model);
    }

    public function model(): string
    {
        return $this->model;
    }
}
