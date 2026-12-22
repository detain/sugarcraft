<?php

declare(strict_types=1);

namespace SugarCraft\Code\Session;

use PDO;
use SugarCraft\Code\Lang;

/**
 * Keeps THIS build from writing over a session whose messages it cannot read,
 * as {@see OlderBuildGuard} keeps the builds before it: a session holding an
 * envelope of a version above {@see NEWEST} was saved by a newer build. It
 * shows {@see OlderBuildGuard::notice()} in place of the messages, and every
 * write of the conversation is refused before it starts.
 *
 * WHY NOT A TRIGGER TOO. One that let nothing newer pass would read the
 * payloads of all of the session's checkpoints on every save. This build asks
 * again only once another connection has written to the file, which it learns
 * without reading a row: a session left here may have been opened and saved by
 * a newer build before it is opened here again.
 */
final class NewerFormatGuard
{
    /** The newest envelope version this build reads. */
    private const NEWEST = 2;

    /** @var array<string, string> the sessions found to hold nothing newer => `data_version` at that time */
    private array $readable = [];

    private function __construct(private readonly PDO $pdo)
    {
    }

    public static function new(PDO $pdo): self
    {
        return new self($pdo);
    }

    /** Whether $version, as decoded from a payload, is one a newer build writes. */
    public static function isNewer(mixed $version): bool
    {
        return \is_int($version) && $version > self::NEWEST;
    }

    /** Whether $sessionId holds a transcript or a checkpoint this build cannot read. */
    public function holds(string $sessionId): bool
    {
        // The version is among the first keys of every payload that has one.
        // An id or a text cannot be taken for it: its quotes are escaped.
        $newer = "state_data LIKE '{%' AND instr(substr(state_data, 1, 40), '\"__cpv\":') > 0"
            . " AND CAST(substr(state_data, instr(state_data, '\"__cpv\":') + 8, 9) AS INTEGER) > " . self::NEWEST;
        $stmt = $this->pdo->prepare("
            SELECT EXISTS (SELECT 1 FROM session_transcripts WHERE session_id = ? AND {$newer})
                OR EXISTS (SELECT 1 FROM checkpoints WHERE session_id = ? AND {$newer})
        ");
        $stmt->execute([$sessionId, $sessionId]);
        $holds = (bool) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $holds;
    }

    /**
     * Before a write to $sessionId's conversation.
     *
     * @throws \RuntimeException when the write would lose what a newer build saved
     */
    public function refuse(string $sessionId): void
    {
        // Read before the look, so a commit in between is seen the next time.
        $stmt = $this->pdo->query('PRAGMA data_version');
        $version = (string) $stmt->fetchColumn();
        $stmt->closeCursor();
        if (($this->readable[$sessionId] ?? null) === $version) {
            return;
        }
        if ($this->holds($sessionId)) {
            throw new \RuntimeException(Lang::t('session.saved_by_newer'));
        }
        $this->readable[$sessionId] = $version;
    }
}
