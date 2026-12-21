<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Readline\Key;
use SugarCraft\Readline\Styles;
use SugarCraft\Readline\TextareaPrompt;
use SugarCraft\Readline\TextPrompt;
use SugarCraft\Readline\UndoManager;

/**
 * The placeholder concept (finding 033, promptkit `WithPlaceholder`
 * parity): a dim hint riding the caret row ONLY while the buffer is
 * empty, never into the value. The hint is display-side state that
 * never enters LineBuffer, so every exclusion below is structural in
 * the source — and each is pinned here anyway, because placeholder-into-
 * value is the vacuity killer: a hint that could be submitted is not a
 * hint, it is a pre-filled answer with extra steps.
 */
final class PlaceholderTest extends TestCase
{
    public function testPlaceholderPaintsDimOnlyWhileBufferIsEmpty(): void
    {
        $prompt = TextPrompt::new('Name: ')->withPlaceholder('type here');
        self::assertStringContainsString(
            "\x1b[2mtype here\x1b[0m",
            $prompt->view(),
            'an empty buffer must paint the hint on the DIM slot'
        );
        $typed = $prompt->handleChar('a');
        self::assertStringNotContainsString(
            'type here',
            $typed->view(),
            'the first character retires the hint'
        );
    }

    public function testClearToEmptyReshowsPlaceholder(): void
    {
        $prompt = TextPrompt::new('q: ')->withPlaceholder('hint');
        $typed  = $prompt->handleChar('a')->handleChar('b');
        self::assertStringNotContainsString('hint', $typed->view());
        $cleared = $typed->handleKey(Key::Backspace)->handleKey(Key::Backspace);
        self::assertSame('', $cleared->value());
        self::assertStringContainsString(
            "\x1b[2mhint\x1b[0m",
            $cleared->view(),
            'the mirror law: clearing the buffer back to empty re-shows the hint'
        );
    }

    public function testPlaceholderNeverReachesValueOrSubmit(): void
    {
        $prompt = TextPrompt::new('pw: ')->withPlaceholder('min 8 chars');
        self::assertSame('', $prompt->value(), 'an empty buffer is empty, hint or no hint');
        self::assertSame('', $prompt->submit()->value());

        // The validator sees the buffer, not the hint: a rule that
        // rejects '' must still reject while the placeholder paints.
        $seen    = null;
        $guarded = $prompt->withValidator(static function (string $v) use (&$seen): bool {
            $seen = $v;
            return $v !== '';
        });
        $rejected = $guarded->submit();
        self::assertFalse($rejected->isSubmitted());
        self::assertSame('', $seen, 'the placeholder must not be the string handed to the validator');
    }

    public function testPlaceholderIsExcludedFromCharLimitMath(): void
    {
        // 'abcdefgh' is longer than the limit; if the hint counted toward
        // it, the first keystroke would be refused.
        $prompt = TextPrompt::new('L')->withPlaceholder('abcdefgh')->withCharLimit(2);
        $typed  = $prompt->handleChar('x')->handleChar('y');
        self::assertSame('xy', $typed->value());
        self::assertSame('xy', $typed->handleChar('z')->value(), 'the real limit still binds');
    }

    public function testPlaceholderIsExcludedFromKillYank(): void
    {
        $prompt = TextPrompt::new('L')->withPlaceholder('kill-me-not');
        $typed  = $prompt->handleChar('h')->handleChar('i');
        $killed = $typed->handleKey(Key::CtrlU);
        self::assertSame('', $killed->value(), 'the kill must empty the buffer, not swap in the hint');
        self::assertStringContainsString("\x1b[2mkill-me-not\x1b[0m", $killed->view());
        $wordKilled = $prompt->handleChar('a')->handleChar(' ')->handleChar('b')
            ->handleKey(Key::CtrlW);
        self::assertStringNotContainsString('kill-me-not', $wordKilled->value());
    }

    public function testPlaceholderIsNotACompletionPrefix(): void
    {
        // If the hint were the prefix, Tab would complete from 'f' to
        // 'foo'; excluded, Tab sees the empty buffer and only arms the
        // candidate preview (finding 085 law).
        $prompt = TextPrompt::new('L')
            ->withPlaceholder('f')
            ->withCompletions(['foo', 'bar']);
        $tabbed = $prompt->handleKey(Key::Tab);
        self::assertSame('', $tabbed->value(), 'the hint must not seed the completion prefix');
        $typed = $prompt->handleChar('f')->handleChar('o')->handleChar('o');
        self::assertSame('foo', $typed->value());
    }

    public function testPlaceholderIsExcludedFromUndoFrames(): void
    {
        $prompt = TextPrompt::new('L')
            ->withPlaceholder('undo-me-not')
            ->withUndoManager(new UndoManager());
        $typed = $prompt->handleChar('a')->handleChar('b');
        $undone = $typed->handleKey(Key::CtrlZ);
        self::assertSame('', $undone->value(), 'an undo returns to the empty buffer, never to the hint');
        self::assertStringContainsString(
            "\x1b[2mundo-me-not\x1b[0m",
            $undone->view(),
            'and the emptied frame re-shows the hint as the mirror law says'
        );
    }

