<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Readline\History\InMemoryHistory;
use SugarCraft\Readline\Key;
use SugarCraft\Readline\MultiSelectPrompt;
use SugarCraft\Readline\SelectionPrompt;
use SugarCraft\Readline\TextareaPrompt;
use SugarCraft\Readline\TextPrompt;

/**
 * Findings 033/084 (S-31): the transient notice row. Every silent refusal
 * in the shipped surfaces announces on a dim line that lives exactly one
 * input beat — the FIFO eviction at the selection cap, Ctrl+R over an
 * empty history store, and the newline a max-lines bound refuses. Finding
 * 057 adds the two list submit-refusals: the min-unmet Enter on
 * MultiSelectPrompt and the empty-filter Enter on SelectionPrompt.
 */
final class NoticeRowTest extends TestCase
{
    public function testNoticePaintsAsDimRowUnderTheBody(): void
    {
        $p = TextPrompt::new('> ')->withHistory(new InMemoryHistory())
            ->handleKey(Key::CtrlR);

        self::assertSame(
            "\x1b[1;36m> \x1b[0m\x1b[7m \x1b[0m\n\x1b[90mHistory is empty\x1b[0m",
            $p->view(),
            'the notice rides the dim palette under the prompt line',
        );
    }

    public function testNoticeDiesOnTheNextKey(): void
    {
        $p = TextPrompt::new('> ')->withHistory(new InMemoryHistory())
            ->handleKey(Key::CtrlR);
        self::assertStringContainsString('History is empty', $p->view());

        $after = $p->handleChar('a');

        self::assertStringNotContainsString('History is empty', $after->view());
        self::assertStringContainsString('a', $after->value());
    }

    public function testNoNoticeWhenNoHistoryIsWiredAtAll(): void
    {
        // The null-history door stays silent by design (finding 084 scoped
        // the refusal announcement to a wired-but-empty store); there is
        // no capability to promise here, not one being refused.
        $p = TextPrompt::new('> ')->handleKey(Key::CtrlR);

        self::assertFalse($p->isSearching());
        self::assertStringNotContainsString('History is empty', $p->view());
    }

    public function testTextareaRefusalAnnouncesAndTheNextKeystrokeClears(): void
    {
        $p = TextareaPrompt::new('Body')->withMaxLines(1)
            ->handleChar('x')->handleKey(Key::CtrlJ);

        self::assertSame(['x'], $p->lines());
        self::assertStringContainsString("\x1b[90mCannot add a line: maximum 1 reached\x1b[0m", $p->view());

        $typed = $p->handleChar('!');
        self::assertSame(['x!'], $typed->lines());
        self::assertStringNotContainsString('maximum 1 reached', $typed->view());

        // Positive control: the bound itself does not wedge newlines.
        $grown = TextareaPrompt::new('Body')->withMaxLines(2)
            ->handleChar('x')->handleKey(Key::CtrlJ);
        self::assertCount(2, $grown->lines());
    }

    public function testFifoEvictionAtTheSelectionCapAnnouncesTheVictim(): void
    {
        $p = MultiSelectPrompt::new('Picks', ['apple', 'banana', 'cherry'])
            ->withMaxSelections(2)
            ->handleKey(Key::Space)                 // apple
            ->handleKey(Key::Down)->handleKey(Key::Space)   // banana
            ->handleKey(Key::Down)->handleKey(Key::Space);  // cherry evicts apple

        self::assertSame(['banana', 'cherry'], $p->selectedValues());
        self::assertStringContainsString(
            "\x1b[90mun-marked apple to respect the limit of 2\x1b[0m",
            $p->view(),
        );

        $next = $p->handleKey(Key::Down);
        self::assertStringNotContainsString('un-marked', $next->view());
        self::assertSame(['banana', 'cherry'], $next->selectedValues());
    }

    public function testEnterOnFullyFilteredOutListIsRefusedWithAnnounce(): void
    {
        $p = MultiSelectPrompt::new('Picks', ['apple', 'banana'])
            ->handleChar('q')                      // filter matches nothing
            ->handleKey(Key::Enter);

        self::assertFalse($p->isSubmitted(), 'the README refusal promise: Enter on no matches never submits an empty result');
        self::assertStringContainsString(
            "\x1b[90mnothing matches the filter\x1b[0m",
            $p->view(),
        );

        // Backspace restores a match; Enter then submits normally.
        $restored = $p->handleKey(Key::Backspace)->handleKey(Key::Enter);
        self::assertTrue($restored->isSubmitted());
    }

    public function testListNoticeAlsoDiesOnTypedFilterInput(): void
    {
        // The notice funnel is shared between handleKey and handleChar, so
        // type-to-filter clears it just like an arrow key would.
        $p = MultiSelectPrompt::new('Picks', ['apple', 'banana', 'cherry'])
            ->withMaxSelections(1)
            ->handleKey(Key::Space)
            ->handleKey(Key::Down)->handleKey(Key::Space);
        self::assertStringContainsString('un-marked apple', $p->view());

        $typed = $p->handleChar('b');
        self::assertStringNotContainsString('un-marked apple', $typed->view());
    }

    public function testMinUnmetEnterAnnouncesOnTheNoticeRow(): void
    {
        // finding 057: the min veto is the press-and-nothing-happens beat the
        // finding-034 notice cured one branch over — pin the announce on a
        // 2-min MultiSelect.
        $p = MultiSelectPrompt::new('Picks', ['apple', 'banana', 'cherry'])
            ->withMinSelections(2)
            ->handleKey(Key::Enter);

        self::assertFalse($p->isSubmitted(), 'a below-min Enter never submits');
        self::assertStringContainsString(
            "\x1b[90mselect at least 2 before submitting (0 selected)\x1b[0m",
            $p->view(),
        );

        // Transient law: the next keystroke clears the announce...
        $next = $p->handleKey(Key::Down);
        self::assertStringNotContainsString('select at least', $next->view());

        // ...and meeting the min lets Enter through.
        $done = $next
            ->handleKey(Key::Space)                        // banana
            ->handleKey(Key::Down)->handleKey(Key::Space) // cherry
            ->handleKey(Key::Enter);
        self::assertTrue($done->isSubmitted());
        self::assertSame(['banana', 'cherry'], $done->selectedValues());
    }

    public function testEmptyFilterEnterOnSelectionPromptAnnounces(): void
    {
        // finding 057: the README's empty-filter refusal announces on both
        // list surfaces through the same transient channel.
        $p = SelectionPrompt::new('Pick', ['apple', 'banana'])
            ->handleChar('q')                      // filter matches nothing
            ->handleKey(Key::Enter);

        self::assertFalse($p->isSubmitted(), 'the refusal promise: Enter on no matches never submits');
        self::assertStringContainsString(
            "\x1b[90mnothing matches the filter\x1b[0m",
            $p->view(),
        );

        // Space is the second Enter on this surface and answers alike.
        self::assertStringContainsString(
            'nothing matches the filter',
            $p->handleKey(Key::Space)->view(),
        );

        // Backspace restores a match; Enter then submits normally.
        $restored = $p->handleKey(Key::Backspace)->handleKey(Key::Enter);
        self::assertTrue($restored->isSubmitted());
        self::assertSame('apple', $restored->selectedValue());
    }
}
