<?php

declare(strict_types=1);

namespace SugarCraft\SshServer;

use SugarCraft\Async\CancellationSource;

/**
 * Immutable context object carrying cancellation, deadlines, and
 * key-value metadata across the middleware chain.
 *
 * The cancellation signal rides {@see CancellationSource} from
 * sugar-async (audit sugar-ssh-server P1-7c): every cancelable node
 * owns exactly one source, created at node birth, and a cancel marks
 * it. The parent chain itself stays this class's own geometry —
 * sources are not hierarchical, so the upward walk in
 * {@see deadNode()} is what carries a cancel from an ancestor into
 * every context derived below it. Deadlines stay a polled
 * {@see \DateTimeImmutable}: enforcement here is cooperative at
 * synchronous iteration boundaries (there is no event loop to arm a
 * loop-based timer against), which is precisely why the sugar-async
 * deadline primitives (LoopDeadline, the Timeouts combinators) are
 * NOT borrowed for this surface.
 *
 * Mirrors Go's context.Context — each `with*()` method returns a new
 * Context derived from the receiver, forming a parent chain. Callers
 * can attach arbitrary metadata via `withValue()` and short-circuit
 * the chain by calling `cancel()`. Deadline-expiry also sets `done`.
 *
 * Enforcement is cooperative, never preemptive (audit sugar-ssh-server-017):
 * the shipped surfaces poll `done()` at iteration boundaries — middleware
 * dispatch between hops, `PromiseAwait::settle()` at spin entry, the
 * in-process pump's loop head and idle ticks (a deadline is armed as the
 * pump's own bound; a cancel calls SIGHUP on the child once, from the
 * next idle tick — the same signal sshd sends at session end), and
 * `KeyboardInteractive`'s challenge loop, where since STEP-23 the
 * deadline also bounds each prompt read through `stream_select()`
 * readiness on selectable streams. No signal preempts a syscall in
 * flight, and a stream that cannot report readiness (an injected
 * `php://memory`) keeps the legacy blocking shape: bound those streams
 * yourselves.
 */
final class Context
{
    /**
     * This node's cancellation signal, or null on an inert node.
     *
     * A node is cancelable exactly when it owns a source: cancelable
     * nodes get one at construction, never shared with their parent
     * (a derived cancel must not reach upward). The bool field and
     * hand-rolled flag this replaced were the hand-rolled surface
     * audit P1-7c asked for.
     */
    private readonly ?CancellationSource $source;

    private ?\Throwable $cancelErr = null;

    /**
     * @param array<string, mixed> $ownValues Values attached at this node only
     */
    private function __construct(
        private readonly ?Context $parent,
        private readonly array $ownValues,
        private readonly ?\DateTimeImmutable $deadline,
        private readonly bool $cancelable,
    ) {
        $this->source = $cancelable ? CancellationSource::new() : null;
    }

    /**
     * Root context — never done, no values, not cancelable.
     */
    public static function background(): self
    {
        return new self(
            parent: null,
            ownValues: [],
            deadline: null,
            cancelable: false,
        );
    }

    /**
     * Attach a key-value pair and return a new derived Context.
     *
     * The value is stored on the new Context; inherited keys are
     * still reachable via the parent chain (lookup walks upward).
     *
     * @param mixed $v
     */
    public function withValue(string $k, mixed $v): self
    {
        return new self(
            parent: $this,
            ownValues: [$k => $v],
            deadline: $this->deadline,
            cancelable: $this->cancelable,
        );
    }

    /**
     * Return a new derived Context with the given deadline.
     *
     * When the deadline expires, the context is considered done
     * (equivalent to calling `cancel()` with a deadline error).
     * The derived context is cancelable, so `cancel()` takes effect
     * on it as well as on its expiry.
     */
    public function withDeadline(\DateTimeImmutable $deadline): self
    {
        return new self(
            parent: $this,
            ownValues: $this->ownValues,
            deadline: $deadline,
            cancelable: true,
        );
    }

