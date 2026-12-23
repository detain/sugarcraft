<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Bridge;

/** A platform's refusal that ends by itself, such as a rate limit. */
interface RetryLater extends \Throwable
{
    /** Seconds until it is worth trying again, 0 when waiting does not help. */
    public function retryAfter(): float;
}
