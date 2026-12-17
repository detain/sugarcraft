<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Tests\Progress;

use SugarCraft\Widgets\Progress\AnimatedProgress;
use SugarCraft\Widgets\Progress\Progress;
use SugarCraft\Widgets\Progress\SpringTickMsg;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Core\Util\Width;
use PHPUnit\Framework\TestCase;


final class ProgressTest extends TestCase
{
    public function testZeroPercent(): void
    {
        $p = Progress::new()->withWidth(10)->withShowPercent(false)->withRunes('#', '.');
        $this->assertSame(str_repeat('.', 10), $p->withPercent(0.0)->view());
    }

    public function testFullPercent(): void
    {
        $p = Progress::new()->withWidth(10)->withShowPercent(false)->withRunes('#', '.');
        $this->assertSame(str_repeat('#', 10), $p->withPercent(1.0)->view());
    }

    public function testHalfPercent(): void
    {
        $p = Progress::new()->withWidth(10)->withShowPercent(false)->withRunes('#', '.');
        $this->assertSame('#####.....', $p->withPercent(0.5)->view());
    }

    public function testPercentBelowZeroStillFoldsToEmpty(): void
    {
        // sugar-widgets-028: below zero is a rounding overshoot, not a
        // scale mistake — the fold survives; above zero is pinned to throw.
        $p = Progress::new()->withWidth(10)->withShowPercent(false)->withRunes('#', '.');
        $this->assertSame(str_repeat('.', 10), $p->withPercent(-0.5)->view());
    }

    public function testPercentAboveOneThrowsNamingTheScaleMistake(): void
    {
        // The old silent fold turned the 0-100 guess withPercent(42.0)
        // into a full bar; the throw names both spellings (SW-W09).
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/withPercent\(42\.0\).*withPercent\(0\.42\)/');
        Progress::new()->withPercent(42.0);
    }

    public function testInScalePercentBytesAreUnchanged(): void
    {
        // The other half of the SW-W09 pin: 0.42 renders exactly what it
        // rendered before the gate landed.
        $p = Progress::new()->withWidth(10)->withRunes('#', '.')->withPercent(0.42);
        $this->assertSame('##...  42%', $p->view());
    }

    public function testAnimatedSpringOvershootSaturatesInsteadOfThrowing(): void
    {
        // sugar-widgets-028 rider: an underdamped spring legitimately drives
        // current past 1.0 mid-animation (measured 1.163 at omega 10 /
        // damping 0.5), and the static bar now refuses any value above 1.0
        // as the 0-100 scale mistake. The animated bar saturates the
        // overshoot before delegating, so view() never trips the gate.
        $bar = AnimatedProgress::new()->withSpringOptions(10.0, 0.5)->setPercent(1.0);
        $max = 0.0;
        for ($i = 0; $i < 200; $i++) {
            [$bar, ] = $bar->update(new SpringTickMsg($bar->id, $bar->epoch));
            $this->assertNotEmpty($bar->view(), 'every frame of the overshoot renders');
            $max = max($max, $bar->current);
            if (!$bar->isAnimating()) {
                break;
            }
        }
        $this->assertGreaterThan(1.0, $max, 'the run must actually overshoot past the new gate');
    }

    public function testIncrDecrSaturateInsteadOfThrowing(): void
    {
        // Delta verbs keep the bubbles clamp: an arithmetic overshoot on a
        // near-full bar is not the 0-100 scale mistake.
        $p = Progress::new(0.9)->withWidth(10)->withShowPercent(false)->withRunes('#', '.');
        $this->assertSame(1.0, $p->incrPercent(0.5)->percent);
        $q = Progress::new(0.1)->withWidth(10)->withShowPercent(false)->withRunes('#', '.');
        $this->assertSame(0.0, $q->decrPercent(0.5)->percent);
    }

    public function testWithPercentSuffix(): void
    {
        $p = Progress::new()->withWidth(10)->withRunes('#', '.')->withPercent(0.5);
        // 10 - 5 (" 100%") = 5 cells for bar; round(0.5*5) = 3 filled, 2 empty.
        $this->assertSame('###..  50%', $p->view());
    }

