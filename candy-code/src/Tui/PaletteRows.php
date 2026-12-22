<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

use SugarCraft\Code\Lang;
use SugarCraft\Code\Palette\PaletteEntryKind;
use SugarCraft\Code\Palette\PaletteHit;
use SugarCraft\Code\Theme;
use SugarCraft\Core\Util\Width;
use SugarCraft\Fuzzy\Highlighter;
use SugarCraft\Fuzzy\MatchResult;
use SugarCraft\Style\Style;

/**
 * The rows of the Ctrl+P box: which of them fit, and how each is laid out.
 *
 *     ▸ Undo last turn                    /undo
 *       Switch session                /sessions  Ctrl+R
 *
 * The label is on the left; the command's `/name` and its key are on the
 * right, so browsing the list also teaches the faster way. In a box too narrow
 * for all three the key goes first, then the name, unless the name is where
 * the query matched: then it explains why the row is there and stays.
 *
 * Mirrors no upstream file: charmbracelet's list has one text column.
 */
final class PaletteRows
{
    /** Cells of the "▸ " marker before every label. */
    private const MARKER = 2;

    /** Cells between two columns. */
    private const GAP = 2;

    /** Cells of label kept before the right-hand columns give way. */
    private const MIN_LABEL = 12;

    /** Rows below which the "N more" row would cost more than it tells. */
    private const MIN_FOR_MORE = 5;

    /**
     * @param array<int, PaletteHit> $hits the visible slice, by index in the whole list
     */
    private function __construct(
        private readonly array $hits,
        private readonly int $total,
        private readonly bool $grouped,
        private readonly bool $counted,
    ) {
    }

    /**
     * The slice of $hits that fits $budget lines and holds $selected.
     *
     * Derived from the selection on every paint, never stored, so the row the
     * arrows, a click and Enter name is always on screen. A heading spends a
     * line, and so does the row that counts what is hidden.
     *
     * @param list<PaletteHit> $hits
     */
    public static function window(array $hits, int $selected, bool $grouped, int $budget): self
    {
        [$start, $end] = self::slice($hits, $selected, $grouped, $budget);
        $counted = $end - $start < \count($hits) && $budget >= self::MIN_FOR_MORE;
        if ($counted) {
            [$start, $end] = self::slice($hits, $selected, $grouped, $budget - 1);
        }

        return new self(\array_slice($hits, $start, $end - $start, true), \count($hits), $grouped, $counted);
    }

    /** Cells the widest line would like, unclipped. */
    public function natural(): int
    {
        $chords = $this->chordWidth();
        $natural = 0;
        foreach ($this->hits as $hit) {
            $aside = self::aside($hit);
            $tail = ($aside === null ? 0 : self::GAP + Width::of($aside->haystack))
                + ($chords === 0 ? 0 : self::GAP + $chords);
            $natural = max($natural, self::MARKER + Width::of($hit->label->haystack) + $tail);
        }

        return $natural;
    }

    /**
     * @return array{lines: list<string>, rows: array<int, string>} every line, and the ones that are rows by list index
     */
    public function paint(int $selected, int $inner, Theme $theme): array
    {
        $lines = [];
        $rows = [];
        $heading = null;
        $chords = $this->chordWidth();
        foreach ($this->hits as $index => $hit) {
            $category = $this->grouped ? self::category($hit) : null;
            if ($category !== null && $category !== $heading) {
                $lines[] = Style::new()->foreground($theme->systemLabel)->faint()->render(self::cut($category, $inner));
                $heading = $category;
            }

            $lines[] = $rows[$index] = ScreenReaderMode::enabled()
                ? $this->spoken($hit, $index, $index === $selected, $inner, $theme)
                : self::columns($hit, $index === $selected, $inner, $chords, $theme);
        }

        if ($this->counted) {
            $above = (int) array_key_first($this->hits);
            $below = $this->total - 1 - (int) array_key_last($this->hits);
            $lines[] = Style::new()->foreground($theme->shellMuted)->render(self::cut('  ' . implode(' ', array_filter([
                $above > 0 ? Lang::t('tui.history.more_above', ['count' => $above]) : '',
                $below > 0 ? Lang::t('tui.history.more_below', ['count' => $below]) : '',
            ])), $inner));
        }

        return ['lines' => $lines, 'rows' => $rows];
    }

    private static function columns(PaletteHit $hit, bool $selected, int $inner, int $chords, Theme $theme): string
    {
        $style = self::style($hit, $selected, $theme);
        $muted = Style::new()->foreground($theme->shellMuted);
        $match = Style::new()->foreground($theme->userLabel)->bold()->underline();

        $label = $hit->label;
        $room = $inner - self::MARKER;
        $wanted = min(Width::of($label->haystack), self::MIN_LABEL);
        $aside = self::aside($hit);
        $asideCells = $aside === null ? 0 : self::GAP + Width::of($aside->haystack);
        $chordCells = $chords === 0 ? 0 : self::GAP + $chords;
        $full = Width::of($label->haystack);

        // The label is what the row is; the columns beside it only help. They
        // give way to it, except a name that holds the match.
        if ($chordCells > 0 && $full + $asideCells + $chordCells > $room) {
            $chordCells = 0;
        }
        if ($aside !== null && $full + $asideCells > $room
            && ($aside->isEmpty() || $wanted + $asideCells > $room)) {
            $aside = null;
            $asideCells = 0;
        }

        $label = self::cutMatch($label, $room - $asideCells - $chordCells);
        $marker = $selected ? '▸ ' : ($hit->entry->current ? '● ' : '  ');
        $line = $style->render($marker) . self::runs($label, $style, $match);
        if ($asideCells + $chordCells === 0) {
            return $line;
        }

        $chord = $chordCells > 0 ? (string) $hit->entry->shortcut : '';
        $fill = $room - Width::of($label->haystack) - $asideCells - $chordCells;
        $line .= str_repeat(' ', max(0, $fill) + ($aside === null ? 0 : self::GAP));
        $line .= $aside === null ? '' : self::runs($aside, $muted, $match);

        return $chordCells === 0
            ? $line
            : $line . str_repeat(' ', self::GAP + $chords - Width::of($chord)) . ($chord === '' ? '' : $muted->render($chord));
    }

