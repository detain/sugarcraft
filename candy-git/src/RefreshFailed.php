<?php

declare(strict_types=1);

namespace SugarCraft\Git;

use SugarCraft\Core\Msg;

/**
 * Async refresh arrival (P4-6a): one read lane refused. The message is the
 * already-localized RuntimeException text the synchronous refresh() catch
 * would have surfaced, so the error line reads the same on both paths.
 */
final class RefreshFailed implements Msg
{
    public function __construct(
        public readonly string $message,
        public readonly int $generation,
    ) {}
}
