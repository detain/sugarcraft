<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Tests\Middleware;

use PHPUnit\Framework\TestCase;
use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Middleware\Spawn;
use SugarCraft\SshServer\Server;
use SugarCraft\SshServer\Session;
use SugarCraft\SshServer\Transport\ChildSpawner;
use SugarCraft\SshServer\Transport\InProcessTransport;
use SugarCraft\SshServer\Transport\HostSshdTransport;

final class SpawnTest extends TestCase
{
    private function fakeSession(): Session
    {
        return new Session(
            user: 'alice', clientHost: '127.0.0.1', clientPort: 1, serverHost: '127.0.0.1',
            serverPort: 22, term: 'xterm', cols: 80, rows: 24, tty: '/dev/pts/0',
            command: null, lang: 'C.UTF-8',
        );
    }

    public function testFactoryReceivesSessionAndReturnedCmdReachesSpawner(): void
    {
        $observedSession = null;
        $observedCmd = null;
        $observedEnv = null;

        $spawner = new class($observedCmd, $observedEnv) implements ChildSpawner {
            public function __construct(
                private ?array &$cmd,
                private ?array &$env,
            ) {}
            public function runChild(Session $session, array $cmd, ?array $env = null): int
            {
                $this->cmd = $cmd;
                $this->env = $env;
                return 0;
            }

            public function signalChild(int $signal): void {}
        };

        $spawn = new Spawn(function (Session $s) use (&$observedSession): array {
            $observedSession = $s;
            return [
                'cmd' => ['/bin/bash', '-l'],
                'env' => ['TERM' => $s->term, 'USER' => $s->user],
            ];
        });
        $spawn->setTransport($spawner);

        $session = $this->fakeSession();
        $spawn->handle(Context::background(), $session, fn() => null);

        $this->assertSame($session, $observedSession, 'factory must receive the active Session');
        $this->assertSame(['/bin/bash', '-l'], $observedCmd);
        $this->assertSame(['TERM' => 'xterm', 'USER' => 'alice'], $observedEnv);
    }

    public function testFactoryWithNoEnvDefaultsToNull(): void
    {
        $observedEnv = 'unset';

        $spawner = new class($observedEnv) implements ChildSpawner {
            public function __construct(private mixed &$env) {}
            public function runChild(Session $s, array $cmd, ?array $env = null): int
            {
                $this->env = $env;
                return 0;
            }

            public function signalChild(int $signal): void {}
        };

        $spawn = new Spawn(fn () => ['cmd' => ['/bin/true']]);
        $spawn->setTransport($spawner);
        $spawn->handle(Context::background(), $this->fakeSession(), fn() => null);

        $this->assertNull($observedEnv);
    }

