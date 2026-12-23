<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Attachment;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionMode;

/**
 * One entry of {@see SessionHost}'s queue: a submission that arrived while a
 * turn was running and still has to go out, or still has to be accounted for.
 *
 * WHY MORE THAN A STRING. The queue used to hold bare text, so two things a
 * headless sender asked for could not wait in it:
 *
 * - **attachments** — images and documents ride only a prompt that starts a
 *   turn, so an `interrupt` that carried them used to stop the running turn
 *   to send them now. They wait here instead and go out at the settle.
 * - **the steer receipt** — a steer is also held here (never lost if the turn
 *   ends before reading it). Whether the turn read it is answered by the
 *   delivery receipt the turn's token recorded under {@see $steerId}, by id,
 *   so two identical steers, one read, leave exactly one to send.
 *
 * The token reference is the one mutable thing read through this value: its
 * receipts are final once the turn settled, which is when the queue is read.
 */
final class QueuedSubmission
{
    /**
     * @param list<Attachment> $attachments
     */
    private function __construct(
        public readonly string $text,
        public readonly array $attachments,
        public readonly bool $resolveMentions,
        public readonly ?string $steerId,
        private readonly ?CancellationSource $steeredInto,
        /** The id the session's queue frames name this entry by, minted by the admission that held it (ccweb-parity-002); null for a coalesced announcement, which is a new prompt folded from several that were named. */
        public readonly ?string $queueId = null,
        /** Whether the harness wrote the text ({@see SubmitOptions}). */
        public readonly bool $notice = false,
        /** Whether the transcript already says that the turn read this entry ({@see noteDeliveries()}). */
        private readonly bool $noted = false,
        /** The key its sender gave it (`session.send {idempotencyKey}`), or null. */
        public readonly ?string $sendKey = null,
        /** The strictest mode the turn it starts may run in ({@see SubmitOptions}). */
        public readonly ?PermissionMode $modeCeiling = null,
        /** What the sender of a chat's text may answer ({@see SubmitOptions}). */
        public readonly ?ChatApproval $approval = null,
        /** For whom it waits in a guarded session ({@see SubmitOptions}). */
        public readonly ?string $authorizationId = null,
    ) {
    }

    /** A follow-up of $text, sent as typed when the running turn ends. */
    public static function new(string $text): self
    {
        return new self($text, [], true, null, null);
    }

    /** $text held with everything its sender asked for, so that it goes out later as it would have now. */
    public static function of(string $text, SubmitOptions $options): self
    {
        return self::new($text)->mutate([
            'attachments' => $options->attachments,
            'resolveMentions' => $options->resolveMentions,
            'notice' => $options->notice,
            'sendKey' => $options->idempotencyKey,
            'modeCeiling' => $options->modeCeiling,
            'approval' => $options->approval,
            'authorizationId' => $options->authorizationId,
        ]);
    }

    /**
     * A copy carrying $attachments to the prompt it sends.
     *
     * @param list<Attachment> $attachments
     */
    public function withAttachments(array $attachments): self
    {
        return $this->mutate(['attachments' => array_values($attachments)]);
    }

    /** A copy that does (true) or does not (false) attach its text's mentions when sent. */
    public function withResolveMentions(bool $resolve): self
    {
        return $this->mutate(['resolveMentions' => $resolve]);
    }

    /** A copy whose text is (true) or is not (false) a report the harness wrote. */
    public function withNotice(bool $notice): self
    {
        return $this->mutate(['notice' => $notice]);
    }

    /** A copy recording that its text was steered into $turn under $steerId. */
    public function withSteer(CancellationSource $turn, string $steerId): self
    {
        return $this->mutate(['steerId' => $steerId, 'steeredInto' => $turn]);
    }

    /** A copy carrying $queueId — the id `turn.queued` names this entry by, and the only handle `session.dequeue` has on it. */
    public function withQueueId(string $queueId): self
    {
        return $this->mutate(['queueId' => $queueId]);
    }

    /** A copy its sender will ask for by $key. */
    public function withSendKey(?string $key): self
    {
        return $this->mutate(['sendKey' => $key]);
    }

    /** The key of an entry the turn has read and the transcript does not say so yet. */
    public function unnotedKey(): ?string
    {
        return $this->noted || $this->deliveredAtStep() === null ? null : $this->sendKey;
    }

    /** The step at which the turn read this entry's steer, or null when it never did. */
    public function deliveredAtStep(): ?int
    {
        if ($this->steerId === null || $this->steeredInto === null) {
            return null;
        }

        return $this->steeredInto->acknowledgedSteers()[$this->steerId] ?? null;
    }

