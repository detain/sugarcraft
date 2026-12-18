<?php

declare(strict_types=1);

namespace SugarCraft\Code\Background;

/**
 * The state machine behind the TUI's permission relay: which questions the
 * background runs have OPENED in front of the human, which are QUEUED behind
 * each other, and which one is SHOWN at the modal right now.
 *
 * Pure bookkeeping. It never touches files, the supervisor, or the Chat —
 * every tick it receives the rows the supervisor already read and returns
 * the two facts the Chat fold needs: what to arm, and what to take down.
 * That split is what makes the fairness and precedence laws testable without
 * a daemon.
 *
 * The laws it keeps, in order of how they are pinned:
 * - ONE AT A TIME: at most one armed ask per tick, and only when the
 *   foreground modal is free. A foreground question always wins the seat;
 *   relayed questions wait in arrival order (the busy-leash idiom the engine
 *   path already uses for live-tool asks, applied across runs).
 * - FIFO ACROSS RUNS: sessions are visited in the order given (the
 *   supervisor's own spawn order), rows within a session in file order, and
 *   the queue drains strictly first-come — no run starves another.
 * - THE FILE IS THE RECORD (F3): a question already answered — including by
 *   THIS bridge on an earlier tick, whose write lands in the same file — is
 *   never armed again; a question the daemon settled alone (F4) is taken
 *   down, never answered late.
 * - RE-ISSUE IS REPLACEMENT (F2): the same ask id with a fresh token is a
 *   NEW question; the old memo (queued or shown) is retired for it.
 * - ONCE-STRENGTH: nothing here widens any grant. The class only ever
 *   reports labels and ordering; the Chat side arms a question that does not
 *   offer `always`, so no answer through this path can be remembered.
 */
final class ForegroundAskRelayBridge
{
    /** @var array<string, string> "bgId:askId" => ask token, for every question known open */
    private array $tokens = [];

    /** @var list<string> open question keys in arrival order (the waiting line) */
    private array $queue = [];

    /** The question at the modal right now, or null when none is shown. */
    private ?string $shown = null;

    /**
     * One tick of the relay.
     *
     * @param array<string, list<array<string, mixed>>> $asksPerSession      open labeled rows, keyed by bg id, in the supervisor's session order
     * @param array<string, list<string>>               $settledPerSession   ask ids the daemon settled alone (F4), keyed by bg id
     * @param array<string, list<array<string, mixed>>> $answeredPerSession  answer rows on file (F3), keyed by bg id
     * @param bool                                      $foregroundIdle      whether the permission modal is free to take a relayed question
     *
     * @return array{arm: ?array{bgId: string, askId: string, token: string, row: array<string, mixed>}, dismissed: ?array{bgId: string, askId: string, reason: string}}
     */
    public function tick(array $asksPerSession, array $settledPerSession, array $answeredPerSession, bool $foregroundIdle): array
    {
        // Withdraw first: a settled or answered question must not linger in
        // the waiting line, and the one at the modal comes down before a new
        // question is put up. The same pass records what is CLOSED this tick,
        // so admission below never re-opens a question that arrived already
        // decided — the file is the record, the memo is only a display state.
        //
        // An answer closes exactly the asking whose token it echoes — a
        // tokenless answer closes only a tokenless (pre-token) asking. It
        // never closes the id as such: a late answer written after the daemon
        // settled must not silence that id's next, genuinely open asking.
        // Only the daemon's own settle closes an id outright.
        $answeredTokens = [];
        $settledIds = [];
        foreach ($answeredPerSession as $bgId => $rows) {
            foreach ($rows as $row) {
                $askId = isset($row['askId']) && is_string($row['askId']) ? $row['askId'] : '';
                $token = isset($row['askToken']) && is_string($row['askToken']) ? $row['askToken'] : '';
                if ($askId !== '') {
                    $answeredTokens[$bgId . ':' . $askId][$token] = true;
                    $this->retire($bgId . ':' . $askId, $token, 'answered', true);
                }
            }
        }
        foreach ($settledPerSession as $bgId => $askIds) {
            foreach ($askIds as $askId) {
                if (is_string($askId) && $askId !== '') {
                    $settledIds[$bgId . ':' . $askId] = true;
                    $this->retire($bgId . ':' . $askId, '', 'settled');
                }
            }
        }

        // Admit: every open row the bridge has not seen, in session order and
        // then file order, is appended to the waiting line. A known id with a
        // fresh token is replaced, not duplicated (F2) — unless the fresh
        // token is exactly what the answer file already closed.
        foreach ($asksPerSession as $bgId => $rows) {
            foreach ($rows as $row) {
                $askId = isset($row['askId']) && is_string($row['askId']) ? $row['askId'] : '';
                $token = isset($row['askToken']) && is_string($row['askToken']) ? $row['askToken'] : '';
                if ($askId === '') {
                    continue;
                }
                $key = $bgId . ':' . $askId;
                if (isset($settledIds[$key]) || isset($answeredTokens[$key][$token])) {
                    continue;
                }
                if (isset($this->tokens[$key])) {
                    if ($this->tokens[$key] !== $token) {
                        $this->retire($key, $this->tokens[$key], 'replaced');
                        $this->admit($key, $token, $row);
                    }

                    continue;
                }
                $this->admit($key, $token, $row);
            }
        }

        $dismissed = $this->pendingDismissal;
        $this->pendingDismissal = null;

        $arm = null;
        if ($foregroundIdle && $this->shown === null && $this->queue !== []) {
            $key = array_shift($this->queue);
            $this->shown = $key;
            [$bgId, $askId] = explode(':', $key, 2);
            $arm = ['bgId' => $bgId, 'askId' => $askId, 'token' => $this->tokens[$key] ?? '', 'row' => $this->rows[$key] ?? []];
        }

        return ['arm' => $arm, 'dismissed' => $dismissed];
    }