    public function testThrowsWhenNoTransportInjected(): void
    {
        $spawn = new Spawn(fn () => ['cmd' => ['/bin/true']]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/InProcessTransport/');
        $spawn->handle(Context::background(), $this->fakeSession(), fn() => null);
    }

    public function testThrowsOnNonArrayFactoryReturn(): void
    {
        $spawn = new Spawn(fn () => 'not-an-array');
        $spawn->setTransport($this->nullSpawner());

        $this->expectException(\InvalidArgumentException::class);
        $spawn->handle(Context::background(), $this->fakeSession(), fn() => null);
    }

    public function testThrowsOnMissingCmdKey(): void
    {
        $spawn = new Spawn(fn () => ['env' => []]);
        $spawn->setTransport($this->nullSpawner());

        $this->expectException(\InvalidArgumentException::class);
        $spawn->handle(Context::background(), $this->fakeSession(), fn() => null);
    }

    public function testThrowsOnEmptyCmd(): void
    {
        $spawn = new Spawn(fn () => ['cmd' => []]);
        $spawn->setTransport($this->nullSpawner());

        $this->expectException(\InvalidArgumentException::class);
        $spawn->handle(Context::background(), $this->fakeSession(), fn() => null);
    }

    public function testThrowsOnNonStringArgvElement(): void
    {
        // Audit 043: the docblock promises list<string>; the element type
        // is enforced where the promise is made, not where proc_open
        // discovers the lie.
        foreach ([42, 3.14, null, [], true] as $poison) {
            $spawn = new Spawn(fn () => ['cmd' => ['/bin/ls', $poison]]);
            $spawn->setTransport($this->nullSpawner());

            try {
                $spawn->handle(Context::background(), $this->fakeSession(), fn () => null);
                $this->fail('a non-string argv element must die at validation, got type ' . \gettype($poison));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('argv strings', $e->getMessage());
            }
        }
    }

    public function testThrowsOnNonArrayEnv(): void
    {
        // Audit 030: the old ternary folded every present-but-non-array
        // env (a 'TERM=x' string, an explicit null) into `null`, which
        // runChild reads as "no scrub" — the child inherits the full
        // server environment, the opposite of a fail-loud refusal. The
        // factory contract promises array<string,string>; a broken shape
        // now dies here under its own named message, mirroring the cmd
        // arm above.
        foreach (['TERM=x', 42, 3.14, true, null] as $poison) {
            $spawn = new Spawn(fn () => ['cmd' => ['/bin/ls'], 'env' => $poison]);
            $spawn->setTransport($this->nullSpawner());

            try {
                $spawn->handle(Context::background(), $this->fakeSession(), fn () => null);
                $this->fail('a non-array env must die at validation, got type ' . \gettype($poison));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('env must be an array', $e->getMessage());
            }
        }
    }

    public function testThrowsOnNonStringEnvValue(): void
    {
        // Audit 031: env values are string-checked the way argv elements
        // are — a nested array or object surface-coerces or dies at
        // proc_open luck, so refuse it under the same named key.
        foreach ([42, 3.14, null, [], true] as $poison) {
            $spawn = new Spawn(fn () => ['cmd' => ['/bin/ls'], 'env' => ['TERM' => $poison]]);
            $spawn->setTransport($this->nullSpawner());

            try {
                $spawn->handle(Context::background(), $this->fakeSession(), fn () => null);
                $this->fail('a non-string env value must die at validation, got type ' . \gettype($poison));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('env must be an array', $e->getMessage());
            }
        }
    }

    public function testEnvArrayOfStringsReachesSpawnerUnchanged(): void
    {
        // Accept polarity, stated next to the refusals it mirrors: a
        // well-shaped env passes validation untouched. (The absent-env
        // → null default is pinned by testFactoryWithNoEnvDefaultsToNull.)
        $observedEnv = 'unset';

        $spawner = new class($observedEnv) implements ChildSpawner {
            public function __construct(private mixed &$env) {}
            public function runChild(Session $s, array $cmd, ?array $env = null): int
            {
                $this->env = $env;
                return 0;
            }

            public function signalChild(int $signal): void {}
        };

        $spawn = new Spawn(fn () => ['cmd' => ['/bin/true'], 'env' => ['PATH' => '/bin', 'LANG' => 'C.UTF-8']]);
        $spawn->setTransport($spawner);
        $spawn->handle(Context::background(), $this->fakeSession(), fn() => null);

        $this->assertSame(['PATH' => '/bin', 'LANG' => 'C.UTF-8'], $observedEnv);
    }

    public function testDoesNotInvokeNext(): void
    {
        $nextCalled = false;

        $spawn = new Spawn(fn () => ['cmd' => ['/bin/true']]);
        $spawn->setTransport($this->nullSpawner());
        $spawn->handle(
            Context::background(),
            $this->fakeSession(),
            function () use (&$nextCalled): void {
                $nextCalled = true;
            },
        );

        $this->assertFalse($nextCalled, 'Spawn is terminal — must NOT call $next');
    }

    public function testInProcessTransportInjectsItselfAtStackWalkTime(): void
    {
        // Verify injection by observing that Spawn becomes able to
        // call handle() without throwing a "no transport" error AFTER
        // the transport's run() walks the stack. The typed
        // TransportAware seam is what InProcessTransport invokes.
        //
        // We use a TransportAware probe middleware (NOT extending
        // the final Spawn class) to capture the injected instance.
        $observed = null;
        $probe = new class($observed) implements \SugarCraft\SshServer\Middleware, \SugarCraft\SshServer\TransportAware {
            public function __construct(private mixed &$captured) {}
            public function setTransport(ChildSpawner $t): void
            {
                $this->captured = $t;
            }
            public function handle(Context $ctx, Session $s, callable $next): void
            {
                // Don't invoke $next — keep the stack from walking past
                // the injection check.
            }
        };

        $transport = new InProcessTransport();
        $transport->run(Context::background(), $this->fakeSession(), [$probe]);

        $this->assertSame($transport, $observed, 'InProcessTransport must inject itself into setTransport-aware middleware');
    }

    public function testHostSshdTransportDoesNotInjectSpawnFailsAtHandle(): void
    {
        $session = $this->fakeSession();
        $spawn = new Spawn(fn () => ['cmd' => ['/bin/true']]);

        $this->expectException(\RuntimeException::class);
        (new HostSshdTransport())->run(Context::background(), $session, [$spawn]);
    }

    private function nullSpawner(): ChildSpawner
    {
        return new class implements ChildSpawner {
            public function runChild(Session $s, array $cmd, ?array $env = null): int
            {
                return 0;
            }

            public function signalChild(int $signal): void {}
        };
    }
}
