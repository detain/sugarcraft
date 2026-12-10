<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Admin;

use React\Promise\PromiseInterface;
use SugarCraft\Async\CancellationToken;

/**
 * A non-blocking SQL connection that returns a ReactPHP promise of rows.
 *
 * Implemented by the React-native admin connections (MySQL/Postgres) so the
 * admin async layer ({@see AdminQueryCache}) can run queries on the event loop
 * without caring which flavor is behind it.
 */
interface AsyncConnection
{
    /**
     * Execute a query asynchronously.
     *
     * Cancelling `$cancellation` (a sugar-async token) rejects the returned
     * promise immediately with {@see QueryCancelledException} and asks the
     * driver to stop the query server-side where possible — see the concrete
     * connections for what each driver actually cancels.
     *
     * @param string $sql SQL query to execute
     * @param CancellationToken|null $cancellation Optional cooperative-cancel handle
     * @return PromiseInterface<list<array<string,mixed>>> Rows as assoc arrays.
     *         P4-5: a DML/DDL statement answers with the same
     *         {@see \SugarCraft\Sql\Db\QueryResult::AFFECTED_KEY} pseudo-row the
     *         sync contract publishes wherever the driver exposes the count —
     *         react/mysql does; pgasync's row observable never surfaces
     *         CommandComplete, so the pg leg stays rows-only (reported seam).
     */
    public function query(string $sql, ?CancellationToken $cancellation = null): PromiseInterface;

    /**
     * Retire the server session this wrapper holds.
     *
     * admindata-004: caches that recycle wrappers (AdminQueryCache on key
     * swap / invalidation) MUST be able to close them — dropping a wrapper
     * without closing it orphans a live server session (fd + watchers until
     * the server's wait_timeout). Implementations close idempotently and
     * never throw at drop sites.
     */
    public function close(): void;
}
