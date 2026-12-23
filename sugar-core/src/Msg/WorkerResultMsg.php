<?php

declare(strict_types=1);

namespace SugarCraft\Core\Msg;

use SugarCraft\Core\Msg;

/**
 * Dispatched when a worker finishes executing a callable, carrying
 * the result (or exception) back to the calling model.
 */
final class WorkerResultMsg implements Msg
{
    /**
     * @param mixed $result The serialized return value of the worker callable
     * @param ?\Throwable $error The failure accompanying this job, never both
     *                           with a non-null $result (exclusivity law: the
     *                           child writes result-or-error, never both —
     *                           WorkerPool.php:1084-1086 — and every
     *                           pool-synthesised error carries result: null).
     *                           A throw made inside the worker survives the
     *                           wire ONLY if its class is named in the
     *                           closed, name-exact allow-list at
     *                           WorkerPool.php:519-529 (\Throwable,
     *                           \Exception, \Error, \RuntimeException,
     *                           \InvalidArgumentException and the four
     *                           SugarCraft\Core\Exception\* classes — matched
     *                           by name, not by lineage); an off-roster class
     *                           never arrives as itself — the frame is
     *                           rejected with a worker.incomplete_result
     *                           RuntimeException (WorkerPool.php:558-562),
     *                           beside the pool's own synthesised
     *                           malformed_response (WorkerPool.php:537-545)
     *                           and task-serialization-failure
     *                           (WorkerPool.php:653-670) errors. Note that
     *                           resolveJob() rejects the promise whenever
     *                           $error is non-null (WorkerPool.php:606-610),
     *                           so a message delivered to a model's update()
     *                           always carries error === null; failures
     *                           travel to the model as ExceptionMsg instead.
     * @param int $workerId Which worker processed this job (for debugging/logging)
     */
    public function __construct(
        public readonly mixed $result,
        public readonly ?\Throwable $error = null,
        public readonly int $workerId = 0,
    ) {
    }

    /**
     * True when the job completed without a failure: the conjunction is
     * exactly `$error === null` — no exit code to agree with, unlike
     * {@see ExecMsg::ok()}. Under the exclusivity law stated on the
     * constructor, a non-null $error always rides result: null, so ok()
     * false means the $error carries the reason; and by the single-channel
     * law (resolveJob rejects rather than resolves on error) a message a
     * model actually receives is always ok() true.
     */
    public function ok(): bool
    {
        return $this->error === null;
    }
}
