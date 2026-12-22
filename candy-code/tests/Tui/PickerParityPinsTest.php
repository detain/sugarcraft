<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\Tui\HistorySearch;
use SugarCraft\Code\Tui\MessagePicker\MessagePicker;
use SugarCraft\Code\Theme;
use SugarCraft\QuickPick\Selection;

/**
 * CC2-PICKERS (plan :202) parity pins: the externally observable rules the
 * sugar-quickpick-backed migration must preserve for HistorySearch and
 * MessagePicker. Written and mutation-proven against the hand-rolled state
 * machines FIRST, so a green run post-migration is a differential proof and
 * not a restatement of the new implementation.
 *
 * The discriminating set mirrors the divergences found in QuickPick's own
 * filter walk: its substring path applies an anchor bias that drops late-half
 * matches, its cursor clamps where these overlays wrap, its filter text caps
 * at MAX_FILTER_LENGTH where these queries are unbounded, and a keystroke
 * resets the highlight here. Each pin names the rule it guards.
 *
 * STEP-88 (finding candy-code-094): the wrap-move, accept-clamp, and
 * tail-clip algebra these pins guard now rides the shared
 * {@see Selection} VO in sugar-quickpick, so both overlays, the command
 * palette, and the paint path are one machine. The last pins in this file
 * assert that routing — a green run proves the diff moved nothing visible,
 * not that a second algebra was re-declared in place of the first.
 */
final class PickerParityPinsTest extends TestCase
{
    private string $locale = '';

    protected function setUp(): void
    {
        $this->locale = T::locale();
        T::setLocale('en');
    }

    protected function tearDown(): void
    {
        T::setLocale($this->locale);
    }

    public function testHistorySearchKeepsLateHalfMatchesWithoutAnchorBias(): void
    {
        // The query lands in the late half of the entry; the quickpick
        // substring path would drop this row (pos*2 >= length), containment
        // keeps it. The migration routes the predicate through filterFn so
        // this rule must survive byte-for-byte.
        $picker = HistorySearch::open(['report on the api layer', 'unrelated note'], '', 0);

        [$typed] = $picker->update(new KeyMsg(KeyType::Char, 'a'));
        [$typed] = $typed->update(new KeyMsg(KeyType::Char, 'p'));
        [$typed] = $typed->update(new KeyMsg(KeyType::Char, 'i'));

        $this->assertSame(['report on the api layer'], $typed->matches(), 'a late-half containment hit is a hit');
    }

    public function testHistorySearchCursorWrapsAtBothEdges(): void
    {
        // QuickPick's cursorUp/cursorDown clamp at the ends; this overlay wraps
        // modulo the hit list, in both directions. The migration keeps the
        // wrapping cursor on purpose.
        $picker = HistorySearch::open(['first entry', 'second entry', 'third entry'], '', 0);

        [$down] = $picker->update(new KeyMsg(KeyType::Down));
        [$down] = $down->update(new KeyMsg(KeyType::Down));
        [$wrapDown] = $down->update(new KeyMsg(KeyType::Down));
        $this->assertSame(0, $wrapDown->selectedIndex(), 'walking off the bottom lands on top');

        [$wrapUp] = $picker->update(new KeyMsg(KeyType::Up));
        $this->assertSame(2, $wrapUp->selectedIndex(), 'walking off the top lands on the bottom');
    }

    public function testHistorySearchKeystrokeResetsHighlightToTheNewestHit(): void
    {
        // Typing restarts the highlight at index zero even from a wrapped
        // position — the with() rule every filter path rides.
        // open() takes history in its natural oldest-first order; the newest
        // (last) input lands on the first row.
        $picker = HistorySearch::open(['match two x', 'other entry', 'match one x'], '', 0);

        [$down] = $picker->update(new KeyMsg(KeyType::Down));
        [$bottom] = $down->update(new KeyMsg(KeyType::Down));
        $this->assertSame(2, $bottom->selectedIndex(), 'fixture: walked to the bottom');

        [$typed] = $bottom->update(new KeyMsg(KeyType::Char, 'x'));
        $this->assertSame(0, $typed->selectedIndex(), 'a keystroke recentres the highlight on the newest hit');
        $this->assertSame(['match one x', 'match two x'], $typed->matches());
    }

