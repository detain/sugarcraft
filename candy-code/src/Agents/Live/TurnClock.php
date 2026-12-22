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
 * it. While a prompt waits for the user's answer both figures stand still,
 * and go on where they stopped once it is answered.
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
            $this->streamed = $streamed;
            $this->generation = $generation;
            $this->prompt = self::prompt($chat);

            return;
        }

        $now = $live->animatedNow();
        if ($streamed !== $this->streamed) {
            $this->streamed = $streamed;
            $this->lastTokenAt = $now;
        }
        if ($chat->pendingPermission() !== null) {
            $this->waitingSince ??= $now;
        } elseif ($this->waitingSince !== null) {
            $waited = $now - $this->waitingSince;
            $this->startedAt += $waited;
            $this->lastTokenAt = min($now, $this->lastTokenAt + $waited);
            $this->waitingSince = null;
        }
    }

    /** When the turn started, moved on by every wait for the user; null with no turn. */
    public function startedAt(): ?float
    {
        return $this->startedAt;
    }

    /** When the model last wrote anything, moved on by every wait for the user; null with no turn. */
    public function lastTokenAt(): ?float
    {
        return $this->startedAt === null ? null : $this->lastTokenAt;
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
