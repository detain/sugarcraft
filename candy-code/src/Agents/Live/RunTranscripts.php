<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents\Live;

/**
 * Where a delegated run's own transcript is, for somebody who knows the run
 * only by its session and id: a list of runs, a browser opening one.
 *
 * A run writes under the session it ran in. For a run of the conversation that
 * is the conversation; a background run writes under its own daemon's session,
 * which only its card names ({@see AgentRunCards}, `inboxSession`). The card is
 * a file any process of the user can write, so what it names goes through the
 * same check as a path that arrived on a frame.
 */
final class RunTranscripts
{
    private function __construct()
    {
    }

    /**
     * The log of run $runId of session $sessionId, or null when none is there.
     *
     * @param array<string, mixed>|null $card the run's card, when it has one
     */
    public static function find(string $sessionId, string $runId, ?array $card, ?string $root = null): ?string
    {
        $sessions = [$sessionId];
        if (\is_string($card['inboxSession'] ?? null) && $card['inboxSession'] !== $sessionId) {
            $sessions[] = $card['inboxSession'];
        }
        foreach ($sessions as $session) {
            try {
                $path = SubAgentTranscriptLog::forRun($session, $runId, $root)->path();
            } catch (\RuntimeException) {
                return null;
            }
            if (SubAgentTranscriptLog::isLogPath($path, $root) && is_file($path) && !is_link($path)) {
                return $path;
            }
        }

        return null;
    }
}
