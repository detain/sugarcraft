<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\PermissionModal;

use SugarCraft\Overlay\Position;

/**
 * Blanks the band of the backdrop a permission modal sits on: the cells left
 * and right of the box, on the rows the box spans.
 *
 * The modal is Veil-composited over the live transcript at a 50% scrim, and
 * the box draws only a thin border. On a wide pane most of each covered row
 * was dimmed transcript text right beside the box, and the scrim's mid-gray
 * is close to the modal's own faint rows, so it read as the transcript
 * bleeding through the popup (owner report 2026-12-17). Blanking the band
 * makes the box read as a solid panel, while the rows above and below keep
 * the dimmed transcript as context.
 *
 * The rows are chosen with the arithmetic {@see \SugarCraft\Overlay\Veil::composite()}
 * uses (`Position::CENTER->yOffset()` over its line count, a trailing empty
 * line dropped), the same rows {@see \SugarCraft\Code\Renderer}'s zone lift
 * empties — so the zones lifted from them are dropped rather than restored:
 * nothing is left on those rows to click.
 *
 * Mirrors no upstream file: charmbracelet has no permission prompt.
 */
final class ModalBackdrop
{
    /**
     * $backdrop with every row $overlay will cover replaced by $width spaces.
     * $width is the backdrop's widest VISIBLE row, so Veil centers the box on
     * the same canvas it would have used.
     */
    public static function blankBand(string $backdrop, string $overlay, int $width): string
    {
        $rows = explode("\n", $backdrop);
        $count = \count($rows);
        if ($count > 0 && $rows[$count - 1] === '') {
            --$count;
        }
        $height = \count(explode("\n", rtrim($overlay, "\n")));
        $top = Position::CENTER->yOffset($height, $count);
        $blank = str_repeat(' ', max(0, $width));

        for ($row = max(0, $top), $end = min($count, $top + $height); $row < $end; $row++) {
            $rows[$row] = $blank;
        }

        return implode("\n", $rows);
    }
}
