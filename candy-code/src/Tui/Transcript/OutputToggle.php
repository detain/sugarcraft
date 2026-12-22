<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Transcript;

use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Renderer;

/**
 * What `Ctrl+O` opens or closes in the transcript, and where the view stands
 * afterwards.
 *
 * At the bottom the key means the newest call. Scrolled back it means a row
 * the reader can see: the last expandable one in the view, since the newest
 * is somewhere below, where opening it changes nothing on screen. An open
 * Agent View is always read that way: the newest call is the chat's, and the
 * chat is not on screen.
 *
 * Which rows are in view is read off the last painted frame, as a click is:
 * the key press arrives between frames, and it answers what the reader saw.
 *
 * @phpstan-type ToolRow array{key: string, head: int, row: int, end: int}
 * @phpstan-type Painted array{layout: TranscriptLayout, top: int, rows: int, cols: int, height: int}
 */
final class OutputToggle
{
    private function __construct()
    {
    }

    /** $chat after one `Ctrl+O`; the same object when there is nothing to toggle. */
    public static function press(Chat $chat): Chat
    {
        $view = Renderer::paintsViewOver($chat);
        $painted = $view || $chat->scrollOffset() > 0 ? Renderer::paintedTranscript() : null;
        if ($painted === null) {
            // The newest output of an open Agent View is not the chat's.
            return $view ? $chat : self::toggle($chat, self::newestIds($chat));
        }

        $key = self::rowsInView($chat, $painted)->current()['key'] ?? null;

        return $key === null ? $chat : self::hold($chat, $chat->toggleToolOutput($key), $key);
    }

