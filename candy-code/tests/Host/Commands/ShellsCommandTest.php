<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host\Commands;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Code\App\ShellSendSettledMsg;
use SugarCraft\Code\Background\BackgroundShellRegistry;
use SugarCraft\Code\Host\Commands\CommandContext;
use SugarCraft\Code\Host\Commands\CommandEffectKind;
use SugarCraft\Code\Host\Commands\CommandResult;
use SugarCraft\Code\Host\Commands\ShellsCommand;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Message;
use SugarCraft\Code\Tools\BuiltIn\ShellSend;

/**
 * C-TOOL-3.d command surface: `/shells` lists the session's own background
 * shells (plus untagged rows), `output <id> [cursor]` reads a window through
 * the registry, and `stop <id>` walks the existing kill ladder — with the
 * read-only judgement (list/output yes, stop no) and the C-TOOL-3.c ownership
 * law pinned at the command edge: a foreign id answers exactly as an unknown
 * one, and the command NEVER spawns (no start verb exists to spawn through).
 *
 * THE WHOLE FILE AVOIDS `$HOME`: registries are built with an explicit temp
 * `$root` (the same door as the registry and ownership suites), real shells
 * are started only to be read or stopped, and liveness is read by polling
 * `status()` — never a one-shot `proc_get_status()` after a pipe drain.
 */
final class ShellsCommandTest extends TestCase
{
    private string $root;

    /** @var list<array{registry: BackgroundShellRegistry, id: string}> live children to stop in tearDown */
    private array $live = [];

    /**
     * How long the relay-attach poll may tick (each drainLoop() tick is one
     * 10 ms timer, so 500 ticks are about 5 s). The product deadline it
     * supervises, ShellSend::RELAY_ATTACH_BUDGET_MS, is 2000 ms and stays
     * untouched; the OLD 200-tick bound matched that budget exactly, so a
     * slow fork plus the product's own deadline could legitimately overrun
     * the test's patience and the poll exited (with the assertTrue below
     * going red) before the product ever flipped the flag. A generous test
     * bound keeps the assertion about the product's behaviour, not about
     * the test runner's load.
     */
    private const RELAY_ATTACH_POLL_TICKS = 500;

    protected function setUp(): void
    {
        $this->root = (string) sys_get_temp_dir() . '/cc_cmp3d_shells-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0o700, true);
    }

