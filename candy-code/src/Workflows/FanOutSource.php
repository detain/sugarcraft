<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * Whether the value a `from: {context}` or `from: {stage, pointer}` fan-out
 * reads can be fanned out: a list, whose every item has the `key:` leaf when
 * the stage names one.
 *
 * One judgement for the engine, which has the value when the stage starts, and
 * the linter, which has a context list before the run does. Two copies would
 * let a plan pass the lint and fail three seconds into a background run.
 */
final class FanOutSource
{
    /** How much of a list the refusal looks through for keys to suggest. */
    private const SAMPLE = 50;

    /**
     * Why $value cannot be fanned out, naming the item at fault and what the
     * plan or the data should say instead; null when it can.
     *
     * @param string $source what the stage reads, as a phrase: "context 'steps'"
     * @param ?string $missing said for a source that is not there; null when it is
     * @param ?string $key the `from.key` pointer
     */
    public static function refusal(string $stage, string $source, mixed $value, ?string $missing, ?string $key): ?string
    {
        if ($missing !== null || !is_array($value) || !array_is_list($value)) {
            return "Stage '{$stage}' fans out from {$source}, which is " . ($missing ?? self::kind($value)) . ', not an array';
        }
        if ($key === null) {
            return null;
        }
        foreach ($value as $position => $item) {
            $leaf = JsonPointer::resolve($item, $key);
            if ($leaf['found'] && self::scalar($leaf['value']) !== null) {
                continue;
            }

            return "Stage '{$stage}' fans out from {$source}: item #" . ($position + 1)
                . " has no string, number or bool key at \"{$key}\" (expected objects with \"{$key}\", got "
                . ($leaf['found'] ? self::kind($leaf['value']) . ' there' : self::describe($item)) . '). '
                . self::advice($value, $key);
        }

        return null;
    }

    /**
     * The items of $list the stage takes: the first of each key, up to `max`,
     * `batch` of them at a time.
     *
     * @param list<mixed> $list
     * @param array<array-key, mixed> $from
     * @return list<mixed>
     */
    public static function admitted(array $list, array $from): array
    {
        if (is_string($from['key'] ?? null)) {
            $seen = [];
            $list = array_values(array_filter($list, static function (mixed $item) use ($from, &$seen): bool {
                $key = (string) self::scalar(JsonPointer::resolve($item, $from['key'])['value'] ?? null);
                $first = !isset($seen[$key]);
                $seen[$key] = true;

                return $first;
            }));
        }

        return self::batches(is_int($from['max'] ?? null) ? array_slice($list, 0, $from['max']) : $list, $from);
    }

    /**
     * $list as the items of a fan-out: itself, or lists of up to `batch` of
     * its entries.
     *
     * @param list<mixed> $list
     * @param array<array-key, mixed> $from
     * @return list<mixed>
     */
    public static function batches(array $list, array $from): array
    {
        return is_int($from['batch'] ?? null) && $from['batch'] > 0 ? array_chunk($list, $from['batch']) : $list;
    }

    /** A JSON value's kind, for a refusal: "an object", "a string", "null", … */
    public static function kind(mixed $value): string
    {
        return match (true) {
            is_array($value) => array_is_list($value) ? 'an array' : 'an object',
            is_string($value) => 'a string',
            is_bool($value) => 'a bool',
            is_int($value), is_float($value) => 'a number',
            $value === null => 'null',
            default => 'a value of another kind',
        };
    }

    /** A dedup key leaf as text: strings verbatim, numbers cast, bools true/false; null for anything else. */
    public static function scalar(mixed $value): ?string
    {
        return match (true) {
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => (string) $value,
            default => null,
        };
    }

    /** @param list<mixed> $items */
    private static function advice(array $items, string $key): string
    {
        $sample = array_slice($items, 0, self::SAMPLE);
        if (array_filter($sample, static fn (mixed $item): bool => self::scalar($item) === null) === []) {
            return "Leave \"key\" out to fan out over plain values and read them as {{item}}, or hand over objects such as {\"" . ltrim($key, '/') . '": '
                . json_encode($sample[0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) . '}.';
        }
        $shared = null;
        foreach ($sample as $item) {
            $names = [];
            foreach (is_array($item) && !array_is_list($item) ? $item : [] as $name => $value) {
                if (self::scalar($value) !== null) {
                    $names[] = (string) $name;
                }
            }
            $shared = $shared === null ? $names : array_values(array_intersect($shared, $names));
        }

        return $shared === null || $shared === []
            ? "Give every item a \"{$key}\", or leave \"key\" out."
            : 'The items have ' . implode(', ', array_map(static fn (string $name): string => "\"/{$name}\"", array_slice($shared, 0, 6)))
                . ': write one of those as "key", or leave "key" out.';
    }

    private static function describe(mixed $item): string
    {
        return is_array($item) && $item !== [] && !array_is_list($item)
            ? 'an object with ' . implode(', ', array_map(static fn (int|string $name): string => "\"/{$name}\"", array_slice(array_keys($item), 0, 6)))
            : self::kind($item);
    }
}
