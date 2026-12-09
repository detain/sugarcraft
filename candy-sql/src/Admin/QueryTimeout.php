<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Admin;

use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;
use SugarCraft\Async\AsyncOps;
use SugarCraft\Async\OperationCancelledException;
use SugarCraft\Async\TimeoutException;
use SugarCraft\Sql\Lang;

/**
 * Deadline wrapper for async admin/query promises.
 *
 * Without a timeout, a network partition mid-query leaves the promise pending
 * forever: react/mysql and PgAsync only reject on an observed socket error,
 * and a silently dropped route never produces one. The admin tick's
 * single-in-flight gate (App's adminLoading) would then stay latched and all
 * admin polling would stop. Wrapping every async query with a deadline turns
 * that hang into an ordinary rejection the existing ->otherwise() error paths
 * already render.
 *
 * The timer machinery is delegated to the shared {@see AsyncOps::withDeadline()}
 * — the same arm-before-settle ordering, once-only abort hook, late-result
 * drop and zero-residue teardown every other lib uses — so this class keeps
 * only the domain remap into the translated messages the result panes show.
 * One deliberate sharpening versus the old react/promise-timer path: a
 * non-finite deadline is now refused fail-loudly by the shared combinator
 * instead of arming a silently-never-firing timer (no caller passes INF).
 */
final class QueryTimeout
{
    /**
     * Default per-query deadline in seconds. Generous on purpose: sys.* admin
     * reports on busy servers legitimately run for many seconds; the deadline
     * only needs to beat "forever".
     */
    public const DEFAULT_SECONDS = 30.0;

    /**
     * Apply a deadline to a query promise.
     *
     * The shared combinator cancel()s the underlying promise when the
     * deadline fires; for drivers whose promise cancellation is a client-side
     * no-op (react/mysql), pass `$onTimeout` to abort the query server-side
     * too — otherwise a timed-out query keeps burning the server long after
     * the caller has given up on it (see plan 5.1). The hook is fired at most
     * once — on expiry, and on early abandonment of the wait — and its errors
     * are swallowed by the combinator so a failed kill can't mask the
     * rejection the caller sees.
     *
     * @template T
     * @param PromiseInterface<T> $promise The in-flight query
     * @param float $seconds Deadline; <= 0 disables the timeout entirely
     * @param LoopInterface|null $loop Loop the timer runs on (default: global loop)
     * @param callable(): void|null $onTimeout Server-side abort hook, fired once when the deadline hits
     * @return PromiseInterface<T>
     */
    public static function wrap(PromiseInterface $promise, float $seconds, ?LoopInterface $loop = null, ?callable $onTimeout = null): PromiseInterface
    {
        if ($seconds <= 0.0) {
            return $promise;
        }

        return AsyncOps::withDeadline($promise, $seconds, $loop, $onTimeout)->otherwise(
            static function (\Throwable $e) use ($seconds): never {
                // Remap the shared rejection vocabulary: the combinator's own
                // wording names "operation", and callers branch on the
                // exception class, so the domain shape must be restated.
                if ($e instanceof TimeoutException) {
                    throw new \RuntimeException(
                        Lang::t('query.timed_out', ['seconds' => sprintf('%.1f', $seconds)]),
                        0,
                        $e,
                    );
                }

                if ($e instanceof OperationCancelledException) {
                    throw new QueryCancelledException(Lang::t('query.cancelled'), previous: $e);
                }

                throw $e;
            },
        );
    }

    private function __construct()
    {
        // Static helper only.
    }
}
