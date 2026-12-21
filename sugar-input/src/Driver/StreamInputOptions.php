<?php

declare(strict_types=1);

namespace SugarCraft\Input\Driver;

/**
 * Platform-leg seams for {@see StreamInputDriver}, passed as one optional carrier.
 *
 * The driver's Windows legs (console records vs. pipe reads) sit behind a
 * `PHP_OS_FAMILY` gate, so without a seam no host outside Windows ever
 * executes them — sugar-input-022's untested surface. Each field replaces one
 * leg with a fake; a null field means "use the real sugar-core class", so
 * production construction passes no carrier at all and behaves exactly as it
 * did before the seams existed.
 *
 * The carrier is why sugar-input-027 asked for it: with the seams in named
 * fields of one object, a future leg is a new field, never a breaking
 * positional insert into the driver's public constructor. Fields are only ever
 * passed by name (`new StreamInputOptions(onWindows: …)`), which keeps the
 * positional surface of the driver it configures.
 *
 * @internal Test seam, not public API — PHP cannot seal a constructor
 *      parameter, so the boundary is stated here and in the README.
 *
 * @see StreamInputDriver
 */
final class StreamInputOptions
{
    /**
     * @param (callable(): (null|(callable(): string)))|null $consoleProvider
     *        Builds the Windows console leg for a stdin stream — a closure
     *        returning the pending keystroke bytes — or answers null when the
     *        handle is not a console, which hands the read to the pipe leg.
     *        Production default: sugar-core's `WindowsConsoleInput::forStdin()`
     *        read through its `read()`.
     * @param (callable(mixed, int): (string|false))|null $pipeReader
     *        Drains what a Windows pipe or file already holds, at most the
     *        given byte count. Production default: sugar-core's
     *        `WindowsPipes::readAvailable()`.
     * @param (callable(): bool)|null $onWindows
     *        The gate both legs sit behind. Production default:
     *        `PHP_OS_FAMILY === 'Windows'`.
     */
    public readonly ?\Closure $consoleProvider;
    public readonly ?\Closure $pipeReader;
    public readonly ?\Closure $onWindows;

    public function __construct(
        ?callable $consoleProvider = null,
        ?callable $pipeReader = null,
        ?callable $onWindows = null,
    ) {
        // Stored as closures: `callable` is not a legal property type, and the
        // driver reads these unconditionally once resolved.
        $this->consoleProvider = $consoleProvider === null ? null : \Closure::fromCallable($consoleProvider);
        $this->pipeReader = $pipeReader === null ? null : \Closure::fromCallable($pipeReader);
        $this->onWindows = $onWindows === null ? null : \Closure::fromCallable($onWindows);
    }
}
