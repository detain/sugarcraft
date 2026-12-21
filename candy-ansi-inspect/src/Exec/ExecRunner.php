<?php

declare(strict_types=1);

namespace SugarCraft\AnsiInspect\Exec;

use SugarCraft\AnsiInspect\Inspector;
use SugarCraft\AnsiInspect\Lang;
use SugarCraft\AnsiInspect\StreamingInspector;
use SugarCraft\Pty\Contract\Child;

/**
 * Executes a command on a fresh pseudo-terminal and reports the raw bytes
 * it prints, segment by segment, as they dispatch.
 *
 * This is the thin CLI leg only: spawning, pumping and reaping are entirely
 * sugar-pty's job ({@see \SugarCraft\Pty\PtySystemFactory::new()} → `open()`
 * → `slave()->spawn()` → master `read()` with a finite timeout →
 * {@see \SugarCraft\Pty\Contract\Child::wait()}). The runner
 * never reimplements a PTY primitive — it reads the master the way the CLI
 * reads stdin and feeds the very same {@see StreamingInspector}, so
 * `-- cmd` output and piped output share one byte-fidelity implementation.
 *
 * Exit-code contract: the child's status is the tool's status once the
 * stream has been reported. A PTY that cannot be opened at all is a refusal
 * with exit 1 — the command never ran, so there is no child status to carry.
 * A child this runner terminated itself carries no status of its own either:
 * the run exits {@see self::EXIT_TIMEOUT} instead, and README's exec section
 * says so.
 *
 * The session factory is an injectable seam: {@see run()} calls it with the
 * command and expects back a `[session, child]` pair — objects exposing the
 * structural shapes `read(int, ?float): ?string`, `close(): void` and
 * `exited(): bool`, `wait(): int`, `kill(int): void`. Tests hand in fakes, so
 * the contract is pinned without requiring a real PTY on the runner.
 */
final class ExecRunner
{
    /** Per-poll read bound handed to the master (sugar-pty read taxonomy). */
    public const POLL_TIMEOUT_SEC = 0.05;

    /**
     * Wall-clock bound on one exec run: pump, drain and reap together.
     *
     * WHY THIS EXISTS (candy-ansi-inspect-006): sugar-pty's `wait()` carries no
     * internal deadline — its own contract says callers MUST bound — and the
     * pump had nothing else that could end it. A child that blocks on stdin
     * (`-- cat`, and this tool never writes the master) is quiet forever, so
     * `candy-ansi-inspect -- cat` spun until something outside the process
     * killed it. The ladder mirrors the doctrine this suite's own bounded-spawn
     * helper runs (tests/Support/SpawnBounded.php): deadline → SIGTERM →
     * bounded grace → SIGKILL → bounded grace → reap, on that helper's 30 s
     * ceiling for a real CLI invocation.
     */
    public const DEADLINE_SEC = 30.0;

    /** Time a terminated child gets to die politely before the signal escalates. */
    public const TERM_GRACE_SEC = 2.0;

    /** Exit status when no pseudo-terminal could be opened. */
    public const EXIT_UNAVAILABLE = 1;

    /**
     * Exit status when the deadline expired and this tool ended the child:
     * GNU `timeout(1)`'s code, so a scripter can tell "the run was cut short
     * here" from any status the command itself produced.
     */
    public const EXIT_TIMEOUT = 124;

    /** Reap-probe cadence — sugar-pty's own unbounded `wait()` loop granularity. */
    private const REAP_POLL_USEC = 10_000;

