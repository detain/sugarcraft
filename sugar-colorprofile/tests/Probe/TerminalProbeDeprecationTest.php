<?php

declare(strict_types=1);

namespace SugarCraft\ColorProfile\Tests\Probe;

use PHPUnit\Framework\TestCase;
use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;
use ReflectionClass;
use ReflectionMethod;
use SugarCraft\ColorProfile\AsyncProbe;
use SugarCraft\ColorProfile\Probe\ProbeReport;
use SugarCraft\ColorProfile\Probe\TerminalProbe;
use SugarCraft\ColorProfile\Probe\TerminfoReplayProbe;

/**
 * Pins the cp-S37 resolution of the TerminalProbe deprecation story
 * (findings -019/-040, option (a)): the sync engine carries NO deprecation
 * tag, the banner names the loop door and the sugar-image fake surface it
 * documents, and the wall-clock note cites the composed ladder instead of
 * the false single-grace worst case. Structural: the contract is read from
 * the docblock, and the replacement surface is read through reflection. No
 * runtime notice is raised, because consumers in sibling libraries still call
 * the class and must not start failing under failOnDeprecation.
 *
 * @covers \SugarCraft\ColorProfile\Probe\TerminalProbe
 */
final class TerminalProbeDeprecationTest extends TestCase
{
    public function testTheSyncEngineCarriesNoDeprecationAndNamesItsContract(): void
    {
        $doc = (string) (new ReflectionClass(TerminalProbe::class))->getDocComment();

        // -019, option (a): the self-contradicting sunset is gone — the sync
        // engine is the honest door, not a deprecated one.
        $this->assertStringNotContainsString('@deprecated', $doc);
        $this->assertStringNotContainsString('REMOVED-IN', $doc);
        $this->assertStringContainsString('AsyncProbe::report(', $doc, 'the banner must still name the loop door');
        $this->assertStringContainsString('DetectTerminfo', $doc, 'the sugar-image fake surface stays named in the contract');
        // -040: the wall-clock note must cite the composed GRACE ladder, and
        // the false single-grace worst case must not return.
        $this->assertStringContainsString('GRACE_SECONDS', $doc);
        $this->assertStringNotContainsString('plus the 1 s grace', $doc);
    }

    public function testTheAsyncReplacementExposesReportOnTheLoopContract(): void
    {
        $method = new ReflectionMethod(AsyncProbe::class, 'report');

        $this->assertTrue($method->isStatic());
        $this->assertTrue($method->isPublic());
        // cp-S06: report() widened to (loop, env) — the trailing hermetic
        // $env map joins the loop door; the loop contract below is unchanged.
        $this->assertSame(2, $method->getNumberOfParameters());
        $this->assertTrue($method->getParameters()[0]->allowsNull());
        $this->assertTrue($method->getParameters()[0]->isOptional());
        $this->assertSame(LoopInterface::class, $method->getParameters()[0]->getType()?->getName());
        $this->assertSame(PromiseInterface::class, $method->getReturnType()?->getName());
    }

    public function testTheReplayDriverIsAnInternalFinalSeam(): void
    {
        $class = new ReflectionClass(TerminfoReplayProbe::class);

        $this->assertTrue($class->isFinal());
        $this->assertStringContainsString('@internal', (string) $class->getDocComment());
        $this->assertTrue($class->isSubclassOf(TerminalProbe::class));
    }

    public function testTheSyncTwinStillAnswersForBackCompatibility(): void
    {
        $this->assertInstanceOf(ProbeReport::class, TerminalProbe::run());
    }
}
