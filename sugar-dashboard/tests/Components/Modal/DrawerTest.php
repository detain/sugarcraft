<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Modal;

use SugarCraft\Dashboard\Components\Card\Text;
use SugarCraft\Dashboard\Components\Modal\Drawer;
use SugarCraft\Dashboard\Components\Modal\DrawerPosition;
use SugarCraft\Dashboard\Foundation\ColorMode;
use SugarCraft\Dashboard\Foundation\Item;
use SugarCraft\Dashboard\Foundation\Sizer;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use PHPUnit\Framework\TestCase;

final class DrawerTest extends TestCase
{
    // ═══════════════════════════════════════════════════════════════
    // Interface conformance
    // ═══════════════════════════════════════════════════════════════

    public function testDrawerImplementsSizer(): void
    {
        $drawer = Drawer::new('Test content');
        $this->assertInstanceOf(Sizer::class, $drawer);
    }

    public function testDrawerImplementsItem(): void
    {
        $drawer = Drawer::new('Test content');
        $this->assertInstanceOf(Item::class, $drawer);
    }

    // ═══════════════════════════════════════════════════════════════
    // Basic rendering
    // ═══════════════════════════════════════════════════════════════

    public function testRenderReturnsNonEmpty(): void
    {
        $drawer = Drawer::new('Test content');
        $rendered = $drawer->render();

        $this->assertNotSame('', $rendered);
    }

    public function testRenderContainsContent(): void
    {
        $drawer = Drawer::new('Hello World');
        $rendered = $drawer->render();

        $this->assertStringContainsString('Hello World', $rendered);
    }

