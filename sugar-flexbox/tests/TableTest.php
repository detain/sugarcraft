<?php

declare(strict_types=1);

namespace SugarCraft\Flexbox\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Width;
use SugarCraft\Flexbox\Table\{Column, Table};

/**
 * Tests for Table rendering, sorting, filtering, and edge cases.
 */
final class TableTest extends TestCase
{
    // ---- computeTotalWidth -----------------------------------------------

    public function testComputeTotalWidthWithNoColumns(): void
    {
        $t = new Table();
        // Zero columns: the (n - 1) joint term used to make this NEGATIVE.
        $this->assertSame(0, $t->computeTotalWidth());
    }

    public function testComputeTotalWidthWithColumns(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addColumn(Column::make('City', 8));
        // 10 + 8 + separator (3 CELLS for ' │ ' * 1) = 21. The old byte
        // count said 23 — ' │ ' is 5 bytes but occupies 3 display cells.
        $this->assertSame(21, $t->computeTotalWidth());
    }

    public function testComputeTotalWidthWithSeparator(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('A', 5))
            ->withSeparator(' | ')
            ->addColumn(Column::make('B', 5));
        // 5 + 5 + 3 (separator) = 13
        $this->assertSame(13, $t->computeTotalWidth());
    }

    // ---- padHeader alignment --------------------------------------------

    public function testPadHeaderCenterAlignment(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('X', 10)->withAlign('center'));
        // Use reflection to access private padHeader
        $reflection = new \ReflectionClass($t);
        $method = $reflection->getMethod('padHeader');
        $method->setAccessible(true);

        $result = $method->invoke($t, 'Hi', 10, 'center');
        $this->assertSame(10, \strlen($result));
        $this->assertStringContainsString('Hi', $result);
    }

    public function testPadHeaderRightAlignment(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('X', 10)->withAlign('right'));
        $reflection = new \ReflectionClass($t);
        $method = $reflection->getMethod('padHeader');
        $method->setAccessible(true);

        $result = $method->invoke($t, 'Hi', 10, 'right');
        $this->assertSame(10, \strlen($result));
        $this->assertStringStartsWith(' ', $result);
        $this->assertStringEndsWith('Hi', $result); // '   Hi' padded on left
    }

    public function testPadHeaderTruncatesOversizedHeader(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('X', 5));
        $reflection = new \ReflectionClass($t);
        $method = $reflection->getMethod('padHeader');
        $method->setAccessible(true);

        $result = $method->invoke($t, 'HelloWorld', 5, 'left');
        // finding-043: the old leg asserted an INEQUALITY on strlen; the
        // contract is an exact cell landing (truncate on a width boundary,
        // then pad to the requested budget).
        $this->assertSame(5, \SugarCraft\Core\Util\Width::string($result));
    }

    public function testPadHeaderWideTitlesLandOnExactCellWidth(): void
    {
        // finding-043: every padHeader pin so far was ASCII, where strlen and
        // cell-count agree by accident — a wide-title regression (double-width
        // glyphs measured as bytes, or truncated mid-grapheme) sailed through.
        // CJK and emoji titles must land on EXACTLY $width measured cells, in
        // equality form, for all three alignments.
        $t = (new Table())
            ->addColumn(Column::make('X', 10));
        $method = (new \ReflectionClass($t))->getMethod('padHeader');
        $method->setAccessible(true);

        $cases = [
            ['東京東京東京', 5, 'left', '東京 '],
            ['東京東京東京', 5, 'center', '東京 '],
            ['🙂🙂🙂🙂', 5, 'right', ' 🙂🙂'],
            ['日本語テスト', 12, 'center', '日本語テスト'],
            ['ÄrgerÜ', 6, 'left', 'ÄrgerÜ'],
        ];
        foreach ($cases as [$title, $width, $align, $expected]) {
            $result = $method->invoke($t, $title, $width, $align);
            $this->assertSame(
                $expected,
                $result,
                \sprintf('padHeader(%s, %d, %s) must land on exactly %d cells', $title, $width, $align, $width)
            );
            $this->assertSame(
                $width,
                \SugarCraft\Core\Util\Width::string($result),
                \sprintf('padHeader(%s, %d, %s) measured-cell equality', $title, $width, $align, $width)
            );
            // No mid-grapheme split: byte-based truncation would leave a
            // dangling continuation byte that the cell measurement above
            // happily papers over with padding — UTF-8 validity cannot.
            $this->assertSame(
                1,
                preg_match('//u', $result),
                \sprintf('padHeader(%s, %d, %s) must not split a grapheme', $title, $width, $align)
            );
        }
    }

    // ---- withSeparator ----------------------------------------------------

    public function testWithSeparatorChangesSeparator(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('A', 5))
            ->addColumn(Column::make('B', 5))
            ->addRow(['x', 'y'])
            ->withSeparator(' | ');

        $output = $t->render();
        $this->assertStringContainsString(' | ', $output);
    }

    // ---- sortBy -----------------------------------------------------------

    public function testSortByNumericColumn(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Num', 5))
            ->addRow(['10'])
            ->addRow(['2'])
            ->addRow(['100'])
            ->sortBy(0, true);

        $output = $t->render();
        $lines = explode("\n", $output);
        // Numeric ascending: 2, 10, 100. First data row is '2' padded to 5 chars
        // padRight pads on the right, so '2' becomes '2    ' (5 chars)
        $this->assertStringStartsWith('2', trim($lines[2] ?? ''));
    }

    public function testSortByDescending(): void
    {
        // Position pin (finding-007): the old contains-'3' assertion held
        // under EVERY permutation, so a full comparator inversion stayed
        // green. Descending must reverse the whole visible order, row by
        // row — assert each row's actual key.
        $t = Table::new()
            ->withColumn(Column::new('Num', 5))
            ->withRow(['1'])
            ->withRow(['2'])
            ->withRow(['3'])
            ->withSort(0, false); // descending

        $this->assertSame(['3', '2', '1'], $this->dataColumn($t));
    }

    public function testSortCarriesTheSelectionThroughTheFlip(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addRow(['A'])
            ->addRow(['B'])
            ->setCursor(1)
            ->sortBy(0, false); // descending: 'B' moves to the top

        $this->assertSame(0, $t->cursor());
        $this->assertSame(['B'], $t->rawCurrentRow());
    }

    // ---- filter -----------------------------------------------------------

    public function testFilterCaseInsensitive(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addRow(['Alice'])
            ->addRow(['BOB'])
            ->addRow(['Charlie'])
            ->filter('alice');

        $this->assertSame(1, $t->rowCount());
    }

    public function testFilterFoldsTheGermanCasePair(): void
    {
        // Finding-033 in a 12-locale ecosystem: 'Ärger' stored, 'ärger'
        // typed. mbstring's full case fold answers the pair with or
        // without ext-intl (intl's accent strip keeps the match, just
        // via a de-accented key).
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addRow(['Ärger'])
            ->addRow(['Zoo'])
            ->filter('ärger');
        $this->assertSame(1, $t->rowCount());

        $u = $t->withFilter('ÄRGER');
        $this->assertSame(1, $u->rowCount(), 'fold is symmetric across stored/needle casing');
    }

    public function testFilterFoldsSharpSAgainstDoubleS(): void
    {
        // FULL (not simple) case folding: 'Straße' must answer to the
        // typed 'strasse' — the ß↔ss expansion no simple lowercase map
        // ever performs.
        $t = (new Table())
            ->addColumn(Column::make('City', 12))
            ->addRow(['Straße'])
            ->addRow(['Berlin'])
            ->filter('strasse');
        $this->assertSame(1, $t->rowCount());
    }

    public function testSortPlacesAccentedWordsWithTheirBaseLetter(): void
    {
        if (!\extension_loaded('intl')) {
            $this->markTestSkipped('accent folding (NFKD mark-stripping) requires ext-intl');
        }
        // Raw byte placement parks every 'Ä' word after ALL ASCII ones;
        // the fold sorts 'Ärger' as 'arger' — with the A's (between
        // 'Apfel' and 'Zoo'), not at the end of the alphabet.
        $t = Table::new()
            ->addColumn(Column::new('Name', 8))
            ->addRow(['Zoo'])
            ->addRow(['Ärger'])
            ->addRow(['Apfel'])
            ->sortBy(0, true);
        $this->assertSame(['Apfel', 'Ärger', 'Zoo'], $this->dataColumn($t));
    }

    public function testFilterNoMatch(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addRow(['Alice'])
            ->addRow(['Bob'])
            ->filter('XYZ');

        $this->assertSame(0, $t->rowCount());
    }

    public function testClearFilterRestoresAllRows(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addRow(['Alice'])
            ->addRow(['Bob'])
            ->filter('Alice')
            ->clearFilter();

        $this->assertSame(2, $t->rowCount());
    }

    public function testFilterKeepsSelectionWhenItsRowSurvives(): void
    {
        // Selection-follow law: the highlighted record stays highlighted.
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addRow(['Alice'])
            ->addRow(['Bob'])
            ->setCursor(0)
            ->filter('lice');

        $this->assertSame(0, $t->cursor());
        $this->assertSame(['Alice'], $t->rawCurrentRow());
    }

    public function testFilterFallsBackToRowZeroWhenSelectionIsFilteredAway(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addRow(['A'])
            ->addRow(['B'])
            ->setCursor(1)
            ->filter('A');

        $this->assertSame(0, $t->cursor());
        $this->assertSame(['A'], $t->rawCurrentRow());
    }

    // ---- withRow arity ---------------------------------------------------

    public function testWithRowRejectsSurplusValues(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addColumn(Column::make('City', 10));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('got 3 value(s) but the table has 2 column(s) (Name, City)');
        $t->withRow(['Alice', 'NYC', 'ghost']);
    }

    public function testSurplusValueNeverFeedsTheFilter(): void
    {
        // The hazard FBX-19 closes: an invisible third cell used to make
        // the row match 'secret' although nothing on screen said so.
        $this->expectException(\InvalidArgumentException::class);
        (new Table())
            ->addColumn(Column::make('Name', 10))
            ->withRow(['Alice', 'secret'])
            ->filter('secret');
    }

    public function testWithRowRejectsValuesBeforeAnyColumn(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('no columns yet');
        (new Table())->withRow(['Alice']);
    }

    public function testWithRowAllowsShortRows(): void
    {
        // Fewer values than columns stays legal: the stored row is exactly
        // what was given, and the RENDER pads the missing cell blank.
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addColumn(Column::make('City', 10))
            ->withRow(['Alice']);

        $this->assertSame(['Alice'], $t->rawCurrentRow());

        $lines = $t->buildLines();
        $this->assertSame(
            'Alice     ' . ' │ ' . '          ', // 10 cells + joint + 10 blank cells
            $lines[2],
            'the missing City cell must render as an empty 10-cell column'
        );
    }

    // ---- rawCurrentRow / rawCurrentCell ----------------------------------------

    public function testCursorAnswersNullOnlyForAnEmptyView(): void
    {
        // Out-of-range indexes can no longer exist (the door refuses
        // them), so null is reserved for the honest case: a view with no
        // rows at all, holding the default index 0.
        $t = (new Table())->addColumn(Column::make('Name', 10));

        $this->assertNull($t->cursor());
        $this->assertNull($t->rawCurrentRow());
    }

    public function testCursorDoorRefusesAnIndexPastTheEnd(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addRow(['Alice']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('out of range for a settled view of 1 row(s)');
        $t->setCursor(99);
    }

    public function testCursorDoorRefusesNegativeIndexes(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addRow(['Alice']);

        $this->expectException(\InvalidArgumentException::class);
        $t->withCursor(-1);
    }

    public function testCursorDoorChecksTheSettledViewNotTheStaleInput(): void
    {
        // A pending filter that would drop every row leaves NOTHING the
        // cursor may address: the door settles the view and refuses.
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addRow(['Alice'])
            ->withFilter('zzz');

        $this->expectException(\InvalidArgumentException::class);
        $t->withCursor(0);
    }

    public function testCursorDoorOnAnEmptySettledViewSaysItIsEmpty(): void
    {
        $t = Table::new()->addColumn(Column::new('Name', 10));

        try {
            $t->withCursor(0);
            $this->fail('withCursor(0) on an empty settled view must throw');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('the settled view is empty', $e->getMessage());
            // Zero rows have no range to name: '0..0' was a self-contradiction.
            $this->assertStringNotContainsString('0..0', $e->getMessage());
        }
    }

    public function testCursorDoorOnAFilterEmptiedViewSaysItIsEmpty(): void
    {
        $t = Table::new()
            ->addColumn(Column::new('Name', 10))
            ->addRow(['Alice'])
            ->withFilter('zzz');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('the settled view is empty');
        $t->withCursor(0);
    }

    public function testCursorRoundTripsTheSetIndex(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addRow(['A'])
            ->addRow(['B'])
            ->addRow(['C']);

        $this->assertSame(2, $t->withCursor(2)->cursor());
        $this->assertSame(['C'], $t->withCursor(2)->rawCurrentRow());
        // The accessor answers about the receiver too — pending state is
        // settled before the answer, same law as currentRow().
        $filtered = $t->withFilter('B'); // one row survives: 'B' at index 0
        $this->assertSame(0, $filtered->cursor());
    }

    public function testRawCurrentCellAnswersNullForInvalidColumn(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addRow(['Alice']);

        $this->assertNull($t->rawCurrentCell(99));
    }

    public function testRawCurrentCellReturnsValue(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addColumn(Column::make('City', 10))
            ->addRow(['Alice', 'NYC']);

        $this->assertSame('Alice', $t->rawCurrentCell(0));
        $this->assertSame('NYC', $t->rawCurrentCell(1));
    }

    // ---- withCursorStyle / withHeaderStyle -------------------------------

    public function testWithCursorStyleAcceptsValidSgr(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addRow(['Alice'])
            ->withCursorStyle('7'); // reverse

        $output = $t->render();
        $this->assertStringContainsString("\x1b[7m", $output);
    }

    public function testWithCursorStyleRejectsInvalidSgr(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Table())
            ->addColumn(Column::make('Name', 10))
            ->withCursorStyle('invalid');
    }

    public function testWithHeaderStyleAcceptsValidSgr(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addRow(['Alice'])
            ->withHeaderStyle('1'); // bold

        $output = $t->render();
        $this->assertStringContainsString("\x1b[1m", $output);
    }

    public function testWithHeaderStyleRejectsInvalidSgr(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Table())
            ->addColumn(Column::make('Name', 10))
            ->withHeaderStyle('bad');
    }

    public function testWithHeaderStyleEmptyStringIsNoOp(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addRow(['Alice'])
            ->withHeaderStyle('');

        $output = $t->render();
        $this->assertStringNotContainsString("\x1b[", $output);
    }

    // ---- buildLines edge cases -------------------------------------------

    public function testBuildLinesWithNoColumnsReturnsEmptyArray(): void
    {
        $t = new Table();
        $this->assertSame([], $t->buildLines());
    }

    public function testBuildLinesWithNoRowsReturnsHeaderAndSeparator(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Name', 10));

        $lines = $t->buildLines();
        // Should have header + separator = 2 lines
        $this->assertCount(2, $lines);
    }

    public function testBuildLinesProducesSameAsRender(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addRow(['Alice']);

        $this->assertSame($t->render(), implode("\n", $t->buildLines()));
    }

    // ---- rowCount / colCount ---------------------------------------------

    public function testRowCountWithFilteredRows(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('Name', 10))
            ->addRow(['Alice'])
            ->addRow(['Bob'])
            ->addRow(['Charlie'])
            ->filter('lice'); // Only matches 'Alice'

        $this->assertSame(1, $t->rowCount());
    }

    public function testColCount(): void
    {
        $t = (new Table())
            ->addColumn(Column::make('A', 5))
            ->addColumn(Column::make('B', 5))
            ->addColumn(Column::make('C', 5));

        $this->assertSame(3, $t->colCount());
    }

    // ---- sortByNext ------------------------------------------------------

    public function testSortByNextTogglesDirectionOnSameColumn(): void
    {
        // Position pin (finding-007): every stage asserts the FULL ordered
        // column, not presence of one value. Insertion order is deliberately
        // not alphabetical so a table that never sorted also fails the pins.
        $t = Table::new()
            ->withColumn(Column::new('Name', 10))
            ->withRow(['Bob'])
            ->withRow(['Cara'])
            ->withRow(['Alice']);

        $ascending = $t->sortByNext(0); // fresh column starts ascending
        $this->assertSame(['Alice', 'Bob', 'Cara'], $this->dataColumn($ascending));

        $descending = $ascending->sortByNext(0); // same column toggles direction
        $this->assertSame(['Cara', 'Bob', 'Alice'], $this->dataColumn($descending));

        $again = $descending->sortByNext(0); // and toggles back
        $this->assertSame(['Alice', 'Bob', 'Cara'], $this->dataColumn($again));
    }

    public function testSortByNextSwitchesColumnToAscending(): void
    {
        // Position pin (finding-007): switching the sort column to B must
        // move the '1' row to the top of the frame. Pinning BOTH columns'
        // ordered values proves the row actually relocated — an A-order
        // illusion (no re-sort) cannot pass.
        $t = Table::new()
            ->withColumn(Column::new('A', 5))
            ->withColumn(Column::new('B', 5))
            ->withRow(['x', '2'])
            ->withRow(['y', '1'])
            ->withSort(0); // A ascending: x, y

        $t2 = $t->sortByNext(1); // switch to B ascending: (y,1) then (x,2)
        $this->assertSame(['1', '2'], $this->dataColumn($t2, 1));
        $this->assertSame(['y', 'x'], $this->dataColumn($t2, 0));
    }

    /**
     * Ordered values of one column across the rendered data rows.
     *
     * Skips the header + ruler band (lines 0-1) and splits the default
     * ' │ ' separator, so tests pin ROW POSITIONS rather than substring
     * presence (finding-007: presence-only assertions survive any sort
     * permutation).
     */
    private function dataColumn(Table $t, int $col = 0): array
    {
        $values = [];
        foreach (array_slice($t->buildLines(), 2) as $line) {
            $cells = array_map('trim', explode(' │ ', $line));
            $values[] = $cells[$col] ?? '';
        }
        return $values;
    }

    // ---- Table family hardening (lib-fixes-1103) --------------------------

    public function testComputeTotalWidthCountsCellsNotBytesForWideSeparators(): void
    {
        $t = Table::new()
            ->addColumn(Column::new('A', 2))
            ->withSeparator('│')
            ->addColumn(Column::new('B', 2));
        // 2 + 2 + one joint of 1 cell. Bytes would report 2+2+3 = 7.
        $this->assertSame(5, $t->computeTotalWidth());
    }

    public function testSelectionFollowsItsRowThroughReSort(): void
    {
        // The three cursor laws, together: an append keeps the index (no
        // row moved), a re-sort carries the selection WITH its row, and
        // only a filter that drops the row sends it back to 0.
        $t = Table::new()
            ->addColumn(Column::new('Name', 8))
            ->addRow(['ann'])
            ->addRow(['bo'])
            ->setCursor(1)          // 'bo'
            ->addRow(['cy']);       // streaming append: index untouched
        $this->assertSame(['bo'], $t->rawCurrentRow(), 'append must not move the selection');

        $sorted = $t->withSort(0, false); // desc: cy, bo, ann — 'bo' moves to 1? it's already 1
        $this->assertSame(1, $sorted->cursor());
        $this->assertSame(['bo'], $sorted->rawCurrentRow());

        $flipped = $t->withSort(0, true); // asc: ann, bo, cy — 'bo' at 1 both ways; pick a moving case
        $this->assertSame(['bo'], $flipped->rawCurrentRow());

        $moved = Table::new()
            ->addColumn(Column::new('Name', 8))
            ->addRow(['ann'])
            ->addRow(['bo'])
            ->setCursor(0)              // 'ann' at 0
            ->withSort(0, false);       // desc: bo, ann — 'ann' moved to 1
        $this->assertSame(1, $moved->cursor(), 'the selection must travel with its row');
        $this->assertSame(['ann'], $moved->rawCurrentRow());

        $dropped = $moved->withFilter('bo'); // 'ann' gone — selection falls to 0
        $this->assertSame(0, $dropped->cursor());
        $this->assertSame(['bo'], $dropped->rawCurrentRow());
    }

    public function testSortByOutOfRangeIndexIsRefused(): void
    {
        $t = Table::new()->addColumn(Column::new('A', 4));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('out of range for a table with 1 column(s)');
        $t->sortBy(1);
    }

    public function testSortByNextOutOfRangeIndexIsRefused(): void
    {
        $t = Table::new()->addColumn(Column::new('A', 4));
        $this->expectException(\InvalidArgumentException::class);
        $t->sortByNext(5);
    }

    public function testAddRowRefusesArrayValueNamingTheColumnIndex(): void
    {
        $t = Table::new()->addColumn(Column::new('A', 4));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('column 0 must be a string or scalar; array given');
        $t->addRow([['nested']]);
    }

    public function testAddRowRefusesObjectWithoutStringCasting(): void
    {
        $t = Table::new()->addColumn(Column::new('A', 4));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('stdClass without __toString given');
        $t->addRow([new \stdClass()]);
    }

    public function testWithRowRefusesResourceNamingTheColumnIndex(): void
    {
        $t = Table::new()
            ->addColumn(Column::new('A', 4))
            ->addColumn(Column::new('B', 4));
        $fh = fopen('php://memory', 'r');
        try {
            $t->withRow(['ok', $fh]);
            $this->fail('withRow() must refuse a resource at the door');
        } catch (\InvalidArgumentException $e) {
            // strval() would have stored 'Resource id #N' as a silent cell.
            $this->assertStringContainsString(
                'column 1 must be a string or scalar; resource',
                $e->getMessage()
            );
        } finally {
            fclose($fh);
        }
    }

    public function testAddRowAcceptsScalarsAndStringables(): void
    {
        $stringable = new class {
            public function __toString(): string { return 'typed'; }
        };
        $t = Table::new()
            ->addColumn(Column::new('A', 6))
            ->addRow([$stringable])
            ->addRow([42])
            ->addRow([true]);
        $this->assertSame(3, $t->rowCount());
        $this->assertSame(['typed'], $t->rawCurrentRow());
    }

    public function testHeaderTitlesCannotCarryTerminalControlSequences(): void
    {
        $t = Table::new()->addColumn(Column::new("Esc\x1b[31mX", 12));
        $rendered = \implode("\n", $t->buildLines());
        $this->assertStringNotContainsString("\x1b", $rendered);
        $this->assertStringContainsString('Esc', $rendered, 'the printable text survives; only control bytes are stripped');
    }

    public function testSeparatorIsSanitizedAtIngress(): void
    {
        $t = Table::new()
            ->addColumn(Column::new('A', 3))
            ->withSeparator("\x1b[2J|")
            ->addColumn(Column::new('B', 3));
        $this->assertStringNotContainsString("\x1b", $t->render());
    }

    public function testTitleWithBreaksStaysOnePhysicalHeaderLine(): void
    {
        // Header, ruler, one data row: three logical lines, and a title
        // carrying a hard break must not inflate that into four.
        $t = Table::new()
            ->addColumn(Column::new("T\r\nI", 5))
            ->addRow(['x']);
        $physical = \explode("\n", $t->render());
        $this->assertCount(3, $physical, 'the flattened title costs no extra line');
        $this->assertStringContainsString('T I', $physical[0]);
        $this->assertSame(5, Width::string($physical[0]), 'the header line is exactly width cells');
    }

    public function testLazyViewKeepsDerivedStateCorrectAcrossMixedWriters(): void
    {
        // N appends settle once on read: filter + sort + appends in any
        // interleaving must agree with the canonical-rows derivation.
        $t = Table::new()
            ->addColumn(Column::new('N', 4))
            ->addRow(['10'])
            ->addRow(['2'])
            ->filter('1')
            ->addRow(['100'])
            ->sortBy(0, false);
        $this->assertSame(2, $t->rowCount());
        // FBX-26 follow law: the standing selection rode its row ('10')
        // through the whole mixed chain — after desc sort + filter the
        // view is ['100'], ['10'], so the cursor sits at index 1.
        $this->assertSame(['10'], $t->rawCurrentRow());
        $this->assertSame('100', $t->withCursor(0)->rawCurrentCell(0), 'the settled view still heads with 100');
    }

    // ---- no-match vs no-data (FBX-41) -----------------------------------

    public function testFilteredEmptyPaintsTheDefaultNoMatchesRow(): void
    {
        $t = Table::new()
            ->addColumn(Column::new('A', 5))
            ->addColumn(Column::new('B', 5))
            ->withRow(['x', 'y'])
            ->withFilter('zzz');

        // The state announces itself: no opt-in, no authored copy. The
        // neutral default rides the same spanning-row geometry an
        // app-supplied message always used.
        $this->assertSame(
            ['A     │ B    ', '──────┬──────', 'No matches   '],
            $t->buildLines(),
            'the default message spans computeTotalWidth(), padded right'
        );
    }

    public function testEmptyTextEmptyStringOptsOutToTheBareFrame(): void
    {
        $t = Table::new()
            ->addColumn(Column::new('A', 5))
            ->addColumn(Column::new('B', 5))
            ->withRow(['x', 'y'])
            ->withFilter('zzz')
            ->withEmptyText('');

        // The historical bare header+ruler, now the opt-out door rather
        // than the default.
        $this->assertSame(
            ['A     │ B    ', '──────┬──────'],
            $t->buildLines(),
        );
    }

    public function testEmptyTextRewordsTheRowAndNullReturnsToTheDefault(): void
    {
        $base = Table::new()
            ->addColumn(Column::new('A', 5))
            ->addColumn(Column::new('B', 5))
            ->withRow(['x', 'y'])
            ->withFilter('zzz');

        $this->assertSame(
            ['A     │ B    ', '──────┬──────', 'no match     '],
            $base->withEmptyText('no match')->buildLines(),
            'an app-authored message still wins, padded to the same span',
        );
        $this->assertSame(
            $base->buildLines(),
            $base->withEmptyText(null)->buildLines(),
            'null is the default door, not the off switch',
        );
    }

    public function testTheDefaultRowIsResolvedThroughLang(): void
    {
        // The copy is the catalog's, not a literal welded into the
        // renderer: the door an app's own locale file uses
        // (T::overrideNamespace) rewords the spanning row without
        // touching the builder.
        $t = Table::new()
            ->addColumn(Column::new('A', 5))
            ->addColumn(Column::new('B', 5))
            ->withRow(['x', 'y'])
            ->withFilter('zzz');

        $this->assertSame('No matches   ', $t->buildLines()[2] ?? '', 'the shipped en copy');

        $reworded = self::withFlexboxCatalog(
            ['table.no_matches' => 'nada'],
            static fn(): array => $t->buildLines(),
        );
        $this->assertSame('nada         ', $reworded[2] ?? '', 'the override reached the frame');
    }

    public function testTheDefaultRowTextRidesTheFrameKey(): void
    {
        // A reworded default must not idle-silence a delta frame: the key
        // folds the copy the table RENDERS, never a placeholder for null.
        $t = Table::new()
            ->addColumn(Column::new('A', 5))
            ->withRow(['x'])
            ->withFilter('zzz');

        $before = $t->frameKey();
        $after = self::withFlexboxCatalog(
            ['table.no_matches' => 'nada'],
            static fn(): string => $t->frameKey(),
        );
        $this->assertNotSame($before, $after, 'reworded default copy must change the key');
    }

    /**
     * Point the flexbox i18n namespace at a throwaway catalog for one
     * callback, then restore the shipped lang/ directory: T caches per
     * namespace, so an override must never outlive the test that made it.
     *
     * @param array<string, string> $translations
     * @param callable(): mixed     $body
     */
    private static function withFlexboxCatalog(array $translations, callable $body): mixed
    {
        $dir = \sys_get_temp_dir() . '/flexbox-lang-' . \uniqid('', true);
        \mkdir($dir, 0o700, true);
        \file_put_contents(
            $dir . '/en.php',
            "<?php\n\ndeclare(strict_types=1);\n\nreturn " . \var_export($translations, true) . ";\n",
        );
        \SugarCraft\Core\I18n\T::overrideNamespace('flexbox', $dir);
        try {
            return $body();
        } finally {
            \SugarCraft\Core\I18n\T::overrideNamespace('flexbox', \dirname(__DIR__) . '/lang');
            \unlink($dir . '/en.php');
            \rmdir($dir);
        }
    }

    public function testNoDataIsNotNoMatch(): void
    {
        // Nothing was ever added: neither an opt-in message nor the
        // default row paints — the app owns its empty canvas.
        $u = Table::new()
            ->addColumn(Column::new('A', 5))
            ->withEmptyText('nope')
            ->withFilter('anything');
        $this->assertCount(2, $u->buildLines());
        $this->assertSame(0, $u->totalRowCount());

        $bare = Table::new()
            ->addColumn(Column::new('A', 5))
            ->withFilter('anything');
        $this->assertCount(
            2,
            $bare->buildLines(),
            'the default row is a NO-MATCH row, never a no-data row',
        );
    }

    public function testTheRowCountPairNamesTheState(): void
    {
        $t = Table::new()
            ->addColumn(Column::new('A', 5))
            ->withRow(['x'])
            ->withFilter('zzz');

        $this->assertSame(1, $t->totalRowCount(), 'supplied rows');
        $this->assertSame(0, $t->rowCount(), 'settled view');
        $this->assertSame('zzz', $t->filterText());
        $this->assertSame('', $t->clearFilter()->filterText());
    }

    public function testEmptyTextSanitizesAtIngressAndTruncatesToTheSpan(): void
    {
        $t = Table::new()
            ->addColumn(Column::new('A', 3))
            ->withRow(['x'])
            ->withFilter('zzz')
            ->withEmptyText("escape \x1b[2J " . str_repeat('wide', 10));

        $row = $t->buildLines()[2] ?? '';
        $this->assertStringNotContainsString("\x1b", $row);
        $this->assertSame(3, Width::string($row), 'the message never outgrows the frame');
    }

    // ---- themable ruler runes (FBX-42) ----------------------------------

    public function testAnAsciiThemeRendersAnAllAsciiFrame(): void
    {
        $t = Table::new()
            ->addColumn(Column::new('A', 3))
            ->addColumn(Column::new('B', 3))
            ->withSeparator('|')
            ->withRulerChars('-', '+')
            ->withRow(['1', '2']);

        $this->assertSame(
            ['A  |B  ', '---+---', '1  |2  '],
            $t->buildLines(),
            'the ruler stops smuggling unicode into an ASCII frame'
        );
        $this->assertMatchesRegularExpression('/^[\x20-\x7E]*$/m', \implode("\n", $t->buildLines()));
    }

    public function testTheRulerCharDoorRefusesOffByOneRunes(): void
    {
        $t = Table::new()->addColumn(Column::new('A', 3));

        try {
            $t->withRulerChars('--', '+');
            $this->fail('a two-cell fill must refuse');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('ruler fill', $e->getMessage());
        }

        try {
            $t->withRulerChars('-', '');
            $this->fail('a zero-cell joint must refuse');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('ruler joint', $e->getMessage());
        }

        // Two runes measure two cells: refused too, so the ruler can
        // never outgrow the header arithmetic.
        try {
            $t->withRulerChars('──', '+');
            $this->fail('a two-cell fill must refuse');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('2 cells', $e->getMessage());
        }
    }

    public function testDefaultRulerRunesStayTheShippedBytes(): void
    {
        // Zero-move guard: with the door added in FBX-42, the DEFAULT
        // ruler is still '─' fill with a '┬' struck from the separator's
        // cell width — the whole suite's goldens are the loud version of
        // this pin.
        $t = Table::new()
            ->addColumn(Column::new('A', 2))
            ->addColumn(Column::new('B', 2))
            ->withRow(['1', '2']);

        $this->assertSame(['A  │ B ', '───┬───', '1  │ 2 '], $t->buildLines());
    }

    // ---- themable sort arrows (FBX-S29) ---------------------------------

    public function testSortArrowsThemeTheHeaderUnderAnAsciiFrame(): void
    {
        $t = Table::new()
            ->addColumn(Column::new('A', 4))
            ->addColumn(Column::new('B', 4))
            ->withSeparator('|')
            ->withRulerChars('-', '+')
            ->withSortArrows('v', '^')
            ->withRow(['1', '2']);

        // Both polarities pinned through the same door.
        $asc = $t->withSort(0, true);
        $desc = $t->withSort(0, false);
        $this->assertSame(
            ['v A |B   ', '----+----', '1   |2   '],
            $asc->buildLines(),
            'ascending paints the themed arrow'
        );
        $this->assertSame(
            ['^ A |B   ', '----+----', '1   |2   '],
            $desc->buildLines(),
            'descending paints the themed arrow'
        );
        foreach ([$asc, $desc] as $polarity) {
            $this->assertMatchesRegularExpression(
                '/^[\x20-\x7E]*$/m',
                \implode("\n", $polarity->buildLines()),
                'the themed frame stays all ASCII'
            );
        }
    }

    public function testTheSortArrowDoorRefusesOffByOneRunes(): void
    {
        $t = Table::new()->addColumn(Column::new('A', 3));

        try {
            $t->withSortArrows('vv', '^');
            $this->fail('a two-cell arrow must refuse');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('ascending sort arrow', $e->getMessage());
        }

        try {
            $t->withSortArrows('v', '');
            $this->fail('a zero-cell arrow must refuse');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('descending sort arrow', $e->getMessage());
        }

        // A control sequence sanitizes to nothing: refused too, so no
        // escape bytes can ride the arrow into the header.
        try {
            $t->withSortArrows("\x1b[1m", '^');
            $this->fail('a control-byte arrow must refuse');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('ascending sort arrow', $e->getMessage());
        }

        // Two runes measure two cells: refused by the cell count.
        try {
            $t->withSortArrows('──', '^');
            $this->fail('a two-cell arrow must refuse');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('2 cells', $e->getMessage());
        }
    }

    public function testDefaultSortArrowsStayTheShippedBytes(): void
    {
        // Zero-move guard: with the door added in FBX-S29, the DEFAULT
        // header still paints '▲ ' / '▼ ' — the suite's sort
        // goldens are the loud version of this pin.
        $t = Table::new()
            ->addColumn(Column::new('A', 4))
            ->addColumn(Column::new('B', 4))
            ->withRow(['1', '2']);

        $this->assertSame(['▲ A  │ B   ', '─────┬─────', '1    │ 2   '],
            $t->withSort(0, true)->buildLines());
        $this->assertSame(['▼ A  │ B   ', '─────┬─────', '1    │ 2   '],
            $t->withSort(0, false)->buildLines());
    }

    // ---- hidden (width-0) columns (FBX-34) ------------------------------

    public function testHiddenMiddleColumnEmitsNeitherCellNorJoint(): void
    {
        $t = Table::new()
            ->addColumn(Column::new('A', 3))
            ->addColumn(Column::new('H', 0))
            ->addColumn(Column::new('B', 3))
            ->withRow(['1', '2', '3']);

        $this->assertSame(
            ['A   │ B  ', '────┬────', '1   │ 3  '],
            $t->buildLines(),
            'no " │  │ " joint pairs and no "─┬─┬─" ruler clusters'
        );
        $this->assertSame(9, $t->computeTotalWidth(), 'arithmetic counts the same joints the bytes emit');
    }

    public function testHiddenEdgeColumnsLeaveTheFrameClean(): void
    {
        $t = Table::new()
            ->addColumn(Column::new('H', 0))
            ->addColumn(Column::new('A', 3))
            ->addColumn(Column::new('T', 0))
            ->withRow(['x', 'y', 'z']);

        $this->assertSame(['A  ', '───', 'y  '], $t->buildLines());
        $this->assertSame(3, $t->computeTotalWidth());
    }

    public function testTheFocusMarkerRidesTheFirstVisibleColumn(): void
    {
        $t = Table::new()
            ->addColumn(Column::new('H', 0))
            ->addColumn(Column::new('A', 6))
            ->withRow(['x', 'y'])
            ->withCursorMarker('>')
            ->withCursor(0);

        $lines = $t->buildLines();
        // Hidden column one is not a cell to mark; the marker lands on
        // the first VISIBLE column's allocated width.
        $this->assertSame('>y    ', $lines[2]);
    }

    public function testEveryColumnHiddenCollapsesTheFrameToZeroWidth(): void
    {
        $t = Table::new()
            ->addColumn(Column::new('H', 0))
            ->addColumn(Column::new('K', 0))
            ->withRow(['x', 'y']);

        $this->assertSame(['', '', ''], $t->buildLines());
        $this->assertSame(0, $t->computeTotalWidth());
    }

    // ---- authored secondary tiebreak (FBX-37) ---------------------------

    public function testAuthoredPrioritiesBreakThePrimaryTieInOrder(): void
    {
        $t = Table::new()
            ->addColumn(Column::new('City', 8)->sorted(1, 1))     // asc, first tiebreak
            ->addColumn(Column::new('Region', 8)->sorted(-1, 2))  // desc, second tiebreak
            ->addColumn(Column::new('Name', 8))                   // clicked primary
            ->addRow(['Paris', 'north', 'x'])
            ->addRow(['Berlin', 'north', 'x'])
            ->addRow(['Paris', 'south', 'x'])
            ->withSort(2, true); // every Name ties at 'x'

        // City asc puts Berlin first; the two Paris rows tie on City and
        // fall to Region DESC — 'south' before 'north'.
        $this->assertSame(
            [['Berlin', 'north', 'x'], ['Paris', 'south', 'x'], ['Paris', 'north', 'x']],
            array_map(static fn(int $i): array => $t->rawCurrentRow() ?? [], [])
                ?: array_values(array_map(
                    static fn(string $line): array => array_map('trim', explode(' │ ', $line)),
                    array_slice($t->buildLines(), 2)
                )),
        );
    }

    public function testUnprioritisedSecondaryIsConsultedAfterNumberedOnes(): void
    {
        // Region (priority 1) must outrank City (authored, priority 0):
        // rows chosen so the two legs DISAGREE — the visible order names
        // the winner.
        $t = Table::new()
            ->addColumn(Column::new('City', 8)->sorted(-1, 0))    // desc, unprioritized
            ->addColumn(Column::new('Region', 8)->sorted(1, 1))   // asc, FIRST tiebreak
            ->addColumn(Column::new('Name', 6))
            ->addRow(['Paris', 'south', 'x'])
            ->addRow(['Berlin', 'north', 'x'])
            ->withSort(2, true);

        // City desc alone would lead with Paris; Region asc (north <
        // south) outranks it, so Berlin leads.
        $this->assertSame('Berlin', $this->dataColumn($t, 0)[0]);
    }

    public function testTheSortClickNeverTouchesAuthoredColumns(): void
    {
        $t = Table::new()
            ->addColumn(Column::new('City', 8)->sorted(-1, 3))
            ->addColumn(Column::new('Name', 8))
            ->addRow(['Paris', 'a'])
            ->addRow(['Berlin', 'b'])
            ->withSort(1, true);

        $this->assertSame(-1, $t->columns()[0]->sortDir(), 'the click owns column 1, not column 0');
        $this->assertSame(3, $t->columns()[0]->sortPriority());
        $this->assertSame(0, $t->columns()[1]->sortDir(),
            'the active column is not stamped — the Table answers its arrow from click state');
    }

    public function testHeaderShowsAuthoredArrowsBesideTheActiveOne(): void
    {
        $t = Table::new()
            ->addColumn(Column::new('City', 8)->sorted(-1, 1))
            ->addColumn(Column::new('Name', 8))
            ->addRow(['Paris', 'a'])
            ->withSort(1, true); // active ascending

        $header = $t->buildLines()[0];
        $this->assertStringContainsString('▼ City', $header, 'authored secondary renders its own arrow');
        $this->assertStringContainsString('▲ Name', $header, 'the active column arrow comes from the Table state');
    }

    public function testNumericSortKeepsEveryDigitBeyondFloatPrecision(): void
    {
        // A float cast collapses 10^18 and 10^18+1 onto the SAME double,
        // and the stable sort then answers in insertion order — silent
        // wrongness. Digit-only cells compare exactly at any magnitude.
        $t = Table::new()
            ->addColumn(Column::new('N', 22))
            ->addRow(['1000000000000000001']) // deliberately FIRST
            ->addRow(['1000000000000000000'])
            ->addRow(['999999999999999999'])
            ->withSort(0, true);

        $this->assertSame(
            ['999999999999999999', '1000000000000000000', '1000000000000000001'],
            $this->dataColumn($t),
            'ascending must order by VALUE, not by float coincidence'
        );
    }

    public function testLeadingZerosAreTheSameNumberAndTieByStability(): void
    {
        // '007' == '7' numerically: exact decimal compare calls them
        // equal, and the settle's stable sort keeps insertion order
        // (007 before 7 here — a raw strlen compare would instead park
        // the longer spelling last).
        $t = Table::new()
            ->addColumn(Column::new('N', 6))
            ->addRow(['007'])
            ->addRow(['7'])
            ->addRow(['6'])
            ->withSort(0, true);

        $this->assertSame(['6', '007', '7'], $this->dataColumn($t));
    }

    public function testNumericFirstLaneSurvivesMixedColumns(): void
    {
        // The documented lane rule: two numeric cells compare as numbers
        // (9 before 10), and the whole numeric block precedes text.
        $t = Table::new()
            ->addColumn(Column::new('N', 8))
            ->addRow(['apple'])
            ->addRow(['10'])
            ->addRow(['9'])
            ->withSort(0, true);

        $this->assertSame(['9', '10', 'apple'], $this->dataColumn($t));
    }

    public function testFoldCacheServesFiveKeystrokesAndStaysHonestOnAppends(): void
    {
        // The cache is index-addressed over append-only allRows, so it
        // cannot answer stale for existing rows; an append adds a NEW
        // index the cache folds fresh on first touch.
        $t = Table::new()
            ->addColumn(Column::new('N', 12))
            ->addRow(['Straße'])
            ->addRow(['Berlin']);
        $f = $t->withFilter('strasse');
        $this->assertSame(1, $f->rowCount());
        $g = $f->withFilter('stra'); // cached keys, second settle
        $this->assertSame(1, $g->rowCount());
        $h = $g->addRow(['STRASSE']); // new index, folded on demand
        $this->assertSame(2, $h->withFilter('stra')->rowCount());
    }

    public function testStringSortIsCaseInsensitiveAcrossTheBinaryOrderBoundary(): void
    {
        // Binary strcmp would put uppercase 'B' (0x42) before lowercase
        // 'a' (0x61); the documented Unicode case fold must not.
        $t = Table::new()
            ->addColumn(Column::new('Name', 8))
            ->addRow(['B'])
            ->addRow(['a'])
            ->sortBy(0, true);
                $lines = $t->buildLines();
        // header + ruler + two data rows; 'a' must be the first data line.
        $this->assertStringContainsString('a', $lines[2]);
        $this->assertStringNotContainsString('B', $lines[2]);
        $this->assertStringContainsString('B', $lines[3]);
    }

    // ---- cursor affordance (finding-019 / finding-023, FBX-08) ----------

    public function testCursorStyleSpansSeparatorJoints(): void
    {
        $t = Table::new()
            ->withColumn(Column::new('Name', 10))
            ->withColumn(Column::new('Num', 5))
            ->withRow(['Alice', '1'])
            ->withCursorStyle('7');

        $line = $t->buildLines()[2]; // cursor defaults to row 0

        // The whole imploded row rides inside ONE style span: the ' │ '
        // joint renders reverse-video, not as an unstyled gutter between
        // per-cell runs (finding-019).
        $this->assertSame("\x1b[7mAlice      │ 1    \x1b[0m", $line);
        // Probe: no reset gap anywhere before the closing reset.
        $this->assertSame(1, substr_count($line, "\x1b[0m"));
    }

    public function testCursorMarkerLandsOnlyOnFocusedRow(): void
    {
        $t = Table::new()
            ->withColumn(Column::new('Name', 8))
            ->withColumn(Column::new('Num', 4))
            ->withRow(['Alice', '1'])
            ->withRow(['Bob', '2'])
            ->withCursorMarker('> ')
            ->withCursor(0);

        $lines = $t->buildLines();
        // Marker + value inside the allocated 8 cells, so the row keeps its
        // exact pre-marker width.
        $this->assertSame('> Alice  │ 1   ', $lines[2]);
        $this->assertSame('Bob      │ 2   ', $lines[3]);
    }

    public function testCursorMarkerKeepsFrameDimensionsStable(): void
    {
        $base = Table::new()
            ->withColumn(Column::new('Name', 8))
            ->withColumn(Column::new('Num', 4))
            ->withRow(['Alice', '1'])
            ->withRow(['Bob', '2']);

        $marked = $base->withCursorMarker("\u{25B6}\u{25B6}")->withCursor(1);

        foreach ($base->buildLines() as $i => $plainLine) {
            $this->assertSame(
                Width::string($plainLine),
                Width::string($marked->buildLines()[$i]),
                "line {$i} must keep its cell width under the marker"
            );
        }
    }

    public function testCursorMarkerRidesInsideTheRowStyleSpan(): void
    {
        $t = Table::new()
            ->withColumn(Column::new('Name', 8))
            ->withRow(['Alice'])
            ->withCursorMarker('> ')
            ->withCursorStyle('7');

        // Focus stays one solid run: style -> marker -> cell -> reset.
        $this->assertSame("\x1b[7m> Alice \x1b[0m", $t->buildLines()[2]);
    }

    public function testCursorMarkerIsSanitizedAtIngress(): void
    {
        $t = Table::new()
            ->withColumn(Column::new('Name', 8))
            ->withRow(['Alice'])
            ->withCursorMarker("\x1b[7m>"); // smuggled styling must not survive

        $this->assertStringNotContainsString("\x1b", $t->buildLines()[2]);
    }

    public function testCursorMarkerDefaultIsByteStable(): void
    {
        $t = Table::new()
            ->withColumn(Column::new('Name', 8))
            ->withRow(['Alice'])
            ->withCursorStyle('7');

        $this->assertSame($t->buildLines(), $t->withCursorMarker('')->buildLines());
    }

    // ---- FBX-10: per-render row-line memo + withVisibleRange -----------

    /** Twelve rows, cursor style AND marker armed — the memo's hazard set. */
    private function memoTable(): Table
    {
        $t = Table::new()
            ->withColumn(Column::new('Name', 8))
            ->withColumn(Column::new('City', 6))
            ->withCursorStyle('7')
            ->withCursorMarker('> ');
        foreach ([
            ['Alice', 'Berlin'], ['Bob', 'Cairo'], ['Carol', 'Delhi'],
            ['Dave', 'Egypt'], ['Erin', 'Florence'], ['Fay', 'Genoa'],
            ['Gus', 'Hanoi'], ['Hal', 'Innsbruck'], ['Ivy', 'Jersey'],
            ['Jo', 'Kyiv'], ['Kim', 'Lima'], ['Lou', 'Madrid'],
        ] as $row) {
            $t = $t->withRow($row);
        }
        return $t;
    }

    public function testMemoKeepsCursorSweepByteIdenticalToFreshBuilds(): void
    {
        // One chain accumulates memo history across every frame; a twin
        // built from scratch per cursor answers must agree byte for byte.
        // Poison classes pinned here: a cursored line surviving its own
        // cursor move (reverse-video ghost on the wrong row) and a stale
        // marker frame.
        $swept = $this->memoTable();
        foreach ([0, 5, 11, 3, 0, 9] as $cursor) {
            $swept = $swept->withCursor($cursor);
            $fresh = $this->memoTable()->withCursor($cursor);
            $this->assertSame(
                $fresh->buildLines(),
                $swept->buildLines(),
                "cursor {$cursor} frame must equal a fresh memoless build"
            );
        }
    }

    public function testMemoInvalidatesOnLayoutAndContentChanges(): void
    {
        // Separator and column changes ride INSIDE every cached row;
        // appends and re-sorts move content between row indices. The
        // twin-oracle comparison catches any class of stale hit.
        $t = $this->memoTable();
        $t->buildLines();

        $t2 = $t->withSeparator(' | ')->withCursor(4);
        $fresh2 = $this->memoTable()->withSeparator(' | ')->withCursor(4);
        $this->assertSame($fresh2->buildLines(), $t2->buildLines());

        $t3 = $t2->withColumn(Column::new('Flag', 4))->withRow(['Mia', 'Oslo'])->withCursor(6);
        $fresh3 = $this->memoTable()
            ->withSeparator(' | ')
            ->withColumn(Column::new('Flag', 4))
            ->withRow(['Mia', 'Oslo'])
            ->withCursor(6);
        $this->assertSame($fresh3->buildLines(), $t3->buildLines());

        // Descending re-sort places different names at the same indices.
        $t4 = $t3->withSort(0, false)->withCursor(2);
        $fresh4 = $this->memoTable()
            ->withSeparator(' | ')
            ->withColumn(Column::new('Flag', 4))
            ->withRow(['Mia', 'Oslo'])
            ->withSort(0, false)
            ->withCursor(2);
        $this->assertSame($fresh4->buildLines(), $t4->buildLines());
    }

    public function testWindowKeepsViewIndexForPositionSensitiveFormatters(): void
    {
        // Column::padded() hands the formatter the VIEW index; a window
        // must not renumber rows, or a parity-stripe formatter flips.
        $parity = static fn(string $v, int $ri): string => ($ri % 2) === 1 ? "[{$v}]" : $v;
        $t = Table::new()
            ->withColumn(Column::new('Name', 8)->withFormatter($parity))
            ->withColumn(Column::new('City', 6)->withFormatter($parity));
        foreach ([
            ['Alice', 'Berlin'], ['Bob', 'Cairo'], ['Carol', 'Delhi'], ['Dave', 'Egypt'],
            ['Erin', 'Florence'], ['Fay', 'Genoa'], ['Gus', 'Hanoi'], ['Hal', 'Innsbruck'],
        ] as $row) {
            $t = $t->withRow($row);
        }

        $full = $t->buildLines();
        $windowed = $t->withVisibleRange(2, 6)->buildLines();

        // Header + ruler always paint; the windowed data lines are exactly
        // the full-frame bytes of view rows 2..5 (full indices 4..7) — the
        // [bracket] parity markers on rows 3/5 prove the formatter saw
        // view indices, not window positions.
        $this->assertSame(
            array_merge([$full[0], $full[1]], array_slice($full, 4, 4)),
            $windowed
        );
    }

    public function testOpenEndedWindowRendersHeadPlusTailRows(): void
    {
        $t = $this->memoTable();
        $full = $t->buildLines();
        $this->assertSame(
            array_merge([$full[0], $full[1]], array_slice($full, 5)),
            $t->withVisibleRange(3)->buildLines()
        );
    }

    public function testWindowPastEndRendersHeadOnly(): void
    {
        $t = $this->memoTable();
        $full = $t->buildLines();
        $this->assertSame(
            [$full[0], $full[1]],
            $t->withVisibleRange(30, 40)->buildLines()
        );
    }

    public function testVisibleRangeRefusesNegativeStart(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Table::new()->withVisibleRange(-1);
    }

    public function testVisibleRangeRefusesEndAtOrBeforeStart(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Table::new()->withVisibleRange(2, 2);
    }

    public function testCursorOutsideWindowPaintsNoFocusRow(): void
    {
        $t = $this->memoTable();
        $inside = $t->withCursor(3)->withVisibleRange(2, 6)->buildLines();
        // Window [2,6) → lines: head, ruler, rows 2,3,4,5. Row 3 is line 3.
        $this->assertStringStartsWith("\x1b[7m> ", $inside[3]);

        $outside = $t->withCursor(9)->withVisibleRange(2, 6)->buildLines();
        foreach ($outside as $i => $line) {
            $this->assertStringNotContainsString("\x1b[7m", $line, "line {$i}");
        }
        // And the unseen cursor frame must not poison the memo for later
        // plain renders of the same rows.
        $again = $t->withCursor(9)->withVisibleRange(2, 6)->withCursor(4)->withVisibleRange(0);
        $this->assertSame(
            $this->memoTable()->withCursor(4)->buildLines(),
            $again->buildLines()
        );
    }

    // ---- FBX-S33: cursor-in-window visibility (sugar-flexbox-051) ----

    public function testCursorPaintedAnswersTrueInsideAndFalseOutsideWindow(): void
    {
        $t = $this->memoTable();
        $this->assertTrue($t->withCursor(3)->withVisibleRange(2, 6)->cursorPainted());
        $this->assertFalse($t->withCursor(9)->withVisibleRange(2, 6)->cursorPainted());
        $this->assertFalse($t->withCursor(1)->withVisibleRange(2, 6)->cursorPainted());
        // Walking past the window is now NOTICEABLE: the frame still
        // paints no marker (pinned above), but the query says so.
        $walked = $t->withCursor(3)->withVisibleRange(2, 6)->withCursor(9);
        $this->assertFalse($walked->cursorPainted());
        $this->assertStringNotContainsString("\x1b[7m", implode("\n", $walked->buildLines()));
        // Default window paints everything, so any addressed cursor paints.
        $this->assertTrue($t->withCursor(11)->cursorPainted());
        // Open-ended floor: at/above the floor paints, below it does not.
        $this->assertTrue($t->withCursor(3)->withVisibleRange(3)->cursorPainted());
        $this->assertFalse($t->withCursor(2)->withVisibleRange(3)->cursorPainted());
    }

    public function testCursorPaintedFalseWhenViewHoldsNoRows(): void
    {
        // The one legal null-cursor state: an empty view holding index 0.
        $t = Table::new()->withColumn(Column::new('Name', 8));
        $this->assertFalse($t->cursorPainted());
        // A filter that ate every row leaves the cursor off the view too.
        $gone = $this->memoTable()->withCursor(4)->withFilter('zzz-no-match');
        $this->assertFalse($gone->cursorPainted());
    }

    public function testCursorFollowingSlidesClosedWindowDownKeepingHeight(): void
    {
        $t = $this->memoTable();
        $followed = $t->withCursor(3)->withVisibleRange(2, 6)->withCursorFollowing(9);
        $this->assertTrue($followed->cursorPainted());
        $lines = $followed->buildLines();
        // Header + ruler + 4 data rows: the window slid to [6,10), the
        // followed row lands on the bottom edge, the height is untouched.
        $this->assertCount(6, $lines);
        $this->assertStringStartsWith("\x1b[7m> ", $lines[5]);
        // And the slid window is the very slice of the full frame.
        $full = $t->withCursor(9)->buildLines();
        $this->assertSame(array_merge([$full[0], $full[1]], array_slice($full, 8, 4)), $lines);
    }

    public function testCursorFollowingSlidesClosedWindowUpToTopEdge(): void
    {
        $t = $this->memoTable();
        $followed = $t->withVisibleRange(5, 9)->withCursorFollowing(0);
        $this->assertTrue($followed->cursorPainted());
        $lines = $followed->buildLines();
        $this->assertCount(6, $lines);
        $this->assertStringStartsWith("\x1b[7m> ", $lines[2]);
    }

    public function testCursorFollowingLeavesPaintedCursorAndWindowAlone(): void
    {
        $t = $this->memoTable();
        $this->assertSame(
            $t->withCursor(3)->withVisibleRange(2, 6)->buildLines(),
            $t->withCursor(3)->withVisibleRange(2, 6)->withCursorFollowing(3)->buildLines(),
            'A cursor already inside the window must not move it.'
        );
    }

    public function testCursorFollowingLowersOpenEndedWindowFloor(): void
    {
        $t = $this->memoTable();
        $followed = $t->withVisibleRange(5)->withCursorFollowing(2);
        $this->assertTrue($followed->cursorPainted());
        // Floor 5→2, still open-ended: rows 2..11 all paint.
        $this->assertCount(12, $followed->buildLines());
    }

    public function testCursorFollowingRefusesOutOfRangeCursor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->memoTable()->withVisibleRange(2, 6)->withCursorFollowing(12);
    }
    // ---- FBX-S02: settle/append caches (sugar-flexbox-003, -008, -037) ----
    //
    // The caches are invisible: every pin here either reads internal
    // cache state through reflection to state the invalidation law
    // directly, compares a cache-served frame against a fresh-build twin
    // byte for byte, or bounds wall time GENEROUSLY (>= 4x the measured
    // cure on this machine) so the shape — not the constant — is what a
    // regression moves. Baselines from the finding: 8k appends + rowCount
    // = 5,493 ms unsorted and 291,398 ms sorted; 50 filter-only settles on
    // 8k rows = 3,544 ms; the deep-window skip cost ≈ 0.4 ms/frame at 10k.

    public function testFoldCacheSurvivesAppendsWithoutBeingNulled(): void
    {
        // sugar-flexbox-003 (a): the fold is index-addressed over
        // append-only allRows, so an append must EXTEND the cache, never
        // drop it. The old withRow() set foldedCells => null on every
        // clone, charging each settle of a streaming feed a cold
        // re-normalisation of the whole table.
        $t = Table::new()
            ->withColumn(Column::new('N', 10));
        foreach (['alpha', 'Beta', 'gamma'] as $v) {
            $t = $t->withRow([$v]);
        }
        $folded = new \ReflectionProperty(Table::class, 'foldedCells');

        $settled = $t->withFilter('stra');
        $this->assertSame(0, $settled->rowCount(), 'nothing matches yet; the settle still folds every row');
        $this->assertIsArray($folded->getValue($settled), 'the settle populated the fold cache');
        $this->assertCount(3, $folded->getValue($settled));

        $appended = $settled->withRow(['Straße']);
        $carried = $folded->getValue($appended);
        $this->assertIsArray($carried, 'an append must PRESERVE the fold cache, not null it');
        $this->assertCount(3, $carried, 'the existing indices ride through untouched');

        $this->assertSame(1, $appended->rowCount(), 'the appended row folds on demand and matches');
        $this->assertCount(4, $folded->getValue($appended), 'the cache extended, never rebuilt');
    }

    public function testStreamingFeedWithSortActiveMatchesBatchSortByteForByte(): void
    {
        // The permutation carry and the memoized key vectors must reorder
        // nothing the old decorate-sort would have missed: a feed that
        // settles after every append has to render EXACTLY the table a
        // batch build + single sort produces — including the tie law
        // (equal keys keep insertion order; the binary upper-bound
        // insertion lands a new row after every equal older row).
        // NIT-2 (sugar-flexbox-STEP-02 r1): the sort column mixes
        // digit-only cells with alnum-numeric ones — '1a' is not
        // is_numeric, '2.5' is not digit-only — so the oracle runs over
        // cross-lane data: the carry gate parks this column on the cold
        // decorate-sort every settle, and the tie law (the two '10's)
        // is answered by the stable full usort.
        $rows = [
            ['Ann', '10'], ['straße', '2'], ['Ärger', '1a'], ['Zoe', '100'],
            ['strasse', '3'], ['amy', '7'], ['BO', '2.5'], ['Änn', '10'],
        ];
        $feed = Table::new()
            ->withColumn(Column::new('Name', 9))
            ->withColumn(Column::new('N', 5))
            ->withSort(1, true);
        foreach ($rows as $r) {
            $feed = $feed->withRow($r);
            $feed->rowCount(); // settle every append
        }
        $batch = Table::new()
            ->withColumn(Column::new('Name', 9))
            ->withColumn(Column::new('N', 5));
        foreach ($rows as $r) {
            $batch = $batch->withRow($r);
        }
        $batch = $batch->withSort(1, true);
        $this->assertSame($batch->render(), $feed->render());

        // A mid-feed state cycle (direction flip, filter, clear) driven
        // per-append must agree with the same cycle batched at the end.
        $cycled = Table::new()
            ->withColumn(Column::new('Name', 9))
            ->withColumn(Column::new('N', 5))
            ->withSort(1, true);
        foreach ($rows as $i => $r) {
            $cycled = $cycled->withRow($r);
            $cycled->rowCount();
            if ($i === 2) {
                $cycled = $cycled->withSort(1, false);
                $cycled->rowCount();
                $cycled = $cycled->withSort(1, true);
            }
            if ($i === 4) {
                $cycled = $cycled->withFilter('str');
                $cycled->rowCount();
                $cycled = $cycled->clearFilter();
            }
        }
        $cycled->rowCount();
        $this->assertSame($batch->render(), $cycled->render(), 'the transient cycle must leave no residue in the caches');

        // The homogeneous arm: the all-text Name column stays inside one
        // comparator lane, so the warm carry remains live there — and
        // the binary-insertion path must still byte-match its batch
        // twin, fold ties included ('Ann'/'Änn' and 'straße'/'strasse'
        // tie folded and keep insertion order).
        $warmFeed = Table::new()
            ->withColumn(Column::new('Name', 9))
            ->withColumn(Column::new('N', 5))
            ->withSort(0, true);
        foreach ($rows as $r) {
            $warmFeed = $warmFeed->withRow($r);
            $warmFeed->rowCount();
        }
        $warmBatch = Table::new()
            ->withColumn(Column::new('Name', 9))
            ->withColumn(Column::new('N', 5));
        foreach ($rows as $r) {
            $warmBatch = $warmBatch->withRow($r);
        }
        $warmBatch = $warmBatch->withSort(0, true);
        $this->assertSame($warmBatch->render(), $warmFeed->render(), 'the gated warm path stays byte-identical on homogeneous data');
    }

    public function testWarmFeedSettlesIdenticallyToColdBuildOnCycleStraddlingColumns(): void
    {
        // sugar-flexbox-STEP-02 r1 (MAJOR): compareSortKeys() is not
        // transitive ACROSS its three lanes — '2' < '10' < '1a' < '2' is
        // a strict cycle — so the warm binary-insertion carry used to
        // answer with a settle-HISTORY-dependent order on cross-lane
        // columns (repro: set ['10','1a','2','100'] cold [10,1a,2,100]
        // vs warm [10,100,1a,2]; set ['2','1a','10','2b'] cold
        // [10,1a,2,2b] vs warm [1a,2,10,2b]). The carry is now gated on
        // lane-homogeneity, so both witnesses must settle the same
        // however the feed was split, frame bytes included.
        $sets = [['10', '1a', '2', '100'], ['2', '1a', '10', '2b']];
        foreach ($sets as $s => $set) {
            $cold = Table::new()
                ->withColumn(Column::new('K', 6))
                ->withSort(0, true);
            foreach ($set as $v) {
                $cold = $cold->withRow([$v]);
            }
            $cold->rowCount(); // ONE settle at the end: the parent shape

            $everyPrefix = Table::new()
                ->withColumn(Column::new('K', 6))
                ->withSort(0, true);
            foreach ($set as $v) {
                $everyPrefix = $everyPrefix->withRow([$v]);
                $everyPrefix->rowCount(); // settle after every append
            }

            $lateOnly = Table::new()
                ->withColumn(Column::new('K', 6))
                ->withSort(0, true);
            foreach ($set as $i => $v) {
                $lateOnly = $lateOnly->withRow([$v]);
                if ($i === 2) {
                    $lateOnly->rowCount(); // one mid-feed settle, then coast
                }
            }
            $lateOnly->rowCount();

            $this->assertSame(
                $this->dataColumn($cold),
                $this->dataColumn($everyPrefix),
                "cycle set {$s}: a per-append feed must not sort differently from a single settle"
            );
            $this->assertSame(
                $this->dataColumn($cold),
                $this->dataColumn($lateOnly),
                "cycle set {$s}: a coarser settle schedule must not sort differently either"
            );
            $this->assertSame($cold->render(), $everyPrefix->render(), "cycle set {$s}: frame bytes");
        }
    }

    public function testUnsortedStreamingFeedSettlesInIdentity(): void
    {
        // sugar-flexbox-003 (unsorted leg): with neither sort nor filter
        // the settled view IS allRows — the CoW identity settle makes
        // 8k appends + a read per append near-free. Pre-cure this cost
        // 5,493 ms because every settle rebuilt the whole list. Cure
        // measured 119 ms; the 1,000 ms ceiling is 8x headroom and still
        // reddens on any rebuild-per-settle regression.
        $t = Table::new()->withColumn(Column::new('N', 12));
        $start = \hrtime(true);
        for ($i = 0; $i < 8000; $i++) {
            $t = $t->withRow([(string) (($i * 7) % 100000)]);
            $this->assertSame($i + 1, $t->rowCount());
        }
        $ms = (int) ((\hrtime(true) - $start) / 1_000_000);
        $this->assertLessThan(1000, $ms, "8k identity settles took {$ms} ms; the per-settle rebuild is back");
    }

    public function testSortedStreamingFeedStaysSubQuadratic(): void
    {
        // sugar-flexbox-003 (sorted leg): the fold, the key vectors and
        // the permutation all ride across appends, so a sorted feed pays
        // one binary insertion per row instead of a cold decorate-sort of
        // the whole table. Pre-cure: 291,398 ms at 8k (quadratic); cure
        // measured 2,430 ms at 8k and 700 ms at 4k. The pin runs 4k
        // appends under a 4,000 ms ceiling (5.7x headroom); the old
        // quadratic lands near 72,000 ms here.
        $t = Table::new()
            ->withColumn(Column::new('N', 12))
            ->withColumn(Column::new('M', 12))
            ->withSort(0, true);
        $start = \hrtime(true);
        for ($i = 0; $i < 4000; $i++) {
            $t = $t->withRow([(string) (($i * 7) % 100000), 'x']);
            $t->rowCount();
        }
        $ms = (int) ((\hrtime(true) - $start) / 1_000_000);
        $this->assertLessThan(4000, $ms, "4k sorted settles took {$ms} ms; the per-settle re-decorate is back");
        // Shape: doubling the feed must stay WELL under 4x the time —
        // half the size re-measured on the same order.
        $half = Table::new()
            ->withColumn(Column::new('N', 12))
            ->withColumn(Column::new('M', 12))
            ->withSort(0, true);
        $start = \hrtime(true);
        for ($i = 0; $i < 2000; $i++) {
            $half = $half->withRow([(string) (($i * 7) % 100000), 'x']);
            $half->rowCount();
        }
        $halfMs = (int) ((\hrtime(true) - $start) / 1_000_000);
        $this->assertLessThan(4 * $halfMs + 1500, $ms, 'the sorted feed grew quadratically against its half-size run');
    }

    public function testFilterOnlySettlesSkipSortKeyRebuild(): void
    {
        // sugar-flexbox-008: the derived sort-key vectors are memoized
        // per (sortColIndex, secondary declarations, allRows version), so
        // a filter keystroke re-runs ONLY the filter leg. Pre-cure: 50
        // filter-only settles on 8k rows cost 3,544 ms (full re-decorate
        // per keystroke); cure measured 197 ms. The 1,200 ms ceiling is
        // 6x headroom and reddens on any regression that re-derives keys
        // (or re-folds the world) per settle.
        $t = Table::new()
            ->withColumn(Column::new('N', 14))
            ->withColumn(Column::new('M', 14))
            ->withSort(0, true);
        for ($i = 0; $i < 8000; $i++) {
            $t = $t->withRow(['row' . (($i * 31) % 8000), 'val' . ($i % 97)]);
        }
        $t->rowCount(); // one cold settle decorates every row
        $start = \hrtime(true);
        for ($k = 0; $k < 50; $k++) {
            $t->withFilter('al' . ($k % 97))->rowCount();
        }
        $ms = (int) ((\hrtime(true) - $start) / 1_000_000);
        $this->assertLessThan(1200, $ms, "50 filter-only settles took {$ms} ms; the settle re-decorates sort keys again");
    }

    public function testDeepWindowBuildsBySliceNotLinearSkip(): void
    {
        // sugar-flexbox-037: the window is array_slice'd out of the
        // settled list, so a scrolled frame costs its own height, not the
        // scrolled-past prefix. Pre-cure the bare skip loop alone measured
        // ≈80 ms per 200 frames at 10k rows (≈160 ms per 400); cure
        // measured 2.2 ms per 200. The 400-frame run under a 40 ms ceiling
        // is ~8x headroom over the cure and still 4x under the old skip —
        // and the byte-identity of a sliced frame against a walked one is
        // pinned by the window twin tests above, so no per-frame assert
        // (itself tens of ms) belongs inside the timed loop.
        $t = Table::new()->withColumn(Column::new('N', 12));
        for ($i = 0; $i < 10000; $i++) {
            $t = $t->withRow(['r' . $i]);
        }
        $t = $t->withVisibleRange(9900, 9920);
        $first = $t->buildLines();
        $this->assertCount(22, $first); // header + ruler + 20 window rows

        $start = \hrtime(true);
        for ($k = 0; $k < 400; $k++) {
            $t->buildLines();
        }
        $ms = (int) ((\hrtime(true) - $start) / 1_000_000);
        $this->assertSame($first, $t->buildLines(), 'the timed loop must not drift the frame');
        $this->assertLessThan(40, $ms, "400 deep frames took {$ms} ms; the per-frame linear skip is back");
    }

    // ---- terminal-fit door (sugar-flexbox-STEP-04 / sugar-flexbox-011) --

    /** @param list<string> $lines @return list<int> */
    private static function lineCells(array $lines): array
    {
        return \array_map(static fn (string $l): int => Width::string($l), $lines);
    }

    /**
     * @return array{0: Table, 1: int} a 66-cell authored table and its width
     */
    private function wideTable(): Table
    {
        return Table::new()
            ->withColumn(Column::new('Name', 20))
            ->withColumn(Column::new('Age', 20))
            ->withColumn(Column::new('City', 20))
            ->withRow(['Alice', '30', 'New York City, NY'])
            ->withRow(['Bob', '25', 'LA']);
    }

    public function testMaxWidthFitsEveryPhysicalLineIntoTheBudget(): void
    {
        $fit = $this->wideTable()->withMaxWidth(40);

        // The acceptance sentence, measured: NO emitted line exceeds the
        // budget, and the frame spends it exactly — a fit that stopped a
        // cell short would leave the box arithmetic and the bytes apart.
        $cells = self::lineCells($fit->buildLines());
        $this->assertSame([40, 40, 40, 40], $cells);
        $this->assertSame(40, $fit->computeTotalWidth(), 'the arithmetic answers the fitted box, not the authored grid');
        $this->assertStringContainsString('Alice', $fit->render(), 'fitting shrinks cells, it does not drop rows');
    }

    public function testMaxWidthNeverGrowsAFittingTable(): void
    {
        $t = $this->wideTable();
        $this->assertSame(66, $t->computeTotalWidth());

        // A budget wider than the frame is a no-op, byte for byte: the
        // door shrinks, it never stretches a column to fill the box.
        $roomy = $t->withMaxWidth(200);
        $this->assertSame($t->render(), $roomy->render());
        $this->assertSame(66, $roomy->computeTotalWidth());
    }

    public function testMaxWidthShrinksProportionallyByLargestRemainder(): void
    {
        $t = Table::new()
            ->withColumn(Column::new('A', 10))
            ->withColumn(Column::new('B', 20))
            ->withColumn(Column::new('C', 30))
            ->withRow(['aaaaaaaaaa', 'bbbbbbbbbbbbbbbbbbbb', 'cccccccccccccccccccccccccccccc']);
        $this->assertSame(66, $t->computeTotalWidth()); // 60 + 2 joints of 3

        // 40 - 6 joint cells = 34 content cells over rooms [9,19,29]:
        // exact shares 4.89/10.33/15.77 floor to 4/10/15 and the two
        // leftover cells go to the two largest remainders (A .89, C .77),
        // so the ordering of the authored widths survives the shrink.
        $cells = self::lineCells($t->withMaxWidth(40)->buildLines());
        $this->assertSame([40, 40, 40], $cells);
        $header = \explode(' │ ', $t->withMaxWidth(40)->buildLines()[0]);
        $this->assertSame(
            [6, 11, 17],
            \array_map(static fn (string $c): int => Width::string($c), $header),
            'a wide column may lose cells to the fit but never out-ranks a narrow one'
        );
    }

    public function testMaxWidthDropsTheTailWhenCellsCannotFit(): void
    {
        $t = Table::new()
            ->withColumn(Column::new('First', 10))
            ->withColumn(Column::new('Second', 10))
            ->withColumn(Column::new('Third', 10))
            ->withRow(['aaaaaaaaaa', 'bbbbbbbbbb', 'cccccccccc']);
        $this->assertSame(36, $t->computeTotalWidth());

        // Three columns need 3 cells + 6 joint cells = 9; a 7-cell budget
        // cannot give every column its one cell, so the TAIL is hidden —
        // the vocabulary width-0 columns already established (FBX-34).
        $fit  = $t->withMaxWidth(7);
        $lines = $fit->buildLines();
        $this->assertSame([7, 7, 7], self::lineCells($lines));
        $this->assertCount(2, \explode(' │ ', $lines[0]), 'two columns survive the tail drop, not three');
        $this->assertStringNotContainsString('Thi', $lines[0], 'the dropped tail column takes its header with it');
        $this->assertStringStartsWith('Fi │ Se', $lines[0], 'the kept columns shrink in place');
        $this->assertSame(7, $fit->computeTotalWidth());
    }

    public function testMaxWidthRefusesABudgetWithNoCells(): void
    {
        // Fail-closed at the door: 0 asked for a frame with no cell to
        // paint in, and a negative would have reached str_repeat() as a
        // negative count — a ValueError far from the argument bug.
        foreach ([0, -1, -80] as $cells) {
            try {
                Table::new()->withMaxWidth($cells);
                $this->fail("withMaxWidth({$cells}) must refuse");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('>= 1 cell', $e->getMessage());
                $this->assertStringContainsString((string) $cells, $e->getMessage());
            }
        }
    }

    public function testMaxWidthIsImmutableAndClearable(): void
    {
        $t   = $this->wideTable();
        $fit = $t->withMaxWidth(24);

        $this->assertNotSame($t, $fit, 'the door is a with*() door: the receiver is unchanged');
        $this->assertNull($t->maxWidth(), 'unarmed answers null');
        $this->assertSame(24, $fit->maxWidth());
        $this->assertSame(66, $t->computeTotalWidth(), 'the receiver keeps its authored frame');
        $this->assertSame($t->render(), $fit->clearMaxWidth()->render(), 'clearMaxWidth() is exactly the unarmed frame');
        $this->assertNull($fit->clearMaxWidth()->maxWidth());
    }

    public function testMaxWidthLeavesHiddenColumnsOutOfTheFit(): void
    {
        $t = Table::new()
            ->withColumn(Column::new('A', 10))
            ->withColumn(Column::new('Hidden', 0))
            ->withColumn(Column::new('C', 10))
            ->withRow(['aaaaaaaaaa', 'never painted', 'cccccccccc']);
        $this->assertSame(23, $t->computeTotalWidth()); // 20 + ONE joint

        $fit = $t->withMaxWidth(15);
        $lines = $fit->buildLines();
        $this->assertSame([15, 15, 15], self::lineCells($lines));
        $this->assertSame(1, \substr_count($lines[0], '│'), 'a hidden column never buys back a joint under the door');
    }

    public function testMaxWidthClampsWideGlyphsWithoutSplittingAGrapheme(): void
    {
        $t = Table::new()
            ->withColumn(Column::new('City', 12))
            ->withColumn(Column::new('N', 8)->withAlign('right'))
            ->withRow(['東京都市', '12345678']);
        $this->assertSame(23, $t->computeTotalWidth());

        $lines = $t->withMaxWidth(14)->buildLines();
        $this->assertSame([14, 14, 14], self::lineCells($lines));
        foreach ($lines as $line) {
            $this->assertTrue(\mb_check_encoding($line, 'UTF-8'), 'a fit truncation may not cut a multi-byte cluster');
        }
        // The fitted 7 cells hold three whole double-width glyphs (6 cells)
        // plus one pad cell — never a split cluster — and the 4-cell right
        // column keeps its head, which is what truncate-then-pad means.
        $this->assertSame('東京都  │ 1234', $lines[2]);
    }

    public function testMaxWidthKeepsEveryAlignmentAtItsFittedCellCount(): void
    {
        $t = Table::new()
            ->withColumn(Column::new('L', 12))
            ->withColumn(Column::new('C', 12)->withAlign('center'))
            ->withColumn(Column::new('R', 12)->withAlign('right'))
            ->withRow(['ab', 'ab', 'ab']);

        // 20 - 6 joint cells = 14 over rooms [11,11,11]: 5/5/4 cells, and
        // each alignment still lands its short content inside exactly its
        // fitted budget — the padding vocabulary is untouched by the door.
        $lines = $t->withMaxWidth(20)->buildLines();
        $this->assertSame([20, 20, 20], self::lineCells($lines));
        $cells = \explode(' │ ', $lines[2]);
        $this->assertSame([5, 5, 4], \array_map(static fn (string $c): int => Width::string($c), $cells));
        $this->assertSame('ab   ', $cells[0], 'left pads right');
        $this->assertSame(' ab  ', $cells[1], 'center pads both sides');
        $this->assertSame('  ab', $cells[2], 'right pads left');
    }

    public function testMaxWidthKeepsTheCursorMarkerInsideTheBudget(): void
    {
        $fit = $this->wideTable()
            ->withCursor(0)
            ->withCursorMarker('> ')
            ->withCursorStyle('1')
            ->withMaxWidth(18);

        // The marker rides INSIDE the first painted column's allocation
        // (finding-023), so a fitted frame is the same rectangle as an
        // unfitted one: focus never widens the line back past the door.
        $this->assertSame([18, 18, 18, 18], self::lineCells($fit->buildLines()));
        $this->assertStringContainsString('> ', $fit->render());
    }

    public function testMaxWidthFitsTheNoMatchSpanningRow(): void
    {
        $fit = $this->wideTable()->withFilter('zzzz no such row')->withMaxWidth(30);
        $this->assertSame([30, 30, 30], self::lineCells($fit->buildLines()));
        $this->assertStringContainsString('No', $fit->render(), 'the library copy still spans the fitted frame');
    }

    public function testMaxWidthRefitsAfterTheLayoutMovesUnderTheDoor(): void
    {
        // The painted layout is memoized on (layoutVersion, budget); a
        // column appended or a separator re-themed under an armed door must
        // re-fit, not serve the cached rectangle.
        $fit = $this->wideTable()->withMaxWidth(30);
        $this->assertSame([30, 30, 30, 30], self::lineCells($fit->buildLines()));

        $grown = $fit->withColumn(Column::new('Note', 30))->withRow(['a', 'b', 'c', 'd']);
        $this->assertSame([30, 30, 30, 30, 30], self::lineCells($grown->buildLines()));

        $themed = $grown->withSeparator('|');
        $this->assertSame([30, 30, 30, 30, 30], self::lineCells($themed->buildLines()));
    }

    public function testMaxWidthFitsAZeroCellSeparator(): void
    {
        $t = Table::new()
            ->withColumn(Column::new('A', 10))
            ->withColumn(Column::new('B', 10))
            ->withSeparator('')
            ->withRow(['aaaaaaaaaa', 'bbbbbbbbbb']);
        $this->assertSame(20, $t->computeTotalWidth());

        $fit = $t->withMaxWidth(12);
        $this->assertSame([12, 12, 12], self::lineCells($fit->buildLines()));
        $this->assertSame('A     B     ', \explode("\n", $fit->render())[0], '12 cells split 6/6 with no joint to pay');
    }

    public function testMaxWidthOnAnEmptyTablePaintsNothing(): void
    {
        $this->assertSame([], Table::new()->withMaxWidth(5)->buildLines());
        $this->assertSame(0, Table::new()->withMaxWidth(5)->computeTotalWidth());
    }

    public function testMaxWidthKeepsTheTruncationHintOnAShrunkColumn(): void
    {
        // Audit fixer (sugar-flexbox-STEP-04): the fit door's local leg in
        // cellAt() re-implements padded() at the fitted budget, and until
        // now it dropped padded()'s truncation-hint branch. A column
        // authored with a hint that the door then shrinks must STILL end a
        // cut cell with the hint and never gain one on a complete cell —
        // the README contract, measured at the fitted budget, not only the
        // authored one.
        $t = Table::new()
            ->withColumn(Column::new('Path', 10)->withTruncation(TruncatedColumn::HINT))
            ->withColumn(Column::new('Size', 10))
            ->withRow(['a-very-long-path', 'small'])
            ->withRow(['short', 'fits']);

        // 23 authored (10 + 10 + 3 joint); a 16-cell budget shrinks both
        // columns below their authored width, so the hint column takes the
        // fitted local leg rather than padded().
        $fit = $t->withMaxWidth(16);

        $cutCell = null;
        $completeCell = null;
        foreach ($fit->buildLines() as $line) {
            $cells = \explode(' │ ', $line);
            if (\count($cells) !== 2) {
                continue;
            }
            if (\str_contains($cells[1], 'small')) {
                $cutCell = $cells[0];
            } elseif (\str_contains($cells[1], 'fits')) {
                $completeCell = $cells[0];
            }
        }

        $this->assertNotNull($cutCell, 'the overflowing row must be painted');
        $this->assertNotNull($completeCell, 'the fitting row must be painted');

        // The overflowing value is cut at the fitted budget and the hint
        // rides the last cell; the complete value never gains one.
        $this->assertStringEndsWith(
            TruncatedColumn::HINT,
            $cutCell,
            'a hint column shrunk by the fit door must still cut with its hint'
        );
        $this->assertStringNotContainsString(
            TruncatedColumn::HINT,
            $completeCell,
            'a complete cell at the fitted budget never gains the hint'
        );
        $this->assertStringStartsWith('short', $completeCell);
    }

    // ---- bulk doors (sugar-flexbox-STEP-07 / sugar-flexbox-010) ----------

    public function testWithColumnsAppendsTheWholeSetInOneDoor(): void
    {
        $chained = Table::new()
            ->withColumn(Column::new('Name', 10))
            ->withColumn(Column::new('Age', 5))
            ->withColumn(Column::new('City', 8))
            ->withRow(['Alice', '30', 'NYC'])
            ->withRow(['Bob', '25', 'LA']);
        $bulk = Table::new()
            ->withColumns([
                Column::new('Name', 10),
                Column::new('Age', 5),
                Column::new('City', 8),
            ])
            ->withRow(['Alice', '30', 'NYC'])
            ->withRow(['Bob', '25', 'LA']);

        $this->assertSame(3, $bulk->colCount());
        $this->assertSame(
            $chained->render(),
            $bulk->render(),
            'the bulk door must paint exactly what the chained door paints'
        );
    }

    public function testWithRowsAppendsTheWholeSetByteIdentically(): void
    {
        $rows = [];
        for ($i = 0; $i < 50; $i++) {
            $rows[] = ['row' . $i, (string) (($i * 7) % 100)];
        }
        $chained = Table::new()->withColumns([Column::new('Name', 10), Column::new('N', 6)]);
        foreach ($rows as $row) {
            $chained = $chained->withRow($row);
        }
        $bulk = Table::new()
            ->withColumns([Column::new('Name', 10), Column::new('N', 6)])
            ->withRows($rows);

        $this->assertSame(50, $bulk->rowCount());
        $this->assertSame($chained->render(), $bulk->render());
        // The warm carry extends over the whole bulk append, so a sorted
        // settle of a once-fed table matches the per-row feed's settled
        // order — the history-independence law, bulk leg.
        $this->assertSame(
            $chained->withSort(1, false)->render(),
            $bulk->withSort(1, false)->render(),
            'one settle over 50 appended rows must sort like 50 settles of one'
        );
    }

    public function testBulkDoorsOnEmptyListsAreNoOps(): void
    {
        $t = Table::new()->withColumn(Column::new('A', 4))->withRow(['x']);
        $this->assertSame(1, $t->withRows([])->rowCount());
        $this->assertSame(1, $t->withColumns([])->colCount());
        $this->assertSame($t->render(), $t->withRows([])->withColumns([])->render());
    }

    public function testWithRowsRefusesANonArrayElementNamingItsIndex(): void
    {
        $t = Table::new()->withColumn(Column::new('A', 4));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Row at withRows()[1] must be an array of values; string given');
        $t->withRows([['ok'], 'nope']);
    }

    public function testWithRowsKeepsTheSingularDoorPerValueRefusals(): void
    {
        // FBX-S05's resource door rides the bulk path, and the refusal
        // names the row that carried the bad element.
        $t = Table::new()->withColumn(Column::new('A', 4));
        $fh = fopen('php://memory', 'r');
        try {
            $t->withRows([['ok'], [$fh]]);
            $this->fail('withRows() must refuse a resource at the door');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString(
                'column 0 must be a string or scalar; resource',
                $e->getMessage()
            );
            $this->assertStringContainsString('withRows()[1]', $e->getMessage());
        } finally {
            fclose($fh);
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('withRows()[0]: Row value for column 0 must be a string or scalar; array given');
        $t->withRows([[['nested']]]);
    }

    public function testWithRowsRefusesSurplusValuesNamingTheRow(): void
    {
        $t = Table::new()
            ->withColumn(Column::new('A', 4))
            ->withColumn(Column::new('B', 4));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('withRows()[2] got 3 value(s) but the table has 2 column(s) (A, B)');
        $t->withRows([['a', 'b'], ['c', 'd'], ['e', 'f', 'ghost']]);
    }

    public function testWithColumnsRefusesANonColumnElementNamingItsIndex(): void
    {
        $t = Table::new()->withColumn(Column::new('A', 4));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Column at withColumns()[1] must be a Column; string given');
        $t->withColumns([Column::new('B', 4), 'not-a-column']);
    }

    public function testBulkRowBuildIsNotAChainOfSpreads(): void
    {
        // sugar-flexbox-010 perf leg, pinned loose as the seat asks: 10k
        // rows land in ONE spread and settle once. The chained path
        // copies the growing list per call (O(n²)); the bulk door
        // measures single-digit ms here, so 1,000 ms is headroom by
        // orders — this guards the shape, it is not a benchmark.
        $rows = [];
        for ($i = 0; $i < 10000; $i++) {
            $rows[] = ['row' . $i, (string) (($i * 7) % 100000)];
        }
        $start = \hrtime(true);
        $t = Table::new()
            ->withColumns([Column::new('Name', 12), Column::new('N', 12)])
            ->withRows($rows)
            ->withSort(1, true);
        $t->rowCount(); // one cold settle decorates the whole set
        $ms = (int) ((\hrtime(true) - $start) / 1_000_000);
        $this->assertSame(10000, $t->rowCount());
        $this->assertLessThan(1000, $ms, "bulk 10k build+settle took {$ms} ms; the per-append spread is back");
    }
}