    protected function tearDown(): void
    {
        // The kill ladder is the registry's own door; a leaked `sleep 120`
        // outlives the temp tree otherwise.
        foreach ($this->live as $child) {
            $child['registry']->stop($child['id']);
        }
        $this->live = [];
        foreach (scandir($this->root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $dir = $this->root . '/' . $entry;
            foreach (scandir($dir) ?: [] as $file) {
                @unlink($dir . '/' . $file);
            }
            @rmdir($dir);
        }
        @rmdir($this->root);
    }

    // =====================================================================
    // configuration + read-only judgement
    // =====================================================================

    public function testWithoutAWorkspaceRegistryTheCommandSaysSo(): void
    {
        $result = (new ShellsCommand())->run($this->shellsContext(null), '/shells');
        self::assertStringContainsString('not configured', self::body($result));

        $stop = (new ShellsCommand())->run($this->shellsContext(null), '/shells stop sh-00000000');
        self::assertStringContainsString('not configured', self::body($stop));
    }

    public function testReadOnlyJudgementIsVerbShaped(): void
    {
        self::assertTrue(ShellsCommand::isReadOnlyVerb('list'));
        self::assertTrue(ShellsCommand::isReadOnlyVerb('output'), 'reading a log file changes nothing');
        self::assertFalse(ShellsCommand::isReadOnlyVerb('stop'), 'stop runs the kill ladder on a live child');
        self::assertFalse(ShellsCommand::isReadOnlyVerb('send'), 'C-TOOL-6.k: a send types into a live terminal — the read-only window never opens it');
        self::assertFalse(ShellsCommand::isReadOnlyVerb('frobnicate'));
        // The judgement is case-insensitive the way the dispatch verb read is.
        self::assertTrue(ShellsCommand::isReadOnlyVerb('LIST'));
    }

    // =====================================================================
    // list
    // =====================================================================

    public function testListWithNothingVisibleSaysSoAndCoversBothEmptyShapes(): void
    {
        $registry = $this->shellsRegistry();
        // Empty table.
        self::assertStringContainsString('No background shells', self::body($this->dispatchShells($registry, '/shells')));
        // Non-empty table, nothing visible to THIS owner (all rows are foreign).
        $start = $registry->start('sleep 120', 'belongs to another session', [], 'session-B');
        self::assertTrue($start['ok']);
        $this->trackShell($registry, (string) $start['shell']['id']);
        self::assertStringContainsString('No background shells', self::body($this->dispatchShells($registry, '/shells list')));
    }

    public function testListShowsOwnAndUntaggedRowsButNeverForeignOnes(): void
    {
        $registry = $this->shellsRegistry();
        $mine = $registry->start('sleep 120', 'mine stays hidden', [], 'session-A');
        $tagless = $registry->start('sleep 120', 'untagged is shared');
        $theirs = $registry->start('sleep 120', 'foreign stays hidden', [], 'session-B');
        foreach ([$mine, $tagless, $theirs] as $started) {
            self::assertTrue($started['ok']);
            $this->trackShell($registry, (string) $started['shell']['id']);
        }

        $listing = self::body($this->dispatchShells($registry, '/shells'));
        self::assertStringContainsString('untagged is shared', $listing);
        self::assertStringContainsString('[running]', $listing, 'a live row reads as running');
        self::assertStringNotContainsString('foreign stays hidden', $listing, 'C-TOOL-3.c visibility law at the command edge');
        self::assertStringContainsString((string) $mine['shell']['id'], $listing);
        self::assertStringContainsString((string) $tagless['shell']['id'], $listing);
        self::assertStringNotContainsString((string) $theirs['shell']['id'], $listing);
    }

    // =====================================================================
    // output
    // =====================================================================

    public function testOutputReadsASettledShellsBytesAndPrintsTheNextCursor(): void
    {
        $registry = $this->shellsRegistry();
        $started = $registry->start('printf "alpha line\nbeta line\n"', 'two lines', [], 'session-A');
        self::assertTrue($started['ok']);
        $id = (string) $started['shell']['id'];
        $this->trackShell($registry, $id);
        self::assertSame('finished', $this->waitForSettled($registry, $id, 'session-A')['state']);

        $first = self::body($this->dispatchShells($registry, '/shells output ' . $id));
        self::assertStringContainsString('alpha line', $first);
        self::assertStringContainsString('beta line', $first);
        self::assertStringContainsString('exit 0', $first, 'the settled head reads its exit code');
        self::assertMatchesRegularExpression('/Next cursor: \d+\.\d+/', $first, 'the cursor is the registry 2-part form');

        // Re-reading AT the printed cursor owes nothing new — the walk is
        // byte-honest, it does not re-show what was already served.
        preg_match('/Next cursor: (\d+\.\d+)/', $first, $m);
        self::assertSame(1, preg_match('/^(0|\d+\.\d+)$/', $m[1]), 'the cursor shape re-parses as input');
        $again = self::body($this->dispatchShells($registry, '/shells output ' . $id . ' ' . $m[1]));
        self::assertStringContainsString('no output', strtolower($again));

        // A stopped/unknown id answers with the registry's own missing-id
        // string — foreign and unknown are the SAME answer (C-TOOL-3.c).
        $foreign = $registry->start('sleep 120', 'not yours', [], 'session-B');
        $foreignId = (string) $foreign['shell']['id'];
        $this->trackShell($registry, $foreignId);
        $asForeign = self::body($this->dispatchShells($registry, '/shells output ' . $foreignId));
        $asUnknown = self::body($this->dispatchShells($registry, '/shells output sh-deadbeef'));
        self::assertStringContainsString('no background shell ' . $foreignId, $asForeign);
        self::assertSame(
            str_replace($foreignId, 'sh-deadbeef', $asForeign),
            $asUnknown,
            'the two answers differ only by the id they name',
        );
    }

    public function testOutputRejectsACursorThatIsNeitherForm(): void
    {
        $registry = $this->shellsRegistry();
        $started = $registry->start('sleep 120', 'live', [], 'session-A');
        $id = (string) $started['shell']['id'];
        $this->trackShell($registry, $id);

        $result = $this->dispatchShells($registry, '/shells output ' . $id . ' not-a-cursor');
        self::assertStringContainsString('not a number', self::body($result));
        self::assertStringContainsString('Usage', self::body($this->dispatchShells($registry, '/shells output')), 'the verb with no id is usage');
    }

    // =====================================================================
    // stop
    // =====================================================================

    public function testStopRunsTheLadderAndReportsTheSettledExit(): void
    {
        $registry = $this->shellsRegistry();
        $started = $registry->start('sleep 120', 'stop me', [], 'session-A');
        self::assertTrue($started['ok']);
        $id = (string) $started['shell']['id'];
        $this->trackShell($registry, $id);

        $body = self::body($this->dispatchShells($registry, '/shells stop ' . $id));
        self::assertStringContainsString('stopped', $body);
        // The settled marker lands when the WRAPPER is scheduled to stamp its
        // exit file — awaitGroupDeath confirms group death only — so a
        // one-shot read can catch the row between those two moments under
        // co-shard starvation (CI job 149875150923, 8.4 ParaTest K=4 leg).
        // Poll the registry's own answer with a generous bound, the same
        // lesson RELAY_ATTACH_POLL_TICKS documents up top: the bound (10 s)
        // dwarfs the worst-case ladder (TERM 2 s + KILL 2 s), so a child that
        // genuinely never settles still reddens at the assert below.
        $deadline = microtime(true) + 10.0;
        do {
            $row = $registry->status($id, 'session-A');
            if ($row !== null && $row['state'] !== 'running') {
                break;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);
        self::assertNotNull($row);
        self::assertSame('finished', $row['state'], 'the ladder settled the child inside the command');

        // Stopping the settled row again is a no-op success, not a refusal.
        $second = self::body($this->dispatchShells($registry, '/shells stop ' . $id));
        self::assertStringContainsString('already finished', $second);
    }

    public function testStopOfForeignAndUnknownAnswerAlikeAndNeverTouchTheChild(): void
    {
        $registry = $this->shellsRegistry();
        $started = $registry->start('sleep 120', 'not yours to stop', [], 'session-B');
        $id = (string) $started['shell']['id'];
        $this->trackShell($registry, $id);

        $asForeign = self::body($this->dispatchShells($registry, '/shells stop ' . $id));
        $asUnknown = self::body($this->dispatchShells($registry, '/shells stop sh-deadbeef'));
        self::assertStringContainsString('No background shell ' . $id, $asForeign);
        self::assertStringContainsString('No background shell sh-deadbeef', $asUnknown);
        $row = $registry->status($id, 'session-B');
        self::assertNotNull($row);
        self::assertSame('running', $row['state'], 'the refused stop left the child alone');
    }

    // =====================================================================
    // grammar
    // =====================================================================

    public function testUnknownVerbIsUsageAndTheCommandNamesNoSpawnDoor(): void
    {
        $registry = $this->shellsRegistry();
        self::assertStringContainsString('Usage', self::body($this->dispatchShells($registry, '/shells frobnicate sh-12345678')));

        // There is deliberately no start/add/run verb: spawning stays the
        // Shell tool's single door (the plan's no-new-spawn-sites law).
        foreach (['start', 'run', 'add', 'spawn'] as $verb) {
            self::assertStringContainsString('Usage', self::body($this->dispatchShells($registry, '/shells ' . $verb . ' echo hi')), "no {$verb} verb exists");
        }
    }

    // =====================================================================
    // Fixtures
    // =====================================================================

    private function shellsRegistry(): BackgroundShellRegistry
    {
        return BackgroundShellRegistry::forSession('cc-cmp3d-launch', $this->root);
    }

    /** The command context: workspace carries the registry, session A is the caller. */
    // =====================================================================
    // send (C-TOOL-6.k)
    // =====================================================================

    public function testSendWithoutAnIdAnswersTheUsageLine(): void
    {
        $registry = $this->shellsRegistry();
        $body = self::body($this->dispatchShells($registry, '/shells send'));
        self::assertStringContainsString('/shells', $body);
        self::assertStringContainsString('send <id> <keys', $body, 'the usage sentence names the verb the caller forgot');
    }

    public function testSendRefusesAMalformedIdBeforeAskingAnythingElse(): void
    {
        $registry = $this->shellsRegistry();
        $body = self::body($this->dispatchShells($registry, '/shells send bash-1 ls<Enter>'));
        self::assertStringContainsString('is not of the form sh-xxxxxxxx', $body);
    }

    public function testSendWithoutKeysRefusesAndWithoutATargetRowAnswersTrackedBy(): void
    {
        $registry = $this->shellsRegistry();
        $body = self::body($this->dispatchShells($registry, '/shells send sh-deadbeef'));
        self::assertStringContainsString('needs keys after the id', $body);

        $missing = self::body($this->dispatchShells($registry, '/shells send sh-deadbeef ls<Enter>'));
        self::assertStringContainsString('is tracked by this launch', $missing, 'the registry sentence rides the interface path verbatim');
    }

    public function testSendToAPlainBackgroundShellCarriesTheEnginesSentence(): void
    {
        $registry = $this->shellsRegistry();
        $start = $registry->start('sleep 120', 'plain row');
        $this->trackShell($registry, (string) $start['shell']['id']);

        $body = self::body($this->dispatchShells($registry, '/shells send ' . (string) $start['shell']['id'] . ' ls<Enter>'));
        self::assertStringContainsString('is not an interactive (pty) shell', $body);
        self::assertStringContainsString('input closed with the command', $body, 'the human gets the same honest sentence the model gets');
    }

    public function testAStrangersInteractiveRowIsInvisibleToSend(): void
    {
        $registry = $this->shellsRegistry();
        $start = $registry->startInteractive('sleep 120', 'foreign typing', 80, 24, [], 'session-B');
        self::assertTrue($start['ok']);
        $id = (string) $start['shell']['id'];
        $this->trackShell($registry, $id);

        $body = self::body($this->dispatchShells($registry, '/shells send ' . $id . ' ls<Enter>'));
        self::assertStringContainsString('is tracked by this launch', $body, 'the same sentence as a missing id — no probe of which case fired');
        self::assertSame(0, (int) ($registry->status($id, 'session-B')['humanInputs'] ?? -1), 'the stranger typed nothing the owner can see');
    }

    public function testSendTypesAsAHumanCountsTheTouchAndAnswersTheCursor(): void
    {
        $registry = $this->shellsRegistry();
        $start = $registry->startInteractive('cat', 'human channel', 80, 24);
        self::assertTrue($start['ok']);
        $id = (string) $start['shell']['id'];
        $this->trackShell($registry, $id);

        $marker = 'c6kc' . bin2hex(random_bytes(4));
        $body = $this->settledBody($this->dispatchShells($registry, '/shells send ' . $id . ' ' . $marker . '<Enter>'));
        self::assertStringContainsString('Typed into shell ' . $id, $body);
        self::assertStringContainsString('(' . (strlen($marker) + 1) . ' bytes)', $body, 'the byte count is the DECODED size — <Enter> folded to one byte');
        self::assertMatchesRegularExpression('/cursor \d+/', $body, 'the human answer threads the cursor to read from');
        self::assertSame(1, (int) $registry->status($id)['humanInputs'], 'origin is human: the audit counter moves — this is what tells the model someone touched the shell');

        for ($i = 0; $i < 80; $i++) {
            if (str_contains((string) $registry->read($id, 0)['stdout'], $marker)) {
                break;
            }
            usleep(50_000);
        }
        $shown = self::body($this->dispatchShells($registry, '/shells output ' . $id . ' 0'));
        self::assertStringContainsString($marker, $shown, 'what the human typed is on the screen the human can read back');
    }

    public function testSendWhileTheRelayIsNotAttachedAnswersLaterAndNeverHoldsTheDispatch(): void
    {
        $registry = $this->shellsRegistry();
        $start = $registry->startInteractive('cat', 'attach wait', 80, 24);
        self::assertTrue($start['ok']);
        $id = (string) $start['shell']['id'];
        $this->trackShell($registry, $id);

        $marker = 'att' . bin2hex(random_bytes(3));
        $began = microtime(true);
        $result = $this->dispatchShells($registry, '/shells send ' . $id . ' ' . $marker . '<Enter>');
        $held = microtime(true) - $began;

        // Whether the relay had attached by now or not, the dispatch answers
        // at once: a not-yet-attached relay is waited for on the loop, never
        // in a sleep that would hold the interface for the whole budget.
        self::assertLessThan(1.0, $held, 'the dispatch must not wait out the attach budget itself');
        if ($result->effect(CommandEffectKind::Async) !== null) {
            self::assertCount(1, $result->rows, 'an unattached send echoes the command and nothing else yet');
            self::assertSame('/shells send ' . $id . ' ' . $marker . '<Enter>', self::body($result));
        }

        $settled = $this->settledBody($result);
        self::assertTrue(
            str_contains($settled, 'Typed into shell ' . $id) || str_contains($settled, 'had not opened its input'),
            'the settled row is the send answer or the honest not-ready refusal, got: ' . $settled,
        );
    }

    public function testASendQueuedBehindAPendingOneRunsOnlyAfterItSettles(): void
    {
        $registry = $this->shellsRegistry();
        $gate = new Deferred();
        $ran = [];
        $settled = [];

        $first = ShellsCommand::sequenced($registry, 'sh-0000000a', static function () use (&$ran, $gate): PromiseInterface {
            $ran[] = 'first';

            return $gate->promise();
        });
        $second = ShellsCommand::sequenced($registry, 'sh-0000000a', static function () use (&$ran): PromiseInterface {
            $ran[] = 'second';

            return \React\Promise\resolve(true);
        });
        $first->then(static function () use (&$settled): void {
            $settled[] = 'first';
        });
        $second->then(static function () use (&$settled): void {
            $settled[] = 'second';
        });

        self::assertSame(['first'], $ran, 'the later send must not type while the earlier one still waits on its relay');

        $gate->resolve(true);
        $this->drainLoop();

        self::assertSame(['first', 'second'], $ran, 'the later send runs once the earlier one has settled');
        self::assertSame(['first', 'second'], $settled, 'the settled rows keep dispatch order too');
    }

    public function testAFailedEarlierSendDoesNotHoldBackTheNextOne(): void
    {
        $registry = $this->shellsRegistry();
        $gate = new Deferred();
        $ran = [];

        ShellsCommand::sequenced($registry, 'sh-0000000b', static function () use (&$ran, $gate): PromiseInterface {
            $ran[] = 'first';

            return $gate->promise();
        })->then(null, static function (): void {
        });
        $later = ShellsCommand::sequenced($registry, 'sh-0000000b', static function () use (&$ran): PromiseInterface {
            $ran[] = 'second';

            return \React\Promise\resolve(true);
        });

        $gate->reject(new \RuntimeException('the attach wait broke'));
        $this->drainLoop();

        self::assertSame(['first', 'second'], $ran, 'a send that rejected must release the queue, not wedge it');
        $later->then(null, static function (): void {
        });
    }

    public function testBuildingAQueuedSendClaimsNoQueueSlotAndRunsNoWork(): void
    {
        $registry = $this->shellsRegistry();
        $start = $registry->startInteractive('cat', 'build only', 80, 24);
        self::assertTrue($start['ok']);
        $id = (string) $start['shell']['id'];
        $this->trackShell($registry, $id);

        $gate = new Deferred();
        $held = ShellsCommand::sequenced($registry, $id, static fn (): PromiseInterface => $gate->promise());

        $result = $this->dispatchShells($registry, '/shells send ' . $id . ' queued<Enter>');
        self::assertNotNull($result->effect(CommandEffectKind::Async), 'a send behind a pending one is queued');
        self::assertSame(
            $held,
            $this->sendTails($registry)[$id] ?? null,
            'building the result must not replace the slot the earlier send holds',
        );

        $gate->resolve(true);
        $this->drainLoop();
        $settled = $this->settledBody($result);
        self::assertNotSame('', $settled, 'running the effect performs the queued send and settles its row');
    }

    public function testASendDispatchedBeforeAnEarlierQueuedSendStartsQueuesBehindIt(): void
    {
        $registry = $this->shellsRegistry();
        $start = $registry->startInteractive('cat', 'unstarted queue', 80, 24);
        self::assertTrue($start['ok']);
        $id = (string) $start['shell']['id'];
        $this->trackShell($registry, $id);

        // Hold the slot so the first send is queued, then free it again before
        // the first send's thunk runs: a driver that starts the thunk a tick
        // later (SessionHost) leaves exactly this window.
        $gate = new Deferred();
        ShellsCommand::sequenced($registry, $id, static fn (): PromiseInterface => $gate->promise());
        $first = $this->dispatchShells($registry, '/shells send ' . $id . ' first<Enter>');
        self::assertNotNull($first->effect(CommandEffectKind::Async), 'the first send is queued behind the held slot');
        $gate->resolve(true);
        $this->drainLoop();
        self::assertSame([], $this->sendTails($registry), 'the held slot is free and the first send has not started');

        // The relay attaching in the window is what used to let the second
        // send type at once, ahead of the first.
        for ($i = 0; $i < self::RELAY_ATTACH_POLL_TICKS && !ShellSend::relayAttached($registry->status($id) ?? []); $i++) {
            $this->drainLoop();
        }
        self::assertTrue(ShellSend::relayAttached($registry->status($id) ?? []), 'the relay attaches within the budget');

        $second = $this->dispatchShells($registry, '/shells send ' . $id . ' second<Enter>');
        self::assertNotNull($second->effect(CommandEffectKind::Async), 'a send dispatched before an earlier queued send starts must queue behind it');

        self::assertStringContainsString('Typed into shell ' . $id, $this->settledBody($first));
        self::assertStringContainsString('Typed into shell ' . $id, $this->settledBody($second));

        // Both queued sends have started, so nothing holds the shell: the next
        // send to an attached relay types at once again.
        $third = $this->dispatchShells($registry, '/shells send ' . $id . ' third<Enter>');
        self::assertNull($third->effect(CommandEffectKind::Async), 'a started send releases its queued count');
    }

    public function testTheSettledSendCarriesTheTranscriptEpochItWasTypedUnder(): void
    {
        $registry = $this->shellsRegistry();
        $start = $registry->startInteractive('cat', 'epoch stamp', 80, 24);
        self::assertTrue($start['ok']);
        $id = (string) $start['shell']['id'];
        $this->trackShell($registry, $id);

        // Hold the shell's queue slot, so the send is queued and waits on the loop
        // whatever the relay's state is.
        $gate = new Deferred();
        ShellsCommand::sequenced($registry, $id, static fn (): PromiseInterface => $gate->promise());

        $result = $this->dispatchShells($registry, '/shells send ' . $id . ' epoch<Enter>', 4);
        $gate->resolve(true);
        $this->drainLoop();
        $settled = $this->settledSend($result);

        self::assertSame(4, $settled->transcriptEpoch, 'the answer must carry the generation its send was typed under');
        self::assertSame('session-A', $settled->sessionId);
    }

    /**
     * The send-queue slots of $registry, read through the private WeakMap so a
     * test can see whether building a command claimed one.
     *
     * @return array<string, PromiseInterface<mixed>>
     */
    private function sendTails(BackgroundShellRegistry $registry): array
    {
        $tails = (new \ReflectionProperty(ShellsCommand::class, 'sendTails'))->getValue();

        return $tails instanceof \WeakMap ? ($tails[$registry] ?? []) : [];
    }

    /** Run the loop until the ticks queued by a settled send have fired. */
    private function drainLoop(): void
    {
        $loop = Loop::get();
        $loop->addTimer(0.01, static function () use ($loop): void {
            $loop->stop();
        });
        $loop->run();
    }

    public function testSendsToDifferentShellsDoNotQueueBehindEachOther(): void
    {
        $registry = $this->shellsRegistry();
        $gate = new Deferred();
        $ran = [];

        ShellsCommand::sequenced($registry, 'sh-0000000c', static function () use (&$ran, $gate): PromiseInterface {
            $ran[] = 'first';

            return $gate->promise();
        });
        ShellsCommand::sequenced($registry, 'sh-0000000d', static function () use (&$ran): PromiseInterface {
            $ran[] = 'other shell';

            return \React\Promise\resolve(true);
        });

        self::assertSame(['first', 'other shell'], $ran, 'the queue is per shell id, so another shell is typed at once');
        $gate->resolve(true);
    }

    /**
     * The row a `send` answers with. A send that waited for its relay answers
     * through its async effect, so the thunk runs here and the loop is driven
     * until its promise settles; an on-turn answer is read as it stands.
     */
    private function settledBody(CommandResult $result): string
    {
        if ($result->effect(CommandEffectKind::Async) === null) {
            return self::body($result);
        }

        return $this->settledSend($result)->message->content;
    }

    /** Run a queued or relay-waiting send's effect and hand back the settled message. */
    private function settledSend(CommandResult $result): ShellSendSettledMsg
    {
        $effect = $result->effect(CommandEffectKind::Async);
        self::assertNotNull($effect, 'the send waits, so it answers through an async effect');

        $loop = Loop::get();
        $settled = null;
        $guard = $loop->addTimer(15.0, static function () use ($loop): void {
            $loop->stop();
        });
        ($effect->run())()->then(static function (mixed $msg) use (&$settled, $loop): void {
            $settled = $msg;
            $loop->stop();
        });
        if ($settled === null) {
            $loop->run();
        }
        $loop->cancelTimer($guard);

        self::assertInstanceOf(ShellSendSettledMsg::class, $settled, 'the send settles with its row inside the guard');

        return $settled;
    }

    private function shellsContext(?BackgroundShellRegistry $registry, int $transcriptEpoch = 0): CommandContext
    {
        $workspace = WorkspaceContext::new(root: $this->root);
        if ($registry !== null) {
            $workspace = $workspace->withService(BackgroundShellRegistry::class, $registry);
        }

        return CommandContext::new(
            root: $this->root,
            sessionId: 'session-A',
            workspace: $workspace,
            transcriptEpoch: $transcriptEpoch,
        );
    }

    private function dispatchShells(BackgroundShellRegistry $registry, string $text, int $transcriptEpoch = 0): CommandResult
    {
        return (new ShellsCommand())->run($this->shellsContext($registry, $transcriptEpoch), $text);
    }

    private function trackShell(BackgroundShellRegistry $registry, string $id): void
    {
        $this->live[] = ['registry' => $registry, 'id' => $id];
    }

    /** Poll the registry's own answer until the shell settles; bounded, never one-shot. */
    private function waitForSettled(BackgroundShellRegistry $registry, string $id, ?string $owner): array
    {
        for ($i = 0; $i < 200; $i++) {
            $row = $registry->status($id, $owner);
            if ($row !== null && $row['state'] !== 'running') {
                return $row;
            }
            usleep(50_000);
        }
        self::fail('shell ' . $id . ' never settled within 10s');
    }

    private static function body(CommandResult $result): string
    {
        $last = $result->rows[\count($result->rows) - 1];

        return $last instanceof Message ? $last->content : (string) $last;
    }
}
