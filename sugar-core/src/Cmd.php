<?php

declare(strict_types=1);

namespace SugarCraft\Core;

use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\Cmd\WorkerCmd;
use SugarCraft\Core\Msg\InterruptMsg;
use SugarCraft\Core\Msg\QuitMsg;
use SugarCraft\Core\Msg\SuspendMsg;
use SugarCraft\Core\Util\Ansi;

/**
 * Helper Cmd factories. A Cmd is `Closure(): ?Msg` — an asynchronously
 * executed piece of work whose returned Msg (if any) is fed back into
 * the program loop.
 */
final class Cmd
{
    /** @var \WeakMap<\Closure, string>|null names given by {@see labelled()} */
    private static ?\WeakMap $labels = null;

    /**
     * Name $cmd in {@see Program::lastBlockingWork()}, and hand it back.
     *
     * A Cmd is otherwise named after the class whose code built it. For a
     * decorator that is the decorator's own class, which hides whose work it
     * runs; `Cmd::labelled(Cmd::labelOf($inner), $wrapper)` keeps the name.
     */
    public static function labelled(string $label, \Closure $cmd): \Closure
    {
        self::$labels ??= new \WeakMap();
        self::$labels[$cmd] = $label;

        return $cmd;
    }

    /**
     * What $cmd is called: the name {@see labelled()} gave it, else the short
     * name of the class whose code built it, else empty.
     */
    public static function labelOf(\Closure $cmd): string
    {
        $label = self::$labels[$cmd] ?? null;
        if ($label !== null) {
            return $label;
        }
        $scope = (new \ReflectionFunction($cmd))->getClosureScopeClass()?->getName() ?? '';
        $at = strrpos($scope, '\\');

        return $at === false ? $scope : substr($scope, $at + 1);
    }

    /** Quit the program when executed. */
    public static function quit(): \Closure
    {
        return static fn (): Msg => new QuitMsg();
    }

    /**
     * Suspend the program (Ctrl-Z / SIGTSTP semantics). Tears down
     * the terminal, re-raises SIGTSTP on the process group, and on
     * SIGCONT restores the terminal and dispatches a `ResumeMsg`.
     * Mirrors charmbracelet/bubbletea.Suspend.
     */
    public static function suspend(): \Closure
    {
        return static fn (): Msg => new SuspendMsg();
    }

    /**
     * Stop the loop with the same teardown path Ctrl-C triggers. The
     * exit channel does not distinguish this from a graceful `quit()` —
     * `Program::stopSignal()` answers only OS signals, so a cooperative
     * stop still exits 0; the delivered difference is the cassette
     * quit-marker QuitMsg writes and this path does not.
     * Mirrors `tea.Interrupt`.
     */
    public static function interrupt(): \Closure
    {
        return static fn (): Msg => new InterruptMsg();
    }

    /**
     * Combine several Cmds into one. The runtime explodes the batch into
     * independent dispatches: every member is queued up front and runs
     * synchronously, in the order given, back-to-back on the next tick —
     * no parallel execution. Ordering is already guaranteed (the
     * future-tick queue is FIFO); what {@see sequence()} adds is a yield
     * between steps — it spreads one member per loop tick so each Cmd's
     * Msg reaches `update()` before the next Cmd starts, where a batch
     * fires all members inside the same tick.
     * `null` entries are silently dropped so callers can write
     * `Cmd::batch($maybeCmd, $other)`.
     *
     * sugar-core-020: a {@see TickHandle} (the return of
     * {@see cancellableTick()}) is a legal member — batch takes it and
     * issues its `cmd()`, so a cancellable tick composes like any other
     * Cmd without the caller unwrapping it at every door.
     *
     * sugar-core-036: the BatchMsg arm of
     * {@see \SugarCraft\Core\Program::dispatch()} foreaches the members
     * through scheduleCmd(); the old prose claimed they ran in parallel.
     */
    public static function batch(\Closure|TickHandle|null ...$cmds): \Closure
    {
        /** @var list<\Closure> $filtered */
        $filtered = [];
        foreach ($cmds as $cmd) {
            if ($cmd === null) {
                continue;
            }
            $filtered[] = $cmd instanceof TickHandle ? $cmd->cmd() : $cmd;
        }
        return static function () use ($filtered): Msg {
            // The Program inspects this sentinel and explodes it into
            // separate dispatches — see the BatchMsg arm of
            // {@see \SugarCraft\Core\Program::dispatch()} and
            // {@see \SugarCraft\Core\Program::scheduleCmd()}.
            return new BatchMsg($filtered);
        };
    }