    public function testHistorySearchTreatsDuplicateEntriesAsDistinctRows(): void
    {
        // Two identical prompts are two history rows; the item engine must
        // not fold them into one (ordinal is position, not value).
        $picker = HistorySearch::open(['same prompt', 'middle entry', 'same prompt'], '', 0);

        $this->assertCount(3, $picker->matches(), 'duplicate entries stay distinct rows');

        [$typed] = $picker->update(new KeyMsg(KeyType::Char, 's'));
        [$typed] = $typed->update(new KeyMsg(KeyType::Char, 'a'));
        [$typed] = $typed->update(new KeyMsg(KeyType::Char, 'm'));
        [$typed] = $typed->update(new KeyMsg(KeyType::Char, 'e'));
        $this->assertSame(['same prompt', 'same prompt'], $typed->matches(), 'both duplicates survive the filter');
    }

    public function testHistorySearchQueryIsUnboundedPastTheQuickPickFilterCap(): void
    {
        // QuickPick truncates typed text at MAX_FILTER_LENGTH (256); this
        // overlay never caps its query. A 300-char query must still carry and
        // still match a 300-char entry.
        $long = \str_repeat('a', 295) . 'zz';
        $picker = HistorySearch::open([$long, 'short entry'], '', 0);

        for ($i = 0; $i < 295; $i++) {
            [$picker] = $picker->update(new KeyMsg(KeyType::Char, 'a'));
        }
        $this->assertSame(295, mb_strlen($picker->query(), 'UTF-8'), 'the query grows past 256 unchecked');

        [$picker] = $picker->update(new KeyMsg(KeyType::Char, 'z'));
        [$picker] = $picker->update(new KeyMsg(KeyType::Char, 'z'));
        $this->assertSame([$long], $picker->matches(), 'a full-length containment hit is kept');
    }

    public function testHistorySearchPasteJoinsOntoTheQueryAndDropsControlBytes(): void
    {
        // Paste is sanitized (newlines join as spaces, control bytes drop)
        // then appended — the seed/paste surface stays after the migration.
        $picker = HistorySearch::open(['one two three'], '', 0);
        [$typed] = $picker->update(new KeyMsg(KeyType::Char, 'o'));
        $pasted = $typed->withPaste("ne\ntwo three");

        $this->assertSame('one two three', $pasted->query(), 'a pasted newline joins as a space');
        $this->assertSame(['one two three'], $pasted->matches(), 'the pasted query filters live like a typed one');

        $inert = $typed->withPaste("\x01\x02");
        $this->assertSame('o', $inert->query(), 'pure control bytes paste as nothing');
    }

    public function testHistorySearchControlGStepsDownAndWraps(): void
    {
        $picker = HistorySearch::open(['entry one', 'entry two'], '', 0);

        [$one] = $picker->update(new KeyMsg(KeyType::Char, 'g', ctrl: true));
        $this->assertSame(1, $one->selectedIndex(), 'ctrl+g steps the highlight down');

        [$two] = $one->update(new KeyMsg(KeyType::Char, 'g', ctrl: true));
        $this->assertSame(0, $two->selectedIndex(), 'ctrl+g wraps with the cursor');
    }

    public function testHistorySearchEnterAcceptsOnlyWithASelectedEntry(): void
    {
        $picker = HistorySearch::open(['entry one'], '', 0);
        [$accepted, $action] = $picker->update(new KeyMsg(KeyType::Enter));
        $this->assertSame('accept', $action, 'Enter on a live highlight answers accept');
        $this->assertSame('entry one', $accepted->selectedEntry(), 'the highlighted entry is what an accept carries');

        $empty = HistorySearch::open([], '', 0);
        [, $none] = $empty->update(new KeyMsg(KeyType::Enter));
        $this->assertNull($none, 'Enter with nothing selected answers nothing at all');
    }

