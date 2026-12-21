<?php

declare(strict_types=1);

namespace SugarCraft\Toast\Tests;

use SugarCraft\Core\Util\Color;
use SugarCraft\Toast\{Alert, Overflow, Position, SymbolSet, Toast, ToastType};
use PHPUnit\Framework\TestCase;

/**
 * Coverage for the additive per-alert bg/fg/border colour styling on the
 * Toast renderer (W18 foundation for the sugar-dashboard toast migration).
 *
 * The plain (colour-less) render path MUST stay byte-identical to the
 * pre-styling behaviour — proven by comparing a push()'d bare Alert to the
 * existing alert() path.
 */
final class ToastStyledRenderTest extends TestCase
{
    private const BG     = '#1E3A5F'; // 30, 58, 95
    private const FG     = '#E5E7EB'; // 229, 231, 235
    private const BORDER = '#3B82F6'; // 59, 130, 246

    private function bg(): string
    {
        return \str_repeat("line\n", 12);
    }

    private function styledAlert(): Alert
    {
        return (new Alert(ToastType::Info, 'Styled message'))
            ->withBackgroundColor(Color::hex(self::BG))
            ->withForegroundColor(Color::hex(self::FG))
            ->withBorderColor(Color::hex(self::BORDER));
    }

    // ─── Styled render emits truecolor SGR ──────────────────────────────

    public function testStyledAlertEmitsBackgroundFillSgr(): void
    {
        $out = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->push($this->styledAlert())
            ->view($this->bg(), 80, 12);

        // #1E3A5F background → SGR 48;2;30;58;95
        $this->assertStringContainsString('48;2;30;58;95', $out);
    }

    public function testStyledAlertEmitsBorderColourSgr(): void
    {
        $out = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->push($this->styledAlert())
            ->view($this->bg(), 80, 12);

        // #3B82F6 border → SGR 38;2;59;130;246 on the box glyphs
        $this->assertStringContainsString('38;2;59;130;246', $out);
    }

    public function testStyledAlertEmitsForegroundTextSgr(): void
    {
        $out = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->push($this->styledAlert())
            ->view($this->bg(), 80, 12);

        // #E5E7EB text → SGR 38;2;229;231;235 on the message text
        $this->assertStringContainsString('38;2;229;231;235', $out);
    }

    public function testStyledAlertKeepsIconSeverityColour(): void
    {
        // Info icon renders red-free but coloured (SGR 34 → truecolor);
        // the icon must retain its own colour, not be overwritten by fg.
        // Toast::ansiColorToRgb indexes sugar-core Color::ANSI16_RGB, so
        // 34 (slot 4) → #0000EE "blue2" → 38;2;0;0;238.
        $out = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->push($this->styledAlert())
            ->view($this->bg(), 80, 12);

        $this->assertStringContainsString('38;2;0;0;238', $out);
    }

    // ─── Unstyled render stays byte-identical ───────────────────────────

    public function testUnstyledPushRendersByteIdenticalToAlertPath(): void
    {
        $viaPush = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->push(new Alert(ToastType::Info, 'Plain message'))
            ->view($this->bg(), 80, 12);

        $viaAlert = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->info('Plain message')
            ->view($this->bg(), 80, 12);

        $this->assertSame($viaAlert, $viaPush);
    }

    public function testUnstyledRenderEmitsNoBackgroundFill(): void
    {
        $out = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->push(new Alert(ToastType::Info, 'Plain message'))
            ->view($this->bg(), 80, 12);

        // No background colour set ⇒ no 48;2;… (bg) SGR anywhere.
        $this->assertStringNotContainsString('48;2;', $out);
    }

    // ─── Alert colour withers: immutability + propagation ───────────────

    public function testWithBackgroundColorIsImmutable(): void
    {
        $original = new Alert(ToastType::Info, 'msg');
        $styled = $original->withBackgroundColor(Color::hex('#112233'));

        $this->assertNotSame($original, $styled);
        $this->assertNull($original->backgroundColor);
        $this->assertInstanceOf(Color::class, $styled->backgroundColor);
        $this->assertSame('#112233', $styled->backgroundColor->toHex());
        $this->assertSame('msg', $styled->message);
    }

    public function testWithForegroundColorIsImmutable(): void
    {
        $original = new Alert(ToastType::Info, 'msg');
        $styled = $original->withForegroundColor(Color::hex('#445566'));

        $this->assertNotSame($original, $styled);
        $this->assertNull($original->foregroundColor);
        $this->assertSame('#445566', $styled->foregroundColor->toHex());
    }

    public function testWithBorderColorIsImmutable(): void
    {
        $original = new Alert(ToastType::Info, 'msg');
        $styled = $original->withBorderColor(Color::hex('#778899'));

        $this->assertNotSame($original, $styled);
        $this->assertNull($original->borderColor);
        $this->assertSame('#778899', $styled->borderColor->toHex());
    }

