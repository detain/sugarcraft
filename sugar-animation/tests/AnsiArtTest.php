<?php

declare(strict_types=1);

namespace SugarCraft\Animation\Tests;

use InvalidArgumentException;
use OutOfRangeException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SugarCraft\Animation\AnsiArt;
use SugarCraft\Animation\AnsiCell;
use SugarCraft\Animation\Decoder;

final class AnsiArtTest extends TestCase
{
    private const RESET = "\x1b[0m";

    /** Process-wide mb encoding as the suite found it (SA-A1, -032 pin). */
    private ?string $originalMbEncoding = null;

    protected function setUp(): void
    {
        $this->originalMbEncoding = mb_internal_encoding();
    }

    protected function tearDown(): void
    {
        if ($this->originalMbEncoding !== null) {
            mb_internal_encoding($this->originalMbEncoding);
        }
        parent::tearDown();
    }

    public function testNewCarriesGlyphAndSgrVerbatim(): void
    {
        $cell = AnsiCell::new('█', "\x1b[31m");
        self::assertSame('█', $cell->glyph);
        self::assertSame("\x1b[31m", $cell->sgr);
        self::assertSame('', AnsiCell::new('x')->sgr);
    }

    public function testStaticFileParsesRowsColumnsAndPerCellSgr(): void
    {
        $art = AnsiArt::fromString("\x1b[31mAB" . self::RESET . "\n\x1b[32mC" . self::RESET . "\n");

        self::assertSame(1, $art->frameCount());
        self::assertFalse($art->isAnimated());
        self::assertSame(2, $art->height());
        self::assertSame(2, $art->width());

        $cells = $art->frameCells(0);
        self::assertSame("\x1b[31m", $cells[0][0]->sgr);
        self::assertSame('A', $cells[0][0]->glyph);
        self::assertSame("\x1b[31m", $cells[0][1]->sgr, 'run stays active for the next glyph');
        self::assertSame('B', $cells[0][1]->glyph);
        self::assertSame("\x1b[32m", $cells[1][0]->sgr);
        self::assertSame('C', $cells[1][0]->glyph);
    }

    public function testResetAndBareResetNormaliseToEmptyPrefix(): void
    {
        $art = AnsiArt::fromString("\x1b[31mA" . self::RESET . "B\x1b[mC");

        $row = $art->frameCells(0)[0];
        self::assertSame("\x1b[31m", $row[0]->sgr);
        self::assertSame('', $row[1]->sgr, 'glyph after \\x1b[0m is default again');
        self::assertSame('', $row[2]->sgr, 'bare \\x1b[m is a reset too');
        self::assertSame('C', $row[2]->glyph);
    }

    public function testAnimatedFrameCountMatchesCursorUpHeaders(): void
    {
        $bytes = "\x1b[?25l"
            . "\x1b[31mA\x1b[32mB" . self::RESET . "\n"
            . "\x1b[2A\r\x1b[91ma\x1b[92mb" . self::RESET . "\n"
            . "\x1b[2A\r\x1b[33mz" . self::RESET . "\n"
            . "\x1b[?25h";
        $art = AnsiArt::fromString($bytes);

        self::assertSame(3, $art->frameCount());
        self::assertSame(3, substr_count($bytes, "\x1b[2A\r") + 1, 'frames = cursor-ups + frame 0');
        self::assertTrue($art->isAnimated());
        self::assertSame(1, $art->height());
        self::assertSame('a', $art->frameCells(1)[0][0]->glyph);
        self::assertSame("\x1b[91m", $art->frameCells(1)[0][0]->sgr);
        self::assertSame('z', $art->frameCells(2)[0][0]->glyph);
    }

    public function testCursorShowHideStrippedAnywhere(): void
    {
        $art = AnsiArt::fromString("\x1b[?25l\x1b[31mA" . self::RESET . "\x1b[?25h");
        self::assertSame('A', $art->frameCells(0)[0][0]->glyph);
        self::assertCount(1, $art->frameCells(0)[0]);
    }

    public function testRaggedRowsKeepNaturalLengths(): void
    {
        $art = AnsiArt::fromString("ABCDE\nXY\n");
        $cells = $art->frameCells(0);
        self::assertCount(5, $cells[0]);
        self::assertCount(2, $cells[1], 'short rows are not padded');
        self::assertSame(5, $art->width(), 'width is the max across rows');
    }