    public function testMessagePickerKeepsLateHalfMatchesWithoutAnchorBias(): void
    {
        $picker = MessagePicker::open(['report on the api layer', 'unrelated note']);

        [$typed] = $picker->update(new KeyMsg(KeyType::Char, 'a'));
        [$typed] = $typed->update(new KeyMsg(KeyType::Char, 'p'));
        [$typed] = $typed->update(new KeyMsg(KeyType::Char, 'i'));

        $this->assertSame(
            [['stepsBack' => 1, 'prompt' => 'report on the api layer']],
            $typed->matches(),
            'a late-half containment hit is a hit',
        );
    }

    public function testMessagePickerCursorWrapsAtBothEdges(): void
    {
        $picker = MessagePicker::open(['prompt one', 'prompt two', 'prompt three']);

        [$down] = $picker->update(new KeyMsg(KeyType::Down));
        [$down] = $down->update(new KeyMsg(KeyType::Down));
        [$wrapDown] = $down->update(new KeyMsg(KeyType::Down));
        $this->assertSame(0, $wrapDown->selectedIndex(), 'walking off the bottom lands on top');

        [$wrapUp] = $picker->update(new KeyMsg(KeyType::Up));
        $this->assertSame(2, $wrapUp->selectedIndex(), 'walking off the top lands on the bottom');
    }

    public function testMessagePickerWrapAndFilterKeepTheStorePosition(): void
    {
        // The accept answer is the rewind position from the store, never a
        // place in the filtered view — the identity that makes wrapping and
        // re-highlighting safe.
        $picker = MessagePicker::open(['fix alpha here', 'wrap this', 'fix beta here']);

        [$typed] = $picker->update(new KeyMsg(KeyType::Char, 'h'));
        [$typed] = $typed->update(new KeyMsg(KeyType::Char, 'e'));
        [$typed] = $typed->update(new KeyMsg(KeyType::Char, 'r'));
        [$typed] = $typed->update(new KeyMsg(KeyType::Char, 'e'));
        $this->assertSame([1, 3], \array_column($typed->matches(), 'stepsBack'), 'filtered rows keep their store steps');

        [$moved] = $typed->update(new KeyMsg(KeyType::Down));
        $this->assertSame(3, $moved->selectedStepsBack(), 'the second hit is still three steps back');

        [$wrapped] = $moved->update(new KeyMsg(KeyType::Down));
        $this->assertSame(1, $wrapped->selectedStepsBack(), 'wrapping back to the top reports one step');

        [, $action] = $wrapped->update(new KeyMsg(KeyType::Enter));
        $this->assertNotNull($action, 'a highlighted row accepts');
        $this->assertSame(1, $action->stepsBack, 'the accept carries the store position through wrap and filter');
    }

    public function testMessagePickerTreatsDuplicatePromptsAsDistinctRows(): void
    {
        $picker = MessagePicker::open(['same prompt', 'middle entry', 'same prompt']);

        $this->assertSame([1, 2, 3], \array_column($picker->rows(), 'stepsBack'), 'three checkpoints, two with equal prompts');

        [$typed] = $picker->update(new KeyMsg(KeyType::Char, 's'));
        [$typed] = $typed->update(new KeyMsg(KeyType::Char, 'a'));
        [$typed] = $typed->update(new KeyMsg(KeyType::Char, 'm'));
        [$typed] = $typed->update(new KeyMsg(KeyType::Char, 'e'));
        $this->assertSame([1, 3], \array_column($typed->matches(), 'stepsBack'), 'both duplicates survive the filter with distinct positions');
    }

