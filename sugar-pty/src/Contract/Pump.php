<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Contract;

/**
 * Byte pump that forwards stdin ↔ master PTY with back-pressure,
 * EOF grace, and optional onIdle / onResize / child-exit callbacks.
 *
 * The {@see run()} loop fires {@see PumpOptions::$onIdle} on every
 * stream_select idle tick and {@see PumpOptions::$onResize} when a
 * real terminal-resize signal arrives via the consumer's
 * {@see SignalForwarder::attachSigwinch} callback. These two hooks
 * are independent — onIdle is for keepalive / polling / housekeeping;
 * onResize carries real (cols, rows) from the host TTY.
 *
 * Original work: no upstream library exports a pump type. creack/pty
 * leaves the stdin ↔ master copy loop to its consumer — the README recipe
 * wraps the `*os.File` its `Start()` returns — and portable-pty hands the
 * same job out as a reader/writer pair rather than driving it.
 *
 * @see creack/pty.Start()
 * @see portable-pty.MasterPty.try_clone_reader()
 */
interface Pump
{
    /**
     * Run the byte pump until pump conditions trigger: child exits,
     * STDOUT hits EPIPE, or STDIN reaches EOF and the child then stays
     * silent for the post-EOF grace window (output restarts it unless
     * {@see \SugarCraft\Pty\PumpOptions::$outputRestartsEofGrace} is off). Does
     * NOT block on {@see Child::wait()} when the child is still alive —
     * the caller is responsible for kill / PTY close / final wait() so
     * supervisors can enforce kill-on-STDIN-EOF policy without the pump
     * holding them hostage.
     *
     * CONTRACT: a loop built on run() carries no internal
     * deadline; callers MUST bound. Every condition above is
     * event-driven, so a live-but-silent child with an open, silent
     * STDIN spins forever — by design (an interactive PTY has no
     * legitimate total runtime). Bound from the outside: caller-side
     * kill via an idle hook trips the child-exit condition, and
     * implementations that take {@see \SugarCraft\Pty\PumpOptions}
     * additionally honour the opt-in $pumpDeadlineUs. In tests, the
     * process-level backstop is sugar-pty's HangWatchdog: a test built
     * on an unbounded pump can only hang, never fail.
     *
     * @param MasterPty  $master
     * @param resource  $stdinStream  PHP stream resource (e.g. STDIN)
     * @param resource  $stdoutStream PHP stream resource (e.g. STDOUT)
     * @param Child|null $child  null when no child to monitor (stdin→master only)
     * @return int  the child's exit code if it has already exited and the
     *              status was readable by the time the pump returns; 0 if
     *              there is no child to monitor (stdin→master only); -1
     *              when a child was supplied but its exit status is
     *              unknown — still running (caller must kill + wait()), or
     *              exited with the status already consumed by an external
     *              waitpid (Contract\Child::exitCode()'s null leg). The
     *              pump never promotes that unknown to a fabricated 0.
     */
    public function run(
        MasterPty $master,
        $stdinStream,
        $stdoutStream,
        ?Child $child = null,
    ): int;
}
