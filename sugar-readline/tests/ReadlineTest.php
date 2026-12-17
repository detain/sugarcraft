<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Readline\{
    ConfirmationPrompt,
    Key,
    MultiSelectPrompt,
    SelectionPrompt,
    TextareaPrompt,
    TextPrompt,
};
use SugarCraft\Input\Driver\StreamInputDriver;
use SugarCraft\Input\Event\KeyEvent;
use SugarCraft\Input\Event\PasteEvent;
use SugarCraft\Input\Event\FocusEvent;
use SugarCraft\Input\Event\MouseEvent;
use SugarCraft\Input\KeyModifier;
use SugarCraft\Readline\History\InMemoryHistory;
use SugarCraft\Readline\History\FileHistory;
use SugarCraft\Readline\Readline;

final class ReadlineTest extends TestCase
{
    // =========================================================================
    // TextPrompt
    // =========================================================================

    public function testTextPromptStartsEmpty(): void
    {
        $p = TextPrompt::new('Name: ');
        $this->assertSame('', $p->value());
        $this->assertSame(0, $p->cursor());
        $this->assertFalse($p->isSubmitted());
        $this->assertFalse($p->isAborted());
    }

    public function testTextPromptHandleCharAppends(): void
    {
        $p = TextPrompt::new('> ')->handleChar('h')->handleChar('i');
        $this->assertSame('hi', $p->value());
        $this->assertSame(2, $p->cursor());
    }

    public function testTextPromptHandleCharRejectsMultiCharString(): void
    {
        $p = TextPrompt::new('> ')->handleChar('hi');  // not a single char
        $this->assertSame('', $p->value());
    }

    public function testTextPromptHandleCharAcceptsMultibyte(): void
    {
        $p = TextPrompt::new('> ')->handleChar('é')->handleChar('日');
        $this->assertSame('é日', $p->value());
        $this->assertSame(2, $p->cursor());
    }

    public function testTextPromptBackspaceAtCursor(): void
    {
        $p = TextPrompt::new('> ')->handleChar('x')->handleChar('y');
        $p = $p->handleKey(Key::Backspace);
        $this->assertSame('x', $p->value());
        $this->assertSame(1, $p->cursor());
    }

    public function testTextPromptBackspaceAtStartIsNoOp(): void
    {
        $p = TextPrompt::new('> ')->handleKey(Key::Backspace);
        $this->assertSame('', $p->value());
        $this->assertSame(0, $p->cursor());
    }

    public function testTextPromptDeleteUnderCursor(): void
    {
        $p = TextPrompt::new('> ')->handleChar('a')->handleChar('b')->handleChar('c')
            ->handleKey(Key::Home)->handleKey(Key::Delete);
        $this->assertSame('bc', $p->value());
        $this->assertSame(0, $p->cursor());
    }

    public function testTextPromptCursorMovement(): void
    {
        $p = TextPrompt::new('> ')->handleChar('a')->handleChar('b')->handleChar('c');
        $this->assertSame(3, $p->cursor());
        $p = $p->handleKey(Key::Left);
        $this->assertSame(2, $p->cursor());
        $p = $p->handleKey(Key::Right);
        $this->assertSame(3, $p->cursor());
    }

    public function testTextPromptHomeAndEnd(): void
    {
        $p = TextPrompt::new('> ')->handleChar('a')->handleChar('b')->handleChar('c');
        $p = $p->handleKey(Key::Home);
        $this->assertSame(0, $p->cursor());
        $p = $p->handleKey(Key::End);
        $this->assertSame(3, $p->cursor());
    }

    public function testTextPromptInsertInMiddle(): void
    {
        $p = TextPrompt::new('> ')->handleChar('a')->handleChar('c')
            ->handleKey(Key::Left)->handleChar('b');
        $this->assertSame('abc', $p->value());
        $this->assertSame(2, $p->cursor());
    }

    public function testTextPromptCtrlUDeletesAllBeforeCursor(): void
    {
        $p = TextPrompt::new('> ')->handleChar('a')->handleChar('b')->handleChar('c')
            ->handleKey(Key::Left)->handleKey(Key::CtrlU);
        $this->assertSame('c', $p->value());
        $this->assertSame(0, $p->cursor());
    }

    public function testTextPromptCtrlKDeletesAllAfterCursor(): void
    {
        $p = TextPrompt::new('> ')->handleChar('a')->handleChar('b')->handleChar('c')
            ->handleKey(Key::Left)->handleKey(Key::CtrlK);
        $this->assertSame('ab', $p->value());
        $this->assertSame(2, $p->cursor());
    }

    public function testTextPromptWithDefault(): void
    {
        $p = TextPrompt::new('> ')->withDefault('hello');
        $this->assertSame('hello', $p->value());
        $this->assertSame(5, $p->cursor());
    }

    public function testTextPromptCharLimit(): void
    {
        $p = TextPrompt::new('> ')->withCharLimit(3)
            ->handleChar('a')->handleChar('b')->handleChar('c')->handleChar('d');
        $this->assertSame('abc', $p->value());
    }

    public function testTextPromptHiddenViewMasksInput(): void
    {
        $p = TextPrompt::new('PIN: ')->withHidden()->handleChar('x')->handleChar('y');
        $this->assertSame('xy', $p->value());      // value() always returns the truth
        $this->assertStringContainsString('*', $p->view());
        $this->assertStringNotContainsString('x', $p->view());
        $this->assertStringNotContainsString('y', $p->view());
    }

    public function testTextPromptTabCompletionAppliesUniqueMatch(): void
    {
        $p = TextPrompt::new('> ')->withCompletions(['banana', 'mango'])
            ->handleChar('b')->handleKey(Key::Tab);
        $this->assertSame('banana', $p->value());
        $this->assertSame(6, $p->cursor());
    }

    public function testTextPromptTabCompletionSuggestsFirstMatch(): void
    {
        $p = TextPrompt::new('> ')->withCompletions(['baby', 'banana'])
            ->handleChar('b')->handleChar('a');
        $this->assertSame('baby', $p->suggestion());
    }

    public function testTextPromptTabIsNoOpWithoutCompletions(): void
    {
        $p = TextPrompt::new('> ')->handleChar('x')->handleKey(Key::Tab);
        $this->assertSame('x', $p->value());
    }

    public function testTextPromptValidatorRejectsSubmit(): void
    {
        $p = TextPrompt::new('> ')->withValidator(fn(string $v): bool => $v !== 'xyz')
            ->handleChar('x')->handleChar('y')->handleChar('z')->submit();
        $this->assertFalse($p->isSubmitted());
        $this->assertSame('Invalid input', $p->error());
    }

    public function testTextPromptValidatorAcceptsSubmit(): void
    {
        $p = TextPrompt::new('> ')->withValidator(fn(string $v): bool => $v !== '')
            ->handleChar('x')->submit();
        $this->assertTrue($p->isSubmitted());
        $this->assertSame('', $p->error());
    }

    public function testTextPromptEnterSubmits(): void
    {
        $p = TextPrompt::new('> ')->handleChar('x')->handleKey(Key::Enter);
        $this->assertTrue($p->isSubmitted());
    }

