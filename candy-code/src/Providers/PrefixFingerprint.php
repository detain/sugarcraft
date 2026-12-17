<?php

declare(strict_types=1);

namespace SugarCraft\Code\Providers;

use SugarCraft\Code\Messages\Message;
use SugarCraft\Code\Tools\Tool;

/**
 * A request's prefix as an ordered list of part hashes — the model, the system
 * prompt, the tool list, then each message — so two consecutive requests can be
 * compared for where candy-code itself changed the bytes the provider cached.
 *
 * WHY. A request that reads under half of the prefix the request before it had
 * cached has two very different causes, and the cache-break notice used to
 * name only one of them. Either the harness rewrote something inside the
 * cached prefix (a prune, a compression, a reminder that moved), or it sent the
 * earlier prefix byte-identical and the provider did not reuse it — eviction
 * under load, which is common on a self-hosted server shared by several
 * sub-agents. Hashing what was actually handed to the provider tells them
 * apart; the provider's usage figures alone cannot.
 *
 * Hashes, not bytes: the fingerprint is held for one request at a time and
 * must stay small next to a 100k-token prompt.
 */
final class PrefixFingerprint
{
    /**
     * @param list<array{string, string}> $parts label => hash, in request order
     */
    private function __construct(private readonly array $parts)
    {
    }

    /** The fingerprint of $request as it is about to be sent. */
    public static function of(CompleteRequest $request): self
    {
        $parts = [
            ['the model', md5($request->model)],
            ['the system prompt', md5(($request->systemPrompt ?? '') . "\0" . self::encode($request->systemBlocks))],
            ['the tool list', md5(self::encode(array_map(self::toolShape(...), $request->tools ?? [])))],
        ];
        foreach (array_values($request->messages) as $index => $message) {
            $parts[] = ['message ' . ($index + 1), md5(self::encode($message instanceof Message ? $message->toArray() : $message))];
        }

        return new self($parts);
    }

    /**
     * Where this request first differs from $previous inside $previous's
     * extent — "the system prompt", "message 12" — or null when every part of
     * $previous is repeated unchanged at the front of this one, i.e. the prefix
     * the provider had cached was sent again byte-identical.
     */
    public function firstChangeSince(self $previous): ?string
    {
        foreach ($previous->parts as $index => [$label, $hash]) {
            $mine = $this->parts[$index] ?? null;
            if ($mine === null) {
                return $label . ' (no longer sent)';
            }
            if ($mine[1] !== $hash) {
                return $label;
            }
        }

        return null;
    }

    /** How many parts the fingerprint holds (test seam). */
    public function size(): int
    {
        return \count($this->parts);
    }

    /** @return array<string, mixed>|string */
    private static function toolShape(mixed $tool): array|string
    {
        if ($tool instanceof Tool) {
            return ['name' => $tool->name(), 'description' => $tool->description(), 'schema' => $tool->inputSchema()];
        }

        return \is_array($tool) ? $tool : get_debug_type($tool);
    }

    /**
     * $value with every object that can say what it holds turned into that
     * array: json_encode() spells an object with private state as `{}`, and a
     * tool call whose arguments changed must not hash like the old one.
     */
    private static function plain(mixed $value): mixed
    {
        if (\is_object($value) && !$value instanceof \JsonSerializable && method_exists($value, 'toArray')) {
            $value = $value->toArray();
        }
        if (!\is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            if (\is_array($item) || \is_object($item)) {
                $value[$key] = self::plain($item);
            }
        }

        return $value;
    }

    private static function encode(mixed $value): string
    {
        if ($value === null || \is_scalar($value)) {
            return var_export($value, true);
        }
        $json = json_encode(self::plain($value), \JSON_PARTIAL_OUTPUT_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_UNESCAPED_SLASHES);
        if ($json !== false) {
            return $json;
        }

        // Only for a shape JSON cannot hold at all; a part that hashes the
        // same every time is what matters, not how it is spelled.
        try {
            return serialize($value);
        } catch (\Throwable) {
            return get_debug_type($value);
        }
    }
}
