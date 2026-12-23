<?php

declare(strict_types=1);

namespace SugarCraft\Code\Session;

use SugarCraft\Code\Support\ReservedSessionGrammar;

/**
 * Which chat conversation a session belongs to, as its `agent:…` create-name
 * spells it, kept in the `sessions.metadata` JSON.
 *
 * The channel's tool limits are looked up by it. The name alone cannot carry
 * it: a person renames a session, the titler names a cleared one, and a branch
 * gets a suffix, and each of those would otherwise take the limits off.
 */
final class ChannelIdentity
{
    /** The `sessions.metadata` key. */
    public const KEY = 'channelIdentity';

    private function __construct()
    {
    }

    /**
     * The identity of a stored row: the one it was given, else — for a row
     * from before there was one — what its name says, without the suffix a
     * branch of that time was given.
     */
    public static function of(?string $metadata, ?string $name): ?string
    {
        $kept = self::decoded($metadata)[self::KEY] ?? null;
        if (\is_string($kept) && $kept !== '') {
            return $kept;
        }

        return $name !== null && ReservedSessionGrammar::isReserved($name)
            ? preg_replace('/ \(branch(?: \d+)?\)$/', '', $name)
            : null;
    }

    /** $metadata with $identity in it, or $metadata itself when there is none to keep. */
    public static function into(?string $metadata, ?string $identity): ?string
    {
        if ($identity === null) {
            return $metadata;
        }

        return json_encode(
            [...self::decoded($metadata), self::KEY => $identity],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );
    }

    /** @return array<string, mixed> */
    private static function decoded(?string $metadata): array
    {
        $decoded = $metadata === null ? null : json_decode($metadata, true);

        return \is_array($decoded) ? $decoded : [];
    }
}