    public function testTruecolorAndBoxGlyphsParseCodepointWise(): void
    {
        $art = AnsiArt::fromString("\x1b[38;2;10;20;30m▄▀█");
        $row = $art->frameCells(0)[0];
        self::assertCount(3, $row, 'half-blocks are single cells (no clustering)');
        self::assertSame('▄▀█', $row[0]->glyph . $row[1]->glyph . $row[2]->glyph);
        self::assertSame("\x1b[38;2;10;20;30m", $row[0]->sgr);
    }

    public function testUnknownCsiAndStrayCarriageReturnDropped(): void
    {
        $art = AnsiArt::fromString("\x1b[2JA\x1b[H B\rC");
        $row = $art->frameCells(0)[0];
        self::assertSame(['A', ' ', 'B', 'C'], array_map(static fn (AnsiCell $c): string => $c->glyph, $row));
        self::assertSame('', $row[0]->sgr, 'erased-screen sequence does not become a cell prefix');
    }

    public function testEveryCsiFinalByteRangeIsDroppedNotLeakedAsGlyphs(): void
    {
        // Finals 0x5B-0x60 and 0x7B-0x7E ([ \ ] ^ _ ` { | } ~) sit outside the
        // old narrow drop class and used to leak their bodies as phantom glyph
        // cells; the widened class covers the full ECMA-48 range except SGR m.
        $sequences = [
            "\x1b[1[",   // 0x5B
            "\x1b[1\\",  // 0x5C
            "\x1b[1]",   // 0x5D
            "\x1b[1^",   // 0x5E
            "\x1b[1_",   // 0x5F
            "\x1b[1`",   // 0x60
            "\x1b[1{",   // 0x7B
            "\x1b[1|",   // 0x7C
            "\x1b[1}",   // 0x7D
            "\x1b[1~",   // 0x7E
        ];
        foreach ($sequences as $i => $seq) {
            $art = AnsiArt::fromString($seq . 'A');
            $row = $art->frameCells(0)[0];
            self::assertSame(['A'], array_map(static fn (AnsiCell $c): string => $c->glyph, $row), "CSI final {$seq} is dropped, not rendered (case {$i})");
            self::assertSame('', $row[0]->sgr, "dropped CSI final {$seq} carries no style");
        }
    }

    public function testOrphanEscapeDropped(): void
    {
        $art = AnsiArt::fromString("\x1bA");
        self::assertSame('A', $art->frameCells(0)[0][0]->glyph);
        self::assertCount(1, $art->frameCells(0)[0]);
    }

    public function testWellFormedOscSequencesDropped(): void
    {
        // BEL-terminated hyperlink OSCs (open + close) and an ST-terminated
        // window title: none of their printable payloads may re-enter the
        // model as phantom glyph cells.
        $art = AnsiArt::fromString("\x1b[31m\x1b]8;;https://example.com\x07A\x1b]8;;\x07B\x1b]0;title\x1b\\C");
        $row = $art->frameCells(0)[0];
        self::assertSame(
            ['A', 'B', 'C'],
            array_map(static fn (AnsiCell $c): string => $c->glyph, $row),
            'OSC payloads leak nothing; the active SGR run survives',
        );
        self::assertSame("\x1b[31m", $row[0]->sgr);
    }

    public function testTrailingPartialFrameStillCountsIfItRendersARow(): void
    {
        $art = AnsiArt::fromString("A\n\x1b[1A\rB");
        self::assertSame(2, $art->frameCount());
        self::assertSame('B', $art->frameCells(1)[0][0]->glyph);
    }

    public function testEmptyAndWhitespaceOnlyBytesThrow(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AnsiArt::fromString('');
    }

    public function testBlankLinesOnlyThrow(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AnsiArt::fromString("\n\n\n");
    }

    public function testFrameIndexOutOfRange(): void
    {
        $art = AnsiArt::fromString('A');
        $this->expectException(OutOfRangeException::class);
        $art->frameCells(1);
    }

    public function testNegativeFrameIndexOutOfRange(): void
    {
        $art = AnsiArt::fromString('A');
        $this->expectException(OutOfRangeException::class);
        $art->frameCells(-1);
    }

    public function testSgrTextOutOfRange(): void
    {
        $art = AnsiArt::fromString('A');
        $this->expectException(OutOfRangeException::class);
        $art->sgrText(5);
    }

