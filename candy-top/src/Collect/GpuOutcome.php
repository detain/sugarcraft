<?php

declare(strict_types=1);

namespace SugarCraft\Top\Collect;

/**
 * How one nvidia-smi query ended — the distinction Gpu's memoization
 * hinges on: Absent is permanent (no binary, driver refuses, non-zero
 * exit), Timeout and TooLarge are transient and must be retried, never
 * memoized. They are kept apart because a Timeout is a hung driver call
 * (a GPU busy resetting or a slow call — the child had to be killed and
 * may still be stuck), while TooLarge means the child wrote past the
 * output cap and was killed and reaped at the cap: the binary exists and
 * reached the driver, it just misbehaved, so it costs no stuck-child
 * penalty and must not read as the same failure.
 */
enum GpuOutcome
{
    case Ok;
    case Absent;
    case Timeout;
    case TooLarge;
}
