<?php

declare(strict_types=1);

namespace SugarCraft\Code\Chat\Handlers;

use SugarCraft\Code\Background\BackgroundShellRegistry;
use SugarCraft\Code\Background\ShellEndAnnouncement;
use SugarCraft\Code\Chat\ShellEndNotice;
use SugarCraft\Code\Message;

/**
 * Tells the session when its background shells end.
 *
 * Bash's `run_in_background` promises the model it is told when the shell
 * ends, so it does not sleep or poll for it. The background poll keeps
 * running while such a shell is pending ({@see hasUnannouncedShells()}, read
 * by `Chat::subscriptions()`), and each tick with no turn running hands the
 * ended ones over ({@see takeShellEnds()}) beside the background sessions'
 * own pump. Lives in a trait so the ratcheted src/Chat.php stays under its
 * line ceiling (tests/Support/SourceSizeRatchetTest.php); it reads and
 * writes the same Chat properties.
 *
 * WHY ONLY BETWEEN TURNS. A turn that runs in a forked child brings its shell
 * rows home only when it settles (EngineBackend's `backgroundShells` frame
 * key), so mid-turn this table knows neither the shells that turn started nor
 * the ones it stopped: announcing then could report as an exit a shell the
 * model stopped itself. Once the turn has settled every mark is home.
 */
trait HandlesShellEnds
{
    /**
     * The background tick's pump: ended shells first, then the background
     * sessions ({@see pumpBackgroundSessions()}). The shells queue before the
     * sessions are polled, so a session that settles on the same tick shares
     * their one turn; when the session pump started no turn of its own, the
     * queue is released here.
     *
     * @return array{0: self, 1: ?\Closure}
     */
    private function pumpBackgroundWithShellEnds(\SugarCraft\Code\App\BackgroundTickMsg $tick): array
    {
        [$told, $shellsQueued] = $this->takeShellEnds();
        [$next, $cmd] = $told->pumpBackgroundSessions($tick);
        // A pump that queued anything of its own already released the queue
        // (and a refusal there, the spend cap, must not be asked twice).
        if ($shellsQueued && !$next->inFlight && $next->queuedPrompts === $told->queuedPrompts) {
            return self::releaseQueuedPrompts([$next, $cmd]);
        }

        return [$next, $cmd];
    }

    /**
     * Whether this session has a background shell whose end it has not been
     * told about yet. In-memory only, so `subscriptions()` may ask it on
     * every message. Asking also marks this session's shells as announced
     * for Bash's description
     * ({@see BackgroundShellRegistry::endsAreAnnouncedFor()}).
     */
    private function hasUnannouncedShells(): bool
    {
        $registry = $this->workspace?->service(BackgroundShellRegistry::class);

        return $registry instanceof BackgroundShellRegistry
            && $this->currentSessionId !== null
            && $registry->hasUnannouncedFor($this->currentSessionId);
    }

    /**
     * Each ended shell ({@see BackgroundShellRegistry::takeEnded()}, once per
     * shell, never one `ShellStop` ended) adds a transcript notice and an
     * announcement queued through {@see queuedAnnouncement()}, the door a
     * settled background session's result takes, for a turn of its own. Asked
     * only while no turn runs (see the trait's docblock) and only for a bound
     * session: the table is shared by every tab. The caller releases the queue.
     *
     * @return array{0: self, 1: bool} the chat, and whether an announcement was queued
     */
    private function takeShellEnds(): array
    {
        $registry = $this->workspace?->service(BackgroundShellRegistry::class);
        if ($this->inFlight || $this->currentSessionId === null || !$registry instanceof BackgroundShellRegistry) {
            return [$this, false];
        }
        $ended = $registry->takeEnded($this->currentSessionId);
        if ($ended === []) {
            return [$this, false];
        }

        $notices = array_map(static fn (array $row): Message => Message::notice(ShellEndNotice::line($row)), $ended);
        [$queue, $announcedNotice] = $this->queuedAnnouncement(array_map(ShellEndAnnouncement::text(...), $ended));
        if ($announcedNotice !== null) {
            $notices[] = $announcedNotice;
        }

        return [$this->mutate(['history' => [...$this->history, ...$notices], 'queuedPrompts' => $queue]), true];
    }
}