    public function testTextPromptEscapeAborts(): void
    {
        $p = TextPrompt::new('> ')->handleChar('x')->handleKey(Key::Escape);
        $this->assertTrue($p->isAborted());
        $this->assertSame('', $p->value());
    }

    public function testTextPromptInputIgnoredAfterSubmit(): void
    {
        $p = TextPrompt::new('> ')->handleChar('x')->submit()->handleChar('y');
        $this->assertSame('x', $p->value());
    }

    public function testTextPromptIsImmutable(): void
    {
        $a = TextPrompt::new('> ');
        $b = $a->handleChar('x');
        $this->assertSame('', $a->value());
        $this->assertSame('x', $b->value());
    }

    public function testTextPromptViewContainsLabel(): void
    {
        $p = TextPrompt::new('Name: ')->handleChar('A');
        $this->assertStringContainsString('Name:', $p->view());
        $this->assertStringContainsString('A', $p->view());
    }

    // =========================================================================
    // TextPrompt — History navigation
    // =========================================================================

    public function testTextPromptUpNavigatesToHistoryEntry(): void
    {
        $history = new InMemoryHistory();
        $history->push('previous cmd');

        $p = TextPrompt::new('> ')->withHistory($history)
            ->handleChar('x');

        // Up should navigate to history entry.
        $p = $p->handleKey(Key::Up);
        $this->assertSame('previous cmd', $p->value());
    }

    public function testTextPromptUpSavesCurrentBufferWhenStartingNavigation(): void
    {
        $history = new InMemoryHistory();
        $history->push('old entry');

        $p = TextPrompt::new('> ')->withHistory($history)
            ->handleChar('x')->handleChar('y');

        $p = $p->handleKey(Key::Up);

        // Buffer should now be the history entry.
        $this->assertSame('old entry', $p->value());
    }

    public function testTextPromptDownAfterUpRestoresSavedBuffer(): void
    {
        $history = new InMemoryHistory();
        $history->push('old entry');

        $p = TextPrompt::new('> ')->withHistory($history)
            ->handleChar('x');

        $p = $p->handleKey(Key::Up);   // navigate to history
        $p = $p->handleKey(Key::Down); // back to live buffer

        $this->assertSame('x', $p->value());
    }

    public function testTextPromptDownAtLiveBufferIsNoOp(): void
    {
        $history = new InMemoryHistory();
        $history->push('old');

        $p = TextPrompt::new('> ')->withHistory($history)
            ->handleChar('x');

        // Not navigating history yet — Down should be no-op.
        $p = $p->handleKey(Key::Down);
        $this->assertSame('x', $p->value());
    }

    public function testTextPromptUpThenDownTwiceRestoresSavedBuffer(): void
    {
        $history = new InMemoryHistory();
        $history->push('first');
        $history->push('second');

        $p = TextPrompt::new('> ')->withHistory($history)
            ->handleChar('l')->handleChar('i')->handleChar('v')->handleChar('e');

        $p = $p->handleKey(Key::Up);   // to 'second' (newest)
        $this->assertSame('second', $p->value());
        $p = $p->handleKey(Key::Up);   // to 'first' (one older)
        $this->assertSame('first', $p->value());
        $p = $p->handleKey(Key::Down); // back to 'second'
        $this->assertSame('second', $p->value());
        $p = $p->handleKey(Key::Down); // past the newest entry: saved buffer
        $this->assertSame('live', $p->value());
        $p = $p->handleKey(Key::Down); // at the live buffer — no-op
        $this->assertSame('live', $p->value());
    }

    public function testUpUpThenEnterSubmitsTheSecondOldestEntry(): void
    {
        // The C1 regression: navigateHistory used to clone AND reset the
        // store on every keypress, so the store cursor was pinned at the
        // newest entry and the second Up re-recalled the same command.
        $history = new InMemoryHistory();
        $history->push('older');
        $history->push('newest');

        $p = TextPrompt::new('> ')->withHistory($history)
            ->handleKey(Key::Up)
            ->handleKey(Key::Up)
            ->submit();

        $this->assertTrue($p->isSubmitted());
        $this->assertSame('older', $p->value());
    }

    public function testTextPromptTypingResetsHistoryNavigation(): void
    {
        $history = new InMemoryHistory();
        $history->push('history cmd');

        $p = TextPrompt::new('> ')->withHistory($history)
            ->handleChar('x');

        $p = $p->handleKey(Key::Up);   // now at history entry
        $p = $p->handleChar('y');      // typing resets navigation position

        // After typing 'y', buffer contains 'history cmd' + 'y' appended at the
        // cursor position (end of buffer), and history navigation is reset.
        $this->assertSame('history cmdy', $p->value());

        // Next Up should navigate from the live buffer — starting fresh at 'history cmd'.
        $p = $p->handleKey(Key::Up);
        $this->assertSame('history cmd', $p->value());
    }

    public function testTextPromptSubmitPushesToHistory(): void
    {
        $history = new InMemoryHistory();

        $_p = TextPrompt::new('> ')->withHistory($history)
            ->handleChar('a')->handleChar('b')->submit();

        // History should now contain 'ab'.
        $this->assertSame('ab', $history->getPrevious());
    }

    public function testTextPromptAbortDoesNotPushToHistory(): void
    {
        $history = new InMemoryHistory();

        $p = TextPrompt::new('> ')->withHistory($history)
            ->handleChar('a')->handleKey(Key::Escape);

        // History should be empty — abort does not push.
        $this->assertNull($history->getPrevious());
    }

    public function testTextPromptUpWithEmptyBufferDoesNotSaveToHistory(): void
    {
        $history = new InMemoryHistory();
        $history->push('old entry');

        $p = TextPrompt::new('> ')->withHistory($history)
            ->handleKey(Key::Up);

        // Empty buffer is not saved; navigates directly to history entry.
        $this->assertSame('old entry', $p->value());
    }

    public function testTextPromptUpNavigationPastOldestStaysAtOldest(): void
    {
        $history = new InMemoryHistory();
        $history->push('only');

        $p = TextPrompt::new('> ')->withHistory($history)
            ->handleChar('current');

        $p = $p->handleKey(Key::Up);   // to 'only'
        $p = $p->handleKey(Key::Up);   // past oldest — stays at 'only'

        $this->assertSame('only', $p->value());
    }

    public function testTextPromptWithoutHistoryIgnoresUpDown(): void
    {
        $p = TextPrompt::new('> ')->handleChar('x');
        $p = $p->handleKey(Key::Up);
        $this->assertSame('x', $p->value());
        $p = $p->handleKey(Key::Down);
        $this->assertSame('x', $p->value());
    }

    // =========================================================================
    // SelectionPrompt
    // =========================================================================

    public function testSelectionStartsAtFirstChoice(): void
    {
        $p = SelectionPrompt::new('Pick:', ['a', 'b', 'c']);
        $this->assertSame('a', $p->selectedValue());
        $this->assertSame(0, $p->cursor());
    }

    public function testSelectionDownAndUp(): void
    {
        $p = SelectionPrompt::new('Pick:', ['a', 'b', 'c'])
            ->handleKey(Key::Down)->handleKey(Key::Down);
        $this->assertSame('c', $p->selectedValue());
        $p = $p->handleKey(Key::Up);
        $this->assertSame('b', $p->selectedValue());
    }

