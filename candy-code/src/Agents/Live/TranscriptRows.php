<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents\Live;

use SugarCraft\Code\Host\TranscriptProjector;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\ToolResult;

/**
 * A run's log items as transcript rows, projected one item at a time, so a
 * view that tails the log pays for what the log gained and not for all of it.
 *
 * ROWS KEEP THEIR IDENTITY. {@see with()} appends rows and replaces only the
 * one an item completes: a call's placeholder by its result, a text by the
 * same text with its continuation, a row by itself with the thought that goes
 * on. Every other {@see Message} is the object it was, which is what the
 * renderer's block cache recognizes a row by.
 *
 * The order the items come in decides the rows, not how they were batched:
 * {@see AgentTranscriptTail::messages()} is one batch of all of them.
 *
 * BOUNDED, for a view: {@see limitedTo()} lets go of the oldest rows past a
 * limit and says so in a first row that names the log. It lets go of a
 * quarter at a time, because every row below a lost one has to be laid out
 * again.
 *
 * A value: every method that changes something answers with a new instance.
 */
final class TranscriptRows
{
    /** @var list<Message> */
    private array $rows = [];

    /** @var array<string, int> a started call's id => its placeholder's row */
    private array $open = [];

    /** The thought no row carries yet. */
    private string $thought = '';

    /** {@see $thought} as the last row, for as long as nothing followed it. */
    private ?Message $tail = null;

    /**
     * The last item of each kind that a `cont` item can go on with: its raw
     * text, its time, and the row it is in (null: none). A thought also has what was
     * thought before it, for the row that carries both.
     *
     * @var array<string, array{raw: string, at: ?int, row: ?int, before: string}>
     */
    private array $last = [];

    /** @var array<string, true> ids of the messages the run has read */
    private array $delivered = [];

    private ?int $max = null;

    private string $log = '';

    private int $dropped = 0;

    private ?Message $notice = null;

    private function __construct()
    {
    }

    public static function none(): self
    {
        return new self();
    }

    /**
     * Keep at most $max rows; the row that says older ones are gone names
     * $log, the way the user is to read the path.
     */
    public function limitedTo(int $max, string $log): self
    {
        $next = clone $this;
        $next->max = max(4, $max);
        $next->log = $log;
        $next->trim();

        return $next;
    }

    /**
     * These rows with $items added, in the order the log has them.
     *
     * @param list<array<string, mixed>> $items decoded log items ({@see AgentTranscriptTail::next()})
     */
    public function with(array $items): self
    {
        if ($items === []) {
            return $this;
        }
        $next = clone $this;
        $next->tail = null;
        foreach (self::joined($items) as $item) {
            $next->add($item);
        }
        $next->trim();
        if ($next->thought !== '') {
            $next->tail = Message::assistant('', null, $next->thought);
        }

        return $next;
    }

    /** @return list<Message> */
    public function rows(): array
    {
        $rows = $this->tail === null ? $this->rows : [...$this->rows, $this->tail];

        return $this->notice === null ? $rows : [$this->notice, ...$rows];
    }

    /** Whether the run has read message $msgId. */
    public function delivered(string $msgId): bool
    {
        return isset($this->delivered[$msgId]);
    }

    /** How many of the oldest rows were let go of. */
    public function dropped(): int
    {
        return $this->dropped;
    }

    /** @param array<string, mixed> $item */
    private function add(array $item): void
    {
        $type = (string) $item['t'];
        $at = \is_float($item['ts'] ?? null) || \is_int($item['ts'] ?? null) ? (int) $item['ts'] : null;
        $raw = \is_scalar($item['text'] ?? null) ? (string) $item['text'] : '';
        $goesOn = ($item['cont'] ?? null) === true ? $this->last[$type] ?? null : null;
        if ($goesOn !== null) {
            // Cleaned again as one text: a role marker cut in two by a flush
            // would get past the cleaning in halves.
            $raw = $goesOn['raw'] . $raw;
            $at = $goesOn['at'];
        }

        switch ($type) {
            case SubAgentTranscriptLog::T_THINKING:
                $this->think($raw, $at, $goesOn);
                break;
            case SubAgentTranscriptLog::T_USER:
            case SubAgentTranscriptLog::T_INBOX:
                if (\is_string($item['msgId'] ?? null)) {
                    $this->delivered[$item['msgId']] = true;
                }
                $this->say($type, $raw, $at, $goesOn);
                break;
            case SubAgentTranscriptLog::T_ASSISTANT:
                $this->say($type, $raw, $at, $goesOn);
                break;
            case SubAgentTranscriptLog::T_TOOL_CALL:
                $this->call($item, $at);
                break;
            case SubAgentTranscriptLog::T_TOOL_RESULT:
                $this->result($item);
                break;
            case SubAgentTranscriptLog::T_STATUS:
                $error = self::field($item, 'error', '');
                $this->rows[] = Message::notice(
                    'Sub-agent ' . self::field($item, 'outcome', self::field($item, 'status', 'finished'))
                    . ($error === '' ? '' : ': ' . $error),
                    $at,
                );
                break;
        }
    }

    /** @param array{raw: string, at: ?int, row: ?int, before: string}|null $goesOn */
    private function think(string $raw, ?int $at, ?array $goesOn): void
    {
        $before = $goesOn === null ? $this->thought : $goesOn['before'];
        $row = $goesOn['row'] ?? null;
        $text = AgentTranscriptTail::clean($raw);
        $whole = $before === '' ? $text : $before . "\n" . $text;
        if ($row !== null) {
            // The run was already past this thought when it went on with it.
            $this->rows[$row] = $this->rows[$row]->withReasoning($whole);
        } else {
            $this->thought = $whole;
        }
        $this->last[SubAgentTranscriptLog::T_THINKING] = ['raw' => $raw, 'at' => $at, 'row' => $row, 'before' => $before];
    }

