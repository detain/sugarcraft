<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Backend;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Support\ProcessContainment;
use SugarCraft\Code\Support\ProcessTree;
use SugarCraft\Code\Tests\Support\ProcessTreeKillTest;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Code\Tools\ToolCall;

/**
 * Audit R3: the cancel teardown of {@see EngineBackend::completeAsync()} ran
 * killTree() and the bounded reap synchronously inside the loop callback that
 * noticed the cancel. The reap waits on loop timers now, and the kill no
 * longer walks all of /proc.
 *
 * WHAT IS OBSERVED. A heartbeat timer looks at the turn child on every tick,
 * and must never see it stopped ('T') with the turn pending: whatever the loop
 * runs then could wait for a lock the stopped child holds, and the kill would
 * never come. The end state (turn rejected as cancelled, command dead) is
 * asserted too.
 */
final class EngineBackendCancelKeepsLoopLiveTest extends TestCase
{
    /** @var list<int> */
    private array $strays = [];

    private string $dir = '';

    protected function setUp(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill')) {
            self::markTestSkipped('completeAsync() only forks (and only tears a tree down) with ext-pcntl + ext-posix.');
        }
        if (!ProcessTree::available() || ProcessContainment::detachedSpawnBinary() === '') {
            self::markTestSkipped('the tree walk needs /proc and the command needs a setsid-detached spawn.');
        }

        $this->dir = \sys_get_temp_dir() . '/cancel_live_' . \getmypid() . '_' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->strays as $pid) {
            @\posix_kill($pid, 9);
        }
        foreach (\glob($this->dir . '/*') ?: [] as $file) {
            @\unlink($file);
        }
        @\rmdir($this->dir);

        parent::tearDown();
    }

    public function testNobodyIsStoppedWhileTheLoopTurnsAfterACancelledTurn(): void
    {
        $marker = 'sleep 30.' . \random_int(100000, 999999);
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('call_1', 'Bash', ['command' => $marker])]),
            new CompleteResponse(content: 'done'),
        ]);
        $backend = EngineBackend::new($provider, 'm')->withTools([new Bash($this->dir)]);

        $tracked = new \ReflectionProperty(EngineBackend::class, 'unreapedChildren');
        $before = \array_keys($tracked->getValue());

        $cancellation = new CancellationSource();
        $promise = $backend->completeAsync([Message::user('go')], null, $cancellation);
        $turnChild = \array_values(\array_diff(\array_keys($tracked->getValue()), $before))[0] ?? null;
        self::assertIsInt($turnChild, 'fixture: completeAsync() did not fork a turn child');
        $this->strays[] = $turnChild;

        $settled = false;
        $error = null;
        $loop = Loop::get();
        $promise->then(
            static function () use (&$settled, $loop): void {
                $settled = true;
                $loop->stop();
            },
            static function (\Throwable $e) use (&$settled, &$error, $loop): void {
                $settled = true;
                $error = $e;
                $loop->stop();
            },
        );

        $seen = false;
        $heldWhilePending = 0;
        $heartbeat = $loop->addPeriodicTimer(0.002, function () use ($marker, $cancellation, $turnChild, &$seen, &$settled, &$heldWhilePending): void {
            if (!$seen) {
                $running = ProcessTreeKillTest::pidsRunning($marker);
                if ($running !== []) {
                    $seen = true;
                    \array_push($this->strays, ...$running);
                    $cancellation->cancel();
                }

                return;
            }
            if (!$settled && (ProcessTree::stat($turnChild)['state'] ?? null) === 'T') {
                $heldWhilePending++;
            }
        });
        $guard = $loop->addTimer(15.0, static fn() => $loop->stop());
        if (!$settled) {
            $loop->run();
        }
        $loop->cancelTimer($guard);
        $loop->cancelTimer($heartbeat);

        self::assertTrue($seen, 'fixture: the command never started, so the cancel proves nothing');
        self::assertTrue($settled, 'the cancelled turn never settled');
        self::assertInstanceOf(\RuntimeException::class, $error);
        self::assertStringContainsString('cancelled', $error->getMessage());
        self::assertSame(0, $heldWhilePending, 'the loop turned while the turn child was stopped');
        self::assertSame([], ProcessTreeKillTest::survivingAfter($marker, 2.0), 'the cancelled turn\'s command kept running');
        self::assertArrayNotHasKey($turnChild, $tracked->getValue(), 'the killed turn child was never reaped');
    }
}
