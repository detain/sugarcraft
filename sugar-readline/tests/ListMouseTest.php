<?php

/**
 * Test suite guarding the mouse row zone contract for the list prompts
 * (finding 041, sugar-readline bucket #18).
 *
 * The pins walk the three faces of the contract: the zone-id vocabulary
 * (rowZoneId / itemAtRowZoneId, valid by construction, no sugar-mouse
 * dep), the absolute aim (clickRow, loud on a nonsense index), and the
 * frame-row handlers (handleMouseRow routes a click to the surface's
 * own Space delta — submit in SelectionPrompt, toggle in
 * MultiSelectPrompt; handleMouseScroll steps the cursor). The
 * frame-row-to-choice-row seam (firstChoiceFrameRow) is pinned against
 * the real view() so the chrome offset cannot drift silently.
 */

declare(strict_types=1);

namespace SugarCraft\Readline\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Readline\MultiSelectPrompt;
use SugarCraft\Readline\SelectionPrompt;

final class ListMouseTest extends TestCase
{
    /** @var list<string> */
    private const FRUITS = ['Apple', 'Banana', 'Cherry', 'Date'];

    public function testZoneIdIsTheOrdinalVocabularyAndRefusesNegatives(): void
    {
        $prompt = SelectionPrompt::new('Fruits:', self::FRUITS);

        $this->assertSame('readline:row:0', $prompt->rowZoneId(0));
        $this->assertSame('readline:row:7', $prompt->rowZoneId(7));

        try {
            $prompt->rowZoneId(-1);
            $this->fail('a negative zone index must throw');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('row zone index must not be negative, got -1', $e->getMessage());
        }
    }

    public function testItemAtRowZoneIdResolvesBareAndWrappedIds(): void
    {
        $prompt = SelectionPrompt::new('Fruits:', self::FRUITS);

        $this->assertSame('Banana', $prompt->itemAtRowZoneId('readline:row:1'));
        // A host pasting a whole marked frame cell hands over the opening
        // tag plus payload; the id before the closing sentinel still resolves.
        $this->assertSame('Cherry', $prompt->itemAtRowZoneId("\x{e000}readline:row:2\x{e001}"));
        $this->assertSame('Apple', $prompt->itemAtRowZoneId("readline:row:0trailing-junk"));
    }

    public function testItemAtRowZoneIdIgnoresForeignAndMalformedAndStaleIds(): void
    {
        $prompt = SelectionPrompt::new('Fruits:', self::FRUITS);

        $this->assertNull($prompt->itemAtRowZoneId(''));
        $this->assertNull($prompt->itemAtRowZoneId('quickpick:row:1'));
        $this->assertNull($prompt->itemAtRowZoneId('readline:row:x'));
        $this->assertNull($prompt->itemAtRowZoneId('readline:row:99'));

        // A stale hit — an id taken before the filter narrowed the list —
        // is ordinary mouse life: null, never an exception.
        $narrowed = $prompt->withFilter('an');
        $this->assertNull($narrowed->itemAtRowZoneId('readline:row:2'));
        $this->assertSame('Banana', $narrowed->itemAtRowZoneId('readline:row:0'));
    }

    public function testClickRowAimsTheCursorForTheKeyboardToCommit(): void
    {
        $prompt = SelectionPrompt::new('Fruits:', self::FRUITS);

        $aimed = $prompt->clickRow(2);
        $this->assertNotSame($prompt, $aimed);
        $this->assertSame('Cherry', $aimed->selectedValue());
        $this->assertSame('Cherry', $aimed->handleKey("\r")->selectedValue());
        // The original is untouched: aim, never mutate.
        $this->assertSame('Apple', $prompt->selectedValue());
    }

    public function testClickRowPagesTheAimedRowIntoView(): void
    {
        $choices = ['A', 'B', 'C', 'D', 'E'];
        $prompt = SelectionPrompt::new('Letters:', $choices)->withPageSize(2);

        $aimed = $prompt->clickRow(4);
        $this->assertSame('E', $aimed->handleKey("\r")->selectedValue());
    }

