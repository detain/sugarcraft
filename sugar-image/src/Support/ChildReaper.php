<?php

declare(strict_types=1);

namespace SugarCraft\Image\Support;

use SugarCraft\Core\Util\Proc\BoundedShutdown;

/**
 * The one place sugar-image states how long it waits for a child to leave.
 *
 * This library spawns children in three files — the chafa CLI behind
 * {@see \SugarCraft\Image\Renderer\ChafaRenderer}, the `tmux` option
 * transaction behind {@see \SugarCraft\Image\TmuxPassthrough}, and the
 * `display-message` feature query behind {@see \SugarCraft\Image\Detect} — and
 * each of them grew its own TERM→grace-poll→KILL ladder: three copies of the
 * same four sentences, differing only in how long each rung waits. A copy is
 * where a rung drifts, which is the reason sugar-core hosts the sequence once
 * ({@see BoundedShutdown}) for the whole fleet. The rungs live there; only the
 * BUDGETS are named here.
 *
 * WHY THE BUDGETS ARE NOT FLATTENED. The three sites bound different waits, and
 * the fold keeps every value byte-equal to the constant it replaced: a chafa
 * that has already closed stdout may legitimately need seconds to leave the
 * process table, while a tmux toggle is a UI-blocking query whose whole read
 * budget is a fraction of a second. The per-site table:
 *
 *  - `ChafaRenderer::reap()` — natural-exit wait REAP_WAIT_MS (5000), TERM
 *    grace TERM_GRACE_MS (1000), then KILL and the reap; stderr tail
 *    STDERR_TAIL_BYTES (8192) read from the private file sink.
 *  - `ChafaRenderer::renderAsync()` — no hand ladder at all: the child runs
 *    through {@see \SugarCraft\Async\ChildRun}, which walks THIS ladder on
 *    loop timers under ASYNC_DEADLINE_SECONDS (30.0); its stderr arrives on a
 *    captured pipe and the last 512 bytes of it ride the failure message — a
 *    bare literal at the one reader, not a named budget.
 *  - `TmuxPassthrough::runTmux()` — read deadline EXEC_DEADLINE_SECONDS (1.0),
 *    then TERM grace TERM_GRACE_SECONDS (0.25), KILL, confirm 0.25, and the
 *    caller's own proc_close(); stderr is /dev/null, so there is no tail — the
 *    exit code is the whole answer.
 *  - `Detect::runTmuxFeatureQuery()` — read deadline
 *    TERMFEATURES_DEADLINE_MS (100), then TERM grace
 *    TERMFEATURES_TERM_GRACE_SECONDS (0.25), KILL, confirm 0.25, and the
 *    caller's own proc_close(); stderr /dev/null, no tail.
 *
 * WHAT THIS CLASS IS NOT. It never spawns and never reads. Each site keeps its
 * own descriptor spec and read loop, because the three shapes genuinely differ:
 * a FILE sink on fd 1 for a probe whose banner has to outlive the reap, and a
 * bounded `stream_select()` loop for the two tmux queries.
 * {@see \SugarCraft\Async\ChildRun} — the runner that already owns this ladder
 * for the async paths — pipes all three streams and cannot host a file-sink
 * spawn, so folding the *reap* onto the ladder ChildRun itself runs
 * ({@see BoundedShutdown::terminateBounded()}, ChildRun.php's kill rung) is the
 * shared half; folding the read loops onto `ChildRun::run()` would change what
 * each child sees, which is a behavior change, not a refactor.
 *
 * The fclose discipline sugar-image-003 records — a failed `proc_open()` can
 * leave already-created pipe handles behind, and every site sweeps
 * `$pipes ?? []` before it returns — stays at the spawn sites for the same
 * reason: this class is handed a process handle and never sees a pipe.
 *
 * Mirrors no upstream — SugarCraft doctrine, and a thin delegation to the
 * fleet's one ladder.
 */
final class ChildReaper
{
    /**
     * Status reported when the handle is already closed. A double teardown is
     * the normal shape of these paths (an explicit settle and a finally-leg
     * settle), and {@see BoundedShutdown} answers null for a consumed resource;
     * -1 is that class's own "died of a signal, or unknown" sentinel, so the
     * two never disagree about what "no status" means.
     */
    public const NO_STATUS = -1;

    /**
     * Confirmation budget after SIGKILL on the reap-ends-here path.
     *
     * 0.0 because the ladder this replaced sent 9 and went straight to
     * `proc_close()`, whose own wait is unbounded by construction: a poll
     * cannot rescue a child the kernel refuses to stop, it can only report the
     * failure sooner. Handing {@see BoundedShutdown} a grace window here would
     * ADD a budget the site never carried, which the no-new-timeouts rule
     * (E646-class) forbids; 0.0 asks twice and sleeps never.
     *
     * WHY THE ZERO IS LOAD-BEARING, NOT A MISSINGSLOT. A `proc_get_status()`
     * that has observed a signal death consumes the status, and the
     * `proc_close()` that follows then reports -1 instead of the signal number
     * (BoundedShutdown's own sentinel note, measured on PHP 8.3.6). The two
     * zero-budget polls sit back-to-back in the parent's own timeslice, so
     * neither can see a teardown that needs the child to be scheduled out: the
     * reap keeps reporting the raw signal number its harnesses pin
     * (ChafaRendererStderrTest's `exit code 9` leg). Give this rung a real
     * grace and that pin flips to -1 — the number changes, nothing else does,
     * and the fold's promise is that no observable value moved.
     */
    public const POST_KILL_POLL_SECONDS = 0.0;

    private function __construct()
    {
    }

    /**
     * Reap a child whose output this process has already finished reading.
     *
     * Wait up to $naturalWaitSeconds for the child to leave on its own —
     * signalling one that is merely slow to finish is how a slow encode becomes
     * a truncated one — and only then walk the shared ladder. Every path ends in
     * the reap, so no child or zombie outlives the call (child-lifetime law;
     * see tools/check-child-lifetimes.php).
     *
     * @param mixed $process            the value a proc_open() call returned
     * @param float $naturalWaitSeconds budget for a natural exit; no signal is sent during it
     * @param float $termGraceSeconds   budget SIGTERM gets before the ladder reaches for 9
     *
     * @return int the child's exit status, or {@see self::NO_STATUS} when the
     *             handle was already closed by another teardown leg
     */
    public static function reapBounded(mixed $process, float $naturalWaitSeconds, float $termGraceSeconds): int
    {
        // hasExited() polls WITHOUT signalling, which is the whole point of the
        // first phase: past stdout-EOF the only thing left to bound is the exit.
        BoundedShutdown::hasExited($process, $naturalWaitSeconds);

        return BoundedShutdown::terminateBounded($process, $termGraceSeconds, self::POST_KILL_POLL_SECONDS)
            ?? self::NO_STATUS;
    }

    /**
     * TERM, bounded grace poll, KILL, bounded poll — and STOP THERE: never reap.
     *
     * The variant for a caller that reads the exit status out of its own
     * `proc_close()` (both tmux query sites do), which would double-close on a
     * reaping ladder — a TypeError on the consumed resource.
     *
     * @param mixed $process      the value a proc_open() call returned
     * @param float $graceSeconds budget each rung gets: after TERM, and again
     *                            after KILL to confirm the escalation landed
     *
     * @return bool whether the child is gone by the end of the budgets
     */
    public static function escalateBounded(mixed $process, float $graceSeconds): bool
    {
        return BoundedShutdown::terminateAndAwaitExit($process, $graceSeconds, $graceSeconds);
    }
}
