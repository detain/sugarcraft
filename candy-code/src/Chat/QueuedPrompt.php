<?php

declare(strict_types=1);

namespace SugarCraft\Code\Chat;

/**
 * One entry of Chat's prompt queue: text the user sent while a turn was
 * running, with what it needs to be shown and released correctly.
 *
 * The queue still accepts a bare string (the `/loop`, `/bg` and session-mail
 * doors enqueue text, and so do tests): {@see of()} reads one as a plain
 * follow-up, so every entry is one of these by the time anything inspects it.
 *
 * - {@see $kind}: a follow-up waits for the turn to end; a steer rides into
 *   the running turn; a command (`/compact`, a prompt command) runs at the
 *   next idle boundary. The outbox labels each one by it.
 * - {@see $steerId}: the id the turn's handle answered the steer with, so
 *   its delivery receipt is matched by id, never by bytes — two identical
 *   steers, one delivered, leave one pending.
 * - {@see $deliveredAtStep}: set once that receipt is read. The entry then
 *   leaves the outbox and the status-bar count, and stays on the queue only
 *   so the settle can account for the turn's `[steering]` row.
 * - {@see $fromPaste}: the text came from an expanded paste chip, so its
 *   release must not read a leading `#` or `!` as typed (C-paste).
 */
final class QueuedPrompt
{
    public const FOLLOWUP = 'followup';
    public const STEER = 'steer';
    public const COMMAND = 'command';

    private function __construct(
        public readonly string $text,
        public readonly string $kind,
        public readonly ?string $steerId,
        public readonly bool $fromPaste,
        public readonly ?int $deliveredAtStep,
    ) {
    }

    /** A follow-up of $text, released when the running turn ends. */
    public static function new(string $text): self
    {
        return new self($text, self::FOLLOWUP, null, false, null);
    }

    /** $entry as an entry: a bare string is a plain follow-up. */
    public static function of(string|self $entry): self
    {
        return $entry instanceof self ? $entry : self::new($entry);
    }

    /** The text of $entry, whichever shape it is held in. */
    public static function textOf(string|self $entry): string
    {
        return $entry instanceof self ? $entry->text : $entry;
    }

    public function withKind(string $kind): self
    {
        return $this->mutate(['kind' => $kind]);
    }

    /** A steer the running turn accepted under $steerId. */
    public function withSteerId(string $steerId): self
    {
        return $this->mutate(['kind' => self::STEER, 'steerId' => $steerId]);
    }

    public function withFromPaste(bool $fromPaste): self
    {
        return $this->mutate(['fromPaste' => $fromPaste]);
    }

    public function withDeliveredAtStep(int $step): self
    {
        return $this->mutate(['deliveredAtStep' => $step]);
    }

    /** Whether the running turn has read this entry (its receipt came back). */
    public function delivered(): bool
    {
        return $this->deliveredAtStep !== null;
    }

    /** @param array<string, mixed> $changes */
    private function mutate(array $changes): self
    {
        $state = [
            'text' => $this->text,
            'kind' => $this->kind,
            'steerId' => $this->steerId,
            'fromPaste' => $this->fromPaste,
            'deliveredAtStep' => $this->deliveredAtStep,
            ...$changes,
        ];

        return new self(
            (string) $state['text'],
            (string) $state['kind'],
            $state['steerId'] === null ? null : (string) $state['steerId'],
            (bool) $state['fromPaste'],
            $state['deliveredAtStep'] === null ? null : (int) $state['deliveredAtStep'],
        );
    }
}
