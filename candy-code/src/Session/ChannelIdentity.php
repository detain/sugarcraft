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
 *
 * Metadata that cannot be read is not metadata that says nothing: the identity
 * is then {@see UNKNOWN}, which is no chat's and is held to be some chat's
 * wherever channel limits are configured. Damaged metadata is never written
 * over, so it can still be repaired.
 */
final class ChannelIdentity
{
    /** The `sessions.metadata` key. */
    public const KEY = 'channelIdentity';

    /** The identity of a session whose own cannot be read. A copy of the session has it too. */
    public const UNKNOWN = '?';

    private function __construct()
    {
    }

    /**
     * The identity of a stored row: the one it was given, else — for a row
     * from before there was one — what its name says, without the suffix a
     * branch of that time was given. {@see UNKNOWN} when the metadata cannot
     * be read, whatever the name says: a renamed row has both.
     */
    public static function of(?string $metadata, ?string $name): ?string
    {
        $decoded = self::decoded($metadata);
        if ($decoded === null) {
            return self::UNKNOWN;
        }
        $kept = $decoded[self::KEY] ?? null;
        if ($kept !== null) {
            return \is_string($kept) && $kept !== '' ? $kept : self::UNKNOWN;
        }

        return $name !== null && ReservedSessionGrammar::isReserved($name)
            ? preg_replace('/ \(branch(?: \d+)?\)$/', '', $name)
            : null;
    }

    /** $metadata with $identity in it, or $metadata itself when there is none to keep or it cannot be read. */
    public static function into(?string $metadata, ?string $identity): ?string
    {
        $decoded = self::decoded($metadata);
        if ($identity === null || $decoded === null || ($identity === self::UNKNOWN && $decoded !== [])) {
            return $metadata;
        }

        return json_encode(
            [...$decoded, self::KEY => $identity],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * Whether $identity is a conversation of one person with the bot. The
     * conversation all direct messages share, where a channel is set up so, is
     * none, and neither is one that nobody can tell.
     */
    public static function isDirectMessage(?string $identity): bool
    {
        return $identity !== null && preg_match('/^agent:[^:]*:[^:]+:dm:(?!main$)[^:]+$/D', $identity) === 1;
    }

    /**
     * What $metadata holds: nothing when it is empty, and null when it is
     * there and is no JSON object.
     *
     * @return array<string, mixed>|null
     */
    public static function decoded(?string $metadata): ?array
    {
        if ($metadata === null || $metadata === '') {
            return [];
        }
        $decoded = json_decode($metadata, true);

        // An empty list is how PHP writes an empty object.
        return \is_array($decoded) && ($decoded === [] || !array_is_list($decoded)) ? $decoded : null;
    }
}
