<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol;

use SugarCraft\Code\Host\SessionDirectory;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\SessionSnapshot;
use SugarCraft\Code\Message;

/**
 * A session no process can run because the directory it belongs to is gone,
 * read from its saved rows.
 *
 * Running it anywhere else would edit the wrong project, so it has no
 * {@see SessionHost}: no turn, no lock, no events. Its conversation is still
 * the owner's to read, and the snapshot says why nothing can be sent
 * (`readOnly`).
 */
final class StoredTranscript
{
    public const ROOT_MISSING = 'root_missing';

    /** @var list<Message>|null */
    private ?array $rows = null;

    private function __construct(
        private readonly ServerContext $server,
        private readonly string $sessionId,
        private readonly array $row,
        private readonly SessionDirectory $directory,
    ) {
    }

    /** The stored transcript of $sessionId when its directory is gone, or null for a session a host can open. */
    public static function whenDirectoryIsGone(ServerContext $server, string $sessionId): ?self
    {
        if ($server->hub()->isOpen($sessionId)) {
            return null;
        }
        $row = $server->hub()->workspace()->sessionStore?->session($sessionId);
        $directory = SessionDirectory::of($row);

        return $row !== null && $directory->isMissing() ? new self($server, $sessionId, $row, $directory) : null;
    }

    /** @return list<Message> */
    public function history(): array
    {
        return $this->rows ??= SessionHost::transcriptsFor($this->server->hub()->workspace())->open($this->sessionId);
    }

    /**
     * The snapshot a host would answer for the idle session, less what only a
     * running one can do or say.
     *
     * @return array<string, mixed>
     */
    public function snapshot(Client $reader, ?int $limit = null, ?int $beforeIndex = null): array
    {
        $transcripts = SessionHost::transcriptsFor($this->server->hub()->workspace());
        $cost = $this->row['cost_usd'] ?? null;
        $readOnly = ['reason' => self::ROOT_MISSING];
        if ($reader->principal() !== 'viewer') {
            $readOnly['root'] = $this->directory->recorded;
        }

        return [
            ...SessionSnapshot::new(
                $this->sessionId,
                $transcripts->identified($this->history()),
                [],
                false,
                null,
                \is_numeric($cost) ? (float) $cost : 0.0,
                $transcripts->events()?->latestSeq($this->sessionId) ?? 0,
                (int) ($this->row['cost_unpriced'] ?? 0) !== 0,
            )->pagedArray($limit, $beforeIndex),
            'permissionMode' => null,
            'pendingAsks' => [],
            'queue' => [],
            'subagents' => [],
            'readOnly' => $readOnly,
        ];
    }

    /**
     * What a subscriber is answered: the snapshot, and nothing to follow it.
     *
     * @return array<string, mixed>
     */
    public function subscription(Client $reader, ?int $limit = null): array
    {
        $snapshot = $this->snapshot($reader, $limit);

        return ['reset' => true, 'snapshot' => $snapshot, 'throughSeq' => $snapshot['lastSeq'], 'pendingAsks' => []];
    }
}
