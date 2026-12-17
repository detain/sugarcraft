<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

/**
 * Thrown at a cooperative stop point when a delegated run passed the
 * wall-clock bound it was given ({@see \SugarCraft\Code\Agents\RunDeadline}).
 * The run's own failure boundary turns it into a timed-out, resumable result,
 * the way {@see ToolCallCancelled} becomes a cancelled one.
 */
final class RunTimedOut extends \RuntimeException
{
    public function __construct(public readonly int $seconds)
    {
        parent::__construct(sprintf('the agent ran past its %d s timeout and was stopped', $seconds));
    }
}
