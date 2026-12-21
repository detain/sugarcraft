<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Core\Msg\WorkerResultMsg;
use SugarCraft\Core\Tests\Support\LocalSocketPair;
use SugarCraft\Core\Util\Proc\WindowsPipes;
use SugarCraft\Core\WorkerPool;
use SugarCraft\Core\Writer;

/**
 * Pins for the stream-watch legs that share one Windows limitation: a
 * StreamSelectLoop select() only takes sockets, so a pipe or file stream
 * is reported ready before it holds (or accepts) a byte. The README's
 * "Terminal and platform capabilities" section states all four legs;
 * these tests pin, POSIX-proxied, the callback shapes Windows cannot
 * run — on POSIX select() watches the stream for real, and the
 * watcher's own contract (feed bytes, dispatch the callback, land the
 * bytes) is exactly what the Windows arms replace.
 *
 * Covers findings sugar-core-016.
 */
final class WindowsSocketLegsPinTest extends TestCase
{
    private StreamSelectLoop $loop;

    protected function setUp(): void
    {
        $this->loop = new StreamSelectLoop();
    }

    public function testPoolStderrWatcherDispatchesFedBytesIntoTheBoundedTail(): void
    {
        if (WindowsPipes::runtimeNeedsIt()) {
            $this->markTestSkipped(
                'the pool never arms this watcher on Windows — pollWorkerOnWindows() drains the tail'
                . ' on the poll tick there, and WorkerPoolTest::testChildStderrTailSurfacedOnDeath'
                . ' already pins the Windows-visible outcome'
            );
        }

        $pool = new WorkerPool($this->loop, 1);
        $workersProp = new \ReflectionProperty(WorkerPool::class, 'workers');

        // What is pinned is the contract of the closure spawnWorker()
        // installs on the stderr pipe: bytes the child writes to its
        // stderr land, via the loop's read watch, on the worker's bounded
        // keep-last tail. The job RESOLVES, so the child stays parked on
        // its stdin read and the pool still holds the live worker: the
        // watcher is the only route from the child's stderr to the tail —
        // no death path, no poll arm. The response rides stdout and the
        // noise rides stderr, so the settle window after resolve lets the
        // stderr dispatch land whichever pipe select() reported first.
        $resolved = null;
        $rejected = null;
        $pool->dispatch([WorkerPoolTasks::class, 'noisySuccess'])
            ->then(
                function (WorkerResultMsg $msg) use (&$resolved): void {
                    $resolved = $msg;
                    $this->loop->addTimer(0.05, function (): void {
                        $this->loop->stop();
                    });
                },
                function (\Throwable $e) use (&$rejected): void {
                    $rejected = $e;
                    $this->loop->stop();
                }
            );
        $leash = $this->loop->addTimer(10.0, function (): void {
            $this->loop->stop();
        });
        $this->loop->run();
        $this->loop->cancelTimer($leash);

        $this->assertNull($rejected, 'the job must resolve: ' . ($rejected?->getMessage() ?? ''));
        $this->assertNotNull($resolved, 'dispatch never completed inside the leash');

        $workers = $workersProp->getValue($pool);
        $worker = reset($workers);
        $this->assertNotFalse($worker, 'a resolved job leaves the worker alive in the pool');
        $this->assertStringContainsString(
            'pin-noise-9f4e',
            $worker->stderrTail,
            'the stderr watcher callback never dispatched the fed bytes into the tail'
        );
        $this->assertLessThanOrEqual(
            4096,
            strlen($worker->stderrTail),
            'the tail stays bounded at WorkerPool::STDERR_TAIL_BYTES'
        );

        $pool->stop();
    }

    public function testWriterWritePumpDrainsTheBacklogThroughTheWriteWatch(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped(
                'a Windows loopback socket takes a whole send() at once, so a blocked pump — the'
                . ' state that hands the backlog to the write watch — cannot be staged there'
            );
        }
        if (!function_exists('socket_import_stream')) {
            $this->markTestSkipped('ext-sockets is needed to pin SO_SNDBUF on the sink end');
        }

        // The queued-mode leg of the same limitation. On a Windows pipe
        // this watch fires without the stream accepting a byte and the
        // pump's fwrite() parks the loop (the README states it); on POSIX
        // the watch is real, and this pins its shape: a write the stream
        // cannot take arms the watcher, the watcher's pump hands off the
        // rest, and onDrain fires once — with every byte delivered, in
        // order, and nothing queued left over.
        $pair = stream_socket_pair(LocalSocketPair::DOMAIN, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($pair);
        [$sink, $reader] = $pair;
        $this->assertNotFalse(stream_set_blocking($sink, false));
        $sock = \socket_import_stream($sink);
        $this->assertNotFalse($sock);
        $this->assertTrue(\socket_set_option($sock, SOL_SOCKET, SO_SNDBUF, 8192));

        $writer = new Writer($sink);
        $writer->attach($this->loop);

        $payload = str_repeat('x', 400_000); // far past the pinned 8 KiB send buffer

        $received = '';
        $drains = 0;
        $writer->onDrain(function () use (&$drains): void {
            $drains++;
        });
        $this->loop->addReadStream($reader, function ($stream) use (&$received, $payload): void {
            $chunk = fread($stream, 65536);
            if ($chunk !== false && $chunk !== '') {
                $received .= $chunk;
            }
            if (strlen($received) >= strlen($payload)) {
                $this->loop->stop();
            }
        });
        $leash = $this->loop->addTimer(10.0, function (): void {
            $this->loop->stop();
        });

        $writer->write($payload);
        $this->assertGreaterThan(
            0,
            $writer->pendingBytes(),
            'the pinned buffer must fill so the pump hands the remainder to the write watch'
        );

        $this->loop->run();
        $this->loop->cancelTimer($leash);

        $this->assertSame(1, $drains, 'onDrain fires exactly once, on the real complete drain');
        $this->assertSame(0, $writer->pendingBytes());
        $this->assertSame(strlen($payload), strlen($received), 'every queued byte reached the reader');
        $this->assertSame($payload, $received, 'the backlog arrives in order');

        $writer->release();
        fclose($sink);
        fclose($reader);
    }
}
