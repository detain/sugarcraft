<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol;

use SugarCraft\Code\Agents\Live\ActivityItem;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\DenialKind;

/**
 * A tool call as a client without the `approve` scope reads it, in every form
 * the protocol sends one: the live events, a transcript's rows, a delegated
 * run's activity and its log.
 *
 * The question about a call is not the only thing that holds it. The call is
 * announced before it is asked about, and its row waits in the transcript with
 * the same arguments. So a call is told by its tool alone UNTIL IT HAS RUN:
 * while it waits nobody has agreed to it, and nothing on the call says whether
 * a question is still to come. One that was refused never ran, so it stays
 * that way, and what was said when refusing it is the approver's: the text of
 * a refusal is its kind and no more.
 *
 * What the model writes about a call afterwards is conversation and is not
 * touched.
 *
 * A row is an array where this process made it and may be a `\stdClass`, at
 * any depth, where the gateway relays another host's; each keeps its kind.
 */
final class WithheldCalls
{
    private function __construct()
    {
    }

    /**
     * $rows of a transcript, for an answer made of their text (an export),
     * which can no longer be told apart afterwards.
     *
     * @param list<Message> $rows
     *
     * @return list<Message>
     */
    public static function messages(array $rows): array
    {
        return \array_map(static function (Message $row): Message {
            if ($row->pendingToolCallId === null && $row->toolCalls === [] && $row->toolResults === []) {
                return $row;
            }
            $saved = $row->jsonSerialize();
            $read = self::row($saved);

            return $read === $saved ? $row : Message::fromArray((array) $read);
        }, $rows);
    }

    /** One saved row ({@see Message::jsonSerialize()}). */
    public static function row(mixed $row): mixed
    {
        return self::edit($row, static function (array $row): array {
            if (($row['pendingToolCallId'] ?? null) !== null) {
                $row['content'] = \is_string($row['pendingToolName'] ?? null) ? $row['pendingToolName'] : '';
                $row['pendingToolArguments'] = [];
            }
            // The step's own record of what it called; what ran is in the results.
            $row['toolCalls'] = self::each($row['toolCalls'] ?? [], static fn (array $call): array => ['arguments' => []] + $call);
            $refused = null;
            $row['toolResults'] = self::each($row['toolResults'] ?? [], static function (array $result) use (&$refused): array {
                if (($result['denial'] ?? null) === null) {
                    return $result;
                }
                $refused = self::refusalText($result['denial']);

                return ['result' => '', 'error' => $refused, 'diff' => null, 'description' => $result['name'] ?? '', 'arguments' => []] + $result;
            });
            if ($refused !== null) {
                $row['content'] = 'Tool error: ' . $refused;
            }

            return $row;
        });
    }

    /**
     * @param array<array-key, mixed> $data of `tool.started`
     *
     * @return array<array-key, mixed>
     */
    public static function started(array $data): array
    {
        return ['arguments' => new \stdClass(), 'withheld' => true] + $data;
    }

    /**
     * @param array<array-key, mixed> $data of `tool.finished`
     *
     * @return array<array-key, mixed>
     */
    public static function finished(array $data): array
    {
        if (($data['denial'] ?? null) === null) {
            return $data;
        }
        $kind = ((array) $data['denial'])['kind'] ?? null;
        $text = self::refusalText($kind);
        unset($data['arguments'], $data['diff']);

        return ['content' => $text, 'denial' => ['kind' => $kind, 'reason' => $text]] + $data;
    }

    /**
     * An answer that quotes one finished call and says in `denial` when it was refused.
     *
     * @param array<array-key, mixed> $answer to `tool.output`
     *
     * @return array<array-key, mixed>
     */
    public static function output(array $answer): array
    {
        if (($answer['denial'] ?? null) === null) {
            return $answer;
        }
        $text = self::refusalText($answer['denial']);

        return ['content' => $text, 'offset' => 0, 'total' => \strlen($text), 'more' => false] + $answer;
    }