    public function testSgrTextReEmitsOnlyStateTransitionsAndClosesRowsDefault(): void
    {
        $art = AnsiArt::fromString("\x1b[31mAB" . self::RESET . "\n\x1b[32mC" . self::RESET . "\n");
        // Same run collapses to one prefix; the post-run reset rides the row
        // tail, and the blob ends in an explicit reset.
        self::assertSame("\x1b[31mAB" . self::RESET . "\n\x1b[32mC" . self::RESET, $art->sgrText(0));
    }

    public function testSgrTextReparsesToIdenticalCells(): void
    {
        $bytes = "\x1b[?25l\x1b[31mA\x1b[0mB" . self::RESET . "\n\x1b[38;5;196m█▄" . self::RESET . "\n"
            . "\x1b[2A\r\x1b[92mX Y" . self::RESET . "\n\x1b[94mZ" . self::RESET . "\n\x1b[?25h";
        $art = AnsiArt::fromString($bytes);

        foreach ([0, 1] as $frame) {
            self::assertSame(
                self::cellsDump($art->frameCells($frame)),
                self::cellsDump(AnsiArt::fromString($art->sgrText($frame))->frameCells(0)),
                "frame {$frame} round-trips through sgrText",
            );
        }
    }

    // ---- cumulative SGR state (ECMA-48 whole-document carry) ----

    public function testStyleAccumulatesAcrossRunsWithinRow(): void
    {
        // ESC[B is a cursor-down CSI (dropped, state-neutral), then a plain
        // fg-only run: C must come back red-on-BLACK, bg untouched.
        $art = AnsiArt::fromString("\x1b[91;40mA\x1b[97m B\x1b[B\x1b[91mC");
        $row = $art->frameCells(0)[0];

        self::assertSame("\x1b[91;40m", $row[0]->sgr, 'A: red-on-black');
        self::assertSame("\x1b[97;40m", $row[2]->sgr, 'B: fg re-set, background SURVIVES the run');
        self::assertSame("\x1b[91;40m", $row[3]->sgr, 'C: fg re-set again, bg still inherited');
    }

    public function testStyleCarriesAcrossRowNewlinesAndFrames(): void
    {
        // Frame 0 never resets, so frame 1 (a cursor-up redraw) inherits the
        // carried bold+bg exactly like a terminal receiving \r + cursor-up.
        $bytes = "\x1b[1;40mA\nB\n"
            . "\x1b[2A\rC\x1b[31mD" . self::RESET . "\n";
        $art = AnsiArt::fromString($bytes);

        $f0 = $art->frameCells(0);
        self::assertSame("\x1b[1;40m", $f0[0][0]->sgr, 'bold + bg resolve together');
        self::assertSame("\x1b[1;40m", $f0[1][0]->sgr, 'style survives the newline into row 2');

        $f1 = $art->frameCells(1);
        self::assertSame("\x1b[1;40m", $f1[0][0]->sgr, 'frame 2 inherits bold and bg across the frame header');
        self::assertSame("\x1b[1;31;40m", $f1[0][1]->sgr, 'in-row run adds fg, keeps inherited attrs/bg');
    }

    public function testForegroundBackgroundDefaultsResetIndependently(): void
    {
        $art = AnsiArt::fromString("\x1b[31;44mA\x1b[39mB\x1b[49mC\x1b[0mD");
        $row = $art->frameCells(0)[0];

        self::assertSame("\x1b[31;44m", $row[0]->sgr);
        self::assertSame("\x1b[44m", $row[1]->sgr, '39 drops only the foreground');
        self::assertSame('', $row[2]->sgr, '49 then leaves full default');
        self::assertSame('', $row[3]->sgr, '0 after default stays default');
    }

    public function testTruecolorMidRowThenFullReset(): void
    {
        $art = AnsiArt::fromString("\x1b[38;2;10;20;30;48;2;1;2;3mA\x1b[0mB");
        $row = $art->frameCells(0)[0];

        self::assertSame("\x1b[38;2;10;20;30;48;2;1;2;3m", $row[0]->sgr, 'rgb fg before rgb bg, canonical order');
        self::assertSame('', $row[1]->sgr, 'ESC[0m mid-row clears both colours');
    }

