<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Support;

use SugarCraft\Plugins\Support\PairingEngine;

/**
 * DM pairing codes (docs/SPEC.md §7.3): the default gate for who may talk to
 * the bot in a DM.
 *
 * A stranger DMs the bot → they get an 8-character code valid for one hour;
 * an approver runs /pair grant CODE (/pair approve is a deprecated alias);
 * approval appends the peer's Discord id to the account's allowlist inside
 * channels.json (0600, user tier — never config.json). The alphabet excludes
 * the glyphs 0/O/1/I so a code survives being read over a voice channel or
 * typed from a phone.
 *
 * Redaction law: every minted code is registered with TextSafety the moment
 * it exists, so it can never ride an outbound transcript chunk — the one
 * legitimate surface is the direct reply to the requester (and the /pair
 * list answer to an approver), both written by this class's callers
 * deliberately. Codes ride the log only as event names.
 *
 * All state lives in the store row under pairingPending:
 *   code => {userId, createdAt, expiresAt, lastReminderAt}
 * so a restart mid-window loses nothing and the ≤3-pending / ≤1-reminder
 * per hour caps are enforced against disk truth, not memory.
 *
 * P4-10C moved the engine itself into sugar-plugins (PairingEngine): the
 * mint, the caps, the reminder window, the three-state redeem and the
 * expired-row disk prune. This door keeps Discord's shape — the array
 * answer its callers read, the registerLiveSecrets boot hook (040), and
 * the named platform — and shares the law with the Teams bundle instead of
 * re-implementing it. The private mintCode delegator below stays on purpose
 * for the mirror suite's reflection leg.
 */
final class PairingCodes
{
    public const ALPHABET = PairingEngine::ALPHABET;
    public const CODE_LENGTH = PairingEngine::CODE_LENGTH;
    public const TTL_SECONDS = PairingEngine::TTL_SECONDS;
    public const MAX_PENDING = PairingEngine::MAX_PENDING;
    /**
     * Deliberately equal to TTL_SECONDS: the reminder window reopens exactly
     * when the code minted beside it expires, and livePending() prunes dead
     * rows before that window is ever consulted — so a peer who waits out the
     * hour is handed a freshly minted code, never a re-announcement of a dead
     * one. Change one constant and the other must move with it; the rotation
     * test pins the defense for manually decoupled stale rows.
     */
    public const REMINDER_SECONDS = PairingEngine::REMINDER_SECONDS;

    private readonly PairingEngine $engine;

    public function __construct(CredentialStore $store, TextSafety $safety)
    {
        $this->engine = new PairingEngine($store->engine(), $safety, 'discord');
    }

    /**
     * Decide what a DM from $peerId should see. Returns a shape, never
     * throws for ordinary flow:
     *   ['kind' => 'paired']                — allowlist already has them
     *   ['kind' => 'new', 'code' => ...]    — freshly minted, show the code
     *   ['kind' => 'pending', 'code' => ...]— reminder window reopened, re-show
     *   ['kind' => 'silent', 'code' => ...] — pending, reminder not due: say nothing
     *   ['kind' => 'full']                  — pending cap reached
     *
     * @return array{kind:string, code?:string}
     */
    public function request(string $account, string $peerId, ?int $now = null): array
    {
        return $this->engine->request($account, $peerId, $now);
    }

    /**
     * Redeem a code: exactly one pending entry matches, it is removed, and
     * its userId joins the allowlist in the same atomic write.
     *
     * A stored entry with no requester is answered 'malformed' and NOT
     * burned (044: burning it made the honest answer no-match a lie); the
     * row stays pending and expires like any dead one.
     *
     * @return array{state:string, userId?:string}
     */
    public function approve(string $account, string $code, ?int $now = null): array
    {
        return $this->engine->approveState($account, $code, $now);
    }

    /**
     * Re-register live pending codes into a freshly built TextSafety (040).
     *
     * Codes minted before a restart are registered with the PREVIOUS safety
     * object and vanish with it: a restart builds a fresh TextSafety carrying
     * only the tokens, so codes minted before the restart stay un-redacted
     * until re-registered here. livePending() prunes dead rows on the way,
     * so only codes that can still be answered join the roster.
     */
    public function registerLiveSecrets(array $accounts, ?int $now = null): void
    {
        $this->engine->registerLiveSecrets($accounts, $now);
    }

    public function isPaired(string $account, string $peerId): bool
    {
        return $this->engine->isPaired($account, $peerId);
    }

    /**
     * The approved roster (docs/SPEC.md §7.3's user-tier allowlist) — the DM policy door
     * unions this with the settings' allowFrom names.
     *
     * @return list<string>
     */
    public function allowUsers(string $account): array
    {
        return $this->engine->allowUsers($account);
    }

    /**
     * Live pending codes for /pair list — the approver-facing surface
     * (TextSafety would redact these in any transcript-routed chunk, so
     * the list must be delivered directly, never through deliver()).
     *
     * @return list<array{code:string, userId:string, expiresAt:int}>
     */
    public function pending(string $account, ?int $now = null): array
    {
        return $this->engine->pending($account, $now);
    }

    /**
     * 8 letters/digits from the unambiguous alphabet, collision-checked
     * against the live pending set. random_int only — no time-seeded
     * mt_rand. Delegator kept for the mirror suite's reflection leg; the
     * law itself lives in the engine.
     *
     * @param array<string, mixed> $pending
     */
    private function mintCode(array $pending): string
    {
        return $this->engine->mintCode($pending);
    }
}