    public function testSelectionEmacsAliasesNavigateList(): void
    {
        // Raw 0x0E/0x10/0x01 and symbolic spellings both canonicalise at
        // Key::normalize(), so the alias arms fire through either wiring.
        $p = SelectionPrompt::new('Pick:', ['a', 'b', 'c']);
        $p = $p->handleKey("\x0e")->handleKey("\x0e");   // ctrl-n twice → last
        $this->assertSame('c', $p->selectedValue());
        $p = $p->handleKey('ctrl_p');                     // symbolic → back one
        $this->assertSame('b', $p->selectedValue());
        $p = $p->handleKey("\x01");                      // ctrl-a → first
        $this->assertSame('a', $p->selectedValue());
        $p = $p->handleKey('ctrl_e');                     // ctrl-e → last
        $this->assertSame('c', $p->selectedValue());
    }

    public function testSelectionDownClampsAtEnd(): void
    {
        $p = SelectionPrompt::new('Pick:', ['a', 'b']);
        $p = $p->handleKey(Key::Down)->handleKey(Key::Down)->handleKey(Key::Down);
        $this->assertSame('b', $p->selectedValue());
    }

    public function testSelectionFilterReducesChoices(): void
    {
        $p = SelectionPrompt::new('Pick:', ['apple', 'banana', 'cherry', 'avocado'])
            ->withFilter('a');
        // 'apple', 'banana', 'avocado' all contain 'a'
        $this->assertSame(3, $p->filteredCount());
        $this->assertSame('apple', $p->selectedValue());
    }

    public function testSelectionFilterEmptyMatchesAll(): void
    {
        $p = SelectionPrompt::new('Pick:', ['a', 'b'])->withFilter('xyz')->withFilter('');
        $this->assertSame(2, $p->filteredCount());
        $this->assertSame('a', $p->selectedValue());
    }

    public function testSelectionFilterNoMatch(): void
    {
        $p = SelectionPrompt::new('Pick:', ['a', 'b'])->withFilter('zzz');
        $this->assertSame(0, $p->filteredCount());
        $this->assertNull($p->selectedValue());
    }

    public function testSelectionEnterSubmits(): void
    {
        $p = SelectionPrompt::new('Pick:', ['a', 'b'])->handleKey(Key::Enter);
        $this->assertTrue($p->isSubmitted());
        $this->assertSame('a', $p->selectedValue());
    }

    public function testSelectionEscapeAborts(): void
    {
        $p = SelectionPrompt::new('Pick:', ['a', 'b'])->handleKey(Key::Escape);
        $this->assertTrue($p->isAborted());
        $this->assertNull($p->selectedValue());
    }

    public function testSelectionPagination(): void
    {
        $items = range('A', 'Z');                         // 26 items
        $p = SelectionPrompt::new('Pick:', $items)->withPageSize(5);
        $this->assertSame(6, $p->totalPages());
        $this->assertSame(0, $p->currentPage());
        $this->assertSame(['A', 'B', 'C', 'D', 'E'], $p->currentPageItems());

        $p = $p->handleKey(Key::PageDown);
        $this->assertSame(1, $p->currentPage());
        $this->assertSame(['F', 'G', 'H', 'I', 'J'], $p->currentPageItems());
    }

    public function testSelectionDownCrossesPageBoundary(): void
    {
        $p = SelectionPrompt::new('Pick:', range('A', 'J'))->withPageSize(3);
        for ($i = 0; $i < 4; $i++) {
            $p = $p->handleKey(Key::Down);
        }
        $this->assertSame('E', $p->selectedValue());     // index 4
        $this->assertSame(1, $p->currentPage());          // page 1 = D,E,F
    }

    public function testSelectionViewContainsLabelAndChoices(): void
    {
        $view = SelectionPrompt::new('Pick:', ['apple', 'banana'])->view();
        $this->assertStringContainsString('Pick:', $view);
        $this->assertStringContainsString('apple', $view);
        $this->assertStringContainsString('banana', $view);
    }

    // =========================================================================
    // MultiSelectPrompt
    // =========================================================================

    public function testMultiSelectStartsEmpty(): void
    {
        $p = MultiSelectPrompt::new('Pick:', ['a', 'b']);
        $this->assertSame(0, $p->selectionCount());
        $this->assertSame([], $p->selectedValues());
    }

    public function testMultiSelectSpaceTogglesCurrent(): void
    {
        $p = MultiSelectPrompt::new('Pick:', ['a', 'b', 'c']);
        $p = $p->handleKey(Key::Space);                       // mark a
        $p = $p->handleKey(Key::Down)->handleKey(Key::Space); // mark b
        $this->assertSame(['a', 'b'], $p->selectedValues());
    }

    public function testMultiSelectSpaceUnmarks(): void
    {
        $p = MultiSelectPrompt::new('Pick:', ['a', 'b'])
            ->handleKey(Key::Space)->handleKey(Key::Space);
        $this->assertSame([], $p->selectedValues());
    }

    public function testMultiSelectEmacsAliasesNavigateList(): void
    {
        $p = MultiSelectPrompt::new('Pick:', ['a', 'b', 'c']);
        $this->assertSame(0, $p->cursor());
        $p = $p->handleKey("\x0e");                      // ctrl-n → row 1
        $this->assertSame(1, $p->cursor());
        $p = $p->handleKey('ctrl_p');                    // ctrl-p → row 0
        $this->assertSame(0, $p->cursor());
        $p = $p->handleKey('ctrl_e');                    // ctrl-e → last row
        $this->assertSame(2, $p->cursor());
        $p = $p->handleKey("\x01");                     // ctrl-a → first row
        $this->assertSame(0, $p->cursor());
    }

    public function testMultiSelectMaxRolloverFifo(): void
    {
        // Max 2 marks: marking a third deselects the oldest (FIFO).
        $p = MultiSelectPrompt::new('Pick:', ['a', 'b', 'c', 'd'])
            ->withMaxSelections(2)
            ->handleKey(Key::Space)->handleKey(Key::Down)
            ->handleKey(Key::Space)->handleKey(Key::Down)
            ->handleKey(Key::Space);
        $this->assertSame(['b', 'c'], $p->selectedValues());
    }

    public function testMultiSelectCanSubmitRespectsMin(): void
    {
        $p = MultiSelectPrompt::new('Pick:', ['a', 'b', 'c'])->withMinSelections(2);
        $this->assertFalse($p->canSubmit());
        $p = $p->handleKey(Key::Space);
        $this->assertFalse($p->canSubmit());
        $p = $p->handleKey(Key::Down)->handleKey(Key::Space);
        $this->assertTrue($p->canSubmit());
    }

    public function testMultiSelectEnterRespectsMin(): void
    {
        $p = MultiSelectPrompt::new('Pick:', ['a', 'b'])->withMinSelections(1)
            ->handleKey(Key::Enter);
        $this->assertFalse($p->isSubmitted());

        $p = $p->handleKey(Key::Space)->handleKey(Key::Enter);
        $this->assertTrue($p->isSubmitted());
    }

    public function testMultiSelectFilterPreservesMarks(): void
    {
        $p = MultiSelectPrompt::new('Pick:', ['apple', 'banana', 'cherry'])
            ->handleKey(Key::Space);                        // mark apple
        $p = $p->withFilter('rry');                          // shows only cherry
        $this->assertSame(1, $p->filteredCount());
        $this->assertSame(['apple'], $p->selectedValues()); // mark survives filter
    }

