<?php

declare(strict_types=1);

namespace SugarCraft\Table\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Table\Column;
use SugarCraft\Table\Row;
use SugarCraft\Table\RowData;
use SugarCraft\Table\Table;

/**
 * The styleFunc type funnel (audit ST-23, finding 023): string,
 * SugarCraft\CellBuffer\Style and SugarCraft\Style\Style are the accepted
 * vocabulary; everything else throws naming the cell.
 */
final class TableStyleFuncFunnelTest extends TestCase
{
    private function table(int $rows = 1): Table
    {
        $data = [];
        for ($i = 0; $i < $rows; $i++) {
            $data[] = Row::new(RowData::from(['v' => 'r' . $i]));
        }

        return Table::fromColumns([Column::new('v', 'V', 10)])->withRows($data);
    }

    public function testDeclarativeStyleObjectRendersItsAttributes(): void
    {
        $view = $this->table()
            ->withStyleFunc(
                static fn (int $row, int $col, string $value): \SugarCraft\Style\Style =>
                    \SugarCraft\Style\Style::new()->bold()->fg('#ff0000')
            )
            ->view();

        // Canonicalised 24-bit output (the cheat-table parse path): bold
        // plus truecolour red must survive the flattening + re-parse, and
        // the zero colour channels must NOT be eaten as reset digits.
        $this->assertStringContainsString('38;2;255;0;0', $view);
        $this->assertStringContainsString('1;', $view, 'bold attribute rides the emitted SGR');
    }

    public function testEmptyDeclarativeStyleMeansNoStyle(): void
    {
        $blank = $this->table()
            ->withStyleFunc(static fn (): \SugarCraft\Style\Style => \SugarCraft\Style\Style::new())
            ->view();
        $plain = $this->table()->view();

        $this->assertSame($plain, $blank);
    }

    public function testGarbageReturnThrowsNamingTheCell(): void
    {
        $t = $this->table()->withStyleFunc(static fn (int $row, int $col, string $v): int => 42);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('styleFunc(0, 0) must return an ANSI SGR string or a Style object, got int');
        $t->view();
    }

    public function testForgottenReturnThrowsAsNull(): void
    {
        $t = $this->table()->withStyleFunc(static function (int $row, int $col, string $v): void {
        });

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('got null');
        $t->view();
    }

    public function testThrowCarriesCoordinatesOnLaterCells(): void
    {
        $t = $this->table(2)
            ->withStyleFunc(static fn (int $row, int $col): mixed => $row === 1 ? ['not', 'a', 'style'] : '');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('styleFunc(1, 0) must return an ANSI SGR string or a Style object, got array');
        $t->view();
    }

    public function testMultilinePathUsesTheSameFunnel(): void
    {
        $t = $this->table()
            ->withMultilineMode()
            ->withStyleFunc(static fn (): bool => true);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('got bool');
        $t->view();
    }

    public function testStringArmStillPassesThrough(): void
    {
        $styled = $this->table()
            ->withStyleFunc(static fn (): string => '31')
            ->view();

        // '31' is canonicalised through the ANSI16->24-bit oracle, not
        // echoed — the string arm passing through means PARSED, honoured.
        $this->assertStringContainsString('205;0;0', $styled);
    }

    /**
     * ST-05 (finding 066), valid-grammar regression guard: the multi-
     * parameter form the contract docblock promises must keep styling
     * byte-correct — bold and red compose into one opening SGR.
     */
    public function testMultiParameterGrammarStillStyles(): void
    {
        $styled = $this->table()
            ->withStyleFunc(static fn (): string => '1;31')
            ->view();

        // Red canonicalises to 38;2;205;0;0 and bold rides immediately
        // after it in the composed open — one contiguous run proves both
        // parameters survived the funnel + re-parse.
        $this->assertStringContainsString('38;2;205;0;0;1', $styled);
    }

    /**
     * ST-05 (finding 066), refusal arm: an already-rendered SGR sequence
     * is not the documented grammar. It used to pass through untouched and
     * collapse under parseAnsiToStyle's (int) casts to code 0 — a full
     * RESET, the cell losing every inherited style with no signal.
     */
    public function testEscapeWrappedStringThrowsNamingTheValue(): void
    {
        $t = $this->table()->withStyleFunc(static fn (): string => "\e[31m");

        $this->expectException(\InvalidArgumentException::class);
        // The value is echoed control-character-escaped (a raw ESC in the
        // message would itself open a terminal sequence).
        $this->expectExceptionMessage('styleFunc(0, 0) must return bare semicolon-separated SGR parameters (e.g. "1;31"), got "\033[31m"');
        $t->view();
    }

    /** ST-05 (finding 066): a style NAME is not SGR-parameter grammar either. */
    public function testStyleNameWordThrowsNamingTheValue(): void
    {
        $t = $this->table()->withStyleFunc(static fn (): string => 'bold');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('got "bold"');
        $t->view();
    }

    /**
     * ST-05: the zebra setters share this funnel (their docblocks promise
     * "the same shapes as the styleFunc funnel"), so the grammar is decided
     * once for the door, not per caller — the same character-class
     * rejection guards constructed stripe styles too.
     */
    public function testZebraDoorSharesTheGrammar(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('got "\033[31m"');
        $this->table()->withZebraStyleEven("\e[31m");
    }

    /** ST-05: bare stripe parameters keep flowing through the shared door. */
    public function testZebraDoorStillAcceptsBareParameters(): void
    {
        // withSelectable(false): the ST-19 law suppresses the stripe under
        // the cursor band, and the default table parks the cursor on row 0.
        $t = $this->table()->withSelectable(false)->withZebra()->withZebraStyleEven('30;47');

        $this->assertStringContainsString('38;2;0;0;0;48;2;229;229;229', $t->view());
    }
}
