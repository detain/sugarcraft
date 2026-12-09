<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Admin;

use React\Promise\PromiseInterface;
use SugarCraft\Async\AsyncOps;
use SugarCraft\Async\CancellationToken;
use SugarCraft\Async\OperationCancelledException;
use SugarCraft\Sql\Lang;

/**
 * Bind a query promise to a cancellation token: cooperative, two-sided
 * cancellation.
 *
 * On the client side the returned promise rejects with a
 * {@see QueryCancelledException} the moment the token fires — no loop turn
 * is needed — and a late-arriving driver result is dropped, never
 * resurrected. On the server side the optional hook gets one shot at the
 * abort the driver's own promise cancellation cannot perform (MySQL KILL
 * QUERY, closing a socket); hook errors are swallowed so a failed kill
 * cannot mask the caller's cancellation.
 *
 * The machinery is delegated to the shared {@see AsyncOps::cancellable()}
 * — P1-7 lifted exactly this pattern out of this class into sugar-async,
 * and P1-7c moves the domain back onto it so every lib's cancellation
 * rides one implementation: synchronous pre-cancelled rejection, abort
 * hook fired at most once, inner promise cancellation, and (unlike the old
 * hand-rolled wrapper, whose docblock claimed otherwise) the token
 * registration is unsubscribed as soon as the operation settles OR is
 * abandoned, so a long-lived shared token never accumulates handlers for
 * dead queries. This class keeps only the domain remap: the shared
 * OperationCancelledException becomes the translated, catch-by-name
 * QueryCancelledException the result panes render.
 */
final class CancellableQuery
{
    /**
     * Bind a query promise to a cancellation token.
     *
     * @template T
     * @param PromiseInterface<T> $promise The in-flight query
     * @param CancellationToken|null $cancellation Null disables cancellation and returns the promise untouched
     * @param callable(): void|null $onServerCancel Optional abort hook, fired at most once when cancellation hits
     * @return PromiseInterface<T>
     */
    public static function wrap(PromiseInterface $promise, ?CancellationToken $cancellation, ?callable $onServerCancel = null): PromiseInterface
    {
        if ($cancellation === null) {
            return $promise;
        }

        return AsyncOps::cancellable($promise, $cancellation, $onServerCancel)->otherwise(
            static function (\Throwable $e): never {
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