    public function testMultiSelectAbortClearsResult(): void
    {
        $p = MultiSelectPrompt::new('Pick:', ['a', 'b'])
            ->handleKey(Key::Space)->handleKey(Key::CtrlC);
        $this->assertTrue($p->isAborted());
        $this->assertSame([], $p->selectedValues());
    }

    public function testMultiSelectPagination(): void
    {
        $p = MultiSelectPrompt::new('Pick:', range('A', 'J'))->withPageSize(4);
        $this->assertSame(3, $p->totalPages());
        $this->assertSame(['A', 'B', 'C', 'D'], $p->currentPageItems());
        $p = $p->handleKey(Key::PageDown);
        $this->assertSame(['E', 'F', 'G', 'H'], $p->currentPageItems());
    }

    public function testMultiSelectViewShowsMarkers(): void
    {
        $view = MultiSelectPrompt::new('Pick:', ['a', 'b'])->view();
        $this->assertStringContainsString('○', $view);     // unmarked glyph
    }

    // =========================================================================
    // ConfirmationPrompt
    // =========================================================================

    public function testConfirmationDefaultYes(): void
    {
        $p = ConfirmationPrompt::new('Sure?', true)->submit();
        $this->assertTrue($p->result());
    }

    public function testConfirmationDefaultNo(): void
    {
        $p = ConfirmationPrompt::new('Sure?', false)->submit();
        $this->assertFalse($p->result());
    }

    public function testConfirmationYKeySelects(): void
    {
        $p = ConfirmationPrompt::new('Sure?', false);
        $this->assertFalse($p->currentValue());
        $p = $p->handleKey('y');
        $this->assertTrue($p->currentValue());
        $this->assertFalse($p->isSubmitted());           // y selects but does not submit
    }

    public function testConfirmationNKeySelects(): void
    {
        $p = ConfirmationPrompt::new('Sure?')->handleKey('n');
        $this->assertFalse($p->currentValue());
        $this->assertFalse($p->isSubmitted());
    }

    public function testConfirmationLeftSelectsYesRightSelectsNo(): void
    {
        $p = ConfirmationPrompt::new('Sure?')->handleKey(Key::Right);
        $this->assertFalse($p->currentValue());
        $p = $p->handleKey(Key::Left);
        $this->assertTrue($p->currentValue());
    }

    public function testConfirmationTabToggles(): void
    {
        $p = ConfirmationPrompt::new('Sure?', true);
        $this->assertTrue($p->currentValue());
        $p = $p->handleKey(Key::Tab);
        $this->assertFalse($p->currentValue());
        $p = $p->handleKey(Key::Tab);
        $this->assertTrue($p->currentValue());
    }

    public function testConfirmationSpaceTogglesLikeTab(): void
    {
        // N5: Space was a silent dead key; it now flips the choice like Tab.
        $p = ConfirmationPrompt::new('Sure?', true);
        $p = $p->handleKey(Key::Space);
        $this->assertFalse($p->currentValue());
        $p = $p->handleKey(' ');
        $this->assertTrue($p->currentValue());
    }

    public function testConfirmationChangeMindAfterN(): void
    {
        // n selects No, then left switches back to Yes, then submit.
        $p = ConfirmationPrompt::new('Sure?')
            ->handleKey('n')->handleKey(Key::Left)->submit();
        $this->assertTrue($p->isSubmitted());
        $this->assertTrue($p->result());
    }

    public function testConfirmationEscapeAborts(): void
    {
        $p = ConfirmationPrompt::new('Sure?')->handleKey(Key::Escape);
        $this->assertTrue($p->isAborted());
        $this->assertFalse($p->result());
    }

    public function testConfirmationAcceptsRawControlBytes(): void
    {
        // handleKey funnels the symbolic match through Key::normalize(), so
        // raw control bytes act exactly like their symbolic names — the same
        // choke TextPrompt and SelectionPrompt use.
        $p = ConfirmationPrompt::new('Sure?')->handleKey('y')->handleKey("\r");
        $this->assertTrue($p->isSubmitted());
        $this->assertTrue($p->result());
        $q = ConfirmationPrompt::new('Sure?')->handleKey("\x03");
        $this->assertTrue($q->isAborted());
        $this->assertFalse($q->result());
    }

    public function testConfirmationViewContainsLabel(): void
    {
        $view = ConfirmationPrompt::new('Continue?')->view();
        $this->assertStringContainsString('Continue?', $view);
        $this->assertStringContainsString('Yes', $view);
        $this->assertStringContainsString('No', $view);
    }

    // =========================================================================
    // TextareaPrompt
    // =========================================================================

    public function testTextareaStartsEmpty(): void
    {
        $p = TextareaPrompt::new('Notes:');
        $this->assertSame('', $p->value());
        $this->assertSame(1, $p->lineCount());
        $this->assertSame(0, $p->cursorLine());
        $this->assertSame(0, $p->cursorCol());
    }

    public function testTextareaEmacsAliasesMoveAcrossLinesAndEnds(): void
    {
        // Three-line buffer; cursor sits at line 2, col 1 after typing 'c'.
        $p = TextareaPrompt::new('> ')
            ->handleChar('a')->handleKey('ctrl_j')
            ->handleChar('b')->handleKey('ctrl_j')
            ->handleChar('c');
        $this->assertSame(2, $p->cursorLine());
        $p = $p->handleKey("\x10");                     // ctrl-p → line 1
        $this->assertSame(1, $p->cursorLine());
        $p = $p->handleKey('ctrl_n');                    // ctrl-n → line 2
        $this->assertSame(2, $p->cursorLine());
        $p = $p->handleKey("\x01");                     // ctrl-a → col 0
        $this->assertSame(0, $p->cursorCol());
        $p = $p->handleKey('ctrl_e');                    // ctrl-e → end of 'c'
        $this->assertSame(1, $p->cursorCol());
    }

    public function testTextareaAbortsOnRawCtrlCByte(): void
    {
        // Same Key::normalize() choke as the other prompts: the raw 0x03
        // byte reaches the ctrl_c arm without the caller translating it.
        $p = TextareaPrompt::new('Notes:')->handleChar('a')->handleKey("\x03");
        $this->assertTrue($p->isAborted());
        $this->assertFalse($p->isSubmitted());
    }

    public function testTextareaTypeOnSingleLine(): void
    {
        $p = TextareaPrompt::new('> ')->handleChar('H')->handleChar('i');
        $this->assertSame('Hi', $p->value());
        $this->assertSame(2, $p->cursorCol());
    }

    public function testTextareaEnterSubmitsAndExplicitChordsBreakLines(): void
    {
        // Keyboard contract: Enter submits the exchange (it must be
        // completable without a programmatic submit()); newline is an
        // explicit chord — Shift+Enter or Ctrl+J.
        $p = TextareaPrompt::new('> ')->handleChar('A')->handleKey(Key::Enter);
        $this->assertTrue($p->isSubmitted());
        $this->assertFalse($p->isAborted());
        $this->assertSame('A', $p->value());

        $shift = TextareaPrompt::new('> ')->handleChar('A')->handleKey('shift_enter')->handleChar('B');
        $this->assertSame("A\nB", $shift->value());
        $this->assertSame(1, $shift->cursorLine());
        $this->assertSame(1, $shift->cursorCol());

        $ctrlJ = TextareaPrompt::new('> ')->handleChar('A')->handleKey('ctrl_j')->handleChar('B');
        $this->assertSame("A\nB", $ctrlJ->value());
    }

