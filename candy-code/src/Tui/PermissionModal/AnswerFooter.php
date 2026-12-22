<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\PermissionModal;

use SugarCraft\Code\Theme;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;

/**
 * The answer keys as a compact footer: `keys label` segments on as few rows
 * as they fit, read linearly by a screen reader.
 *
 * The agent's own question always closes on one ({@see QuestionFormLayout});
 * a question about a call uses one where its full answer list would leave the
 * thing being approved too little room ({@see PermissionModalLayout}).
 *
 * Mirrors no upstream file: charmbracelet has no permission prompt.
 */
final class AnswerFooter
{
    /** Between a key segment and the next. */
    private const SEGMENT_SEPARATOR = ' · ';

    private function __construct()
    {
    }

    /**
     * $segments wrapped between segments. A segment too wide for a row on its
     * own gets rows of its own, its label wrapped beside its keys.
     *
     * @param list<array{0: string, 1: string}> $segments keys and label of each answer
     *
     * @return list<string>
     */
    public static function rows(array $segments, Theme $theme, int $inner): array
    {
        $keyStyle = Style::new()->foreground($theme->userLabel)->bold();
        $labelStyle = Style::new()->foreground($theme->systemLabel)->faint();
        $separator = $labelStyle->render(self::SEGMENT_SEPARATOR);

        $rows = [];
        $row = '';
        $width = 0;
        foreach ($segments as [$keys, $label]) {
            $cells = Width::of(self::segment($keys, $label));
            if ($cells > $inner) {
                if ($row !== '') {
                    $rows[] = $row;
                    $row = '';
                    $width = 0;
                }
                array_push($rows, ...PermissionModalLayout::keyRow($keys, $label, $theme, $inner));
                continue;
            }
            $gap = $row === '' ? 0 : Width::of(self::SEGMENT_SEPARATOR);
            if ($width + $gap + $cells > $inner) {
                $rows[] = $row;
                $row = '';
                $width = 0;
                $gap = 0;
            }
            $row .= ($gap > 0 ? $separator : '') . $keyStyle->render($keys);
            if ($label !== '') {
                $row .= ' ' . $labelStyle->render(PermissionText::visibleOneLine($label));
            }
            $width += $gap + $cells;
        }
        if ($row !== '') {
            $rows[] = $row;
        }

        return $rows;
    }

    /** One answer as the footer prints it, unstyled. */
    public static function segment(string $keys, string $label): string
    {
        return $label === '' ? $keys : $keys . ' ' . PermissionText::visibleOneLine($label);
    }
}
