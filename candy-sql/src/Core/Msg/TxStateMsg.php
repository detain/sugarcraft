<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Core\Msg;

use SugarCraft\Core\Msg;
use SugarCraft\Sql\Admin\AsyncConnection;

/**
 * D26 (option A): the settle of an async `:tx` leg — BEGIN/COMMIT/ROLLBACK
 * executed on the transaction's pinned connection.
 *
 * The promise side never rejects (same always-resolves contract as
 * {@see QueryRowsLoadedMsg}): a failure arrives as `succeeded: false` with
 * the driver's message. The fold carries the connection handle for the
 * commit/rollback legs so the close-and-clear law runs on arrival, and
 * identity-checks it against the live pin — a reply for a superseded pin
 * is dropped without touching the current one.
 */
final readonly class TxStateMsg implements Msg
{
    /**
     * @param string $leg One of 'begin', 'commit', 'rollback'.
     */
    public function __construct(
        public ?AsyncConnection $connection,
        public string $leg,
        public bool $succeeded,
        public ?string $errorMessage = null,
    ) {}
}
