<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows\ReviewFix;

/**
 * The engine-owned answer shape of a review-fix reviewer or judge.
 *
 * The engine decides whether a round is clean by reading severities out of
 * this document, never by trusting an `approve` flag a model computed: a
 * model asked to compute its own verdict is the fragile part the loop
 * exists to remove. A reviewer with no `outputSchema` answers in this
 * schema; one with its own must declare a SUPERSET of it, so every field
 * the engine reads is still present and typed the same.
 */
final class ReviewVerdictSchema
{
    /** Every severity a finding may carry, most severe first. */
    public const SEVERITIES = ['critical', 'major', 'minor', 'nit'];

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'findings' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'severity' => ['type' => 'string', 'enum' => self::SEVERITIES],
                            'file' => ['type' => 'string'],
                            'line' => ['type' => 'integer'],
                            'title' => ['type' => 'string'],
                            'detail' => ['type' => 'string'],
                        ],
                        'required' => ['severity', 'title', 'detail'],
                    ],
                ],
                'summary' => ['type' => 'string'],
            ],
            'required' => ['findings', 'summary'],
        ];
    }

    /**
     * Why $schema is not a superset of {@see schema()}, or null when it is:
     * every built-in property present with the same type, every built-in
     * required key still required, and a severity enum the engine can rank
     * (a non-empty subset of {@see SEVERITIES}). Extra properties are fine.
     *
     * @param array<array-key, mixed> $schema
     */
    public static function supersetRefusal(array $schema): ?string
    {
        $root = self::resolved($schema, $schema);
        $refusal = self::objectRefusal($schema, $root, self::schema(), 'the verdict');
        if ($refusal !== null) {
            return $refusal;
        }
        $findings = self::resolved($schema, $root['properties']['findings']);
        $items = self::resolved($schema, is_array($findings['items'] ?? null) ? $findings['items'] : []);
        $refusal = self::objectRefusal($schema, $items, self::schema()['properties']['findings']['items'], 'a finding');
        if ($refusal !== null) {
            return $refusal;
        }
        $severity = self::resolved($schema, $items['properties']['severity']);
        $enum = $severity['enum'] ?? null;
        if (!is_array($enum) || $enum === [] || array_diff($enum, self::SEVERITIES) !== []) {
            return 'a finding\'s "severity" must be an enum drawn from ' . implode(', ', self::SEVERITIES) . ', so the engine can rank it';
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $document the whole schema, for `$ref` lookups
     * @param array<array-key, mixed> $node
     * @param array<string, mixed>    $builtIn
     */
    private static function objectRefusal(array $document, array $node, array $builtIn, string $what): ?string
    {
        if (($node['type'] ?? null) !== 'object' || !is_array($node['properties'] ?? null)) {
            return "{$what} must be an object schema with properties";
        }
        $required = is_array($node['required'] ?? null) ? $node['required'] : [];
        $missing = array_diff($builtIn['required'], $required);
        if ($missing !== []) {
            return "{$what} must still require " . implode(', ', $missing);
        }
        foreach ($builtIn['properties'] as $name => $property) {
            $own = $node['properties'][$name] ?? null;
            if (!is_array($own)) {
                return "{$what} must declare \"{$name}\"";
            }
            $own = self::resolved($document, $own);
            if (($own['type'] ?? null) !== $property['type']) {
                return "{$what}'s \"{$name}\" must be of type {$property['type']}";
            }
        }

        return null;
    }

    /**
     * A node with a local `$ref` (`#/$defs/x` or `#/definitions/x`) followed
     * once; anything else as written.
     *
     * @param array<array-key, mixed> $document
     * @param array<array-key, mixed> $node
     * @return array<array-key, mixed>
     */
    private static function resolved(array $document, array $node): array
    {
        $ref = $node['$ref'] ?? null;
        if (!is_string($ref) || preg_match('~^#/(\$defs|definitions)/([^/]+)$~', $ref, $m) !== 1) {
            return $node;
        }
        $target = $document[$m[1]][$m[2]] ?? null;

        return is_array($target) ? $target : $node;
    }
}