    /**
     * Run Cmds strictly in order, one per loop tick: each returned Msg
     * is dispatched (and processed by the model's `update()`) before the
     * next Cmd starts, but the sequence does NOT complete inside this
     * call — later steps land on later ticks. The ordering promise is
     * SYNC-ONLY: a Cmd that resolves asynchronously ({@see promise()})
     * hands back an {@see AsyncCmd} sentinel, and the sequence holds for
     * the sentinel's dispatch — which only arms the promise — not for
     * the Msg it eventually resolves to.
     * Use this when ordering matters — a `setForegroundColor()` should
     * land before the colour-dependent render that follows it.
     *
     * sugar-core-041: a pending promise's resolved Msg can land after
     * later sequence elements have already run.
     *
     * Mirrors charmbracelet/bubbletea.Sequence.
     */
    public static function sequence(?\Closure ...$cmds): \Closure
    {
        /** @var list<\Closure> $filtered */
        $filtered = array_values(array_filter($cmds, static fn ($c) => $c !== null));
        return static fn (): Msg => new SequenceMsg($filtered);
    }

    /**
     * Wall-clock-aligned periodic tick — shared per interval. Every
     * `every($d, ...)` consumer with the same period rides ONE periodic
     * timer chain aligned to wall-clock multiples of `$d` seconds,
     * fanned out to each registered producer; re-registering the same
     * produce closure keeps its existing seat (no stacking). A producer
     * that returns `null` steps down — its deliveries stop and the timer
     * tears itself down when the last consumer leaves. This synchronised
     * cadence is the shipped contract.
     *
     * Mirrors charmbracelet/bubbletea.Every.
     *
     * @param \Closure(\DateTimeImmutable): ?Msg $produce
     */
    public static function every(float $seconds, \Closure $produce): \Closure
    {
        return static function () use ($seconds, $produce): Msg {
            return new EveryRequest(max(1e-3, $seconds), $produce);
        };
    }

    /**
     * Wrap a raw Msg in a Cmd so it can be returned from update() chains
     * that need to inject a synchronous follow-up event.
     */
    public static function send(Msg $msg): \Closure
    {
        return static fn (): Msg => $msg;
    }

    /**
     * Schedule $produce to run after $seconds elapses on the loop. Whatever
     * Msg it returns is dispatched into update(); return null to skip the
     * dispatch.
     *
     * @param \Closure():?Msg $produce
     */
    public static function tick(float $seconds, \Closure $produce): \Closure
    {
        return static fn (): Msg => new TickRequest($seconds, $produce);
    }

    /**
     * Like {@see tick()}, but returns a {@see TickHandle} the model keeps so
     * it can cancel the tick before it fires. Issue the Cmd with
     * `$handle->cmd()`; call `$handle->cancel()` to drop the pending
     * dispatch (including one not yet armed on the loop).
     *
     * @param \Closure():?Msg $produce
     */
    public static function cancellableTick(float $seconds, \Closure $produce): TickHandle
    {
        return new TickHandle($seconds, $produce);
    }

    /**
     * Ask the Program for the current terminal size. The Program resolves it
     * when the Cmd runs and dispatches a {@see \SugarCraft\Core\Msg\WindowSizeMsg}
     * built from the live size, honouring ProgramOptions::$windowSize when set.
     * Use it to re-sync a model after it was built without a size.
     */
    public static function windowSize(): \Closure
    {
        return static fn (): Msg => new WindowSizeRequest();
    }

    /**
     * Wrap an async operation in a Cmd. The $factory should return a
     * React\Promise\PromiseInterface<?Msg>. The promise's resolved Msg (if any) will
     * be dispatched to update(). Rejected promises dispatch ExceptionMsg.
     *
     * Pass `$timeoutSeconds` to bound the wait. A promise still pending after
     * that many seconds is rejected with a timeout error, which dispatches
     * ExceptionMsg like any other rejection. The timer runs on the Program's
     * loop, and a promise that settles first is never rejected late.
     *
     * @param \Closure(): \React\Promise\PromiseInterface<?Msg> $factory
     * @param float|null $timeoutSeconds null (default) waits without a bound
     * @return \Closure(): AsyncCmd
     */
    public static function promise(\Closure $factory, ?float $timeoutSeconds = null): \Closure
    {
        // Validated here, not at dispatch: a zero or negative bound would
        // reject real pending work on the next loop turn, so the mistake must
        // surface at the call site that computed it.
        if ($timeoutSeconds !== null && (!is_finite($timeoutSeconds) || $timeoutSeconds <= 0.0)) {
            throw new \InvalidArgumentException(Lang::t('cmd.promise_timeout_positive', [
                'seconds' => (string) $timeoutSeconds,
            ]));
        }
        return static fn (): AsyncCmd => new AsyncCmd($factory(), $timeoutSeconds);
    }

