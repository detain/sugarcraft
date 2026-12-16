<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests;

use SugarCraft\Core\ProgressReporter;
use SugarCraft\Core\Progress\CallbackProgressReporter;
use SugarCraft\Core\Progress\SilentProgressReporter;
use PHPUnit\Framework\TestCase;

final class ProgressReporterTest extends TestCase
{
    public function testCallbackProgressReporterCallsClosure(): void
    {
        $calls = [];

        $reporter = CallbackProgressReporter::new(
            function (int $current, int $total, ?string $label) use (&$calls): void {
                $calls[] = ['current' => $current, 'total' => $total, 'label' => $label];
            }
        );

        $reporter->report(5, 10, 'Test operation');
        $reporter->report(10, 10, 'Complete');

        $this->assertCount(2, $calls);
        $this->assertSame(['current' => 5, 'total' => 10, 'label' => 'Test operation'], $calls[0]);
        $this->assertSame(['current' => 10, 'total' => 10, 'label' => 'Complete'], $calls[1]);
    }

    /**
     * sugar-core-032 (plan M27): the old body ended in assertTrue(true) and could
     * never fail — it asserted only that no exception escaped. Silence is three
     * testable promises, each arm dying under its own mutation: an emitted
     * progress line reddens the capture, a stored callback reddens the property
     * census, and a future callback-carrying API (withCallback(), a callable
     * report() argument) reddens the signature scan. A throw still reddens the
     * first calls — the old pin's only real content survives as a side effect.
     */
    public function testSilentProgressReporterEmitsNothingAndHoldsNoCallback(): void
    {
        $reporter = new SilentProgressReporter();

        \ob_start();
        $this->assertNull($reporter->report(0, 100));
        $this->assertNull($reporter->report(50, 100, 'Middle'));
        $this->assertNull($reporter->report(100, 100, 'Done'));
        $this->assertSame('', \ob_get_clean(), 'SilentProgressReporter::report() must emit nothing');

        $held = [];
        foreach ((new \ReflectionClass($reporter))->getProperties() as $property) {
            if ($property->isInitialized($reporter) && $property->getValue($reporter) instanceof \Closure) {
                $held[] = $property->getName();
            }
        }
        $this->assertSame([], $held, 'SilentProgressReporter must hold no callback to invoke');

        $callbackApi = [];
        foreach ((new \ReflectionClass($reporter))->getMethods() as $method) {
            $signature = (string) $method;
            if (\str_contains($signature, 'Closure') || \str_contains($signature, 'callable')) {
                $callbackApi[] = $method->getName();
            }
        }
        $this->assertSame([], $callbackApi, 'SilentProgressReporter must expose no callback-taking API');
    }

    public function testProgressReporterInterfaceContract(): void
    {
        $callbackReporter = CallbackProgressReporter::new(
            static function (int $current, int $total, ?string $label): void {
                // No-op
            }
        );
        $silentReporter = new SilentProgressReporter();

        $this->assertInstanceOf(ProgressReporter::class, $callbackReporter);
        $this->assertInstanceOf(ProgressReporter::class, $silentReporter);
    }
}
