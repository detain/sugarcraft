<?php

declare(strict_types=1);

namespace SugarCraft\McpClient;

/**
 * A typed, VERIFYING view over a tool definition's raw annotations array.
 *
 * McpTool carries its `annotations` verbatim (arrived in spec 2025-03-26
 * while this client speaks 2024-11-05; future hint keys ride the same
 * verbatim law). That posture is deliberately untyped: the raw array is a
 * pass-through, and nothing in the wire path interprets it. This class is
 * the OTHER half — a consumer-facing lens that reads the five hints the
 * 2025-03-26 revision defines AS TYPED CLAIMS, without ever mutating or
 * re-serialising what the server sent.
 *
 * Two laws make the view safe:
 *
 *  - A hint is only reported when its VALUE has the shape the spec gives
 *    it (title must be a string; each hint must be a bool). A malformed
 *    claim degrades to null — it is NOT coerced. Casting `'yes'` to true
 *    would launder a server that violated the spec into a policy input,
 *    which is exactly what the verbatim law refuses to do; an unverified
 *    claim is no claim.
 *  - Unknown keys are preserved untouched (raw() identity, extra() lists
 *    them). Forward compatibility is the array's contract, and a typed
 *    view that dropped them would silently break it.
 *
 * Mirrors modelcontextprotocol.io/specification/2025-03-26/server/tools
 * #tool-annotations.
 */
final class ToolAnnotations
{
    /** The five hint keys defined by the 2025-03-26 revision. */
    public const KNOWN_KEYS = ['title', 'readOnlyHint', 'destructiveHint', 'idempotentHint', 'openWorldHint'];

    /**
     * @param array<string,mixed> $raw the verbatim annotations array as received
     */
    private function __construct(private readonly array $raw)
    {
    }

    /**
     * Wrap a raw annotations array. Total over arrays — the well-typedness
     * gate is upstream (McpTool refuses a non-array annotations value);
     * per-key shape is judged by the accessors, never here.
     *
     * @param array<string,mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        return new self($raw);
    }

    public function title(): ?string
    {
        $title = $this->raw['title'] ?? null;

        return \is_string($title) ? $title : null;
    }

    public function readOnlyHint(): ?bool
    {
        return $this->boolAt('readOnlyHint');
    }

    public function destructiveHint(): ?bool
    {
        return $this->boolAt('destructiveHint');
    }

    public function idempotentHint(): ?bool
    {
        return $this->boolAt('idempotentHint');
    }

    public function openWorldHint(): ?bool
    {
        return $this->boolAt('openWorldHint');
    }

    /** The verbatim array this view reads — byte-identical to what was passed in. */
    public function raw(): array
    {
        return $this->raw;
    }

    /** Whether a key is present at all, well-typed or not. */
    public function has(string $key): bool
    {
        return \array_key_exists($key, $this->raw);
    }

    /**
     * Keys beyond the five known hints (forward-compatible future hints
     * land here; their VALUES stay verbatim and their types stay untrusted).
     *
     * @return array<string,mixed>
     */
    public function extra(): array
    {
        return \array_diff_key($this->raw, \array_flip(self::KNOWN_KEYS));
    }

    /** How many known hint keys carry a WELL-TYPED claim. */
    public function count(): int
    {
        $typed = 0;
        foreach (self::KNOWN_KEYS as $key) {
            if ($key === 'title' ? $this->title() !== null : $this->boolAt($key) !== null) {
                $typed++;
            }
        }

        return $typed;
    }

    /** True only when the server carried an explicit, well-typed readOnlyHint=true. */
    public function isReadOnly(): bool
    {
        return $this->readOnlyHint() === true;
    }

    private function boolAt(string $key): ?bool
    {
        $value = $this->raw[$key] ?? null;

        return \is_bool($value) ? $value : null;
    }
}