    /**
     * @param list<string>                      $cmd        command + args to run
     * @param callable(string): void            $emitLine  one report line per segment
     * @param (callable(list<string>): array{0: object, 1: object})|null $sessionFactory
     *        seam returning [pty-session, child]; defaults to a real sugar-pty pair
     * @param resource                        $errorStream refusal sink (STDERR by default)
     * @param bool                            $showOffsets prefix each report line with
     *        the segment's byte offset in the child's output stream
     * @param float                           $deadlineSec wall-clock override for
     *        {@see self::DEADLINE_SEC}, so the ladder is testable at second-scale
     *        instead of costing a suite the full deadline
     *
     * @throws \InvalidArgumentException if $cmd is empty or $deadlineSec is not a
     *         finite number of seconds above zero
     */
    public static function run(array $cmd, callable $emitLine, ?callable $sessionFactory = null, $errorStream = STDERR, bool $showOffsets = false, float $deadlineSec = self::DEADLINE_SEC): int
    {
        if ($cmd === []) {
            throw new \InvalidArgumentException('ExecRunner::run() requires a non-empty command');
        }
        // A zero or infinite deadline would put the spin back, so it is a
        // programming error rather than a way to disable the bound.
        if (!\is_finite($deadlineSec) || $deadlineSec <= 0.0) {
            throw new \InvalidArgumentException(
                'ExecRunner::run() requires a finite deadline greater than 0; got ' . \var_export($deadlineSec, true),
            );
        }
        $factory = $sessionFactory ?? self::sugarPtyFactory();

        try {
            [$session, $child] = $factory($cmd);
        } catch (\Throwable $e) {
            fwrite($errorStream, Lang::t('cli.pty_unavailable', [
                'reason' => Inspector::sanitizeLabelBytes($e->getMessage()),
            ]) . "\n");
            return self::EXIT_UNAVAILABLE;
        }

        $inspector = new StreamingInspector();
        $gotBytes = false;
        $printed = false;

        $consume = static function (string $chunk) use ($inspector, $emitLine, $showOffsets, &$gotBytes, &$printed): void {
            $gotBytes = true;
            foreach ($inspector->feed($chunk) as $segment) {
                $printed = true;
                $emitLine(Inspector::formatSegment($segment, $showOffsets));
            }
        };

        $deadlineAt = \microtime(true) + $deadlineSec;
        $timedOut = false;

        try {
            while (true) {
                if (\microtime(true) >= $deadlineAt) {
                    $timedOut = true; // the wall clock ends what the child will not
                    break;
                }
                $chunk = $session->read(8192, self::POLL_TIMEOUT_SEC);
                if ($chunk === null) {
                    // Quiet, not gone: only an exited child ends the session.
                    if ($child->exited()) {
                        break;
                    }
                    continue;
                }
                if ($chunk === '') {
                    break; // END-OF-FILE — every slave closed, so the child is done.
                }
                $consume($chunk);
            }
            // Bytes can sit in the master buffer between the last read and the
            // exit/EOF observation; drain once with a zero bound so nothing
            // the command printed goes unreported. A child flooding output
            // forever is cut by the same wall the pump is cut by.
            while (true) {
                if (\microtime(true) >= $deadlineAt) {
                    $timedOut = true;
                    break;
                }
                $chunk = $session->read(8192, 0.0);
                if ($chunk === null || $chunk === '') {
                    break;
                }
                $consume($chunk);
            }
            $status = $timedOut
                ? self::terminate($child)
                : self::awaitExit($child, $deadlineAt);
        } finally {
            $session->close();
            // The old finally closed the master and stopped, so a throw
            // escaping the pump left the child running with nobody holding its
            // handle — sugar-pty's default drop reaps only a child that
            // already exited. However this frame unwinds, the child does not
            // outlive run().
            self::reap($child);
        }

        foreach ($inspector->finish() as $segment) {
            $printed = true;
            $emitLine(Inspector::formatSegment($segment, $showOffsets));
        }
        if ($gotBytes && !$printed) {
            // Non-empty stream that dispatched nothing (a lone invalid byte —
            // README deviation 10): the slurp echoed one empty report line.
            $emitLine('');
        }

        return $status;
    }

