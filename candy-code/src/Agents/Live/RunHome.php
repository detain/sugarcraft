<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents\Live;

/**
 * Which open conversation shows a background run: the one that started it,
 * and for a run none of the open ones started (one of an earlier launch, of a
 * closed tab, of a schedule or a webhook) the current one. Its result is
 * announced in this launch too, so a run that no list named would only be
 * noticed when it is over.
 */
final class RunHome
{
    private function __construct()
    {
    }

    /**
     * @param ?string      $startedBy the conversation the run names, if any
     * @param ?string      $was       where it was shown last; it stays there while that is open
     * @param list<string> $open      the conversations open here
     * @param ?string      $current   the one on screen; null where a run is only ever its own conversation's
     */
    public static function of(?string $startedBy, ?string $was, array $open, ?string $current): ?string
    {
        return match (true) {
            $current === null, \in_array($startedBy, $open, true) => $startedBy,
            $was !== null && \in_array($was, $open, true) => $was,
            default => $current,
        };
    }
}
