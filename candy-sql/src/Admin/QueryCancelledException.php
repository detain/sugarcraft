<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Admin;

use SugarCraft\Async\OperationCancelledException;

/**
 * Rejection reason for an async query aborted via a cancellation token.
 *
 * Domain alias for the shared {@see OperationCancelledException}: callers
 * that branch on "the user cancelled this query" keep catching this name,
 * while callers that handle any cancelled operation fleet-wide can catch
 * the shared family instead. It extends that exception rather than a
 * private RuntimeException, so the RuntimeException ancestry every existing
 * catch relies on is intact.
 */
final class QueryCancelledException extends OperationCancelledException
{
}
