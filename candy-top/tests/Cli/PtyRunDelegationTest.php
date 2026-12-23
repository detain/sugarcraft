<?php

declare(strict_types=1);

namespace SugarCraft\Top\Tests\Cli;

use PHPUnit\Framework\TestCase;
use SugarCraft\Testing\PtyHarness;
use SugarCraft\Top\Tests\Support\PtyRun;

/**
 * sp-S15 façade law: PtyRun is a thin delegate to the shared harness, so
 * this suite carries ONE alias smoke test — the harness behavior itself is
 * pinned in sugar-testing's PtyHarnessTest, never duplicated here.
 */
final class PtyRunDelegationTest extends TestCase
{
    public function testStartReturnsTheCanonicalHarnessType(): void
    {
        $return = (new \ReflectionMethod(PtyRun::class, 'start'))->getReturnType();

        $this->assertInstanceOf(\ReflectionNamedType::class, $return);
        $this->assertSame(PtyHarness::class, $return->getName());
    }

    public function testUnavailableIsTheHarnessGateVerbatim(): void
    {
        $this->assertSame(PtyHarness::unavailable(), PtyRun::unavailable());
    }
}