    public function testIndexedColorFoldsToCanonicalPaletteForms(): void
    {
        // 38;5;n with n<16 canonicalises to the short 3X/9X/4X/10X code;
        // deeper indices keep the 38;5;n spelling.
        $art = AnsiArt::fromString("\x1b[38;5;9;48;5;4mA\x1b[0m\x1b[38;5;196mB");
        $row = $art->frameCells(0)[0];

        self::assertSame("\x1b[91;44m", $row[0]->sgr);
        self::assertSame("\x1b[38;5;196m", $row[1]->sgr);
    }

    public function testColonFormTruecolorSkipsTheColorspaceIdentifier(): void
    {
        // ITU T.416 colon syntax is 38:2:Cs:r:g:b (Cs usually empty) — the
        // colourspace byte is NOT red; reading it as the first component
        // lands every colon colour one slot early. A real emulator shows
        // rgb(12,34,56) for '38:2::12:34:56', canonicalised to the 38;2 form.
        $art = AnsiArt::fromString("\x1b[38:2::12:34:56mA\x1b[0m\x1b[48:2:0:8:9:10mB");
        $row = $art->frameCells(0)[0];
        self::assertSame("\x1b[38;2;12;34;56m", $row[0]->sgr, 'empty Cs skipped, triple taken from the next three sub-params');
        self::assertSame("\x1b[48;2;8;9;10m", $row[1]->sgr, 'the 48 colon path carries its own Cs byte too');
    }

    public function testColonFormNonEmptyColorspaceStillResolvesTheRemainingTriple(): void
    {
        // 38:2:Cs:R:G:B with an explicit Cs=1 → rgb(2,3,4), not rgb(1,2,3).
        $art = AnsiArt::fromString("\x1b[38:2:1:2:3:4mA");
        self::assertSame("\x1b[38;2;2;3;4m", $art->frameCells(0)[0][0]->sgr);
    }

    public function testColonIndexedKeepsDirectIndexAndShortColonRgbIsDropped(): void
    {
        // Colon kind 5 has NO colourspace slot — n is the index directly.
        // The 5-field colon rgb form '38:2:r:g:b' leaves the triple ambiguous
        // (is 1 the Cs or the red?) and is dropped whole, never re-read.
        $art = AnsiArt::fromString("\x1b[38:5:196mA\x1b[0m\x1b[38:2:1:2:3mB");
        $row = $art->frameCells(0)[0];
        self::assertSame("\x1b[38;5;196m", $row[0]->sgr);
        self::assertSame('', $row[1]->sgr, 'colon rgb requires the Cs slot: short form ignored');
    }

    public function testTruncatedExtendedColorConsumesTheRestOfTheParamList(): void
    {
        // 'ESC[38;5m' ends the parameters mid-colour-spec: terminals bind
        // every following value to the dropped 38 request, so the stray 5
        // must never resurface as a standalone blink code.
        $art = AnsiArt::fromString("\x1b[38;5mX");
        self::assertSame('', $art->frameCells(0)[0][0]->sgr, 'truncated colour applies nothing, not blink');

        // A prior run's bold survives; the 5 adds no second attribute.
        $art = AnsiArt::fromString("\x1b[1mY\x1b[38;5mZ");
        $row = $art->frameCells(0)[0];
        self::assertSame("\x1b[1m", $row[0]->sgr);
        self::assertSame("\x1b[1m", $row[1]->sgr, 'Y and Z share the bold-only style');

        // Consumption stops at the spec: codes AFTER a COMPLETE 38;5;n apply.
        $art = AnsiArt::fromString("\x1b[38;5;196;1mA");
        self::assertSame("\x1b[1;38;5;196m", $art->frameCells(0)[0][0]->sgr);
    }

    public function testCanonicalSerializationOrderIsStable(): void
    {
        // attrs ascending, then fg, then bg — one exact string, order-fixed.
        $art = AnsiArt::fromString("\x1b[44;9;107;4;97;1mA");
        self::assertSame("\x1b[1;4;9;97;107m", $art->frameCells(0)[0][0]->sgr);
    }

    public function testUnknownAndTruncatedSgrParamsIgnoredGracefully(): void
    {
        // 20 (fraktur) and 70 are unknown standalone codes: ignored. The
        // invalid extended-colour selector 9 in `38;9` binds the REST of the
        // parameter list to the dropped 38 request (terminal behaviour), so
        // neither the 9 (strikethrough) nor the 32 (green) is re-read as a
        // standalone code — the whole run applies nothing; state never corrupts.
        $art = AnsiArt::fromString("\x1b[20;70;38;9;32mA");
        self::assertSame('', $art->frameCells(0)[0][0]->sgr);
    }

