<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Cli;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\View;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Renderer as LiveRenderer;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;

final class BootstrapTest extends TestCase
{
    use \SugarCraft\Code\Tests\Support\DrainsSharedLoopTrait;

    use HomeSandboxTrait;

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    private ?string $tmpHome = null;

    protected function setUp(): void
    {
        // The mouse flags ride along because the hosted hit-test tests below
        // need clicks live; either flag left set by another suite would turn
        // Chat::zoneAt() into a constant null and pass them vacuously.
        $volatile = [
            'CANDY_CODE_PROVIDER',
            'CANDY_CODE_BACKEND_CMD',
            'CANDY_CODE_BACKEND_CMD_STREAM',
            'CANDY_CODE_MODEL',
            'CANDY_CODE_TITLE_MODEL',
            'CANDY_CODE_DISABLE_MOUSE',
            'CANDY_CODE_DISABLE_MOUSE_CLICKS',
        ];

        foreach (['HOME', ...$volatile] as $name) {
            $this->savedEnv[$name] = getenv($name);
        }

        // Ambient provider env would otherwise decide which backend path
        // these tests exercise; each test opts in to what it needs.
        foreach ($volatile as $name) {
            putenv($name);
        }

        // A sandbox HOME for EVERY test, not only the ones that ask for one
        // through isolatedHome(): Bootstrap::chat()/app() walk the skill trees
        // under HOME, so without it the roster this class builds is whatever
        // the developer has installed for another CLI.
        $this->isolatedHome();
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();

        foreach ($this->savedEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv("{$name}={$value}");
            }
        }

