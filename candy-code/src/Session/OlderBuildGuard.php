<?php

declare(strict_types=1);

namespace SugarCraft\Code\Session;

use PDO;
use SugarCraft\Code\Lang;

/**
 * Keeps a build from before {@see RowFlags} from writing over a session whose
 * messages it cannot read.
 *
 * WHAT WENT WRONG WITHOUT IT. Such a build takes an envelope of version 2 for
 * a state without messages and opens the session empty. The first thing typed
 * there then replaced the whole stored conversation with that one line; a
 * rewind or a compaction did the same, and a branch copied message ids that
 * belong to the session it was taken from.
 *
 * TWO HALVES. {@see notice()} is what the older build shows in place of the
 * messages: it reads the `messages` key at the top of a payload, which this
 * build ignores in an envelope. The triggers are what holds it back: they live
 * in the database file, so they bind every program that writes to it. A
 * payload written by a build that knows version 2 starts with {@see MARK}, and
 * its rewinds count themselves in `checkpoints.undone_moves`; once a session
 * holds a version 2 payload, a write without either is refused and the
 * transaction around it is undone. Every other session stays as open
 * to an older build as it was.
 */
final class OlderBuildGuard
{
    /** The first key of every payload this build inserts: the newest envelope version its writer reads. */
    public const MARK_KEY = '__cpw';

    private const MARK = '{"' . self::MARK_KEY . '":2,';

    /** What {@see EnhancedSessionStore::encodeEnvelope()} starts a version 2 payload with. */
    private const UNREADABLE = self::MARK . '"__cpv":2,';

    /** In a payload, what stands right before the first message id. */
    private const FIRST_ID = '"__cpm":[';

    /** What the error of a refused write says; the older build shows or logs it as it is. */
    private const REFUSAL = 'this session was saved by a newer version of candy-code; update this copy to change it';

    private function __construct()
    {
    }

    public static function createTriggers(PDO $pdo): void
    {
        $refuse = "BEGIN SELECT RAISE(ABORT, '" . self::REFUSAL . "'); END";
        $holds = static fn (string $table): string => "EXISTS (
            SELECT 1 FROM {$table} held WHERE held.session_id = NEW.session_id AND " . self::startsWith('held.state_data', self::UNREADABLE) . '
        )';
        $holdsUnreadable = $holds('session_transcripts') . ' OR ' . $holds('checkpoints');
        // The ids of a copied payload have to be the copy's own. CAST reads
        // the digits up to the first comma, so a long list is never parsed.
        $namesForeignBodies = self::startsWith('NEW.state_data', self::UNREADABLE) . " AND EXISTS (
            SELECT 1 FROM checkpoint_blobs b
            WHERE b.id = CAST(substr(NEW.state_data, instr(NEW.state_data, '" . self::FIRST_ID . "') + " . \strlen(self::FIRST_ID) . ", 20) AS INTEGER)
              AND b.session_id <> NEW.session_id
        )";
        foreach (['checkpoints', 'session_transcripts'] as $table) {
            $pdo->exec("
                CREATE TRIGGER IF NOT EXISTS {$table}_older_build BEFORE INSERT ON {$table}
                WHEN (NOT " . self::startsWith('NEW.state_data', self::MARK) . "
                    AND ({$holdsUnreadable}))
                    OR ({$namesForeignBodies})
                {$refuse}
            ");
        }
        // A rewind and a redo start by moving rows on or off the redo stack,
        // and an older redo ends by deleting the state it returned to: the
        // last turn, when nothing else holds it. Refused at the first step,
        // because the ones after it may write nothing the other triggers see.
        $pdo->exec("
            CREATE TRIGGER IF NOT EXISTS checkpoints_older_build_undone BEFORE UPDATE OF undone ON checkpoints
            WHEN NEW.undone_moves = OLD.undone_moves AND ({$holdsUnreadable})
            {$refuse}
        ");
        // The pruning ledger belongs to the messages, so it is held with them.
        // And in any session, an older build's rewind copies a checkpoint's
        // ledger as it stands: the names of its pieces are no ledger.
        foreach (['INSERT', 'UPDATE'] as $event) {
            $pdo->exec('
                CREATE TRIGGER IF NOT EXISTS context_ledgers_older_build_' . strtolower($event) . " BEFORE {$event} ON context_ledgers
                WHEN " . self::startsWith('NEW.ledger_json', CheckpointLedgers::REFERENCE_PREFIX) . "
                    OR (NOT " . self::startsWith('NEW.ledger_json', self::MARK) . " AND ({$holdsUnreadable}))
                {$refuse}
            ");
        }
    }

    /**
     * $json, an object with at least one key, with the mark in front. Its
     * readers ignore the key, an older build's too.
     */
    public static function marked(string $json): string
    {
        return !str_starts_with($json, '{"') || str_starts_with($json, '{"' . self::MARK_KEY . '":')
            ? $json
            : self::MARK . substr($json, 1);
    }

    /**
     * The one row an older build shows for a session it cannot read.
     *
     * NOT `uiOnly`: a session with nothing but such rows counts as empty
     * there, and the older build's cleanup deletes empty sessions.
     *
     * @return list<array{role: string, content: string}>
     */
    public static function notice(): array
    {
        return [['role' => 'system', 'content' => Lang::t('session.saved_by_newer')]];
    }

    /** @return array{messages: list<array{role: string, content: string}>} a chat state with nothing but {@see notice()} */
    public static function shownState(): array
    {
        return ['messages' => self::notice()];
    }

    /** By `substr`, because LIKE reads `_` as any character and ignores case. */
    private static function startsWith(string $column, string $prefix): string
    {
        return "(substr({$column}, 1, " . \strlen($prefix) . ") = '{$prefix}')";
    }
}
