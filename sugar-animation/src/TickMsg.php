<?php

declare(strict_types=1);

namespace SugarCraft\Animation;

use SugarCraft\Core\Msg;

/**
 * Per-frame animation tick driving the sugar-animation image transition.
 *
 * sugar-animation-015(f): a clock-driven host may stamp the tick with its
 * own monotonic reading (`$now`, seconds). Player::update() honors the
 * stamp when present and falls back to its own clock otherwise — so a host
 * with a real schedule (a frame-stepping presenter, a test double) injects
 * time on the message instead of through the constructor's `now:` seam,
 * which now exists only for the {@see Player::restoreForScheduleMemo()}
 * entry.
 *
 * Mirrors nothing upstream — original SugarCraft work (2026-12-21).
 */
final class TickMsg implements Msg
{
    /**
     * @param ?float $now monotonic seconds at the tick's arrival; null (the
     *        loop-armed default) lets the Player read its own clock.
     */
    public function __construct(public readonly ?float $now = null)
    {
    }
}
