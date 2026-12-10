<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Support;

use SugarCraft\Plugins\Channel\CredentialWriter;
use SugarCraft\Plugins\Support\ChannelsStore;

/**
 * The bundle's view of channels.json (plan 4.14/4.17; docs/SPEC.md §7.3).
 *
 * Shape: {version: 1, platforms: {discord: {...}, msteams: {...}}} — the
 * file may later grow platforms, metadata and entrypoint ledgers without
 * bumping the version, so this reader takes EVERYTHING it does not know
 * about and hands it back untouched. P1 rides that rule: its seen-entrypoint
 * ledger lives right here (seenEntrypoints at the top level), and the write
 * law that protects it is the store's own — fresh-read, hand the whole
 * record back, never a partial merge.
 *
 * Read law (docs/SPEC.md §7.3): the file is the operator's private secret
 * store. lstat must show a regular file owned by this euid, and ANY group
 * or world bit is a refusal, not a warning. Writes go through the host's
 * CredentialWriter (plan 4.14): temp-under-umask(077) to 0600, rename into
 * place — this bundle's copy never shells the secret into a world-readable
 * inode even briefly. The store also never holds the candy-code server
 * token (plan 4.17): that door reads only platform discord credentials.
 *
 * A missing, unreadable-but-not-a-secret-risk or empty file is an honest
 * fresh start; a malformed or group-readable one is a loud configuration
 * error (docs/SPEC.md §7.5).
 *
 * P4-10C moved the discipline itself into sugar-plugins (ChannelsStore):
 * the ladder of read guards, the whole-record write law, and the pairing
 * row rewrite seam. This file keeps only what is Discord's — the named
 * accessors, the token trim at the boundary, and the DISCORD_BOT_TOKEN env
 * name. The loud ancestor refusal this bundle used (a config directory
 * mode 0070 needs search permission to even stat what lives under it) is
 * the store's flag set true here; Teams keeps its own answer in its own
 * door.
 */
final class CredentialStore
{
    /** The only schema this reader understands. */
    public const CURRENT_VERSION = 1;

    /**
     * Environment fallback for the default account's token. Named exactly
     * after the variable an operator would already have exported.
     */
    public const TOKEN_ENV = 'DISCORD_BOT_TOKEN';

    private readonly ChannelsStore $engine;

    public function __construct(
        string $path,
        ?CredentialWriter $writer = null,
    ) {
        $this->engine = new ChannelsStore($path, true, $writer);
    }

    /** The engine, for doors (PairingCodes) that compose over the same file. */
    public function engine(): ChannelsStore
    {
        return $this->engine;
    }

    /** The record's path inside the host's configuration directory (plan 4.14). */
    public static function pathIn(string $configDir): string
    {
        return ChannelsStore::pathIn($configDir);
    }

    /**
     * Shared whole-record mutate/write discipline — see the engine's
     * mutate(): a fresh read, a caller closure that returns the WHOLE next
     * record, and one write through the host writer. Foreign keys survive
     * because the closure carries them; the engine refuses mutations that
     * drop the version or the record shape.
     *
     * @param \Closure(array):array $mutate
     */
    public function mutate(\Closure $mutate): array
    {
        return $this->engine->mutate($mutate);
    }

    /**
     * The bot token for one discord account; null means "not configured
     * here". Surrounding spaces are trimmed on read: a stray space would
     * fail Discord auth naming nothing, which reads like a dead bot.
     *
     * @return string|null
     */
    public function discordToken(string $account): ?string
    {
        $row = $this->engine->account($this->engine->read(), 'discord', $account);
        $token = $row['token'] ?? null;
        if (!is_string($token)) {
            return null;
        }
        $token = trim($token);

        return $token !== '' ? $token : null;
    }

    /**
     * Every configured discord account, sorted. Keys come straight from
     * disk, so the account set is exactly what the operator wrote.
     *
     * @return list<string>
     */
    public function discordAccounts(): array
    {
        return $this->engine->accounts('discord');
    }

    /**
     * The pairing-approved users for one discord account (docs/SPEC.md §7.3).
     *
     * @return list<string>
     */
    public function discordAllowUsers(string $account): array
    {
        return $this->engine->allowUsers('discord', $account);
    }

    /**
     * Write one account's pairing ledger + allowlist atomically (docs/SPEC.md §7.3).
     *
     * Pending and allowlist share the single whole-record seam, so a code
     * can never be consumed without its allowlist row landing in the same
     * record (and foreign keys — including P1's ledger — ride through).
     * $extra merges any other row fields (the token lives in the same row).
     *
     * @param array<string, array<string, mixed>> $pending
     * @param list<string>                        $allowUsers
     * @param array<string, mixed>                $extra
     */
    public function writeDiscordPairing(
        string $account,
        array $pending,
        array $allowUsers,
        array $extra = [],
    ): void {
        $this->engine->writePairing('discord', $account, $pending, $allowUsers, $extra);
    }

    /**
     * The whole record, read through the engine's guard ladder — including
     * this bundle's loud ancestor refusal (a directory that cannot be
     * searched is named, never silently treated as absent).
     *
     * @return array<string, mixed>
     */
    public function read(): array
    {
        return $this->engine->read();
    }

    /** The path this store reads (for diagnostics that never print secrets). */
    public function path(): string
    {
        return $this->engine->path();
    }

    /**
     * One account row from an already-read record — the shared reader for
     * both platforms. Policy decisions belong to the caller; this only reads.
     *
     * @param array<string, mixed> $contents
     * @param 'discord'|'msteams'  $platform
     *
     * @return array<string, mixed>|null
     */
    public function account(array $contents, string $platform, string $account): ?array
    {
        return $this->engine->account($contents, $platform, $account);
    }
}
