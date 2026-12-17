<?php

declare(strict_types=1);

namespace SugarCraft\Spring\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Spring\Spring;

/**
 * SP-02 (sugar-spring-002) defense pin: tests/bootstrap.php neutralizes an
 * ambient REDUCE_MOTION / PREFERS_REDUCED_MOTION once per process, so a spring
 * built with no override animates on a host that exports either signal —
 * `REDUCE_MOTION=1 vendor/bin/phpunit` used to redden the un-defended Spring*
 * classes with zero code change, green serially only by file-order luck.
 *
 * The file sorts before every env-touching class (B < G < R < S), so what it
 * reads is what the bootstrap left, not a sibling test's residue. Mutation
 * proof: drop the bootstrap attribute from phpunit.xml and both legs here fail
 * under a REDUCE_MOTION=1 parent.
 */
final class BootstrapEnvDefenseTest extends TestCase
{
    public function testBootstrapNeutralizedTheAmbientReducedMotionSignals(): void
    {
        foreach (['REDUCE_MOTION', 'PREFERS_REDUCED_MOTION'] as $key) {
            $this->assertFalse(
                getenv($key),
                "tests/bootstrap.php must clear the ambient {$key} before any test runs",
            );
        }
    }

    public function testAnUnpinnedSpringAnimatesOnAnAmbientReducedMotionHost(): void
    {
        Spring::resetReducedMotionProbe();

        [$pos] = (new Spring(1.0 / 60.0, 6.0, 1.0))->update(0.0, 0.0, 100.0);

        $this->assertLessThan(100.0, $pos, 'the memoized probe must answer OFF after the bootstrap neutralization');
    }
}
