<?php

declare(strict_types=1);

namespace SugarCraft\Code\Session;

use SugarCraft\Code\Message;
use SugarCraft\Code\Role;
use SugarCraft\Code\Tui\LoopBlame;

/**
 * Coalesces {@see \SugarCraft\Code\Chat}'s transcript saves.
 *
 * Chat used to call {@see EnhancedSessionStore::saveTranscript()} inside
 * `update()` on EVERY history change: each tool row, each placeholder swap,
 * each settled reply re-encoded and rewrote the whole conversation on the TUI
 * thread. This object holds the newest unsaved snapshot instead, and Chat
 * declares a tick subscription for as long as {@see hasPending()} is true;
 * each {@see \SugarCraft\Code\App\TranscriptFlushMsg} it delivers writes the
 * snapshot once.
 *
 * A SUBSCRIPTION, NOT A RETURNED Cmd. `Program` keeps a keyed tick alive while
 * the model keeps declaring it and cancels it the reconcile after it stops, so
 * the first change in a quiet period starts the timer, later changes only
 * replace the snapshot, and the flush ends it. Returning a `Cmd::tick` from
 * `update()` would have meant batching it into every Cmd a history-changing
 * route returns, changing the shape of what those routes hand back.
 *
 * NOT A RESETTING DEBOUNCE. Changes do not push the write back, so a long
 * stream of them still saves every {@see DELAY_SECONDS} rather than never —
 * what a crash can lose is bounded by the window, not by how busy the session
 * was.
 *
 * SHARED, MUTABLE, ON PURPOSE. Chat is immutable and every keystroke is a new
 * instance; the snapshot has to be visible to whichever instance is on screen
 * when the tick lands, so it lives here and Chat carries this object by
 * identity, the way it carries its token tracker.
 *
 * WHEN IT FLUSHES SYNCHRONOUSLY: {@see flush()} is called before a session
 * switch, before a fork reads the stored transcript, and at process shutdown.
 * The shutdown hook covers `/quit`, Ctrl+C (sugar-core turns SIGINT into an
 * orderly quit), `exit()` and a fatal error. A SIGKILL loses at most one
 * window. The hook acts only in the process that registered it: a forked turn
 * child that exits normally must not write its parent's snapshot, which may
 * be older than what the parent saves later.
 */
final class DebouncedTranscriptWriter
{
    /**
     * How long a change may wait before it is written. Short on purpose: the
     * boundaries that matter most (a finished tool result, a new reply) are
     * written at once by {@see atBoundary()}, so what this window still risks
     * is streamed text inside one reply, not a settled turn.
     */
    public const DELAY_SECONDS = 0.1;

    /**
     * A snapshot pending for longer than this many windows means no tick is
     * arriving — a host that drives `update()` but never runs
     * `subscriptions()` — so the next change writes synchronously instead of
     * waiting forever, and such a host still saves.
     */
    private const LOST_TICK_WINDOWS = 4;

    private ?EnhancedSessionStore $store = null;

    private ?string $sessionId = null;

    /** @var list<Message>|null */
    private ?array $history = null;

    private ?float $pendingSince = null;

    private bool $shutdownRegistered = false;

    /** @var array{0: int, 1: int}|null [message count, tool results on the last message] at the last boundary check */
    private ?array $lastShape = null;

    private int $ownerPid;

    public function __construct(private readonly float $delaySeconds = self::DELAY_SECONDS)
    {
        $this->ownerPid = getmypid();
    }

    /**
     * Record $history as $sessionId's newest unsaved transcript.
     *
     * A pending snapshot for a DIFFERENT session is written first, so
     * switching sessions can never drop the one being left.
     *
     * @param list<Message> $history
     */
    public function schedule(EnhancedSessionStore $store, string $sessionId, array $history): void
    {
        if ($this->history !== null && ($this->sessionId !== $sessionId || $this->store !== $store)) {
            $this->flush();
        }

        if ($this->pendingSince !== null
            && microtime(true) - $this->pendingSince > $this->delaySeconds * self::LOST_TICK_WINDOWS
        ) {
            $this->flush();
        }

        $this->store = $store;
        $this->sessionId = $sessionId;
        $this->history = $history;
        $this->pendingSince ??= microtime(true);
        $this->registerShutdown();
    }

    /**
     * Whether $history has reached a boundary a crash must not lose: a reply
     * (assistant message) appended since the last call, or tool results landing
     * on the last message. A user's own message is not one — it waits for the
     * tick like any change, so submitting a turn stays out of update().
     * Text that only grows in place inside one reply is not a boundary either,
     * so a streaming reply is not re-encoded per chunk. Stateful by design: the
     * writer is the one object every call shares.
     *
     * @param list<Message> $history
     */
    public function atBoundary(array $history): bool
    {
        $last = $history === [] ? null : $history[array_key_last($history)];
        $shape = [count($history), $last === null ? 0 : count($last->toolResults)];
        $replyAppended = $last !== null && $last->role === Role::Assistant
            && ($this->lastShape === null || $shape[0] !== $this->lastShape[0]);
        $resultsLanded = $this->lastShape !== null && $shape[0] === $this->lastShape[0] && $shape[1] !== $this->lastShape[1];
        $this->lastShape = $shape;

        return $replyAppended || $resultsLanded;
    }

    /** How long the tick that writes a pending snapshot waits, in seconds. */
    public function delaySeconds(): float
    {
        return $this->delaySeconds;
    }

    /**
     * Write the pending snapshot now, if there is one. A failed save is
     * swallowed — the same best-effort contract the synchronous save had: a
     * full disk must not cost the user the turn. Safe to call at any time.
     */
    public function flush(): void
    {
        $this->pendingSince = null;

        if ($this->history === null || $this->store === null || $this->sessionId === null) {
            return;
        }

        $store = $this->store;
        $sessionId = $this->sessionId;
        $history = $this->history;
        $this->history = null;

        try {
            LoopBlame::during(LoopBlame::TRANSCRIPT_SAVE, static fn () => $store->saveTranscript($sessionId, $history));
        } catch (\Throwable) {
            // Best effort - see the doc-block.
        }
    }

    /** True while a snapshot is waiting to be written. */
    public function hasPending(): bool
    {
        return $this->history !== null;
    }

    /**
     * The other half of the shutdown hook. `bin/candy-code` discards the
     * model `Program::run()` returns, so the last Chat — and this object with
     * it — can be collected BEFORE shutdown functions run, and the weak hook
     * would then find nothing to flush. Same owner-pid rule as the hook.
     */
    public function __destruct()
    {
        if (getmypid() === $this->ownerPid) {
            $this->finish();
        }
    }

    /**
     * The process is ending: write what is pending, then drop the bodies the
     * last session's saves replaced
     * ({@see EnhancedSessionStore::collectReplacedBodies()}).
     */
    private function finish(): void
    {
        $this->flush();
        if ($this->store === null || $this->sessionId === null) {
            return;
        }
        try {
            $this->store->collectReplacedBodies($this->sessionId);
        } catch (\Throwable) {
            // Best effort, as the save is.
        }
        $this->store = null;
    }

    private function registerShutdown(): void
    {
        if ($this->shutdownRegistered) {
            return;
        }
        $this->shutdownRegistered = true;

        // Weak, so a test process that builds a thousand Chats does not keep
        // a thousand stores (and their PDO handles) alive until it exits.
        $self = \WeakReference::create($this);
        $owner = $this->ownerPid;
        register_shutdown_function(static function () use ($self, $owner): void {
            if (getmypid() !== $owner) {
                return;
            }
            $self->get()?->finish();
        });
    }
}
