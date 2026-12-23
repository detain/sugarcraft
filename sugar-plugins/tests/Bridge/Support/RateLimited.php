<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge\Support;

use SugarCraft\Plugins\Bridge\RetryLater;

/** A platform that wants to be left alone for a while. */
final class RateLimited extends \RuntimeException implements RetryLater
{
    public function __construct(private readonly float $seconds)
    {
        parent::__construct('rate limited');
    }

    public function retryAfter(): float
    {
        return $this->seconds;
    }
}
