<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Support;

use SugarCraft\Plugins\Channel\CredentialWriter;
use SugarCraft\Plugins\Support\ChannelsStore;

/**
 * channels.json — the OAuth credential triple and the pairing ledger per
 * Teams account (docs/SPEC.md §8.2). The plan's D4 ruling stores secrets in
 * a 0600 user-tier file, the McpAuthStore precedent, and this bundle keeps
 * that shape byte-for-byte with the P1 core's file: one record,
 *
 *   {"version": 1, "platforms": {"msteams": {"accounts": {
 *      "default": {"appId": ..., "appPassword": ..., "tenantId": ...,
 *                  "pairingPending": {...}, "allowUsers": [...]}}}}}
 *
 * Read law (from P1, verbatim): lstat the path — it must be a regular file
 * owned by this euid, and ANY group/world bit is a refusal, not a warning.
 * Write law (from P1, verbatim): every write goes through the host's
 * Channel\CredentialWriter, which lands temp-under-umask(077), chmods 0600,
 * and renames. The store never holds the candy-code server token.
 *
 * P4-10C moved the discipline itself into sugar-plugins (ChannelsStore):
 * the ladder of read guards, the whole-record write law, and the pairing
 * row rewrite seam. This file keeps only what is Teams's — the credential
 * triple read (all-or-nothing), the tenant-GUID gate, the named accessors,
 * and the MSTEAMS_* env names. Where Discord refuses loudly over an
 * unsearchable config directory, Teams keeps its honest-fresh answer: the
 * engine's ancestor-refusal flag stays off here.
 */
final class CredentialStore
{
    /** The only schema this reader understands. */
    public const CURRENT_VERSION = 1;

    /**
     * Environment fallbacks for the DEFAULT account's triple only (the same
     * §8.2/§7.2 posture Discord documents): the file wins, the env saves a
     * from-scratch setup, and nothing in the list is ever written back. The
     * names live here, in the bundle that reads them — outside the candy-code
     * src an env roster cannot see them, and a caller that composes the two
     * sources composes only for the account literally named 'default'.
     */
    public const APP_ID_ENV = 'MSTEAMS_APP_ID';
    public const APP_PASSWORD_ENV = 'MSTEAMS_APP_PASSWORD';
    public const TENANT_ID_ENV = 'MSTEAMS_TENANT_ID';
    public const AUTH_TENANT_ENV = 'MSTEAMS_AUTH_TENANT';

    /**
     * The shared authority a multi-tenant bot registration mints its token
     * against. Bot Framework refuses a multi-tenant bot's outbound calls when
     * the token comes from the home directory, so such a bot names this as
     * its `authTenant` while `tenantId` stays the directory GUID the tenant
     * floor compares (the Teams Developer Portal registers multi-tenant bots).
     */
    public const BOT_FRAMEWORK_AUTHORITY = 'botframework.com';

    private readonly ChannelsStore $engine;

    public function __construct(string $path, ?CredentialWriter $writer = null)
    {
        $this->engine = new ChannelsStore($path, false, $writer);
    }

    /**
     * Is $value shaped like an AAD tenant GUID? A tenant id is a GUID;
     * anything else is a typo or a hostile config. 'common', 'organizations'
     * and domain names are valid authority paths, but the single-tenant floor
     * compares activities against this exact value, so a shared name would
     * refuse every conversation.
     */
    public static function isTenantGuid(string $value): bool
    {
        return \preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }

    /**
     * Is $value an acceptable token authority? Either a directory GUID (a
     * single-tenant bot whose authority differs from the floor is legal, if
     * unusual) or the Bot Framework shared authority. 'common' and
     * 'organizations' are refused: the client_credentials grant cannot use
     * them, so the first reply would fail far from the cause.
     */
    public static function isAuthTenant(string $value): bool
    {
        return self::isTenantGuid($value) || \strcasecmp($value, self::BOT_FRAMEWORK_AUTHORITY) === 0;
    }

