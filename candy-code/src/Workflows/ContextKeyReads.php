<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * Which keys of the run context a stage's declaration reads, so that a resume
 * with a changed context repeats only the stages the change can reach.
 *
 * Any string of the declaration may be interpolated, so every one is searched.
 * A stage that also names a result as the key is called is counted as reading
 * the key: repeating it costs time, carrying it wrongly would hand on an answer
 * to a question nobody asks any more.
 */
final class ContextKeyReads
{
    private function __construct() {}

    /**
     * An identity for each value of $context, to say later which one changed
     * without keeping them.
     *
     * @param array<array-key, mixed> $context
     * @param \Closure(mixed): string $identity
     * @return array<string, string>
     */
    public static function identities(array $context, \Closure $identity): array
    {
        $identities = [];
        foreach ($context as $key => $value) {
            $identities[(string) $key] = $identity($value);
        }

        return $identities;
    }

    /**
     * The keys added, removed or given another value between two contexts.
     *
     * @param array<array-key, mixed> $before {@see identities()}
     * @param array<array-key, mixed> $after {@see identities()}
     * @return list<string>
     */
    public static function changed(array $before, array $after): array
    {
        $changed = array_keys(array_diff_assoc($after, $before) + array_diff_key($before, $after));

        return array_map('strval', $changed);
    }

    /**
     * Those of $keys that $stage reads.
     *
     * @param array<array-key, mixed> $stage
     * @param list<string> $keys
     * @param bool $items whether the list its `from: {context: ...}` walks counts; without it only what the stage does with an item does
     * @return list<string>
     */
    public static function of(array $stage, array $keys, bool $items = true): array
    {
        $list = $items ? ($stage['from']['context'] ?? null) : null;
        $names = [];
        // A task is an object: its JSON is the one plain form of the whole
        // declaration, and a name survives the encoding as it is.
        preg_match_all('/\{\{([^{}]+)\}\}/', (string) json_encode($stage, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR), $found);
        foreach ($found[1] as $token) {
            if (RunTokens::isRunToken($token)) {
                continue;
            }
            $names[$token] = true;
            $names[strstr($token, '.', true) ?: $token] = true;
        }

        return array_values(array_filter($keys, static fn (string $key): bool => $key === $list || isset($names[$key])));
    }
}
