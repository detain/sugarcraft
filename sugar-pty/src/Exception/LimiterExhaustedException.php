<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Exception;

use SugarCraft\Pty\PtyException;

/**
 * Raised when {@see \SugarCraft\Pty\PtyLimiter::acquire()} is called while
 * the limiter is at capacity. Extends {@see PtyException} so callers
 * already catching the generic sugar-pty type don't miss the
 * back-pressure signal.
 *
 * Renamed from `PoolExhaustedException` on 2026-12-21 (sugar-pty-031). The
 * class that throws it had already been renamed out of `PtyPool` — honestly,
 * "because it pools nothing" — and this was the one public symbol left
 * confessing the word the library disavows, so a caller wiring up
 * back-pressure and grepping for the limiter's own vocabulary found no
 * failure type at all. The old FQN stays loadable for one release cycle as a
 * dated alias (see `PoolExhaustedException.php`), and that alias is a
 * `class_alias`, not a look-alike subclass. The reason is catch-side: a
 * thrown `LimiterExhaustedException` must keep satisfying an existing
 * `catch (PoolExhaustedException)`, and a class extending the new name would
 * not be caught by that block — such an alias would preserve the spelling
 * while breaking exactly the callers a deprecation window exists to protect.
 */
final class LimiterExhaustedException extends PtyException
{
    public static function atCapacity(int $maxSize): self
    {
        return new self(\sprintf(
            'PtyLimiter exhausted: %d sessions already in flight, release one before acquiring again',
            $maxSize,
        ));
    }
}