    /** The engine, for doors (PairingCodes) that compose over the same file. */
    public function engine(): ChannelsStore
    {
        return $this->engine;
    }

    /**
     * Same file the P1 core's ChannelsStore owns (one store, two writers);
     * the path shape is shared and lives in the engine.
     */
    public static function pathIn(string $configDir): string
    {
        return ChannelsStore::pathIn($configDir);
    }

    /**
     * Shared whole-record mutate/write discipline — see the engine's
     * mutate(): the writer is required, the change closure must return the
     * whole record at version 1, and the version rides out stamped.
     *
     * @param \Closure(array<string, mixed>): array<string, mixed> $mutate
     * @return array<string, mixed>
     */
    public function mutate(\Closure $mutate): array
    {
        return $this->engine->mutate($mutate);
    }

    /**
     * The account's credential triple, or null when any leg is missing.
     *
     * All-or-nothing on purpose — a tenant without an app (or the reverse)
     * cannot mint a token, and half-trusting it would defer the complaint to
     * the first dial. Surrounding spaces are trimmed at the boundary; a
     * secret never gains one legitimately.
     *
     * `authTenant` is optional and rides along only when the row carries a
     * non-blank string: it is the token authority, not a credential, so its
     * absence never voids the triple (the authority then is `tenantId`).
     *
     * @return array{appId:string, appPassword:string, tenantId:string, authTenant?:string}|null
     */
    public function msteamsCredentials(string $account): ?array
    {
        $row = $this->engine->account($this->engine->read(), 'msteams', $account) ?? [];
        $clean = [];
        foreach (['appId', 'appPassword', 'tenantId'] as $field) {
            $value = $row[$field] ?? null;
            if (!is_string($value)) {
                return null;
            }
            $value = trim($value);
            if ($value === '') {
                return null;
            }
            $clean[$field] = $value;
        }
        $authTenant = $row['authTenant'] ?? null;
        if (is_string($authTenant) && trim($authTenant) !== '') {
            $clean['authTenant'] = trim($authTenant);
        }

        return $clean;
    }

    /**
     * Every configured account id, whatever the record's other platforms
     * hold.
     *
     * @return list<string>
     */
    public function msteamsAccounts(): array
    {
        return $this->engine->accounts('msteams');
    }

    /**
     * The pairing allowlist for one account (docs/SPEC.md §7.3's user-tier DM list).
     *
     * @return list<string>
     */
    public function msteamsAllowUsers(string $account): array
    {
        return $this->engine->allowUsers('msteams', $account);
    }

    /**
     * Write the pairing ledger and the allowlist for one account (extra
     * merges ride along for boot-time registration). Pending and allowlist
     * writes share this seam so a code can never be consumed without its
     * allowlist row landing in the same record.
     *
     * @param array<string, array<string, mixed>> $pending
     * @param list<string> $allowUsers
     * @param array<string, mixed> $extra
     */
    public function writeMsteamsPairing(string $account, array $pending, array $allowUsers, array $extra = []): void
    {
        $this->engine->writePairing('msteams', $account, $pending, $allowUsers, $extra);
    }

    /**
     * The parsed record — every guard in the engine's read ladder, with
     * Teams' silent-fresh ancestor posture: an unsearchable directory reads
     * as an honest fresh store here, never a refusal.
     *
     * @return array<string, mixed>
     */
    public function read(): array
    {
        return $this->engine->read();
    }

    public function path(): string
    {
        return $this->engine->path();
    }

    /**
     * One account row from a freshly parsed record; Policy decisions belong
     * to the caller, this only reads.
     *
     * @param array<string, mixed> $contents
     * @param 'discord'|'msteams' $platform
     * @return array<string, mixed>|null
     */
    public function account(array $contents, string $platform, string $account): ?array
    {
        return $this->engine->account($contents, $platform, $account);
    }
}
