<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Support;

/**
 * The bridge's sidecar: channel↔session bindings, durable cursors, the
 * per-session last-active conversation (outbound reply address), and the
 * inbound dedupe ledger.
 *
 * (SM-UNIFY, Batch-H ruling 2026-12-11) The storage machinery — schema,
 * the version ladder, the private-file discipline, and every SQL operation
 * the two channel bundles ran byte-identical — now lives once in
 * {@see \SugarCraft\Plugins\Support\SqliteSessionStore}. This class keeps
 * the DISCORD FAMILY's semantics on top of it: the claim-machine states
 * ('pending'/'confirmed'/'stale'), the boot orphan sweep, the horizon
 * janitor's discord spelling, and the public surface every caller (the
 * channel, ConversationRouter, the bundle tests) already names. The union
 * ledger also carries msteams' confirmed_at column; nothing here reads it.
 *
 * Key grammar (docs/SPEC.md §9.1): `<platform>:<account>:<channel-or-thread-id>` —
 *   discord:<account>:<channelId>            (a channel, or its thread id)
 *   msteams:<account>:<conversationId>       (personal | groupChat | channel)
 *
 * Cursors: `last_seq` is the highest durable seq this binding has SEEN; the
 * bridge replays from it after every restart and after every serve-socket
 * gap (`session.subscribe {sessionId, afterSeq}` — replay-on-gap is a
 * protocol feature, SessionFeed::subscribe). The map is the bridge's
 * at-least-once guarantee; the serve idempotencyKey replay-cache (5 min /
 * 1000) absorbs re-sends inside it.
 *
 * MUTABLE ON PURPOSE: one open SQLite connection of the daemon.
 */
final class SessionMap implements \SugarCraft\Plugins\Bridge\SessionStore
{
    /**
     * The schema's own version (041), gated by the shared ledger the way
     * CredentialStore gates its file (CURRENT_VERSION + loud refusal).
     * (SM-UNIFY) This is now the UNION version — the ledger every channel
     * bundle opens carries both families' claim columns — so the window
     * reads 2 where this bundle once shipped 1. Three tables were created
     * by versionless code, so version 0 with existing tables is the legacy
     * shape — the ladder migrates it once and stamps. A FUTURE version is
     * refused loudly with the repair named; sidecar rows are caches of
     * bindings and reply-refs, never history worth an automatic rewind.
     */
    public const SCHEMA_VERSION = 2;

    /**
     * (042) how long a binding/reply-ref may sit untouched before the
     * periodic sweep releases it. Deliberately a constant, not a settings
     * key: a second help-blob fan-out was refused — a future tunable key
     * is a REPORT row. 180 d amply outlives any real conversation while
     * keeping the store from growing monotonically forever.
     */
    public const BINDING_HORIZON_DAYS = 180;

    private \SugarCraft\Plugins\Support\SqliteSessionStore $store;

    public function __construct(
        public readonly string $path,
    ) {
        $this->store = new \SugarCraft\Plugins\Support\SqliteSessionStore(
            $path,
            // Boot orphan sweep (043): at open time nothing is in flight in
            // THIS process, so every surviving 'pending' row is a message
            // whose dispatch died with a previous process — mark it 'stale'
            // so the platform's redelivery re-processes it instead of
            // hitting the duplicate suppress. Runs inside the store's
            // private window, after every column it touches exists and
            // before the version stamp moves, so the write cannot leak
            // sidecars past the 0600 law — exactly where it ran when this
            // class owned the schema.
            duringPrivateWindow: static function (\PDO $db): void {
                $db->exec("UPDATE seen_inbound SET state = 'stale' WHERE state = 'pending'");
            },
        );
    }

    /**
     * Bind (or re-bind) a key to a session. When the re-bind SWITCHES
     * sessions the cursor resets to 0: `last_seq` records what this
     * binding has seen of the session it watches, and a fresh session
     * starts its own seq space — carrying the old session's high
     * cursor across would make the router's durable gate swallow the
     * new session's first events (cc-review-1111 M-7 deafness). A
     * same-session re-bind keeps the cursor: it never moves backwards.
     */
    public function bind(string $key, string $sessionId, ?string $peerId = null): void
    {
        $this->store->bind($key, $sessionId, $peerId);
    }

    public function sessionIdFor(string $key): ?string
    {
        return $this->store->sessionIdFor($key);
    }

    /** @return list<array{key: string, sessionId: string, lastSeq: int}> */
    public function allBindings(): array
    {
        return $this->store->allBindings();
    }

    public function cursor(string $key): int
    {
        return $this->store->cursor($key);
    }

    /**
     * Greatest-wins cursor move: replayed and live events both pass through,
     * and an out-of-order (re)delivery must never walk a cursor backwards.
     */
    public function noteSeq(string $key, int $seq): void
    {
        $this->store->noteSeq($key, $seq);
    }

    /**
     * Move every binding that shares this session. One session can back
     * several keys (the `main` DM scope collapses them); a cursor that
     * walked per-key would double-answer the collapse.
     */
    public function noteSeqForSession(string $sessionId, int $seq): void
    {
        $this->store->noteSeqForSession($sessionId, $seq);
    }

    public function cursorForSession(string $sessionId): int
    {
        return $this->store->cursorForSession($sessionId);
    }

