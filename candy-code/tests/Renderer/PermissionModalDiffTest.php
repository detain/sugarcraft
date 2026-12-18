<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Renderer;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Message;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Tools\ToolCall as EngineToolCall;
use SugarCraft\Code\Tui\PermissionModal\ModalBackdrop;
use SugarCraft\Code\Tui\PermissionModal\PermissionModal;
use SugarCraft\Code\Tui\PermissionModal\PermissionText;
use SugarCraft\Code\Tui\SgrFill;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

/**
 * The permission prompt for a file-changing call (owner report 2026-12-17):
 * the box widens to its diff, a long changed line wraps instead of being cut
 * at the box edge, the raw `old_string` / `new_string` dump gives way to a
 * one-row header while the diff shows the same text, `v` really is the full
 * view, the elision row carries one ellipsis, and the transcript does not
 * show beside the box.
 *
 * Driven through the engine turn's real route (a `PermissionAsked` pumped
 * onto the live inbox), so this file builds no `PermissionRequestMsg`.
 */
final class PermissionModalDiffTest extends TestCase
{
    private const TRAILING_COMMENT = '// a long trailing comment that goes on and on well past sixty cells of the box edge';

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/r4-diff-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0o700, true);
        $body = '';
        for ($i = 0; $i < 40; $i++) {
            $body .= "    \$value{$i} = compute(\$input, {$i}); " . self::TRAILING_COMMENT . " {$i}\n";
        }
        file_put_contents($this->root . '/big.php', $body);
    }

    protected function tearDown(): void
    {
        @unlink($this->root . '/big.php');
        @rmdir($this->root);
    }

    public function testALongChangedLineWrapsInsteadOfBeingCutAtEveryWidth(): void
    {
        foreach ([[80, 40], [160, 40], [250, 60]] as [$cols, $rows]) {
            $text = self::unwrapped($this->box($this->editing(1, $cols, $rows)));

            // Whitespace aside (a wrap may fall on a space): every character
            // of both changed lines is on screen, in order.
            $flat = (string) preg_replace('/\s+/u', '', $text);
            self::assertStringContainsString((string) preg_replace('/\s+/u', '', '-    $value0 = compute($input, 0); ' . self::TRAILING_COMMENT . ' 0'), $flat, "the removed line, whole, at {$cols}");
            self::assertStringContainsString((string) preg_replace('/\s+/u', '', '+    $renamed0 = compute($input, 0); ' . self::TRAILING_COMMENT . ' 0'), $flat, "the added line, whole, at {$cols}");
        }
    }

    public function testTheChangedLinesShowInTheCollapsedViewOnShortPanes(): void
    {
        // One changed line in the middle of the file: three context lines and
        // the hunk headers sit above it, three context lines below. On a
        // short pane the context gives way, never the change being approved.
        foreach ([[80, 24], [80, 28], [80, 32], [120, 24], [160, 30], [250, 50]] as [$cols, $rows]) {
            $flat = (string) preg_replace('/\s+/u', '', self::unwrapped($this->box($this->editing(1, $cols, $rows, from: 20))));
            self::assertStringContainsString('-$value20=compute($input,20);', $flat, "the removed line shows collapsed at {$cols}x{$rows}");
            self::assertStringContainsString('+$renamed20=compute($input,20);', $flat, "the added line shows collapsed at {$cols}x{$rows}");
        }
    }

    public function testTheCollapsedDiffKeepsItsChangedLinesBeforeItsContext(): void
    {
        $preview = "--- a/f.php\n+++ b/f.php\n@@ -1,7 +1,7 @@\n ctx1\n ctx2\n ctx3\n-old\n+new\n ctx4\n ctx5\n ctx6\n";

        $rows = PermissionText::diffRows($preview, 60, false, 1);
        self::assertSame(['… 6 more diff lines — press `v` for the full view …', '-old', '+new', '… 3 more diff lines'], $rows, 'the floor: the change, and a row per hidden run, even past the budget');

        // Nearest context first; at equal distance the line above wins, and
        // a line that would open a new hidden run must pay for its marker.
        $rows = PermissionText::diffRows($preview, 60, false, 8);
        self::assertSame(['… 4 more diff lines — press `v` for the full view …', ' ctx2', ' ctx3', '-old', '+new', ' ctx4', ' ctx5', ' ctx6'], $rows);

        self::assertCount(11, PermissionText::diffRows($preview, 60, false, 11), 'a diff that fits is shown whole');
        self::assertCount(11, PermissionText::diffRows($preview, 60, true, 1), 'the full view is never cut');
    }

    public function testTheBoxWidensToTheDiff(): void
    {
        self::assertSame(64 + 6, $this->boxWidth($this->editing(1, 80, 40)), 'at 80 columns the pane share caps it at 64 cells');
        self::assertGreaterThan(100, $this->boxWidth($this->editing(1, 160, 40)), 'a 160-column pane gives a long diff its room');
    }

    public function testTheDumpGivesWayToAHeaderAndVBringsItBack(): void
    {
        $chat = $this->editing(1, 120, 40);
        $collapsed = self::unwrapped($this->box($chat));
        self::assertStringContainsString('Edit big.php', $collapsed);
        self::assertStringNotContainsString('old_string', $collapsed, 'the diff shows old_string/new_string once, not twice');

        [$full] = $chat->update(new KeyMsg(KeyType::Char, 'v'));
        $expanded = self::unwrapped($this->box($full));
        self::assertStringContainsString('old_string', $expanded, '`v` brings every argument back');
        self::assertStringContainsString('new_string', $expanded);
        self::assertNotNull($full->pendingPermission(), '`v` answers nothing');
    }

    public function testTheElisionRowCarriesOneEllipsisAndVLiftsTheCap(): void
    {
        $chat = $this->editing(30, 120, 60);
        $rows = array_values(array_filter(
            explode("\n", Ansi::strip($this->box($chat))),
            static fn (string $row): bool => str_contains($row, 'more diff lines'),
        ));
        self::assertNotSame([], $rows);
        self::assertCount(1, array_filter($rows, static fn (string $row): bool => str_contains($row, '`v`')), 'one cut names the key; the others only count');
        foreach ($rows as $row) {
            $row = (string) preg_replace('/^[\s│]+|[\s│]+$/u', '', $row);
            self::assertStringStartsWith('… ', $row, 'one ellipsis leads the row');
            self::assertStringStartsNotWith('… …', $row, 'not two');
        }

        [$full] = $chat->update(new KeyMsg(KeyType::Char, 'v'));
        $text = self::unwrapped($this->box($full));
        self::assertStringNotContainsString('more diff lines', $text);
        self::assertStringContainsString('↑/↓ or PgUp/PgDn to scroll', $text, 'the full view scrolls instead of being cut');
        foreach (range(1, 40) as $_) {
            [$full] = $full->update(new KeyMsg(KeyType::PageDown));
        }
        self::assertStringContainsString('$renamed29', self::unwrapped($this->box($full)), 'the last changed line is reachable');
    }

    public function testTheBandBesideTheBoxIsBlank(): void
    {
        $chat = $this->editing(1, 160, 40, str_repeat('transcript words beside the box ', 60));
        $frame = explode("\n", Ansi::strip(Renderer::render($chat)));

        $covered = 0;
        foreach ($frame as $row) {
            $left = mb_strpos($row, '│');
            if ($left === false || !str_contains($row, '│  ')) {
                continue;
            }
            ++$covered;
            $right = mb_strrpos($row, '│');
            self::assertSame('', trim(mb_substr($row, 0, $left)), 'nothing left of the box: ' . $row);
            self::assertSame('', trim(mb_substr($row, (int) $right + 1)), 'nothing right of the box: ' . $row);
        }
        self::assertGreaterThan(5, $covered, 'fixture: the box spans rows of the frame');
        self::assertStringContainsString('transcript words beside the box', implode("\n", $frame), 'the rows above keep the transcript');
    }

    public function testTheComposerShrinksToAStubWhileThePromptIsUp(): void
    {
        // A parked draft and a prompt that owns the keys: the composer is a
        // caret-only stub, not a live box advertising text it cannot edit.
        $ask = PendingAsk::fromFrame(
            PendingAsk::describe(new EngineToolCall('call_s', 'Bash', ['command' => 'make']), HookResult::ask('allow?')->withAskedBy(['x']), 'default'),
            static function (): void {
            },
        );
        self::assertNotNull($ask);
        $inbox = new \ArrayObject();
        $chat = (new Chat(
            history: [Message::user('go')],
            backend: new EchoBackend(),
            inFlight: true,
            generation: 1,
            liveToolEvents: $inbox,
            inputBuf: 'finish the refactor',
        ))->withSize(80, 40);
        $inbox[] = [1, new PermissionAsked($ask)];
        [$chat] = $chat->update(new ToolEventPumpMsg());
        self::assertNotNull($chat->pendingPermission(), 'fixture: the modal is up');

        $lines = array_map(
            static fn (string $row): string => rtrim($row),
            explode("\n", Ansi::strip(Renderer::render($chat))),
        );
        self::assertContains('┌─────┐', $lines, 'the parked composer keeps only its tiny frame');
        self::assertContains('│ > █ │', $lines, 'the stub holds nothing but the caret');
        self::assertStringNotContainsString('finish the refactor', implode("\n", $lines), 'the parked draft is not painted while it cannot be edited');

        [$answered] = $chat->update(new KeyMsg(KeyType::Char, 'n'));
        self::assertNull($answered->pendingPermission(), 'fixture: the answer landed');
        self::assertStringContainsString(
            'finish the refactor',
            Ansi::strip(Renderer::render($answered)),
            'the draft rides through the prompt and returns to a full composer',
        );
    }

    public function testTheBoxInteriorCarriesTheThemeFill(): void
    {
        $raw = $this->box($this->editing(1, 80, 40));
        self::assertStringContainsString('Edit big.php', Ansi::strip($raw), 'the fill is chrome; the text survives stripping');

        // Every cell between the borders, on every interior row (labels,
        // keys and options included, not only the blank padding rows), is
        // painted on a background: a styled label's reset must not punch a
        // hole from its end to the right border.
        $rows = explode("\n", $raw);
        $interior = \array_slice($rows, 1, -1);
        self::assertGreaterThan(10, \count($interior), 'fixture: the box has a body');
        foreach ($interior as $at => $row) {
            $unfilled = self::unfilledInteriorCells($row);
            self::assertSame([], $unfilled, 'interior row ' . ($at + 1) . ' has cells on the terminal background: ' . Ansi::strip($row));
        }
    }

    public function testTheFillIsReopenedAfterEveryResetAndOnlyThere(): void
    {
        $open = "\e[48;5;236m";
        self::assertSame(
            "\e[1mkey\e[0m{$open} label\e[49m{$open} tail\e[m{$open}",
            SgrFill::reassert("\e[1mkey\e[0m label\e[49m tail\e[m", $open),
        );
        self::assertSame("\e[38;5;0mblack\e[38;2;0;0;0mtoo", SgrFill::reassert("\e[38;5;0mblack\e[38;2;0;0;0mtoo", $open), 'a color argument of 0 is not a reset');
        self::assertSame("a\e[0mb", SgrFill::reassert("a\e[0mb", ''), 'a profile with no color paints no fill');
    }

    public function testTheBlankedRowsAreTheOnesVeilCentersTheBoxOn(): void
    {
        // Five rows (the trailing newline is not a row) under a two-row box:
        // Veil centers it on rows 1 and 2, so exactly those go blank, at the
        // width the backdrop is measured to.
        self::assertSame(
            "row0\n      \n      \nrow3\nrow4\n",
            ModalBackdrop::blankBand("row0\nrow1\nrow2\nrow3\nrow4\n", "box\nbox\n", 6),
        );
        self::assertSame("  \n  ", ModalBackdrop::blankBand("ab\ncd", "taller\nthan\nthe\nframe", 2), 'a box taller than the frame blanks every row, and stays in bounds');
    }

    // ---- harness ----------------------------------------------------------

    /**
     * The visible cells between a box row's first and last `│` that are
     * painted with no background set, as their 0-based positions.
     *
     * @return list<int>
     */
    private static function unfilledInteriorCells(string $row): array
    {
        $background = false;
        $inside = false;
        $cell = 0;
        $unfilled = [];
        $last = mb_strrpos(Ansi::strip($row), '│');
        $offset = 0;
        $length = \strlen($row);
        while ($offset < $length) {
            if (preg_match('/\G\e\[([0-9;]*)m/', $row, $m, 0, $offset) === 1) {
                $parts = $m[1] === '' ? ['0'] : explode(';', $m[1]);
                for ($i = 0, $n = \count($parts); $i < $n; $i++) {
                    $p = (int) $parts[$i];
                    if ($p === 0 || $p === 49) {
                        $background = false;
                    } elseif ($p === 48 || ($p >= 40 && $p <= 47) || ($p >= 100 && $p <= 107)) {
                        $background = true;
                    }
                    if (($p === 38 || $p === 48) && isset($parts[$i + 1])) {
                        $i += $parts[$i + 1] === '5' ? 2 : 4;
                    }
                }
                $offset += \strlen($m[0]);
                continue;
            }
            preg_match('/\G./us', $row, $m, 0, $offset);
            $offset += \strlen($m[0]);
            if ($m[0] === '│') {
                if ($inside && $cell === $last) {
                    break;
                }
                $inside = true;
            } elseif ($inside && !$background) {
                $unfilled[] = $cell;
            }
            ++$cell;
        }

        return $unfilled;
    }

    private function editing(int $lines, int $cols, int $rows, string $transcript = '', int $from = 0): Chat
    {
        $old = '';
        $new = '';
        for ($i = $from; $i < $from + $lines; $i++) {
            $old .= "    \$value{$i} = compute(\$input, {$i}); " . self::TRAILING_COMMENT . " {$i}\n";
            $new .= "    \$renamed{$i} = compute(\$input, {$i}); " . self::TRAILING_COMMENT . " {$i}\n";
        }
        $ask = PendingAsk::fromFrame(
            PendingAsk::describe(new EngineToolCall('call_e', 'Edit', [
                'file_path' => 'big.php',
                'old_string' => $old,
                'new_string' => $new,
                'description' => 'Rename the values',
            ]), HookResult::ask("protect-files: this file is protected.\nAllow the edit?")->withAskedBy(['protect-files']), 'default'),
            static function (): void {
            },
        );
        self::assertNotNull($ask);
        $inbox = new \ArrayObject();
        $history = [Message::user('go')];
        if ($transcript !== '') {
            $history[] = Message::assistant($transcript);
        }
        $chat = (new Chat(
            history: $history,
            backend: new EchoBackend(),
            inFlight: true,
            generation: 1,
            liveToolEvents: $inbox,
            projectRoot: $this->root,
        ))->withSize($cols, $rows);
        $inbox[] = [1, new PermissionAsked($ask)];
        [$chat] = $chat->update(new ToolEventPumpMsg());
        self::assertNotNull($chat->pendingPermission(), 'fixture: the modal must be up');

        return $chat;
    }

    private function box(Chat $chat): string
    {
        return PermissionModal::render($chat, $chat->theme());
    }

    private function boxWidth(Chat $chat): int
    {
        return Width::of(explode("\n", Ansi::strip($this->box($chat)))[0]);
    }

    /**
     * The box's text with its border and padding gone and each wrapped diff
     * row joined back onto the row it continues.
     */
    private static function unwrapped(string $box): string
    {
        $out = '';
        foreach (explode("\n", Ansi::strip($box)) as $row) {
            $row = (string) preg_replace('/^[\s│╭╮╰╯─]+|[\s│╭╮╰╯─]+$/u', '', $row);
            $out .= str_starts_with($row, PermissionText::DIFF_CONTINUATION)
                ? substr($row, \strlen(PermissionText::DIFF_CONTINUATION))
                : "\n" . $row;
        }

        return $out;
    }
}