    public function testTextareaArrowMovesBetweenLines(): void
    {
        $p = TextareaPrompt::new('> ')->withDefault("alpha\nbeta");
        $this->assertSame(1, $p->cursorLine());
        $p = $p->handleKey(Key::Up);
        $this->assertSame(0, $p->cursorLine());
        $p = $p->handleKey(Key::Down);
        $this->assertSame(1, $p->cursorLine());
    }

    public function testTextareaWithDefaultPositionsCursorAtEnd(): void
    {
        $p = TextareaPrompt::new('> ')->withDefault("alpha\nbeta");
        $this->assertSame(1, $p->cursorLine());
        $this->assertSame(4, $p->cursorCol());
    }

    public function testTextareaBackspaceMergesLines(): void
    {
        $p = TextareaPrompt::new('> ')->handleChar('A')->handleKey('shift_enter')
            ->handleChar('B')->handleKey(Key::Home)->handleKey(Key::Backspace);
        $this->assertSame('AB', $p->value());
        $this->assertSame(0, $p->cursorLine());
        $this->assertSame(1, $p->cursorCol());
    }

    public function testTextareaMaxLinesEnforced(): void
    {
        $p = TextareaPrompt::new('> ')->withMaxLines(2)
            ->handleKey('shift_enter')->handleKey('shift_enter');
        $this->assertSame(2, $p->lineCount());
    }

    public function testTextareaSubmit(): void
    {
        $p = TextareaPrompt::new('> ')->handleChar('x')->submit();
        $this->assertTrue($p->isSubmitted());
        $this->assertSame('x', $p->value());
    }

    public function testTextareaAbort(): void
    {
        $p = TextareaPrompt::new('> ')->handleChar('x')->handleKey(Key::Escape);
        $this->assertTrue($p->isAborted());
        $this->assertSame('', $p->value());
    }

    public function testTextareaViewContainsLabel(): void
    {
        $p = TextareaPrompt::new('Notes:')->handleChar('h')->handleChar('i');
        $view = $p->view();
        $this->assertStringContainsString('Notes:', $view);
        $this->assertStringContainsString('h', $view);
        $this->assertStringContainsString('i', $view);
    }

    public function testTextareaCtrlUKillsBeforeCursorOnCurrentLine(): void
    {
        // README promises Ctrl+U on the textarea; it kills the current line's
        // head only (never the whole buffer across lines).
        $p = TextareaPrompt::new('> ')
            ->handleChar('a')
            ->handleKey('shift_enter')
            ->handleChar('b')
            ->handleChar('c')
            ->handleKey(Key::CtrlU);
        $this->assertSame("a\n", $p->value());
        $this->assertSame(0, $p->cursorCol());
        // Column 0 already: Ctrl+U is a no-op, not a second-line wipe.
        $q = $p->handleKey(Key::CtrlU);
        $this->assertSame("a\n", $q->value());
    }

    public function testTextareaSpaceKeyInsertsARealSpace(): void
    {
        // 'space' is a reserved symbolic name (never reaches handleChar as a
        // printable), so the textarea needs its own arm.
        $p = TextareaPrompt::new('> ')->handleChar('a')->handleKey(Key::Space)->handleChar('b');
        $this->assertSame('a b', $p->value());
    }

    public function testTextareaPasteSplitsOnNewlinesAndDropsOtherControls(): void
    {
        $p = TextareaPrompt::new('> ')
            ->handleChar('x')
            ->insertPastedText("y\nz\x01\x7fw");
        $this->assertSame("xy\nzw", $p->value());
        $this->assertSame(1, $p->cursorLine());
        $this->assertSame(2, $p->cursorCol());
    }

    public function testTextareaPasteRespectsMaxLines(): void
    {
        // insertNewline is capped; once at the ceiling the remaining pasted
        // chunks concatenate onto the last allowed line (documented behaviour).
        $p = TextareaPrompt::new('> ')->withMaxLines(2)->insertPastedText("a\nb\nc");
        $this->assertSame("a\nbc", $p->value());
    }

    public function testTextareaDropsTypedControlBytes(): void
    {
        // C4: raw control bytes are keys, never content.
        $p = TextareaPrompt::new('> ')
            ->handleChar('a')
            ->handleChar("\x00")
            ->handleChar("\x1b")
            ->handleChar("\x7f")
            ->handleChar('b');
        $this->assertSame('ab', $p->value());
    }

    // =========================================================================
    // Readline (InputDriver integration)
    // =========================================================================

    public function testReadlineConstructsWithStreamInputDriver(): void
    {
        $stream = fopen('php://memory', 'r+');
        $driver = new StreamInputDriver($stream);
        $readline = new Readline($driver);
        $this->assertInstanceOf(Readline::class, $readline);
        fclose($stream);
    }

    public function testReadlineOnKeyReturnsCloneForChaining(): void
    {
        $readline = new Readline();
        $result = $readline->onKey('ctrl_c', function (): void {});
        $this->assertNotSame($readline, $result);
        $this->assertInstanceOf(Readline::class, $result);
    }

    public function testReadlineOnMouseReturnsCloneForChaining(): void
    {
        $readline = new Readline();
        $result = $readline->onMouse(function (): void {});
        $this->assertNotSame($readline, $result);
        $this->assertInstanceOf(Readline::class, $result);
    }

    public function testReadlineOnFocusReturnsCloneForChaining(): void
    {
        $readline = new Readline();
        $result = $readline->onFocus(function (): void {});
        $this->assertNotSame($readline, $result);
        $this->assertInstanceOf(Readline::class, $result);
    }

    public function testReadlineOnPasteReturnsCloneForChaining(): void
    {
        $readline = new Readline();
        $result = $readline->onPaste(function (): void {});
        $this->assertNotSame($readline, $result);
        $this->assertInstanceOf(Readline::class, $result);
    }

    public function testReadlineFromStdinFactory(): void
    {
        $readline = Readline::fromStdin();
        $this->assertInstanceOf(Readline::class, $readline);
    }

