<?php

declare(strict_types=1);

namespace SugarCraft\Async;

/**
 * Owns the mutable cancellation state and hands consumers the token view;
 * triggering belongs by convention to this source's cancel().
 *
 * Create via CancellationSource::new(). Call cancel() to request cancellation
 * of all consumers holding the token.
 *
 * Beyond the hard stop, a source carries a polled pattern surface for a
 * long-running loop: a soft boundary stop (cancelSoft()), named cancel requests
 * for the loop's running units (cancelTool()/cancelAgent(), drained once each
 * with take*()), and a steer mailbox (steer() in, takeSteers() out,
 * acknowledged via acknowledgeSteer()). None of it fires a callback and none
 * of it stops the loop by itself — a loop that polls the source decides at its
 * own boundary, which is why the state lives beside the hard flag rather than
 * in a caller-side wrapper. The pattern is shaped after a turn-polling agent
 * loop.
 *
 * See {@see Cancellable} for the family's canonical upstream citation.
 */
final class CancellationSource implements Cancellable
{
    private CancellationToken $token;

    /**
     * Set by cancelSoft(): the boundary the loop may stop at, while a hard
     * cancel() can still arrive and win.
     */
    private bool $softCancelled = false;

    /**
     * Cancel requests for one running unit, queued once each by id, drained
     * oldest-first by takeToolCancels(); the map makes the queue-once guard
     * readable after a drain.
     *
     * @var list<string>
     */
    private array $toolCancels = [];

    /**
     * @var array<string, true>
     */
    private array $toolCancelled = [];

    /**
     * Cancel requests for one running agent, queued once each by agent id,
     * drained oldest-first by takeAgentCancels(); the call id rides each entry
     * so the loop can report which tool call the request was raised on.
     *
     * @var list<array{agentId: string, callId: string}>
     */
    private array $agentCancels = [];

    /**
     * @var array<string, true>
     */
    private array $agentCancelled = [];

    /**
     * Mid-turn steering notes, queued in order, drained by takeSteers().
     *
     * @var list<array{steerId: string, text: string, interrupt: bool, notice?: true}>
     */
    private array $steers = [];

    /**
     * Monotonic steer sequence: each accepted steer gets 'st_N', and the same
     * id answers its delivery receipt — never reused, never a count.
     */
    private int $nextSteer = 0;

    /**
     * Steer ids answered with a delivery receipt, and the step that answered.
     *
     * @var array<string, int>
     */
    private array $acknowledged = [];

    public function __construct()
    {
        $this->token = new CancellationToken($this);
    }

    /**
     * Factory for idiomatic construction.
     */
    public static function new(): self
    {
        return new self();
    }

    /**
     * Returns the read-only token for this source.
     */
    public function token(): CancellationToken
    {
        return $this->token;
    }

    /**
     * The state lives in the token (single source of truth): a cancellation
     * raised through the token's internal paths is visible here too, so the
     * source and its token can never disagree on isCancelled().
     */
    public function isCancelled(): bool
    {
        return $this->token->isCancelled();
    }

    /**
     * Requests cancellation. Idempotent — calling multiple times is a no-op.
     * All callbacks registered on the token fire exactly once, in order.
     * A throwing callback is logged and never propagates from here.
     */
    public function cancel(): void
    {
        if ($this->token->isCancelled() === true) {
            return;
        }
        $this->token->notifyCancellation();
    }

    /**
     * Register a cancellation callback on this source's token.
     * Part of the Cancellable contract — the contract makes it public.
     * Returns the removal handle; see CancellationToken::onCancel().
     *
     * @param callable(): void $callback
     */
    public function onCancel(callable $callback): Subscription
    {
        return $this->token->onCancel($callback);
    }

    /**
     * Asks the work to stop AT A BOUNDARY: the polling loop
     * sees it through isSoftCancelled() and settles its turn between tool
     * calls. It fires no callback and it does not mark the source cancelled —
     * if the loop never comes back to a boundary, a hard cancel() still can.
     */
    public function cancelSoft(): void
    {
        $this->softCancelled = true;
    }

    /**
     * True once a soft stop was asked for — or once cancel() arrives: hard
     * cancel subsumes soft, so a loop that stops at its boundary also stops
     * when the work is killed outright.
     */
    public function isSoftCancelled(): bool
    {
        return $this->softCancelled || $this->isCancelled();
    }

