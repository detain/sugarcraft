<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Middleware\Subsystem;

use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Session;

/**
 * MINIMAL WIRING EXAMPLE — demo dispatch only, not a SFTP server.
 *
 * Stub demonstrating {@see SubsystemHandler} wiring for the SFTP
 * subsystem.
 *
 * This is NOT a real SFTP implementation — it shows how a handler is
 * registered and invoked, and its {@see wasCalled()} accessor exists
 * purely so {@see \SugarCraft\SshServer\Tests\Middleware\SubsystemTest} can
 * observe dispatch. The production SFTP handler is {@see Sftp}, which
 * speaks the protocol over the session's stdin/stdout; for any other
 * subsystem, implement SubsystemHandler yourself — this class is not
 * a base class to extend.
 *
 * Wiring example:
 * ```php
 * $subsystem = new Subsystem();
 * $subsystem->register('sftp', new SftpStub());
 *
 * Server::new()
 *     ->use($subsystem)
 *     ->use(new Spawn(fn (Session $s) => ['cmd' => ['/bin/bash', '-l']]))
 *     ->serve();
 * ```
 *
 * When a client sends `subsystem sftp`, the Subsystem middleware
 * extracts "sftp", finds this handler, and calls its `handle()`.
 */
final class SftpStub implements SubsystemHandler
{
    private bool $called = false;

    public function handle(Context $ctx, Session $session): void
    {
        $this->called = true;
    }

    /**
     * Test-only visibility accessor: exists only so the suite can observe invocation.
     *
     * @internal Production callers must not wire against a quarantined stub.
     * Delete it when a real subsystem lands, per the class's QUARANTINED note.
     */
    public function wasCalled(): bool
    {
        return $this->called;
    }
}
