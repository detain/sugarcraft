<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Contract;

use React\EventLoop\LoopInterface;

/**
 * A child handle whose exit can be awaited on an event loop, without
 * polling.
 *
 * {@see Child} deliberately stops short of this: exit watching needs a
 * loop and a SIGCHLD path, and not every handle offers one — the Windows
 * ConPTY child has neither, so a consumer that can only poll stays on
 * {@see Child::exited()} / {@see Child::wait()}, and a consumer that
 * waits the exit on the loop requires THIS contract instead of hoping a
 * `method_exists()` probe finds the method at call time.
 * {@see \SugarCraft\Pty\Posix\PosixChild} implements both.
 *
 * Split out of the runtime gate {@see \SugarCraft\Pty\Expect::expectAsync()}
 * used to carry (dated 2026-12-21, sugar-pty-032): the requirement to
 * offer `onExit()` is now part of the type system, and a handle that
 * lacks it is a compile-level refusal rather than a late
 * \InvalidArgumentException.
 *
 * Mirrors the blocking `wait()` of portable-pty's `Child` trait with the
 * block replaced by a callback: Go parks a goroutine, here the loop holds
 * a callback.
 */
interface ExitWatchable
{
    /**
     * Default probe cadence, in seconds, of the fallback poll
     * {@see self::onExit()} runs where SIGCHLD cannot be delivered.
     * {@see \SugarCraft\Pty\Posix\ChildPollTrait} builds its own default
     * from this value, so the contract and the canonical implementation
     * cannot drift.
     */
    public const DEFAULT_FALLBACK_POLL_SECONDS = 0.015;

    /**
     * Run $fn once, on $loop, with the exit code when the child exits.
     *
     * The full delivery semantics — exactly once, the SIGCHLD path, the
     * fallback poll and its displacement re-check — are specified on the
     * canonical implementation,
     * {@see \SugarCraft\Pty\Posix\ChildPollTrait::onExit()}.
     *
     * @param callable(int):void $fn              receives the exit code
     * @param float              $fallbackPollSec probe cadence in seconds
     * @param bool               $fallbackPoll    false arms no periodic probe
     * @return \Closure():void detaches $fn if it has not run yet; a no-op once it has
     */
    public function onExit(
        LoopInterface $loop,
        callable $fn,
        float $fallbackPollSec = self::DEFAULT_FALLBACK_POLL_SECONDS,
        bool $fallbackPoll = true,
    ): \Closure;
}
