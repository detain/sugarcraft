<?php

declare(strict_types=1);

namespace SugarCraft\Code\Context\Pruning;

/**
 * The head-and-tail cut the context paths share: keep the first and last
 * characters of a long tool output and name the gap in one line, so the
 * model sees how much was left out rather than a silent truncation.
 *
 * One implementation behind {@see \SugarCraft\Code\Host\CompactionService::clipOlderToolOutputs()}
 * (the overflow rescue) and {@see ToolResultTrim} (the per-request projection),
 * so both spell the elision the same way.
 */
final class HeadTailClip
{
    /** The elision line, with the number of characters left out. */
    public const MARKER = "\n[older tool output clipped - %d characters omitted]\n";

    /**
     * $content unchanged when it already fits $headChars plus $tailChars,
     * otherwise its head, the elision marker and its tail.
     */
    public static function apply(string $content, int $headChars, int $tailChars): string
    {
        $length = mb_strlen($content);
        if ($length <= $headChars + $tailChars) {
            return $content;
        }

        // mb_substr(-0) is the whole string, so a zero tail is spelled out.
        $tail = $tailChars > 0 ? mb_substr($content, -$tailChars) : '';

        return mb_substr($content, 0, $headChars)
            . sprintf(self::MARKER, $length - $headChars - $tailChars)
            . $tail;
    }
}
