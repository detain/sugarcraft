<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Feedback;

use SugarCraft\Dashboard\Components\Feedback\InlineAlert;
use SugarCraft\Dashboard\Components\Toast\Level;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Core\Util\Width;
use SugarCraft\Dashboard\Foundation\Item;
use SugarCraft\Dashboard\Foundation\Sizer;
use PHPUnit\Framework\TestCase;

/**
 * InlineAlert surface — the canonical name since sugar-dashboard-040
 * renamed it off plain `Alert`; the deprecated alias is pinned by
 * AlertAliasTest, not re-tested here (project facade law). Colors are
 * asserted as SGR parameters with the profile pinned to truecolor (sibling
 * ModalAlertTest idiom) so the byte
 * contract is exact, not environment-dependent — finding
 * sugar-dashboard-034 shipped withBorderColor()/withBackgroundColor() as
 * literal no-ops and an innerSize() that ignored wrapping, and the old
 * substring assertions passed over both defects.
 */
final class InlineAlertTest extends TestCase
{
    protected function setUp(): void
    {
        ColorMode::use(ColorProfile::TrueColor);
    }

    protected function tearDown(): void
    {
        ColorMode::use(null);
    }

    /**
     * The painted rows, without the closing reset the render appends.
     *
     * @return list<string>
     */
    private static function rows(string $rendered): array
    {
        $body = preg_replace('/\x1b\[0m\z/', '', $rendered) ?? $rendered;

        return explode("\n", $body);
    }

    private static function fg(string $hex): string
    {
        return Color::hex($hex)->toFg(ColorMode::profile());
    }

    private static function bg(string $hex): string
    {
        return Color::hex($hex)->toBg(ColorMode::profile());
    }

    // ═══════════════════════════════════════════════════════════════
    // Interface conformance
    // ═══════════════════════════════════════════════════════════════

    public function testAlertImplementsSizer(): void
    {
        $alert = InlineAlert::new('Test message');
        $this->assertInstanceOf(Sizer::class, $alert);
    }

    public function testAlertImplementsItem(): void
    {
        $alert = InlineAlert::new('Test message');
        $this->assertInstanceOf(Item::class, $alert);
    }

    // ═══════════════════════════════════════════════════════════════
    // Basic rendering
    // ═══════════════════════════════════════════════════════════════

    public function testRenderReturnsNonEmpty(): void
    {
        $alert = InlineAlert::new('Test message');
        $rendered = $alert->render();

        $this->assertNotSame('', $rendered);
    }

    public function testRenderContainsMessage(): void
    {
        $alert = InlineAlert::new('Hello World');
        $rendered = $alert->render();

        $this->assertStringContainsString('Hello World', $rendered);
    }