    /**
     * Asks the loop to cancel ONE RUNNING TOOL call: the
     * polling loop drains it through takeToolCancels() and settles that call
     * as cancelled; the rest of the turn continues. Queue-once by id: a repeat
     * request for the same call costs nothing. An empty id is ignored — there
     * is no such tool call to stop.
     */
    public function cancelTool(string $callId): void
    {
        if ($callId === '' || isset($this->toolCancelled[$callId])) {
            return;
        }

        $this->toolCancelled[$callId] = true;
        $this->toolCancels[] = $callId;
    }

    /**
     * The queued tool-cancel requests, oldest first, and the queue empties:
     * each request is delivered to the polling loop exactly once.
     *
     * @return list<string>
     */
    public function takeToolCancels(): array
    {
        $taken = $this->toolCancels;
        $this->toolCancels = [];

        return $taken;
    }

    /**
     * True once a cancel request for this tool call has been raised — asked
     * before a call is even launched, so a stop raised mid-step covers the
     * calls that step is about to make too.
     */
    public function isToolCancelled(string $callId): bool
    {
        return isset($this->toolCancelled[$callId]);
    }

    /**
     * Asks the loop to stop ONE RUNNING AGENT mid-turn: the
     * polling loop drains it through takeAgentCancels() and terminates that
     * worker. Queue-once by agent id; the call id rides the request for
     * reporting only. An empty id on either side is ignored.
     */
    public function cancelAgent(string $agentId, string $callId): void
    {
        if ($agentId === '' || $callId === '' || isset($this->agentCancelled[$agentId])) {
            return;
        }

        $this->agentCancelled[$agentId] = true;
        $this->agentCancels[] = ['agentId' => $agentId, 'callId' => $callId];
    }

    /**
     * The queued agent-cancel requests, oldest first, and the queue empties.
     *
     * @return list<array{agentId: string, callId: string}>
     */
    public function takeAgentCancels(): array
    {
        $taken = $this->agentCancels;
        $this->agentCancels = [];

        return $taken;
    }

    /**
     * True once a stop has been asked for this agent id.
     */
    public function isAgentCancelled(string $agentId): bool
    {
        return isset($this->agentCancelled[$agentId]);
    }

    /**
     * Queues a steering note for the turn already in flight:
     * the polling loop drains it through takeSteers() and delivers it to the
     * work at a step boundary, where it comes back as a delivery receipt.
     * Returns the steer id, or null when there is nothing to steer into —
     * blank text, or a stop already asked for: the turn is winding down, and
     * a note it will never reach is dropped rather than silently ignored.
     *
     * $interrupt asks the loop to stop starting more of the current unit of
     * work once the note is waiting (the loop decides what that means). A
     * plain note never does: it waits for the boundary and cuts nothing short.
     *
     * $notice says the program wrote the note, not a person: the record then
     * carries `notice`, so the loop need not guess it from the text.
     */
    public function steer(string $text, bool $interrupt = false, bool $notice = false): ?string
    {
        if ($this->isSoftCancelled() || trim($text) === '') {
            return null;
        }

        $steerId = 'st_' . (++$this->nextSteer);
        $this->steers[] = ['steerId' => $steerId, 'text' => $text, 'interrupt' => $interrupt] + ($notice ? ['notice' => true] : []);

        return $steerId;
    }

    /**
     * The queued steering notes, in arrival order, and the queue empties:
     * each note is delivered to the loop exactly once.
     *
     * @return list<array{steerId: string, text: string, interrupt: bool, notice?: true}>
     */
    public function takeSteers(): array
    {
        $taken = $this->steers;
        $this->steers = [];

        return $taken;
    }

    /**
     * Records that the loop delivered this steer at this step — the receipt
     * the requester waits for before counting the note as landed.
     */
    public function acknowledgeSteer(string $steerId, int $step): void
    {
        $this->acknowledged[$steerId] = $step;
    }

    /**
     * The delivery receipts so far: steer id to the step that answered it.
     *
     * @return array<string, int>
     */
    public function acknowledgedSteers(): array
    {
        return $this->acknowledged;
    }
}