    /**
     * Return a new derived Context with an active cancellation signal.
     */
    public function withCancelable(): self
    {
        return new self(
            parent: $this,
            ownValues: $this->ownValues,
            deadline: $this->deadline,
            cancelable: true,
        );
    }

    /**
     * Mark this Context (and all derived contexts) as cancelled.
     *
     * Only contexts created with `withCancelable()` (or `withDeadline()`,
     * which implies cancelable) can be cancelled. Once cancelled,
     * `done()` returns true and `err()` returns the supplied error (or
     * a generic CancellationException if null).
     *
     * Returns true when the signal took effect and false when the
     * context was silently inert because it is not cancelable — callers
     * on signal-handler paths can branch on it instead of wondering
     * whether their cancellation landed.
     *
     * A supplied Throwable reaches `err()` verbatim (identity, not a
     * re-wrap); to attach a reason without defining your own class,
     * hand over `new CancellationException('hangup received')` — the
     * optional reason rides its message straight through (audit
     * sugar-ssh-server-078).
     */
    public function cancel(?\Throwable $reason = null): bool
    {
        if ($this->source === null) {
            return false;
        }
        $this->cancelErr = $reason ?? new CancellationException();
        $this->source->cancel();

        return true;
    }

    /**
     * Returns true when this Context — or any ancestor it was derived
     * from — has been cancelled, or when a deadline in the chain has
     * expired.
     *
     * Mirrors Go's `ctx.Done()` channel semantics: cancelling a parent
     * marks every derived context done, while cancelling a derived
     * context leaves its ancestors live. The walk stops at the first
     * dead node, so `done()` on a long value chain stays O(depth).
     */
    public function done(): bool
    {
        return $this->deadNode() !== null;
    }

    /**
     * Returns the cancellation or deadline error, or null if not done.
     *
     * The error belongs to the first dead node found walking from this
     * context upward — so a context cancelled via an ancestor reports
     * the ancestor's reason (exactly the error handed to `cancel()`).
     */
    public function err(): ?\Throwable
    {
        $dead = $this->deadNode();
        if ($dead === null) {
            return null;
        }
        if ($dead->cancelErr !== null) {
            return $dead->cancelErr;
        }
        if ($dead->source !== null && $dead->source->isCancelled()) {
            return new CancellationException();
        }
        return new DeadlineExceededException();
    }

    /**
     * The earliest deadline in this context's chain, or null when no
     * node carries one.
     *
     * Mirrors Go's `ctx.Deadline()`, widened to the chain: `done()`
     * already expires on an ancestor's deadline, so a consumer that
     * wants to bound its own waiting must see the binding that will
     * actually fire — the nearest deadline walking upward, not just
     * this node's.
     */
    public function deadline(): ?\DateTimeImmutable
    {
        $earliest = $this->deadline;
        for ($node = $this->parent; $node !== null; $node = $node->parent) {
            if ($node->deadline !== null
                && ($earliest === null || $node->deadline < $earliest)) {
                $earliest = $node->deadline;
            }
        }
        return $earliest;
    }

    /**
     * First node in this context's parent chain that is cancelled or
     * past its deadline, or null when the whole chain is live.
     */
    private function deadNode(): ?self
    {
        $now = new \DateTimeImmutable();
        for ($node = $this; $node !== null; $node = $node->parent) {
            if ($node->source !== null && $node->source->isCancelled()) {
                return $node;
            }
            if ($node->deadline !== null && $node->deadline < $now) {
                return $node;
            }
        }
        return null;
    }

    /**
     * Look up a value by key, walking the parent chain.
     *
     * Returns null if the key is not found anywhere in the chain.
     *
     * @return mixed
     */
    public function value(string $k): mixed
    {
        if (\array_key_exists($k, $this->ownValues)) {
            return $this->ownValues[$k];
        }
        return $this->parent?->value($k);
    }
}
