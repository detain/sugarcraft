<?php

declare(strict_types=1);

namespace SugarCraft\QuickPick\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\QuickPick\FilteredItem;
use SugarCraft\QuickPick\QuickPick;

/**
 * Grouped rows (§6 #19 BO-L3): headers are display-only furniture above the
 * filtered list — driven by a HOST resolver, opt-ON, and hostile to nothing
 * that reaches the screen.
 *
 * The pins here exist because the plan called for grouped rows with zero
 * existing surface: the library never derives groups (only the host knows an
 * item's section), the cursor and mouse-row vocabulary must never see a
 * header, and a forged label must not smuggle hyperlinks into the frame.
 */
final class GroupedRowsTest extends TestCase
{
    private const WIDTH = 40;

    /** @param list<string> $values */
    private function pick(array $values): QuickPick
    {
        $items = [];
        foreach ($values as $i => $value) {
            $items[] = new FilteredItem($i + 1, $value);
        }

        return QuickPick::new($items)->withWindowWidth(self::WIDTH);
    }

    /** @return list<string> frame lines of a shown overlay */
    private function lines(QuickPick $pick): array
    {
        $background = \str_repeat("....................\n", 12);

        return \explode("\n", $pick->show()->view($background));
    }

    /** @return list<string> trimmed non-empty distinct-content matches */
    private static function headerIndexes(array $lines, string $label): array
    {
        $hits = [];
        foreach ($lines as $index => $line) {
            if (\trim($line) === $label) {
                $hits[] = $index;
            }
        }

        return $hits;
    }

    public function testResolverWithoutHeadersChangesNothing(): void
    {
        $bare  = $this->lines($this->pick(['apple', 'banana']));
        $armed = $this->lines($this->pick(['apple', 'banana'])
            ->withGroupLabel(static fn (string $v): ?string => \str_starts_with($v, 'a') ? 'A' : 'B'));

        self::assertSame($bare, $armed, 'a resolver alone must never paint headers');
    }

    public function testHeadersDefaultOffAndAreByteIdenticalToBare(): void
    {
        $bare = $this->lines($this->pick(['apple', 'banana']));
        $dflt = $this->lines($this->pick(['apple', 'banana'])
            ->withGroupLabel(static fn (string $v): ?string => 'A'));

        self::assertSame($bare, $dflt, 'groupHeaders must default OFF: every existing frame stays byte-identical');
    }

    public function testHeaderEmittedOncePerRunAndGuardsCursorLines(): void
    {
        $lines = $this->lines($this->pick(['apple', 'avocado', 'banana'])
            ->withGroupLabel(static fn (string $v): ?string => \str_starts_with($v, 'a') ? 'A' : 'B')
            ->withGroupHeaders());

        $a = self::headerIndexes($lines, 'A');
        $b = self::headerIndexes($lines, 'B');
        self::assertCount(1, $a, 'one header per contiguous run');
        self::assertCount(1, $b);

        // Each header immediately precedes its run's first item row.
        self::assertStringContainsString('apple', $lines[$a[0] + 1]);
        self::assertStringContainsString('banana', $lines[$b[0] + 1]);
    }

    public function testSameLabelAfterAnotherLabelGetsItsOwnHeader(): void
    {
        $lines = $this->lines($this->pick(['a1', 'b1', 'a2'])
            ->withGroupLabel(static fn (string $v): ?string => \str_starts_with($v, 'a') ? 'A' : 'B')
            ->withGroupHeaders());

        self::assertCount(2, self::headerIndexes($lines, 'A'), 'runs are contiguous: A ... B ... A is two A headers');
        self::assertCount(1, self::headerIndexes($lines, 'B'));
    }

    public function testHostileLabelIsGuarded(): void
    {
        $forged = "\e]8;;http://evil\x07CLICK";
        $lines  = $this->lines($this->pick(['apple'])
            ->withGroupLabel(static fn (string $v): ?string => $forged)
            ->withGroupHeaders());

        $frame = \implode("\n", $lines);
        self::assertStringNotContainsString("\x1b]8;;", $frame, 'a host label must never smuggle an OSC-8 hyperlink');
        self::assertStringNotContainsString('http://evil', $frame);
        self::assertStringContainsString('CLICK', $frame, 'the visible text survives the sweep');
    }

    public function testBlankLabelMeansUngroupedAndResetsRuns(): void
    {
        $lines = $this->lines($this->pick(['apple', 'loose', 'avocado'])
            ->withGroupLabel(static fn (string $v): ?string => \str_starts_with($v, 'a') ? 'A' : '')
            ->withGroupHeaders());

        // Blank is UNGROUPED: it paints nothing but resets the run memory,
        // so 'avocado' opens a second A run with its own header.
        $a = self::headerIndexes($lines, 'A');
        self::assertCount(2, $a, 'a blank gap label resets the run, so each A run gets its own header');
        self::assertStringContainsString('avocado', $lines[$a[1] + 1]);
    }

    public function testBudgetInvariantHeadersConsumeTheSliceNotTheFrame(): void
    {
        $values = ['a1', 'a2', 'b1', 'b2', 'a3', 'b3'];
        $resolver = static fn (string $v): ?string => \str_starts_with($v, 'a') ? 'A' : 'B';

        $off = $this->lines($this->pick($values)->withWindowHeight(5));
        $on  = $this->lines($this->pick($values)
            ->withGroupLabel($resolver)
            ->withGroupHeaders()
            ->withWindowHeight(5));

        self::assertCount(\count($off), $on, 'headers may only displace item rows, never grow the frame');
    }

