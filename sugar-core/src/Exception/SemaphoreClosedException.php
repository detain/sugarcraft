<?php

declare(strict_types=1);

namespace SugarCraft\Core\Exception;

use SugarCraft\Core\Lang;

/**
 * Thrown into a parked {@see \SugarCraft\Core\Util\Semaphore} waiter when the
 * pool is retired before its permit could be granted.
 *
 * Promotion-born rather than moved: the phlix-console-client original rejected
 * parked waiters with a bare `\RuntimeException`, so this named type is part of
 * what the promotion added, not a copy of something the app already had.
 *
 * The reason this exists at all is discrimination: a promise returned by
 * `Semaphore::run()` rejects either because the *task* failed or because the
 * *pool* went away underneath it, and a caller must be able to tell those apart
 * by `instanceof`. Matching on the message is not an option, because the message
 * comes from `Lang::t()` and changes with the user's locale.
 *
 * Extends `\RuntimeException` rather than the neighbouring
 * {@see RuntimeException} on purpose. The reason first written here — that
 * promoting would drop shutdown rejections out of callers'
 * `catch (\RuntimeException)` because the domain class sat outside the SPL
 * tree — went false to disk when sc-22 re-parented {@see RuntimeException}
 * onto SPL itself (dated truth-flip 2026-11-13, sugar-core-063): that idiom now
 * catches both, so no BC argument separates them any more. The split stands
 * anyway on the discrimination law above — this is the named "pool went away"
 * type, while {@see RuntimeException} is the generic i18n-built runtime fault —
 * and the same SPL-parentage law that makes `sugar-async`'s
 * `OperationCancelledException` extend `\RuntimeException` decides this class's
 * parent too.
 *
 * A caller who asks an *already* closed pool for a permit gets
 * `\LogicException` instead: that call is a programming error at the call site,
 * while this rejection describes work that was legitimately submitted and then
 * orphaned by teardown.
 */
final class SemaphoreClosedException extends \RuntimeException
{
    /**
     * Create from a translatable key and parameters.
     *
     * @param string $key   Translation key in Lang format
     * @param array<string, mixed> $params Key-value pairs for placeholder substitution
     */
    public static function fromKey(string $key, array $params = []): self
    {
        return new self(Lang::t($key, $params));
    }
}