    public function testColourWithersDoNotClobberEachOther(): void
    {
        $alert = (new Alert(ToastType::Info, 'msg'))
            ->withBackgroundColor(Color::hex('#010101'))
            ->withForegroundColor(Color::hex('#020202'))
            ->withBorderColor(Color::hex('#030303'));

        $this->assertSame('#010101', $alert->backgroundColor->toHex());
        $this->assertSame('#020202', $alert->foregroundColor->toHex());
        $this->assertSame('#030303', $alert->borderColor->toHex());
    }

    public function testExistingWithersPreserveColours(): void
    {
        // withProgress/withActions/withExpiry must carry the new colour
        // fields forward — regression guard for the propagation edits.
        $alert = (new Alert(ToastType::Info, 'msg'))
            ->withBackgroundColor(Color::hex('#0A0B0C'))
            ->withProgress(0.5)
            ->withActions([])
            ->withExpiry(10.0);

        $this->assertNotNull($alert->backgroundColor);
        $this->assertSame('#0a0b0c', $alert->backgroundColor->toHex());
        $this->assertSame(0.5, $alert->progress);
        $this->assertNotNull($alert->expiresAt);
    }

    public function testNullColourWitherClearsFill(): void
    {
        $alert = (new Alert(ToastType::Info, 'msg'))
            ->withBackgroundColor(Color::hex('#0A0B0C'))
            ->withBackgroundColor(null);

        $this->assertNull($alert->backgroundColor);
    }

    // ─── push() honours queue policy ────────────────────────────────────

    public function testPushHonoursConfiguredDuration(): void
    {
        $t = Toast::new(50)
            ->withDuration(5.0)
            ->push(new Alert(ToastType::Info, 'msg'));

        $queue = $this->queueOf($t);
        $this->assertCount(1, $queue);
        $this->assertNotNull($queue[0]->expiresAt);
    }

    public function testPushAppliesDropOldestOverflow(): void
    {
        $t = Toast::new(50)
            ->withMaxConcurrent(2)
            ->withOverflow(Overflow::DropOldest)
            ->push(new Alert(ToastType::Info, 'one'))
            ->push(new Alert(ToastType::Info, 'two'))
            ->push(new Alert(ToastType::Info, 'three'));

        $queue = $this->queueOf($t);
        $this->assertCount(2, $queue);
        $this->assertSame('two', $queue[0]->message);
        $this->assertSame('three', $queue[1]->message);
    }

    /** @return list<Alert> */
    private function queueOf(Toast $t): array
    {
        $ref = (new \ReflectionClass($t))->getProperty('queue');
        $ref->setAccessible(true);
        return $ref->getValue($t);
    }

    public function testBlankParagraphEmitsOneSpacerRow(): void
    {
        // finding 059: "First\n\nSecond" used to weld into two rows,
        // silently deleting the layout the host authored.
        $toast = Toast::new(30)->alert(ToastType::Info, "First\n\nSecond");
        $rows = \explode("\n", $toast->view('bg', 40, 6));

        $first = null;
        $second = null;
        foreach ($rows as $i => $row) {
            if (\str_contains($row, 'First')) {
                $first = $i;
            }
            if (\str_contains($row, 'Second')) {
                $second = $i;
            }
        }
        $this->assertNotNull($first, 'First row must render');
        $this->assertNotNull($second, 'Second row must render');
        $this->assertSame(2, $second - $first, 'exactly one spacer row between paragraphs');
        $this->assertSame('', \trim((string) $this->innerCells($rows[$first + 1])), 'the middle row is empty content');
    }

    public function testOversizedStyledWordKeepsEveryCellStrippedOfStyle(): void
    {
        // finding 029 carve-out: style on an oversized word degrades to
        // plain cells, but EVERY cell survives - the strlen() walk runs on
        // ANSI-free bytes so chunks stay byte prefixes (the pre-fix walker
        // lost cells at every boundary while trying to carry the style).
        $word = 'SUPER_CALIFRAGILISTICALLY_EXCELISPUSHOVER';
        $toast = Toast::new(20)->alert(ToastType::Info, "\x1b[1m{$word}\x1b[0m end");
        $rows = \explode("\n", $toast->view('bg', 40, 8));

        $content = '';
        foreach ($rows as $row) {
            if (!\str_starts_with($row, "\u{2502}")) {
                continue;
            }
            $inner = $this->innerCells($row);
            if ($inner === null) {
                continue;
            }
            $this->assertStringNotContainsString("\x1b[1m", $row, 'the carve-out strips style, never half-emits it');
            // SGR-stripped, icon-stripped visible cells.
            $clean = \preg_replace('/\x1b\[[0-9;]*m/', '', $inner) ?? $inner;
            $content .= \trim(\preg_replace('/^\x{2139}/u', '', $clean) ?? '');
        }
        // Chunks join WITHOUT a space; the following word re-joins the last
        // chunk row when it fits. Compare space-free visible text so lost or
        // duplicated cells anywhere in the walk fail loud (pre-fix the
        // byte-offset drift ate cells at every styled boundary).
        $this->assertSame(
            $word . 'end',
            \str_replace(' ', '', $content),
            'every cell of the oversized word survives across chunks, then the next word'
        );
    }