    /**
     * One beat of a delegated run ({@see SubAgentActivity::toArray()}).
     *
     * `tail` is lines of prose and of calls in one text; `items` and `calls`
     * hold the same apart, so it is left out rather than taken to pieces.
     */
    public static function beat(mixed $beat): mixed
    {
        return self::edit($beat, static function (array $beat): array {
            if (\array_key_exists('tail', $beat)) {
                $beat['tail'] = '';
            }
            if (\array_key_exists('items', $beat)) {
                $beat['items'] = self::each($beat['items'], static fn (array $item): array => ($item['t'] ?? null) === ActivityItem::TOOL_STARTED ? ['summary' => ''] + $item : $item);
            }
            if (\array_key_exists('calls', $beat)) {
                $beat['calls'] = self::each($beat['calls'], static fn (array $call): array => ($call['state'] ?? null) === SubAgentActivity::CALL_OK
                    ? $call
                    : ['label' => \preg_match('/^[\w.-]+/', (string) ($call['label'] ?? ''), $name) === 1 ? $name[0] : ''] + $call);
            }

            return $beat;
        });
    }

    /**
     * One page of a run's own log. A call is told in full when its result is
     * on the page too, so a page that ends between the two tells less, never
     * more.
     */
    public static function log(mixed $items): mixed
    {
        if (!\is_array($items)) {
            return $items;
        }
        $ran = [];
        foreach ($items as $item) {
            $item = (array) $item;
            if (($item['t'] ?? null) === SubAgentTranscriptLog::T_TOOL_RESULT && self::refusedIn($item) === null) {
                $ran[(string) ($item['callId'] ?? '')] = true;
            }
        }

        return self::each($items, static function (array $item) use ($ran): array {
            $refused = self::refusedIn($item);

            return match (true) {
                ($item['t'] ?? null) === SubAgentTranscriptLog::T_TOOL_CALL && !isset($ran[(string) ($item['callId'] ?? '')]) => ['args' => new \stdClass()] + $item,
                $refused !== null => ['content' => self::refusalText($refused->value)] + $item,
                default => $item,
            };
        });
    }

    /**
     * The refusal a log's result claims to be. The log keeps no more than the
     * text, so a tool that prints these words is shortened too, which costs a
     * reader some output and no secret.
     *
     * @param array<array-key, mixed> $item
     */
    private static function refusedIn(array $item): ?DenialKind
    {
        $content = $item['content'] ?? null;

        return ($item['t'] ?? null) === SubAgentTranscriptLog::T_TOOL_RESULT && ($item['ok'] ?? null) === false && \is_string($content)
            ? DenialKind::classify(\preg_replace('/^(Tool error|Error): /', '', \ltrim($content)) ?? '')
            : null;
    }

    /**
     * One of the largest rows of a conversation, listed with how its text
     * begins. That of the program's own rows is left out: a call that waits is
     * one of them, and says nothing else of what it is.
     */
    public static function sizeOfRow(mixed $row): mixed
    {
        return self::edit($row, static function (array $row): array {
            $preview = (string) ($row['preview'] ?? '');
            $refused = DenialKind::classify(\preg_replace('/^Tool error: /', '', $preview) ?? '');

            return ['preview' => match (true) {
                $refused !== null => self::refusalText($refused->value),
                ($row['role'] ?? null) === 'system' => '',
                default => $preview,
            }] + $row;
        });
    }

    /** What is left of a refusal: `Permission denied`. $denial is a {@see DenialKind}'s name or value. */
    private static function refusalText(mixed $denial): string
    {
        foreach (DenialKind::cases() as $kind) {
            if ($denial === $kind->name || $denial === $kind->value) {
                return \rtrim($kind->value, ':');
            }
        }

        return \rtrim(DenialKind::Refused->value, ':');
    }

    /**
     * @param \Closure(array<array-key, mixed>): array<array-key, mixed> $change
     */
    private static function each(mixed $list, \Closure $change): mixed
    {
        return \is_array($list) ? \array_map(static fn (mixed $item): mixed => self::edit($item, $change), $list) : $list;
    }

    /**
     * @param \Closure(array<array-key, mixed>): array<array-key, mixed> $change
     */
    private static function edit(mixed $value, \Closure $change): mixed
    {
        return match (true) {
            $value instanceof \stdClass => (object) $change((array) $value),
            \is_array($value) => $change($value),
            default => $value,
        };
    }
}
