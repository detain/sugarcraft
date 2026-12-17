<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests;

/**
 * @internal
 *
 * Stdout flood task for WorkerPoolLineCapTest: emits `bytes` 'A's with no
 * terminating newline and then blocks, so the parent's read buffer can
 * only grow by what it polls. The class lives in its own file because the
 * worker child autoloads the callable BY NAME (sc-29) — PSR-4 file lookup,
 * not declaration order.
 */
final class WorkerPoolLineCapFloodTask
{
    public function __construct(public readonly int $bytes)
    {
    }

    public function run(): int
    {
        echo str_repeat('A', $this->bytes);
        fflush(STDOUT);
        sleep(300);

        return 0;
    }
}
