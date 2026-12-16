<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Renderer;
use SugarCraft\Vterm\Terminal;

/**
 * A diff frame that reaches the terminal only partly must never show a blank
 * hole where both the old and the new frame hold text.
 *
 * Frames leave through sugar-core's queued Writer, which sends what the pty
 * accepts and parks the rest for the loop's write watcher; DEC 2026 holds a
 * synchronized update only up to the terminal's timeout, and some terminals
 * and multiplexers never hold it. The terminal then shows whatever prefix of
 * the diff has arrived. When the renderer erased each changed row before
 * repainting it, every cut inside a row showed that row blank from the cut
 * to the right edge (the "row blanks for about a second" report, D1 in
 * prompt_kit/findings/cc-issues-2026-12-16/D-render.md). Painting first and
 * erasing only the leftover tail shows the new prefix over the old suffix.
 *
 * The renderer runs unsynchronized here: that models a terminal whose 2026
 * hold has expired, or that never had one, which is the case that matters.
 */
final class PartialFramePaintTest extends TestCase
{
    private const COLS = 40;
    private const ROWS = 8;

    /** @return iterable<string, array{0:bool}> */
    public static function renderers(): iterable
    {
        yield 'line diff' => [false];
        yield 'cell diff' => [true];
    }

    #[DataProvider('renderers')]
    public function testNoCellThatHoldsTextInBothFramesShowsBlankAtAnyCut(bool $cellDiff): void
    {
        [$frameA, $frameB] = self::frames();

        $out = fopen('php://memory', 'w+');
        self::assertNotFalse($out);
        $renderer = new Renderer($out, cellDiff: $cellDiff, synchronized: false);
        $renderer->render($frameA);
        $aEnd = ftell($out);
        $renderer->render($frameB);
        fseek($out, 0);
        $bytesA = (string) fread($out, $aEnd);
        $delta = (string) stream_get_contents($out);
        fclose($out);
        self::assertNotSame('', $delta);

        $shownA = self::screen($bytesA);
        $shownB = self::screen($bytesA . $delta);
        // The whole delta must land frame B exactly, or the check below
        // would be measuring a broken renderer rather than a partial one.
        self::assertSame(self::expectedScreen($frameB), $shownB);

        $holes = [];
        for ($cut = 0; $cut < strlen($delta); $cut++) {
            $shown = self::screen($bytesA . substr($delta, 0, $cut));
            foreach ($shown as $r => $row) {
                foreach ($row as $c => $char) {
                    if ($char === ' ' && $shownA[$r][$c] !== ' ' && $shownB[$r][$c] !== ' ') {
                        $holes[] = sprintf('cut %d: row %d col %d', $cut, $r, $c);
                        break 2;
                    }
                }
            }
        }
        self::assertSame([], array_slice($holes, 0, 5), sprintf('%d cuts showed a blank hole', count($holes)));
    }

    /**
     * Frame A and frame B differ on every row: B is A scrolled by one, the
     * way a chat transcript moves, with full-width bordered rows (the cut
     * that matters most: a full row must keep its last column), styled rows,
     * a VS16 emoji, and rows that shrink, so the erased tails are exercised.
     *
     * @return array{0:string,1:string}
     */
    private static function frames(): array
    {
        $body = [
            'tool: Bash ls -la',
            "\x1b[32mok\x1b[0m listed 12 files",
            "\u{26A0}\u{FE0F} warning: deprecated call",
            'assistant',
            "\x1b[1;34mreading src/Renderer.php\x1b[0m",
            'diff +12 -3',
            'thinking about the next step',
            'done',
            'short',
        ];
        $row = static function (string $text, bool $boxed): string {
            if (!$boxed) {
                return $text;
            }
            $inner = self::COLS - 4;
            $pad = $inner - \SugarCraft\Core\Util\Width::string($text);
            return "\u{2502} " . $text . str_repeat(' ', max(0, $pad)) . " \u{2502}";
        };
        $frame = static function (int $offset) use ($body, $row): string {
            $lines = [];
            for ($i = 0; $i < self::ROWS; $i++) {
                $text = $body[($i + $offset) % count($body)];
                // Alternate boxed (full-width) and bare (short) rows, shifted
                // with the scroll so a row changes shape between frames too.
                $lines[] = $row($text, ($i + $offset) % 3 !== 2);
            }
            return implode("\n", $lines);
        };
        return [$frame(0), $frame(1)];
    }

    /**
     * Visible characters of a fresh terminal fed `$bytes`; a blank or a wide
     * glyph's continuation reads as a space.
     *
     * @return list<list<string>>
     */
    private static function screen(string $bytes): array
    {
        $term = Terminal::new(self::COLS, self::ROWS)->feed($bytes);
        $grid = $term->grid();
        $rows = [];
        for ($r = 0; $r < self::ROWS; $r++) {
            $cells = [];
            for ($c = 0; $c < self::COLS; $c++) {
                $cell = $grid->cell($r, $c);
                $char = $cell->continuation ? $cells[$c - 1] : $cell->char;
                $cells[] = ($char === '' || $char === ' ') ? ' ' : $char;
            }
            $rows[] = $cells;
        }
        return $rows;
    }

    /**
     * What a whole frame paints onto a blank screen: the reference that the
     * full diff must reproduce.
     *
     * @return list<list<string>>
     */
    private static function expectedScreen(string $frame): array
    {
        return self::screen("\x1b[H" . str_replace("\n", "\r\n", $frame));
    }
}