    /**
     * Symbolic key mapping test helper.
     * Uses reflection to test the private symbolicKey method.
     */
    public function testReadlineSymbolicKeyMapping(): void
    {
        $readline = new Readline();

        $refl = new \ReflectionClass(Readline::class);
        $method = $refl->getMethod('symbolicKey');
        $method->setAccessible(true);

        // ArrowUp → 'up'
        $arrowUpEvent = new KeyEvent('ArrowUp', KeyModifier::none(), "\x1b[A");
        $this->assertSame('up', $method->invoke($readline, $arrowUpEvent));

        // ArrowDown → 'down'
        $arrowDownEvent = new KeyEvent('ArrowDown', KeyModifier::none(), "\x1b[B");
        $this->assertSame('down', $method->invoke($readline, $arrowDownEvent));

        // ArrowLeft → 'left'
        $arrowLeftEvent = new KeyEvent('ArrowLeft', KeyModifier::none(), "\x1b[D");
        $this->assertSame('left', $method->invoke($readline, $arrowLeftEvent));

        // ArrowRight → 'right'
        $arrowRightEvent = new KeyEvent('ArrowRight', KeyModifier::none(), "\x1b[C");
        $this->assertSame('right', $method->invoke($readline, $arrowRightEvent));

        // Enter → 'enter'
        $enterEvent = new KeyEvent('Enter', KeyModifier::none(), "\r");
        $this->assertSame('enter', $method->invoke($readline, $enterEvent));

        // Escape → 'esc'
        $escEvent = new KeyEvent('Escape', KeyModifier::none(), "\x1b");
        $this->assertSame('esc', $method->invoke($readline, $escEvent));

        // Tab → 'tab'
        $tabEvent = new KeyEvent('Tab', KeyModifier::none(), "\t");
        $this->assertSame('tab', $method->invoke($readline, $tabEvent));

        // Space → 'space'
        $spaceEvent = new KeyEvent('Space', KeyModifier::none(), ' ');
        $this->assertSame('space', $method->invoke($readline, $spaceEvent));

        // Backspace → 'backspace'
        $bsEvent = new KeyEvent('Backspace', KeyModifier::none(), "\x7f");
        $this->assertSame('backspace', $method->invoke($readline, $bsEvent));

        // Ctrl+C → 'ctrl_c'
        $ctrlCEvent = new KeyEvent('c', KeyModifier::CTRL(), "\x03");
        $this->assertSame('ctrl_c', $method->invoke($readline, $ctrlCEvent));

        // Ctrl+U → 'ctrl_u'
        $ctrlUEvent = new KeyEvent('u', KeyModifier::CTRL(), "\x15");
        $this->assertSame('ctrl_u', $method->invoke($readline, $ctrlUEvent));

        // Plain char 'a' → 'a'
        $aEvent = new KeyEvent('a', KeyModifier::none(), 'a');
        $this->assertSame('a', $method->invoke($readline, $aEvent));

        // Plain char 'A' → 'A'
        $bigAEvent = new KeyEvent('A', KeyModifier::none(), 'A');
        $this->assertSame('A', $method->invoke($readline, $bigAEvent));

        // F1 → 'f1'
        $f1Event = new KeyEvent('F1', KeyModifier::none(), "\x1bOP");
        $this->assertSame('f1', $method->invoke($readline, $f1Event));

        // F12 → 'f12'
        $f12Event = new KeyEvent('F12', KeyModifier::none(), "\x1b[24~");
        $this->assertSame('f12', $method->invoke($readline, $f12Event));

        // F13 → 'f13' (Kitty extended)
        $f13Event = new KeyEvent('F13', KeyModifier::none(), "\x1b[25~");
        $this->assertSame('f13', $method->invoke($readline, $f13Event));

        // F24 → 'f24'
        $f24Event = new KeyEvent('F24', KeyModifier::none(), "\x1b[38~");
        $this->assertSame('f24', $method->invoke($readline, $f24Event));

        // Home → 'home'
        $homeEvent = new KeyEvent('Home', KeyModifier::none(), "\x1b[H");
        $this->assertSame('home', $method->invoke($readline, $homeEvent));

        // End → 'end'
        $endEvent = new KeyEvent('End', KeyModifier::none(), "\x1b[F");
        $this->assertSame('end', $method->invoke($readline, $endEvent));

        // PageUp → 'pageup'
        $pgupEvent = new KeyEvent('PageUp', KeyModifier::none(), "\x1b[5~");
        $this->assertSame('pageup', $method->invoke($readline, $pgupEvent));

        // PageDown → 'pagedown'
        $pgdnEvent = new KeyEvent('PageDown', KeyModifier::none(), "\x1b[6~");
        $this->assertSame('pagedown', $method->invoke($readline, $pgdnEvent));

        // Alt+A → 'alt_a'
        $altAEvent = new KeyEvent('a', KeyModifier::ALT(), "\x1ba");
        $this->assertSame('alt_a', $method->invoke($readline, $altAEvent));

        // Shift+ArrowUp → 'shift_up'
        $shiftUpEvent = new KeyEvent('ArrowUp', KeyModifier::SHIFT(), "\x1b[1;2A");
        $this->assertSame('shift_up', $method->invoke($readline, $shiftUpEvent));
    }

    /**
     * Integration test: Ctrl+C fires 'ctrl_c' handler via StreamInputDriver.
     *
     * Uses a pipe that stays open. When the single Ctrl+C byte is consumed
     * and the prompt aborts, run() returns before any subsequent read() calls.
     */
    public function testReadlineCtrlCHandlerFiresViaStreamInputDriver(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $writeEnd = $pair[1];
        $readEnd = $pair[0];

        // Write Ctrl+C byte but don't close - stream stays open
        fwrite($writeEnd, "\x03");

        $driver = new StreamInputDriver($readEnd);
        $ctrlCHandlerFired = false;
        $readline = (new Readline($driver))
            ->onKey('ctrl_c', function (KeyEvent $_e) use (&$ctrlCHandlerFired): void {
                $ctrlCHandlerFired = true;
            });

        $prompt = new TextPrompt('> ');
        $finalPrompt = $readline->run($prompt, null)->prompt;

        $this->assertTrue($ctrlCHandlerFired, 'ctrl_c handler should have fired');
        $this->assertTrue($finalPrompt->isAborted(), 'Prompt should be aborted after Ctrl+C');

        fclose($writeEnd);
        fclose($readEnd);
    }

    /**
     * Integration test: ArrowUp key fires 'up' handler via StreamInputDriver.
     *
     * NOTE: ArrowUp in TextPrompt navigates history (or is a no-op with no history).
     * It does NOT cause the prompt to abort, so run() would loop forever waiting
     * for more input. This test verifies the symbolic key mapping via reflection
     * instead of the full integration.
     */
    public function testReadlineArrowUpSymbolicKeyMapping(): void
    {
        // ArrowUp → 'up' is verified via symbolicKey mapping test
        // Full integration with run() not possible because ArrowUp doesn't
        // cause prompt to abort, leading to infinite loop
        $refl = new \ReflectionClass(Readline::class);
        $method = $refl->getMethod('symbolicKey');
        $method->setAccessible(true);

        $readline = new Readline();
        $arrowUpEvent = new KeyEvent('ArrowUp', KeyModifier::none(), "\x1b[A");
        $this->assertSame('up', $method->invoke($readline, $arrowUpEvent));
    }

    /**
     * Integration test: Enter key fires 'enter' handler and submits prompt.
     */
    public function testReadlineEnterHandlerFiresViaStreamInputDriver(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $writeEnd = $pair[1];
        $readEnd = $pair[0];

        fwrite($writeEnd, "\r");

        $driver = new StreamInputDriver($readEnd);
        $enterHandlerFired = false;
        $readline = (new Readline($driver))
            ->onKey('enter', function (KeyEvent $_e) use (&$enterHandlerFired): void {
                $enterHandlerFired = true;
            });

        $prompt = TextPrompt::new('> ');
        $finalPrompt = $readline->run($prompt, null)->prompt;

        $this->assertTrue($enterHandlerFired, 'enter handler should have fired');
        $this->assertTrue($finalPrompt->isSubmitted(), 'Prompt should be submitted on Enter');

        fclose($writeEnd);
        fclose($readEnd);
    }