    /** @var array<string, array<string, mixed>> the labeled row carried for each queued key */
    private array $rows = [];

    /** @var ?array{bgId: string, askId: string, reason: string} the take-down owed to the Chat this tick */
    private ?array $pendingDismissal = null;

    /**
     * Forget a shown question the Chat has already taken down itself (its
     * settle closure fired — the human answered, or the turn cancelled).
     * A dismissal the bridge reported in the same tick is already clean.
     */
    public function confirmTakenDown(string $bgId, string $askId): void
    {
        $key = $bgId . ':' . $askId;
        if ($this->shown === $key) {
            $this->shown = null;
        }
        unset($this->tokens[$key], $this->rows[$key]);
        $this->queue = array_values(array_filter($this->queue, static fn (string $k): bool => $k !== $key));
    }

    /**
     * Put the shown question back at the HEAD of the line, still open: the
     * foreground took the seat for a question of its own (Chat's tool path
     * asks without consulting the relay), so this one is neither answered
     * nor withdrawn — it is shown again the next tick the seat is free.
     */
    public function requeueShown(string $bgId, string $askId): void
    {
        $key = $bgId . ':' . $askId;
        if ($this->shown !== $key) {
            return;
        }

        $this->shown = null;
        if (isset($this->tokens[$key])) {
            $this->queue = [$key, ...array_values(array_filter($this->queue, static fn (string $k): bool => $k !== $key))];
        }
    }

    /** Keys waiting in line, arrival order. For pins, not for behavior. */
    public function queuedKeys(): array
    {
        return $this->queue;
    }

    public function shownKey(): ?string
    {
        return $this->shown;
    }

    private function admit(string $key, string $token, array $row): void
    {
        $this->tokens[$key] = $token;
        $this->rows[$key] = $row;
        $this->queue[] = $key;
    }

    /** Background ids this bridge currently knows open questions for. */
    public function knownSessions(): array
    {
        $seen = [];
        foreach (array_keys($this->tokens) as $key) {
            $seen[explode(':', $key, 2)[0]] = true;
        }

        return array_keys($seen);
    }

    /**
     * A daemon that settled and cleaned up took its questions with it: the
     * files are gone and nobody waits on an answer anymore. Forget the run,
     * and queue the take-down if its question was the one on screen.
     */
    public function forgetSession(string $bgId): void
    {
        foreach (array_keys($this->tokens) as $key) {
            if (explode(':', $key, 2)[0] === $bgId) {
                $this->retire($key, '', 'settled');
            }
        }
    }

    /**
     * Drop a question's memo; when it was the shown one, queue its take-down
     * for the Chat fold. An empty token retires the id however it was
     * tokened — the settled and forgotten paths have proven the question is
     * gone without knowing which asking it was. A tokened caller must name
     * the asking it means: an answer row for an OLD token proves that asking
     * answered, not this one, and retiring here would churn a re-issued
     * question that is still genuinely open. An answer is always $exact: its
     * token (empty included) must be the asking's own, so a tokenless late
     * answer never retires a tokened asking.
     */
    private function retire(string $key, string $token, string $reason, bool $exact = false): void
    {
        if (!isset($this->tokens[$key])) {
            return;
        }
        if (($exact || $token !== '') && $this->tokens[$key] !== $token) {
            return;
        }
        unset($this->tokens[$key], $this->rows[$key]);
        $this->queue = array_values(array_filter($this->queue, static fn (string $k): bool => $k !== $key));
        if ($this->shown === $key) {
            $this->shown = null;
            [$bgId, $askId] = explode(':', $key, 2);
            if ($this->pendingDismissal === null) {
                $this->pendingDismissal = ['bgId' => $bgId, 'askId' => $askId, 'reason' => $reason];
            }
        }
    }
}
