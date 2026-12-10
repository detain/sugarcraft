<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Support;

use SugarCraft\Plugins\Support\PairingEngine;

/**
 * DM pairing codes (docs/SPEC.md §7.3 shared law — this bundle re-states it
 * verbatim): the default gate for who may talk to the bot in a personal chat.
 *
 * A stranger DMs the bot → they get an 8-glyph code valid for one hour; an
 * approver runs /pair approve CODE; approval appends the peer's Teams aad
 * object id to the account's allowlist inside channels.json (0600, user
 * tier — never config.json). The alphabet excludes the glyphs 0/O/1/I so a
 * code survives being read over a voice channel or typed from a phone.
 *
 * Redaction law: every minted code is registered with TextSafety the
 * moment it exists, so it can never ride an outbound transcript chunk —
 * the one legitimate surface is the direct reply to the requester (and
 * the /pair list answer to an approver), both written by this class's
 * callers deliberately. Codes ride the log only as event names.
 *
 * All state lives in the store row under pairingPending:
 *   code => {userId, createdAt, expiresAt, lastReminderAt}
 * so a restart mid-window loses nothing and the ≤3-pending / ≤1-reminder
 * per hour caps are enforced against disk truth, not memory.
 *
 * P4-10C moved the engine itself into sugar-plugins (PairingEngine): the
 * mint, the caps, the reminder window, the redeem and the expired-row disk
 * prune. This door keeps Teams's shape — the nullable-string answer its
 * callers read (the engine's three states map unknown and malformed to
 * null exactly as this door always did), the named platform, and no
 * boot-time re-registration hook — and shares the law with the Discord
 * bundle instead of re-implementing it. The private mintCode delegator
 * below stays on purpose for the mirror suite's reflection leg.
 */
final class PairingCodes
{
    public const ALPHABET = PairingEngine::ALPHABET;
    public const CODE_LENGTH = PairingEngine::CODE_LENGTH;
    public const TTL_SECONDS = PairingEngine::TTL_SECONDS;
    public const MAX_PENDING = PairingEngine::MAX_PENDING;
    /**
     * Deliberately equal to TTL_SECONDS (the shared law's own defense, first
     * written Discord-side and pinned here byte-for-byte): the reminder
     * window reopens exactly when the code minted beside it expires, and
     * livePending() prunes dead rows before that window is ever consulted —
     * so a peer who waits out the hour is handed a freshly minted code,
     * never a re-announcement of a dead one.
     */
    public const REMINDER_SECONDS = PairingEngine::REMINDER_SECONDS;

    private readonly PairingEngine $engine;

    public function __construct(CredentialStore $store, TextSafety $safety)
    {
        $this->engine = new PairingEngine($store->engine(), $safety, 'msteams');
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
     * Redeem a code for its peer id: exactly one pending entry matches, it
     * is removed, and its userId joins the allowlist in the same atomic
     * write. Returns the paired user id, or null for no/such/expired code.
     *
     * The shared engine answers in three states (granted / unknown /
     * malformed); this door keeps its old two-value shape — an id-less
     * (malformed) code is unapprovable AND unburrnable (msteams-21: burning
     * it punishes a retry when the requester's id eventually shows), so it
     * maps to null here exactly like an unknown one, and the row stays
     * pending to expire on its own. The caller owns the distinct notice.
     */
    public function approve(string $account, string $code, ?int $now = null): ?string
    {
        $state = $this->engine->approveState($account, $code, $now);

        return $state['state'] === 'granted' ? (string) $state['userId'] : null;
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
     * Length 8 from the unambiguous alphabet, collision-checked against the
     * live pending set. random_int only — no time-seeded mt_rand.
     * Delegator kept for the mirror suite's reflection leg; the law itself
     * lives in the engine.
     *
     * @param array<string, mixed> $pending
     */
    private function mintCode(array $pending): string
    {
        return $this->engine->mintCode($pending);
    }
}
