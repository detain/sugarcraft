<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Support;

/**
 * The bridge's sidecar: channel↔session bindings, durable cursors, the
 * per-session last-active conversation (outbound reply address), the
 * account-scoped Teams reply ledger, and the inbound dedupe ledger.
 *
 * (SM-UNIFY, Batch-H ruling 2026-12-11) The storage machinery — schema,
 * the version ladder, the private-file discipline, and every SQL operation
 * the two channel bundles ran byte-identical — now lives once in
 * {@see \SugarCraft\Plugins\Support\SqliteSessionStore}. This class keeps
 * the MSTEAMS family's semantics on top of it: the confirmed_at two-state
 * claim machine (Teams retries a webhook POST whose answer was slow; a
 * confirmed row is owned for good), the account-scoped
 * teams_conversations ledger, the pruning janitor's msteams spelling, and
 * the public surface every caller (the channel, ConversationRouter, the
 * bundle tests) already names. The union ledger also carries discord's
 * state column; nothing here reads it.
 *
 * Key grammar (docs/SPEC.md §9.1): `<platform>:<account>:<channel-or-thread-id>` —
 *   msteams:<account>:<conversationId>       (personal | groupChat | channel)
 * with the peer appended by dmScope rung on personal chats. The
 * `msteams:<account>:` spelling is the one SessionMap's sibling bundle
 * documented for this grammar since P1; replies expire in Teams (docs/SPEC.md §8.6), so
 * the last_conversation row is the durable reply address the REST layer
 * re-keys from when an activity id goes stale.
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
     * The schema this code writes (msteams-22, see the user_version door).
     * (SM-UNIFY) This is now the UNION version — the ledger every channel
     * bundle opens carries both families' claim columns — so it reads the
     * same 2 this bundle already shipped. The door itself lives in the
     * shared ledger, CredentialStore-style: a shape you do not understand
     * is refused, never half-believed.
     */
    public const SCHEMA_VERSION = 2;

    /** msteams-22: idle bindings/reply-addresses older than this are pruned. */
    public const BINDING_KEEP_DAYS = 180;

    /**
     * msteams-25: how long a CLAIMED-but-unconfirmed inbound id stays owned.
     * Teams delivers at-least-once; a bundle killed between claim and enqueue
     * must let the redelivery back in, but not while the first dispatch is
     * plausibly still in flight.
     */
    public const CLAIM_GRACE_SECONDS = 300;

    private \SugarCraft\Plugins\Support\SqliteSessionStore $store;

    public function __construct(
        public readonly string $path,
    ) {
        // No boot sweep in this family: the two-state machine here keys on
        // confirmed_at and the grace window, so an orphaned claim re-opens
        // itself once the window passes — no restart-time marking needed.
        // The ledger's private window covers schema settling only, exactly
        // the shape this constructor owned before the lift.
        $this->store = new \SugarCraft\Plugins\Support\SqliteSessionStore($path);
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
     * Remember the reply address of a conversation the bot has served (the
     * proactive-notify door only speaks to conversations it has seen). The
     * stored ref carries the serviceUrl Microsoft last sent for it.
     *
     * (SM-UNIFY) the teams_conversations table is the shared ledger's union
     * shape; this family is its only writer, so the door stays here.
     *
     * @param array<string,mixed> $ref
     */
    public function rememberTeamsConversation(string $account, string $conversationId, array $ref): void
    {
        $stmt = $this->store->pdo()->prepare(
            'INSERT INTO teams_conversations (account, conversation_id, ref_json, updated_at)
             VALUES (:account, :conversation, :ref, :now)
             ON CONFLICT(account, conversation_id) DO UPDATE SET ref_json = excluded.ref_json, updated_at = excluded.updated_at',
        );
        $stmt->execute([
            'account' => $account,
            'conversation' => $conversationId,
            'ref' => (string) \json_encode($ref, \JSON_THROW_ON_ERROR),
            'now' => \time(),
        ]);
    }

    /** @return array<string,mixed>|null */
    public function teamsConversation(string $account, string $conversationId): ?array
    {
        $stmt = $this->store->pdo()->prepare('SELECT ref_json FROM teams_conversations WHERE account = :account AND conversation_id = :conversation');
        $stmt->execute(['account' => $account, 'conversation' => $conversationId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $ref = \json_decode((string) $row['ref_json'], true);

        return \is_array($ref) ? $ref : null;
    }

    /**
     * msteams-25: the two-state claim. Teams retries a webhook POST when the
     * answer is slow — at-least-once + bridge restarts both re-present the
     * same activity id. INSERT wins the pending row; a redelivery is
     * suppressed while the first dispatch is plausibly in flight, and stays
     * suppressed once confirmed. An UNCONFIRMED row older than the grace
     * window is a crash between claim and enqueue — the redelivery
     * reprocesses rather than the message silently dying with the process.
     *
     * This family's claim-machine SQL, run over the shared ledger's
     * connection: this is the confirmed_at column's family, so it stays here.
     */
    public function claimInbound(string $platform, string $inboundId): bool
    {
        $now = \time();
        $stmt = $this->store->pdo()->prepare(
            'INSERT INTO seen_inbound (platform, inbound_id, seen_at, confirmed_at) VALUES (:p, :i, :now, NULL)
             ON CONFLICT(platform, inbound_id) DO NOTHING',
        );
        $stmt->execute(['p' => $platform, 'i' => $inboundId, 'now' => $now]);
        if ($stmt->rowCount() === 1) {
            return true;
        }

        $reclaim = $this->store->pdo()->prepare(
            'UPDATE seen_inbound SET seen_at = :now
             WHERE platform = :p AND inbound_id = :i AND confirmed_at IS NULL AND seen_at < :stale',
        );
        $reclaim->execute([
            'now' => $now,
            'p' => $platform,
            'i' => $inboundId,
            'stale' => $now - self::CLAIM_GRACE_SECONDS,
        ]);

        return $reclaim->rowCount() === 1;
    }

    /** msteams-25: the enqueue settled — this inbound id is owned for good. */
    public function confirmInbound(string $platform, string $inboundId): void
    {
        $this->store->pdo()->prepare('UPDATE seen_inbound SET confirmed_at = :now WHERE platform = :p AND inbound_id = :i')
            ->execute(['now' => \time(), 'p' => $platform, 'i' => $inboundId]);
    }

    /** Trim the dedupe ledger to $keep days so the sidecar stays bounded. */
    public function pruneSeen(int $days = 7): void
    {
        $this->store->pruneSeen($days);
    }

    /**
     * msteams-22: sweep dead bindings and their reply addresses. Every live
     * conversation touches `updated_at` (cursor advance, rememberConversation),
     * so rows idle past $days are conversations that will never speak again —
     * their seats leak forever without this. The cadence rides the prune tick
     * in the channel root; the horizon is a constant for now (a settings key
     * is the follow-up row, reported). (SM-UNIFY) the two-DELETE janitor is
     * the shared ledger's; the horizon default and the msteams method name
     * stay this bundle's.
     */
    public function pruneBindings(int $days = self::BINDING_KEEP_DAYS): void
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
