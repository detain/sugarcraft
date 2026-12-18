<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Hover;

use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\ScreenReaderMode;
use SugarCraft\Core\Util\Width;
use SugarCraft\Core\View;
use SugarCraft\Style\Style;

/**
 * Paints the hover highlight over a finished frame.
 *
 * The highlight is a BACKGROUND, the theme's {@see Theme::hoverFill()}: the
 * row-highlight fill every foreground token is already projected to stay
 * legible on, so it reads on every palette and terminal background. Bold
 * would vanish on text that is already bold (the menu titles), and reverse
 * video is the text selection's look.
 *
 * The run keeps its own colors. The fill is asserted at the start of the
 * run and re-asserted after every SGR inside it that would drop the
 * background (a reset, or a default-background 49) or set one of its own
 * (40-47, an extended 48, the bright 100-107), so a styled tool row keeps
 * its tokens and still lights end to end — and a row that tints its own
 * background, a diff line or a selected picker row, loses that tint for
 * the duration of the hover rather than leaving an unlit gap. Where the
 * profile paints no color at all, the run is underlined instead; in
 * screen-reader mode nothing is painted, since a speech reader announces
 * no highlight and the extra escapes are noise to it.
 *
 * A one-line zone that is a bordered box line (a tool card row carries its
 * `│` frame cells inside its zone) is inset by one cell on each side, so
 * the box's frame does not light up with its row.
 */
final class HoverOverlay
{
    /** Box verticals a bordered row starts and ends with. */
    private const FRAME_CELLS = ['│', '┃', '║', '╎', '┆', '┊', '|'];

    private function __construct()
    {
    }

    /** $view with its body highlighted; $view itself when nothing changes. */
    public static function onView(View $view, ?HoverTarget $target, Theme $theme): View
    {
        $body = self::apply($view->body, $target, $theme);
        if ($body === $view->body) {
            return $view;
        }

        return new View(
            $body,
            cursor: $view->cursor,
            windowTitle: $view->windowTitle,
            progressBar: $view->progressBar,
            foregroundColor: $view->foregroundColor,
            backgroundColor: $view->backgroundColor,
            mouseMode: $view->mouseMode,
            reportFocus: $view->reportFocus,
            bracketedPaste: $view->bracketedPaste,
            images: $view->images,
        );
    }

    /** $body with $target highlighted; $body unchanged when there is nothing to paint. */
    public static function apply(string $body, ?HoverTarget $target, Theme $theme): string
    {
        if ($target === null || ScreenReaderMode::enabled()) {
            return $body;
        }

        $open = self::openSequence($theme);
        if ($open === '') {
            return $body;
        }

        $lines = explode("\n", $body);
        $x0 = $target->x0;
        $x1 = $target->x1;

        if ($target->y0 === $target->y1 && isset($lines[$target->y0 - 1])) {
            [$x0, $x1] = self::inset($lines[$target->y0 - 1], $x0, $x1);
        }

        if ($x1 < $x0) {
            return $body;
        }

        for ($y = $target->y0; $y <= $target->y1; ++$y) {
            if (!isset($lines[$y - 1])) {
                continue;
            }

            $lines[$y - 1] = self::paintRun($lines[$y - 1], $x0, $x1, $open);
        }

        return implode("\n", $lines);
    }

    /**
     * The SGR that starts the highlight under the active color profile: the
     * fill as a background, or an underline where the profile drops color,
     * or '' where it drops styling altogether.
     */
    public static function openSequence(Theme $theme): string
    {
        $probe = "\u{E000}";

        foreach ([Style::new()->background($theme->hoverFill()), Style::new()->underline()] as $style) {
            $rendered = $style->render($probe);
            $at = strpos($rendered, $probe);
            if ($at !== false && $at > 0) {
                return substr($rendered, 0, $at);
            }
        }

        return '';
    }

