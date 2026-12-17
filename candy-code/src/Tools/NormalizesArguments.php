<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tools;

/**
 * A built-in tool that accepts a documented alternative to its schema's shape
 * and maps it onto that shape before {@see ArgumentCheck::problem()} checks the
 * `required` list.
 *
 * WHY NOT `anyOf` IN THE SCHEMA. Several providers refuse a top-level
 * `anyOf`/`oneOf` in a tool's input schema, and a guided-decoding backend may
 * mis-constrain one, so the schema keeps its one canonical shape and the tool
 * names the alternative in prose. Without this seam the dispatch check read
 * the schema literally and refused the alternative as "missing" the very
 * parameters it replaces.
 */
interface NormalizesArguments
{
    /**
     * $args mapped onto the schema's canonical shape, or $args unchanged when
     * they are not in an alternative shape this tool knows.
     *
     * @param array<array-key, mixed> $args
     * @return array<array-key, mixed>
     */
    public function normalizeArguments(array $args): array;
}