    public function testPlaceholderPaintsOnHiddenPrompt(): void
    {
        // The motivating case of finding 033: a password field hints its
        // expected format without seeding input. The hint is host
        // wording, not buffered secret, so the hidden gate that mutes
        // autosuggest and completion echoes does not mute it.
        $prompt = TextPrompt::new('pw: ')->withHidden()->withPlaceholder('min 8 chars');
        self::assertStringContainsString("\x1b[2mmin 8 chars\x1b[0m", $prompt->view());
        $typed = $prompt->handleChar('s');
        self::assertStringNotContainsString('min 8 chars', $typed->view());
        self::assertStringContainsString('*', $typed->view(), 'mask rendering unchanged');
    }

    public function testPlaceholderRidesTheDimSlot(): void
    {
        // sr-S20's settled seam: the hint is a dim auxiliary surface and
        // must repaint with the slot, not with a literal.
        $prompt = TextPrompt::new('L')->withPlaceholder('themed');
        self::assertStringContainsString("\x1b[2mthemed\x1b[0m", $prompt->view());
        $repainted = $prompt->withDimStyle(Styles::COMPLETION)->view();
        self::assertStringContainsString("\x1b[90mthemed\x1b[0m", $repainted);
        self::assertStringNotContainsString("\x1b[2m", $repainted, 'the hint rides the slot, not a literal');
    }

    public function testDefaultWinsOverPlaceholder(): void
    {
        // withDefault() seeds a REAL value; the hint must never paint
        // over it and its semantics stay byte-untouched.
        $prompt = TextPrompt::new('L')->withDefault('seed')->withPlaceholder('hint');
        self::assertSame('seed', $prompt->value());
        self::assertStringNotContainsString('hint', $prompt->view());
        self::assertStringContainsString('seed', $prompt->view());
    }

    public function testEmptyPlaceholderKeepsFramesByteIdentical(): void
    {
        // BC guard: the unset state (and an explicit '') paints exactly
        // the pre-feature frame.
        self::assertSame(
            TextPrompt::new('L: ')->view(),
            TextPrompt::new('L: ')->withPlaceholder('')->view(),
        );
        self::assertSame(
            TextareaPrompt::new('L: ')->view(),
            TextareaPrompt::new('L: ')->withPlaceholder('')->view(),
        );
    }

    public function testPlaceholderIsClippedToDisplayWidth(): void
    {
        // Label 'L' costs 1 cell, the caret ' ' costs 1: the hint gets
        // width-2 cells and the shared '…' budget on truncation.
        $prompt = TextPrompt::new('L')
            ->withPlaceholder('abcdefghij')
            ->withDisplayWidth(10);
        self::assertStringContainsString("\x1b[2mabcdefg…\x1b[0m", $prompt->view());

        // No room left under label+caret: the hint does not paint rather
        // than soft-wrap the row into the repaint staircase.
        $tight = TextPrompt::new('LLLLLLLLLL')
            ->withPlaceholder('nope')
            ->withDisplayWidth(10);
        self::assertStringNotContainsString('nope', $tight->view());
    }

    public function testTextareaPlaceholderPaintsWhileEmpty(): void
    {
        $prompt = TextareaPrompt::new('Body')->withPlaceholder('write here');
        self::assertStringContainsString("\x1b[2mwrite here\x1b[0m", $prompt->view());
        $typed = $prompt->handleChar('x');
        self::assertStringNotContainsString('write here', $typed->view());
        $cleared = $typed->handleKey(Key::Backspace);
        self::assertStringContainsString(
            "\x1b[2mwrite here\x1b[0m",
            $cleared->view(),
            'the mirror law holds on the textarea too'
        );
    }

    public function testTextareaPlaceholderHidesForANonEmptyBlankBuffer(): void
    {
        // Two empty lines are NOT an empty buffer: value() is "\n", and
        // a hint over an explicit newline would lie about the state.
        $prompt = TextareaPrompt::new('Body')->withPlaceholder('hint');
        $broken = $prompt->handleKey(Key::CtrlJ);
        self::assertSame("\n", $broken->value());
        self::assertStringNotContainsString('hint', $broken->view());
    }

    public function testTextareaPlaceholderNeverReachesValueOrLines(): void
    {
        $prompt = TextareaPrompt::new('Body')->withPlaceholder('secret-hint');
        self::assertSame('', $prompt->value());
        self::assertSame([''], $prompt->lines());
        self::assertSame('', $prompt->submit()->value());
        self::assertSame(1, $prompt->lineCount());
    }

    public function testTextareaPlaceholderIsClippedByRowFit(): void
    {
        // The hint is one more segment of the caret row: the shared
        // segment budget clips it with '…' instead of wrapping the frame.
        $prompt = TextareaPrompt::new('L')
            ->withPlaceholder('abcdefghij')
            ->withDisplayWidth(8);
        self::assertStringContainsString("\x1b[2mabcdef…\x1b[0m", $prompt->view());
    }

    public function testTextareaDimSlotReachesThePlaceholder(): void
    {
        $prompt = TextareaPrompt::new('L')->withPlaceholder('themed');
        $repainted = $prompt->withDimStyle(Styles::ERROR)->view();
        self::assertStringContainsString("\x1b[31mthemed\x1b[0m", $repainted);
        self::assertStringNotContainsString("\x1b[2m", $repainted);
    }
}