    /**
     * Restyle cells $x0..$x1 (1-based, inclusive) of $line, keeping the run's
     * own SGR and everything either side of it.
     */
    private static function paintRun(string $line, int $x0, int $x1, string $open): string
    {
        $before = $x0 - 1;
        $cells = $x1 - $x0 + 1;
        $lineWidth = Width::string($line);
        if ($before >= $lineWidth) {
            return $line;
        }

        $head = Width::truncateAnsi($line, $before);
        $pad = str_repeat(' ', max(0, $before - Width::string($head)));
        // A wide glyph straddling the left edge is dropped whole by both
        // truncateAnsi() and dropAnsi(); its covered half paints blank and
        // comes off the run budget, so the run and the tail stay aligned
        // (the same rule TextSelection::highlight() applies).
        $rest = Width::dropAnsi($line, $before);
        $lead = min($cells, max(0, $lineWidth - $before - Width::string($rest)));
        $run = str_repeat(' ', $lead) . Width::takeAnsi($rest, $cells - $lead);

        $run = preg_replace_callback(
            '/\e\[([0-9;]*)m/',
            static fn (array $m): string => $m[0]
                . (self::dropsBackground($m[1]) || self::setsBackground($m[1]) ? $open : ''),
            $run,
        ) ?? $run;

        $tail = Width::dropAnsi($line, $before + $cells);

        return $head . "\e[0m" . $pad . $open . $run . "\e[0m" . $tail;
    }

    /** Whether an SGR parameter list paints its own background (40-47, 48 extended, 100-107). */
    private static function setsBackground(string $params): bool
    {
        $parts = explode(';', $params);
        $count = count($parts);
        for ($i = 0; $i < $count; ++$i) {
            $p = $parts[$i] === '' ? 0 : (int) $parts[$i];
            if ($p === 48 || ($p >= 40 && $p <= 47) || ($p >= 100 && $p <= 107)) {
                return true;
            }

            // Skip the color arguments of 38 so a "5;0" or "2;0;0;0" can
            // never be read as a background of its own.
            if ($p === 38 && isset($parts[$i + 1])) {
                $i += $parts[$i + 1] === '5' ? 2 : 4;
            }
        }

        return false;
    }

    /** Whether an SGR parameter list resets the background (0, empty, or 49). */
    private static function dropsBackground(string $params): bool
    {
        if ($params === '') {
            return true;
        }

        $parts = explode(';', $params);
        $count = count($parts);
        for ($i = 0; $i < $count; ++$i) {
            $p = $parts[$i] === '' ? 0 : (int) $parts[$i];
            if ($p === 0 || $p === 49) {
                return true;
            }

            // Skip the color arguments of 38/48 so a "5;0" or "2;0;0;0" is
            // never read as a reset.
            if (($p === 38 || $p === 48) && isset($parts[$i + 1])) {
                $i += $parts[$i + 1] === '5' ? 2 : 4;
            }
        }

        return false;
    }

    /**
     * $x0..$x1 pulled in by one cell each side when the line's cells there
     * are a box frame's verticals.
     *
     * @return array{0: int, 1: int}
     */
    private static function inset(string $line, int $x0, int $x1): array
    {
        if ($x1 - $x0 < 2) {
            return [$x0, $x1];
        }

        $first = self::cellAt($line, $x0);
        $last = self::cellAt($line, $x1);

        if (\in_array($first, self::FRAME_CELLS, true) && \in_array($last, self::FRAME_CELLS, true)) {
            return [$x0 + 1, $x1 - 1];
        }

        return [$x0, $x1];
    }

    /** The plain grapheme at 1-based cell $x, or '' past the end. */
    private static function cellAt(string $line, int $x): string
    {
        $from = Width::dropAnsi($line, $x - 1);
        $plain = preg_replace('/\e\[[0-9;]*m/', '', Width::takeAnsi($from, 1)) ?? '';

        return $plain;
    }
}
