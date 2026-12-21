<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Media;

use SugarCraft\Dashboard\Components\Media\QRCode;
use SugarCraft\Dashboard\Foundation\Item;
use SugarCraft\Dashboard\Foundation\Sizer;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Dashboard\Tests\Support\MemoProbe;
use PHPUnit\Framework\TestCase;

final class QRCodeTest extends TestCase
{
    // ═══════════════════════════════════════════════════════════════
    // Interface conformance
    // ═══════════════════════════════════════════════════════════════

    public function testQRCodeImplementsSizer(): void
    {
        $qr = QRCode::new('test');
        $this->assertInstanceOf(Sizer::class, $qr);
    }

    public function testQRCodeImplementsItem(): void
    {
        $qr = QRCode::new('test');
        $this->assertInstanceOf(Item::class, $qr);
    }

    // ═══════════════════════════════════════════════════════════════
    // Basic rendering
    // ═══════════════════════════════════════════════════════════════

    public function testRenderReturnsNonEmpty(): void
    {
        $qr = QRCode::new('hello');
        $rendered = $qr->render();

        $this->assertNotSame('', $rendered);
    }

    public function testRenderContainsQrCharacters(): void
    {
        $qr = QRCode::new('test');
        $rendered = $qr->render();

        // Should contain block characters
        $this->assertMatchesRegularExpression('/[██]/', $rendered);
    }