    /** The most recent conversation a session answered to (outbound address). */
    public function rememberConversation(string $sessionId, string $key, array $ref): void
    {
        $this->store->rememberConversation($sessionId, $key, $ref);
    }

    /** @return array{key: string, ref: array<string, mixed>}|null */
    public function lastConversation(string $sessionId): ?array
    {
        $row = $this->store->conversationRow($sessionId);
        if ($row === null) {
            return null;
        }
        $ref = \json_decode((string) $row['ref_json'], true);

        return ['key' => (string) $row['key'], 'ref' => \is_array($ref) ? $ref : []];
    }

    /**
     * The re-process horizon (043): a 'pending' row older than this cannot
     * belong to a live dispatch — an inbound reaches its confirm within
     * seconds — so it is treated as orphaned even without a boot in
     * between. Re-claims refresh seen_at, so a poison id that keeps
     * crashing only replays once per horizon. pruneSeen is judged by that
     * last touch: an id that keeps being re-claimed stays inside the prune
     * horizon while the storm lasts and is deleted only once the replays
     * stop — not mid-storm (candy-discord-058 precision).
     */
    public const CLAIM_GRACE_SECONDS = 300;

    /**
     * First delivery wins for one platform message id — with a crash
     * window (043): the claim is 'pending' until the dispatch is enqueued
     * (confirmInbound). A redelivery that finds a 'stale' row (the boot
     * orphan sweep's doing) or a 'pending' row past the horizon
     * re-processes; platform at-least-once intent beats bundle-once
     * caution. A redelivery inside the live window (fresh pending, not
     * yet confirmed) still suppresses, as before.
     *
     * Discord-family claim-machine SQL, run over the shared ledger's
     * connection: this is the state column's family, so it stays here.
     */
    public function claimInbound(string $platform, string $inboundId, ?int $now = null): bool
    {
        $now ??= \time();
        $db = $this->store->pdo();
        $stmt = $db->prepare(
            "INSERT INTO seen_inbound (platform, inbound_id, seen_at, state) VALUES (:p, :i, :now, 'pending')
             ON CONFLICT(platform, inbound_id) DO NOTHING",
        );
        $stmt->execute(['p' => $platform, 'i' => $inboundId, 'now' => $now]);
        if ($stmt->rowCount() === 1) {
            return true;
        }

        $look = $db->prepare('SELECT state, seen_at FROM seen_inbound WHERE platform = :p AND inbound_id = :i');
        $look->execute(['p' => $platform, 'i' => $inboundId]);
        $row = $look->fetch();
        $orphaned = $row !== false && ((string) $row['state'] === 'stale'
            || ((string) $row['state'] === 'pending' && $now - (int) $row['seen_at'] > self::CLAIM_GRACE_SECONDS));
        if (!$orphaned) {
            return false;
        }

        $db->prepare('UPDATE seen_inbound SET state = \'pending\', seen_at = :now WHERE platform = :p AND inbound_id = :i')
            ->execute(['now' => $now, 'p' => $platform, 'i' => $inboundId]);

        return true;
    }

    /**
     * The honest "we have it now" moment: the dispatch was enqueued (or the
     * command was handed to its handler), so a later redelivery of this id
     * must suppress even after the process that confirmed it dies.
     */
    public function confirmInbound(string $platform, string $inboundId): void
    {
        $this->store->pdo()->prepare("UPDATE seen_inbound SET state = 'confirmed' WHERE platform = :p AND inbound_id = :i AND state = 'pending'")
            ->execute(['p' => $platform, 'i' => $inboundId]);
    }

    /** The current state of one inbound claim ('pending'|'confirmed'|'stale'), or null. Test/ops surface. */
    public function inboundState(string $platform, string $inboundId): ?string
    {
        $stmt = $this->store->pdo()->prepare('SELECT state FROM seen_inbound WHERE platform = :p AND inbound_id = :i');
        $stmt->execute(['p' => $platform, 'i' => $inboundId]);
        $row = $stmt->fetch();

        return $row === false ? null : (string) $row['state'];
    }

    /**
     * Trim the dedupe ledger to $keep days so the sidecar stays bounded.
     * Rows are judged by their last touch: a re-claimed id refreshes
     * seen_at and survives the cut while its replays continue (058).
     */
    public function pruneSeen(int $days = 7): void
    {
        $this->store->pruneSeen($days);
    }

    /**
     * (042) Release bindings and reply-refs untouched past the horizon.
     * A binding older than months belongs to a conversation nobody will
     * resume from the sidecar; the router's bind() re-creates what a fresh
     * inbound needs, so the sweep is pure janitor work. Rides the
     * pruneSeen cadence at the DiscordChannel call site. (SM-UNIFY) the
     * two-DELETE janitor is the shared ledger's; the horizon default and
     * the discord method name stay this bundle's.
     */
    public function sweepStaleBindings(int $days = self::BINDING_HORIZON_DAYS): void
    {
        $this->store->pruneIdleBindings($days);
    }

    /** @return list<string> */
    public function bindingsOfSession(string $sessionId): array
    {
        return $this->store->bindingsOfSession($sessionId);
    }

    public function forget(string $key): void
    {
        $this->store->forget($key);
    }
}
