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
 * - {@see $backgroundResultId}: settled background results the poll also
 *   left for the running turn ({@see \SugarCraft\Code\Backend\BackgroundResultInbox}).
 *   The settle withdraws whatever the turn never took and sends it, and
 *   drops the entry when the turn read it, so it goes out exactly once.
 * - {@see $announcedSessionIds}: the background sessions whose settled
 *   results this entry carries. Their index records keep each result until
 *   the entry goes out, so a host that dies with it still queued leaves it for
 *   the next launch ({@see \SugarCraft\Code\Background\SettledRecord}).
 * - {@see $announcement}: the entry carries settled background results. All
 *   such entries still waiting when a turn ends go out together as ONE turn
 *   ({@see coalesceAnnouncements()}), not one turn each.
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
        public readonly ?string $backgroundResultId = null,
        /** @var list<string> */
        public readonly array $announcedSessionIds = [],
        public readonly bool $announcement = false,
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

    /** Background results also posted to the running turn's inbox under $id. */
    public function withBackgroundResultId(string $id): self
    {
        return $this->mutate(['backgroundResultId' => $id]);
    }

    /** An entry of settled background results $text, sent together with every other one still waiting. */
    public static function announcement(string $text): self
    {
        return self::new($text)->withAnnouncement(true);
    }

    public function withAnnouncement(bool $announcement): self
    {
        return $this->mutate(['announcement' => $announcement]);
    }

    /**
     * $queue with every announcement still to be sent (not left in a running
     * turn's inbox, not read by one) folded into ONE entry at the first
     * one's place: its texts joined in order, its sessions united. A settle
     * that finds several background results waiting then starts one turn
     * that carries them all, instead of one turn per result.
     *
     * @param list<string|self> $queue
     * @return list<string|self>
     */
    public static function coalesceAnnouncements(array $queue): array
    {
        $at = null;
        $texts = [];
        $sessionIds = [];
        $kept = [];
        foreach ($queue as $raw) {
            $entry = self::of($raw);
            if (!$entry->announcement || $entry->backgroundResultId !== null || $entry->delivered()) {
                $kept[] = $raw;
                continue;
            }
            $at ??= \count($kept);
            $texts[] = $entry->text;
            $sessionIds = [...$sessionIds, ...$entry->announcedSessionIds];
            $kept[] = null;
        }
        if (\count($texts) < 2) {
            return $queue;
        }
        $kept[$at] = self::announcement(implode("\n\n", $texts))->withAnnouncedSessionIds(array_values(array_unique($sessionIds)));

        return array_values(array_filter($kept, static fn (string|self|null $e): bool => $e !== null));
    }

    /** @param list<string> $sessionIds the background sessions whose results this entry carries */
    public function withAnnouncedSessionIds(array $sessionIds): self
    {
        return $this->mutate(['announcedSessionIds' => array_values($sessionIds)]);
    }

    public function withFromPaste(bool $fromPaste): self
    {
        return $this->mutate(['fromPaste' => $fromPaste]);
    }

    public function withDeliveredAtStep(int $step): self
    {
        return $this->mutate(['deliveredAtStep' => $step]);
    }

    /** Whether the running turn has read this entry (its receipt came back, or it took the background result). */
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
            'backgroundResultId' => $this->backgroundResultId,
            'announcedSessionIds' => $this->announcedSessionIds,
            'announcement' => $this->announcement,
            ...$changes,
        ];

        return new self(
            (string) $state['text'],
            (string) $state['kind'],
            $state['steerId'] === null ? null : (string) $state['steerId'],
            (bool) $state['fromPaste'],
            $state['deliveredAtStep'] === null ? null : (int) $state['deliveredAtStep'],
            $state['backgroundResultId'] === null ? null : (string) $state['backgroundResultId'],
            array_values(array_map('strval', (array) $state['announcedSessionIds'])),
            (bool) $state['announcement'],
        );
    }
}