    /**
     * The child's own status, waited for no longer than the wall deadline.
     *
     * `exited()` is the non-blocking probe, and sugar-pty guarantees `wait()`
     * returns without blocking once it says true, so the poll below IS the
     * bound: the unbounded `wait()` that used to end the pump is gone. Out of
     * time means the child never stopped on its own, and the ladder takes over.
     */
    private static function awaitExit(object $child, float $deadlineAt): int
    {
        while (true) {
            if ($child->exited()) {
                return $child->wait();
            }
            if (\microtime(true) >= $deadlineAt) {
                return self::terminate($child);
            }
            \usleep(self::REAP_POLL_USEC);
        }
    }

    /**
     * terminate → escalate → reap, for a child the deadline caught.
     *
     * Returns {@see self::EXIT_TIMEOUT} — the run's termination is this tool's
     * doing, so the child's signal death (128 + signo through `wait()`) would
     * read as if the command had chosen it. SIGKILL is the last rung because
     * SIGTERM is catchable: a child that traps it and stays is killed, exactly
     * as tests/Support/SpawnBounded.php escalates for the suite's own children.
     */
    private static function terminate(object $child): int
    {
        if ($child->exited()) {
            // It finished on its own before the ladder could reach it, so that
            // status is the command's and rides out unchanged.
            return $child->wait();
        }
        foreach ([Child::SIGTERM, Child::SIGKILL] as $signal) {
            try {
                $child->kill($signal);
            } catch (\Throwable) {
                // Nothing to escalate against; the bounded grace below still
                // ends this rung and the run never waits on the child.
            }
            $graceAt = \microtime(true) + self::TERM_GRACE_SEC;
            while (\microtime(true) < $graceAt) {
                if ($child->exited()) {
                    break 2; // dead: collect below
                }
                \usleep(self::REAP_POLL_USEC);
            }
        }
        // The termination is this tool's doing, so the code is the disclosed
        // one and not the signal death the child actually took. `wait()` is
        // non-blocking here and closes the process handle: a rung that caught
        // the exit still leaves nothing zombie behind it. An unkillable child
        // cannot exist, and this frame ends either way.
        if ($child->exited()) {
            $child->wait();
        }

        return self::EXIT_TIMEOUT;
    }

    /**
     * Leave no child behind, whatever path is leaving the pump.
     *
     * After a normal return this is only the reap `wait()` performs (the exit
     * code is cached, so it cannot block); after a throw it is the ladder.
     */
    private static function reap(object $child): void
    {
        if ($child->exited()) {
            // Non-blocking once exited() is true, and the only thing that
            // closes the process handle on a path that never asked for a code.
            $child->wait();

            return;
        }
        self::terminate($child);
    }

    /**
     * The real seam: a sugar-pty master + child, refused early (throws) when
     * this platform gives us no pseudo-terminal at all.
     *
     * @return callable(list<string>): array{0: object, 1: object}
     */
    private static function sugarPtyFactory(): callable
    {
        return static function (array $cmd): array {
            if (!class_exists(\SugarCraft\Pty\PtySystemFactory::class)) {
                throw new \RuntimeException('sugar-pty is not installed');
            }
            // PtySystemFactory picks the host backend (POSIX openpty, or
            // ConPTY on Windows); a hardwired PosixPtySystem cannot run there.
            $pair = \SugarCraft\Pty\PtySystemFactory::new()->open();
            try {
                $child = $pair->slave()->spawn($cmd);
            } catch (\Throwable $e) {
                $pair->master()->close();
                throw $e;
            }
            $master = $pair->master();
            // The session the loop above drives: read() + close() over the master.
            $session = new class ($master) {
                public function __construct(private readonly \SugarCraft\Pty\Contract\MasterPty $master)
                {
                }

                public function read(int $len = 8192, ?float $timeout = 0.05): ?string
                {
                    return $this->master->read($len, $timeout);
                }

                public function close(): void
                {
                    $this->master->close();
                }
            };

            return [$session, $child];
        };
    }
}