    /**
     * The row in screen-reader mode: one phrase with the selection and the
     * position as text, no columns to skip over.
     */
    private function spoken(PaletteHit $hit, int $index, bool $selected, int $inner, Theme $theme): string
    {
        $aside = self::aside($hit);
        $tail = ($aside === null ? '' : ' ' . $aside->haystack)
            . ($hit->entry->shortcut === null ? '' : ' ' . $hit->entry->shortcut);
        $position = ' ' . ($index + 1) . '/' . $this->total;
        $room = max(1, $inner - self::MARKER - Width::of($position));
        $label = ($hit->entry->current ? '● ' : '') . $hit->label->haystack;
        if (Width::of($label . $tail) > $room) {
            $tail = '';
        }

        return self::style($hit, $selected, $theme)->render(
            ScreenReaderMode::menuRow($index + 1, $this->total, self::cut($label, $room) . $tail, $selected),
        );
    }

    /** The column right of the label: a picker row's note, else the `/name`. */
    private static function aside(PaletteHit $hit): ?MatchResult
    {
        return $hit->entry->note === null ? $hit->name : new MatchResult('', $hit->entry->note, 0, []);
    }

    private static function style(PaletteHit $hit, bool $selected, Theme $theme): Style
    {
        return match (true) {
            $selected => Style::new()->foreground($theme->userLabel)->bold(),
            $hit->entry->muted => Style::new()->foreground($theme->shellMuted)->faint(),
            default => Style::new()->foreground($theme->systemLabel),
        };
    }

    private static function category(PaletteHit $hit): ?string
    {
        return $hit->entry->kind === PaletteEntryKind::Action ? $hit->entry->category : null;
    }

    /** Cells of the widest key among the visible rows; 0 when none has one. */
    private function chordWidth(): int
    {
        return $this->hits === [] ? 0 : max(array_map(
            static fn(PaletteHit $hit): int => Width::of((string) $hit->entry->shortcut),
            $this->hits,
        ));
    }

    /**
     * $text with its matched runs in $match. Each run is styled by itself, so
     * no run's reset can end the style of the text after it. Underlined as
     * well as recoloured: the selected row is already bold in that colour.
     */
    private static function runs(MatchResult $text, Style $style, Style $match): string
    {
        $out = '';
        foreach ((new Highlighter())->segments($text) as $segment) {
            $out .= ($segment['matched'] ? $match : $style)->render($segment['text']);
        }

        return $out;
    }

    /** $match cut to $cells; indices past the cut go with it. */
    private static function cutMatch(MatchResult $match, int $cells): MatchResult
    {
        $cut = self::cut($match->haystack, $cells);
        if ($cut === $match->haystack) {
            return $match;
        }

        $kept = mb_strlen($cut, 'UTF-8') - 1;

        return $match->withHaystack($cut)->withIndices(array_values(array_filter(
            $match->indices(),
            static fn(int $index): bool => $index < $kept,
        )));
    }

    /** $text in at most $cells cells, the cut marked. */
    private static function cut(string $text, int $cells): string
    {
        return Width::of($text) <= $cells ? $text : Width::truncate($text, max(0, $cells - 1)) . '…';
    }

    /**
     * Half-open [start, end) of $hits that fits $budget lines around $selected.
     *
     * @param list<PaletteHit> $hits
     * @return array{0: int, 1: int}
     */
    private static function slice(array $hits, int $selected, bool $grouped, int $budget): array
    {
        $n = \count($hits);
        $selected = max(0, min($selected, $n - 1));
        $fill = static function (int $start) use ($hits, $grouped, $budget, $n): int {
            $used = 0;
            $last = null;
            for ($i = $start; $i < $n; $i++) {
                $category = $grouped ? self::category($hits[$i]) : null;
                $cost = $category !== null && $category !== $last ? 2 : 1;
                $last = $category ?? $last;
                if ($used + $cost > $budget && $i > $start) {
                    return $i;
                }
                $used += $cost;
            }

            return $n;
        };

        $start = 0;
        $end = $fill(0);
        if ($selected >= $end) {
            // Anchor the cursor near the middle of the window.
            $start = max(0, $selected - intdiv(max(1, $end), 2));
            $end = $fill($start);
            while ($selected >= $end && $start < $selected) {
                $start++;
                $end = $fill($start);
            }
            // Pull back so a short tail does not leave dead space.
            while ($start > 0 && $end === $n && $fill($start - 1) === $n) {
                $start--;
            }
        }

        return [$start, $end];
    }
}