        if ($this->tmpHome !== null) {
            self::removeTree($this->tmpHome);
            $this->tmpHome = null;
        }
    }

    public function testAvailableProvidersIncludesEveryBuiltInType(): void
    {
        $providers = Bootstrap::availableProviders();

        foreach (['openai', 'anthropic', 'claude-code', 'sglang', 'bedrock', 'vertex', 'custom'] as $type) {
            $this->assertArrayHasKey($type, $providers);
        }
    }

    public function testAvailableProvidersIncludesProjectConfigProviders(): void
    {
        // .candy-code/config.dev.json (checked in) declares 'dev-sglang' as
        // its defaultProvider - the palette's Switch Model action needs it
        // listed here, not only the built-in generic 'sglang' type.
        $providers = Bootstrap::availableProviders();
        $this->assertArrayHasKey('dev-sglang', $providers);
        $this->assertSame('sglang', $providers['dev-sglang']['type'] ?? null);
    }

    public function testBackendForBuildsARealEngineBackendForAKnownType(): void
    {
        // 'sglang' construction only builds config + an HTTP client object
        // (SglangProvider::openAiCompatible()) - no eager network call, so
        // this is safe to build without a reachable server.
        $backend = Bootstrap::backendFor('sglang');
        $this->assertInstanceOf(EngineBackend::class, $backend);
    }

    public function testBackendForThrowsForAnUnknownProviderName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown provider type: this-provider-does-not-exist');
        Bootstrap::backendFor('this-provider-does-not-exist');
    }

    public function testSeedSessionCreatesASessionWhenTheStoreIsEmpty(): void
    {
        $store = $this->store();
        $this->assertSame([], $store->listSessions());

        [$id, $name] = Bootstrap::seedSession($store, 'sglang', 'MiniMax-M2.7');

        $this->assertNotSame('', $id);
        $this->assertNull($name);

        $rows = $store->listSessions();
        $this->assertCount(1, $rows);
        $this->assertSame($id, $rows[0]['id']);
        $this->assertSame('sglang', $rows[0]['provider']);
        $this->assertSame('MiniMax-M2.7', $rows[0]['model']);
    }

    public function testSeedSessionResumesTheMostRecentSessionWithItsName(): void
    {
        $store = $this->store();
        $store->createSession('older', 'echo', 'echo');
        $store->createSession('newest', 'echo', 'echo', null, 'Fix the parser');

        [$id, $name] = Bootstrap::seedSession($store);

        $this->assertSame('newest', $id);
        // Handing the existing name back is what stops Chat's auto-title
        // call re-naming (and overwriting) an already-titled session on the
        // first turn of every later launch.
        $this->assertSame('Fix the parser', $name);
        $this->assertCount(2, $store->listSessions(), 'resuming must not create a second row');
    }

    public function testSeedSessionReportsAResumedUnnamedSessionAsUnnamed(): void
    {
        $store = $this->store();
        $store->createSession('solo', 'echo', 'echo');

        $this->assertSame(['solo', null], Bootstrap::seedSession($store));
    }

    /**
     * The regression this whole step exists for: before it, Bootstrap::chat()
     * handed Chat a store it had never written to and no currentSessionId,
     * so listSessions() stayed empty for the process's whole lifetime and
     * every session-keyed feature was a guaranteed no-op.
     */
    public function testChatOpensALazilyMintedSessionAndTheFirstPromptWritesTheRow(): void
    {
        $home = $this->isolatedHome();

        $chat = Bootstrap::chat($home);

        $sessionId = $chat->currentSessionId();
        $this->assertNotNull($sessionId, 'Bootstrap::chat() must still point the Chat at a session id');

        $store = $chat->sessionStore();
        $this->assertNotNull($store);
        // ISS-102: nothing reaches the store until a prompt goes out. The
        // dispatch route is the public one — the same InitialPromptMsg
        // `init()` delivers for `candy-code <prompt>` — so this pins the
        // real launch→mint chain, closure and all.
        $this->assertSame([], array_column($store->listSessions(), 'id'), 'an unspoken launch writes no row');

        [$spoken] = $chat->update(new \SugarCraft\Code\App\InitialPromptMsg('first words'));

        $this->assertSame(
            [$sessionId],
            array_column($spoken->sessionStore()?->listSessions() ?? [], 'id'),
            'the dispatched prompt mints exactly the row its id names',
        );
        // The LAUNCHER minter wrote it, not a backfilling save: a backfilled
        // row carries no origin (EnhancedSessionStore::saveTranscript would
        // stamp 'candy-code'/'unknown' and a NULL cwd).
        $row = $store->getSession((string) $sessionId);
        $this->assertSame(getcwd(), $row['cwd'], 'the minted row carries the launch working directory');
    }

    /**
     * A launch with no session flag opens a NEW session, so two terminals never
     * share a conversation; `--continue` reopens the most recent one, and puts
     * its saved transcript back in front of the model.
     */
    public function testASecondLaunchOpensANewSessionAndContinueReopensTheLastOne(): void
    {
        $home = $this->isolatedHome();

        $first = Bootstrap::chat($home);
        $second = Bootstrap::chat($home);

        $this->assertNotSame($first->currentSessionId(), $second->currentSessionId());
        // ISS-102: two unspoken launches leave NOTHING behind — the empty
        // rows `--continue` used to reopen are exactly what is gone.
        $this->assertCount(0, $second->sessionStore()?->listSessions() ?? [], 'a launch mints no row until its first prompt');

        $store = $second->sessionStore();
        $this->assertInstanceOf(\SugarCraft\Code\Session\EnhancedSessionStore::class, $store);
        [$secondSpoken] = $second->update(new \SugarCraft\Code\App\InitialPromptMsg('remember me'));
        $this->assertNotNull($store->getSession((string) $second->currentSessionId()), 'the dispatch minted the row');
        // The settled turn is what `--continue` reopens; write the final
        // transcript state directly (the debounced writer has no tick loop
        // in-process here, exactly as in the pre-ISS-102 fixture).
        $store->saveTranscript((string) $secondSpoken->currentSessionId(), [Message::user('remember me'), Message::assistant('I will.')]);

        try {
            Bootstrap::useSessionLaunch(true);
            $continued = Bootstrap::chat($home);
        } finally {
            Bootstrap::useSessionLaunch(false);
        }

        $this->assertSame($second->currentSessionId(), $continued->currentSessionId());
        $this->assertCount(1, $continued->sessionStore()?->listSessions() ?? [], '--continue must not create a row, and the never-prompted first launch left none');
        $this->assertSame(
            ['remember me', 'I will.'],
            array_map(static fn(Message $m): string => $m->content, array_slice($continued->history, 0, 2)),
        );
    }

    /**
     * Audit SES-3(b), end to end through the launcher: a `--continue` into a
     * session another launch still holds opens it READ-ONLY with the fork
     * offer as its last row, and the launch that holds it stays writable.
     * Once the holder is gone the same session opens writable again.
     */
    public function testContinueIntoASessionAnotherLaunchHoldsOpensItReadOnly(): void
    {
        $home = $this->isolatedHome();

        $holder = Bootstrap::chat($home);
        $store = $holder->sessionStore();
        $this->assertInstanceOf(EnhancedSessionStore::class, $store);
        $store->saveTranscript((string) $holder->currentSessionId(), [Message::user('mine'), Message::assistant('yes')]);

        try {
            Bootstrap::useSessionLaunch(true);
            $second = Bootstrap::chat($home);

            $this->assertSame($holder->currentSessionId(), $second->currentSessionId());
            $this->assertFalse($holder->isReadOnlySession());
            $this->assertTrue($second->isReadOnlySession());
            $last = $second->history[\count($second->history) - 1]->content;
            $this->assertStringContainsString('open in another candy-code', $last);
            $this->assertStringContainsString('/branch', $last);

            unset($holder, $second);
            gc_collect_cycles();

            $third = Bootstrap::chat($home);
            $this->assertFalse($third->isReadOnlySession(), 'the lock died with the launch that held it');
        } finally {
            Bootstrap::useSessionLaunch(false);
        }
    }

    /**
     * Audit CLI-2(b): the leftover command-line words ride Bootstrap::app()'s
     * arguments into the hosted Chat, which submits them from init().
     */
    public function testAppHandsTheCommandLinePromptToTheHostedChat(): void
    {
        $home = $this->isolatedHome();

        $app = Bootstrap::app($home, initialPrompt: 'fix the login bug');
        $this->assertInstanceOf(Chat::class, $app->chat);

        $prompt = (new \ReflectionProperty(Chat::class, 'initialPrompt'))->getValue($app->chat);
        $this->assertSame('fix the login bug', $prompt);
        $this->assertNull(
            (new \ReflectionProperty(Chat::class, 'initialPrompt'))->getValue(Bootstrap::app($home)->chat),
            'no words, no prompt',
        );
    }

    /**
     * The wiring W3.M3 exists for: before it, nothing in `src/` or `bin/`
     * ever built an App with a hosted Chat, so the whole pane shell was
     * unreachable from a real run.
     */
    public function testAppHostsTheChatBootstrapAlreadyBuilds(): void
    {
        $home = $this->isolatedHome();

        $app = Bootstrap::app($home);

        $this->assertInstanceOf(App::class, $app);
        $this->assertInstanceOf(Chat::class, $app->chat);
        // The shell reads the id off the hosted chat rather than deriving a
        // second one, so the two can never name different sessions.
        $this->assertNotNull($app->chat->currentSessionId());
        $this->assertSame($app->chat->currentSessionId(), $app->sessionId);
    }

    public function testAppLaunchesCarryNoRowsUntilTheirFirstPromptDispatches(): void
    {
        $home = $this->isolatedHome();

        $first = Bootstrap::app($home);
        // ISS-102: the App shell points at a session id but writes no row —
        // the claim this test used to pin ("seeds exactly one row per
        // launch") was the empty-session accumulation the issue reports.
        $this->assertSame([], $first->chat?->sessionStore()?->listSessions() ?? []);

        // A double-mint inside app()'s funnel would show up here as a SECOND
        // row after the one dispatched prompt.
        $second = Bootstrap::app($home);
        $this->assertNotSame($first->sessionId, $second->sessionId);
        $this->assertSame($second->chat?->currentSessionId(), $second->sessionId);
        $this->assertSame([], $second->chat?->sessionStore()?->listSessions() ?? []);

        $second->chat?->update(new \SugarCraft\Code\App\InitialPromptMsg('first words'));

        $this->assertSame([$second->sessionId], array_column($second->chat?->sessionStore()?->listSessions() ?? [], 'id'));
    }

    public function testAppPopulatesTheShellsOwnPanes(): void
    {
        $home = $this->isolatedHome();

        $app = Bootstrap::app($home);

        // An empty Tools/Skills sidebar in the newly-wired shell is the
        // failure mode this wave is fixing, not an acceptable default.
        $this->assertNotEmpty($app->tools);
        $this->assertContainsOnlyInstancesOf(Tool::class, $app->tools);
        $this->assertInstanceOf(SkillRegistry::class, $app->availableSkills);
    }

    public function testAppFallsBackToTheEchoProviderLabelWithoutASelectedProvider(): void
    {
        $home = $this->isolatedHome();

        $app = Bootstrap::app($home);

        $this->assertSame('echo', $app->provider->name());
        $this->assertSame('echo', $app->model);
    }

    public function testAppLabelsTheShellWithTheSelectedProviderAndModel(): void
    {
        $home = $this->isolatedHome();
        putenv('CANDY_CODE_PROVIDER=sglang');
        putenv('CANDY_CODE_MODEL=MiniMax-M2.7');

        $app = Bootstrap::app($home);

        $this->assertSame('sglang', $app->provider->name());
        $this->assertSame('MiniMax-M2.7', $app->model);
    }

    /**
     * The live chain this step claims: bin/candy-code -> Bootstrap::app() ->
     * App::view() -> Tui\Renderer -> ChatPane -> the live Renderer. The
     * transcript body must come from src/Renderer.php (the content model that
     * carries every Wave 1/2 feature), inside the shell's own chrome.
     */
    public function testAppViewDrawsTheShellChromeAroundTheLiveRenderersTranscript(): void
    {
        $home = $this->isolatedHome();

        // Size arrives as a WindowSizeMsg in production; drive the same path
        // rather than rendering against the cached terminal-size probe.
        [$sized] = Bootstrap::app($home)->update(new WindowSizeMsg(120, 40));
        $this->assertInstanceOf(App::class, $sized);

        $view = $sized->view();
        $body = $view instanceof View ? $view->body : $view;
        $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $body);

        // Shell chrome (Tui\Renderer -> MenuBar).
        $this->assertStringContainsString('Currently: Chat', $plain);
        // Content (ChatPane -> the transcript's own first rows). Since
        // rv-enduser-4 (crush-review-1014) a no-provider launch opens on the
        // offline-echo notice rather than on Renderer's "(empty conversation …)"
        // placeholder — the placeholder's own shape stays pinned against a
        // directly-built Chat in tests/RendererTest.php; what this case reads is
        // that live transcript content reaches the hosted frame.
        $this->assertStringContainsString('No provider is configured', $plain);

        // Invariant 1/3 of Renderer::renderView(): the frame is clipped, never
        // merely padded — an over-tall or over-wide frame desynchronises
        // sugar-core's absolute-cursor repaint (PR #1403).
        $lines = explode("\n", $plain);
        $this->assertLessThanOrEqual(40, count($lines));
        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(120, mb_strwidth($line));
        }
    }

    /**
     * Booting the shell must not break the Wave-2 mouse chain.
     *
     * `Chat` scans its OWN frame for click zones, and in the hosted
     * arrangement that frame is a sub-frame: it sits inside the chat pane's
     * box, below the menu bar and beside the left sidebar. Mouse reports stay
     * terminal-absolute, so the zones have to be re-based onto the composed
     * frame or every click lands on the wrong cell — the regression this
     * asserts against is a `pane:menu` hit two rows above, and ~35 columns
     * left of, the `Ctrl+P menu` text actually painted on screen.
     */
    public function testHostedFrameHitTestsAClickWhereTheTargetIsReallyPainted(): void
    {
        $home = $this->isolatedHome();

        [$sized] = Bootstrap::app($home)->update(new WindowSizeMsg(120, 40));
        $this->assertInstanceOf(App::class, $sized);
        $view = $sized->view();
        $body = $view instanceof View ? $view->body : $view;

        // The on-screen position of a marked element, measured on the frame a
        // user would be looking at rather than on the sub-frame it came from.
        [$col, $row] = self::locate($body, 'Ctrl+P menu');

        $this->assertSame('pane:menu', Chat::zoneAt($col, $row)?->id);
        $this->assertSame('pane:menu', Chat::zoneAt($col + 4, $row)?->id);
        // The cell before the hint is box padding, not a control.
        $this->assertNull(Chat::zoneAt($col - 1, $row));
        // ... and so is the position the un-rebased zone used to occupy.
        $this->assertNull(Chat::zoneAt($col - 30, $row - 2));
    }

    /**
     * The offset above is per-frame state, so a `Chat` rendered on its own
     * after a hosted frame must hit-test against its own coordinates again.
     * {@see \SugarCraft\Code\Renderer::scanRoot()} resets the origin on every
     * scan for exactly this reason.
     */
    public function testStandaloneChatKeepsHitTestingInItsOwnCoordinatesAfterAHostedFrame(): void
    {
        $home = $this->isolatedHome();

        [$sized] = Bootstrap::app($home)->update(new WindowSizeMsg(120, 40));
        $this->assertInstanceOf(App::class, $sized);
        $sized->view();

        $frame = LiveRenderer::render(Bootstrap::chat($home)->withSize(120, 40));
        [$col, $row] = self::locate($frame, 'Ctrl+P menu');

        $this->assertSame('pane:menu', Chat::zoneAt($col, $row)?->id);
    }

    /**
     * 1-based terminal column/row of $needle in a rendered frame, ignoring SGR.
     *
     * @return array{0: int, 1: int}
     */
    private static function locate(string $frame, string $needle): array
    {
        $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $frame);

        foreach (explode("\n", $plain) as $index => $line) {
            $at = mb_strpos($line, $needle);
            if ($at !== false) {
                return [mb_strwidth(mb_substr($line, 0, $at)) + 1, $index + 1];
            }
        }

        self::fail("'{$needle}' is not painted anywhere in the frame");
    }

    /**
     * W1.E3's regression, re-asserted against the shell: `--help` must be
     * answered by ArgvParser/Help before any TUI is constructed. Booting the
     * pane shell above that dispatch would put the user back in a blocking
     * alt-screen for `--help`.
     *
     * Shelling out is the only way to assert this — the ordering lives in the
     * bin script itself, not in a class.
     */
    public function testHelpIsAnsweredBeforeAnyTuiOrSessionIsConstructed(): void
    {
        $home = $this->isolatedHome();
        $lib = dirname(__DIR__, 2);

        [$status, $stdout] = self::runBin([$lib . '/bin/candy-code', '--help'], $lib, $home);

        $this->assertSame(0, $status);
        $this->assertStringContainsString('Usage:', $stdout);
        // No alt-screen switch => Program::run() was never reached.
        $this->assertStringNotContainsString("\e[?1049h", $stdout);
        // Bootstrap::app() would have created the session db on its way to
        // building the Chat; its absence proves nothing was bootstrapped.
        $this->assertFileDoesNotExist($home . '/.candy-code/session.db');
    }

    /**
     * Run the CLI binary to completion under a deadline, so a regression that
     * re-introduces a blocking TUI fails the test instead of hanging CI.
     *
     * @param list<string> $command
     *
     * @return array{0: int, 1: string} exit status, stdout
     */
    private static function runBin(array $command, string $cwd, string $home): array
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        // TMPDIR is forwarded so the child's real startup sweep of abandoned
        // tool-IPC payloads lands in the sandbox tests/bootstrap.php parks
        // there, not in the developer's actual /tmp.
        $env = [
            'HOME' => $home,
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'TMPDIR' => getenv('TMPDIR') ?: sys_get_temp_dir(),
        ];

        $process = proc_open([PHP_BINARY, ...$command], $descriptors, $pipes, $cwd, $env);
        self::assertIsResource($process);

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $deadline = microtime(true) + 30.0;
        while (microtime(true) < $deadline) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            if (!(proc_get_status($process)['running'] ?? false)) {
                break;
            }
            usleep(20_000);
        }

        $stdout .= (string) stream_get_contents($pipes[1]);
        $status = proc_get_status($process);
        if ($status['running'] ?? false) {
            proc_terminate($process, SIGKILL);
            proc_close($process);
            self::fail('bin/candy-code did not exit — a TUI was constructed before the flag dispatch');
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return [$status['exitcode'] ?? -1, $stdout];
    }

    public function testTitleBackendIsNullWithoutASelectedProvider(): void
    {
        $this->isolatedHome();
        putenv('CANDY_CODE_PROVIDER');
        putenv('CANDY_CODE_BACKEND_CMD');

        // No provider to build a cheap backend from; Chat's own fallback to
        // the main backend costs nothing on the Echo/command paths.
        $this->assertNull(Bootstrap::titleBackend());
    }

    public function testTitleBackendIsAToollessBackendOnTheSelectedProvider(): void
    {
        $this->isolatedHome();
        putenv('CANDY_CODE_PROVIDER=sglang');
        putenv('CANDY_CODE_TITLE_MODEL=tiny-model');

        $backend = Bootstrap::titleBackend();
        $this->assertInstanceOf(EngineBackend::class, $backend);

        // The whole point of the separate backend: none of the main turn's
        // expensive apparatus rides along on the title call.
        $this->assertSame('tiny-model', self::peek($backend, 'model'));
        $this->assertSame([], self::peek($backend, 'tools'));
        $this->assertNull(self::peek($backend, 'hookManager'));
        $this->assertNull(self::peek($backend, 'skillRegistry'));
        $this->assertNull(self::peek($backend, 'instructionLoader'));
    }

    public function testTitleBackendIgnoresTheMainConversationModelOverride(): void
    {
        $this->isolatedHome();
        putenv('CANDY_CODE_PROVIDER=sglang');
        putenv('CANDY_CODE_MODEL=the-big-expensive-model');
        putenv('CANDY_CODE_TITLE_MODEL');

        $backend = Bootstrap::titleBackend();
        $this->assertInstanceOf(EngineBackend::class, $backend);
        $this->assertNotSame('the-big-expensive-model', self::peek($backend, 'model'));
    }

    public function testChatCarriesTheCheapTitleBackend(): void
    {
        $home = $this->isolatedHome();
        putenv('CANDY_CODE_PROVIDER=sglang');

        $chat = Bootstrap::chat($home);

        $titleBackend = self::peek($chat, 'titleBackend');
        $this->assertInstanceOf(EngineBackend::class, $titleBackend);
        $this->assertNotSame($chat->backend(), $titleBackend);
        $this->assertFalse(self::peek($titleBackend, 'repositoryContext'), 'a side call describes no repository');
        $this->assertTrue(self::peek(Bootstrap::titleBackend(), 'repositoryContext'), 'the reviewer and the prompt hooks keep the rules');
    }

    private function store(): EnhancedSessionStore
    {
        $dir = $this->isolatedHome();

        return new EnhancedSessionStore($dir . '/seed-session.db');
    }

    /**
     * Point $HOME at a throwaway directory so a test never reads or writes the
     * developer's real ~/.candy-code state -- nor their ~/.claude/skills,
     * which Bootstrap::skillRegistry() now walks. BOTH spellings of HOME are
     * redirected; see Tests\Support\HomeSandboxTrait.
     */
    private function isolatedHome(): string
    {
        if ($this->tmpHome === null) {
            $dir = sys_get_temp_dir() . '/crush-bootstrap-' . bin2hex(random_bytes(6));
            mkdir($dir, 0700, true);
            $this->tmpHome = $dir;
        }

        return $this->useHomeSandbox($this->tmpHome);
    }

    public function testChatCarriesABackgroundSupervisorSoSlashBgIsUsable(): void
    {
        // Without this, /bg answers "Background sessions not configured" on
        // every real run and §5 E3 is unreachable from the
        // binary (the daemon it dispatches to is never even spawned).
        $chat = Bootstrap::chat($this->isolatedHome());

        $this->assertInstanceOf(
            \SugarCraft\Code\Background\BackgroundSupervisor::class,
            $chat->backgroundSupervisor(),
        );
    }

    public function testSlashBgOnABootstrappedChatDefersASpawnInsteadOfSayingItIsNotConfigured(): void
    {
        // The instance check above proves the field is set; this proves the
        // command a user actually types gets past the null guard in
        // Chat::handleBackgroundCommand() and hands back the spawn Cmd
        // (§5 E3). Against a Bootstrap that does not pass a
        // supervisor this fails on both assertions at once.
        [$next, $cmd] = $this->submitLine(Bootstrap::chat($this->isolatedHome()), '/bg run the tests');

        $this->assertStringNotContainsString('Background sessions not configured', self::transcript($next));
        // The Cmd is deliberately NOT invoked: spawnSession() forks a real
        // daemon and blocks on a socket handshake.
        $this->assertInstanceOf(\Closure::class, $cmd);
    }

    public function testSlashForkOnABootstrappedChatReachesTheSupervisorToo(): void
    {
        // /fork needs three things wired at once - the supervisor, the
        // session store, and a seeded currentSessionId - and answers with a
        // different refusal for each, so it is the strictest check that
        // Bootstrap::chat() hands Chat a complete background setup.
        [$next, $cmd] = $this->submitLine(Bootstrap::chat($this->isolatedHome()), '/fork keep porting');

        $transcript = self::transcript($next);
        $this->assertStringNotContainsString('Background sessions not configured', $transcript);
        $this->assertStringNotContainsString('Session store not configured', $transcript);
        $this->assertStringNotContainsString('No active session', $transcript);
        $this->assertInstanceOf(\Closure::class, $cmd);
    }

    /**
     * Type $line into $chat one key at a time and press Enter, mirroring
     * ChatTest's helper — including the extra Enter the "/" popup eats.
     *
     * @return array{0:Chat,1:?\Closure}
     */
    private function submitLine(Chat $chat, string $line): array
    {
        foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            [$chat] = $chat->update(
                $char === ' ' ? new KeyMsg(KeyType::Space, '') : new KeyMsg(KeyType::Char, $char),
            );
        }

        if ($chat->slashMenuMatches() !== []) {
            [$chat] = $chat->update(new KeyMsg(KeyType::Enter, ''));
        }

        /** @var array{0:Chat,1:?\Closure} $result */
        $result = $chat->update(new KeyMsg(KeyType::Enter, ''));

        return $result;
    }

    /** Every message body in $chat's transcript, joined. */
    private static function transcript(Chat $chat): string
    {
        return implode("\n", array_map(static fn($message): string => $message->content, $chat->history));
    }

    private static function peek(object $object, string $property): mixed
    {
        $prop = new \ReflectionProperty($object, $property);

        return $prop->getValue($object);
    }

    private static function removeTree(string $dir): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
