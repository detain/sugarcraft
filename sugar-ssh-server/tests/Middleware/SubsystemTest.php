<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Tests\Middleware;

use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Middleware\Subsystem;
use SugarCraft\SshServer\Middleware\Subsystem\SubsystemHandler;
use SugarCraft\SshServer\Session;
use PHPUnit\Framework\TestCase;

final class SubsystemTest extends TestCase
{
    private function session(?string $command): Session
    {
        return new Session(
            user: 'alice', clientHost: '127.0.0.1', clientPort: 1,
            serverHost: '127.0.0.1', serverPort: 22, term: 'xterm',
            cols: 80, rows: 24, tty: null, command: $command,
            lang: 'C.UTF-8',
        );
    }

    /**
     * @return resource Native signatures cannot say it: `resource` is not a
     *                  PHP type, so the native form is `mixed` and this
     *                  docblock carries the shape (the lib's own law).
     */
    private function memoryStream(): mixed
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);

        return $stream;
    }

    /**
     * @param resource $stream
     */
    private function contents($stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    /**
     * Recording stand-in for the dispatch seam: flips `called` when the
     * middleware invokes it. Observing dispatch is a test concern, so the
     * fake lives in the suite rather than in src/.
     */
    private function recordingHandler(): SubsystemHandler
    {
        return new class implements SubsystemHandler {
            public bool $called = false;

            public function handle(Context $ctx, Session $session): void
            {
                $this->called = true;
            }
        };
    }

    public function testDispatchesToRegisteredHandlerOnSubsystemRequest(): void
    {
        $stub = $this->recordingHandler();
        $sub = new Subsystem();
        $sub->register('sftp', $stub);

        $nextCalled = false;
        $sub->handle(
            Context::background(),
            $this->session('subsystem sftp'),
            function () use (&$nextCalled): void {
                $nextCalled = true;
            },
        );

        $this->assertTrue($stub->called);
        $this->assertFalse($nextCalled);
    }

    public function testPassesThroughWhenNoSubsystemPrefix(): void
    {
        $stub = $this->recordingHandler();
        $sub = new Subsystem();
        $sub->register('sftp', $stub);

        $nextCalled = false;
        $sub->handle(
            Context::background(),
            $this->session('/bin/bash'),
            function () use (&$nextCalled): void {
                $nextCalled = true;
            },
        );

        $this->assertFalse($stub->called);
        $this->assertTrue($nextCalled);
    }

    public function testRefusesUnregisteredSubsystemByDefault(): void
    {
        $err = $this->memoryStream();
        $sub = new Subsystem($err);

        $nextCalled = false;
        $session = $this->session('subsystem sftp');
        $sub->handle(
            $ctx = Context::background(),
            $session,
            function () use (&$nextCalled): void {
                $nextCalled = true;
            },
        );

        $this->assertFalse($nextCalled, 'an unregistered name must stop the chain, not fall through to Spawn');
        $this->assertTrue($session->refused(), 'the refusal must reach the exit code (Server::EXIT_DENIED)');
        $out = $this->contents($err);
        $this->assertStringContainsString('sftp', $out);
        $this->assertStringContainsString('not registered', $out);
        $this->assertSame(1, substr_count($out, "\n"), 'the announcement is exactly one line');
    }

    public function testRefusesSubsystemRequestWithNoNameByDefault(): void
    {
        $err = $this->memoryStream();
        $sub = new Subsystem($err);

        $nextCalled = false;
        $session = $this->session('subsystem ');
        $sub->handle(
            Context::background(),
            $session,
            function () use (&$nextCalled): void {
                $nextCalled = true;
            },
        );

        $this->assertFalse($nextCalled);
        $this->assertTrue($session->refused());
    }

    public function testPassThroughOptInKeepsTheOldFallThrough(): void
    {
        $err = $this->memoryStream();
        $sub = new Subsystem($err, true);

        $nextCalled = false;
        $session = $this->session('subsystem sftp');
        $sub->handle(
            Context::background(),
            $session,
            function () use (&$nextCalled): void {
                $nextCalled = true;
            },
        );

        $this->assertTrue($nextCalled, 'passThrough: true is the explicit opt-in back to the old shape');
        $this->assertFalse($session->refused());
        $this->assertSame('', $this->contents($err), 'an opted-in fall-through announces nothing');
    }

    public function testWithPassThroughReturnsNewInstanceCarryingHandlers(): void
    {
        $stub = $this->recordingHandler();
        $sub = new Subsystem();
        $sub->register('sftp', $stub);

        $copy = $sub->withPassThrough();

        $this->assertNotSame($sub, $copy, 'with* must not mutate $this');
        $this->assertFalse($sub->passThrough());
        $this->assertTrue($copy->passThrough());

        $copy->handle(
            Context::background(),
            $this->session('subsystem sftp'),
            function (): void {
                $this->fail('registered handlers still dispatch on the copy');
            },
        );
        $this->assertTrue($stub->called, 'the copy carries the registrations made on the original');
    }

    public function testWithPassThroughLeavesTheOriginalRefusing(): void
    {
        $sub = new Subsystem($this->memoryStream());
        $copy = $sub->withPassThrough();

        $nextCalled = false;
        $session = $this->session('subsystem nope');
        $sub->handle(
            Context::background(),
            $session,
            function () use (&$nextCalled): void {
                $nextCalled = true;
            },
        );

        $this->assertFalse($nextCalled, 'the original keeps the refusing default');
        $this->assertTrue($session->refused());

        $copyNextCalled = false;
        $copySession = $this->session('subsystem nope');
        $copy->handle(
            Context::background(),
            $copySession,
            function () use (&$copyNextCalled): void {
                $copyNextCalled = true;
            },
        );
        $this->assertTrue($copyNextCalled);
        $this->assertFalse($copySession->refused());
    }

    public function testRefusalAnnouncementSanitisesThePeerAssertedName(): void
    {
        $err = $this->memoryStream();
        $sub = new Subsystem($err);

        // The name is whatever the peer asserted: an ANSI CSI opener and a
        // vertical tab ride in it. Under ForceCommand this stream is the
        // peer's own extended-data channel, so nothing below a printable
        // line may come back out of it.
        $sub->handle(
            Context::background(),
            $this->session("subsystem \x1b[31mri\x0bge"),
            function (): void {},
        );

        $out = $this->contents($err);
        $this->assertStringNotContainsString("\x1b", $out);
        $this->assertStringNotContainsString("\x0b", $out);
        $this->assertStringContainsString('ri', $out);
        $this->assertSame(1, substr_count($out, "\n"), 'a name cannot add lines to the refusal');
    }

    public function testRefusalBoundsTheEchoedName(): void
    {
        $err = $this->memoryStream();
        $sub = new Subsystem($err);

        $sub->handle(
            Context::background(),
            $this->session('subsystem ' . str_repeat('a', 300)),
            function (): void {},
        );

        $out = $this->contents($err);
        $this->assertStringContainsString("\u{2026}", $out, 'an over-long name arrives truncated with an ellipsis');
        $this->assertLessThan(400, strlen($out), 'the echo is bounded to MAX_ECHOED_BYTES plus the fixed sentence');
    }

    public function testHasReturnsTrueWhenHandlerRegistered(): void
    {
        $sub = new Subsystem();
        $sub->register('sftp', $this->recordingHandler());

        $this->assertTrue($sub->has('sftp'));
        $this->assertFalse($sub->has('unknown'));
    }

    public function testDispatchesWithTrailingSpace(): void
    {
        $stub = $this->recordingHandler();
        $sub = new Subsystem();
        $sub->register('sftp', $stub);

        $nextCalled = false;
        $sub->handle(
            Context::background(),
            $this->session('subsystem sftp '),
            function () use (&$nextCalled): void {
                $nextCalled = true;
            },
        );

        $this->assertTrue($stub->called);
        $this->assertFalse($nextCalled);
    }

    public function testDispatchesWithArgs(): void
    {
        $stub = $this->recordingHandler();
        $sub = new Subsystem();
        $sub->register('sftp', $stub);

        $nextCalled = false;
        $sub->handle(
            Context::background(),
            $this->session('subsystem sftp -v'),
            function () use (&$nextCalled): void {
                $nextCalled = true;
            },
        );

        $this->assertTrue($stub->called);
        $this->assertFalse($nextCalled);
    }

    public function testMultipleHandlers(): void
    {
        $stub1 = $this->recordingHandler();
        $stub2 = $this->recordingHandler();

        $sub = new Subsystem();
        $sub->register('sftp', $stub1);
        $sub->register('whatever', $stub2);

        $sub->handle(
            Context::background(),
            $this->session('subsystem whatever'),
            function (): void {},
        );

        $this->assertFalse($stub1->called);
        $this->assertTrue($stub2->called);
    }
}
