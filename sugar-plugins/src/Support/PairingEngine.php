<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Support;

/**
 * DM pairing codes (docs/SPEC.md §7.3 shared law, carried lib-side by
 * P4-10C so the two channel bundles stop shipping drift-twins of it): the
 * default gate for who may talk to the bot in a personal chat.
 *
 * A stranger DMs the bot → they get an 8-glyph code valid for one hour; an
 * approver runs the bundle's approve command; approval appends the peer's
 * platform id to the account's allowlist inside channels.json (0600, user
 * tier — never config.json). The alphabet excludes the glyphs 0/O/1/I so a
 * code survives being read over a voice channel or typed from a phone.
 *
 * Redaction law: every minted code is registered with TextSafety the moment
 * it exists, so it can never ride an outbound transcript chunk — the one
 * legitimate surface is the direct reply to the requester (and the list
 * answer to an approver), both written by this class's callers
 * deliberately. Codes ride the log only as event names.
 *
 * All state lives in the store row under pairingPending:
 *   code => {userId, createdAt, expiresAt, lastReminderAt}
 * so a restart mid-window loses nothing and the ≤3-pending / ≤1-reminder
 * per hour caps are enforced against disk truth, not memory.
 *
 * The kind/state vocabularies ('paired'|'new'|'pending'|'silent'|'full',
 * 'granted'|'unknown'|'malformed') are machine interfaces between this
 * engine and the bundle's command layer, never user-facing copy — each
 * bundle renders its own wording from them under its own i18n law.
 */
final class PairingEngine
{
    /** No 0/O/1/I — every glyph is unambiguous when spoken or hand-typed. */
    public const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public const CODE_LENGTH = 8;

    public const TTL_SECONDS = 3600;

    public const MAX_PENDING = 3;

    /**
     * Deliberately equal to TTL_SECONDS: the reminder window reopens exactly
     * when the code minted beside it expires, and livePending() prunes dead
     * rows before that window is ever consulted — so a peer who waits out the
     * hour is handed a freshly minted code, never a re-announcement of a dead
     * one. Change one constant and the other must move with it; the rotation
     * test pins the defense for manually decoupled stale rows.
     */
    public const REMINDER_SECONDS = 3600;

    public function __construct(
        private readonly ChannelsStore $store,
        private readonly TextSafety $safety,
        private readonly string $platform,
    ) {
    }

    /**
     * Decide what a DM from $peerId should see. Returns a shape, never
     * throws for ordinary flow:
     *   ['kind' => 'paired']                 — allowlist already has them
     *   ['kind' => 'new', 'code' => ...]     — freshly minted, show the code
     *   ['kind' => 'pending', 'code' => ...] — reminder window reopened, re-show
     *   ['kind' => 'silent', 'code' => ...]  — pending, reminder not due: say nothing
     *   ['kind' => 'full']                   — pending cap reached
     *
     * @return array{kind:string, code?:string}
     */
    public function request(string $account, string $peerId, ?int $now = null): array
    {
        $now ??= time();
        $pending = $this->livePending($account, $now);
        $allowUsers = $this->store->allowUsers($this->platform, $account);

        if (in_array($peerId, $allowUsers, true)) {
            return ['kind' => 'paired'];
        }

        foreach ($pending as $code => $entry) {
            if (($entry['userId'] ?? null) !== $peerId) {
                continue;
            }

            $lastReminder = (int) ($entry['lastReminderAt'] ?? 0);
            if ($now - $lastReminder >= self::REMINDER_SECONDS) {
                $pending[$code]['lastReminderAt'] = $now;
                $this->store->writePairing($this->platform, $account, $pending, $allowUsers);

                return ['kind' => 'pending', 'code' => (string) $code];
            }

            return ['kind' => 'silent', 'code' => (string) $code];
        }

        if (count($pending) >= self::MAX_PENDING) {
            return ['kind' => 'full'];
        }

        $code = $this->mintCode($pending);
        $pending[$code] = [
            'userId' => $peerId,
            'createdAt' => $now,
            'expiresAt' => $now + self::TTL_SECONDS,
            'lastReminderAt' => $now,
        ];
        $this->store->writePairing($this->platform, $account, $pending, $allowUsers);
        $this->safety->addSecret($code);

        return ['kind' => 'new', 'code' => $code];
    }