    public function testRenderContainsNewlines(): void
    {
        $qr = QRCode::new('test');
        $rendered = $qr->render();

        // QR code is multi-line
        $this->assertStringContainsString("\n", $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Content handling
    // ═══════════════════════════════════════════════════════════════

    public function testDifferentContentProducesDifferentOutput(): void
    {
        $qr1 = QRCode::new('hello');
        $qr2 = QRCode::new('world');

        $rendered1 = $qr1->render();
        $rendered2 = $qr2->render();

        // Different content should produce different patterns
        $this->assertNotSame($rendered1, $rendered2);
    }

    public function testSameContentProducesSameOutput(): void
    {
        $qr1 = QRCode::new('consistent');
        $qr2 = QRCode::new('consistent');

        $rendered1 = $qr1->render();
        $rendered2 = $qr2->render();

        // Same content should produce same pattern (deterministic)
        $this->assertSame($rendered1, $rendered2);
    }

    public function testEmptyContentStillRenders(): void
    {
        $qr = QRCode::new('');
        $rendered = $qr->render();

        $this->assertNotSame('', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Size handling
    // ═══════════════════════════════════════════════════════════════

    public function testDifferentSizesProduceDifferentDimensions(): void
    {
        $qrSmall = QRCode::new('test')->withSize(6);
        $qrLarge = QRCode::new('test')->withSize(12);

        $renderedSmall = $qrSmall->render();
        $renderedLarge = $qrLarge->render();

        // Larger size should produce more output
        $this->assertGreaterThan(
            strlen($renderedSmall),
            strlen($renderedLarge)
        );
    }

    public function testMinimumSizeEnforced(): void
    {
        $qr = QRCode::new('test')->withSize(2);
        $rendered = $qr->render();

        // Should still render (minimum size enforced)
        $this->assertNotSame('', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Color handling
    // ═══════════════════════════════════════════════════════════════

    public function testColorAddsAnsiCodes(): void
    {
        $qr = QRCode::new('test')->withFilledColor(Color::ansi(9));
        $rendered = $qr->render();

        // Should contain ANSI color codes
        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testColorResetAtEnd(): void
    {
        $qr = QRCode::new('test')
            ->withFilledColor(Color::ansi(9))
            ->withEmptyColor(Color::ansi(8));
        $rendered = $qr->render();

        // Should end with reset code
        $this->assertStringEndsWith("\x1b[0m", $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Size calculation
    // ═══════════════════════════════════════════════════════════════

    public function testGetInnerSize(): void
    {
        $qr = QRCode::new('test');
        [$w, $h] = $qr->innerSize();

        $this->assertGreaterThan(0, $w);
        $this->assertGreaterThan(0, $h);
    }

    public function testGetInnerSizeWithSizeParameter(): void
    {
        $qr = QRCode::new('test')->withSize(10);
        [$w, $h] = $qr->innerSize();

        // Width should be size * 2 (each cell is 2 chars)
        $this->assertSame(20, $w);
        $this->assertSame(10, $h);
    }

    // ═══════════════════════════════════════════════════════════════
    // Withers / fluent API
    // ═══════════════════════════════════════════════════════════════

    public function testWithContentReturnsNewInstance(): void
    {
        $original = QRCode::new('old');
        $updated = $original->withContent('new');

        $this->assertNotSame($original, $updated);
    }

    public function testWithSizeReturnsNewInstance(): void
    {
        $original = QRCode::new('test');
        $updated = $original->withSize(10);

        $this->assertNotSame($original, $updated);
    }

    public function testWithBorderedReturnsNewInstance(): void
    {
        $original = QRCode::new('test');
        $updated = $original->withBordered(false);

        $this->assertNotSame($original, $updated);
    }

    public function testWithFilledColorReturnsNewInstance(): void
    {
        $original = QRCode::new('test');
        $updated = $original->withFilledColor(Color::ansi(1));

        $this->assertNotSame($original, $updated);
    }

    public function testWithEmptyColorReturnsNewInstance(): void
    {
        $original = QRCode::new('test');
        $updated = $original->withEmptyColor(Color::ansi(1));

        $this->assertNotSame($original, $updated);
    }

    public function testSetSizeReturnsNewInstance(): void
    {
        $original = QRCode::new('test');
        $resized = $original->setSize(20, 20);

        $this->assertNotSame($original, $resized);
    }

    // ═══════════════════════════════════════════════════════════════
    // Edge cases
    // ═══════════════════════════════════════════════════════════════

    public function testLongContent(): void
    {
        $qr = QRCode::new('This is a very long content string for testing');
        $rendered = $qr->render();

        $this->assertNotSame('', $rendered);
    }

    public function testSpecialCharacters(): void
    {
        $qr = QRCode::new('Hello 世界 🌍');
        $rendered = $qr->render();

        $this->assertNotSame('', $rendered);
    }
    // ═══════════════════════════════════════════════════════════════
    // Present memoization sweep (finding sugar-dashboard-132)
    // ═══════════════════════════════════════════════════════════════

    public function testRepeatedRenderBuildsTheMatrixOnce(): void
    {
        $qr = QRCode::new('memo');

        $builds = MemoProbe::delta(QRCode::class, 'renderBuilds', function () use ($qr): void {
            $qr->render();
            $qr->render();
            $qr->render();
        });
        $this->assertSame(1, $builds, 'the second and third paint are the render memo');

        $matrix = MemoProbe::delta(QRCode::class, 'matrixBuilds', function () use ($qr): void {
            $qr->render();
        });
        $this->assertSame(0, $matrix, 'a memo hit never regenerates the size-squared matrix');
    }

    public function testMemoIsPerInstanceSoKnobChangesCannotGoStale(): void
    {
        $base = QRCode::new('knobs');
        $base->render();

        $grown = $base->withSize(12);
        $builds = MemoProbe::delta(QRCode::class, 'renderBuilds', function () use ($grown): void {
            $grown->render();
        });
        $this->assertSame(1, $builds, 'a wither hands out a cold object, so no memo survives a size change');
        $this->assertNotSame($base->render(), $grown->render());

        $tinted = $base->withFilledColor(Color::ansi(9));
        $this->assertNotSame($base->render(), $tinted->render(), 'a color change repaints differently');
        $this->assertSame($tinted->render(), $tinted->render(), 'the tinted instance then memoizes its own bytes');
    }

    public function testMemoHitReturnsTheIdenticalByteString(): void
    {
        $qr = QRCode::new('stable')->withFilledColor(Color::ansi(4))->withEmptyColor(Color::ansi(8));

        $this->assertSame($qr->render(), $qr->render());
    }

    public function testSizeCapRefusesPathologicalGrids(): void
    {
        // 177 modules per side is QR version 40; an uncapped withSize() let one
        // knob ask for a 10^10-cell build at ~40 bytes of escape per cell.
        $qr = QRCode::new('cap')->withSize(100000);
        [$w, $h] = $qr->innerSize();

        $this->assertSame(177, $h, 'the cap clamps the grid rather than rejecting the wither');
        $this->assertSame(354, $w, 'each cell stays two chars wide');
        $this->assertLessThan(1_000_000, strlen($qr->render()), 'the capped paint is bounded');
    }

    public function testSizeCapAppliesToDirectConstructionToo(): void
    {
        $qr = new QRCode('cap', 1_000_000);

        $this->assertSame([354, 177], $qr->innerSize(), 'every door funnels through the one clamp');
    }

    public function testSizeFloorStillHoldsAlongsideTheNewCeiling(): void
    {
        $qr = QRCode::new('floor')->withSize(2);

        $this->assertSame([10, 5], $qr->innerSize(), 'the 5-module finder floor is untouched by the ceiling');
    }
}
