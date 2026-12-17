<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents\Live;

/**
 * Detach the foreground sub-agents of a session's running turn: each one
 * moves to a background session, and the turn's `Task` call for it returns
 * at once with `{"backgrounded": "<session id>"}`, so the turn carries on
 * while the run goes on and reports later through the background path.
 *
 * WHAT IT DOES. It finds the runs through their {@see AgentRunCards} and
 * sends each a {@see AgentInbox::BACKGROUND_VERB} control, signed as the
 * user's. The run acts on it itself
 * ({@see \SugarCraft\Code\Tools\BuiltIn\TaskTool}): within about a quarter
 * second while its provider reply streams, abandoning that reply for the
 * background session to ask again; after the tool it is running otherwise,
 * because a tool's work is not redone. Asking is all this class can do, so
 * every answer is "asked", never "moved": the run's `backgrounded` finished
 * frame is the confirmation.
 *
 * WHY CARDS. The runs live in the turn's forked child or in a parallel
 * group's grandchildren, so no in-memory list in the process that asks can
 * name them; the cards are the record every run keeps of itself for exactly
 * this, whatever process it is in.
 *
 * WHICH RUNS. Only runs the session's own agent delegated in the foreground
 * and that are still alive: a nested run's `Task` call belongs to the run
 * that made it, a background run is already detached, and a finished run or
 * one whose process is gone has nothing to move. A run on a launch that
 * cannot start background sessions answers the control on its own line and
 * stays in the foreground.
 */
final class ForegroundDetach
{
    private function __construct(
        private readonly string $sessionId,
        private readonly ?AgentInbox $inbox,
        private readonly ?string $root,
    ) {
    }

    /**
     * The foreground runs of session $sessionId. $inbox is the session's
     * agent inbox, signing with this launch's key (default
     * {@see AgentInbox::forSession()}); $root is where the session's
     * mailboxes and cards live (default {@see AgentInbox::defaultRoot()}).
     */
    public static function forSession(string $sessionId, ?AgentInbox $inbox = null, ?string $root = null): self
    {
        return new self($sessionId, $inbox ?? AgentInbox::forSession($sessionId, null, $root), $root);
    }

    /**
     * The cards of the runs a detach would ask now, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function detachable(): array
    {
        if ($this->inbox === null) {
            return [];
        }

        return array_values(array_filter(
            AgentRunCards::childrenOf($this->sessionId, AgentRunCards::MAIN, $this->root),
            fn (array $card): bool => $card['background'] === ''
                && $card['inboxSession'] === $this->sessionId
                && AgentRunCards::isLive($card),
        ));
    }

    /**
     * Ask every detachable run to move to the background.
     *
     * @return list<string> the ids of the runs asked, oldest first
     */
    public function detachAll(): array
    {
        $asked = [];
        foreach ($this->detachable() as $card) {
            if ($this->ask($card['runId'])) {
                $asked[] = $card['runId'];
            }
        }

        return $asked;
    }

    /**
     * Ask run $runId to move to the background. False when it is not one of
     * the {@see detachable()} runs or its mailbox could not be written.
     */
    public function detach(string $runId): bool
    {
        foreach ($this->detachable() as $card) {
            if ($card['runId'] === $runId) {
                return $this->ask($runId);
            }
        }

        return false;
    }

    private function ask(string $runId): bool
    {
        if ($this->inbox === null) {
            return false;
        }
        try {
            $this->inbox->control($runId, AgentInbox::BACKGROUND_VERB);
        } catch (\InvalidArgumentException|\LogicException|\RuntimeException) {
            // A run whose mailbox cannot be written cannot be asked; it goes
            // on in the foreground, and the answer says it was not asked.
            return false;
        }

        return true;
    }
}