    public function testTheCursorAlgebraRidesTheSharedSelectionMachine(): void
    {
        // STEP-88 routing proof, scanned at the source: the three operations
        // the class docblock names — wrap step, accept clamp, tail clip —
        // must have NO private copy left in any of the four seats. Each
        // helper that used to hold one must now import and call the VO.
        $src = static fn (string $file): string => (string) file_get_contents(\dirname(__DIR__, 2) . '/' . $file);

        $overlays = [
            'HistorySearch' => $src('src/Tui/HistorySearch.php'),
            'MessagePicker' => $src('src/Tui/MessagePicker/MessagePicker.php'),
        ];
        foreach ($overlays as $name => $body) {
            $this->assertStringContainsString('use SugarCraft\QuickPick\Selection;', $body, $name . ' imports the shared cursor algebra');
            $this->assertStringContainsString('Selection::filterTail(', $body, $name . ' clips its painted query through the shared tail rule');
            $this->assertStringNotContainsString('clipFromRight', $body, $name . ' keeps no private copy of the tail clip');
            $this->assertStringNotContainsString('(($index % $count) + $count) % $count', $body, $name . ' keeps no private copy of the wrap step');
        }

        $this->assertStringContainsString('Selection::at(', $src('src/Palette/PaletteState.php'), 'the palette VO routes its cursor through the shared algebra');
        $this->assertStringContainsString('->moveSelected(', $src('src/Chat.php'), 'Chat moves the palette selection through the shared algebra');
        $this->assertStringContainsString('->clampedSelectedIndex(', $src('src/Chat.php'), 'Chat clamps the palette accept position through the shared algebra');
        $this->assertStringNotContainsString('($this->palette->selectedIndex + $direction + $count) % $count', $src('src/Chat.php'), 'Chat keeps no private copy of the palette wrap step');
    }

    public function testHistorySearchWrapStepsMirrorTheSharedAlgebra(): void
    {
        // Key-driven equivalence, not a restatement: every Down/Up step the
        // overlay answers must equal Selection::movedBy over the same hit
        // count — the wrapping the pin above says quickpick itself refuses
        // to do, now produced by the shared VO.
        $picker = HistorySearch::open(['entry one', 'entry two', 'entry three', 'entry four'], '', 0);
        $cursor = Selection::at(0);

        foreach ([1, -1, 1, 1, 1, -1] as $delta) {
            [$picker] = $picker->update($delta > 0 ? new KeyMsg(KeyType::Down) : new KeyMsg(KeyType::Up));
            $cursor = $cursor->movedBy($delta, 4);
            $this->assertSame($cursor->index, $picker->selectedIndex(), 'the cursor equals movedBy(' . $delta . ', 4)');
        }
    }

    public function testMessagePickerWrapStepsMirrorTheSharedAlgebra(): void
    {
        $picker = MessagePicker::open(['prompt one', 'prompt two', 'prompt three']);
        $cursor = Selection::at(0);

        foreach ([1, 1, -1, 1, 1, 1, -1, -1] as $delta) {
            [$picker] = $picker->update($delta > 0 ? new KeyMsg(KeyType::Down) : new KeyMsg(KeyType::Up));
            $cursor = $cursor->movedBy($delta, 3);
            $this->assertSame($cursor->index, $picker->selectedIndex(), 'the cursor equals movedBy(' . $delta . ', 3)');
        }
    }

    public function testHistorySearchPaintsTheQueryThroughTheSharedTailClip(): void
    {
        // The typed tail survives the paint byte-for-byte: strip the SGR,
        // take the physical query line, and it must be exactly what the
        // shared clip answers for the same query and the same cell budget.
        $picker = HistorySearch::open(['anything'], '', 0);
        $pasted = $picker->withPaste(str_repeat('a', 30) . 'b');

        $rendered = (string) preg_replace('/\e\[[0-9;]*m/', '', $pasted->render(18, 8, Theme::dark()));
        $lines = explode("\n", $rendered);

        $expected = '│ ' . Selection::filterTail($pasted->query() . '▏', 18) . ' │';
        $this->assertSame($expected, $lines[1] ?? '', 'the painted query line IS the shared tail clip');
        $this->assertStringEndsWith('▏ │', (string) ($lines[1] ?? ''), 'and the caret stays on screen');
    }
}