    /**
     * Offload a CPU-bound task to a {@see WorkerPool} subprocess — the
     * Cmd.php side door to {@see WorkerCmd::run()}, so the worker path is
     * discoverable from the factory class every other Cmd comes from.
     *
     * sugar-core-018: `$task` must be a serializable callable — a Closure
     * rejects the promise, a string throws a named InvalidArgumentException
     * at the pool door. The result arrives as a
     * {@see \SugarCraft\Core\Msg\WorkerResultMsg}; every failure path
     * arrives as ExceptionMsg (WorkerCmd's sc-33 one-channel verdict).
     *
     * @param callable|string $task
     * @return \Closure(): AsyncCmd
     */
    public static function worker(WorkerPool $pool, callable|string $task): \Closure
    {
        return WorkerCmd::run($pool, $task);
    }

    /**
     * Write raw escape-sequence bytes to the Program's output stream.
     * The renderer's diff state is *not* invalidated, so callers should
     * use this for cursor-area-neutral effects (window title, OSC
     * inline images, etc.) and call {@see Program::forceRepaint()}
     * themselves if they intentionally clobber the painted region.
     * (An earlier version named Renderer::reset(), which no public path
     * reaches; forceRepaint() is the reachable seam.)
     *
     * Mirrors charmbracelet/bubbletea.Raw.
     */
    public static function raw(string $bytes): \Closure
    {
        return static fn (): Msg => new RawMsg($bytes);
    }

    /**
     * Print a line above the Program's region. Convenient for non-
     * alt-screen "inline" programs that want to log progress without
     * disturbing their rendered view. Mirrors `tea.Println`.
     */
    public static function println(string $text): \Closure
    {
        return static fn (): Msg => new PrintMsg($text);
    }

    /**
     * `printf`-style companion to {@see println()} — formats `$fmt`
     * with `$args` and prints the result above the program region.
     * Mirrors `tea.Printf`.
     */
    public static function printf(string $fmt, mixed ...$args): \Closure
    {
        $text = sprintf($fmt, ...$args);
        return static fn (): Msg => new PrintMsg($text);
    }

    /**
     * Run an external command with the TTY released, then resume the
     * program. The runtime tears down raw mode + alt screen + cursor
     * hide before launching the child, and restores them once it
     * exits. The result is dispatched to the model as
     * {@see \SugarCraft\Core\Msg\ExecMsg}.
     *
     * `$command` may be a string (executed via the shell) or an argv
     * list (no shell, safer when arguments come from user input).
     * `$captureOutput=true` collects stdout / stderr; pass `false`
     * (default) to inherit the parent TTY so the user can interact
     * with `vi`, `less`, etc.
     *
     * `$onComplete` (optional) receives `(int $exit, string $out,
     * string $err, ?\Throwable $error)` and may return a Msg to
     * dispatch in place of (or after) the default ExecMsg.
     *
     * @param string|list<string> $command
     * @param ?\Closure(int, string, string, ?\Throwable): ?Msg $onComplete
     */
    public static function exec(
        string|array $command,
        bool $captureOutput = false,
        ?\Closure $onComplete = null,
    ): \Closure {
        // sugar-core-010: BC delegator — the union arm still decides
        // shell-vs-argv, but the named factories below are the preferred
        // doors because they record the provenance on the request.
        return is_array($command)
            ? self::execArgv($command, $captureOutput, $onComplete)
            : self::execShell($command, $captureOutput, $onComplete);
    }

    /**
     * Run an argv list with the TTY released — the shell-free arm of
     * {@see exec()}. `proc_open()` receives the list directly, so no
     * metacharacter in any argument is ever interpreted: this is the arm
     * for anything carrying a token from outside (user input, paths,
     * search terms). Mirrors the list half of `tea.ExecCommand`.
     *
     * @param list<string>        $argv
     * @param ?\Closure(int, string, string, ?\Throwable): ?Msg $onComplete
     */
    public static function execArgv(
        array $argv,
        bool $captureOutput = false,
        ?\Closure $onComplete = null,
    ): \Closure {
        return static fn (): Msg => new ExecRequest($argv, $captureOutput, $onComplete, ExecRequest::TRUST_ARGV);
    }