    public function testSgrTextTransitionsResetBeforeWholeStateSwap(): void
    {
        // The source explicitly drops bold (ESC[0;32m), so B's whole-state
        // run must not repaint onto A's carried state: replay resets first.
        $art = AnsiArt::fromString("\x1b[1;31mA\x1b[0;32mB");
        self::assertSame("\x1b[1;31mA\x1b[0m\x1b[32mB\x1b[0m", $art->sgrText(0));
    }

    public function testFromFileRoundTrip(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ansiert') . '.ansi';
        file_put_contents($path, "\x1b[35mOK" . self::RESET . "\n");
        try {
            $art = AnsiArt::fromFile($path);
            self::assertSame('OK', $art->frameCells(0)[0][0]->glyph . $art->frameCells(0)[0][1]->glyph);
        } finally {
            @unlink($path);
        }
    }

    public function testFromFileMissingThrows(): void
    {
        $this->expectException(RuntimeException::class);
        AnsiArt::fromFile('/definitely/not/here/art.ansi');
    }

    public function testFromFileDirectoryThrows(): void
    {
        $this->expectException(RuntimeException::class);
        AnsiArt::fromFile(sys_get_temp_dir());
    }

    /** Deterministic structural dump for the round-trip comparison. */
    private static function cellsDump(array $rows): string
    {
        $out = [];
        foreach ($rows as $row) {
            $line = [];
            foreach ($row as $cell) {
                self::assertInstanceOf(AnsiCell::class, $cell);
                $line[] = $cell->sgr . "\0" . $cell->glyph;
            }
            $out[] = implode('|', $line);
        }

        return implode('/', $out);
    }

    public function testUnreadableArtFileRefusalCarriesTheHouseVoice(): void
    {
        $missing = sys_get_temp_dir() . '/anim-missing-' . uniqid() . '.ansi';
        try {
            AnsiArt::fromFile($missing);
            $this->fail('expected a RuntimeException refusal');
        } catch (RuntimeException $e) {
            // Locale-independent: every language starts with the ASCII brand
            // voice and interpolates the offending path.
            $this->assertStringStartsWith('sugar-animation', $e->getMessage());
            $this->assertStringContainsString($missing, $e->getMessage());
        }
    }

    /**
     * M-09 / SA-D1: art files share the Decoder::MAX_INPUT_BYTES ceiling —
     * the refusal now rides the bounded read (length actually seen, cap + 1
     * headroom), so a growing file cannot slip the old stat-then-slurp gap;
     * a sparse allocation over the line still never reaches the parser.
     */
    public function testOversizedArtFileIsRefusedByTheBoundedRead(): void
    {
        $path = sys_get_temp_dir() . '/anim-huge-' . uniqid() . '.ansi';
        $handle = fopen($path, 'wb');
        $this->assertIsResource($handle);
        $this->assertTrue(ftruncate($handle, Decoder::MAX_INPUT_BYTES + 1));
        fclose($handle);
        try {
            AnsiArt::fromFile($path);
            $this->fail('expected a RuntimeException refusal');
        } catch (RuntimeException $e) {
            $this->assertSame(
                'sugar-animation: file is too large (maximum 64 MiB)',
                $e->getMessage()
            );
        } finally {
            @unlink($path);
        }
    }

    // ---------------------------------------------------------------- SA-A1