    /**
     * $queue without the entries the turn has read since the last look, and the
     * rows that say it did, in the TUI's words: the user's whole message where
     * it landed, or that a background result did. One that still has its
     * attachments to send stays queued, marked, so it is said once.
     *
     * UI-only rows: the model already has the text. Without them the message
     * would leave the queue and appear nowhere, live or after a reload.
     *
     * @param list<self> $queue
     * @return array{0: list<self>, 1: list<Message>}
     */
    public static function noteDeliveries(array $queue): array
    {
        $kept = [];
        $rows = [];
        foreach ($queue as $entry) {
            $step = $entry->noted ? null : $entry->deliveredAtStep();
            if (!$entry->isSpent()) {
                $kept[] = $step === null ? $entry : $entry->mutate(['noted' => true]);
            }
            if ($step === null) {
                continue;
            }
            $rows[] = Message::user($entry->isAnnouncement()
                ? Lang::t('chat.background.delivered', ['step' => $step])
                : Lang::t('host.turn.steered', ['step' => $step, 'text' => $entry->text]))->withUiOnly();
        }

        return [$kept, $rows];
    }

    /** Whether the server wrote this entry itself, to hand over a settled background result. */
    private function isAnnouncement(): bool
    {
        return !$this->resolveMentions && BackgroundSession::isAnnouncement($this->text);
    }

    /**
     * Whether nothing of this entry is left to send: the turn read its text
     * and it carried no attachments.
     */
    public function isSpent(): bool
    {
        return $this->attachments === [] && $this->deliveredAtStep() !== null;
    }

    /**
     * What this entry sends at the settle, as [text, options]: the whole
     * message when the turn never read it; when it did, only the attachments,
     * under a short line naming the message they belong to ($caption).
     * Null when nothing is left to send ({@see isSpent()}).
     *
     * @param \Closure(string): string $caption builds the line from the text the turn already read
     *
     * @return array{0: string, 1: SubmitOptions}|null
     */
    public function release(\Closure $caption): ?array
    {
        if ($this->isSpent()) {
            return null;
        }
        $options = SubmitOptions::new()
            ->withAttachments($this->attachments)
            ->withModeCeiling($this->modeCeiling)
            ->withApproval($this->approval)
            ->withAuthorization($this->authorizationId);
        if ($this->deliveredAtStep() === null) {
            return [$this->text, $options->withResolveMentions($this->resolveMentions)->withNotice($this->notice)->withIdempotencyKey($this->sendKey)];
        }

        // The text already reached the model; the caption is harness-written,
        // so its words are never read for mentions.
        return [$caption($this->text), $options->withResolveMentions(false)];
    }

    /**
     * $queue with every settled-background-result submission the turn never
     * read folded into ONE at the first one's place, so a settle that finds
     * several waiting starts one turn that carries them all, not one turn
     * each (the TUI's {@see \SugarCraft\Code\Chat\QueuedPrompt::coalesceAnnouncements()}).
     * Only text the server wrote itself qualifies: no attachments, mentions
     * left as text, and a background report's header.
     *
     * @param list<self> $queue
     * @return list<self>
     */
    public static function coalesceAnnouncements(array $queue): array
    {
        $at = null;
        $texts = [];
        $kept = [];
        foreach ($queue as $entry) {
            // One turn has one ceiling: an entry with its own is sent on its own. One
            // from a chat is somebody's text, whatever it looks like.
            if ($entry->attachments !== [] || $entry->modeCeiling !== null || $entry->approval !== null || $entry->authorizationId !== null || $entry->deliveredAtStep() !== null || !$entry->isAnnouncement()) {
                $kept[] = $entry;
                continue;
            }
            $at ??= \count($kept);
            $texts[] = $entry->text;
            $kept[] = null;
        }
        if (\count($texts) < 2) {
            return $queue;
        }
        $kept[$at] = self::new(implode("\n\n", $texts))->withResolveMentions(false)->withNotice(true);

        return array_values(array_filter($kept, static fn (?self $e): bool => $e !== null));
    }

    /** @param array<string, mixed> $changes */
    private function mutate(array $changes): self
    {
        $state = [
            'text' => $this->text,
            'attachments' => $this->attachments,
            'resolveMentions' => $this->resolveMentions,
            'steerId' => $this->steerId,
            'steeredInto' => $this->steeredInto,
            'queueId' => $this->queueId,
            'notice' => $this->notice,
            'noted' => $this->noted,
            'sendKey' => $this->sendKey,
            'modeCeiling' => $this->modeCeiling,
            'approval' => $this->approval,
            'authorizationId' => $this->authorizationId,
            ...$changes,
        ];

        return new self(
            (string) $state['text'],
            $state['attachments'],
            (bool) $state['resolveMentions'],
            $state['steerId'] === null ? null : (string) $state['steerId'],
            $state['steeredInto'],
            $state['queueId'] === null ? null : (string) $state['queueId'],
            (bool) $state['notice'],
            (bool) $state['noted'],
            $state['sendKey'] === null ? null : (string) $state['sendKey'],
            $state['modeCeiling'],
            $state['approval'],
            $state['authorizationId'],
        );
    }
}
