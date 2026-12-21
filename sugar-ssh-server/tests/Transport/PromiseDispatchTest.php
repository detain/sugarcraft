<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Tests\Transport;

use PHPUnit\Framework\TestCase;
use React\Promise;
use React\Promise\PromiseInterface;
use SugarCraft\SshServer\CancellationException;
use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Middleware;
use SugarCraft\SshServer\Middleware\AsyncMiddleware;
use SugarCraft\SshServer\Server;
use SugarCraft\SshServer\Session;
use SugarCraft\SshServer\Transport;
use SugarCraft\SshServer\Transport\HostSshdTransport;

/**
 * Tests for promise-aware dispatch through the transport dispatcher.
 *
 * Verifies that:
 * - a middleware whose handle() returns a promise that calls $next
 *   (AsyncMiddleware style) proceeds through the chain
 * - a middleware returning reject() short-circuits the chain
 *
 * The key invariant: the transport's PromiseAwait::settle() must
 * synchronously drive the promise to settlement; if it throws,
 * the chain short-circuits.
 */
final class PromiseDispatchTest extends TestCase
{
    private function fakeSession(): Session
    {
        return new Session(
            user: 'alice', clientHost: '127.0.0.1', clientPort: 1, serverHost: '127.0.0.1',
            serverPort: 22, term: 'xterm', cols: 80, rows: 24, tty: '/dev/pts/0',
            command: null, lang: 'C.UTF-8',
        );
    }

    public function testAsyncMiddlewareResolveProceedsToNextMiddleware(): void
    {
        $log = [];
        $asyncMw = new class($log) extends AsyncMiddleware {
            /** @var array<string> */
            private array $log;
            public function __construct(array &$ref) { $this->log = &$ref; }
            protected function handleAsync(Context $ctx, Session $s, callable $next): PromiseInterface
            {
                $this->log[] = 'async-pre';
                return Promise\resolve(null)->then(fn () => $next($ctx, $s));
            }
        };
        $recording = new class($log) implements Middleware {
            /** @var array<string> */
            private array $log;
            public function __construct(array &$ref) { $this->log = &$ref; }
            public function handle(Context $ctx, Session $s, callable $next): void
            {
                $this->log[] = 'recording';
            }
        };

        (new HostSshdTransport())->run(
            Context::background(),
            $this->fakeSession(),
            [$asyncMw, $recording],
        );

        $this->assertContains('async-pre', $log);
        $this->assertContains('recording', $log);
    }

    public function testAMiddlewareThatHandsBackAStrayValueDiesAtDispatch(): void
    {
        // The void|Promise contract cannot be native on the interface
        // (PHP rejects void inside union returns), so the one caller
        // that can observe it enforces it: an untyped legacy
        // middleware returning a stray value - the accidental
        // `return $next(...)` class of slip - must name its culprit
        // instead of being silently dropped by the walk.
        $rogue = new class implements Middleware {
            public function handle(Context $ctx, Session $s, callable $next)
            {
                return 'accidental-value';
            }
        };

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('returned string; a middleware must return nothing or a PromiseInterface');

        (new HostSshdTransport())->run(Context::background(), $this->fakeSession(), [$rogue]);
    }

    public function testDoubleDispatchOfNextDiesInsideTheWalk(): void
    {
        // Audit 045: $next is a one-shot. A middleware that calls it twice
        // (the forgot-return-around-a-loop slip) would run the remainder of
        // the stack — including a terminal Spawn — twice. The walk names
        // the culprit instead of doubling the side effects.
        $rogue = new class implements Middleware {
            public function handle(Context $ctx, Session $s, callable $next): void
            {
                $next($ctx, $s);
                $next($ctx, $s);
            }
        };
        $counter = new class implements Middleware {
            public int $calls = 0;
            public function handle(Context $ctx, Session $s, callable $next): void
            {
                $this->calls++;
            }
        };

        try {
            (new HostSshdTransport())->run(Context::background(), $this->fakeSession(), [$rogue, $counter]);
            $this->fail('a middleware that dispatches $next twice must die inside the walk');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('dispatched $next more than once', $e->getMessage());
        }
        $this->assertSame(1, $counter->calls, 'the walk below the rogue must have run exactly once');
    }

