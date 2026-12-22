<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol;

use SugarCraft\Code\Host\SessionEvent;

/**
 * What only the events of the running turn say about it: when it started, the
 * step it is on, how full that step's request was, and the reply and reasoning
 * streamed so far. None of it is in the saved rows, which hold only the turn's
 * tool calls, so a client that loads the session mid-turn has to be told
 * ({@see facts()}); one that was already following worked it out from the same
 * events.
 *
 * MUTABLE ON PURPOSE: the live half of one session's {@see SessionFeed}.
 */
final class TurnInFlight
{
    /** Most bytes of the reply, of the reasoning and of all earlier steps kept, so the snapshot carrying them stays within one frame. */
    public const MAX_TEXT_BYTES = 262_144;

    /** Most bytes kept of the text, and of the reasoning, ahead of one tool call; all of them together stay within {@see MAX_TEXT_BYTES}. */
    public const MAX_STEP_BYTES = 65_536;

    /** The delta types and the suffix of the part each streams into. */
    private const PARTS = [SessionEvent::ASSISTANT_DELTA => ':text', SessionEvent::REASONING_DELTA => ':reasoning'];

    /** @var array<string, int> delta type => bytes streamed into the current part */
    private array $offsets = [];

    /** @var array<string, string> delta type => what streamed since the last row a client froze it into */
    private array $texts = [];

    /** @var array<string, true> the delta types whose text lost its start to stay within {@see MAX_TEXT_BYTES} */
    private array $cut = [];

    /** @var list<array{toolCallId: string, offset: int, text: string, reasoning: string}> what streamed ahead of a tool call, in order */
    private array $steps = [];

    private ?string $turnId = null;

    private ?int $startedAt = null;

    private bool $stopping = false;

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
                $this->steps = [];
                $this->stopping = false;
                $this->forgetText();
                break;

            case SessionEvent::TURN_STOPPING:
                $this->stopping = true;
                break;

            case SessionEvent::SESSION_STATUS:
                // A workflow run has no turn whose end is told.
                if (($event->data['status'] ?? null) === SessionFeed::STATUS_IDLE) {
                    $this->stopping = false;
                }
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
            case SessionEvent::REASONING_DELTA:
                $this->turnId = $event->turnId ?? $this->turnId;
                $text = ($this->texts[$event->type] ?? '') . (string) ($event->data['text'] ?? '');
                // At twice the cap, so a long reply is not copied per delta.
                if (\strlen($text) > 2 * self::MAX_TEXT_BYTES) {
                    $text = \substr($text, -self::MAX_TEXT_BYTES);
                    $this->cut[$event->type] = true;
                }
                $this->texts[$event->type] = $text;
                break;

            case SessionEvent::TOOL_STARTED:
                // A client freezes the text streamed so far into a row at a
                // tool call and lands the reply as one: what streams next
                // starts after either, never repeating what is already a row.
                $this->freeze((string) ($event->data['toolCallId'] ?? ''));
                $this->forgetText();
                break;

            case SessionEvent::ASSISTANT_COMPLETED:
                $this->forgetText();
                break;

            case SessionEvent::TURN_COMPLETED:
                $this->startedAt = null;
                $this->stopping = false;
                $this->step = [];
                $this->steps = [];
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
            'partId' => ($delta->turnId ?? 'turn') . self::PARTS[$delta->type],
            'offset' => $offset,
        ];
    }

    public function turnId(): ?string
    {
        return $this->turnId;
    }

    /**
     * The last $bytes of the reply (or of the $type part) since its last row,
     * starting on a character boundary, with the part and the byte `offset` it
     * starts at.
     *
     * @return array{partId: string, offset: int, text: string}
     */
    public function tail(int $bytes, string $type = SessionEvent::ASSISTANT_DELTA): array
    {
        $text = self::lastBytes($this->texts[$type] ?? '', $bytes);

        return [
            'partId' => ($this->turnId ?? 'turn') . self::PARTS[$type],
            'offset' => \max(0, ($this->offsets[$type] ?? 0) - \strlen($text)),
            'text' => $text,
        ];
    }

    /**
     * The snapshot fields of the turn in flight; none while no turn is, but
     * for `stopping` while a workflow run was asked to stop.
     *
     * `live` is present once the reply has streamed anything, with an empty
     * text right after a tool call: its offset is what lets the next delta
     * continue the part instead of reading as a gap. `reasoning` is the same
     * for the thinking. `steps` is what streamed ahead of each tool call.
     *
     * @return array<string, mixed>
     */
    public function facts(): array
    {
        if ($this->startedAt === null) {
            return $this->stopping ? ['stopping' => true] : [];
        }
        $facts = ['turnStartedAt' => $this->startedAt] + $this->step;
        if ($this->stopping) {
            $facts['stopping'] = true;
        }
        foreach ([SessionEvent::ASSISTANT_DELTA => 'live', SessionEvent::REASONING_DELTA => 'reasoning'] as $type => $field) {
            if (($this->offsets[$type] ?? 0) === 0) {
                continue;
            }
            $facts[$field] = $this->tail(self::MAX_TEXT_BYTES, $type);
            if (isset($this->cut[$type]) || \strlen($this->texts[$type] ?? '') > self::MAX_TEXT_BYTES) {
                $facts[$field]['truncated'] = true;
            }
        }
        if ($this->steps !== []) {
            $facts['steps'] = $this->steps;
        }

        return $facts;
    }

    /** Keep what streamed ahead of the tool call $toolCallId, and of all steps no more than fits the snapshot. */
    private function freeze(string $toolCallId): void
    {
        $text = $this->texts[SessionEvent::ASSISTANT_DELTA] ?? '';
        $reasoning = $this->texts[SessionEvent::REASONING_DELTA] ?? '';
        if (\trim($text) === '' && \trim($reasoning) === '') {
            return;
        }
        ['offset' => $offset, 'text' => $text] = $this->tail(self::MAX_STEP_BYTES);
        $this->steps[] = [
            'toolCallId' => $toolCallId,
            'offset' => $offset,
            'text' => $text,
            'reasoning' => self::lastBytes($reasoning, self::MAX_STEP_BYTES),
        ];
        $held = 0;
        foreach (\array_reverse($this->steps, true) as $index => $step) {
            $held += \strlen($step['text']) + \strlen($step['reasoning']);
            if ($held > self::MAX_TEXT_BYTES) {
                $this->steps = \array_slice($this->steps, $index + 1);
                break;
            }
        }
    }

    /** The end of $text, at most $bytes of it and starting on a character. */
    private static function lastBytes(string $text, int $bytes): string
    {
        // The byte cut may split a character: drop its continuation bytes.
        return \strlen($text) > $bytes ? (string) \preg_replace('/^[\x80-\xBF]+/', '', \substr($text, -$bytes)) : $text;
    }

    private function forgetText(): void
    {
        $this->texts = [];
        $this->cut = [];
    }
}
