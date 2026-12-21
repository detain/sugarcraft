<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\Exception;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Exception\LimiterExhaustedException;
use SugarCraft\Pty\Exception\PoolExhaustedException;

/**
 * Façade-law smoke test for the dated alias: sugar-pty-031 renamed the
 * limiter's exhaustion type to {@see LimiterExhaustedException} on
 * 2026-12-21 and left {@see PoolExhaustedException} as a deprecated
 * `class_alias` for one release cycle. Per the project's façade/alias law
 * this file pins ONLY the alias resolution — the behaviour itself is
 * covered by LimiterExhaustedExceptionTest and PtyLimiterTest, and copying
 * it under the old name would re-test identical code.
 *
 * This is also the ONLY test file that may name the old FQN: when the shim
 * is removed at the end of the window, deleting this file is the whole
 * cleanup, and no other suite goes "class not found".
 */
final class PoolExhaustedExceptionTest extends TestCase
{
    public function testAliasResolvesToTheRenamedClass(): void
    {
        $this->assertTrue(
            class_exists(PoolExhaustedException::class),
            'the deprecated FQN must stay autoloadable through the rename window',
        );

        // ReflectionClass::getName() on an alias reports the ORIGINAL class,
        // so this fails if the shim ever points at a look-alike instead of
        // the very same type.
        $this->assertSame(
            LimiterExhaustedException::class,
            (new \ReflectionClass(PoolExhaustedException::class))->getName(),
            'PoolExhaustedException must BE LimiterExhaustedException, not a copy of it',
        );
    }

    public function testThrownCanonicalTypeIsCaughtUnderTheOldName(): void
    {
        $caught = null;
        try {
            throw LimiterExhaustedException::atCapacity(3);
        } catch (PoolExhaustedException $e) {
            $caught = $e;
        }

        // The catch-side half of the BC contract, and the reason the shim is
        // a class_alias rather than a subclass of the new name: an existing
        // `catch (PoolExhaustedException)` around acquire() keeps working.
        $this->assertInstanceOf(LimiterExhaustedException::class, $caught);
        $this->assertStringContainsString('3 sessions', $caught->getMessage());
    }

    public function testFactoryCalledThroughTheOldNameReturnsTheCanonicalType(): void
    {
        $e = PoolExhaustedException::atCapacity(7);

        $this->assertInstanceOf(LimiterExhaustedException::class, $e);
        $this->assertSame(LimiterExhaustedException::class, $e::class);
    }
}