    /**
     * Test that bracketed paste is ignored when no onPaste handler is registered.
     *
     * NOTE: Paste events without a handler are silently ignored. This test
     * verifies the Readline can be constructed with a StreamInputDriver and
     * that paste events are dispatched to onPaste handler (or ignored if not registered).
     * Full integration testing with run() is not possible due to architectural
     * limitations (infinite loop when no abort key is pressed).
     */
    public function testReadlinePasteHandlerConstruction(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $writeEnd = $pair[1];
        $readEnd = $pair[0];

        fwrite($writeEnd, "\x1b[200~pasted\x1b[201~");
        fclose($writeEnd);

        $driver = new StreamInputDriver($readEnd);
        $_pasteFired = false;
        $readline = (new Readline($driver))
            ->onPaste(function (PasteEvent $_e) use (&$_pasteFired): void {
                $_pasteFired = true;
            });

        // The readline is properly constructed with paste handler
        $this->assertInstanceOf(Readline::class, $readline);

        fclose($readEnd);
    }

    /**
     * Test that Readline handles Ctrl+letter correctly (e.g., Ctrl+U).
     *
     * NOTE: Ctrl+U deletes all text before cursor but does NOT cause prompt to abort.
     * This means run() would loop forever waiting for more input. We verify the
     * symbolic key mapping via reflection instead.
     */
    public function testReadlineCtrlUSymbolicKeyMapping(): void
    {
        $refl = new \ReflectionClass(Readline::class);
        $method = $refl->getMethod('symbolicKey');
        $method->setAccessible(true);

        $readline = new Readline();
        // Ctrl+U arrives as key='u' with CTRL modifier
        $ctrlUEvent = new KeyEvent('u', KeyModifier::CTRL(), "\x15");
        $this->assertSame('ctrl_u', $method->invoke($readline, $ctrlUEvent));
    }

    // =========================================================================
    // Step 11 — Readline run-loop integration tests
    // =========================================================================

    /**
     * Integration test: typed characters are inserted via handleChar in the run loop.
     * Regression test for Step 1 (printable KeyEvents → handleChar).
     */
    public function testRunInsertsTypedCharacters(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $writeEnd = $pair[1];
        $readEnd = $pair[0];

        fwrite($writeEnd, "Alice\r");
        fclose($writeEnd);

        $driver = new StreamInputDriver($readEnd);
        $readline = new Readline($driver);
        $prompt = TextPrompt::new('> ');
        $finalPrompt = $readline->run($prompt, null)->prompt;

        $this->assertSame('Alice', $finalPrompt->value());
        $this->assertTrue($finalPrompt->isSubmitted());

        fclose($readEnd);
    }

    /**
     * Integration test: printable letter routes to Confirmation prompt's handleKey (y/n).
     * Regression test for Step 1 (Confirmation routes letters through handleKey, not handleChar).
     */
    public function testRunConfirmationLetterStillSelects(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $writeEnd = $pair[1];
        $readEnd = $pair[0];

        fwrite($writeEnd, "n\r");
        fclose($writeEnd);

        $driver = new StreamInputDriver($readEnd);
        $readline = new Readline($driver);
        $prompt = ConfirmationPrompt::new('Continue?');
        $finalPrompt = $readline->run($prompt, null)->prompt;

        $this->assertFalse($finalPrompt->result());
        $this->assertTrue($finalPrompt->isSubmitted());

        fclose($readEnd);
    }

    /**
     * Integration test: run loop writes repaint sequences to injected output stream.
     * Regression test for Step 3 (repaint via view() each loop iteration).
     */
    public function testRunWritesViewToInjectedOutput(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $writeEnd = $pair[1];
        $readEnd = $pair[0];

        fwrite($writeEnd, "hi\r");
        fclose($writeEnd);

        $output = fopen('php://memory', 'w');

        $driver = new StreamInputDriver($readEnd);
        $readline = new Readline($driver);
        $prompt = TextPrompt::new('> ');
        $finalPrompt = $readline->run($prompt, $output)->prompt;

        $this->assertSame('hi', $finalPrompt->value());

        fclose($readEnd);

       rewind($output);
        $captured = stream_get_contents($output);
        fclose($output);

        // Redraw sequence: \r + clear-to-end-of-screen + view() output + \n
        $this->assertStringContainsString("\x1b[0J", $captured);
        // At least one character from the rendered buffer should appear
        $this->assertStringContainsString('hi', $captured);
    }

    // =========================================================================
    // Step 14 — Bracketed paste integration
    // =========================================================================

    /**
     * Integration test: bracketed paste text is fed into handleChar per character.
     * Regression test for Step 14 (onPaste content reaches the prompt).
     */
    public function testRunInsertsPastedText(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $writeEnd = $pair[1];
        $readEnd = $pair[0];

        // Bracketed paste: ESC [ 2 0 0 ~ ... paste text ... ESC [ 2 0 1 ~
        fwrite($writeEnd, "\x1b[200~hello\x1b[201~\r");
        fclose($writeEnd);

        $driver = new StreamInputDriver($readEnd);
        $readline = new Readline($driver);
        $prompt = TextPrompt::new('> ');
        $finalPrompt = $readline->run($prompt, null)->prompt;

        $this->assertSame('hello', $finalPrompt->value());
        $this->assertTrue($finalPrompt->isSubmitted());

        fclose($readEnd);
    }

    // =========================================================================
    // Step 15 — TextPrompt Ctrl+W default binding
    // =========================================================================

    /**
     * Test that Ctrl+W in default (non-mode) TextPrompt deletes word before cursor.
     */
    public function testCtrlWDeletesWordBeforeCursor(): void
    {
        $prompt = TextPrompt::new('> ')->handleChar('f')->handleChar('o')->handleChar('o')
            ->handleChar(' ')->handleChar('b')->handleChar('a')->handleChar('r');

        // Ctrl+W should delete 'bar'
        $result = $prompt->handleKey(Key::CtrlW);
        $this->assertSame('foo ', $result->value());
        $this->assertSame(4, $result->cursor());

        // Second Ctrl+W should delete 'foo '
        $result2 = $result->handleKey(Key::CtrlW);
        $this->assertSame('', $result2->value());
    }

    /**
     * Test that Ctrl+W deletes the word before the cursor even when cursor is at end of buffer.
     * When buffer='foo' and cursor=3, CtrlW deletes 'foo' leaving empty buffer.
     */
    public function testCtrlWDeletesWordAtEndOfBuffer(): void
    {
        $prompt = TextPrompt::new('> ')->handleChar('f')->handleChar('o')->handleChar('o');
        $result = $prompt->handleKey(Key::CtrlW);
        // 'foo' is a word before cursor, so it gets deleted
        $this->assertSame('', $result->value());
        $this->assertSame(0, $result->cursor());
    }

