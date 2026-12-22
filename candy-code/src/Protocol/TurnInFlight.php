<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol;

use SugarCraft\Code\Host\SessionEvent;

/**
 * What only the events of the running turn say about it: when it started, the
 * step it is on, how full that step's request was, and the reply streamed so
 * far. None of it is in the saved rows, so a client that loads the session
 * mid-turn has to be told ({@see facts()}); one that was already following
 * worked it out from the same events.
 *
 * MUTABLE ON PURPOSE: the live half of one session's {@see SessionFeed}.
 */
final class TurnInFlight
{
    /** Most bytes of the reply kept, so the snapshot carrying them stays within one frame. */
    public const MAX_TEXT_BYTES = 262_144;

    /** @var array<string, int> delta type => bytes streamed into the current part */
    private array $offsets = [];

    /** The reply since the last row a client froze it into. */
    private string $text = '';

    /** Whether the start of {@see $text} was dropped to stay within {@see MAX_TEXT_BYTES}. */
    private bool $cut = false;

    private ?string $turnId = null;

    private ?int $startedAt = null;

    /** @var array<string, int> the snapshot fields the last step event set */
    private array $step = [];

    private function __construct()
    {
    }

    public static function new(): self
    {
        return new self();
    }

    /** Take in one event, after its {@see place()} for a delta. */
    public function hear(SessionEvent $event): void
    {
        switch ($event->type) {
            case SessionEvent::TURN_STARTED:
                $this->offsets = [];
                $this->step = [];
                $this->turnId = $event->turnId;
                $this->startedAt = $event->ts;
                $this->forgetText();
                break;

            case SessionEvent::TURN_STEP:
                $context = \is_array($event->data['context'] ?? null) ? $event->data['context'] : [];
                $this->step = \array_filter([
                    'step' => $event->data['step'] ?? null,
                    'maxSteps' => $event->data['maxSteps'] ?? null,
                    'contextTokens' => $context['tokens'] ?? null,
                    'contextWindow' => $context['window'] ?? null,
                ], \is_int(...));
                break;

            case SessionEvent::ASSISTANT_DELTA:
                $this->turnId = $event->turnId ?? $this->turnId;
                $this->text .= (string) ($event->data['text'] ?? '');
                // At twice the cap, so a long reply is not copied per delta.
                if (\strlen($this->text) > 2 * self::MAX_TEXT_BYTES) {
                    $this->text = \substr($this->text, -self::MAX_TEXT_BYTES);
                    $this->cut = true;
                }
                break;

            case SessionEvent::ASSISTANT_COMPLETED:
            case SessionEvent::TOOL_STARTED:
                // A client freezes the text streamed so far into a row at a
                // tool call and lands the reply as one: what streams next
                // starts after either, never repeating what is already a row.
                $this->forgetText();
                break;

            case SessionEvent::TURN_COMPLETED:
                $this->startedAt = null;
                $this->step = [];
                $this->forgetText();
                break;
        }
    }

    /**
     * The part a delta belongs to and the byte offset it starts at, which is
     * how a client spots a dropped one.
     *
     * @return array{partId: string, offset: int}
     */
    public function place(SessionEvent $delta): array
    {
        $offset = $this->offsets[$delta->type] ?? 0;
        $this->offsets[$delta->type] = $offset + \strlen((string) ($delta->data['text'] ?? ''));

        return [
            'partId' => ($delta->turnId ?? 'turn') . ($delta->type === SessionEvent::REASONING_DELTA ? ':reasoning' : ':text'),
            'offset' => $offset,
        ];
    }

    public function turnId(): ?string
    {
        return $this->turnId;
    }

    /**
     * The last $bytes of the reply since its last row, starting on a character
     * boundary, with the part and the byte `offset` it starts at.
     *
     * @return array{partId: string, offset: int, text: string}
     */
    public function tail(int $bytes): array
    {
        $text = $this->text;
        if (\strlen($text) > $bytes) {
            // The byte cut may split a character: drop its continuation bytes.
            $text = (string) \preg_replace('/^[\x80-\xBF]+/', '', \substr($text, -$bytes));
        }

        return [
            'partId' => ($this->turnId ?? 'turn') . ':text',
            'offset' => \max(0, ($this->offsets[SessionEvent::ASSISTANT_DELTA] ?? 0) - \strlen($text)),
            'text' => $text,
        ];
    }

    /**
     * The snapshot fields of the turn in flight; none while no turn is.
     *
     * `live` is present once the reply has streamed anything, with an empty
     * text right after a tool call: its offset is what lets the next delta
     * continue the part instead of reading as a gap.
     *
     * @return array<string, mixed>
     */
    public function facts(): array
    {
        if ($this->startedAt === null) {
            return [];
        }
        $facts = ['turnStartedAt' => $this->startedAt] + $this->step;
        if (($this->offsets[SessionEvent::ASSISTANT_DELTA] ?? 0) > 0) {
            $facts['live'] = $this->tail(self::MAX_TEXT_BYTES);
            if ($this->cut || \strlen($this->text) > self::MAX_TEXT_BYTES) {
                $facts['live']['truncated'] = true;
            }
        }

        return $facts;
    }

    private function forgetText(): void
    {
        $this->text = '';
        $this->cut = false;
    }
}
