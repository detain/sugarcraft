<?php

declare(strict_types=1);

namespace SugarCraft\Flexbox\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SugarCraft\Flexbox\Flex\Align;
use SugarCraft\Flexbox\Table\{Column, Table};

/**
 * Tests for Column formatting, sanitization, and style validation.
 */
final class ColumnTest extends TestCase
{
    // ---- format() --------------------------------------------------------

    public function testFormatReturnsOriginalWhenNoFormatter(): void
    {
        $col = Column::make('Name', 10);
        $this->assertSame('Alice', $col->format('Alice', 0));
    }

    public function testFormatterArrayAnswerRefusesByNameNotBySilentArrayCast(): void
    {
        $col = Column::make('Data', 8)->withFormatter(static fn (string $v): array => [$v]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Formatter for column 'Data' must return a string or null; array given.");
        $col->format('x', 0);
    }

    public function testFormatterObjectWithoutStringCastingRefusesWithItsClassName(): void
    {
        $col = Column::new('Data', 8)->withFormatter(static fn (string $v): \stdClass => new \stdClass());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('stdClass given');
        $col->format('x', 0);
    }

    public function testFormatAppliesFormatter(): void
    {
        $col = Column::make('Name', 10)->withFormatter(fn($v, $i) => strtoupper($v));
        $this->assertSame('ALICE', $col->format('Alice', 0));
    }

    public function testFormatFormatterReturnsNullFallsBackToOriginal(): void
    {
        $col = Column::make('Name', 10)->withFormatter(fn($v, $i) => null);
        $this->assertSame('Alice', $col->format('Alice', 0));
    }

    public function testFormatFormatterReceivesRowIndex(): void
    {
        $receivedIndex = -1;
        $col = Column::make('Name', 10)->withFormatter(function ($v, $i) use (&$receivedIndex) {
            $receivedIndex = $i;
            return $v;
        });
        $col->format('test', 7);
        $this->assertSame(7, $receivedIndex);
    }

    // ---- sanitize() attack vectors ----------------------------------------

    public function testSanitizeRemovesOscSequences(): void
    {
        $col = Column::make('Test', 20);
        // OSC sequence: ESC ] 0 ; "text" BEL
        $input = "hello\x1b]0;attack\x07world";
        $result = $col->format($input, 0);
        $this->assertStringNotContainsString('attack', $result);
    }

    public function testSanitizeRemovesDcsSequences(): void
    {
        $col = Column::make('Test', 20);
        // DCS sequence: ESC P ... ESC \
        $input = "hello\x1bPparam\x1b\\world";
        $result = $col->format($input, 0);
        $this->assertStringNotContainsString('param', $result);
    }

    public function testSanitizeRemovesBareEscIntroducer(): void
    {
        // finding-045: the old pin fed a FULL CSI and only asserted the
        // literals survived — total sanitizer deletion kept it green, so the
        // test never earned its name. A bare ESC introducer (ESC + final char,
        // no sequence to complete) must have the escape itself stripped:
        // 'hello' + ESC + 'Z' + 'world' → exact 'helloworld', no residue.
        $col = Column::make('Test', 20);
        $result = $col->format("hello\x1bZworld", 0);
        $this->assertStringNotContainsString("\x1b", $result);
        $this->assertSame('helloworld', $result);
    }

    public function testSanitizeStripsFullCsiResidueFree(): void
    {
        // The payload companion of the bare-introducer pin: the CSI's bytes
        // vanish entirely — the SGR parameters do not survive as text.
        $col = Column::make('Test', 20);
        $result = $col->format("hello\x1b[31mworld", 0);
        $this->assertSame('helloworld', $result);
    }

    public function testSanitizeRemovesC0Controls(): void
    {
        $col = Column::make('Test', 20);
        $input = "hel\x00lo\x01\x02world";
        $result = $col->format($input, 0);
        $this->assertStringNotContainsString("\x00", $result);
        $this->assertStringNotContainsString("\x01", $result);
    }

    public function testSanitizeCollapsesTabNewlineAndCarriageReturn(): void
    {
        // A cell contributes ONE visual line: tabs and newlines collapse to
        // spaces (they would forge columns/rows the cell grid never sees)
        // and carriage returns are dropped outright.
        $col = Column::make('Test', 40);
        $this->assertSame('hel lo world', $col->format("hel\tlo\nworld", 0));
        $this->assertSame('a bc', $col->format("a\r\nb\rc", 0), 'CRLF becomes one space; lone CR vanishes');
        $this->assertStringNotContainsString("\r", $col->format("x\ry", 0));
    }

    public function testSanitizeRemovesDEL(): void
    {
        $col = Column::make('Test', 20);
        $input = "hello\x7fworld";
        $result = $col->format($input, 0);
        $this->assertStringNotContainsString("\x7f", $result);
    }

    public function testSanitizePreservesUtf8ContinuationBytes(): void
    {
        $col = Column::make('Test', 20);
        // CJK character 東京: bytes e6 9d b1 e4 ba ac
        // 0x80-0x9F are UTF-8 continuation bytes and must NOT be stripped
        $input = "東京";
        $result = $col->format($input, 0);
        $this->assertStringContainsString('東京', $result);
    }

    // ---- title ingress ------------------------------------------------------

    public function testTitleIsFlattenedAtIngressLikeCellContent(): void
    {
        // A CSV header or file name can carry hard breaks; the title rides a
        // single header row, so it must collapse exactly like cell content.
        $this->assertSame('T I', Column::new("T\r\nI", 5)->title);
        $this->assertSame('P Q', Column::new("P\nQ", 5)->title);
        $this->assertSame('A B', Column::new("A\tB", 5)->title);
        $this->assertSame('XY', Column::new("X\rY", 5)->title);
    }

    public function testFlattenedTitleKeepsTheSanitizeSweepOfEscapes(): void
    {
        $col = Column::new("Es\x1b[31mc\r\nap", 9);
        $this->assertSame('Esc ap', $col->title, 'the whole CSI sequence is stripped and the break flattened, exactly like the cell sweep');
    }

    // ---- withStyle validation ---------------------------------------------

    public function testWithStyleAcceptsValidSgrParams(): void
    {
        $col = Column::make('Test', 10)->withStyle('31;1');
        $this->assertSame('Test', $col->title);
    }

    public function testWithStyleAcceptsEmptyString(): void
    {
        $col = Column::make('Test', 10)->withStyle('');
        // Empty style is allowed; verify via reflection that ansiStyle is empty
        $rc = new ReflectionClass($col);
        $p = $rc->getProperty('ansiStyle');
        $p->setAccessible(true);
        $this->assertSame('', $p->getValue($col));
    }

    public function testWithStyleAcceptsDigitsOnly(): void
    {
        $col = Column::make('Test', 10)->withStyle('7');
        $this->assertSame('Test', $col->title);
    }

    public function testWithStyleRejectsNonSgrCharacters(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Column::make('Test', 10)->withStyle('31;1m');
    }

    public function testWithStyleRejectsEscCharacter(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Column::make('Test', 10)->withStyle("31\x1b");
    }

    public function testWithStyleRejectsArbitraryLetters(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Column::make('Test', 10)->withStyle('abc');
    }

    // ---- padded() --------------------------------------------------------

    public function testPaddedCenterAlignment(): void
    {
        $col = Column::make('X', 10)->withAlign('center');
        $result = $col->padded('hi', 0);
        $this->assertStringContainsString('hi', $result);
        $this->assertSame(10, \SugarCraft\Core\Util\Width::string($result));
    }

    public function testPaddedRightAlignment(): void
    {
        $col = Column::make('X', 10)->withAlign('right');
        $result = $col->padded('hi', 0);
        $this->assertStringContainsString('hi', $result);
        $this->assertSame(10, \SugarCraft\Core\Util\Width::string($result));
    }

    public function testPaddedTruncatesLongContent(): void
    {
        $col = Column::make('X', 5);
        $result = $col->padded('this is very long content', 0);
        $this->assertLessThanOrEqual(5, \SugarCraft\Core\Util\Width::string($result));
    }

    // ---- withTruncation() (FBX-S34, finding-052) ------------------------

    public function testDefaultTruncationIsTodaysHardClipByteIdentical(): void
    {
        // '' is the shipped default, and the door's own off spelling: for
        // BOTH fixture polarities the armed-off cell equals the pre-door
        // bytes, and those bytes are today's silent hard clip.
        $off = TruncatedColumn::plain()->withTruncation('');
        $this->assertSame('', $off->truncationHint);
        foreach ([TruncatedColumn::FITS, TruncatedColumn::OVERFLOWS] as $value) {
            $this->assertSame(
                TruncatedColumn::plain()->padded($value, 0),
                $off->padded($value, 0),
                "withTruncation('') must not move a byte on " . json_encode($value),
            );
        }
        $this->assertSame('abcde', TruncatedColumn::plain()->padded(TruncatedColumn::OVERFLOWS, 0));
    }

    public function testTruncatedCellEndsWithTheHintAtExactlyColumnWidth(): void
    {
        // Truncated polarity: the cut reserves the column's last cell for
        // the hint — 4 content cells + '…' = 5, so 'abcdefgh' shows as
        // 'abcd…' and the cell still measures exactly the column width.
        $cell = TruncatedColumn::armed()->padded(TruncatedColumn::OVERFLOWS, 0);
        $this->assertSame('abcd' . TruncatedColumn::HINT, $cell);
        $this->assertSame(
            TruncatedColumn::WIDTH,
            \SugarCraft\Core\Util\Width::string($cell),
            'the cut cell measures exactly the column width',
        );
    }

    public function testCompleteCellNeverGainsTheHintAtExactlyColumnWidth(): void
    {
        // Complete polarity: a fitting value paints the bytes it painted
        // before the door existed — hint armed or not.
        $cell = TruncatedColumn::armed()->padded(TruncatedColumn::FITS, 0);
        $this->assertSame('abc  ', $cell);
        $this->assertSame(TruncatedColumn::plain()->padded(TruncatedColumn::FITS, 0), $cell);
        $this->assertSame(
            TruncatedColumn::WIDTH,
            \SugarCraft\Core\Util\Width::string($cell),
            'the complete cell measures exactly the column width',
        );
    }

    public function testHintAppliesToTheFormattedValueNotTheRawOne(): void
    {
        // The pipeline is formatter → sanitize → truncate/pad, so the
        // overflow test sees the formatter's answer.
        $col = TruncatedColumn::armed()->withFormatter(static fn (string $v): string => $v . '!!!');
        $this->assertSame('abc!' . TruncatedColumn::HINT, $col->padded(TruncatedColumn::FITS, 0));
        // And a formatter keeping the value inside the budget gains no hint.
        $short = TruncatedColumn::armed()->withFormatter(static fn (string $v): string => 'ab');
        $this->assertSame('ab   ', $short->padded(TruncatedColumn::OVERFLOWS, 0));
    }

    public function testHintRespectsWideGlyphsNoMidGraphemeCut(): void
    {
        // '東東京' is 6 cells in a 5-cell column: the hint takes the last
        // cell, the content gets 4 — two full glyphs, never half a cluster.
        $col = Column::new('X', 5)->withTruncation('…');
        $cell = $col->padded('東東京', 0);
        $this->assertSame('東東' . TruncatedColumn::HINT, $cell);
        $this->assertSame(5, \SugarCraft\Core\Util\Width::string($cell));
    }

    public function testHiddenColumnPaintsNoCellHintIncluded(): void
    {
        // The width-0 law outranks the hint: a hidden column contributes
        // no cell at all.
        $col = Column::new('T', 0)->withTruncation('…');
        $this->assertSame('', $col->padded('abc', 0));
    }

    public function testWidthOneColumnShowsTheHintAloneWhenCut(): void
    {
        // The uniform rule at its degenerate width: the cut reserves the
        // last (only) cell for the hint, so a cut cell answers '…' and a
        // fitting cell answers its own byte — the ambiguity is resolved
        // even where no content survives.
        $col = Column::new('X', 1)->withTruncation('…');
        $this->assertSame('…', $col->padded('ab', 0));
        $this->assertSame('a', $col->padded('a', 0));
    }

    public function testHintDoorRefusesAnythingNotOneSanitizedCell(): void
    {
        $col = Column::new('X', 5);
        // '…>' is two cells, '東' one wide cell, "a\nb" two cells over
        // three codepoints, \x07 sanitizes away to nothing, \t measures
        // four, and '\x1b[31m' alone sanitizes to nothing.
        foreach (['…>', "\u{6771}", "a\nb", "\x07", "\t", "\x1b[31m"] as $bad) {
            $threw = false;
            try {
                $col->withTruncation($bad);
            } catch (\InvalidArgumentException $e) {
                $threw = true;
                $this->assertStringContainsString('truncation hint', $e->getMessage());
            }
            $this->assertTrue(
                $threw,
                'the hint door must refuse ' . json_encode($bad, JSON_INVALID_UTF8_SUBSTITUTE),
            );
        }
    }

    public function testEscapeDecoratedHintIsSanitizedAtTheDoor(): void
    {
        // The door sanitizes before it measures, so a decorated hint
        // stores its clean rune — the knob cannot smuggle colour past the
        // Trust boundary the README states for cells.
        $col = Column::new('X', 5)->withTruncation("\x1b[31m…\x1b[0m");
        $this->assertSame('…', $col->truncationHint);
        $this->assertSame(
            TruncatedColumn::armed()->padded(TruncatedColumn::OVERFLOWS, 0),
            $col->padded(TruncatedColumn::OVERFLOWS, 0),
        );
    }

    public function testWithTruncationStaysImmutable(): void
    {
        $plain = Column::new('X', 5);
        $armed = $plain->withTruncation('…');
        $this->assertNotSame($plain, $armed);
        $this->assertSame('', $plain->truncationHint, 'the source column keeps its default');
        $this->assertSame('…', $armed->truncationHint);
        // ... and the carried hint survives the other doors' rebuilds.
        $this->assertSame('…', $armed->withAlign('right')->withStyle('31')->truncationHint);
    }

    public function testHintRendersInsideTheColumnStyleAtFrameLevel(): void
    {
        // The style wraps the FULL padded cell, hint included; the frame
        // proves padded() is the single truncation site render() reads.
        $t = (new Table())
            ->addColumn(Column::new('N', 5)->withStyle('31')->withTruncation('…'))
            ->addRow(['abcdefgh']);
        $this->assertStringContainsString("\x1b[31mabcd…\x1b[0m", $t->render());
    }
    // ---- sorted() / unsorted() -------------------------------------------

    public function testSortedSetsDirectionAndPriority(): void
    {
        $col = Column::make('Name', 10)->sorted(1, 2);
        $this->assertSame(1, $col->sortDir());
        $this->assertSame(2, $col->sortPriority());
    }

    public function testUnsortedClearsSortState(): void
    {
        $col = Column::make('Name', 10)->sorted(-1, 1)->unsorted();
        $this->assertSame(0, $col->sortDir());
        $this->assertSame(0, $col->sortPriority());
    }

    // ---- sortDir / sortPriority accessors --------------------------------

    public function testSortDirDefaultsToZero(): void
    {
        $col = Column::make('Test', 10);
        $this->assertSame(0, $col->sortDir());
    }

    public function testSortPriorityDefaultsToZero(): void
    {
        $col = Column::make('Test', 10);
        $this->assertSame(0, $col->sortPriority());
    }

    // ---- per-column style reaches the render ----------------------------

    public function testColumnAnsiStyleIsAppliedToDataCellsAtRender(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('N', 5)->withStyle('31'))
            ->addColumn(Column::make('M', 4))
            ->addRow(['ab', 'z']);

        $out = $t->render();

        // The style wraps the FULL padded cell of column N (3 trailing spaces).
        $this->assertStringContainsString("\x1b[31mab   \x1b[0m", $out);
        // Column M (no style) must NOT be wrapped in red.
        $this->assertStringNotContainsString("\x1b[31mz", $out);
    }