    public function testRenderHasBorderChar(): void
    {
        $alert = InlineAlert::new('Test');
        $rendered = $alert->render();

        // Default uses '│' as border
        $this->assertStringContainsString('│', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Preset styles
    // ═══════════════════════════════════════════════════════════════

    public function testInfoFactory(): void
    {
        $alert = InlineAlert::info('Information message');
        $rendered = $alert->render();

        $this->assertStringContainsString('Information message', $rendered);
        $this->assertStringContainsString('ℹ', $alert->render());
    }

    public function testWarningFactory(): void
    {
        $alert = InlineAlert::warning('Warning message');
        $rendered = $alert->render();

        $this->assertStringContainsString('Warning message', $rendered);
        $this->assertStringContainsString('⚠', $alert->render());
    }

    public function testErrorFactory(): void
    {
        $alert = InlineAlert::error('Error message');
        $rendered = $alert->render();

        $this->assertStringContainsString('Error message', $rendered);
        $this->assertStringContainsString('✖', $alert->render());
    }

    public function testSuccessFactory(): void
    {
        $alert = InlineAlert::success('Success message');
        $rendered = $alert->render();

        $this->assertStringContainsString('Success message', $rendered);
        $this->assertStringContainsString('✓', $alert->render());
    }

    // ═══════════════════════════════════════════════════════════════
    // Title handling
    // ═══════════════════════════════════════════════════════════════

    public function testWithTitle(): void
    {
        $alert = InlineAlert::new('Message')->withTitle('Title');
        $rendered = $alert->render();

        $this->assertStringContainsString('Title', $rendered);
        $this->assertStringContainsString('Message', $rendered);
    }

    public function testNullTitleDoesNotRender(): void
    {
        $alert = InlineAlert::new('Message');
        $rendered = $alert->render();

        // Title is null by default, only message should show
        $this->assertStringContainsString('Message', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Color handling — the setters must reach the paint (finding
    // sugar-dashboard-034: border/background colors were dead knobs)
    // ═══════════════════════════════════════════════════════════════

    public function testBorderColorReachesTheBorder(): void
    {
        $sgr = self::fg('#FF8800');
        $plain = InlineAlert::new('Test')->render();
        $rendered = InlineAlert::new('Test')->withBorderColor(Color::hex('#FF8800'))->render();

        $this->assertStringContainsString($sgr, $rendered, 'the border color must open the wall glyphs');
        $this->assertStringNotContainsString($sgr, $plain, 'the border color must not leak into an uncolored alert');
    }

    public function testBackgroundColorReachesTheInterior(): void
    {
        $sgr = self::bg('#102030');
        $plain = InlineAlert::new('Test')->render();
        $rendered = InlineAlert::new('Test')->withBackgroundColor(Color::hex('#102030'))->render();

        $this->assertStringContainsString($sgr, $rendered, 'the background color must span the interior');
        $this->assertStringNotContainsString($sgr, $plain, 'the background color must not leak into an uncolored alert');
    }

    public function testColorResetAtEnd(): void
    {
        $alert = InlineAlert::new('Test')
            ->withBorderColor(Color::ansi(9))
            ->withBackgroundColor(Color::ansi(1));
        $rendered = $alert->render();

        $this->assertStringEndsWith("\x1b[0m", $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Border character
    // ═══════════════════════════════════════════════════════════════

    public function testCustomBorderChar(): void
    {
        $alert = InlineAlert::new('Test')->withBorderChar(':');
        $rendered = $alert->render();

        $this->assertStringContainsString(':', $rendered);
        $this->assertStringNotContainsString('│', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Size handling
    // ═══════════════════════════════════════════════════════════════

    public function testSetSizeReturnsNewInstance(): void
    {
        $original = InlineAlert::new('Test');
        $resized = $original->setSize(50, 5);

        $this->assertNotSame($original, $resized);
    }

    public function testSetSizeAffectsOutput(): void
    {
        $alert = InlineAlert::new('Test message that might wrap')->setSize(30, 10);
        $rendered = $alert->render();

        $this->assertNotSame('', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Text wrapping
    // ═══════════════════════════════════════════════════════════════

    public function testLongMessageWraps(): void
    {
        $alert = InlineAlert::new('This is a very long message that should wrap within the allocated width to test the word wrapping functionality.');
        $alert = $alert->setSize(30, 10);
        $rendered = $alert->render();

        $lines = explode("\n", $rendered);
        // Wrapped content should have multiple lines
        $this->assertGreaterThan(1, count($lines));
    }

    public function testShortMessageDoesNotWrap(): void
    {
        $alert = InlineAlert::new('Short')->setSize(50, 5);
        $rendered = $alert->render();

        $lines = explode("\n", $rendered);
        // Short message should fit on one line
        $this->assertLessThanOrEqual(2, count($lines));
    }

    public function testOverLongWordBreaksToAllocation(): void
    {
        // The wordWrap docblock promised to "break it" but the shipped code
        // emitted the over-long word whole (finding sugar-dashboard-034).
        $alert = InlineAlert::new('antidisestablishmentarianism')->setSize(20, 5);

        foreach (self::rows($alert->render()) as $row) {
            $this->assertLessThanOrEqual(20, Width::string($row), 'no painted row may exceed the allocation');
        }
        $rendered = $alert->render();
        $this->assertStringContainsString('antidisestablish', $rendered, 'the first piece of the broken word');
        $this->assertStringContainsString('mentarianism', $rendered, 'the tail piece of the broken word');
    }

    // ═══════════════════════════════════════════════════════════════
    // Withers / fluent API
    // ═══════════════════════════════════════════════════════════════

    public function testWithMessageReturnsNewInstance(): void
    {
        $original = InlineAlert::new('Original');
        $updated = $original->withMessage('Updated');

        $this->assertNotSame($original, $updated);
        $this->assertStringContainsString('Updated', $updated->render());
    }

    public function testWithTitleReturnsNewInstance(): void
    {
        $original = InlineAlert::new('Message');
        $updated = $original->withTitle('New Title');

        $this->assertNotSame($original, $updated);
    }

    public function testWithBorderColorCarriesItsValue(): void
    {
        $original = InlineAlert::new('Test');
        $updated = $original->withBorderColor(Color::hex('#FF8800'));

        $this->assertNotSame($original, $updated);
        $this->assertStringContainsString(self::fg('#FF8800'), $updated->render());
        $this->assertStringNotContainsString(self::fg('#FF8800'), $original->render());
    }

    public function testWithBackgroundColorCarriesItsValue(): void
    {
        $original = InlineAlert::new('Test');
        $updated = $original->withBackgroundColor(Color::hex('#102030'));

        $this->assertNotSame($original, $updated);
        $this->assertStringContainsString(self::bg('#102030'), $updated->render());
        $this->assertStringNotContainsString(self::bg('#102030'), $original->render());
    }

    public function testWithBorderCharReturnsNewInstance(): void
    {
        $original = InlineAlert::new('Test');
        $updated = $original->withBorderChar('#');

        $this->assertNotSame($original, $updated);
    }

    public function testWithersPreserveTheOtherKnobs(): void
    {
        $alert = InlineAlert::new('Message')
            ->withTitle('Title')
            ->withLevel(InlineAlert::Error)
            ->withColor(Color::hex('#112233'))
            ->withBorderChar('#')
            ->withBorderColor(Color::hex('#445566'))
            ->withBackgroundColor(Color::hex('#778899'));

        $rendered = $alert->render();
        $this->assertStringContainsString('Message', $rendered);
        $this->assertStringContainsString('Title', $rendered);
        $this->assertStringContainsString('✖', $rendered);
        $this->assertStringContainsString('#', $rendered);
        $this->assertStringContainsString(self::fg('#112233'), $rendered);
        $this->assertStringContainsString(self::fg('#445566'), $rendered);
        $this->assertStringContainsString(self::bg('#778899'), $rendered);
    }

    public function testNoPublicWitherIsADeadKnob(): void
    {
        // Acceptance for finding sugar-dashboard-034: every public with*
        // must change the bytes on the surface — an argument that never
        // reaches render() is a dead knob.
        $base = InlineAlert::new('Message')->withTitle('Title');
        $mutants = [
            'withMessage' => 'Other',
            'withLevel' => InlineAlert::Error,
            'withTitle' => 'Other Title',
            'withColor' => Color::hex('#ABCDEF'),
            'withBorderChar' => '+',
            'withBorderColor' => Color::hex('#F00F00'),
            'withBackgroundColor' => Color::hex('#0F0F0F'),
        ];
        foreach ($mutants as $method => $arg) {
            $this->assertNotSame(
                $base->render(),
                $base->$method($arg)->render(),
                "$method is a dead knob — its argument never reaches the paint"
            );
        }
    }

    public function testOriginalUnchangedAfterWithMessage(): void
    {
        $original = InlineAlert::new('Original');
        $original->withMessage('Changed');
        $rendered = $original->render();

        $this->assertStringContainsString('Original', $rendered);
        $this->assertStringNotContainsString('Changed', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Inner size calculation — honest height (finding
    // sugar-dashboard-034: the old flat title ? 2 : 1 ignored wrapping)
    // ═══════════════════════════════════════════════════════════════

    public function testGetInnerSizeReturnsCorrectDimensions(): void
    {
        $alert = InlineAlert::new('Test message');
        [$w, $h] = $alert->innerSize();

        $this->assertGreaterThan(0, $w);
        $this->assertGreaterThan(0, $h);
    }

    public function testGetInnerSizeWithTitleIncreasesHeight(): void
    {
        $alertNoTitle = InlineAlert::new('Message');
        $alertWithTitle = InlineAlert::new('Message')->withTitle('Title');

        [, $h1] = $alertNoTitle->innerSize();
        [, $h2] = $alertWithTitle->innerSize();

        $this->assertGreaterThanOrEqual($h1, $h2);
    }

    public function testInnerSizeHeightMatchesPaintedRowsForLongError(): void
    {
        $alert = InlineAlert::error('This is a very long error message that must wrap across several lines inside a narrow allocation to prove the measured height is honest.')->setSize(30, 10);

        $this->assertSame(
            count(self::rows($alert->render())),
            $alert->innerSize()[1],
            'innerSize must report the very row count render() paints'
        );
        $this->assertGreaterThan(2, $alert->innerSize()[1], 'a long error is taller than the old flat 1');
    }

    public function testInnerSizeHeightCountsBorderRulesForTitledAlert(): void
    {
        $alert = InlineAlert::warning('Short one')->withTitle('Warn');

        $this->assertSame(
            count(self::rows($alert->render())),
            $alert->innerSize()[1],
            'the top and bottom rules a titled alert paints must be in the measured height'
        );
    }

    // ═══════════════════════════════════════════════════════════════
    // Edge cases
    // ═══════════════════════════════════════════════════════════════

    public function testEmptyMessage(): void
    {
        $alert = InlineAlert::new('');
        $rendered = $alert->render();

        $this->assertNotSame('', $rendered);
    }

    public function testMultipleSpacesInMessage(): void
    {
        $alert = InlineAlert::new('Word1    Word2    Word3');
        $rendered = $alert->render();

        // Multiple spaces should be handled
        $this->assertNotSame('', $rendered);
    }

    public function testUnicodeMessage(): void
    {
        $alert = InlineAlert::new('日本語メッセージ');
        $rendered = $alert->render();

        $this->assertStringContainsString('日本語メッセージ', $rendered);
    }

    public function testSpecialCharsMessage(): void
    {
        $alert = InlineAlert::new('Test <tag> & "quotes"');
        $rendered = $alert->render();

        $this->assertStringContainsString('Test <tag> & "quotes"', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Severity door — the library-wide Level VO (finding
    // sugar-dashboard-041): the string consts map through it, the door
    // coerces it, an unknown spelling throws instead of defaulting.
    // ═══════════════════════════════════════════════════════════════

    public function testCtorDoorAcceptsTheVo(): void
    {
        $alert = new InlineAlert('Done', Level::Success);

        $this->assertStringContainsString('✓', $alert->render());
        $this->assertSame(Level::Success, $alert->level());
    }

    public function testCtorDoorStillAcceptsTheStringConsts(): void
    {
        $alert = new InlineAlert('Boom', InlineAlert::Error);

        $this->assertStringContainsString('✖', $alert->render());
        $this->assertSame(Level::Error, $alert->level());
    }

    public function testWithLevelAcceptsTheVo(): void
    {
        $alert = InlineAlert::info('msg')->withLevel(Level::Warning);

        $this->assertStringContainsString('⚠', $alert->render());
        $this->assertStringNotContainsString('ℹ', $alert->render());
        $this->assertSame(Level::Warning, $alert->level());
    }

    public function testWithLevelStillCoercesStrings(): void
    {
        $alert = InlineAlert::info('msg')->withLevel(InlineAlert::Error);

        $this->assertSame(Level::Error, $alert->level());
    }

    public function testLevelAccessorAnswersTheVoFromEveryFactory(): void
    {
        $expected = [
            'info' => [static fn (string $m): InlineAlert => InlineAlert::info($m), Level::Info],
            'success' => [static fn (string $m): InlineAlert => InlineAlert::success($m), Level::Success],
            'warning' => [static fn (string $m): InlineAlert => InlineAlert::warning($m), Level::Warning],
            'error' => [static fn (string $m): InlineAlert => InlineAlert::error($m), Level::Error],
        ];
        foreach ($expected as $name => [$make, $level]) {
            $this->assertSame($level, $make('m')->level(), "factory {$name} carries its VO");
        }
    }

    public function testUnknownLevelThrowsAtTheDoor(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        InlineAlert::new('msg')->withLevel('banana');
    }

    public function testUnknownLevelThrowsAtTheConstructor(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new InlineAlert('msg', 'banana');
    }
}
