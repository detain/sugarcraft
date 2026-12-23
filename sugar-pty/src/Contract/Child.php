<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Contract;

/**
 * Handle to a child process spawned through a PTY.
 *
 * Exit watching is deliberately NOT declared here: it needs an event
 * loop and a SIGCHLD path, and the Windows ConPTY handle offers
 * neither. A consumer that must wait the exit on the loop types
 * against {@see ExitWatchable} (dated 2026-12-21, sugar-pty-032)
 * instead of probing for the method at call time.
 *
 * Provenance: the Rust antecedent is portable-pty's `Child` trait. The Go
 * side has no handle of this shape — creack/pty's `Start()` takes an
 * `*exec.Cmd` and returns the master `*os.File`, and the pid / wait /
 * signal legs live in os and os/exec, not in creack/pty.
 *
 * @see portable-pty.Child
 * @see creack/pty.Start()
 */
interface Child
{
    public const SIGTERM = 15;
    public const SIGKILL = 9;
    public const SIGINT = 2;

    /**
     * Kernel pid as `proc_open()` reported it at spawn.
     */
    public function pid(): int;

    /**
     * Non-blocking exit probe — the `waitpid(WNOHANG)` shape: ask the
     * kernel, never block.
     */
    public function exited(): bool;

    /**
     * Block until the child exits and return its exit code.
     *
     * @see portable-pty.Child.wait()
     */
    public function wait(): int;

    /**
     * Cached exit code, or null if the child is still running. Go answers
     * this from the status `wait()` returns; caching it is the port's own
     * shape.
     */
    public function exitCode(): ?int;

    /**
     * Send a signal to the child process.
     *
     * @param int $signal one of SIGTERM, SIGKILL, SIGINT
     * @see portable-pty.Child.try_kill()
     */
    public function kill(int $signal): void;
}
