<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Modal;

use SugarCraft\Dashboard\Components\Modal\Wizard;
use SugarCraft\Dashboard\Components\Modal\WizardStep;
use SugarCraft\Dashboard\Foundation\Item;
use SugarCraft\Dashboard\Foundation\Sizer;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use PHPUnit\Framework\TestCase;

final class WizardTest extends TestCase
{
    // ═══════════════════════════════════════════════════════════════
    // D-150 (finding 168): boundary validation, no render-time fatals
    // ═══════════════════════════════════════════════════════════════

    public function testNonStepEntryThrowsAtConstruction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('wizard step 0 must be a');
        new Wizard(['plain string title']);
    }

    public function testGoodStepsAfterBadEntryStillNameTheOffender(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('step 1');
        new Wizard([WizardStep::new('One'), 42]);
    }

    public function testConstructionNormalisesMapKeyedStepsToAList(): void
    {
        $wizard = new Wizard(['a' => WizardStep::new('One'), 'b' => WizardStep::new('Two')]);
        $this->assertNotSame('', $wizard->render());
    }

    public function testConnectorMathCarriesNoDeadIndexParameterOrFalsePromise(): void
    {
        $method = new \ReflectionMethod(Wizard::class, 'calculateConnectorLength');
        $params = array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $method->getParameters());
        $this->assertSame(['maxWidth', 'stepCount'], $params);
    }
    // ═══════════════════════════════════════════════════════════════
    // Interface conformance
    // ═══════════════════════════════════════════════════════════════

    public function testWizardImplementsSizer(): void
    {
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2']);
        $this->assertInstanceOf(Sizer::class, $wizard);
    }

    public function testWizardImplementsItem(): void
    {
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2']);
        $this->assertInstanceOf(Item::class, $wizard);
    }

    // ═══════════════════════════════════════════════════════════════
    // Basic rendering
    // ═══════════════════════════════════════════════════════════════

    public function testEmptyWizardRendersVisibleState(): void
    {
        $wizard = Wizard::fromSteps([]);
        $rendered = $wizard->render();

        // sugar-dashboard-257: an empty wizard used to paint '' (invisible,
        // indistinguishable from a render failure); it now shows an empty
        // state so the host frame says there are no steps.
        $this->assertNotSame('', $rendered);
        $this->assertStringContainsString('No steps', $rendered);
    }

    public function testRenderWithSingleStep(): void
    {
        $wizard = Wizard::fromSteps(['Step 1']);
        $rendered = $wizard->render();

        $this->assertStringContainsString('Step 1', $rendered);
        $this->assertStringContainsString('●', $rendered); // Current step indicator
    }

    public function testRenderWithMultipleSteps(): void
    {
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2', 'Step 3']);
        $rendered = $wizard->render();

        $this->assertStringContainsString('Step 1', $rendered);
        $this->assertStringContainsString('Step 2', $rendered);
        $this->assertStringContainsString('Step 3', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Step states
    // ═══════════════════════════════════════════════════════════════

    public function testFirstStepIsCurrent(): void
    {
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2']);
        $rendered = $wizard->render();

        // First step should be current (●)
        $this->assertStringContainsString('●', $rendered);
    }

    public function testCompletedStepsShowCheckmark(): void
    {
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2', 'Step 3'])
            ->withCurrentStep(1); // Move to step 2
        $rendered = $wizard->render();

        // First step should be completed (✓)
        $this->assertStringContainsString('✓', $rendered);
    }

    public function testUpcomingStepsShowCircle(): void
    {
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2'])
            ->withCurrentStep(0);
        $rendered = $wizard->render();

        // Future steps should show ○
        $this->assertStringContainsString('○', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Current step change
    // ═══════════════════════════════════════════════════════════════

    public function testWithCurrentStep(): void
    {
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2', 'Step 3'])
            ->withCurrentStep(2);
        $rendered = $wizard->render();

        $this->assertStringContainsString('✓', $rendered); // Completed steps
        $this->assertStringContainsString('●', $rendered); // Current step
    }

    public function testCurrentStepClampedToValidRange(): void
    {
        // Step beyond last should be clamped
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2'])
            ->withCurrentStep(10);
        $rendered = $wizard->render();

        // Should still render
        $this->assertNotSame('', $rendered);
    }

    public function testNegativeCurrentStepClamped(): void
    {
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2'])
            ->withCurrentStep(-5);
        $rendered = $wizard->render();

        // Should render without errors
        $this->assertNotSame('', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Step descriptions
    // ═══════════════════════════════════════════════════════════════

    public function testStepWithDescription(): void
    {
        $wizard = Wizard::fromSteps(['Step 1'])
            ->withSteps([
                WizardStep::new('Step 1', 'This is a description'),
            ]);
        $rendered = $wizard->render();

        $this->assertStringContainsString('This is a description', $rendered);
    }

    public function testStepWithNullDescription(): void
    {
        $wizard = Wizard::fromSteps(['Step 1'])
            ->withSteps([
                WizardStep::new('Step 1', null),
            ]);
        $rendered = $wizard->render();

        // Should render without description
        $this->assertStringContainsString('Step 1', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Custom characters
    // ═══════════════════════════════════════════════════════════════

    public function testCustomCompletedChar(): void
    {
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2'])
            ->withCurrentStep(1)
            ->withCompletedChar('✓');
        $rendered = $wizard->render();

        $this->assertStringContainsString('✓', $rendered);
    }

    public function testCustomCurrentChar(): void
    {
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2'])
            ->withCurrentChar('◆');
        $rendered = $wizard->render();

        $this->assertStringContainsString('◆', $rendered);
    }

    public function testCustomUpcomingChar(): void
    {
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2'])
            ->withUpcomingChar('◇');
        $rendered = $wizard->render();

        $this->assertStringContainsString('◇', $rendered);
    }

    public function testCustomConnectorChar(): void
    {
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2'])
            ->withConnectorChar('=');
        $rendered = $wizard->render();

        // Should have connector characters
        $this->assertMatchesRegularExpression('/[=]/', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Color handling
    // ═══════════════════════════════════════════════════════════════

    public function testCompletedColorAddsAnsiCodes(): void
    {
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2'])
            ->withCurrentStep(1)
            ->withCompletedColor(Color::ansi(9));
        $rendered = $wizard->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testCurrentColorAddsAnsiCodes(): void
    {
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2'])
            ->withCurrentColor(Color::ansi(9));
        $rendered = $wizard->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testUpcomingColorAddsAnsiCodes(): void
    {
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2'])
            ->withUpcomingColor(Color::ansi(9));
        $rendered = $wizard->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Size handling
    // ═══════════════════════════════════════════════════════════════

    public function testSetSizeReturnsNewInstance(): void
    {
        $original = Wizard::fromSteps(['Step 1']);
        $resized = $original->setSize(80, 5);

        $this->assertNotSame($original, $resized);
    }

    public function testWidthAllocationAffectsOutput(): void
    {
        $narrow = Wizard::fromSteps(['Step 1', 'Step 2', 'Step 3'])->setSize(30, 5);
        $wide = Wizard::fromSteps(['Step 1', 'Step 2', 'Step 3'])->setSize(100, 5);

        $narrowRendered = $narrow->render();
        $wideRendered = $wide->render();

        // Wider should produce wider output
        $this->assertLessThan(
            mb_strlen($wideRendered, 'UTF-8'),
            mb_strlen($narrowRendered, 'UTF-8')
        );
    }

    // ═══════════════════════════════════════════════════════════════
    // Fluent API / withers
    // ═══════════════════════════════════════════════════════════════

    public function testWithStepsReturnsNewInstance(): void
    {
        $original = Wizard::fromSteps(['Step 1']);
        $updated = $original->withSteps([
            WizardStep::new('New Step'),
        ]);

        $this->assertNotSame($original, $updated);
    }

    public function testAddStepReturnsNewInstance(): void
    {
        $original = Wizard::fromSteps(['Step 1']);
        $updated = $original->addStep(WizardStep::new('Step 2'));

        $this->assertNotSame($original, $updated);
        $this->assertStringContainsString('Step 2', $updated->render());
    }

    public function testWithCurrentStepReturnsNewInstance(): void
    {
        $original = Wizard::fromSteps(['Step 1', 'Step 2']);
        $updated = $original->withCurrentStep(1);

        $this->assertNotSame($original, $updated);
    }

    public function testWithCompletedColorReturnsNewInstance(): void
    {
        $original = Wizard::fromSteps(['Step 1']);
        $updated = $original->withCompletedColor(Color::ansi(9));

        $this->assertNotSame($original, $updated);
    }

    public function testOriginalUnchangedAfterWithCurrentStep(): void
    {
        $original = Wizard::fromSteps(['Step 1', 'Step 2']);
        $original->withCurrentStep(1);
        $rendered = $original->render();

        // Original should still be at step 0
        $this->assertStringContainsString('●', $rendered);
        $this->assertStringNotContainsString('✓', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Inner size calculation
    // ═══════════════════════════════════════════════════════════════

    public function testGetInnerSizeEmptyWizard(): void
    {
        $wizard = Wizard::fromSteps([]);
        [$w, $h] = $wizard->innerSize();

        // The visible empty state is one row at the allocation width.
        $this->assertSame(80, $w);
        $this->assertSame(1, $h);
    }

    public function testGetInnerSizeBasicWizard(): void
    {
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2']);
        [$w, $h] = $wizard->innerSize();

        $this->assertGreaterThan(0, $w);
        $this->assertSame(2, $h); // Progress + labels
    }

    public function testGetInnerSizeWithDescriptions(): void
    {
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2'])
            ->withSteps([
                WizardStep::new('Step 1', 'Description 1'),
                WizardStep::new('Step 2', 'Description 2'),
            ]);
        [, $h] = $wizard->innerSize();

        $this->assertSame(4, $h); // Progress + labels + 2 descriptions
    }

    public function testGetInnerSizeWithWidthAllocation(): void
    {
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2'])->setSize(100, 5);
        [$w, ] = $wizard->innerSize();

        $this->assertSame(100, $w);
    }

    // ═══════════════════════════════════════════════════════════════
    // WizardStep tests
    // ═══════════════════════════════════════════════════════════════

    public function testWizardStepCreate(): void
    {
        $step = WizardStep::new('Title', 'Description');

        $this->assertSame('Title', $step->title);
        $this->assertSame('Description', $step->description);
    }

    public function testWizardStepCreateWithNullDescription(): void
    {
        $step = WizardStep::new('Title');

        $this->assertSame('Title', $step->title);
        $this->assertNull($step->description);
    }

    // ═══════════════════════════════════════════════════════════════
    // Edge cases
    // ═══════════════════════════════════════════════════════════════

    public function testVeryLongStepTitle(): void
    {
        $wizard = Wizard::fromSteps([str_repeat('x', 100)]);
        $rendered = $wizard->render();

        // Should truncate
        $this->assertNotSame('', $rendered);
    }

    public function testUnicodeStepTitle(): void
    {
        $wizard = Wizard::fromSteps(['日本語タイトル']);
        $rendered = $wizard->render();

        $this->assertStringContainsString('日本語タイトル', $rendered);
    }

    public function testManySteps(): void
    {
        $stepTitles = [];
        for ($i = 0; $i < 10; $i++) {
            $stepTitles[] = "Step $i";
        }
        $wizard = Wizard::fromSteps($stepTitles);
        $rendered = $wizard->render();

        $this->assertNotSame('', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // S40 (sugar-dashboard-033 / -257): allocation, correspondence, ctor range
    // ═══════════════════════════════════════════════════════════════

    public function testLabelsRowStaysWithinAllocation(): void
    {
        // The 3×80 probe: at 80 cells of allocation no rendered row may
        // exceed 80 cells (the old labels row reached ~94).
        $wizard = Wizard::fromSteps(['Step 1', 'Step 2', 'Step 3'])->setSize(80, 5);
        foreach (explode("\n", $wizard->render()) as $line) {
            $this->assertLessThanOrEqual(80, Width::string($line), 'row overran allocation: ' . Ansi::strip($line));
        }
    }

    public function testNoRowOverrunsAllocationAcrossWidths(): void
    {
        foreach ([[40, 3], [80, 3], [80, 10], [100, 5], [60, 2]] as [$maxWidth, $count]) {
            $titles = [];
            for ($i = 0; $i < $count; $i++) {
                $titles[] = "Step $i";
            }
            $wizard = Wizard::fromSteps($titles)->setSize($maxWidth, 5);
            foreach (explode("\n", $wizard->render()) as $line) {
                $this->assertLessThanOrEqual(
                    $maxWidth,
                    Width::string($line),
                    sprintf('%dx%d row overran allocation', $maxWidth, $count)
                );
            }
        }
    }

    public function testLabelsAlignUnderTheirDots(): void
    {
        $wizard = Wizard::fromSteps(['Alpha', 'Beta', 'Gamma'])->setSize(80, 5);
        [$progress, $labels] = array_map(
            static fn (string $l): string => Ansi::strip($l),
            array_slice(explode("\n", $wizard->render()), 0, 2)
        );

        // slot pitch = intdiv(80, 3) = 26 cells; each label starts on its
        // step's dot column, and the dot sits at the same column.
        $this->assertSame(0, mb_strpos($labels, 'Alpha'));
        $this->assertSame(26, mb_strpos($labels, 'Beta'));
        $this->assertSame(52, mb_strpos($labels, 'Gamma'));

        $this->assertSame("\u{25CF}", mb_substr($progress, 0, 1)); // ● current
        $this->assertSame("\u{25CB}", mb_substr($progress, 26, 1)); // ○ upcoming
        $this->assertSame("\u{25CB}", mb_substr($progress, 52, 1)); // ○ upcoming
    }

    public function testCurrentStepOutOfRangeThrowsAtConstruction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('out of range');
        new Wizard([WizardStep::new('A'), WizardStep::new('B')], currentStep: 5);
    }

    public function testNegativeCurrentStepThrowsAtConstruction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Wizard([WizardStep::new('A')], currentStep: -1);
    }

    public function testCurrentStepOutOfRangeWithNoStepsThrowsAtConstruction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Wizard([], currentStep: 3);
    }

    public function testWithCurrentStepStillClampsRatherThanThrowing(): void
    {
        $wizard = Wizard::fromSteps(['A', 'B'])->withCurrentStep(10);
        $this->assertStringContainsString("\u{2713}", $wizard->render()); // clamped to last
    }

    public function testDescriptionTruncatesByCellsNotCodepoints(): void
    {
        // A wide-glyph description must be clipped to its slot in CELLS; the
        // old mb_substr codepoint cut let the row overrun.
        $wizard = (new Wizard([
            WizardStep::new('A', 'x'),
            WizardStep::new('B', 'y'),
            WizardStep::new('C', '日本語の説明文が長く続くケース'),
        ], currentStep: 2))->setSize(20, 5);
        foreach (explode("\n", $wizard->render()) as $line) {
            $this->assertLessThanOrEqual(20, Width::string($line), Ansi::strip($line));
        }
    }

    public function testNarrowDescriptionSlotNeverTrimsTheWrongEnd(): void
    {
        // avail < marker width: the old code did mb_substr($d, 0, $avail - 3)
        // with a negative length, which drops from the TAIL. Now it is a head
        // clip that keeps the front of the text and ends in the marker.
        $wizard = new Wizard([
            WizardStep::new('A', 'abcdef'),
            WizardStep::new('B', 'ghijkl'),
            WizardStep::new('C', 'mnopqr'),
        ], currentStep: 2);
        $lines = explode("\n", $wizard->setSize(6, 3)->render());
        $lastDesc = Ansi::strip(end($lines));
        $this->assertLessThanOrEqual(6, Width::string($lastDesc));
        $this->assertStringContainsString('m', $lastDesc); // head kept
        $this->assertStringNotContainsString('r', $lastDesc); // tail dropped, not kept
    }

    public function testEmptyTitleFallsBackToStepNumber(): void
    {
        $wizard = new Wizard([WizardStep::new(''), WizardStep::new('Two')]);
        $labels = Ansi::strip(explode("\n", $wizard->render())[1]);
        $this->assertStringContainsString('1', $labels);
        $this->assertStringContainsString('Two', $labels);
    }
}
