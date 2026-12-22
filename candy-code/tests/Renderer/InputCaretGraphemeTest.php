<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Renderer;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;

/**
 * E5 — the input caret may not be spliced INSIDE a grapheme cluster.
 *
 * `Renderer::renderInput()` composes prompt + `mb_substr(draft, 0, offset)` +
 * `█` + `mb_substr(draft, offset)` from `Chat::inputCursorOffset()`, a FLAT
 * CODE-POINT number. A splice between `e` and U+0301 (combining acute) hands
 * the orphaned mark to the block glyph: the accent stops accenting the `e` and
 * rides the `█` instead.
 *
 * Two guards keep that from happening, and both are pinned here. The draft
 * widget (`sugar-forms`' `TextArea`) moves by whole grapheme clusters, so no
 * key can park the caret inside one. The paint does not rely on that:
 * `snapToClusterStart()` floors the offset to the cluster boundary at or
 * before it. That second guard still has a real job, because the offset is
 * measured on the SANITIZED draft: a control character between a base and its
 * mark is a cluster boundary to the widget and is gone from the painted text,
 * so a caret resting there lands inside the joined cluster.
 *
 * Assertions are adjacency on the plain (SGR-stripped) input-box rows: the
 * defect is the caret sitting right of a base whose mark continues left of
 * it, and "the mark follows its base" is the whole fix. The box is located by
 * its `└`/`┌` `Border::normal()` corners walked up from the bottom, the same
 * predicate {@see InputWrapTest::inputBox()} uses and for the same reason —
 * the frame's row count moves with everything else in it.
 */
final class InputCaretGraphemeTest extends TestCase
{
    use HomeSandboxTrait;

    private string $homeSandbox = '';

    protected function setUp(): void
    {
        // Constructing a Chat walks the skill trees under HOME; sandbox both
        // spellings so nothing here depends on what this machine has installed.
        $this->homeSandbox = $this->useHomeSandbox(
            sys_get_temp_dir() . '/crush_input_grapheme_home_' . bin2hex(random_bytes(6)),
        );
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();
        @rmdir($this->homeSandbox);

        parent::tearDown();
    }

    /**
     * The reported shape, driven by keystrokes: `e` + combining acute + `x`,
     * caret stepped back twice. The second step crosses the whole cluster, so
     * the caret rests before it and the frame paints it there, with the mark
     * glued to its base.
     */
    public function testTheCaretIsNeverPaintedBetweenABaseAndItsCombiningMark(): void
    {
        $chat = $this->chat("e\u{0301}x", 60);
        [$chat] = $chat->update(new KeyMsg(KeyType::Left));
        self::assertSame(2, $chat->inputCursorOffset(), 'the first step crosses the x');
        [$chat] = $chat->update(new KeyMsg(KeyType::Left));
        self::assertSame(0, $chat->inputCursorOffset(), 'the second step crosses the whole cluster, never one codepoint of it');

        $box = implode('', $this->inputBox($chat));

        self::assertSame(1, substr_count($box, "\u{2588}"), 'one caret');
        self::assertStringContainsString("\u{2588}e\u{0301}", $box, 'the caret leads the whole cluster');
        self::assertStringNotContainsString("e\u{2588}", $box, 'the frame may not split the cluster');
    }

    /**
     * The paint's own guard, on a draft where the widget's boundary is not a
     * boundary of what is painted: a BEL between `e` and its mark separates
     * them for the widget, and the sanitizer removes it from the frame. The
     * caret resting after the BEL measures as offset 1 of the painted text,
     * inside the cluster the removal formed, and must be snapped before it.
     */
    public function testAControlCharacterInsideAClusterDoesNotLetTheCaretSplitIt(): void
    {
        $chat = $this->chat("e\x07\u{0301}x", 60);
        [$chat] = $chat->update(new KeyMsg(KeyType::Home));
        [$chat] = $chat->update(new KeyMsg(KeyType::Right));
        [$chat] = $chat->update(new KeyMsg(KeyType::Right));
        self::assertSame("e\x07\u{0301}x", $chat->inputBuf, 'fixture: the draft kept the control character');
        self::assertSame(2, $chat->inputCursorOffset(), 'fixture: the caret rests between the BEL and the mark');

        $box = implode('', $this->inputBox($chat));

        self::assertStringContainsString("\u{2588}e\u{0301}x", $box, 'the snapped caret leads the whole cluster');
        self::assertStringNotContainsString("e\u{2588}", $box, 'the frame may not split the cluster');
    }

