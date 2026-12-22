<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

use SugarCraft\Code\App\Tabs\TabScopedMsg;
use SugarCraft\Code\App\TurnFailedMsg;
use SugarCraft\Code\Cli\PermissionConfigException;
use SugarCraft\Code\Diagnostics\RuntimeNoticeSink;
use SugarCraft\Code\Diagnostics\TuiErrorLog;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Support\Log;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\ExceptionMsg;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\Util\Sanitize;

/**
 * Keeps one faulty key handler from ending the session.
 *
 * sugar-core's Program re-throws whatever a model throws unless the program
 * opts out with an exception handler. `bin/candy-code` opts out through this
 * class, and nothing else does, so tests and embedders still see their
 * failures. An absorbed failure keeps the previous model (models are
 * immutable, so that is a whole state), is logged with its trace, and puts one
 * notice in the transcript. When the message that failed was the result a turn
 * was waiting for, that state would wait forever, so the turn is ended as
 * failed ({@see TurnFailedMsg}).
 *
 * What still ends the program:
 *
 *  - the {@see MAX_FAILURES}rd failure within {@see WINDOW_SECONDS}: a broken
 *    render or tick loop fails on every pass and must not spin forever;
 *  - a failure before the first frame: nothing is on screen, so a notice could
 *    not be read, and a launch whose `init()` failed has lost its startup work;
 *  - a {@see PermissionConfigException}: a policy that cannot be read never
 *    degrades to a running session.
 *
 * Ending means re-throwing AND {@see Program::kill()}. Messages that arrive
 * from a promise are dispatched inside its `then()`, which turns a re-throw
 * into a rejection nobody sees; the kill ends the loop from there too, and
 * {@see fatal()} tells the launcher why.
 */
final class ProgramExceptionGuard
{
    /** The failure within the window that ends the program. */
    public const MAX_FAILURES = 3;

    public const WINDOW_SECONDS = 10.0;

    /**
     * A failure from the same line repeats its notice only after this long.
     * Every row stays in the transcript, and a tick that fails every six
     * seconds never reaches {@see MAX_FAILURES}.
     */
    public const NOTICE_REPEAT_SECONDS = 60.0;

    /** Characters of an exception message a notice or the exit line quotes. */
    private const REASON_MAX_CHARS = 200;

    /** @var list<float> when the failures still inside the window happened */
    private array $failures = [];

    /** @var array<string, float> when each failing site was last shown */
    private array $noticed = [];

    private ?\Throwable $fatal = null;

    private ?Program $program = null;

    /** The message last handed to the model, and the model it was handed to. */
    private ?Msg $message = null;

    private ?Model $before = null;

    /** @var \WeakMap<\Throwable, true> rejections already reported */
    private \WeakMap $rejections;

    private bool $namesSessions = false;

    private readonly int $pid;

    /** @var \Closure(): float seconds on a monotonic clock */
    private readonly \Closure $clock;

    /** @param (\Closure(): float)|null $clock seconds on a monotonic clock; null for hrtime */
    public function __construct(?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
        $this->pid = (int) getmypid();
        $this->rejections = new \WeakMap();
    }

    /**
     * $options with every message passing by this guard on its way to the
     * model. Two things are only visible there: which message a failure
     * belongs to, and a rejected command of a session, which arrives as an
     * {@see ExceptionMsg} instead of at the exception handler
     * ({@see \SugarCraft\Code\App\Tabs\TabScope::msg()}).
     */
    public function watch(ProgramOptions $options): ProgramOptions
    {
        $filter = $options->filter;

        return new ProgramOptions(...['filter' => function (Model $model, Msg $msg) use ($filter): ?Msg {
            $msg = $filter === null ? $msg : $filter($model, $msg);
            [$this->message, $this->before] = [$msg, $model];
            $this->nameSession($model);
            $inner = $msg instanceof TabScopedMsg ? $msg->inner() : $msg;
            if ($inner instanceof ExceptionMsg) {
                $this->handle($inner->exception, asyncRejection: true);
            }

            return $msg;
        }] + get_object_vars($options));
    }

    /**
     * $program with this guard as its exception handler; run the returned instance.
     *
     * @param bool $namesSessions say in the log which session is on screen, now
     *                            and after every switch. Only for a log that is
     *                            not the terminal.
     */
    public function protect(Program $program, bool $namesSessions = false): Program
    {
        $this->namesSessions = $namesSessions;
        $this->nameSession($program->model());

        return $this->program = $program->withExceptionHandler($this->handle(...));
    }

    private function nameSession(Model $model): void
    {
        if ($this->namesSessions) {
            TuiErrorLog::nameSession(FatalExit::chatOf($model)?->currentSessionId());
        }
    }

