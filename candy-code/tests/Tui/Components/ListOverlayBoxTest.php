<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Components;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\Components\ListOverlayBox;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

final class ListOverlayBoxTest extends TestCase
{
    public function testEverythingSitsInsideOneFrame(): void
    {
        $this->assertSame(
            "╭ Pick ──────────────────╮\n"
            . "│ abc▏                   │\n"
            . "│                        │\n"
            . "│ ── Rows ────────────── │\n"
            . "│ 日本                   │\n"
            . "│ two                    │\n"
            . "│ Esc close              │\n"
            . '╰────────────────────────╯',
            Ansi::strip(ListOverlayBox::render(22, Theme::dark(), 'Pick', 'abc▏', 'Rows', ['日本', 'two'], 'Esc close')),
        );
    }

    public function testTheGeometryConstantsDescribeThePaintedBlock(): void
    {
        foreach ([16, 40, 116] as $width) {
            $rows = explode("\n", ListOverlayBox::render($width, Theme::dark(), 'T', '▏', 'A section name that is long', ['first', 'last'], str_repeat('hint ', 30)));

            $this->assertCount(2 + ListOverlayBox::CHROME_ROWS, $rows);
            $this->assertStringContainsString('first', $rows[ListOverlayBox::ROWS_TOP]);
            foreach ($rows as $row) {
                $this->assertSame($width + ListOverlayBox::CHROME_COLS, Width::string($row));
            }
        }
    }
}
