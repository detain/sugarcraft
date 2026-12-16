<?php

declare(strict_types=1);

namespace SugarCraft\Core;

/**
 * Internal sentinel produced by {@see Cmd::exec()}. Carries the
 * external-process spec the Program will run with TTY suspended,
 * plus an optional callback the runtime invokes once the child
 * exits — the callback can shape the resulting {@see Msg\ExecMsg}
 * (e.g. produce a typed Msg the model recognises).
 *
 * Models never construct this directly; use {@see Cmd::exec()}.
 */
final class ExecRequest implements Msg
{
    /** The command reached `proc_open()` as an argv list: no shell. */
    public const TRUST_ARGV = 'argv';

    /** The command line is run through the shell (`/bin/sh -c`). */
    public const TRUST_SHELL = 'shell';

    /**
     * @param string|list<string>             $command         shell string or argv list
     * @param ?\Closure(int $exit, string $out, string $err, ?\Throwable $error): ?Msg $onComplete
     *        runs after the child exits; return a Msg to dispatch in
     *        place of (or alongside) the default `ExecMsg`. Pass null
     *        for the default behaviour.
     * @param ?self::TRUST_* $trust provenance discriminator (sugar-core-010);
     *        null derives it from the command type, so pre-split callers
     *        keep their meaning.
     */
    public function __construct(
        public readonly string|array $command,
        public readonly bool $captureOutput = false,
        public readonly ?\Closure $onComplete = null,
        ?string $trust = null,
    ) {
        $this->trust = $trust ?? (is_array($command) ? self::TRUST_ARGV : self::TRUST_SHELL);
    }

    /** Which arm of `proc_open()` this request is licensed to take. */
    public readonly string $trust;
}
