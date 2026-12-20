<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Readline\Key;
use SugarCraft\Readline\TextPrompt;
use SugarCraft\Readline\UndoManager;

/**
 * Finding 086: pushUndoOn stored the text only, so Ctrl+Z restored words
 * but always parked the caret at end of text. Frames now carry
 * (text, caret) pairs; the UndoManager itself stays value-agnostic and
 * ferries the opaque encoded frame.
 */
final class TextPromptUndoCaretTest extends TestCase
{
    private static function cursorOf(TextPrompt $p): int
    {
        $property = new \ReflectionProperty(TextPrompt::class, 'line');
        return $property->getValue($p)->caret();
    }

    private static function managerOf(TextPrompt $p): ?UndoManager
    {
        $property = new \ReflectionProperty(TextPrompt::class, 'undoManager');
        return $property->getValue($p);
    }

    public function testMidBufferEditUndoRestoresTheCaretColumn(): void
    {
        $typed = TextPrompt::new('> ')
            ->withUndoManager(new UndoManager())
            ->handleChar('a')->handleChar('b')->handleChar('c')
            ->handleKey(Key::Left)->handleKey(Key::Left);
        $before = $typed->handleChar('X');
        $this->assertSame('aXbc', $before->value());
        $this->assertSame(2, self::cursorOf($before));

        $undone = $before->handleKey('ctrl_z');
        $this->assertSame('abc', $undone->value());
        $this->assertSame(1, self::cursorOf($undone), 'caret returns to its recorded column');
        // Byte pin: the restored frame is indistinguishable from never
        // having typed the X — the reverse-video caret block sits at the
        // same byte offset.
        $this->assertSame($typed->view(), $undone->view());
    }

    public function testRedoRestoresTextAndCaretTogether(): void
    {
        $edited = TextPrompt::new('> ')
            ->withUndoManager(new UndoManager())
            ->handleChar('a')->handleChar('b')->handleChar('c')
            ->handleKey(Key::Left)->handleKey(Key::Left)
            ->handleChar('X');

        $undone = $edited->handleKey('ctrl_z');
        $redone = $undone->handleKey('ctrl_y');

        $this->assertSame('aXbc', $redone->value());
        $this->assertSame(2, self::cursorOf($redone));
        $this->assertSame($edited->view(), $redone->view());
    }

    public function testMultibyteCaretRoundTrip(): void
    {
        $typed = TextPrompt::new('> ')
            ->withUndoManager(new UndoManager())
            ->handleChar("\u{fc}")->handleChar('a')->handleChar('b')->handleChar('c')
            ->handleKey(Key::Left);
        $edited = $typed->handleChar('X');
        $this->assertSame("\u{fc}abXc", $edited->value());

        $undone = $edited->handleKey('ctrl_z');
        $this->assertSame("\u{fc}abc", $undone->value());
        $this->assertSame(3, self::cursorOf($undone));
        $this->assertSame($typed->view(), $undone->view());
    }

    public function testLegacyRawFramesDecodeToTheOldLaw(): void
    {
        // A host-seeded stack of plain strings (pre-caret frames) keeps
        // working: text restored, caret at end, clamped and sane.
        $p = TextPrompt::new('> ')
            ->withUndoManager(new UndoManager(['plaintext']));

        $undone = $p->handleKey('ctrl_z');
        $this->assertSame('plaintext', $undone->value());
        $this->assertSame(9, self::cursorOf($undone));
    }