    public function testAsyncMiddlewareRejectShortCircuitsChain(): void
    {
        $log = [];
        $asyncMw = new class($log) extends AsyncMiddleware {
            /** @var array<string> */
            private array $log;
            public function __construct(array &$ref) { $this->log = &$ref; }
            protected function handleAsync(Context $ctx, Session $s, callable $next): PromiseInterface
            {
                $this->log[] = 'async-pre';
                return Promise\reject(new \RuntimeException('boom'));
            }
        };
        $recording = new class($log) implements Middleware {
            /** @var array<string> */
            private array $log;
            public function __construct(array &$ref) { $this->log = &$ref; }
            public function handle(Context $ctx, Session $s, callable $next): void
            {
                $this->log[] = 'recording';
            }
        };

        try {
            (new HostSshdTransport())->run(
                Context::background(),
                $this->fakeSession(),
                [$asyncMw, $recording],
            );
            $this->fail('Expected RuntimeException was not thrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertContains('async-pre', $log);
        $this->assertNotContains('recording', $log);
    }

    public function testRejectViaExpectException(): void
    {
        $asyncMw = new class extends AsyncMiddleware {
            protected function handleAsync(Context $ctx, Session $s, callable $next): PromiseInterface
            {
                return Promise\reject(new \RuntimeException('boom'));
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('boom');

        (new HostSshdTransport())->run(
            Context::background(),
            $this->fakeSession(),
            [$asyncMw],
        );
    }

    public function testContextCancelledDuringHandleAbortsTheAwaitAtDispatch(): void
    {
        $log = [];
        $asyncMw = new class($log) extends AsyncMiddleware {
            /** @var array<string> */
            private array $log;
            public function __construct(array &$ref) { $this->log = &$ref; }
            protected function handleAsync(Context $ctx, Session $s, callable $next): PromiseInterface
            {
                // The middleware itself signals cancellation (auth denied the
                // session, client hung up, ...) before handing its result back.
                $ctx->cancel();
                $this->log[] = 'async-pre';
                return Promise\resolve(null)->then(fn () => $next($ctx, $s));
            }
        };
        $recording = new class($log) implements Middleware {
            /** @var array<string> */
            private array $log;
            public function __construct(array &$ref) { $this->log = &$ref; }
            public function handle(Context $ctx, Session $s, callable $next): void
            {
                $this->log[] = 'recording';
            }
        };

        $ctx = Context::background()->withCancelable();
        $failure = null;
        try {
            (new HostSshdTransport())->run($ctx, $this->fakeSession(), [$asyncMw, $recording]);
        } catch (\Throwable $e) {
            $failure = $e;
        }

        // The single settle point consults the live context — the await
        // is refused with the context error instead of completing the chain.
        $this->assertInstanceOf(CancellationException::class, $failure);
        $this->assertContains('async-pre', $log);
        $this->assertNotContains('recording', $log);
    }

    public function testRootCancellationSeenThroughAValueHopStopsTheNextDispatchHop(): void
    {
        // Unlock pin: the per-hop done() guard in the stack walk
        // only becomes load-bearing once cancellation propagates parent→
        // derived. Middleware 1 derives a withValue hop (the exact shape
        // AuthMethods/KeyboardInteractive use), the root is cancelled
        // while that hop is in flight, and dispatch must refuse to START
        // middleware 2 on the now-dead derived context.
        $log = [];
        $deriving = new class($log) implements Middleware {
            /** @var array<string> */
            private array $log;
            public function __construct(array &$ref) { $this->log = &$ref; }
            public function handle(Context $ctx, Session $s, callable $next): void
            {
                $this->log[] = 'deriving';
                $derived = $ctx->withValue('auth.methods', ['password']);
                // Simulate the outside cancel landing between hops.
                $ctx->cancel();
                $next($derived, $s);
            }
        };
        $never = new class($log) implements Middleware {
            /** @var array<string> */
            private array $log;
            public function __construct(array &$ref) { $this->log = &$ref; }
            public function handle(Context $ctx, Session $s, callable $next): void
            {
                $this->log[] = 'never-reached';
            }
        };

        $root = Context::background()->withCancelable();
        (new HostSshdTransport())->run($root, $this->fakeSession(), [$deriving, $never]);

        $this->assertSame(['deriving'], $log, 'the cancelled root must cascade through the withValue hop');
    }

    public function testTheSourceCarriesExactlyOneSettleCallSite(): void
    {
        // Single-settle-point census: PromiseAwait::settle() must be
        // invoked from exactly one place in src/ — the shared stack walk.
        // Before the restructure it was awaited twice per promise (once in
        // AsyncMiddleware::handle, once at dispatch); findings #43/#48.
        $callers = [];
        $srcDir = \dirname(__DIR__, 2) . '/src';
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $tokens = array_values(array_filter(
                \PhpToken::tokenize((string) file_get_contents($file->getPathname())),
                static fn (\PhpToken $t): bool => !$t->is([\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT]),
            ));
            $count = \count($tokens);
            for ($i = 2; $i < $count; $i++) {
                if (!$tokens[$i]->is(\T_STRING) || $tokens[$i]->text !== 'settle') {
                    continue;
                }
                if (!$tokens[$i - 1]->is(\T_DOUBLE_COLON)) {
                    continue;
                }
                // Owner may be the imported short name or any qualified
                // spelling ending in PromiseAwait — a settle call rewritten
                // as \SugarCraft\SshServer\Transport\PromiseAwait::settle() must
                // not sneak past the census.
                $owner = $tokens[$i - 2];
                $namesPromiseAwait = $owner->text === 'PromiseAwait'
                    || ($owner->id === \T_NAME_QUALIFIED || $owner->id === \T_NAME_FULLY_QUALIFIED)
                        && \str_ends_with($owner->text, '\\PromiseAwait');
                if ($namesPromiseAwait) {
                    $callers[] = $file->getFilename();
                }
            }
        }

        $this->assertSame(
            ['DispatchesMiddlewareStack.php'],
            array_values(array_unique($callers)),
            'src/ must contain exactly one PromiseAwait::settle() call site (the transport stack walk)',
        );
    }

    private function neverSettlingAsyncMiddleware(): Middleware
    {
        return new class() extends AsyncMiddleware {
            protected function handleAsync(Context $ctx, Session $s, callable $next): PromiseInterface
            {
                // Deliberately never settles: only the ceiling ends this hop.
                return new Promise\Promise(static function (): void {});
            }
        };
    }

    public function testAKnobCeilingBreachEndsTheWalkRefusalShaped(): void
    {
        // Audit 049's shape change: the operator's ceiling used to escape
        // dispatch as a raw RuntimeException stack trace to the entry
        // script. It now ends through the walk's own error channel — the
        // same markRefused + EXIT_DENIED arm the dead-context guard uses.
        $transport = new HostSshdTransport();
        $transport->armAsyncCeiling(0.05);
        $session = $this->fakeSession();

        $status = $transport->run(
            Context::background(),
            $session,
            [$this->neverSettlingAsyncMiddleware()],
        );

        $this->assertSame(Server::EXIT_DENIED, $status);
        $this->assertTrue($session->refused(), 'the breach must mark the session refused');
    }

    public function testAFurtherContextDeadlineLetsTheHopFinishPastTheKnob(): void
    {
        // The walk hands its ceiling to settle(), and settle tracks the
        // context deadline: a hop slower than the knob but inside the
        // run's deadline proceeds, and the chain completes normally.
        $log = [];
        $slow = new class($log) extends AsyncMiddleware {
            /** @var array<string> */
            private array $log;
            public function __construct(array &$ref) { $this->log = &$ref; }
            protected function handleAsync(Context $ctx, Session $s, callable $next): PromiseInterface
            {
                $this->log[] = 'slow-pre';
                return (new Promise\Promise(static function (callable $resolve): void {
                    \React\EventLoop\Loop::get()->addTimer(0.12, static fn () => $resolve(null));
                }))->then(static fn () => $next($ctx, $s));
            }
        };
        $recording = new class($log) implements Middleware {
            /** @var array<string> */
            private array $log;
            public function __construct(array &$ref) { $this->log = &$ref; }
            public function handle(Context $ctx, Session $s, callable $next): void
            {
                $this->log[] = 'recording';
            }
        };

        $transport = new HostSshdTransport();
        $transport->armAsyncCeiling(0.05);
        $status = $transport->run(
            Context::background()->withDeadline(new \DateTimeImmutable('+3 seconds')),
            $this->fakeSession(),
            [$slow, $recording],
        );

        $this->assertSame(0, $status);
        $this->assertSame(['slow-pre', 'recording'], $log, 'the deadline must have carried the hop past the knob');
    }

    public function testTheCeilingDoorRefusesNonPositiveNumbers(): void
    {
        $transport = new HostSshdTransport();
        foreach ([0.0, -1.0, \NAN, -\INF] as $bad) {
            $threw = false;
            try {
                $transport->armAsyncCeiling($bad);
            } catch (\InvalidArgumentException) {
                $threw = true;
            }
            $this->assertTrue($threw, \sprintf('armAsyncCeiling(%s) must be refused', \var_export($bad, true)));
        }
        // ... and the Server-side door agrees.
        $this->expectException(\InvalidArgumentException::class);
        Server::new()->withAsyncCeiling(0.0);
    }

    public function testTheServerKnobReachesTheWalkAndLeavesTheReceiverUntouched(): void
    {
        // Immutability + wiring in one shape: the same 0.12 s hop is
        // served fine by the un-armed base (default ceiling) and breached
        // refusal-shaped by the armed clone — the value moved to the
        // returned server only. Fresh transports per serve, because the
        // seam stores the arm on the transport instance.
        $log = [];
        $slow = new class($log) extends AsyncMiddleware {
            /** @var array<string> */
            private array $log;
            public function __construct(array &$ref) { $this->log = &$ref; }
            protected function handleAsync(Context $ctx, Session $s, callable $next): PromiseInterface
            {
                $this->log[] = 'slow-pre';
                return (new Promise\Promise(static function (callable $resolve): void {
                    \React\EventLoop\Loop::get()->addTimer(0.12, static fn () => $resolve(null));
                }))->then(static fn () => $next($ctx, $s));
            }
        };

        $base = Server::new()->use($slow);
        $armed = $base->withAsyncCeiling(0.05);

        $this->assertSame(
            0,
            $base->withTransport(new HostSshdTransport())->serve($this->fakeSession(), Context::background()),
            'the receiver of withAsyncCeiling() must keep the default ceiling',
        );
        $this->assertSame(
            Server::EXIT_DENIED,
            $armed->withTransport(new HostSshdTransport())->serve($this->fakeSession(), Context::background()),
            'the armed clone must breach the 0.12 s hop at 0.05 s, refusal-shaped',
        );
        $this->assertSame(
            ['slow-pre', 'slow-pre'],
            $log,
            'both legs reached the middleware; only the await bound differed',
        );
    }

    public function testAnArmedCeilingOnASeamlessTransportIsAConfigurationError(): void
    {
        // The withKeepalive precedent: an arm the transport cannot honour
        // throws at serve() rather than silently keeping the default.
        $bare = new class implements Transport {
            public function run(Context $ctx, Session $session, array $stack): int
            {
                return 0;
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no async ceiling seam');

        Server::new()->withTransport($bare)->withAsyncCeiling(12.0)->serve($this->fakeSession());
    }

    public function testStackedAsyncHopsAreRefusedByTheInnerDoorNotTheOuterCeiling(): void
    {
        // Audit 015's stacked-hop shape: an async hop dispatched from
        // inside another async hop's continuation used to corrupt the
        // outer spin — the inner settle ended the shared loop at the
        // inner promise's decision, the outer promise's resolution never
        // drained, and the caller was told LIVE work had hit
        // transport.async_timeout. Law 2 is mechanical now: the inner
        // await is refused by name at its own entry, and the refusal is
        // a LogicException, never the timeout lie.
        $log = [];
        $outer = new class($log) extends AsyncMiddleware {
            /** @var array<string> */
            private array $log;
            public function __construct(array &$ref) { $this->log = &$ref; }
            protected function handleAsync(Context $ctx, Session $s, callable $next): PromiseInterface
            {
                $this->log[] = 'outer';

                return (new Promise\Promise(static function (callable $resolve): void {
                    \React\EventLoop\Loop::get()->addTimer(0.001, static fn () => $resolve(null));
                }))->then(static fn () => $next($ctx, $s));
            }
        };
        $inner = new class($log) extends AsyncMiddleware {
            /** @var array<string> */
            private array $log;
            public function __construct(array &$ref) { $this->log = &$ref; }
            protected function handleAsync(Context $ctx, Session $s, callable $next): PromiseInterface
            {
                $this->log[] = 'inner';

                return (new Promise\Promise(static function (callable $resolve): void {
                    \React\EventLoop\Loop::get()->addTimer(0.001, static fn () => $resolve(null));
                }))->then(static fn () => $next($ctx, $s));
            }
        };
        $terminal = new class($log) implements Middleware {
            /** @var array<string> */
            private array $log;
            public function __construct(array &$ref) { $this->log = &$ref; }
            public function handle(Context $ctx, Session $s, callable $next): void
            {
                $this->log[] = 'terminal';
            }
        };

        try {
            (new HostSshdTransport())->run(
                Context::background(),
                $this->fakeSession(),
                [$outer, $inner, $terminal],
            );
            $this->fail('stacked async hops must be refused, not awaited twice');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('entered while another settle spin', $e->getMessage());
            $this->assertStringNotContainsString('timed out', $e->getMessage());
        }

        // Both hops were reached (the refusal lands at the inner AWAIT,
        // after the inner middleware already produced its promise), and
        // the chain short-circuited before the terminal handler.
        $this->assertSame(['outer', 'inner'], $log);
    }
}