    public function testColumnStyleComposesInsideTheCursorStyle(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('N', 5)->withStyle('31'))
            ->addRow(['ab'])
            ->setCursor(0)
            ->withCursorStyle('7');

        // Cursor wraps outside the column style, so its opener lands first.
        $this->assertStringContainsString("\x1b[7m\x1b[31mab   \x1b[0m\x1b[0m", $t->render());
    }

    // ---- Column family hardening (lib-fixes-1103) -------------------------

    public function testNegativeWidthIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('width must be >= 0 cells; got -5');
        Column::new('X', -5);
    }

    public function testZeroWidthColumnRendersEmptyCells(): void
    {
        $col = Column::new('T', 0);
        $this->assertSame('', $col->padded('abc', 0));
    }

    public function testWithAlignRefusesSpellingsOutsideTheVocabulary(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Column align must be an Align case (Start/Center/End) or one of 'left', 'right', 'center'; got 'middle'");
        Column::new('X', 4)->withAlign('middle');
    }

    public function testAlignIsTheSharedEnumVocabulary(): void
    {
        // FBX-25: one alignment language across the lib. The enum rides
        // the door, the legacy strings keep working through coercion,
        // and both spellings land on the same renderer vocabulary.
        $pairs = [
            [Align::Start, 'left'],
            [Align::Center, 'center'],
            [Align::End, 'right'],
        ];
        foreach ($pairs as [$case, $vocab]) {
            $fromEnum = Column::new('X', 4)->withAlign($case);
            $this->assertSame($vocab, $fromEnum->align, $case->name . ' must place as ' . $vocab);
            $this->assertEquals($fromEnum, Column::new('X', 4)->withAlign($vocab), $case->name . ' and the legacy string are the same column');
        }

        // The withers take the enum (the 2-arg new() default stays 'left').
        $this->assertSame('center', Column::new('X', 4)->withAlign(Align::Center)->align);
    }

    public function testStretchIsRefusedAtTheColumnDoor(): void
    {
        // Stretch is FlexBox sizing language; a column cell never grows
        // a container by aligning, so the case that cannot mean anything
        // refuses rather than coercing to 'left'.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Align::Stretch is FlexBox sizing language');
        Column::new('X', 4)->withAlign(Align::Stretch);
    }

    public function testWithAlignAcceptsTheFullVocabulary(): void
    {
        foreach (['left', 'right', 'center'] as $vocab) {
            $this->assertSame($vocab, Column::new('X', 4)->withAlign($vocab)->align);
        }
    }

    public function testSortedNormalizesDirection(): void
    {
        $this->assertSame(1, Column::new('X', 4)->sorted(5)->sortDir());
        $this->assertSame(-1, Column::new('X', 4)->sorted(-5)->sortDir());
        $this->assertSame(0, Column::new('X', 4)->sorted(0)->sortDir());
    }

    public function testSortedCarriesPriorityWithoutConsumingIt(): void
    {
        // The accessor round-trips the carrier, but Table's sort target is
        // decided solely by sortBy(); the priority never reorders columns.
        $col = Column::new('X', 4)->sorted(1, 7);
        $this->assertSame(7, $col->sortPriority());
        $this->assertSame(1, $col->sortDir());
    }

    public function testNewAndMakeAgree(): void
    {
        $a = Column::new('T', 3);
        $b = Column::make('T', 3);
        $this->assertSame($a->title, $b->title);
        $this->assertSame($a->width, $b->width);
        $this->assertSame('left', $b->align);
    }
}
