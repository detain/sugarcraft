<?php

declare(strict_types=1);

namespace SugarCraft\Core;

/**
 * Internal sentinel returned by {@see Cmd::tick()}. The Program intercepts
 * it, schedules the loop timer, and dispatches the produced Msg when the
 * delay elapses. Not part of the user-facing Msg surface. The produce
 * closure takes no arguments — the periodic sibling `Cmd::every` passes
 * its producer a `DateTimeImmutable` fire-time instead (sugar-core-052
 * producer-signature split, documented not unified).
 *
 * @internal
 */
final class TickRequest implements Msg
{
    /** @param \Closure():?Msg $produce */
    public function __construct(
        public readonly float $seconds,
        public readonly \Closure $produce,
        public readonly ?TickHandle $handle = null,
    ) {
    }
}