    /**
     * Whether the reader can see a row of $keys, which is what lets a settled
     * row cursor speak for the key. Always so at the bottom, where the key
     * may walk to rows above the view, and before the first paint.
     *
     * @param list<string> $keys
     */
    public static function reaches(Chat $chat, array $keys): bool
    {
        $painted = $chat->scrollOffset() > 0 ? Renderer::paintedTranscript() : null;
        if ($painted === null) {
            return true;
        }
        foreach (self::rowsInView($chat, $painted) as $row) {
            if (\in_array($row['key'], $keys, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * $after, which is $before with the row $key opened or closed, scrolled
     * so that the reader keeps their place: the row stays where it is on
     * screen while its body grows or shrinks below it. A body closed from its
     * middle brings the row itself to the top of the view, and a row above
     * the view changes nothing in it. At the bottom the view stays there.
     *
     * One key can name several rows: the same thought twice, results whose
     * provider gave no id. They open together, so the ones above the view
     * push it as well, and what is held is the one the reader sees.
     *
     * The scroll offset counts from the newest line, so all of that takes the
     * height the change makes, which is measured by laying $after out at the
     * size of the painted frame: under the shell $after itself is as large as
     * the terminal, and its prose wraps elsewhere.
     */
    public static function hold(Chat $before, Chat $after, string $key): Chat
    {
        // A view still on its way up stops where the reader pressed the key.
        $offset = Renderer::shownScrollOffset($before);
        $painted = $offset > 0 && $after !== $before ? Renderer::paintedTranscript() : null;
        $row = $painted === null ? null : self::anchorRow($before, $painted, $key);
        if ($painted === null || $row === null) {
            return $after;
        }

        $top = $painted['top'];
        // Read before the layout is painted over.
        $rows = $painted['layout']->bodyRows;
        $nth = \count(array_keys(\array_slice($painted['layout']->headKeys, 0, $row['head']), $key, true));
        $grown = Renderer::transcriptRowsOf($after, $painted['cols'], $painted['height']) - $rows;
        $painted['layout'] = Renderer::paintedTranscript()['layout'] ?? $painted['layout'];
        $moved = self::nthRow($after, $painted, $key, $nth);
        $pushed = $moved === null ? 0 : $moved['row'] - $row['row'];
        $newTop = ($grown < 0 ? min($top, $row['row']) : $top) + $pushed;
        $wanted = $offset + $grown + $top - $newTop;
        $frame = Renderer::publishedFrame();
        // What stands around the transcript keeps its height, so the furthest
        // the view can scroll moves by what the transcript grew.
        $ceiling = max(0, $frame->maxScrollOffset() + $grown);
        $offset = min(max(0, $wanted), $ceiling);
        // A second press can arrive before the next paint: it asks this frame.
        $frame->noteMaxScrollOffset($ceiling, $frame->maxScrollOffsetGuessed());
        $frame->forgetScrolledShort();
        $frame->noteTranscriptView($newTop + $wanted - $offset, $painted['rows'], $painted['cols'], $painted['height']);

        return $after->withScrollOffset($offset);
    }

    /**
     * What the key means at the bottom: every call of the newest tool-result
     * message and the newest thought, as one unit, so parallel calls and the
     * thought beside them open together. When that message is folded into a
     * collapsed activity group, the group is the unit instead
     * ({@see ActivityRuns::ctrlOTargets()}).
     *
     * @return list<string>
     */
    private static function newestIds(Chat $chat): array
    {
        $group = ActivityRuns::ctrlOTargets($chat);
        if ($group !== null) {
            return $group;
        }

        $ids = [];
        foreach (array_reverse($chat->history) as $msg) {
            if ($msg->toolResults !== []) {
                foreach ($msg->toolResults as $result) {
                    $ids[] = $result->id ?? $result->name;
                }

                break;
            }
        }
        $thought = $chat->latestThoughtKey();

        return $thought === null ? $ids : [...$ids, $thought];
    }

    /**
     * $ids all opened or all closed, by the first one's state, so a
     * half-open unit converges instead of inverting.
     *
     * @param list<string> $ids
     */
    private static function toggle(Chat $chat, array $ids): Chat
    {
        $open = $ids !== [] && !$chat->isToolOutputExpanded($ids[0]);
        foreach ($ids as $id) {
            if ($chat->isToolOutputExpanded($id) !== $open) {
                $chat = $chat->toggleToolOutput($id);
            }
        }

        return $chat;
    }

    /**
     * The expandable rows with any of their lines in the view, the last one first.
     *
     * @param Painted $painted
     *
     * @return \Generator<int, ToolRow>
     */
    private static function rowsInView(Chat $chat, array $painted): \Generator
    {
        ['layout' => $layout, 'top' => $top, 'rows' => $rows] = $painted;
        $end = array_sum($layout->pieceLines);
        for ($block = $layout->count() - 1; $block >= 0 && $end > $top; $block--) {
            $start = $end - $layout->pieceLines[2 * $block];
            if ($start < $top + $rows) {
                foreach (array_reverse(self::blockRows($chat, $painted, $block, $start)) as $row) {
                    if ($row['row'] < $top + $rows && $row['end'] > $top) {
                        yield $row;
                    }
                }
            }
            // The blank row between two blocks is a piece of its own.
            $end = $start - ($layout->pieceLines[2 * $block - 1] ?? 0);
        }
    }

    /**
     * The row named $key the reader's place hangs on: the last one in view,
     * which is also the one the key opens, else the first below it. Null when
     * all of them are above the view, or none was painted.
     *
     * @param Painted $painted
     *
     * @return ToolRow|null
     */
    private static function anchorRow(Chat $chat, array $painted, string $key): ?array
    {
        foreach (self::rowsInView($chat, $painted) as $row) {
            if ($row['key'] === $key) {
                return $row;
            }
        }

        $bottom = $painted['top'] + $painted['rows'];
        foreach (self::rowsNamed($chat, $painted, $key, $bottom) as $row) {
            if ($row['row'] >= $bottom) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param Painted $painted
     *
     * @return ToolRow|null the row that is the $nth one named $key, from 0
     */
    private static function nthRow(Chat $chat, array $painted, string $key, int $nth): ?array
    {
        $head = array_keys($painted['layout']->headKeys, $key, true)[$nth] ?? null;
        if ($head !== null) {
            foreach (self::rowsNamed($chat, $painted, $key, 0, $head) as $row) {
                if ($row['head'] === $head) {
                    return $row;
                }
            }
        }

        return null;
    }

    /**
     * The rows named $key in the blocks that reach past body row $from and
     * hold head $head or a later one, top to bottom.
     *
     * @param Painted $painted
     *
     * @return \Generator<int, ToolRow>
     */
    private static function rowsNamed(Chat $chat, array $painted, string $key, int $from, int $head = 0): \Generator
    {
        $layout = $painted['layout'];
        $start = 0;
        for ($block = 0; $block < $layout->count(); $block++) {
            $end = $start + $layout->pieceLines[2 * $block];
            [$first, $next] = [$layout->headMarks[$block], $layout->headMarks[$block + 1]];
            if ($end > $from && $next > $head
                && \in_array($key, \array_slice($layout->headKeys, $first, $next - $first), true)) {
                foreach (self::blockRows($chat, $painted, $block, $start) as $row) {
                    if ($row['key'] === $key) {
                        yield $row;
                    }
                }
            }
            // The blank row between two blocks is a piece of its own.
            $start = $end + ($layout->pieceLines[2 * $block + 1] ?? 0);
        }
    }

    /**
     * The expandable rows of one block that starts at body row $start, each
     * with the body row after its last line.
     *
     * @param Painted $painted
     *
     * @return list<ToolRow>
     */
    private static function blockRows(Chat $chat, array $painted, int $block, int $start): array
    {
        $layout = $painted['layout'];
        $first = $layout->headMarks[$block];
        $count = $layout->headMarks[$block + 1] - $first;
        if ($count < 1) {
            return [];
        }

        $lines = explode("\n", $layout->pieces[2 * $block]);
        $rows = [];
        $line = 0;
        for ($i = 0; $i < $count; $i++) {
            $head = $layout->heads[$first + $i];
            while ($line < \count($lines) && !str_contains($lines[$line], $head)) {
                $line++;
            }
            if ($line === \count($lines)) {
                break;
            }
            if ($rows !== []) {
                $rows[\count($rows) - 1]['end'] = $start + $line;
            }
            $rows[] = ['key' => $layout->headKeys[$first + $i], 'head' => $first + $i, 'row' => $start + $line, 'end' => $start + \count($lines)];
            $line++;
        }

        // Below a reply's thought comes the reply, which is not its body.
        $msg = $layout->history[$layout->keys[$block]] ?? null;
        if ($rows !== [] && $msg instanceof Message && trim((string) $msg->reasoning) !== ''
            && $rows[0]['key'] === Renderer::messageThoughtKey($msg)) {
            $height = $chat->isToolOutputExpanded($rows[0]['key']) ? Renderer::thoughtRowCount((string) $msg->reasoning, $painted['cols']) : 1;
            $rows[0]['end'] = min($rows[0]['end'], $rows[0]['row'] + $height);
        }

        return $rows;
    }
}
