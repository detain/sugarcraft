<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents\Live;

use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Role;

/**
 * How long the turn on screen has been working, and since when the model has
 * been silent: the two figures of the "assistant is thinking…" row.
 *
 * ONLY WORK COUNTS. The turn starts when its prompt is sent, on a clock read
 * at that moment: the registry's stored one stands still between turns, so a
 * start taken from it would charge the turn for the whole idle gap before
 * it. While the turn waits for the user ({@see TurnWait}) its time stands
 * still, and goes on where it stopped once the prompt is answered.
 *
 * ONLY THE MODEL IS SILENT. A turn waiting on a tool, a sub-agent or the user
 * expects nothing of the model, so there is no silence to measure then. It is
 * counted from the moment the model is the one to move again.
 *
 * ONE PER CHAT ({@see of()}), kept by the live inbox every clone of a Chat
 * shares, so two tabs with a turn each have a clock each. Deliberately
 * mutable, like {@see AgentLiveRegistry}: `Chat::update()` writes it through
 * {@see observe()}. The renderer calls that too, for a Chat that was built
 * with its turn already running and has had no update yet; it reads the
 * stored clock and nothing else.
 */
final class TurnClock
{
    /** @var \WeakMap<object, self>|null */
    private static ?\WeakMap $owned = null;

    private ?float $startedAt = null;

    private float $lastTokenAt = 0.0;

    private int $streamed = 0;

    private ?float $waitingSince = null;

    private TurnWait $wait = TurnWait::Model;

    private ?int $generation = null;

    private ?Message $prompt = null;

    private function __construct()
    {
    }

    /** The clock belonging to $owner, made on first ask and gone with it. */
    public static function of(object $owner): self
    {
        self::$owned ??= new \WeakMap();

        return self::$owned[$owner] ??= new self();
    }

    /**
     * Note where $chat's turn stands.
     *
     * @param int|null $generation the turn's generation, from `update()`; null
     *        from a render, which may not read the clock afresh
     */
    public function observe(Chat $chat, ?int $generation = null): void
    {
        if (!$chat->inFlight) {
            $this->startedAt = null;

            return;
        }

        $live = $chat->agentLive();
        $streamed = \strlen($chat->streamingText()) + \strlen($chat->reasoningText());
        if ($this->startedAt === null || $this->isNextPrompt($chat, $generation)) {
            if ($generation !== null) {
                $live->advance();
            }
            $this->startedAt = $this->lastTokenAt = $live->animatedNow();
            $this->waitingSince = null;
            $this->wait = TurnWait::of($chat);
            $this->streamed = $streamed;
            $this->generation = $generation;
            $this->prompt = self::prompt($chat);

            return;
        }

        $now = $live->animatedNow();
        $before = $this->wait;
        $this->wait = TurnWait::of($chat);
        if ($streamed !== $this->streamed || $before !== TurnWait::Model) {
            $this->streamed = $streamed;
            $this->lastTokenAt = $now;
        }
        if ($this->wait === TurnWait::User) {
            $this->waitingSince ??= $now;
        } elseif ($this->waitingSince !== null) {
            $this->startedAt += $now - $this->waitingSince;
            $this->waitingSince = null;
        }
    }

    /** When the turn started, moved on by every wait for the user; null with no turn. */
    public function startedAt(): ?float
    {
        return $this->startedAt;
    }

    /**
     * Since when the turn has waited for the model without a word from it;
     * null with no turn, or while the turn waits for something else.
     */
    public function silentSince(): ?float
    {
        return $this->startedAt === null || $this->wait !== TurnWait::Model ? null : $this->lastTokenAt;
    }

    /** What the turn waited for when last looked at. */
    public function wait(): TurnWait
    {
        return $this->wait;
    }

    /**
     * Whether $chat went straight from one prompt to the next, as a queued
     * message does. A tool step moves the generation too, but answers the
     * same prompt.
     */
    private function isNextPrompt(Chat $chat, ?int $generation): bool
    {
        if ($generation === null || $generation === $this->generation) {
            return false;
        }
        $this->generation = $generation;

        return self::prompt($chat) !== $this->prompt;
    }

    private static function prompt(Chat $chat): ?Message
    {
        for ($i = \count($chat->history) - 1; $i >= 0; --$i) {
            $message = $chat->history[$i];
            if ($message->role === Role::User && !$message->uiOnly) {
                return $message;
            }
        }

        return null;
    }
}