    public function testRenderHasBorderChars(): void
    {
        $drawer = Drawer::new('Test');
        $rendered = $drawer->render();

        // Default uses '─' and '│' as borders
        $this->assertMatchesRegularExpression('/[─│┌┐└┘]/', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Position handling
    // ═══════════════════════════════════════════════════════════════

    public function testLeftPosition(): void
    {
        $drawer = Drawer::left('Content');
        $rendered = $drawer->render();

        $this->assertStringContainsString('Content', $rendered);
    }

    public function testRightPosition(): void
    {
        $drawer = Drawer::right('Content');
        $rendered = $drawer->render();

        $this->assertStringContainsString('Content', $rendered);
    }

    public function testTopPosition(): void
    {
        $drawer = Drawer::top('Content');
        $rendered = $drawer->render();

        $this->assertStringContainsString('Content', $rendered);
    }

    public function testBottomPosition(): void
    {
        $drawer = Drawer::bottom('Content');
        $rendered = $drawer->render();

        $this->assertStringContainsString('Content', $rendered);
    }

    public function testWithPosition(): void
    {
        $drawer = Drawer::new('Content')->withPosition(DrawerPosition::Right);
        $rendered = $drawer->render();

        $this->assertStringContainsString('Content', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Size handling
    // ═══════════════════════════════════════════════════════════════

    public function testWithSize(): void
    {
        $drawer = Drawer::new('Content')->withSize(30);
        $rendered = $drawer->render();

        $this->assertStringContainsString('Content', $rendered);
    }

    public function testSetSizeReturnsNewInstance(): void
    {
        $original = Drawer::new('Test');
        $resized = $original->setSize(80, 24);

        $this->assertNotSame($original, $resized);
    }

    // ═══════════════════════════════════════════════════════════════
    // Style handling
    // ═══════════════════════════════════════════════════════════════

    public function testStyleDoubleUsesDoubleChars(): void
    {
        $drawer = Drawer::new('Test')->withStyle('double');
        $rendered = $drawer->render();

        // Double style uses ╔╗╚╝═║
        $this->assertMatchesRegularExpression('/[╔╗╚╝]/', $rendered);
    }

    public function testStyleRoundedUsesRoundedChars(): void
    {
        $drawer = Drawer::new('Test')->withStyle('rounded');
        $rendered = $drawer->render();

        // Rounded style uses ╭╮╰╯─│
        $this->assertMatchesRegularExpression('/[╭╮╰╯]/', $rendered);
    }

    public function testStyleBoldUsesBoldChars(): void
    {
        $drawer = Drawer::new('Test')->withStyle('bold');
        $rendered = $drawer->render();

        // Bold style uses ┏┓┗┛━┃
        $this->assertMatchesRegularExpression('/[┏┓┗┛]/', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Color handling
    // ═══════════════════════════════════════════════════════════════

    public function testBorderColorAddsAnsiCodes(): void
    {
        $drawer = Drawer::new('Test')
            ->withBorderColor(Color::ansi(9));
        $rendered = $drawer->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Withers / fluent API
    // ═══════════════════════════════════════════════════════════════

    public function testWithContentReturnsNewInstance(): void
    {
        $original = Drawer::new('Original');
        $updated = $original->withContent('Updated');

        $this->assertNotSame($original, $updated);
        $this->assertStringContainsString('Updated', $updated->render());
    }

    public function testOriginalUnchangedAfterWithContent(): void
    {
        $original = Drawer::new('Original');
        $original->withContent('Changed');
        $rendered = $original->render();

        $this->assertStringContainsString('Original', $rendered);
        $this->assertStringNotContainsString('Changed', $rendered);
    }

    public function testWithTitle(): void
    {
        // Finding sugar-dashboard-062 (D-71): this pin was a false witness -
        // it rendered a titled drawer but asserted only that CONTENT
        // survived, never that the title was painted (it never was).
        $drawer = Drawer::new('Content')->withTitle('Drawer Title');
        $rendered = $drawer->render();

        $this->assertStringContainsString('Content', $rendered);
        $this->assertStringContainsString('Drawer Title', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Inner size calculation
    // ═══════════════════════════════════════════════════════════════

    public function testGetInnerSizeReturnsCorrectDimensions(): void
    {
        $drawer = Drawer::new('Test');
        [$w, $h] = $drawer->innerSize();

        $this->assertGreaterThan(0, $w);
        $this->assertGreaterThan(0, $h);
    }

    public function testGetInnerSizeWithExplicitSize(): void
    {
        $drawer = Drawer::new('Test')->setSize(80, 24);
        [$w, $h] = $drawer->innerSize();

        $this->assertGreaterThan(0, $w);
        $this->assertGreaterThan(0, $h);
    }

    // ═══════════════════════════════════════════════════════════════
    // Edge cases
    // ═══════════════════════════════════════════════════════════════

    public function testEmptyContent(): void
    {
        $drawer = Drawer::new('');
        $rendered = $drawer->render();

        $this->assertNotSame('', $rendered);
    }

    public function testLongContentWraps(): void
    {
        $drawer = Drawer::new('This is a very long content that should wrap within the drawer to test word wrapping.');
        $drawer = $drawer->setSize(30, 15);
        $rendered = $drawer->render();

        // Should have multiple lines due to wrapping
        $this->assertGreaterThan(1, substr_count($rendered, "\n"));
    }

    public function testUnicodeContent(): void
    {
        $drawer = Drawer::new('日本語コンテンツ');
        $rendered = $drawer->render();

        $this->assertStringContainsString('日本語コンテンツ', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // D-71 (finding sugar-dashboard-062): title/footer emission,
    // per-row border coloring, collapsed twins, allocation carry
    // ═══════════════════════════════════════════════════════════════

    private function topBox(?string $title = null, ?string $footer = null): Drawer
    {
        $drawer = Drawer::new('Body')
            ->setSize(40, 6)
            ->withPosition(DrawerPosition::Top)
            ->withSize(6)
            ->withBorderColor(null);
        if ($title !== null) {
            $drawer = $drawer->withTitle($title);
        }
        if ($footer !== null) {
            $drawer = $drawer->withFooter($footer);
        }
        return $drawer;
    }

    public function testTitlePaintsTheHeaderRow(): void
    {
        $rows = explode("\n", $this->topBox('Drawer Title')->render());

        $this->assertCount(6, $rows);
        $this->assertStringContainsString('Drawer Title', $rows[1]);
        $this->assertStringStartsWith('│', $rows[1]);
        $this->assertStringEndsWith('│', $rows[1]);
        $this->assertSame(40, Width::string($rows[1]));
    }

    public function testFooterPaintsAboveTheBottomFrame(): void
    {
        $rows = explode("\n", $this->topBox(null, 'Saved 12:04')->render());

        $this->assertCount(6, $rows);
        $this->assertStringContainsString('Saved 12:04', $rows[4]);
        $this->assertStringStartsWith('└', $rows[5]);
    }

    public function testTitleAndFooterBothReserveBoxRows(): void
    {
        $rows = explode("\n", $this->topBox('Chrome', 'Save | Cancel')->render());

        // frame 2 + title 1 + footer 1 leaves a content budget of 2.
        $this->assertCount(6, $rows);
        $this->assertStringContainsString('Chrome', $rows[1]);
        $this->assertStringContainsString('Body', $rows[2]);
        $this->assertStringContainsString('Save | Cancel', $rows[4]);
        foreach ($rows as $row) {
            $this->assertSame(40, Width::string($row));
        }
    }

    public function testOverlongTitleIsCellTruncated(): void
    {
        $drawer = $this->topBox('A title far wider than the forty-cell interior budget could ever show');
        foreach (explode("\n", $drawer->render()) as $row) {
            $this->assertSame(40, Width::string($row));
        }
    }

    public function testBorderColorOpensAndResetsInsideEveryRow(): void
    {
        $drawer = Drawer::new('Body')
            ->setSize(40, 6)
            ->withPosition(DrawerPosition::Top)
            ->withSize(6)
            ->withTitle('Chrome');
        $rendered = $drawer->render();
        $sgr = Color::hex('#874BFD')->toFg(ColorMode::profile());
        $end = Ansi::reset();

        // Pre-cure this count was ZERO: the SGR prepend was clobbered by
        // the twin branch re-assignment before any row was painted.
        $this->assertSame(6, substr_count($rendered, $sgr));
        $rows = explode("\n", $rendered);
        foreach (array_slice($rows, 0, 5) as $row) {
            $this->assertStringStartsWith($sgr, $row);
            $this->assertStringEndsWith($end, $row);
        }
        $this->assertStringStartsWith($sgr, $rows[5]);
    }

    public function testUncoloredDrawerKeepsHistoricBytes(): void
    {
        $rendered = $this->topBox('Chrome')->render();

        $this->assertSame(1, substr_count($rendered, "\x1b["));
        $this->assertStringStartsWith('┌', $rendered);
        $this->assertCount(6, explode("\n", $rendered));
    }

    public function testAllFourPositionsRenderFromOneBuilder(): void
    {
        $class = new \ReflectionClass(Drawer::class);
        // hasMethod sees PRIVATE methods - get_class_methods would not, and
        // a pin that cannot observe the twins' return is vacuous.
        $this->assertFalse($class->hasMethod('renderVerticalDrawer'), 'twin collapse: finding 062');
        $this->assertFalse($class->hasMethod('renderHorizontalDrawer'), 'twin collapse: finding 062');
        $this->assertTrue($class->hasMethod('renderBox'), 'twin collapse: finding 062');

        foreach ([DrawerPosition::Left, DrawerPosition::Right, DrawerPosition::Top, DrawerPosition::Bottom] as $position) {
            $drawer = Drawer::new('X')
                ->setSize(40, 8)
                ->withPosition($position)
                ->withBorderColor(null);
            [$w, $h] = $drawer->innerSize();
            $rows = explode("\n", $drawer->render());
            $this->assertCount($h, $rows, "row budget for position {$position->name}");
            foreach ($rows as $row) {
                $this->assertSame($w, Width::string($row), "row width for position {$position->name}");
            }
        }
    }

    public function testWithersCarryTheAllocation(): void
    {
        $drawer = Drawer::new('C')->setSize(50, 12)->withBorderColor(null);
        $expected = $drawer->innerSize();
        $this->assertSame([15, 12], $expected);

        $variants = [
            $drawer->withContent('D'),
            $drawer->withPosition(DrawerPosition::Right),
            $drawer->withTitle('T'),
            $drawer->withBorderColor(Color::ansi(9)),
            $drawer->withStyle('double'),
            $drawer->withFooter('F'),
        ];
        foreach ($variants as $variant) {
            $this->assertSame($expected, $variant->innerSize());
        }
        // withSize changes the cross-axis on purpose; the carried height
        // must still survive the rebuild.
        $this->assertSame([20, 12], $drawer->withSize(20)->innerSize());
    }

    public function testFloorBoxWithChromeNeverThrows(): void
    {
        $rendered = Drawer::new('Some longish content here')
            ->withTitle('T')
            ->withFooter('F')
            ->withBorderColor(null)
            ->setSize(3, 3)
            ->render();

        $rows = explode("\n", $rendered);
        $this->assertGreaterThanOrEqual(5, count($rows));
        $this->assertSame(3, Width::string($rows[0]));
        $this->assertSame(3, Width::string($rows[count($rows) - 1]));
    }

    // ═══════════════════════════════════════════════════════════════
    // D-8 (finding sugar-dashboard-123): tail-drop law + enum position
    // ═══════════════════════════════════════════════════════════════

    private function tallTopBox(string $long): Drawer
    {
        return Drawer::new($long)
            ->setSize(40, 6)
            ->withPosition(DrawerPosition::Top)
            ->withSize(6)
            ->withBorderColor(null);
    }

    public function testLongContentCannotPushTheBottomBorderPastBudget(): void
    {
        $long = 'alpha bravo charlie delta echo foxtrot golf hotel india juliet kilo lima mike november oscar papa quebec romeo sierra tango';
        $rows = explode("\n", $this->tallTopBox($long)->render());

        // Pre-cure this was 18 rows: renderBox emitted every content line and
        // the bottom frame was pushed out of the 6-row allocation.
        $this->assertCount(6, $rows);
        $this->assertStringStartsWith('┌', $rows[0]);
        $this->assertStringStartsWith('└', $rows[5], 'the bottom border is the last row inside the budget');
        foreach ($rows as $row) {
            $this->assertSame(40, Width::string($row));
        }
    }

    public function testTailDropDropsContentRowsOnlyAndKeepsTheFooter(): void
    {
        $long = 'alpha bravo charlie delta echo foxtrot golf hotel india juliet kilo lima mike november oscar papa quebec romeo sierra tango';
        $rows = explode("\n", $this->tallTopBox($long)->withFooter('Saved')->render());

        $this->assertCount(6, $rows);
        $this->assertStringContainsString('Saved', $rows[4]);
        $this->assertStringStartsWith('└', $rows[5]);
    }

    public function testOverlongItemContentAlsoDropsItsTail(): void
    {
        $many = Text::new(implode("\n", range('a', 'z')));
        $drawer = Drawer::new($many)
            ->setSize(40, 6)
            ->withPosition(DrawerPosition::Top)
            ->withSize(6)
            ->withBorderColor(null);
        $rows = explode("\n", $drawer->render());

        $this->assertCount(6, $rows);
    }

    public function testUnknownPositionStringThrowsAtTheConstructor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown drawer position "rigt"');

        new Drawer('Content', 'rigt');
    }

    public function testUnknownPositionStringThrowsFromWithPosition(): void
    {
        // The pre-cure fail-OPEN arm: 'rigt' matched no branch and the box
        // silently took over the full allocation. The boundary now refuses,
        // so that takeover is unreachable.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown drawer position "rigt"');

        Drawer::new('Content')->withPosition('rigt');
    }

    public function testLegacyStringPositionIsAcceptedWithDeprecationNotice(): void
    {
        // D-147 accept-both: the wire value still resolves — with a notice —
        // while callers migrate to the enum. Scoped handler per EnumCoerceTest.
        $notices = [];
        set_error_handler(static function (int $errno, string $message) use (&$notices): bool {
            if ($errno !== E_USER_DEPRECATED) {
                return false;
            }
            $notices[] = $message;

            return true;
        });
        try {
            $drawer = Drawer::new('Content')->withPosition(Drawer::POSITION_TOP);
        } finally {
            restore_error_handler();
        }

        $this->assertCount(1, $notices);
        $this->assertStringContainsString('is deprecated', $notices[0]);

        // 'top' became DrawerPosition::Top: full width, sized height — not
        // the left default (12x8) and not the old fail-open takeover.
        [$w, $h] = $drawer->setSize(40, 8)->innerSize();
        $this->assertSame([40, 3], [$w, $h]);
    }

    public function testEnumPositionPathCarriesNoDeprecationNotice(): void
    {
        $notices = [];
        set_error_handler(static function (int $errno, string $message) use (&$notices): bool {
            if ($errno !== E_USER_DEPRECATED) {
                return false;
            }
            $notices[] = $message;

            return true;
        });
        try {
            Drawer::new('Content')->withPosition(DrawerPosition::Left);
            Drawer::left('Content');
            Drawer::right('Content');
            Drawer::top('Content');
            Drawer::bottom('Content');
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $notices);
    }
}