    /**
     * Every exact boundary paints byte-identically to what it painted before
     * the snap existed: end (the shape all older captures hold), Home, and a
     * step to the boundary AFTER the cluster.
     */
    public function testBoundaryOffsetsPaintUnmoved(): void
    {
        $atEnd = implode('', $this->inputBox($this->chat("e\u{0301}x", 60)));
        self::assertStringContainsString("e\u{0301}x\u{2588}", $atEnd);

        $chat = $this->chat("e\u{0301}x", 60);
        [$chat] = $chat->update(new KeyMsg(KeyType::Home));
        self::assertSame(0, $chat->inputCursorOffset(), 'fixture: Home parked the caret on the left boundary');
        $atHome = implode('', $this->inputBox($chat));
        self::assertStringContainsString("\u{2588}e\u{0301}x", $atHome);

        [$chat] = $chat->update(new KeyMsg(KeyType::Right));
        self::assertSame(2, $chat->inputCursorOffset(), 'fixture: the caret sits on the boundary after the cluster');
        $afterCluster = implode('', $this->inputBox($chat));
        self::assertStringContainsString("e\u{0301}\u{2588}x", $afterCluster, 'a legal offset keeps its exact bytes');
    }

    /**
     * The same for the widest cluster this project renders: a ZWJ emoji couple
     * is three codepoints and one step of the caret. The paint shows the couple
     * whole with the caret on either side of it - a caret inside it would paint
     * half a man and a divorced zero-width joiner.
     */
    public function testTheCaretIsNeverPaintedInsideAZwjEmojiCluster(): void
    {
        $couple = "\u{1F468}\u{200D}\u{1F469}";
        $chat = $this->chat("a{$couple}b", 60);
        [$chat] = $chat->update(new KeyMsg(KeyType::Home));
        [$chat] = $chat->update(new KeyMsg(KeyType::Right));
        self::assertSame(1, $chat->inputCursorOffset(), 'the first step crosses the a');
        $before = implode('', $this->inputBox($chat));

        [$chat] = $chat->update(new KeyMsg(KeyType::Right));
        self::assertSame(4, $chat->inputCursorOffset(), 'the second step crosses all three codepoints of the couple');
        $after = implode('', $this->inputBox($chat));

        self::assertStringContainsString("a\u{2588}{$couple}b", $before);
        self::assertStringContainsString("a{$couple}\u{2588}b", $after);
    }

    // =====================================================================
    // fixtures
    // =====================================================================

    private function chat(string $draft, int $cols): Chat
    {
        return (new Chat(inputBuf: $draft, backend: new EchoBackend()))->withSize($cols, 24);
    }

    /**
     * The CONTENT rows of the input box, border rows dropped - the same
     * bottom-up `└`/`┌` walk {@see InputWrapTest::inputBox()} documents.
     *
     * @return list<string>
     */
    private function inputBox(Chat $chat): array
    {
        $rows = array_map(
            static fn (string $r): string => preg_replace('/\x1b\[[0-9;]*[A-Za-z]/', '', $r) ?? $r,
            explode("\n", $chat->view()),
        );

        $close = -1;
        for ($i = count($rows) - 1; $i >= 0; $i--) {
            if (str_starts_with($rows[$i], '└')) {
                $close = $i;
                break;
            }
        }
        self::assertGreaterThan(0, $close, 'no input-box closing border in the frame');

        $open = -1;
        for ($i = $close - 1; $i >= 0; $i--) {
            if (str_starts_with($rows[$i], '┌')) {
                $open = $i;
                break;
            }
        }
        self::assertGreaterThanOrEqual(0, $open, 'no input-box opening border in the frame');

        return array_values(array_slice($rows, $open + 1, $close - $open - 1));
    }
}