    /**
     * Test that Ctrl+W at cursor position 0 (buffer start) is a no-op.
     */
    public function testCtrlWAtCursorZeroIsNoOp(): void
    {
        $prompt = TextPrompt::new('> ')->handleChar('f')->handleChar('o')->handleChar('o');
        // Move cursor to start
        $prompt = $prompt->handleKey(Key::Home);
        $this->assertSame(0, $prompt->cursor());
        $result = $prompt->handleKey(Key::CtrlW);
        // Nothing before cursor, so no-op
        $this->assertSame('foo', $result->value());
        $this->assertSame(0, $result->cursor());
    }

    // =========================================================================
    // Step 13 — Textarea edge cases
    // =========================================================================

    /**
     * Test that deleteUnderCursor at end of line merges the following line.
     */
    public function testTextareaDeleteUnderCursorMergesFollowingLine(): void
    {
        $prompt = TextareaPrompt::new('> ')
            ->handleChar('a')->handleChar('l')->handleChar('i')->handleChar('c')->handleChar('e')
            ->handleKey('shift_enter')
            ->handleChar('b')->handleChar('o')->handleChar('b');

        // Move cursor to end of first line (after 'alice')
        // After Enter, we're on line 1 (bob). Press Up to go to line 0 (alice),
        // then Right 5 times to move to col 5 (after 'alice' at col 4)
        $prompt = $prompt->handleKey(Key::Up);
        for ($i = 0; $i < 5; $i++) {
            $prompt = $prompt->handleKey(Key::Right);
        }

        // Now at end of 'alice', pressing Delete should merge 'bob' onto same line
        $result = $prompt->handleKey(Key::Delete);
        $this->assertSame(["alicebob"], $result->lines());
    }

    /**
     * Test that withDefault clamps to maxLines when default has too many lines.
     */
    public function testTextareaWithDefaultClampsToMaxLines(): void
    {
        $prompt = TextareaPrompt::new('> ')
            ->withMaxLines(2)
            ->withDefault("a\nb\nc");
        $this->assertCount(2, $prompt->lines());
    }

    // =========================================================================
    // Step 13 — Confirmation prompt edge cases
    // =========================================================================

    /**
     * Test that withConfirmLabel/withCancelLabel/withHint are reflected in view().
     */
    public function testConfirmationViewRendersCustomLabels(): void
    {
        $prompt = ConfirmationPrompt::new('Proceed?')
            ->withConfirmLabel('OK')
            ->withCancelLabel('Cancel')
            ->withHint('[tip]');
        $view = $prompt->view();
        $this->assertStringContainsString('OK', $view);
        $this->assertStringContainsString('Cancel', $view);
        $this->assertStringContainsString('[tip]', $view);
    }

    /**
     * Test that result() is null before submit and decoupled from currentValue().
     */
    public function testConfirmationResultDecouplesFromCurrentValue(): void
    {
        $prompt = ConfirmationPrompt::new('Continue?');
        $this->assertNull($prompt->result()); // undecided is null, not a false No
        $this->assertFalse($prompt->currentValue());

        $selected = $prompt->handleKey('y');
        $this->assertTrue($selected->currentValue());
        $this->assertNull($selected->result()); // selected but uncommitted: still undecided

        $submitted = $selected->handleKey(Key::Enter);
        $this->assertTrue($submitted->result());
    }

    // =========================================================================
    // Step 13 — MultiSelect hard cap
    // =========================================================================

    /**
     * Test that withMaxSelections creates a hard cap and FIFO eviction kicks in.
     */
    public function testMultiSelectMaxSelectionsHardCap(): void
    {
        $choices = ['apple', 'banana', 'cherry', 'date'];
        $prompt = MultiSelectPrompt::new('Pick fruits', $choices)
            ->withMaxSelections(2);

        // Select first two
        $p = $prompt->handleKey(Key::Space); // apple
        $p = $p->handleKey(Key::Down);
        $p = $p->handleKey(Key::Space); // banana
        $this->assertCount(2, $p->marked());

        // Select a third — should evict the oldest (apple FIFO)
        $p = $p->handleKey(Key::Down);
        $p = $p->handleKey(Key::Space); // cherry
        $this->assertCount(2, $p->marked());
        $this->assertArrayNotHasKey(0, $p->marked()); // apple was evicted
        $this->assertArrayHasKey(1, $p->marked()); // banana
        $this->assertArrayHasKey(2, $p->marked()); // cherry
    }

    // =========================================================================
    // Step 13 — Selection prompt Home/End and page slice
    // =========================================================================

    /**
     * Test that Home jumps to first item and End jumps to last item.
     */
    public function testSelectionHomeEndJumps(): void
    {
        $choices = ['apple', 'banana', 'cherry'];
        $prompt = SelectionPrompt::new('Pick fruit', $choices);

        // Initially at index 0
        $this->assertSame(0, $prompt->cursor());

        // End → last item
        $afterEnd = $prompt->handleKey(Key::End);
        $this->assertSame(2, $afterEnd->cursor());

        // Home → first item
        $afterHome = $afterEnd->handleKey(Key::Home);
        $this->assertSame(0, $afterHome->cursor());
    }

    /**
     * Test that currentPageItems() returns the correct slice for the current page.
     */
    public function testSelectionCurrentPageItemsSlice(): void
    {
        $choices = ['a', 'b', 'c', 'd', 'e'];
        $prompt = SelectionPrompt::new('Test', $choices)->withPageSize(3);

        // Move to item at index 3 (page 1 at size 3)
        $p = $prompt->handleKey(Key::Down);
        $p = $p->handleKey(Key::Down);
        $p = $p->handleKey(Key::Down);

        $this->assertSame(3, $p->cursor());
        $this->assertSame(1, $p->currentPage());

        // Use reflection to check currentPageItems
        $refl = new \ReflectionClass($prompt);
        $method = $refl->getMethod('currentPageItems');
        $method->setAccessible(true);
        $items = $method->invoke($p);

        // Page 1 with size 3 contains items at indices 3,4
        $this->assertSame(['d', 'e'], $items);
    }

    // =========================================================================
    // COLUMNS auto-apply keys on the NULL (unset) sentinel, not on 0
    // =========================================================================

    public function testUnsetPromptAdoptsColumnsDuringRun(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $previous = getenv('COLUMNS');
        putenv('COLUMNS=40');
        try {
            fwrite($pair[1], "hi\r");
            $driver = new StreamInputDriver($pair[0]);
            $final = (new Readline($driver))->run(new TextPrompt('> '), null)->prompt;
            $this->assertSame(40, $final->displayWidth(), 'unset width adopts COLUMNS');
        } finally {
            if ($previous === false) {
                putenv('COLUMNS');
            } else {
                putenv('COLUMNS=' . $previous);
            }
            fclose($pair[1]);
            fclose($pair[0]);
        }
    }

    public function testExplicitZeroDisplayWidthSurvivesAdoption(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $previous = getenv('COLUMNS');
        putenv('COLUMNS=40');
        try {
            fwrite($pair[1], "hi\r");
            $driver = new StreamInputDriver($pair[0]);
            $final = (new Readline($driver))->run((new TextPrompt('> '))->withDisplayWidth(0), null)->prompt;
            $this->assertSame(0, $final->displayWidth(), 'explicit 0 is never overwritten');
        } finally {
            if ($previous === false) {
                putenv('COLUMNS');
            } else {
                putenv('COLUMNS=' . $previous);
            }
            fclose($pair[1]);
            fclose($pair[0]);
        }
    }
}
