<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\PermissionModal;

use SugarCraft\Code\Lang;
use SugarCraft\Code\Theme;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Style\Style;

/**
 * Fits the permission modal's rows into its row budget (owner ruling OD-4:
 * the box is at most `rows - 2` tall).
 *
 * A modal is three bands: a pinned TOP (the title row), a BODY (what is being
 * asked about: the command, the diff, the question) and a pinned BOTTOM (the
 * answers). The bottom is what the user needs to answer, so it is never cut
 * while it fits; the body gives way, in two steps:
 *
 *   1. {@see shrink()} (collapsed modal only): sections give rows back in
 *      their priority order — the agent's note first, the middle of the
 *      argument dump and the diff's context next (never its changed lines),
 *      the hook's message last — each behind a row counting what went;
 *   2. {@see compose()}: whatever still does not fit becomes a scroll window
 *      over the body, with one row saying which lines are showing and which
 *      keys move it. Nothing is unreachable: `v` lifts every cap and the
 *      window scrolls through all of it.
 *
 * When even the answers alone overrun the budget (a wide answer list on a
 * tiny terminal) they join the scrolled body instead of being sliced: the
 * answers wait at the end of the scroll, reachable with the scroll keys, and
 * no row is ever unreachable. Every shape returns at most the budget's rows;
 * array_slice() and integer arithmetic only, so nothing here can throw onto
 * the view() path, which Program.php calls without a try/catch.
 *
 * Mirrors no upstream file: charmbracelet has no permission prompt.
 */
final class PermissionModalFrame
{
    /** The fewest rows a middle-elided section keeps: head, marker, tail. */
    private const MIDDLE_MIN_ROWS = 3;

    /** The fewest rows a tail-cut section keeps: its first row and the marker. */
    private const TAIL_MIN_ROWS = 2;

    /**
     * $sections given back rows, in ascending {@see BodySection::$order},
     * until they fit $room rows (spacers included). Returned unchanged when
     * they already fit; sections that cannot shrink further stay at their
     * floor and the rest is {@see compose()}'s window to deal with.
     *
     * @param list<BodySection> $sections
     *
     * @return list<BodySection>
     */
    public static function shrink(array $sections, int $room, Theme $theme, int $inner): array
    {
        $excess = self::height($sections) - $room;
        if ($excess <= 0) {
            return $sections;
        }

        $byOrder = array_keys($sections);
        usort($byOrder, static fn (int $a, int $b): int => $sections[$a]->order <=> $sections[$b]->order ?: $a <=> $b);

        foreach ($byOrder as $index) {
            if ($excess <= 0) {
                break;
            }
            $section = $sections[$index];
            $rows = $section->rows;
            $count = \count($rows);
            if ($count === 0) {
                continue;
            }

            switch ($section->shrink) {
                case SectionShrink::Drop:
                    $sections[$index] = $section->withRows([]);
                    break;
                case SectionShrink::Middle:
                    if ($section->refit !== null) {
                        // The section picks what it gives back itself (the
                        // diff keeps its changed lines) and holds its own
                        // floor; what it cannot give, the window scrolls.
                        $refitted = ($section->refit)(max(1, $count - $excess));
                        if (\count($refitted) < $count) {
                            $sections[$index] = $section->withRows($refitted);
                        }
                        break;
                    }
                    $target = max(self::MIDDLE_MIN_ROWS, $count - $excess);
                    if ($target < $count) {
                        $keep = $target - 1;
                        $tail = max(1, intdiv($keep, 3));
                        // A tail that would open on the wrapped end of a long
                        // line grows back to that line's first row, so the
                        // line it ends shows whole rather than not at all.
                        while ($tail < $keep - 1 && str_starts_with(Ansi::strip($rows[$count - $tail]), PermissionText::DIFF_CONTINUATION)) {
                            ++$tail;
                        }
                        $head = $keep - $tail;
                        $sections[$index] = $section->withRows([
                            ...\array_slice($rows, 0, $head),
                            self::marker($count - $keep, $theme, $inner),
                            ...($tail > 0 ? \array_slice($rows, -$tail) : []),
                        ]);
                    }
                    break;
                case SectionShrink::Tail:
                    $target = max(self::TAIL_MIN_ROWS, $count - $excess);
                    if ($target < $count) {
                        $sections[$index] = $section->withRows($section->refit !== null ? ($section->refit)($target) : [
                            ...\array_slice($rows, 0, $target - 1),
                            self::marker($count - $target + 1, $theme, $inner),
                        ]);
                    }
                    break;
                case SectionShrink::Keep:
                    break;
            }
            // Re-measured rather than counted down: a dropped section also
            // takes its spacer, which only exists when something sits above.
            $excess = self::height($sections) - $room;
        }

        return $sections;
    }