    /**
     * SA-A1 (-031): hostile ESC[-led sequences must be consumed as whole
     * sequences. The widened ECMA-48 grammars carry parameter/intermediate
     * interleaving, and an unclassifiable `ESC[` run is consumed through its
     * first final byte (or end of row) — in no case may a sequence body
     * re-enter the model as phantom glyph cells.
     */
    public function testHostileCsiSequencesAreConsumedWholeNotLeakedAsGlyphs(): void
    {
        $cases = [
            // Out-of-range colour triple with a NEGATIVE component: the
            // '-' (0x2D) used to break the narrow parameter class and leak
            // the remainder as ~15 glyph cells; now one SGR run, clamped.
            "\x1b[38;2;999;-5;300m" => "\x1b[38;2;255;5;255m",
            // ECMA-48 intermediate interleaved with parameters: consumed as
            // SGR 1;5 with the space ignored, exactly like a terminal.
            "\x1b[1 ;5m"            => "\x1b[1;5m",
            // A stray DEL mid-sequence matches no grammar at all; the CSI
            // fallback consumes it through the 'm' final — dropped, state
            // untouched.
            "\x1b[1\x7f2m"          => '',
        ];
        foreach ($cases as $seq => $expectSgr) {
            $art = AnsiArt::fromString('A' . $seq . 'B');
            $row = $art->frameCells(0)[0];
            self::assertSame(
                ['A', 'B'],
                array_map(static fn (AnsiCell $c): string => $c->glyph, $row),
                "sequence {$seq} yields its two glyph cells and nothing else",
            );
            self::assertSame('', $row[0]->sgr, 'the run before the sequence stays default');
            self::assertSame($expectSgr, $row[1]->sgr, "the sequence resolves to {$expectSgr} for the cell after it");
        }
    }

    /**
     * SA-A1 (-031): the consume-through-final rule is scoped to the row —
     * an unterminated CSI swallows the remainder of ITS row, and the next
     * row still parses (frames are row-delimited before escape grammar is).
     */
    public function testUnterminatedCsiSwallowsOnlyItsOwnRow(): void
    {
        $art = AnsiArt::fromString("A\x1b[1\nB");
        $rows = $art->frameCells(0);
        self::assertCount(2, $rows);
        self::assertSame(['A'], array_map(static fn (AnsiCell $c): string => $c->glyph, $rows[0]));
        self::assertSame(['B'], array_map(static fn (AnsiCell $c): string => $c->glyph, $rows[1]));
    }

    /**
     * SA-A1 (-014): the cell budget is the value the README documents — a
     * silent widening or narrowing reddens here instead of loosening the
     * bomb guard at runtime.
     */
    public function testTheCellBudgetIsPinnedAtItsDocumentedValue(): void
    {
        self::assertSame(200_000, AnsiArt::MAX_CELLS);
    }

    /**
     * SA-A1 (-014): an input whose expansion crosses the cell budget is
     * refused MID-WALK — the probe is a bounded-memory proof: the refusal
     * must arrive while residency still sits near the cap, not after the
     * grid has materialised (pre-fix, 8 MB here grew to 1.24 GB of cells).
     */
    public function testExpandingInputIsRefusedMidWalkWithinABoundedMemoryEnvelope(): void
    {
        $bytes = str_repeat(str_repeat('A', 1000) . "\n", intdiv(AnsiArt::MAX_CELLS, 1000) + 1);
        $before = memory_get_usage();
        try {
            AnsiArt::fromString($bytes);
            self::fail('expected the cell budget to refuse the expansion mid-walk');
        } catch (RuntimeException $e) {
            $growth = memory_get_usage() - $before;
            self::assertSame(
                'sugar-animation: too many cells (maximum ' . AnsiArt::MAX_CELLS . ' cells)',
                $e->getMessage(),
            );
            // The 200k-cell refusal costs well under a fifth of the 1.24 GB
            // the guard prevents; an unbounded walk cannot pass this door.
            self::assertLessThan(150 * 1024 * 1024, $growth, 'the walk refuses before the grid multiplies');
        }
    }