    /**
     * The handler: returns to absorb $failure, throws to end the program.
     *
     * @param bool $asyncRejection a rejected async command. The program was
     *        never at risk from those, so they are reported but not counted:
     *        three requests failing with the network is not a broken UI.
     */
    public function handle(\Throwable $failure, bool $asyncRejection = false): void
    {
        // A forked child inherits the loop. Absorbing there would leave a
        // second process running the parent's UI on the parent's terminal.
        if ($this->inForkedChild()) {
            throw $failure;
        }
        if ($this->fatal !== null) {
            // Ending already: this is the re-throw coming back as a rejection,
            // or fallout from the teardown.
            return;
        }

        if ($asyncRejection) {
            // One that no tab owns comes by twice: as a message, then here.
            if (isset($this->rejections[$failure])) {
                return;
            }
            $this->rejections[$failure] = true;
        }

        self::log($failure);

        if ($failure instanceof PermissionConfigException
            || (!$asyncRejection && (!self::hasPainted($this->program) || $this->isOneTooMany()))
        ) {
            $this->fatal = $failure;
            $this->program?->kill();

            throw $failure;
        }

        $this->notice($failure);
        if (!$asyncRejection) {
            $this->endTurnWaitingFor($failure);
        }
    }

    /** End the turn that waits for the message $failure lost, if one does. */
    private function endTurnWaitingFor(\Throwable $failure): void
    {
        $lost = $this->message;
        $this->message = null;
        // A model that has moved on took the message in; what failed came
        // later, a frame or a timer.
        if ($lost === null || $this->program === null || $this->program->model() !== $this->before) {
            return;
        }
        $scoped = $lost instanceof TabScopedMsg ? $lost : null;
        $failed = TurnFailedMsg::for($scoped?->inner() ?? $lost, self::reason($failure));
        if ($failed !== null) {
            $this->program->send($scoped === null ? $failed : new TabScopedMsg($scoped->tabKey(), $failed));
        }
    }

    /** Why the program ended, or null when it ended normally. */
    public function fatal(): ?\Throwable
    {
        return $this->fatal;
    }

    /**
     * Take a throwable that escaped `Program::run()` and answer the model to
     * clean up after. In a forked child it is thrown on instead: the cleanup
     * belongs to the parent.
     */
    public function escaped(\Throwable $escaped): Model
    {
        if ($this->program === null || $this->inForkedChild()) {
            throw $escaped;
        }
        if ($this->fatal === null) {
            // Not a model's failure, so the handler never saw it (attaching
            // the terminal, for one).
            self::log($escaped);
            $this->fatal = $escaped;
        }

        return $this->program->model();
    }

    /** $failure's message as one short printable line, or its class when it has none. */
    public static function reason(\Throwable $failure): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', Sanitize::untrusted($failure->getMessage())));
        if ($text === '') {
            return $failure::class;
        }

        return mb_strlen($text) > self::REASON_MAX_CHARS
            ? mb_substr($text, 0, self::REASON_MAX_CHARS - 1) . '…'
            : $text;
    }

    /** Where the trace went, for a person to open, or null when it was not kept. */
    public static function logName(): ?string
    {
        $destination = ini_get('error_log');

        return Log::isQuiet() || TuiErrorLog::destinationIsStderr($destination)
            ? null
            : TuiErrorLog::describeDestination($destination);
    }

    private function notice(\Throwable $failure): void
    {
        $site = $failure::class . '@' . $failure->getFile() . ':' . $failure->getLine();
        $now = ($this->clock)();
        if (isset($this->noticed[$site]) && $now - $this->noticed[$site] < self::NOTICE_REPEAT_SECONDS) {
            return;
        }
        $this->noticed[$site] = $now;

        $log = self::logName();
        RuntimeNoticeSink::record($log === null
            ? Lang::t('tui.guard.notice_unlogged', ['reason' => self::reason($failure)])
            : Lang::t('tui.guard.notice', ['reason' => self::reason($failure), 'log' => $log]));
    }

    private function isOneTooMany(): bool
    {
        $now = ($this->clock)();
        $this->failures = array_values(array_filter(
            $this->failures,
            static fn (float $at): bool => $now - $at < self::WINDOW_SECONDS,
        ));
        $this->failures[] = $now;

        return \count($this->failures) >= self::MAX_FAILURES;
    }

    /**
     * Typed as object for the reason {@see LoopHealth::probeOf()} is: a launch
     * on an older vendored sugar-core must not die on a missing reader.
     */
    private static function hasPainted(?object $program): bool
    {
        return $program === null || !method_exists($program, 'renderedFrames') || $program->renderedFrames() > 0;
    }

    private function inForkedChild(): bool
    {
        return getmypid() !== $this->pid;
    }

    private static function log(\Throwable $failure): void
    {
        // Stderr is the terminal the frame is on: with no log to write to, the
        // notice and the exit line are the only record.
        if (TuiErrorLog::destinationIsStderr(ini_get('error_log'))) {
            return;
        }
        // The cast carries the class, message, location, trace and every
        // previous exception.
        Log::sub(Log::PROGRAM_GUARD, (string) $failure);
    }
}
