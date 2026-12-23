<?php

declare(strict_types=1);

namespace SugarCraft\Input\Driver;

/**
 * Platform seams for {@see SignalResizeDriver}, passed as one optional carrier.
 *
 * The driver answers four environment questions: how to run a command, how to
 * ask the kernel for the terminal size, whether ext-pcntl is loaded, and
 * whether the host is Windows. Each field replaces one answer with a fake, so
 * an arm that only ever runs on some other host is executable on this one —
 * sugar-input-043's degraded no-pcntl path and sugar-input-022's untested
 * Windows `2>NUL` redirect spelling. A null field means "use the real thing",
 * so production construction passes no carrier at all.
 *
 * The carrier answers sugar-input-027's complaint directly: the seams used to
 * be the driver's whole positional constructor surface, so a third one was a
 * breaking insert and callers could not tell API from plumbing. Named fields of
 * one object end both problems; a future seam is a new field.
 *
 * @internal Test seam, not public API — PHP cannot seal a constructor
 *      parameter, so the boundary is stated here and in the README.
 *
 * @see SignalResizeDriver
 */
final class SignalResizeOptions
{
    /**
     * @param (callable(string): (string|null|false))|null $commandRunner
     *        Executes one built command. Production default: `shell_exec()`.
     * @param (callable(): array{cols: int, rows: int})|null $ttyProbe
     *        First-arm probe of the kernel terminal size. Production default:
     *        sugar-core's `Tty` over STDOUT.
     * @param (callable(): bool)|null $hasSignals
     *        Whether this host carries `pcntl_signal()`. The seam exists to run
     *        the DEGRADED arm (arm()/disarm() false, read() null, nothing
     *        probed) on a host that does have pcntl — it is not a license to
     *        claim availability the host lacks, since a true answer still
     *        reaches the real `pcntl_signal()` calls. Production default:
     *        `function_exists('pcntl_signal')`.
     * @param (callable(): bool)|null $onWindows
     *        Chooses the stderr redirect spelling of the `tput` command
     *        (`2>NUL` vs `2>/dev/null`). Production default:
     *        `PHP_OS_FAMILY === 'Windows'`.
     */
    public readonly ?\Closure $commandRunner;
    public readonly ?\Closure $ttyProbe;
    public readonly ?\Closure $hasSignals;
    public readonly ?\Closure $onWindows;

    public function __construct(
        ?callable $commandRunner = null,
        ?callable $ttyProbe = null,
        ?callable $hasSignals = null,
        ?callable $onWindows = null,
    ) {
        // Stored as closures: `callable` is not a legal property type, and the
        // driver reads these unconditionally once resolved.
        $this->commandRunner = $commandRunner === null ? null : \Closure::fromCallable($commandRunner);
        $this->ttyProbe = $ttyProbe === null ? null : \Closure::fromCallable($ttyProbe);
        $this->hasSignals = $hasSignals === null ? null : \Closure::fromCallable($hasSignals);
        $this->onWindows = $onWindows === null ? null : \Closure::fromCallable($onWindows);
    }
}
