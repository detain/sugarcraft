<?php

declare(strict_types=1);

namespace SugarCraft\Code\Context;

use SugarCraft\Code\Message;
use SugarCraft\Code\Usage;

/**
 * The last request whose size the provider actually counted, and what the
 * host's own estimate said about the same rows — the anchor every context
 * figure is measured from ({@see \SugarCraft\Code\Host\ContextMeter::occupancy()}).
 *
 * WHY AN ANCHOR AND NOT A SCALE FACTOR. The estimate used to be multiplied by
 * a calibration factor: the settled turn's usage over the history estimate
 * taken at dispatch. That usage was the turn's SUM over every step (completion
 * and reasoning tokens included, since an OpenAI-shaped server never reports a
 * prompt-only figure), against an estimate that left out the system prompt
 * and the tool schemas. A ten-step turn therefore pinned the factor at its 3.0
 * ceiling, and automatic compaction fired at about a third of the history the
 * cap meant. The provider already says how big the request was: the prompt
 * side of the LAST step's usage. Keeping that figure, plus the estimate of the
 * rows it covered, lets every reader add only an estimate of what changed
 * since, which is the arithmetic the engine's per-step
 * {@see ContextPressure} already trusts.
 *
 * $lastRow is the newest agent-visible row the anchored request carried, held
 * by identity: a reader whose history no longer holds that exact row (a
 * compaction that hid it, a `/rewind` past it, another session) has a history
 * this count was never taken of, and falls back to the estimate.
 */
final readonly class ContextAnchor
{
    /**
     * @param int     $promptTokens the request's prompt as the provider counted it
     * @param int     $wireTokens   the host's estimate of the same rows
     *                              ({@see \SugarCraft\Code\Host\ContextMeter::wireTokens()})
     * @param Message $lastRow      the newest agent-visible row the request carried
     */
    public function __construct(
        public int $promptTokens,
        public int $wireTokens,
        public Message $lastRow,
    ) {
    }

    /**
     * The anchor one step's usage gives over the history that step sent, or
     * null when the provider reported no prompt figure or nothing was sent.
     *
     * @param list<Message> $sent the history the step's request was built from
     */
    public static function of(?Usage $stepUsage, array $sent, int $wireTokens): ?self
    {
        $prompt = ContextPressure::promptTokensOf($stepUsage);
        $visible = Message::agentVisible($sent);
        if ($prompt === null || $prompt <= 0 || $visible === []) {
            return null;
        }

        return new self($prompt, $wireTokens, $visible[\count($visible) - 1]);
    }

    /**
     * Whether $history still holds the anchored row, and so is a continuation
     * of the request this anchor counted. Searched from the end: the anchored
     * row is almost always among the newest.
     *
     * @param list<Message> $history
     */
    public function covers(array $history): bool
    {
        // A history that no longer holds the row is searched to its start,
        // and the status bar asks on every frame, so the answer is kept per
        // history ({@see HistoryMemo}).
        return HistoryMemo::remember($this, 'anchor.covers', $history, function () use ($history): bool {
            for ($i = \count($history) - 1; $i >= 0; $i--) {
                if (($history[$i] ?? null) === $this->lastRow) {
                    return !$this->lastRow->uiOnly;
                }
            }

            return false;
        });
    }
}