    /**
     * SA-A1 (-014): the resident-bytes ceiling the class README promises for
     * fromString is enforced before the walk — skipping fromFile() cannot
     * steer around the line.
     */
    public function testTheByteCeilingIsEnforcedOnResidentStringInput(): void
    {
        $bytes = str_repeat('A', Decoder::MAX_INPUT_BYTES + 1);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'sugar-animation: .ansi input too large (maximum ' . Decoder::humanBytes(Decoder::MAX_INPUT_BYTES) . ')'
        );
        AnsiArt::fromString($bytes);
    }

    /**
     * SA-A1 (-032): the tokenizer pins UTF-8 explicitly — a host that
     * switched mb_internal_encoding must not make cells split by bytes.
     * The switched encoding is restored in tearDown, never in-test.
     */
    public function testTokenizerSplitsUtf8CodepointsUnderASwitchedInternalEncoding(): void
    {
        mb_internal_encoding('ISO-8859-1');
        $art = AnsiArt::fromString("caf\u{00E9}");
        $glyphs = [];
        foreach ($art->frameCells(0)[0] as $cell) {
            $glyphs[] = $cell->glyph;
        }
        self::assertSame(['c', 'a', 'f', "\u{00E9}"], $glyphs);
        self::assertSame(4, $art->width());
    }

    /**
     * SA-A1 (-021): the 4 MiB probe — a run far past the cell budget is
     * refused at the mb_strlen-first door before its glyph array is
     * materialised, so the pre-refusal peak stays near the resident input
     * instead of scaling with the run (pre-fix: 222 MiB peak over a ~10 MiB
     * baseline; the refusal itself is the same -014 exception).
     */
    public function testOversizedRunIsRefusedBeforeItsGlyphArrayIsAllocated(): void
    {
        $bytes = str_repeat('a', 4 * 1024 * 1024);
        $baseline = memory_get_usage();
        memory_reset_peak_usage();
        try {
            AnsiArt::fromString($bytes);
            self::fail('expected the cell budget to refuse the oversized run');
        } catch (RuntimeException $e) {
            self::assertSame(
                'sugar-animation: too many cells (maximum ' . AnsiArt::MAX_CELLS . ' cells)',
                $e->getMessage(),
            );
            $growth = memory_get_peak_usage(true) - $baseline;
            // A handful of linear copies of the already-resident 4 MiB
            // input (clean/split/explode/run slice) is the honest ceiling;
            // the 4-million-element split array that used to sit between
            // them and the refusal is gone.
            self::assertLessThan(48 * 1024 * 1024, $growth, 'pre-refusal allocation stays bounded');
        }
    }

    /**
     * SA-A1 (-021): the door screen counts UTF-8 codepoints, not bytes — a
     * multi-byte document inside the budget parses, and one past it meets
     * the cell-budget refusal (SA-S14: its own key, cells named as cells).
     * A byte screen would falsely refuse the first.
     */
    public function testTheDoorScreenCountsCodepointsNotBytes(): void
    {
        $art = AnsiArt::fromString(str_repeat("\u{00E9}", AnsiArt::MAX_CELLS - 1));
        self::assertSame(AnsiArt::MAX_CELLS - 1, $art->width());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'sugar-animation: too many cells (maximum ' . AnsiArt::MAX_CELLS . ' cells)'
        );
        AnsiArt::fromString(str_repeat("\u{00E9}", AnsiArt::MAX_CELLS + 1));
    }

    // ---------------------------------------------------------------- SA-S27
    // (wire robustness: private-parameter SGR drop, declared-H check,
    //  codepoint-boundary pin, truncated OSC drop)

    /**
     * SA-S27 (-008): an ECMA-48 private-parameter byte (`< = > ?`, 0x3C-0x3F)
     * inside an SGR run marks a private sequence a real terminal ignores. The
     * widened SGR scan class lets these bytes reach applySgr, where the old
     * keep-filter (ord >= 0x30) admitted them and intval coerced `?` to code 0
     * — a full style reset. The whole run must now drop WITHOUT touching the
     * cumulative state, exactly like the OTHER_CSI drop.
     */
    public function testPrivateParameterSgrRunIsDroppedWithoutStateChange(): void
    {
        // The seat's discriminating pin: the private `ESC[<1m` run must not
        // erase the carried `1;31` — B keeps base-red.
        $art = AnsiArt::fromString("\x1b[1;31mA\x1b[<1mB");
        $row = $art->frameCells(0)[0];
        self::assertSame(['A', 'B'], array_map(static fn (AnsiCell $c): string => $c->glyph, $row));
        self::assertSame("\x1b[1;31m", $row[0]->sgr, 'A opens the red run');
        self::assertSame("\x1b[1;31m", $row[1]->sgr, 'B survives the private-parameter run untouched');

        // `?` (DEC private) is the same story; a real run AFTER the dropped one
        // still applies, proving the drop is state-neutral, not a halt.
        $art = AnsiArt::fromString("\x1b[1;31mA\x1b[?5mB\x1b[32mC");
        $row = $art->frameCells(0)[0];
        self::assertSame("\x1b[1;31m", $row[1]->sgr, 'B keeps the red past the dropped ?-run');
        // The green run applies over the carried bold (cumulative state), which
        // proves the dropped `?-run` was state-neutral rather than a reset.
        self::assertSame("\x1b[1;32m", $row[2]->sgr, 'the green run after the dropped private sequence applies');
    }

    /**
     * SA-S27 (-052): a redraw header declares the full height H it is about to
     * repaint; a frame that paints MORE rows than H overflows the box a
     * consumer draws by height(), so it is refused at parse with a typed,
     * Lang-keyed refusal.
     */
    public function testRedrawFrameOverpaintingDeclaredHeightIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sugar-animation: redraw frame declares 1 rows but paints 2');
        // frame 0 is 2 rows tall; the redraw declares H=1 yet paints 2 rows.
        AnsiArt::fromString("A\nB\n\x1b[1A\rC\nD\n");
    }

    /**
     * SA-S27 (-052): the refusal is directional — a partial repaint (fewer rows
     * than the declared H) is the corpus's own behaviour and must still parse.
     */
    public function testPartialRedrawUnderDeclaredHeightIsTolerated(): void
    {
        // frame 0 is 2 rows; the redraw declares H=3 but paints 2 (<= H).
        $art = AnsiArt::fromString("A\nB\n\x1b[3A\rC\nD\n");
        self::assertSame(2, $art->frameCount());
        self::assertSame(2, $art->height());
    }

    /**
     * SA-S27 (-052): the check is not only against the header's own H — a
     * generous H cannot license a redraw to overflow frame 0, because frame 0's
     * row count IS the height() box consumers draw by.
     */
    public function testRedrawFrameOverflowingFrameZeroHeightIsRefusedEvenUnderAGenerousH(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sugar-animation: redraw frame declares 1 rows but paints 2');
        // H=9 is generous, but frame 0 is a single row.
        AnsiArt::fromString("A\n\x1b[9A\rB\nC\n");
    }

    /**
     * SA-S27 (-053): the codepoint-per-cell model is the class's intent, not an
     * accident — width() counts codepoints, so a wide CJK picture reports its
     * cell count (4), not the 8 columns a terminal paints. Nailed as intent;
     * glyph-width pairing with sugar-core Width is the host's job.
     */
    public function testCodepointWidthIsPinnedAsIntent(): void
    {
        $art = AnsiArt::fromString("\u{6F22}\u{5B57}\u{6F22}\u{5B57}");
        self::assertSame(4, $art->width(), 'one cell per codepoint: 4 cells for a 4-glyph string');
        self::assertSame(4, count($art->frameCells(0)[0]), 'four cells, no grapheme clustering');
    }

    /**
     * SA-S27 (-054): a terminated OSC drops its payload and the glyphs after it
     * survive; an UNTERMINATED OSC (no BEL/ST before row end) now drops from
     * `]` to the end of its row, so its payload never re-enters as art glyphs.
     * The two truncation shapes are discriminated: only the terminated one lets
     * the same row continue, and the next row survives in both.
     */
    public function testUnterminatedOscDropsToRowEnd(): void
    {
        // Terminated: BEL closes the OSC, so B is a real cell on the same row.
        $art = AnsiArt::fromString("A\x1b]0;t\x07B");
        $row = $art->frameCells(0)[0];
        self::assertSame(['A', 'B'], array_map(static fn (AnsiCell $c): string => $c->glyph, $row), 'terminated OSC payload is dropped, B survives');

        // Unterminated: no terminator reaches the row end, so `]0;t` is dropped
        // to the row end (it never leaks as glyphs) and the next row survives.
        $art = AnsiArt::fromString("A\x1b]0;t\nrest");
        $rows = $art->frameCells(0);
        self::assertSame(['A'], array_map(static fn (AnsiCell $c): string => $c->glyph, $rows[0]), 'unterminated OSC swallows the rest of its row');
        self::assertSame(['r', 'e', 's', 't'], array_map(static fn (AnsiCell $c): string => $c->glyph, $rows[1]), 'the following row still parses');

        // A bare ESC inside the payload (the OSC scan rejects it) is the second
        // truncation shape: it too drops to the row end, not re-entering.
        $art = AnsiArt::fromString("A\x1b]0;t\x1bXrest");
        $row = $art->frameCells(0)[0];
        self::assertSame(['A'], array_map(static fn (AnsiCell $c): string => $c->glyph, $row), 'bare-ESC-in-payload OSC drops to row end too');
    }
}