    /** @param array{raw: string, at: ?int, row: ?int, before: string}|null $goesOn */
    private function say(string $type, string $raw, ?int $at, ?array $goesOn): void
    {
        $text = AgentTranscriptTail::clean($raw);
        $user = $type !== SubAgentTranscriptLog::T_ASSISTANT;
        $row = $goesOn['row'] ?? null;
        if ($row !== null) {
            $this->rows[$row] = $user ? Message::user($text, $at) : Message::assistant($text, $at, $this->rows[$row]->reasoning);
        } elseif ($text !== '' || (!$user && $this->thought !== '')) {
            $row = \count($this->rows);
            $this->rows[] = $user ? Message::user($text, $at) : Message::assistant($text, $at, $this->thoughtFor($row));
        }
        $this->last[$type] = ['raw' => $raw, 'at' => $at, 'row' => $row, 'before' => ''];
    }

    /** @param array<string, mixed> $item */
    private function call(array $item, ?int $at): void
    {
        $callId = self::field($item, 'callId', '');
        $args = \is_array($item['args'] ?? null) ? self::cleanArgs($item['args']) : [];
        $row = \count($this->rows);
        $placeholder = Message::toolRunning(new ToolCall(self::field($item, 'tool', '?'), $args, $callId === '' ? null : $callId), $at);
        $thought = $this->thoughtFor($row);
        $this->rows[] = $thought === null ? $placeholder : $placeholder->withReasoning($thought);
        $this->open[(string) $placeholder->pendingToolCallId] = $row;
    }

    /** @param array<string, mixed> $item */
    private function result(array $item): void
    {
        $callId = self::field($item, 'callId', '');
        $tool = self::field($item, 'tool', '?');
        $content = self::field($item, 'content', '');
        if (($item['truncated'] ?? false) === true) {
            $content .= "\n[… truncated]";
        }
        $ok = ($item['ok'] ?? false) === true;
        $result = new ToolResult($tool, $ok ? $content : '', $ok ? null : $content, $callId === '' ? null : $callId);
        $key = $callId === '' ? $tool : $callId;
        $row = $this->open[$key] ?? null;
        if ($row === null) {
            $this->rows[] = TranscriptProjector::resultRow($result);

            return;
        }
        $placeholder = $this->rows[$row];
        $this->rows[$row] = TranscriptProjector::resultRow(
            $result->withDescription($placeholder->content)->withArguments($placeholder->pendingToolArguments),
            $placeholder->reasoning,
        );
        unset($this->open[$key]);
    }

    /** The open thought, taken by the row about to be added at $row. */
    private function thoughtFor(int $row): ?string
    {
        if ($this->thought === '') {
            return null;
        }
        $thought = $this->thought;
        $this->thought = '';
        if (isset($this->last[SubAgentTranscriptLog::T_THINKING])) {
            $this->last[SubAgentTranscriptLog::T_THINKING]['row'] = $row;
        }

        return $thought;
    }

    private function trim(): void
    {
        if ($this->max === null || \count($this->rows) <= $this->max) {
            return;
        }
        $drop = \count($this->rows) - intdiv($this->max * 3, 4);
        $this->rows = \array_slice($this->rows, $drop);
        $this->dropped += $drop;
        $this->notice = Message::notice(Lang::t('agents.transcript.earlier', ['count' => $this->dropped, 'path' => $this->log]));
        $this->open = array_map(static fn (int $row): int => $row - $drop, array_filter($this->open, static fn (int $row): bool => $row >= $drop));
        foreach ($this->last as $type => $last) {
            if ($last['row'] !== null && $last['row'] < $drop) {
                // What would go on with it starts a row of its own.
                unset($this->last[$type]);
            } elseif ($last['row'] !== null) {
                $this->last[$type]['row'] = $last['row'] - $drop;
            }
        }
    }

    /**
     * $items with a `cont` item put into the one right before it: a long
     * answer read in one go is cleaned once, not once per flush.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function joined(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $at = \count($out) - 1;
            if (($item['cont'] ?? null) === true && $at >= 0 && $out[$at]['t'] === $item['t']) {
                $out[$at]['text'] = (\is_string($out[$at]['text'] ?? null) ? $out[$at]['text'] : '') . (\is_string($item['text'] ?? null) ? $item['text'] : '');
                continue;
            }
            $out[] = $item;
        }

        return $out;
    }

    /** @param array<string, mixed> $item */
    private static function field(array $item, string $key, string $default): string
    {
        return AgentTranscriptTail::clean(\is_scalar($item[$key] ?? null) ? (string) $item[$key] : $default);
    }

    /**
     * $args with every string key and value cleaned, recursively: the
     * placeholder row renders them into its one-line description.
     *
     * @param array<array-key, mixed> $args
     * @return array<array-key, mixed>
     */
    private static function cleanArgs(array $args): array
    {
        $clean = [];
        foreach ($args as $key => $value) {
            $clean[\is_string($key) ? AgentTranscriptTail::clean($key) : $key] = match (true) {
                \is_string($value) => AgentTranscriptTail::clean($value),
                \is_array($value) => self::cleanArgs($value),
                default => $value,
            };
        }

        return $clean;
    }
}