    /**
     * Run a command LINE through the shell (`/bin/sh -c` on POSIX) — the
     * string half of {@see exec()}, named so the trust decision is made
     * at the call site. Only program-authored lines belong here: a shell
     * line assembled from untrusted text is an injection by design.
     *
     * @param ?\Closure(int, string, string, ?\Throwable): ?Msg $onComplete
     */
    public static function execShell(
        string $commandLine,
        bool $captureOutput = false,
        ?\Closure $onComplete = null,
    ): \Closure {
        return static fn (): Msg => new ExecRequest($commandLine, $captureOutput, $onComplete, ExecRequest::TRUST_SHELL);
    }

    /**
     * Ask the terminal where the cursor currently is. The reply will
     * be parsed by the input reader and dispatched as a
     * {@see \SugarCraft\Core\Msg\CursorPositionMsg}. Mirrors
     * `tea.RequestCursorPosition`.
     */
    public static function requestCursorPosition(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::requestCursorPosition());
    }

    /**
     * Ask the terminal for its current default foreground colour. The
     * reply (OSC 10) becomes a {@see \SugarCraft\Core\Msg\ForegroundColorMsg}.
     */
    public static function requestForegroundColor(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::requestForegroundColor());
    }

    /**
     * Ask the terminal for its current default background colour. The
     * reply (OSC 11) becomes a {@see \SugarCraft\Core\Msg\BackgroundColorMsg}.
     * Pair with {@see \SugarCraft\Core\Msg\BackgroundColorMsg::isDark()}
     * to pick a contrasting theme.
     */
    public static function requestBackgroundColor(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::requestBackgroundColor());
    }

    /**
     * Ask the terminal for its current cursor colour. The reply
     * (OSC 12) becomes a {@see \SugarCraft\Core\Msg\CursorColorMsg}.
     */
    public static function requestCursorColor(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::requestCursorColor());
    }

    /**
     * Ask the terminal to identify itself (XTVERSION). The DCS reply
     * becomes a {@see \SugarCraft\Core\Msg\TerminalVersionMsg} carrying
     * the human-readable terminal-name + version string.
     */
    public static function requestTerminalVersion(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::requestTerminalVersion());
    }

    /**
     * Ask the terminal whether a given mode is currently set (DECRQM).
     * The reply becomes a {@see \SugarCraft\Core\Msg\ModeReportMsg}.
     * Pass `private: true` (default) for DEC private modes, false for
     * ANSI modes.
     */
    public static function requestMode(int $mode, bool $private = true): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::requestMode($mode, $private));
    }

    /**
     * Copy `$text` to the terminal's clipboard via OSC 52. Default
     * selection is the system clipboard (`c`); pass `p` for X11
     * primary or `s` for secondary.
     */
    public static function setClipboard(string $text, string $selection = 'c'): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::setClipboard($text, $selection));
    }

    /**
     * Ask the terminal for the contents of the named selection. The
     * reply (OSC 52) becomes a {@see \SugarCraft\Core\Msg\ClipboardMsg}
     * with the decoded text.
     */
    public static function readClipboard(string $selection = 'c'): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::readClipboard($selection));
    }

    /**
     * Set the terminal window title via OSC 2. Pass `$icon: true` to
     * emit OSC 0 instead, which sets icon name + window title in
     * terminals that distinguish them (xterm, iTerm2).
     */
    public static function setWindowTitle(string $title, bool $icon = false): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::setWindowTitle($title, $icon));
    }

    /**
     * Tell the terminal the shell's current working directory via
     * OSC 7. Used by iTerm2 / Terminal.app / WezTerm for new-tab and
     * split-pane "same cwd" semantics.
     */
    public static function setWorkingDirectory(string $path, string $host = ''): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::setWorkingDirectory($path, $host));
    }

    /**
     * Set the terminal's taskbar-progress indicator (OSC 9;4). Pass
     * {@see ProgressBarState::Remove} to clear it. `$percent` is
     * clamped to 0-100 and only meaningful for Normal / Error /
     * Warning states.
     */
    public static function setProgressBar(ProgressBarState $state, int $percent = 0): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::setProgressBar($state, $percent));
    }

    /**
     * Push a Kitty progressive-keyboard flag layer. Use the bit
     * constants on `Msg\KeyboardEnhancementsMsg` (DISAMBIGUATE,
     * REPORT_EVENT_TYPES, REPORT_ALTERNATES, REPORT_ALL_AS_ESC,
     * REPORT_ASSOCIATED). Pair with {@see popKittyKeyboard()} on
     * teardown.
     */
    public static function pushKittyKeyboard(int $flags): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::pushKittyKeyboard($flags));
    }

    /** Pop `$n` Kitty keyboard flag layers. */
    public static function popKittyKeyboard(int $n = 1): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::popKittyKeyboard($n));
    }

    /**
     * Ask the terminal for the currently active Kitty keyboard
     * flags. The reply becomes a
     * {@see \SugarCraft\Core\Msg\KeyboardEnhancementsMsg}.
     */
    public static function requestKittyKeyboard(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::requestKittyKeyboard());
    }

    // ─── Stateful Cmd helpers ──────────────────────────────────────────
    //
    // Each of these emits an Ansi escape via RawMsg without touching the
    // renderer's diff state. Use them for one-shot terminal state
    // transitions outside the View-driven side-channel (which is the
    // preferred path for per-frame state).

    /** Switch into the alt screen (`CSI ?1049h`). */
    public static function enterAltScreen(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::altScreenEnter());
    }

    /** Leave the alt screen (`CSI ?1049l`). */
    public static function exitAltScreen(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::altScreenLeave());
    }

    /** Erase the entire screen and home the cursor. */
    public static function clearScreen(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::eraseScreen() . Ansi::cursorTo(1, 1));
    }

    /** Show the cursor (`CSI ?25h`). */
    public static function showCursor(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::cursorShow());
    }

    /** Hide the cursor (`CSI ?25l`). */
    public static function hideCursor(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::cursorHide());
    }

    /** Enable cell-motion mouse tracking (button-only motion + SGR encoding). */
    public static function enableMouseCellMotion(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::mouseCellMotionOn());
    }

    /** Enable all-motion mouse tracking (every move regardless of button state). */
    public static function enableMouseAllMotion(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::mouseAllMotionOn());
    }

    /**
     * Disable mouse tracking — clears both cell-motion and all-motion
     * modes. Safe to call when no tracking is active.
     */
    public static function disableMouse(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::mouseAllMotionOff() . Ansi::mouseCellMotionOff());
    }

    /** Enable focus-in/out reporting (`CSI ?1004h`). */
    public static function enableReportFocus(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::focusReportingOn());
    }

    public static function disableReportFocus(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::focusReportingOff());
    }

    /**
     * Turn bracketed paste mode on (`CSI ?2004h`) from the model — a
     * one-shot side-channel write. Canonical routes:
     * {@see \SugarCraft\Core\ProgramOptions::$bracketedPaste} for the
     * program's lifetime, {@see \SugarCraft\Core\View::$bracketedPaste}
     * for per-frame state.
     *
     * sugar-core-051: pointer for the third reachable route.
     */
    public static function enableBracketedPaste(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::bracketedPasteOn());
    }

    /** Mirror of {@see enableBracketedPaste()} (`CSI ?2004l`); same canonical-route pointer. */
    public static function disableBracketedPaste(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::bracketedPasteOff());
    }

    /** Scroll the active region up `$n` lines. */
    public static function scrollUp(int $n = 1): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::scrollUp($n));
    }

    /** Scroll the active region down `$n` lines. */
    public static function scrollDown(int $n = 1): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::scrollDown($n));
    }

    /**
     * Set the terminal's default foreground colour (OSC 10). Persists
     * for the rest of the program — terminals don't auto-restore on
     * exit. Pair with {@see resetForegroundColor()} on teardown if
     * you need to roll back.
     *
     * sugar-core-019: components outside 0..255 refuse with a named
     * InvalidArgumentException when the Cmd runs — an unguarded int widens
     * the `%02x` field past two hex digits and corrupts the OSC payload.
     */
    public static function setForegroundColor(int $r, int $g, int $b): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::setForegroundColor($r, $g, $b));
    }

    /**
     * Set the terminal's default background colour (OSC 11). Same
     * persistence and the same 0..255 component refusal as
     * {@see setForegroundColor()}.
     */
    public static function setBackgroundColor(int $r, int $g, int $b): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::setBackgroundColor($r, $g, $b));
    }

    /**
     * Reset the terminal's default foreground to whatever the user's
     * profile dictates (`OSC 110`).
     */
    public static function resetForegroundColor(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::OSC . '110' . Ansi::ST);
    }

    public static function resetBackgroundColor(): \Closure
    {
        return static fn (): Msg => new RawMsg(Ansi::OSC . '111' . Ansi::ST);
    }

    private function __construct()
    {
    }
}