    public function testSingleTrailingNewlineIsDroppedNotSpaced(): void
    {
        // mirrors splitLines(): one trailing newline is line noise, not an
        // authored spacer; the paragraph arms above keep genuine blanks.
        $toast = Toast::new(30)->alert(ToastType::Info, "First\n");
        $rows = \explode("\n", $toast->view('bg', 40, 6));
        foreach ($rows as $i => $row) {
            if (\str_contains($row, 'First')) {
                $this->assertStringStartsWith("\u{2570}", $rows[$i + 1], 'box closes directly after the single content row - no authored spacer from a bare trailing newline');
                return;
            }
        }
        $this->fail('First row must render');
    }

    // ─── Title row + per-alert icon override (finding 017) ───────────────

    public function testSetTitlePaintsBoldHeaderRowAndMessageRidesBelow(): void
    {
        $out = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->push((new Alert(ToastType::Info, 'plain body'))->withTitle('Deploy'))
            ->view($this->bg(), 80, 12);

        // The title renders inside the box and the message keeps its own row.
        $this->assertStringContainsString('Deploy', $out);
        $this->assertStringContainsString('plain body', $out);

        // The bold row sits ABOVE the message row.
        $titleRow = $bodyRow = -1;
        foreach (\explode("\n", $out) as $i => $line) {
            if ($titleRow < 0 && \str_contains($line, 'Deploy')) {
                $titleRow = $i;
            }
            if ($bodyRow < 0 && \str_contains($line, 'plain body')) {
                $bodyRow = $i;
            }
        }
        $this->assertGreaterThan(-1, $titleRow, 'title row must render');
        $this->assertGreaterThan($titleRow, $bodyRow, 'message rides a row below the title');

        // The title carries the bold SGR on the wire (the grid repack emits
        // the packed 0;1 form) and the message row does not.
        $this->assertStringContainsString("\x1b[0;1mDeploy", $out);
        $this->assertStringNotContainsString("\x1b[0;1mplain", $out);
    }

    public function testUnsetTitleRendersByteIdenticalToPlainAlert(): void
    {
        // The BC law: null title = today's bytes. No title field set, an
        // explicit withTitle(null), and the bare untitled Alert must all
        // render the same frame.
        $plain = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->push(new Alert(ToastType::Info, 'Styled message'))
            ->view($this->bg(), 80, 12);

        $explicitNull = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->push((new Alert(ToastType::Info, 'Styled message'))->withTitle(null))
            ->view($this->bg(), 80, 12);

        $this->assertSame($plain, $explicitNull);
    }

    public function testIconOverrideWinsOverTheTypeGlyph(): void
    {
        // Info's Unicode glyph is 'ℹ'; the override must paint in its place
        // and the inherited glyph must vanish from the frame.
        $out = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->push((new Alert(ToastType::Info, 'msg'))->withIcon('◆'))
            ->view($this->bg(), 80, 12);

        $this->assertStringContainsString('◆', $out);
        $this->assertStringNotContainsString('ℹ', $out);
    }

    public function testNullIconOverrideKeepsTheTypeGlyph(): void
    {
        $out = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->push((new Alert(ToastType::Info, 'msg'))->withIcon(null))
            ->view($this->bg(), 80, 12);

        $this->assertStringContainsString('ℹ', $out);
    }

    public function testIconOverrideRidesTheSeverityColourRun(): void
    {
        // The override replaces the GLYPH, not the severity channel: Info's
        // colour (SGR 34 → truecolor 38;2;0;0;238, as
        // testStyledAlertKeepsIconSeverityColour establishes) must still be
        // painted — the icon cell keeps its own colour.
        $out = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->push((new Alert(ToastType::Info, 'msg'))->withIcon('◆'))
            ->view($this->bg(), 80, 12);

        $this->assertStringContainsString('◆', $out);
        $this->assertStringContainsString('38;2;0;0;238', $out);
    }