    public function testHundredPercentSuffix(): void
    {
        $p = Progress::new()->withWidth(10)->withRunes('#', '.')->withPercent(1.0);
        $this->assertSame(str_repeat('#', 5) . ' 100%', $p->view());
    }

    public function testFillColorWraps(): void
    {
        $p = Progress::new()
            ->withWidth(5)
            ->withShowPercent(false)
            ->withRunes('#', '.')
            ->withFillColor(Color::hex('#ff0000'))
            ->withColorProfile(ColorProfile::TrueColor)
            ->withPercent(1.0);
        $this->assertSame("\x1b[38;2;255;0;0m" . str_repeat('#', 5) . "\x1b[0m", $p->view());
    }

    public function testNegativeWidthRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Progress::new()->withWidth(-1);
    }

    public function testConstructorRejectsPercentAboveOne(): void
    {
        // The ctor is the single ingress, so ::new(1.5) carries the same
        // scale gate as withPercent(1.5) (sugar-widgets-028).
        $this->expectException(\InvalidArgumentException::class);
        Progress::new(1.5);
    }

    public function testConstructorClampsPercentBelowZero(): void
    {
        $p = Progress::new(-0.5)->withWidth(10)->withShowPercent(false);
        $this->assertSame(0.0, $p->percent);
        $this->assertSame(str_repeat('░', 10), $p->view());
    }

    public function testWidthSmallerThanPercentSuffixDropsSuffix(): void
    {
        // width=3 can't fit " 100%" — view() must respect the width budget.
        $p = Progress::new()->withRunes('#', '.')->withWidth(3)->withPercent(0.5);
        $this->assertSame(3, Width::string($p->view()));
    }

    public function testViewWidthMatchesConfiguredWidth(): void
    {
        $p = Progress::new()->withWidth(20)->withPercent(0.5);
        $this->assertSame(20, $p->viewWidth());
    }

    public function testWithColorsThreeStops(): void
    {
        $red    = Color::hex('#ff0000');
        $green  = Color::hex('#00ff00');
        $blue   = Color::hex('#0000ff');
        $p = Progress::new()
            ->withWidth(8)
            ->withShowPercent(false)
            ->withColors($red, $green, $blue)
            ->withPercent(1.0);
        $this->assertSame([$red, $green, $blue], $p->gradientStops);
        $rendered = $p->view();
        $this->assertStringContainsString("\x1b[38;2;255;0;0m", $rendered);
        $this->assertStringContainsString("\x1b[38;2;0;0;255m", $rendered);
    }

    public function testWithColorsSingleColorActsAsSolidFill(): void
    {
        $red = Color::hex('#ff0000');
        $p = Progress::new()->withColors($red)->withPercent(0.5);
        $this->assertSame($red, $p->fillColor);
        $this->assertSame([], $p->gradientStops);
    }

    public function testWithColorsEmptyClearsGradient(): void
    {
        $p = Progress::new()
            ->withGradient(Color::hex('#000'), Color::hex('#fff'))
            ->withColors();
        $this->assertSame([], $p->gradientStops);
        $this->assertNull($p->gradientStart);
        $this->assertNull($p->gradientEnd);
    }

    public function testWithColorFuncOverridesEverything(): void
    {
        $p = Progress::new()
            ->withWidth(4)
            ->withShowPercent(false)
            ->withColorFunc(static function (int $_i, int $_n, float $pct): Color {
                return Color::hex('#000000');
            })
            ->withPercent(1.0);
        $rendered = $p->view();
        $this->assertStringContainsString("\x1b[38;2;0;0;0m", $rendered);
    }

    public function testWithColorFuncReceivesTrueBarWidthAsFourthArg(): void
    {
        $seen = [];
        $p = Progress::new()
            ->withWidth(10)
            ->withShowPercent(false)
            ->withColorFunc(static function (int $i, int $cells, float $pct, int $width) use (&$seen): Color {
                $seen[] = [$i, $cells, $width];
                return Color::hex('#000000');
            })
            ->withPercent(0.5);
        $p->view();
        // 5 filled of a 10-cell bar: $cells is the filled count, $width the bar.
        $this->assertSame([[0, 5, 10], [1, 5, 10], [2, 5, 10], [3, 5, 10], [4, 5, 10]], $seen);
    }

    public function testWithColorFuncBarWidthExcludesReservedPercentSuffix(): void
    {
        $widths = [];
        $p = Progress::new()
            ->withWidth(20)
            ->withColorFunc(static function (int $i, int $cells, float $pct, int $width) use (&$widths): Color {
                $widths[] = $width;
                return Color::hex('#000000');
            })
            ->withPercent(1.0);
        $p->view();
        // Default '%3d%%' suffix "100%" + its space claims 5 cells of 20.
        $this->assertSame(array_fill(0, 15, 15), $widths);
    }

    public function testWithColorFuncThreeParamClosureStillReceivesOldArgs(): void
    {
        // Positional BC pin: a pre-existing 3-param closure is called with
        // ($i, $filledCells, $percent) exactly as before; the appended width
        // arg is dropped silently by PHP for user closures.
        $seen = [];
        $p = Progress::new()
            ->withWidth(4)
            ->withShowPercent(false)
            ->withColorFunc(static function (int $i, int $cells, float $pct) use (&$seen): Color {
                $seen[] = [$i, $cells, $pct];
                return Color::hex('#000000');
            })
            ->withPercent(0.5);
        $p->view();
        $this->assertSame([[0, 2, 0.5], [1, 2, 0.5]], $seen);
    }

    public function testWithColorFuncWidthEnablesBtopPositionColoring(): void
    {
        $ramp = [10 => Color::hex('#0000ff'), 20 => Color::hex('#00ff00'), 30 => Color::hex('#ff0000')];
        $p = Progress::new()
            ->withWidth(10)
            ->withShowPercent(false)
            ->withColorFunc(static fn (int $i, int $cells, float $pct, int $width): Color
                => $ramp[(int) round(($i + 1) * 100 / $width)])
            ->withPercent(0.3);
        $this->assertSame(
            "\x1b[38;2;0;0;255m█\x1b[0m\x1b[38;2;0;255;0m█\x1b[0m\x1b[38;2;255;0;0m█\x1b[0m" . str_repeat('░', 7),
            $p->view(),
        );
    }

    public function testWithColorFuncNullClears(): void
    {
        $p = Progress::new()
            ->withColorFunc(static fn (int $i, int $n, float $pct) => Color::hex('#fff'))
            ->withColorFunc(null)
            ->withWidth(4)
            ->withShowPercent(false)
            ->withPercent(1.0);
        $this->assertStringNotContainsString("\x1b[38", $p->view());
    }

    public function testShowValueOnly(): void
    {
        $p = Progress::new()
            ->withWidth(10)
            ->withShowPercent(false)
            ->withShowValue(true)
            ->withRunes('#', '.')
            ->withPercent(0.5);
        // 50% of 10 = 5 cells filled, so current=5, total=10 → "5/10"
        $this->assertSame('#####..... 5/10', $p->view());
    }

    public function testShowValueWithPercent(): void
    {
        $p = Progress::new()
            ->withWidth(10)
            ->withShowPercent(true)
            ->withShowValue(true)
            ->withRunes('#', '.')
            ->withPercent(0.5);
        // Full bar width (10 cells), then suffix with percent and value
        // bar: 5 filled + 5 empty = 10, suffix: " 50% (5/10)"
        $this->assertSame('#####.....  50% (5/10)', $p->view());
    }

    public function testShowValueWithCustomFormat(): void
    {
        $p = Progress::new()
            ->withWidth(10)
            ->withShowPercent(false)
            ->withShowValue(true, '%d of %d items')
            ->withRunes('#', '.')
            ->withPercent(0.5);
        // Full bar width (10 cells), filled=5, empty=5, then suffix
        $this->assertSame('#####..... 5 of 10 items', $p->view());
    }

    public function testShowValueZeroPercent(): void
    {
        $p = Progress::new()
            ->withWidth(10)
            ->withShowPercent(false)
            ->withShowValue(true)
            ->withRunes('#', '.')
            ->withPercent(0.0);
        $this->assertSame('.......... 0/10', $p->view());
    }

    public function testShowValueFullPercent(): void
    {
        $p = Progress::new()
            ->withWidth(10)
            ->withShowPercent(false)
            ->withShowValue(true)
            ->withRunes('#', '.')
            ->withPercent(1.0);
        // 100% of 10 = 10, current=10, total=10 → "10/10"
        $this->assertSame('########## 10/10', $p->view());
    }

    public function testShowValueDefaultFormatIsPercent(): void
    {
        $p = Progress::new()
            ->withWidth(10)
            ->withShowPercent(false)
            ->withShowValue(true)
            ->withRunes('#', '.')
            ->withPercent(0.42);
        // 42% of 10 = 4.2 → rounds to 4
        $this->assertSame('####...... 4/10', $p->view());
    }

    public function testIncrPercent(): void
    {
        $p = Progress::new()->withWidth(10)->withShowPercent(false)->withRunes('#', '.')->withPercent(0.3);
        $incr = $p->incrPercent(0.2);
        $this->assertSame(0.5, $incr->percent);
    }

    public function testDecrPercent(): void
    {
        $p = Progress::new()->withWidth(10)->withShowPercent(false)->withRunes('#', '.')->withPercent(0.5);
        $decr = $p->decrPercent(0.2);
        $this->assertSame(0.3, $decr->percent);
    }

    public function testWithRunes(): void
    {
        $p = Progress::new()->withRunes('X', '-');
        $this->assertSame('X', $p->fullChar);
        $this->assertSame('-', $p->emptyChar);
    }

    public function testWithEmptyColor(): void
    {
        $c = \SugarCraft\Core\Util\Color::hex('#888888');
        $p = Progress::new()->withEmptyColor($c);
        $this->assertSame($c, $p->emptyColor);
    }

    public function testWithRenderModeLine(): void
    {
        $p = Progress::new()
            ->withWidth(5)
            ->withShowPercent(false)
            ->withPercent(0.5)
            ->withRenderMode(\SugarCraft\Widgets\Progress\ProgressRenderMode::Line);
        $view = $p->view();
        // Line mode uses ━ (filled) and ─ (empty)
        $this->assertStringContainsString("\xe2\x94\x81", $view); // ━
        $this->assertStringContainsString("\xe2\x94\x80", $view); // ─
    }

    public function testWithRenderModeSlim(): void
    {
        $p = Progress::new()
            ->withWidth(5)
            ->withShowPercent(false)
            ->withPercent(0.5)
            ->withRenderMode(\SugarCraft\Widgets\Progress\ProgressRenderMode::Slim);
        $view = $p->view();
        // Slim mode uses ▌ (filled) and ▒ (empty)
        $this->assertStringContainsString("\xe2\x96\x8c", $view); // ▌
        $this->assertStringContainsString("\xe2\x96\x92", $view); // ▒
    }

    public function testViewAsRendersAtGivenPercent(): void
    {
        $p = Progress::new()->withWidth(10)->withShowPercent(false)->withRunes('#', '.');
        $view = $p->viewAs(0.5);
        $this->assertSame('#####.....', $view);
    }

    public function testToStringCallsView(): void
    {
        $p = Progress::new()->withWidth(10)->withShowPercent(false)->withRunes('#', '.')->withPercent(0.5);
        $this->assertSame($p->view(), (string) $p);
    }

    /**
     * E743 capture-derived pins: exact Line-mode bytes. Line mode fills the
     * raw configured width (no suffix reservation) with ━ (U+2501) / ─
     * (U+2500), flat colours wrapping each run.
     */
    public function testLineModeExactBytesAcrossFitEdges(): void
    {
        $p = Progress::new()
            ->withRenderMode(\SugarCraft\Widgets\Progress\ProgressRenderMode::Line)
            ->withWidth(7)
            ->withPercent(0.5);
        // round(0.5 * 7) = 4 filled, 3 empty — Line never yields cells to a suffix.
        $this->assertSame("\xe2\x94\x81\xe2\x94\x81\xe2\x94\x81\xe2\x94\x81\xe2\x94\x80\xe2\x94\x80\xe2\x94\x80", $p->view());

        $c = $p
            ->withFillColor(Color::hex('#ff0000'))
            ->withEmptyColor(Color::hex('#0000ff'));
        $this->assertSame(
            "\x1b[38;2;255;0;0m\xe2\x94\x81\xe2\x94\x81\xe2\x94\x81\xe2\x94\x81\x1b[0m"
            . "\x1b[38;2;0;0;255m\xe2\x94\x80\xe2\x94\x80\xe2\x94\x80\x1b[0m",
            $c->view()
        );
    }

    /**
     * E743: Line mode never renders percent text, so computeBarLayout's
     * withPercentSuffix=false gate keeps any stored percentFormat from
     * reaching sprintf() on this path. (A MALFORMED format is a separate
     * story since the ingress fix: it is rejected where it is stored, so
     * this pin uses a legal format and proves the suffix is skipped.)
     */
    public function testLineModeNeverFormatsThePercentSuffix(): void
    {
        $p = Progress::new()
            ->withRenderMode(\SugarCraft\Widgets\Progress\ProgressRenderMode::Line)
            ->withWidth(7)
            ->withPercent(0.5)
            ->withPercentFormat('[=%d=]');
        // Same bytes as the default-format Line render — the format is never applied.
        $this->assertSame("\xe2\x94\x81\xe2\x94\x81\xe2\x94\x81\xe2\x94\x81\xe2\x94\x80\xe2\x94\x80\xe2\x94\x80", $p->view());
    }

    /**
     * E743 capture-derived pins: exact Slim-mode bytes, including the
     * suffix-fit law — bar yields (measured pctText width + 1) cells to the
     * percent suffix only while the suffix genuinely fits.
     */
    public function testSlimModeExactBytesAcrossFitEdges(): void
    {
        $slim = \SugarCraft\Widgets\Progress\ProgressRenderMode::Slim;
        // width 10, pct 0.5: suffix " 50%" is 4 cells + 1 space → bar keeps 5
        // cells; round(0.5 * 5) = 3 filled ▌ + 2 empty ▒, then ' ' . pctText.
        $p = Progress::new()->withRenderMode($slim)->withWidth(10)->withPercent(0.5);
        $this->assertSame("\xe2\x96\x8c\xe2\x96\x8c\xe2\x96\x8c\xe2\x96\x92\xe2\x96\x92  50%", $p->view());

        // width 4 cannot fit the 5-cell suffix reserve → suffix dropped, bar
        // spans the raw width: round(0.5 * 4) = 2 filled + 2 empty.
        $this->assertSame(
            "\xe2\x96\x8c\xe2\x96\x8c\xe2\x96\x92\xe2\x96\x92",
            $p->withWidth(4)->view()
        );

        // showPercent off: no suffix math at all, raw-width split.
        $this->assertSame(
            "\xe2\x96\x8c\xe2\x96\x8c\xe2\x96\x8c\xe2\x96\x8c\xe2\x96\x92\xe2\x96\x92\xe2\x96\x92",
            $p->withWidth(7)->withShowPercent(false)->view()
        );
    }

    /**
     * E743 capture-derived pins: Block-mode value-suffix polarity at narrow
     * widths. With percent AND value shown the bar never yields cells, and
     * when the percent no longer fits the whole suffix (value included) is
     * dropped; value-only mode ignores the percent fit and always appends.
     */
    public function testBlockValueSuffixPolarityAtNarrowWidths(): void
    {
        $p = Progress::new()->withWidth(4)->withShowValue(true)->withPercent(0.5);
        // percent+value, width 4: suffix " 50%" needs 5 cells → percentFits
        // false → bare bar, value text suppressed too.
        $this->assertSame('██░░', $p->view());

        // value-only at the same width: no percent suffix to fit, bar holds
        // the raw width and the value text always appends.
        $this->assertSame('██░░ 2/4', $p->withShowPercent(false)->view());
    }

    /**
     * E743 structural pin: the Line/Slim/Block branches must share ONE
     * geometry compute site. Rolling a branch back to inline math (or
     * neutering the helper into dead code) drifts these counts red.
     */
    public function testGeometryMathLivesAtASingleComputeSite(): void
    {
        $src = (string) file_get_contents(
            (new \ReflectionClass(Progress::class))->getFileName()
        );
        $this->assertSame(1, substr_count($src, 'function computeBarLayout('));
        // 3 call sites (Line, Slim, Block) + the definition header.
        $this->assertSame(4, substr_count($src, 'computeBarLayout('));
        // Bar-width rounding exists only inside the helper; the Block branch
        // keeps its own $current rounding for the value text, plus the
        // helper's percent×100 rounding: three round($this->percent) in all.
        $this->assertSame(3, substr_count($src, '(int) round($this->percent'));
        $this->assertSame(1, substr_count($src, 'Width::string($pctText) + 1'));
    }

    // ─── format / rune / colorFunc ingress (006/059/062) ─────────────

    public function testPercentFormatRejectedAtTheSetterNotMidFrame(): void
    {
        $p = Progress::new();
        $this->expectException(\InvalidArgumentException::class);
        $p->withPercentFormat('%q');
    }

    public function testTwoSpecifierPercentFormatRejectedAtTheSetter(): void
    {
        // view() feeds ONE int; '%d/%d' would ArgumentCountError mid-frame.
        $this->expectException(\InvalidArgumentException::class);
        Progress::new()->withPercentFormat('%d/%d');
    }

    public function testPercentFormatCheckedAtCtorIngress(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Progress::new()->withPercentFormat('%q');
    }

    public function testValueFormatCheckedAtIngress(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Progress::new()->withShowValue(true, '%d/%d/%d');
    }

    public function testLegitFormatsStillStore(): void
    {
        $p = Progress::new()->withPercentFormat('%5.1f%%')->withShowValue(true, '%d%% of %d');
        $this->assertSame('%5.1f%%', $p->percentFormat);
        $this->assertStringContainsString('%', (string) $p);
    }

    public function testWideRunesRejectedAtIngress(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Progress::new()->withRunes('中', '░');
    }

    public function testEmptyRunesRejectedAtIngress(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Progress::new()->withRunes('', '-');
    }

    public function testColorFuncReturnIsTypeChecked(): void
    {
        $p = Progress::new()->withWidth(4)->withPercent(0.5)
            ->withColorFunc(static fn (): string => 'red');
        $this->expectException(\InvalidArgumentException::class);
        $p->view();
    }

    public function testColorFuncReturningColorRenders(): void
    {
        $p = Progress::new()->withWidth(4)->withPercent(0.5)
            ->withColorFunc(static fn (): Color => Color::rgb(1, 2, 3));
        $this->assertNotEmpty($p->view());
    }

    public function testToStringDelegatesToView(): void
    {
        $p = Progress::new(0.5)->withWidth(10);
        $this->assertSame($p->view(), (string) $p, '__toString is view() — no second render path');
    }

    public function testRenderModeFeatureMatrixMatchesCode(): void
    {
        // The withRenderMode docblock's feature matrix must match the
        // actual per-mode honour-list in the source (W-30 announcement:
        // nothing is silently withheld from Line/Slim any more).
        $src   = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Progress/Progress.php');
        $lineS = strpos($src, 'ProgressRenderMode::Line) {');
        $slimS = strpos($src, 'ProgressRenderMode::Slim) {');
        $block = strpos($src, '// Block mode');
        $this->assertNotFalse($lineS);
        $this->assertNotFalse($slimS);
        $this->assertNotFalse($block);
        $lineBranch  = substr($src, $lineS, $slimS - $lineS);
        $slimBranch  = substr($src, $slimS, $block - $slimS);
        $blockBranch = substr($src, $block);
        $this->assertStringNotContainsString('renderColorFunc(', $lineBranch, 'Line ignores colorFunc — announced');
        $this->assertStringNotContainsString('renderGradient(', $lineBranch, 'Line ignores gradients — announced');
        $this->assertStringNotContainsString('fullChar', $lineBranch, 'Line ignores custom runes — announced');
        $this->assertStringNotContainsString('renderColorFunc(', $slimBranch, 'Slim ignores colorFunc — announced');
        $this->assertStringNotContainsString('renderGradient(', $slimBranch, 'Slim ignores gradients — announced');
        $this->assertStringNotContainsString('fullChar', $slimBranch, 'Slim ignores custom runes — announced');
        $this->assertStringContainsString('pctText', $slimBranch, 'Slim honours the percent suffix');
        $this->assertStringContainsString('renderColorFunc(', $blockBranch, 'Block honours colorFunc');
        $this->assertStringContainsString('renderGradient(', $blockBranch, 'Block honours gradients');
        $this->assertStringContainsString('fullChar', $blockBranch, 'Block honours custom runes');
    }
}