    public function testClickRowRefusesAnIndexOutsideTheFilterResult(): void
    {
        $prompt = SelectionPrompt::new('Fruits:', self::FRUITS);

        try {
            $prompt->clickRow(4);
            $this->fail('an out-of-range aim must throw');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('row index 4 is outside the current 4-row filter result', $e->getMessage());
        }

        try {
            $prompt->clickRow(-1);
            $this->fail('a negative aim must throw');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('row index -1 is outside the current 4-row filter result', $e->getMessage());
        }
    }

    public function testClickingARowCommitsTheChoiceUnderIt(): void
    {
        // The frame starts at painted row 0: label, filter bar, then the
        // choices — a click on frame row 2 is the first choice, row 4 the
        // third, and the click is the mouse form of Space.
        $prompt = SelectionPrompt::new('Fruits:', self::FRUITS);

        $committed = $prompt->handleMouseRow(4);
        $this->assertTrue($committed->isSubmitted());
        $this->assertSame('Cherry', $committed->selectedValue());

        // A click on the row ALREADY under the cursor still commits,
        // exactly as Space does.
        $first = $prompt->handleMouseRow(2);
        $this->assertSame('Apple', $first->selectedValue());
    }

    public function testChromeAndOffFrameClicksAreBenign(): void
    {
        $prompt = SelectionPrompt::new('Fruits:', self::FRUITS);

        $this->assertSame($prompt, $prompt->handleMouseRow(0), 'label row');
        $this->assertSame($prompt, $prompt->handleMouseRow(1), 'filter bar');
        $this->assertSame($prompt, $prompt->handleMouseRow(6), 'below the last painted choice');
        $this->assertSame($prompt, $prompt->handleMouseRow(-3), 'above the frame');

        // A hidden page's rows are not painted: clicking where page two
        // would start does nothing at all.
        $paged = $prompt->withPageSize(2);
        $this->assertSame($paged, $paged->handleMouseRow(6));
    }

    public function testEmptyAndFrozenSurfacesIgnoreClicks(): void
    {
        $empty = SelectionPrompt::new('Fruits:', self::FRUITS)->withFilter('zzz');
        $this->assertSame($empty, $empty->handleMouseRow(2));

        $submitted = SelectionPrompt::new('Fruits:', self::FRUITS)->handleKey("\r");
        $this->assertSame($submitted, $submitted->handleMouseRow(4));

        $aborted = SelectionPrompt::new('Fruits:', self::FRUITS)->handleKey("\x03");
        $this->assertTrue($aborted->isAborted());
        $this->assertSame($aborted, $aborted->handleMouseRow(4));
    }

    public function testClickClearsTheLatchedNoticeBeforeActing(): void
    {
        // The engine's only mouse-reachable latch is the cap eviction; the
        // next click — wherever it lands, even chrome — clears it BEFORE
        // deciding, mirroring the keyboard funnel law.
        $multi = MultiSelectPrompt::new('Fruits:', self::FRUITS)->withMaxSelections(1);
        $evicted = $multi->handleMouseRow(3)->handleMouseRow(4);
        $this->assertSame([1 => true], $evicted->marked());
        $this->assertNotSame('', $this->noticeOf($evicted));

        $calm = $evicted->handleMouseRow(0);
        $this->assertNotSame($evicted, $calm);
        $this->assertSame('', $this->noticeOf($calm));
        $this->assertSame([1 => true], $calm->marked(), 'the clearing click changed nothing but the notice');
    }

    public function testWheelStepsTheCursorAndClampsQuietly(): void
    {
        $prompt = SelectionPrompt::new('Fruits:', self::FRUITS);

        $down = $prompt->handleMouseScroll(1);
        $this->assertNotSame($prompt, $down);
        $this->assertStringContainsString('❯ Banana', $this->stripAnsi($down->view()));

        $back = $down->handleMouseScroll(-1);
        $this->assertStringContainsString('❯ Apple', $this->stripAnsi($back->view()));

        // Up at the top, down past the end, and a zero delta all answer
        // with the same instance — clamped quietly, never an error.
        $this->assertSame($back, $back->handleMouseScroll(-1));
        $bottom = $prompt
            ->handleMouseScroll(1)
            ->handleMouseScroll(1)
            ->handleMouseScroll(1);
        $this->assertStringContainsString('❯ Date', $this->stripAnsi($bottom->view()));
        $this->assertSame($bottom, $bottom->handleMouseScroll(1));
        $this->assertSame($prompt, $prompt->handleMouseScroll(0));

        $submitted = $prompt->handleKey("\r");
        $this->assertSame($submitted, $submitted->handleMouseScroll(1));
    }

