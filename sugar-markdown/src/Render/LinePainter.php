<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Render;

use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;

/**
 * Styles multi-line text one physical line at a time.
 *
 * `Style::render()` treats its argument as a block and pads every line to the
 * widest one. That is right for a finished box and wrong for a fragment that
 * more text is appended to: the padding of `"<?php\n"` lands in front of the
 * token that follows it, so highlighted code came out with invented
 * indentation. Styling line by line and joining with bare newlines keeps the
 * text exactly as written, and it leaves a finished row alone when a longer
 * row arrives below it, which a streaming fence relies on.
 *
 * Two kinds of code-block style still want a rectangle and get one here:
 *  - a slab (a background or reverse video) is filled to its widest line,
 *    after the text, so the colored area keeps a straight right edge;
 *  - a box (padding, margin, border, fixed size, alignment) is drawn once
 *    around the whole block, never once per line or token.
 *
 * Mirrors no single upstream symbol: glamour's code blocks reach the terminal
 * through chroma's formatter, which writes token by token and never pads.
 *
 * @internal
 */
final class LinePainter
{
    private function __construct()
    {
    }

    /**
     * $text with $style applied to each line on its own. An empty line stays
     * empty: there is nothing to style, and a bare SGR pair is noise.
     */
    public static function paint(Style $style, string $text): string
    {
        if (!str_contains($text, "\n")) {
            return $text === '' ? '' : $style->render($text);
        }

        return implode("\n", array_map(
            static fn (string $line): string => $line === '' ? '' : $style->render($line),
            explode("\n", $text),
        ));
    }

    /**
     * A whole block of unhighlighted code in the block style.
     *
     * @param int|null $limit widest a slab is filled to; null = its widest line
     */
    public static function block(Style $style, string $text, ?int $limit = null): string
    {
        if (self::isBox($style)) {
            return $style->render($text);
        }

        return self::fill($style, self::paint($style, $text), $limit);
    }

    /**
     * The style a single token is painted with: $style without the parts that
     * belong to the block around it.
     */
    public static function textStyle(Style $style): Style
    {
        if (!self::isBox($style)) {
            return $style;
        }

        return $style->unsetPadding()->unsetMargin()->unsetBorder()
            ->unsetWidth()->unsetHeight()->unsetMaxWidth()->unsetMaxHeight()
            ->unsetAlign()->unsetVerticalAlign();
    }

    /**
     * Put already painted lines into the block $style describes: its box, its
     * slab, or nothing at all for a style that only colors text.
     *
     * @param int|null $limit widest a slab is filled to; null = its widest line
     */
    public static function frame(Style $style, string $painted, ?int $limit = null): string
    {
        if (!self::isBox($style)) {
            return self::fill($style, $painted, $limit);
        }

        // Every token ends in a reset, which would leave the box's right-hand
        // fill unstyled. Each line therefore ends by re-opening the block style.
        $probe = self::textStyle($style)->render('x');
        $open = substr($probe, 0, (int) strpos($probe, 'x'));

        return $style->render(implode("\n", array_map(
            static fn (string $line): string => $line . $open,
            explode("\n", $painted),
        )));
    }

    /**
     * Extend a slab's lines to the widest of them. A line wider than $limit is
     * left as it is and does not widen the others: filling past the pane would
     * make every short line wrap onto a second, blank row.
     */
    private static function fill(Style $style, string $painted, ?int $limit): string
    {
        if ($style->getBackground() === null && !$style->isReverse()) {
            return $painted;
        }

        $lines = explode("\n", $painted);
        $widths = array_map(Width::string(...), $lines);
        $target = $limit === null ? max($widths) : min(max($widths), $limit);
        foreach ($lines as $i => $line) {
            if ($widths[$i] < $target) {
                $lines[$i] = $line . $style->render(str_repeat(' ', $target - $widths[$i]));
            }
        }

        return implode("\n", $lines);
    }

    /** Whether $style draws something around its text, not just colors it. */
    private static function isBox(Style $style): bool
    {
        return $style->horizontalFrameSize() > 0
            || $style->verticalFrameSize() > 0
            || $style->getWidth() !== null
            || $style->getHeight() !== null
            || $style->getMaxWidth() !== null
            || $style->getMaxHeight() !== null;
    }
}