    public function testTitledHeaderFeedsTheAccessibleWordChannel(): void
    {
        // withAccessibleText() puts the severity word on the header row; the
        // title row IS the header, so word + title must ride the same line.
        $out = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->withAccessibleText()
            ->push((new Alert(ToastType::Warning, 'body text'))->withTitle('Heads up'))
            ->view($this->bg(), 80, 12);

        $stripped = (string) \preg_replace('/\x1b\[[0-9;?]*[ -\/]*[@-~]/', '', $out);
        $headerLine = '';
        foreach (\explode("\n", $stripped) as $line) {
            if (\str_contains($line, 'Heads')) {
                $headerLine = $line;
                break;
            }
        }
        $this->assertMatchesRegularExpression('/⚠.*Warning.*Heads/', $headerLine);
        $this->assertStringContainsString('body text', $stripped);
    }

    public function testBorderColourMatchesFramePositionNotMessageRunes(): void
    {
        // sugar-toast-028 (st-S15): the border-colour leg used to identify
        // chrome by RUNE membership. Under SymbolSet::Ascii the chrome runes
        // ARE '-' and '|', so a hyphen or pipe inside the message was painted
        // with the border colour. Border colour now matches the frame by
        // POSITION (grid row 0/last, col 0/last); interior cells keep the
        // foreground colour whatever they spell.
        $alert = (new Alert(ToastType::Info, 'alpha bravo charlie-delta|echo'))
            ->withForegroundColor(Color::hex(self::FG))
            ->withBorderColor(Color::hex(self::BORDER));

        $out = Toast::new(50)
            ->withPosition(Position::TopLeft)
            ->withSymbolSet(SymbolSet::Ascii)
            ->push($alert)
            ->view($this->bg(), 80, 12);

        $rows = \explode("\n", $out);
        $messageRow = null;
        foreach ($rows as $row) {
            if (\str_contains($row, 'charlie')) {
                $messageRow = $row;
                break;
            }
        }
        $this->assertNotNull($messageRow, 'message row must render');

        // Message-styled: the word survives inside ONE foreground run —
        // pre-fix every '-'/'|' split it into border-coloured single cells.
        $this->assertStringContainsString(
            "\x1b[0;38;2;229;231;235m alpha bravo charlie-delta|echo",
            $messageRow,
            'hyphen/pipe inside the message must stay foreground-styled',
        );

        // Chrome still border-styled: the side wall opening the message row
        // and the top frame row carry the border colour.
        $this->assertStringStartsWith("\x1b[0;38;2;59;130;246m|", $messageRow);
        $this->assertStringStartsWith("\x1b[0;38;2;59;130;246m+", $rows[0]);
    }

    // ─── SGR output-shape pin: O(rows), never O(cells) (finding 049) ────

    public function testStyledFrameSgrEscapesScaleWithRowsNotCells(): void
    {
        // sugar-toast-049 (st-S34): the styled frame must emit SGR runs
        // per row, never per cell. Measured at the tip: a fully styled
        // 60-row x 70-col frame carries 239 escapes - 4 per content row,
        // 7 on the bold title row, 2 on each border row. The ceiling
        // 4*rows + 16 keeps that constant honest: legit evolution (an
        // extra run somewhere) survives, a per-cell renderer (~68 escapes
        // per row) reddens instantly. This lib-side pin is the guard that
        // lets sugar-dashboard drop its consumer-side coalesceSgr() pass.
        $lines = [];
        for ($i = 1; $i <= 57; $i++) {
            $lines[] = \sprintf('row %02d alpha bravo charlie delta echo', $i);
        }
        $alert = (new Alert(ToastType::Info, \implode("\n", $lines)))
            ->withTitle('Styled header')
            ->withBackgroundColor(Color::hex(self::BG))
            ->withForegroundColor(Color::hex(self::FG))
            ->withBorderColor(Color::hex(self::BORDER));

        $background = \str_repeat("background line\n", 62);
        $toast = Toast::new(68)
            ->withPosition(Position::TopLeft)
            ->push($alert);

        $out = $toast->view($background, 70, 62);
        $frame = $toast->frame($background, 70, 62);
        $this->assertNotNull($frame, 'the styled alert must render a frame');
        $rows = \count($frame->boxLines());
        $this->assertSame(60, $rows, 'the pin measures a 60-row frame');

        $escapes = (int) \preg_match_all('/\x1b\[[0-9;]*m/', $out);
        $this->assertLessThanOrEqual(
            4 * $rows + 16,
            $escapes,
            'SGR output shape must scale with rows, not cells',
        );
        // The ceiling must not go vacuous: every row still carries style
        // runs, so a renderer that silently dropped the styling (and with
        // it the escapes) cannot pass on the max arm alone.
        $this->assertGreaterThanOrEqual(
            $rows,
            $escapes,
            'the frame stays fully styled',
        );
    }

    /** The text between the first and second box wall of a content row. */
    private function innerCells(string $row): ?string
    {
        $wall = "\u{2502}";
        if (!\str_starts_with($row, $wall)) {
            return null;
        }
        $rest = \substr($row, \strlen($wall));
        $end = \strpos($rest, $wall);
        return $end === false ? null : \substr($rest, 0, $end);
    }
}
