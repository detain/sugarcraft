<?php

declare(strict_types=1);

namespace SugarCraft\Table\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\CellBuffer\Style;
use SugarCraft\Style\Style as TextStyle;
use SugarCraft\Table\Column;
use SugarCraft\Table\Row;
use SugarCraft\Table\RowData;
use SugarCraft\Table\StyledCell;
use SugarCraft\Table\Table;

/**
 * ST-27 (findings 038/041/064): the base/border/header style setters share
 * the styleFunc/zebra funnel, so a Style object and its equivalent SGR
 * string are accepted on parity; and the style-injection door refuses
 * non-SGR bytes at every ingress — the funnel for the table setters (ST-05
 * grammar), the constructor for StyledCell's raw splice.
 */
final class TableStyleSetterDoorTest extends TestCase
{
    private function table(): Table
    {
        return Table::fromColumns([Column::new('v', 'V', 10)])
            ->withRows([Row::new(RowData::from(['v' => 'r0']))]);
    }

    // ------------------------------------------------------------------
    // Type symmetry: Style objects accepted where strings always were
    // ------------------------------------------------------------------

    public function testHeaderStyleAcceptsCellBufferStyleObject(): void
    {
        $object = $this->table()->withHeaderStyle(Style::new(0xFF0000));
        $string = $this->table()->withHeaderStyle('38;2;255;0;0');

        $this->assertSame($string->view(), $object->view());
    }

    public function testHeaderStyleAcceptsDeclarativeStyleObject(): void
    {
        $object = $this->table()->withHeaderStyle(TextStyle::new()->bold()->fg('#ff0000'));
        $string = $this->table()->withHeaderStyle('1;38;2;255;0;0');

        $this->assertSame($string->view(), $object->view());
    }

    public function testBaseStyleAcceptsCellBufferStyleObject(): void
    {
        $object = $this->table()->withBaseStyle(Style::new(0x00FF00, null, Style::ATTR_BOLD));
        $string = $this->table()->withBaseStyle('38;2;0;255;0;1');

        $this->assertSame($string->view(), $object->view());
    }

    public function testBorderStyleAcceptsDeclarativeStyleObject(): void
    {
        $object = $this->table()->withBorderStyle(TextStyle::new()->fg('#0000ff'));
        $string = $this->table()->withBorderStyle('38;2;0;0;255');

        $this->assertSame($string->view(), $object->view());
    }

    public function testEmptyStringStillClearsThroughTheWidenedDoor(): void
    {
        // README documents withHeaderStyle('') as the clear-the-style form;
        // the funnel must keep the empty string a no-style, not a throw.
        $cleared = $this->table()->withHeaderStyle('')->view();

        $this->assertStringNotContainsString('38;2;229;229;229', $cleared);
    }

    // ------------------------------------------------------------------
    // Injection door: the table setters, through the shared funnel
    // ------------------------------------------------------------------

    public function testBaseStyleRejectsEscapeStringNamingTheByte(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('got "\033[31m"');
        $this->table()->withBaseStyle("\e[31m");
    }

    public function testBorderStyleRejectsEscapeStringNamingTheByte(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('got "\033[31m"');
        $this->table()->withBorderStyle("\e[31m");
    }

    public function testHeaderStyleRejectsEscapeStringNamingTheByte(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('got "\033[31m"');
        $this->table()->withHeaderStyle("\e[31m");
    }

    public function testHeaderStyleRejectsStyleNameNamingTheValue(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('got "bold"');
        $this->table()->withHeaderStyle('bold');
    }

    // ------------------------------------------------------------------
    // Injection door: StyledCell construction (finding 064)
    // ------------------------------------------------------------------

    public function testStyledCellRejectsEscapeStyleNamingTheByte(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ESC (0x1B) at offset 0');
        StyledCell::new('payload', "\e[31m");
    }

    public function testStyledCellWithStyleIsGuardedToo(): void
    {
        $cell = StyledCell::new('payload', '31');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ESC (0x1B) at offset 4');
        $cell->withStyle("1;31\e");
    }

    public function testStyledCellRejectsTrailerByteNamingTheByte(): void
    {
        // The 'm' of an already-rendered sequence is outside the class even
        // when the ESC was stripped upstream.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('byte 0x6D at offset 4');
        StyledCell::new('payload', '1;31m');
    }

    public function testStyledCellRejectsControlByteNamingTheByte(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('byte 0x07 at offset 4');
        StyledCell::new('payload', "1;31\x07");
    }

    public function testStyledCellRejectsTrailingNewlineNamingTheByte(): void
    {
        // PCRE `$` forgives a final newline, so "1;31\n" would otherwise
        // slip a raw 0x0A into the __toString() splice at the exact site
        // finding 064 guards; the door anchors at true end-of-subject.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('byte 0x0A at offset 4');
        StyledCell::new('payload', "1;31\n");
    }
    public function testStyledCellAcceptsColonSubParameters(): void
    {
        // The class boundary is [0-9;:]: the T.416 sub-parameter spelling
        // survives construction — __toString splices it into one SGR run
        // and no byte can open a second sequence.
        $cell = StyledCell::new('payload', '38:2:1:255:0:0');

        $this->assertSame('38:2:1:255:0:0', $cell->style);
    }

    public function testStyledCellAcceptsDocumentedShapes(): void
    {
        $this->assertSame('', StyledCell::new('payload')->style);
        $this->assertSame('1;31', StyledCell::new('payload', '1;31')->style);
    }
}