    /**
     * -003 witness/cure: the old window math reserved the marker row but
     * counted ITEM slots only, so a header-heavy run grew the band past the
     * budget and the slice amputated the tail (the marker itself). The walk
     * now counts every emitted row, so the frame pays for its headers.
     */
    public function testHeadersAreCountedInTheRowBudget(): void
    {
        $values = ['a1', 'a2', 'b1', 'b2', 'a3', 'b3'];
        $resolver = static fn (string $v): ?string => \str_starts_with($v, 'a') ? 'A' : 'B';

        $pick = $this->pick($values)
            ->withGroupLabel($resolver)
            ->withGroupHeaders()
            ->withWindowHeight(5)
            ->withTtySizeProvider(static fn (): array => ['cols' => 40, 'rows' => 30])
            ->show();

        $lines = \explode("\n", $pick->view(''));

        self::assertCount(5, $lines, 'header + marker + items together never exceed the 5-row budget');
        self::assertStringContainsString('↕', \implode("\n", $lines), 'the marker survives headers instead of being sliced off');
        self::assertMatchesRegularExpression('/↕ showing 1-1 of 6/', $lines[4], 'the range describes rows actually painted');
    }

    public function testSelectedRowIsAlwaysPaintedAcrossTheGroupedRun(): void
    {
        $values = ['a1', 'a2', 'b1', 'b2', 'a3', 'b3'];
        $resolver = static fn (string $v): ?string => \str_starts_with($v, 'a') ? 'A' : 'B';

        $pick = $this->pick($values)
            ->withGroupLabel($resolver)
            ->withGroupHeaders()
            ->withWindowHeight(4)
            ->withTtySizeProvider(static fn (): array => ['cols' => 40, 'rows' => 30])
            ->show();

        // h=4: band 2 minus the reserved marker row = one item slot, and a
        // run-opening header costs that slot too. Walking the cursor must
        // slide the window so the SELECTED item is always inside it.
        for ($i = 0; $i < \count($values); $i++) {
            $picked = $i === 0 ? $pick : $pick->cursorDown($i);
            $lines  = \explode("\n", $picked->view(''));

            self::assertLessThanOrEqual(4, \count($lines), "cursor $i: emitted-line count must fit the budget");
            self::assertStringContainsString(
                $values[$i],
                \implode("\n", $lines),
                "cursor $i: the selected row must appear in the frame"
            );
        }
    }

    public function testMarkerSurvivesHeadersAcrossTheBudgetSweep(): void
    {
        $values = ['a1', 'a2', 'b1', 'b2', 'a3', 'b3'];
        $resolver = static fn (string $v): ?string => \str_starts_with($v, 'a') ? 'A' : 'B';

        // h=3 keeps the -002 suppression law (band 1 cannot pay for the
        // marker at all), so the sweep starts where a chrome row is affordable.
        for ($height = 4; $height <= 7; $height++) {
            $pick  = $this->pick($values)
                ->withGroupLabel($resolver)
                ->withGroupHeaders()
                ->withWindowHeight($height)
                ->withTtySizeProvider(static fn (): array => ['cols' => 40, 'rows' => 30])
                ->show();
            $lines = \explode("\n", $pick->view(''));
            $frame = \implode("\n", $lines);

            self::assertLessThanOrEqual($height, \count($lines), "h=$height: emitted-line count exceeds the budget");
            self::assertStringContainsString('↕ showing', $frame, "h=$height: overflow of 6 items must carry the marker");
            self::assertMatchesRegularExpression(
                '/↕ showing (\d+)-(\d+) of 6/',
                $frame,
                "h=$height: honest range"
            );
            \preg_match('/↕ showing (\d+)-(\d+) of 6/', $frame, $m);
            $paintedItems = 0;
            foreach ($lines as $line) {
                if (\preg_match('/^\s*(?:●\s+)?\d+\.\s/', $line) === 1) {
                    $paintedItems++;
                }
            }
            self::assertSame(
                (int) $m[2] - (int) $m[1] + 1,
                $paintedItems,
                "h=$height: the range must describe rows actually painted"
            );
        }
    }

    public function testCursorAndRowZoneVocabularyNeverSeeHeaderRows(): void
    {
        $values = ['apple', 'avocado', 'banana'];
        $resolver = static fn (string $v): ?string => \str_starts_with($v, 'a') ? 'A' : 'B';

        $off = $this->pick($values);
        $on  = $off->withGroupLabel($resolver)->withGroupHeaders();

        self::assertSame('quickpick:row:0:0', $on->rowZoneId(0));
        $resolved = $on->itemAtRowZoneId($on->rowZoneId(0));
        self::assertNotNull($resolved);
        self::assertSame('apple', $resolved->value(), 'index 0 is still the FIRST ITEM, regardless of painted headers');

        $selOff = $off->show()->selected();
        $selOn  = $on->show()->selected();
        self::assertNotNull($selOff);
        self::assertNotNull($selOn);
        self::assertSame($selOff->value(), $selOn->value(), 'selection semantics are item-indexed, display headers do not shift the cursor');
    }
}