    /**
     * Redeem a code: exactly one live entry matches, it is removed, and its
     * userId joins the allowlist in the same atomic write. The 3-state
     * answer is the superset of both bundles' historical contracts — a
     * bundle that wants a bare id maps 'granted' through and collapses the
     * rest, a bundle that wants the notice kind reads the state directly.
     *
     * 'malformed' (a stored row with no requester id) is NOT burned:
     * 044 learned that consuming it turned the honest "no such code" into a
     * lie that punished the peer whose id would eventually show.
     *
     * @return array{state:string, userId?:string}
     */
    public function approveState(string $account, string $code, ?int $now = null): array
    {
        $now ??= time();
        $pending = $this->livePending($account, $now);
        if (!isset($pending[$code])) {
            return ['state' => 'unknown'];
        }

        $userId = strval($pending[$code]['userId'] ?? '');
        if ($userId === '') {
            return ['state' => 'malformed'];
        }

        unset($pending[$code]);
        $allowUsers = $this->store->allowUsers($this->platform, $account);
        if (!in_array($userId, $allowUsers, true)) {
            $allowUsers[] = $userId;
        }
        $this->store->writePairing($this->platform, $account, $pending, $allowUsers);

        return ['state' => 'granted', 'userId' => $userId];
    }

    /**
     * Boot hook (040): a restart builds a fresh TextSafety carrying only the
     * tokens, so codes minted before the restart stay un-redacted until re-
     * registered here. livePending() prunes dead rows on the way, so only
     * codes that can still be answered join the roster.
     *
     * @param list<string> $accounts
     */
    public function registerLiveSecrets(array $accounts, ?int $now = null): void
    {
        $now ??= time();
        foreach ($accounts as $account) {
            foreach (array_keys($this->livePending($account, $now)) as $code) {
                $this->safety->addSecret(strval($code));
            }
        }
    }

    public function isPaired(string $account, string $peerId): bool
    {
        return in_array($peerId, $this->store->allowUsers($this->platform, $account), true);
    }

    /**
     * The approved roster (§7.3's user-tier allowlist) — the DM policy door
     * unions this with the settings' allowFrom names.
     *
     * @return list<string>
     */
    public function allowUsers(string $account): array
    {
        return $this->store->allowUsers($this->platform, $account);
    }

    /**
     * Live pending codes for the approver's list command — the approver-
     * facing surface (TextSafety would redact these in any transcript-
     * routed chunk, so the list must be delivered directly, never through
     * the deliver path).
     *
     * @return list<array{code:string, userId:string, expiresAt:int}>
     */
    public function pending(string $account, ?int $now = null): array
    {
        $now ??= time();
        $rows = [];
        foreach ($this->livePending($account, $now) as $code => $entry) {
            $rows[] = [
                'code' => strval($code),
                'userId' => strval($entry['userId'] ?? ''),
                'expiresAt' => (int) ($entry['expiresAt'] ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * Public on purpose: the bundle classes keep their own private mintCode
     * delegators (their mirror suites reflect the private name), and a
     * private method cannot be reached across classes. Nothing outside the
     * pairing flow should mint codes.
     *
     * Length 8 from the unambiguous alphabet, collision-checked against the
     * live pending set. random_int only — no time-seeded mt_rand.
     *
     * @param array<array-key, mixed> $pending
     */
    public function mintCode(array $pending): string
    {
        $top = strlen(self::ALPHABET) - 1;
        do {
            $code = '';
            for ($i = 0; $i < self::CODE_LENGTH; $i++) {
                $code .= self::ALPHABET[random_int(0, $top)];
            }
        } while (isset($pending[$code]));

        return $code;
    }

    /**
     * Pending entries with every expired one dropped — and the drop
     * persisted, so disk never carries dead codes forward.
     *
     * @return array<array-key, array<string, mixed>>
     */
    private function livePending(string $account, int $now): array
    {
        $contents = $this->store->read();
        $row = $this->store->account($contents, $this->platform, $account) ?? [];
        $raw = $row['pairingPending'] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        $live = [];
        $pruned = false;
        foreach ($raw as $code => $entry) {
            // A code made only of digits comes back from JSON as an int
            // key; rejecting non-strings here would prune a live code on
            // every read. Both shapes are the same code to this engine.
            if (!is_array($entry) || !(is_string($code) || is_int($code)) || (int) ($entry['expiresAt'] ?? 0) <= $now) {
                $pruned = true;
                continue;
            }

            $live[$code] = $entry;
        }

        if ($pruned) {
            $this->store->writePairing($this->platform, $account, $live, $this->store->allowUsers($this->platform, $account));
        }

        return $live;
    }
}
