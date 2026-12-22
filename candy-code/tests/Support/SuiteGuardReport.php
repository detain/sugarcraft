<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

/**
 * Where the suite's guards put their findings for `scripts/paratest.sh`, which
 * cannot see a worker's exit code. It names the file in
 * CANDY_CODE_SUITE_GUARD_REPORT; without the variable nothing is written.
 */
final class SuiteGuardReport
{
    public static function add(string $line): void
    {
        $file = \getenv('CANDY_CODE_SUITE_GUARD_REPORT');
        if (\is_string($file) && $file !== '') {
            @\file_put_contents($file, \str_replace("\n", ' ', $line) . "\n", \FILE_APPEND | \LOCK_EX);
        }
    }
}
