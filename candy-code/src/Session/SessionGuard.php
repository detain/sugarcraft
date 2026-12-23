<?php

declare(strict_types=1);

namespace SugarCraft\Code\Session;

/**
 * Whether a session is guarded: work in it runs only for a person a chat plugin
 * has authorized ({@see \SugarCraft\Code\Host\SessionAuthorizations}). Kept in
 * the `sessions.metadata` JSON, so that a restart does not take it off.
 *
 * Only the fact is stored. Who may do what is asked again after a restart.
 */
final class SessionGuard
{
    /** The `sessions.metadata` key. Whatever it holds, a row that has it is guarded. */
    public const KEY = 'guarded';

    private function __construct()
    {
    }

    /** Whether the row with $metadata is guarded, or null when the metadata cannot be read. */
    public static function of(?string $metadata): ?bool
    {
        $decoded = ChannelIdentity::decoded($metadata);

        return $decoded === null ? null : \array_key_exists(self::KEY, $decoded);
    }

    /** $metadata saying that the session is guarded, or null when it cannot be read and so not be written. */
    public static function into(?string $metadata): ?string
    {
        $decoded = ChannelIdentity::decoded($metadata);

        return $decoded === null ? null : json_encode(
            [...$decoded, self::KEY => true],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * The $metadata of a copy of a session that has $of: guarded when that one
     * is, and also when nobody can tell.
     */
    public static function copied(?string $metadata, ?bool $of): ?string
    {
        return $of === false ? $metadata : self::into($metadata);
    }
}
