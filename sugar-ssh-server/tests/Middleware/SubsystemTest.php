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

    public function testPassesThroughWhenNoHandlerRegistered(): void
    {
        $sub = new Subsystem();

        $nextCalled = false;
        $sub->handle(
            Context::background(),
            $this->session('subsystem unknown'),
            function () use (&$nextCalled): void {
                $nextCalled = true;
            },
        );

        $this->assertTrue($nextCalled);
    }

    public function testPassesThroughWhenCommandIsEmpty(): void
    {
        $stub = $this->recordingHandler();
        $sub = new Subsystem();
        $sub->register('sftp', $stub);

        $nextCalled = false;
        $sub->handle(
            Context::background(),
            $this->session(null),
            function () use (&$nextCalled): void {
                $nextCalled = true;
            },
        );

        $this->assertFalse($stub->called);
        $this->assertTrue($nextCalled);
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