    /**
     * Finding 015 capture: a lone 0xFF byte survives handleChar's byte
     * gates, and a frame snapshotting that buffer used to encode to false
     * cast to '' — the next Ctrl+Z restored the silent blank and wiped the
     * line. JSON_INVALID_UTF8_SUBSTITUTE now encodes the invalid byte as
     * U+FFFD: undo restores the line with a replacement glyph, caret kept.
     */
    public function testInvalidUtf8BufferUndoesToSubstitutedFrameNotABlankLine(): void
    {
        $typed = TextPrompt::new('> ')
            ->withUndoManager(new UndoManager())
            ->handleChar('a')
            ->handleChar("\xFF")
            ->handleKey(Key::Left);
        $edited = $typed->handleChar('b');

        $undone = $edited->handleKey(Key::CtrlZ);
        $this->assertSame("a\u{FFFD}", $undone->value(), 'undo restores the 0xFF buffer as U+FFFD, never a wipe');
        $this->assertSame(1, self::cursorOf($undone));

        // The redo leg round-trips the frame recorded when Ctrl+Z was
        // pressed: that buffer had already lost the invalid byte to the
        // mbstring '?' inside LineBuffer::insert's splice.
        $redone = $undone->handleKey(Key::CtrlY);
        $this->assertSame('ab?', $redone->value());
        $this->assertSame(2, self::cursorOf($redone));
    }

    /**
     * The stronger law behind the fix: a frame that cannot be encoded is
     * skipped with a notice, so the stack itself never carries the silent
     * '' snapshot a later Ctrl+Z would restore as a wiped line.
     */
    public function testUndoStackNeverCarriesASilentEmptyFrame(): void
    {
        $edited = TextPrompt::new('> ')
            ->withUndoManager(new UndoManager())
            ->handleChar('a')
            ->handleChar("\xFF")
            ->handleKey(Key::Left)
            ->handleChar('b');

        $manager = self::managerOf($edited);
        $this->assertNotNull($manager);
        $top = (new \ReflectionProperty(UndoManager::class, 'undoTop'))->getValue($manager);
        $this->assertNotNull($top, 'the caret-jump run must have snapshotted a frame');
        do {
            $this->assertNotSame('', $top->state, 'no frame on the stack may be the silent empty encode');
            $this->assertIsArray(
                json_decode($top->state, true),
                'every pushed frame is an encoded [text, caret] pair'
            );
            $top = $top->older;
        } while ($top !== null);
    }

    /**
     * Finding 042: the completion replacement pushed no frame, so one
     * Ctrl+Z after Tab walked past the Tab AND past the typed prefix,
     * emptying the line in a single bound. A replacement now snapshots
     * once, making Tab exactly one undo step.
     */
    public function testCompletionReplacementIsOneUndoStepBackToTheTypedPrefix(): void
    {
        $completed = TextPrompt::new('> ')
            ->withUndoManager(new UndoManager())
            ->withCompletions(['apple', 'application'])
            ->handleChar('a')->handleChar('p')->handleChar('p')
            ->handleKey(Key::Tab);
        $this->assertSame('appl', $completed->value(), 'Tab completed to the common prefix');

        $undone = $completed->handleKey(Key::CtrlZ);
        $this->assertSame('app', $undone->value(), 'single Ctrl+Z restores the pre-Tab input');
        $this->assertSame(3, self::cursorOf($undone));

        $redone = $undone->handleKey(Key::CtrlY);
        $this->assertSame('appl', $redone->value(), 'redo walks back into the completion');
    }

    /**
     * Each ring cycle replaces the buffer, so each costs its own undo
     * step: Tab Tab walks 'app' -> 'appl' -> 'apple', and Ctrl+Z lands on
     * 'appl', not back on the typed prefix.
     */
    public function testCompletionCycleReplacementsEachCostOneUndoStep(): void
    {
        $cycled = TextPrompt::new('> ')
            ->withUndoManager(new UndoManager())
            ->withCompletions(['apple', 'application'])
            ->handleChar('a')->handleChar('p')->handleChar('p')
            ->handleKey(Key::Tab)
            ->handleKey(Key::Tab);
        $this->assertSame('apple', $cycled->value());

        $undone = $cycled->handleKey(Key::CtrlZ);
        $this->assertSame('appl', $undone->value(), 'one cycle back is one undo');
    }

    public function testHiddenPromptsStillTakeNoFrames(): void
    {
        $p = TextPrompt::new('PIN: ')
            ->withUndoManager(new UndoManager())
            ->withHidden(true)
            ->handleChar('s')->handleChar('e')->handleChar('c');

        $manager = self::managerOf($p);
        $this->assertNotNull($manager);
        $this->assertFalse($manager->canUndo(), 'secrets (and their carets) never enter undo state');
    }
}
