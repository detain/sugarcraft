<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

/**
 * Kills a running child's process tree if the code waiting on it goes away.
 *
 * WHY A DESTRUCTOR AND NOT A `finally`. A command spawned through
 * {@see ProcessContainment::spawnSpec()} leads its own session, so nothing the
 * terminal or the kernel does to this process reaches it. A wait that ends by
 * `exit()` (the workflow engine's SIGINT/SIGTERM handler) runs no `finally`
 * block, and a wait parked in a Fiber nobody resumes again simply disappears;
 * both destroy the objects the wait held, so the kill hangs off one of them.
 *
 * Held by the process that spawned the child only: a fork inherits a copy of
 * the guard, and its shutdown must not kill the parent's command.
 */
final class SpawnedTreeGuard
{
    /** Seconds the tree gets between signal 15 and signal 9. */
    private const TERM_GRACE_SECONDS = 0.5;

    private int $pid = 0;

    private int $ownerPid = 0;

    /** Watch $pid until {@see release()}. */
    public function hold(int $pid): void
    {
        $this->pid = $pid;
        $this->ownerPid = (int) getmypid();
    }

    /** The child is gone, or deliberately left alone: nothing to kill any more. */
    public function release(): void
    {
        $this->pid = 0;
    }

    /** Whether a child was spawned and is still this guard's to kill. */
    public function held(): bool
    {
        return $this->pid > 0;
    }

    public function __destruct()
    {
        if ($this->pid > 0 && $this->ownerPid === (int) getmypid()) {
            ProcessContainment::killTree($this->pid, self::TERM_GRACE_SECONDS);
        }
    }
}
