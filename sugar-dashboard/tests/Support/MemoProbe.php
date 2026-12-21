<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Support;

use ReflectionClass;

/**
 * Read-side for the `@internal test seam` counters the Present memoization
 * sweep (sugar-dashboard-132/-133/-134/-258/-259/-260/-261/-263/-265) leaves
 * behind: each memoized component counts the work it actually performed, so a
 * test can prove a memo HIT rather than assert that output merely looks right.
 *
 * Every counter is static and therefore shared by the whole process, which is
 * why callers read a baseline and assert on the delta — never on an absolute.
 * The same idiom sugar-charts' DotMatrix seam uses (finding sugar-dashboard-194).
 */
final class MemoProbe
{
    /** Current value of a private static seam counter on `$class`. */
    public static function counter(string $class, string $name): int
    {
        return (int) (new ReflectionClass($class))->getStaticPropertyValue($name);
    }

    /**
     * Run `$work` and report how many times `$class::$name` moved.
     *
     * @param callable(): void $work
     */
    public static function delta(string $class, string $name, callable $work): int
    {
        $before = self::counter($class, $name);
        $work();

        return self::counter($class, $name) - $before;
    }
}