    /**
     * The rows $sections paint, top to bottom, with a blank row before each
     * non-empty spaced section that has something above it.
     *
     * @param list<BodySection> $sections
     *
     * @return list<string>
     */
    public static function flatten(array $sections, bool $leadingSpacer = false): array
    {
        $rows = [];
        foreach ($sections as $section) {
            if ($section->rows === []) {
                continue;
            }
            if ($section->spaced && ($rows !== [] || $leadingSpacer)) {
                $rows[] = '';
            }
            array_push($rows, ...$section->rows);
        }

        return $rows;
    }

    /**
     * Lay $top, $body and $bottom into $budget rows, scrolling the body by
     * $scroll rows when it does not fit (see the class docblock).
     *
     * @param list<string> $top
     * @param list<string> $body
     * @param list<string> $bottom
     */
    public static function compose(array $top, array $body, array $bottom, int $budget, int $scroll, Theme $theme, int $inner, bool $padded = true): PermissionModalView
    {
        $budget = max(1, $budget);
        $all = [...$top, ...$body, ...$bottom];
        if (\count($all) <= $budget) {
            return new PermissionModalView($all, inner: $inner, padded: $padded);
        }

        $room = $budget - \count($bottom);
        if ($room <= 0) {
            // Even the answers cannot be pinned without eating the window:
            // nothing is dropped. The whole frame joins the scroll and the
            // answers wait at its end, reachable with the scroll keys.
            return self::compose([], [...$top, ...$body, ...$bottom], [], $budget, $scroll, $theme, $inner, $padded);
        }

        // The title is worth keeping over a one-row window; with no room for
        // a window beside it, the window wins. Silently dropping rows is
        // never the answer: a pinned bottom that eats the whole window sends
        // the entire frame into the scroll, and the degenerate one-row budget
        // cycles its rows through the arrows instead of hiding the tail.
        if (\count($top) + 2 > $room) {
            if ($room < 2) {
                if ($bottom !== []) {
                    return self::compose([], [...$top, ...$body, ...$bottom], [], $budget, $scroll, $theme, $inner, $padded);
                }
                $stream = [...$top, ...$body];
                $maxScroll = \count($stream) - 1;
                $from = max(0, min($scroll, $maxScroll));

                return new PermissionModalView(\array_slice($stream, $from, 1), $maxScroll, 1, $inner, $padded);
            }
            $body = [...$top, ...$body];
            $top = [];
        }

        $window = $room - \count($top) - 1;
        $maxScroll = max(0, \count($body) - $window);
        $from = max(0, min($scroll, $maxScroll));
        $shown = \array_slice($body, $from, $window);

        $range = ['from' => $from + 1, 'to' => $from + \count($shown), 'total' => \count($body)];
        $hint = Style::new()->foreground($theme->systemLabel)->faint()->render(PermissionText::firstThatFits(
            $inner,
            Lang::t('tui.permission.scroll_hint', $range),
            Lang::t('tui.permission.scroll_hint_short', $range),
        ));

        return new PermissionModalView([...$top, ...$shown, $hint, ...$bottom], $maxScroll, max(1, $window - 1), $inner, $padded);
    }

    /**
     * Total rows $sections paint, spacers included.
     *
     * @param list<BodySection> $sections
     */
    public static function height(array $sections): int
    {
        return \count(self::flatten($sections));
    }

    private static function marker(int $hidden, Theme $theme, int $inner): string
    {
        return Style::new()->foreground($theme->systemLabel)->faint()->render(PermissionText::moreLines($hidden, $inner));
    }
}