    public function testClickingTogglesMarksInMultiSelect(): void
    {
        // The multi frame carries a hint row extra to the single one:
        // label, hint, filter bar, then choices from frame row 3.
        $prompt = MultiSelectPrompt::new('Fruits:', self::FRUITS);

        $one = $prompt->handleMouseRow(4);
        $this->assertNotSame($prompt, $one);
        $this->assertSame([1 => true], $one->marked());

        $two = $one->handleMouseRow(6);
        $this->assertSame([1 => true, 3 => true], $two->marked());
        $this->assertSame(2, $two->selectionCount());

        // A second click on a marked row un-marks it, mouse-style.
        $this->assertSame([1 => true], $two->handleMouseRow(6)->marked());
    }

    public function testEvictionAtTheCapRidesTheClickPath(): void
    {
        $prompt = MultiSelectPrompt::new('Fruits:', self::FRUITS)->withMaxSelections(1);

        $marked = $prompt->handleMouseRow(3);
        $this->assertSame([0 => true], $marked->marked());

        $rolled = $marked->handleMouseRow(4);
        $this->assertSame([1 => true], $rolled->marked(), 'the cap evicts the oldest mark FIFO');
        $this->assertStringContainsString('Apple', $this->noticeOf($rolled));
    }

    public function testFrameRowSeamMatchesThePaintedView(): void
    {
        $single = SelectionPrompt::new('Fruits:', self::FRUITS);
        $rows = $this->paintedRows($single->view());
        $firstChoice = null;
        foreach ($rows as $index => $line) {
            if (str_starts_with($line, '❯ ') || str_starts_with($line, '  ')) {
                $firstChoice = $index;
                break;
            }
        }
        $this->assertNotNull($firstChoice, 'the single frame must paint a choice row');
        $this->assertSame($firstChoice, $this->frameSeamOf($single), 'the seam constant must match the painted geometry');

        $multi = MultiSelectPrompt::new('Fruits:', self::FRUITS);
        $multiRows = $this->paintedRows($multi->view());
        $firstMark = null;
        foreach ($multiRows as $index => $line) {
            if (str_starts_with($line, '◉ ') || str_starts_with($line, '○ ')) {
                $firstMark = $index;
                break;
            }
        }
        $this->assertNotNull($firstMark, 'the multi frame must paint a mark row');
        $this->assertSame($firstMark, $this->frameSeamOf($multi));
    }

    public function testZoneContractNamesStayOutOfThePaintedFrame(): void
    {
        // The prompt publishes ids for the hit-test layer; it never puts
        // zone vocabulary or raw sentinel bytes into its own view.
        foreach ([SelectionPrompt::new('Fruits:', self::FRUITS), MultiSelectPrompt::new('Fruits:', self::FRUITS)] as $prompt) {
            $view = $prompt->view();
            $this->assertStringNotContainsString('readline:row:', $view);
            $this->assertStringNotContainsString("\x{e000}", $view);
        }
    }

    private function noticeOf(object $prompt): string
    {
        // The trait's notice slot is private on purpose; the mouse arms'
        // clear-first law is observable only at the state-machine's
        // inside, exactly where the keyboard funnel reads it.
        $read = \Closure::bind(
            static fn(): string => $prompt->notice,
            null,
            $prompt::class
        );
        $this->assertIsCallable($read);

        return $read();
    }

    private function frameSeamOf(object $prompt): int
    {
        $seam = \Closure::bind(
            static fn(): int => $prompt->firstChoiceFrameRow(),
            null,
            $prompt::class
        );
        $this->assertIsCallable($seam);

        return $seam();
    }

    /**
     * @return list<string>
     */
    private function paintedRows(string $view): array
    {
        return explode("\n", $this->stripAnsi($view));
    }

    private function stripAnsi(string $text): string
    {
        return preg_replace('/\e\[[0-9;]*m/', '', $text) ?? $text;
    }
}
