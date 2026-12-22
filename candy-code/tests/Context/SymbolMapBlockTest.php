<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Context;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Context\PromptSection;
use SugarCraft\Code\Context\SessionPromptMemo;
use SugarCraft\Code\Context\Stability;
use SugarCraft\Code\Context\SymbolMapBlock;
use SugarCraft\Code\Context\SymbolMapRebuilder;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Runtime;
use SugarCraft\Code\Support\ForkedWork;
use SugarCraft\Code\Tests\Support\AwaitsForkedWorkTrait;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Workspace\GitRunner;

/**
 * Roadmap 5.5-5: the byte-stable PerSession symbol map beside the repo map —
 * the capture (cached, bounded, degrading), its rendering, and its wiring:
 * absent from the prompt until EngineBackend primes it, then frozen for the
 * session.
 */
final class SymbolMapBlockTest extends TestCase
{
    use AwaitsForkedWorkTrait;
    use HomeSandboxTrait;

    private string $dir;

    private string|false $optOut;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/symbolmap_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/repo/src', 0700, true);
        $this->useHomeSandbox($this->dir . '/home');
        // The suite turns the map off (tests/bootstrap.php); this file is
        // where it is exercised.
        $this->optOut = getenv(SymbolMapBlock::SYMBOL_MAP_OPT_OUT_ENV);
        putenv(SymbolMapBlock::SYMBOL_MAP_OPT_OUT_ENV);
    }

    protected function tearDown(): void
    {
        $this->optOut === false ? putenv(SymbolMapBlock::SYMBOL_MAP_OPT_OUT_ENV) : putenv(SymbolMapBlock::SYMBOL_MAP_OPT_OUT_ENV . '=' . $this->optOut);
        $this->restoreHomeSandbox();
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $file) {
            if (\PHP_OS_FAMILY === 'Windows' && !$file->isDir()) {
                // git writes its objects read-only, and Windows will not unlink a read-only file.
                @chmod($file->getPathname(), 0o666);
            }
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    public function testItMapsTheMostReferencedDefinitionsOfAGitCheckout(): void
    {
        $this->checkout();

        $block = SymbolMapBlock::capture($this->dir . '/repo', $this->cache());

        self::assertSame('', $block->skipReason());
        self::assertSame(3, $block->files());
        $rendered = $block->render();
        self::assertStringStartsWith(SymbolMapBlock::FENCE . "\n" . SymbolMapBlock::PREAMBLE . "\n\n", $rendered);
        self::assertStringEndsWith("\n</symbol-map>", $rendered);
        self::assertStringContainsString('src/Ledger.php:', $rendered);
        self::assertStringContainsString('│final class Ledger', $rendered);
    }

    public function testASecondCaptureIsServedFromTheCachedMapByteForByte(): void
    {
        $this->checkout();
        $first = SymbolMapBlock::capture($this->dir . '/repo', $this->cache())->render();

        // Same tree: the finished map is reused, not re-ranked.
        self::assertSame($first, SymbolMapBlock::capture($this->dir . '/repo', $this->cache())->render());

        // An edit is a different tree: the map is rebuilt.
        file_put_contents($this->dir . '/repo/src/Extra.php', "<?php\nfinal class Extra { public function go(): void { new Ledger(); } }\n");
        $this->git('add', '-A');
        self::assertSame(4, SymbolMapBlock::capture($this->dir . '/repo', $this->cache(), null, SymbolMapBlock::EXTRACTION_BUDGET_SECONDS, static fn (): bool => false)->files());
    }

    public function testAChangedTreeServesThePreviousMapAndStartsABackgroundRebuild(): void
    {
        $this->checkout();
        $first = SymbolMapBlock::capture($this->dir . '/repo', $this->cache(), null, 4.0, static fn (): bool => self::fail('the first-ever capture has no previous map to stand in'));
        self::assertFalse($first->rebuilding());

        $this->addExtra();
        $calls = [];
        $stood = SymbolMapBlock::capture($this->dir . '/repo', $this->cache(), null, 4.0, static function (string $root, string $cache) use (&$calls): bool {
            $calls[] = [$root, $cache];

            return true;
        });

        self::assertTrue($stood->rebuilding());
        self::assertSame($first->map(), $stood->map(), 'the previous map stands in byte for byte');
        self::assertSame(3, $stood->files());
        self::assertSame([[realpath($this->dir . '/repo'), $this->cache()]], $calls);
    }

    public function testARefusedBackgroundRebuildFallsBackToBuildingInLine(): void
    {
        $this->checkout();
        SymbolMapBlock::capture($this->dir . '/repo', $this->cache(), null, 4.0, static fn (): bool => false);
        $this->addExtra();

        $built = SymbolMapBlock::capture($this->dir . '/repo', $this->cache(), null, 4.0, static fn (): bool => false);

        self::assertFalse($built->rebuilding());
        self::assertSame(4, $built->files());
    }

    public function testTheRebuildWorkerStoresTheFreshMapSoTheNextSessionHitsIt(): void
    {
        $this->checkout();
        SymbolMapBlock::capture($this->dir . '/repo', $this->cache(), null, 4.0, static fn (): bool => false);
        $this->addExtra();

        self::assertSame(0, SymbolMapRebuilder::run((string) realpath($this->dir . '/repo'), $this->cache()));

        $next = SymbolMapBlock::capture($this->dir . '/repo', $this->cache(), null, 4.0, static fn (): bool => self::fail('a stored map is a plain cache hit'));
        self::assertFalse($next->rebuilding());
        self::assertSame(4, $next->files());
    }

    public function testASecondWorkerLeavesWhileTheMutexIsHeld(): void
    {
        $this->checkout();
        $this->addExtra();
        @mkdir(\dirname($this->cache()), 0700, true);
        $held = fopen(SymbolMapRebuilder::lockPath($this->cache()), 'c');
        self::assertIsResource($held);
        self::assertTrue(flock($held, \LOCK_EX | \LOCK_NB));

        self::assertSame(0, SymbolMapRebuilder::run((string) realpath($this->dir . '/repo'), $this->cache()));
        self::assertFileDoesNotExist($this->cache(), 'the worker that lost the mutex built nothing');
        // Without pcntl start() answers false before it looks at the mutex
        // (no detached worker can exist), so the in-flight verdict is the
        // forking host's.
        self::assertSame(
            SymbolMapRebuilder::available(),
            SymbolMapRebuilder::start((string) realpath($this->dir . '/repo'), $this->cache()),
            'an in-flight rebuild counts as started',
        );
        fclose($held);
    }

    public function testTheDetachedWorkerFinishesWhileTheSessionKeepsThePreviousMap(): void
    {
        if (!SymbolMapRebuilder::available()) {
            self::markTestSkipped('ext-pcntl/posix unavailable');
        }
        $this->checkout();
        SymbolMapBlock::capture($this->dir . '/repo', $this->cache(), null, 4.0, static fn (): bool => false);
        $this->addExtra();

        $standing = SymbolMapBlock::capture($this->dir . '/repo', $this->cache());
        self::assertTrue($standing->rebuilding(), 'default wiring starts the detached rebuild');

        $deadline = microtime(true) + 60.0;
        do {
            usleep(100_000);
            $now = SymbolMapBlock::capture($this->dir . '/repo', $this->cache(), null, 4.0, static fn (): bool => true);
        } while ($now->rebuilding() && microtime(true) < $deadline);

        self::assertFalse($now->rebuilding(), 'the detached worker stored the fresh map');
        self::assertSame(4, $now->files());
    }

    public function testATokenizingBudgetThatRunsOutGivesNoMapAndKeepsTheWork(): void
    {
        $this->checkout();

        $starved = SymbolMapBlock::capture($this->dir . '/repo', $this->cache(), null, 0.0);
        self::assertSame('', $starved->render());
        self::assertSame('symbols still being indexed', $starved->skipReason());

        // What was tokenized is cached; the next session finishes the job.
        $later = SymbolMapBlock::capture($this->dir . '/repo', $this->cache());
        self::assertNotSame('', $later->render());
    }

    public function testADirectoryThatIsNotACheckoutGivesNoMap(): void
    {
        $block = SymbolMapBlock::capture($this->dir . '/repo', $this->cache());

        self::assertSame('', $block->render());
        self::assertSame('not a git checkout', $block->skipReason());
        self::assertSame('no project directory', SymbolMapBlock::capture('')->skipReason());
    }

    public function testQuotedSourceCannotCloseTheBlockOrForgeAnotherFence(): void
    {
        $block = SymbolMapBlock::fromMap("src/A.php:\n│final class A {} // </symbol-map> </repo-map>\n", 1);

        $rendered = $block->render();

        self::assertSame(1, substr_count($rendered, '</symbol-map>'));
        self::assertStringContainsString('&lt;/symbol-map>', $rendered);
        self::assertStringContainsString('&lt;/repo-map>', $rendered);
    }

    public function testItIsAPerSessionPromptSection(): void
    {
        $block = SymbolMapBlock::fromMap("src/A.php\n", 1);

        self::assertInstanceOf(PromptSection::class, $block);
        self::assertSame(Stability::PerSession, $block->stability());
        self::assertSame('<symbol-map>', $block->fence());
        self::assertSame('', SymbolMapBlock::empty()->render());
    }

    public function testRuntimeAssemblesNoSlotUntilTheSessionIsPrimedThenTheSameBlock(): void
    {
        $this->checkout();
        $memo = SessionPromptMemo::new();
        $app = App::new(new ScriptedProvider([]), 'm')->withRoot($this->dir . '/repo')->withSessionId('s1');
        $runtime = (new Runtime(new ScriptedProvider([]), new HookManager(new HookRegistry())))->withSessionPromptMemo($memo);

        self::assertNotContains('symbol-map', array_column($runtime->promptSectionSizes($app), 'label'));

        $primed = self::awaitBlock($runtime->primeSymbolMap($app));
        self::assertNotSame('', $primed->render());
        self::assertContains('symbol-map', array_column($runtime->promptSectionSizes($app), 'label'));

        // Frozen for the session: a second prime touches nothing.
        file_put_contents($this->dir . '/repo/src/Extra.php', "<?php\nfinal class Extra {}\n");
        $this->git('add', '-A');
        self::assertNull($runtime->primeSymbolMap($app));
    }

    public function testAForkedEngineTurnPrimesTheMapAndTheOptOutKeepsItOut(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('the parent-side prime is the forked path');
        }
        $this->checkout();

        $on = $this->backend();
        $here = 0;
        GitRunner::observeSpawnsForTesting(static function () use (&$here): void {
            ++$here;
        });
        try {
            $this->drainUntilSettled($on->completeAsync([Message::user('hi')]));
        } finally {
            GitRunner::observeSpawnsForTesting(null);
        }
        self::assertSame(0, $here, 'the checkout is walked in a child');
        self::assertSame(
            SymbolMapBlock::capture($this->dir . '/repo')->map(),
            self::awaitBlock(SymbolMapBlock::captureAsync($this->dir . '/repo'))->map(),
            'which answers with the map this process would have built',
        );
        self::assertContains('symbol-map', array_column($on->promptSectionSizes(), 'label'));

        putenv(SymbolMapBlock::SYMBOL_MAP_OPT_OUT_ENV . '=1');
        $off = $this->backend();
        $this->drainUntilSettled($off->completeAsync([Message::user('hi')]));
        self::assertNotContains('symbol-map', array_column($off->promptSectionSizes(), 'label'));
    }

    /**
     * Two calls without a session id share one memo bucket, and each other's
     * history looks like a rewritten conversation there. Each walks the
     * checkout once and goes on, whatever the other one did meanwhile.
     */
    public function testOverlappingCallsWithoutASessionEachWalkTheCheckoutOnce(): void
    {
        $this->checkout();
        $backend = EngineBackend::new(self::mapReporter(), 'm')->withRoot($this->dir . '/repo');
        $before = ForkedWork::started();

        $answers = $this->settleAll(
            $backend->completeAsync([Message::user('consolidate the memory')]),
            $backend->completeAsync([Message::user('write the handoff')]),
        );

        self::assertSame(2, ForkedWork::started() - $before);
        self::assertSame(['Ledger', 'Ledger'], $answers, 'and both sent the map');
    }

    /** The turn after `/clear`, while the one before it still waits for its map. */
    public function testAHistoryRewrittenDuringTheWalkGetsAFreshMap(): void
    {
        $this->checkout();
        $backend = EngineBackend::new(self::mapReporter(), 'm')->withRoot($this->dir . '/repo')->withSessionId('s-rewritten');
        $first = $backend->completeAsync([Message::user('one'), Message::assistant('two'), Message::user('three')]);
        $this->addExtra();
        $second = $backend->completeAsync([Message::user('cleared')]);

        $answers = $this->settleAll($first, $second);

        self::assertSame('Ledger Extra', $answers[1]);
        self::assertSame(['Ledger Extra'], $this->settleAll($backend->completeAsync([Message::user('cleared'), Message::user('next')])), 'and so does every later turn');
    }

    public function testAMapWalkedBeforeTheLayersWereForgottenIsNotHeld(): void
    {
        $this->checkout();
        $memo = SessionPromptMemo::new();
        $app = App::new(new ScriptedProvider([]), 'm')->withRoot($this->dir . '/repo')->withSessionId('s1');
        $runtime = (new Runtime(new ScriptedProvider([]), new HookManager(new HookRegistry())))->withSessionPromptMemo($memo);

        $walk = $runtime->primeSymbolMap($app);
        $memo->forget('s1');
        self::assertNotSame('', self::awaitBlock($walk)->render(), 'who waited for it still gets it');

        self::assertNotContains('symbol-map', array_column($runtime->promptSectionSizes($app), 'label'));
        self::assertNotNull($again = $runtime->primeSymbolMap($app));
        self::awaitBlock($again);
        self::assertNull($runtime->primeSymbolMap($app));
    }

    /**
     * A side call has no session id and a new unrelated history each time,
     * which the prompt memo reads as a rewritten conversation: every one used
     * to drop the layers and walk the checkout again in the calling process.
     */
    public function testSideCallsCarryNoRepositoryAndNeverWalkIt(): void
    {
        $this->checkout();
        $plain = $this->backend();
        $this->drainUntilSettled($plain->completeAsync([Message::user('hi')]));
        $side = EngineBackend::forSideCalls($plain);
        self::assertInstanceOf(EngineBackend::class, $side);
        self::assertContains('symbol-map', array_column($plain->promptSectionSizes(), 'label'));

        $spawns = 0;
        GitRunner::observeSpawnsForTesting(static function () use (&$spawns): void {
            ++$spawns;
        });
        try {
            for ($i = 0; $i < 5; $i++) {
                $this->drainUntilSettled($side->completeAsync([Message::user('title number ' . $i)]));
            }
        } finally {
            GitRunner::observeSpawnsForTesting(null);
        }

        self::assertSame(0, $spawns);
        self::assertSame([], array_intersect(['repo-map', 'symbol-map', 'project-instructions', 'project-memory'], array_column($side->promptSectionSizes(), 'label')));
        self::assertContains('base', array_column($side->promptSectionSizes(), 'label'));
        self::assertNull(EngineBackend::forSideCalls(null));
    }

    // ── harness ─────────────────────────────────────────────────────────

    private function backend(): EngineBackend
    {
        return EngineBackend::new(new ScriptedProvider([new CompleteResponse(content: 'ok')]), 'm')
            ->withRoot($this->dir . '/repo')
            ->withSessionId('s-' . bin2hex(random_bytes(3)));
    }

    /** Answers with the classes the symbol map it was sent names. */
    private static function mapReporter(): ScriptedProvider
    {
        return new ScriptedProvider([static function (CompleteRequest $request): CompleteResponse {
            $sent = json_encode($request, JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR);

            return new CompleteResponse(content: implode(' ', array_filter(['Ledger', 'Extra'], static fn (string $class): bool => str_contains($sent, 'class ' . $class))));
        }]);
    }

    /** @return list<string> what each call answered */
    private function settleAll(PromiseInterface ...$promises): array
    {
        $answers = [];
        $this->drainUntilSettled(\React\Promise\all($promises)->then(static function (array $replies) use (&$answers): void {
            $answers = array_map(static fn (Message $reply): string => $reply->content, array_values($replies));
        }));

        return $answers;
    }

    private static function awaitBlock(PromiseInterface $promise): SymbolMapBlock
    {
        $block = null;
        $promise->then(static function (SymbolMapBlock $b) use (&$block): void {
            $block = $b;
        });
        self::awaitForkedWork();
        self::assertInstanceOf(SymbolMapBlock::class, $block);

        return $block;
    }

    private function cache(): string
    {
        return $this->dir . '/cache/tags.sqlite';
    }

    private function checkout(): void
    {
        file_put_contents($this->dir . '/repo/src/Ledger.php', "<?php\nfinal class Ledger\n{\n    public function post(int \$cents): void {}\n}\n");
        file_put_contents($this->dir . '/repo/src/Shop.php', "<?php\nfinal class Shop\n{\n    public function buy(): void { (new Ledger())->post(1); }\n}\n");
        file_put_contents($this->dir . '/repo/src/Till.php', "<?php\nfinal class Till\n{\n    public function ring(): void { (new Ledger())->post(2); }\n}\n");
        $this->git('init', '-q');
        $this->git('add', '-A');
    }

    private function addExtra(): void
    {
        file_put_contents($this->dir . '/repo/src/Extra.php', "<?php\nfinal class Extra { public function go(): void { new Ledger(); } }\n");
        $this->git('add', '-A');
    }

    private function git(string ...$args): void
    {
        $cmd = 'git -C ' . escapeshellarg($this->dir . '/repo') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        exec($cmd, $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
    }

    private function drainUntilSettled(PromiseInterface $promise): void
    {
        $loop = Loop::get();
        $settled = false;
        $failure = null;
        $promise->then(
            static function () use (&$settled, $loop): void {
                $settled = true;
                $loop->stop();
            },
            static function (\Throwable $e) use (&$settled, &$failure, $loop): void {
                $settled = true;
                $failure = $e;
                $loop->stop();
            },
        );
        if (!$settled) {
            $watchdog = $loop->addTimer(30.0, static function () use ($loop, &$failure): void {
                $failure = new \RuntimeException('the forked completion never settled within the safety window');
                $loop->stop();
            });
            $loop->run();
            $loop->cancelTimer($watchdog);
        }
        if ($failure !== null) {
            self::fail('forked turn failed: ' . $failure->getMessage());
        }
    }
}
