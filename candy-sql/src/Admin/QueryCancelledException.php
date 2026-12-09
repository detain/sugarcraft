<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Admin;

use SugarCraft\Async\OperationCancelledException;

/**
 * Rejection reason for an async query aborted via a cancellation token.
 *
 * Distinct from the timeout RuntimeException so callers can tell "the user
 * cancelled this query" apart from "the deadline fired". The shared
 * {@see OperationCancelledException} from sugar-async is final, so it cannot
 * be a parent here; the wrappers delegate to the shared combinators and
 * re-throw with that exception chained as the PREVIOUS rejection instead.
 * The RuntimeException lineage every existing catch relies on is intact,
 * and this domain alias keeps catch-by-name working unchanged.
 */
final class QueryCancelledException extends \RuntimeException
{
}
