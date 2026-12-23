<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Support;

/**
 * The unaddressed group chat a bot has seen, kept per conversation so the next
 * addressed turn can say what was said before it was called.
 *
 * Deliberately in-memory: a restart empties it, which is the safe failure, since
 * nothing about the chat is persisted that the operator did not choose to keep.
 * Bounded four ways: a message count per conversation, a character cap per
 * message, an age limit, and a cap on how many conversations are tracked at all.
 *
 * Entries leave by id ({@see release()}), so a turn clears only what it sent and
 * anything that arrived after the snapshot waits for the next turn.
 */
final class AmbientWindow
{
    /** @var array<string, list<array{id: int, author: string, authorId: string, text: string, at: int}>> */
    private array $rows = [];

    private int $nextId = 1;

    public function __construct(
        private readonly int $maxMessages = 20,
        private readonly int $maxChars = 500,
        private readonly int $maxAgeSeconds = 3600,
        private readonly int $maxConversations = 200,
    ) {
        if ($maxMessages < 1 || $maxChars < 1 || $maxAgeSeconds < 1 || $maxConversations < 1) {
            throw new \InvalidArgumentException('ambient window bounds must all be positive');
        }
    }

    /**
     * Remember one unaddressed message. Blank text is not chat worth keeping. $authorId is the
     * author's platform user id, kept so the turn that quotes the text knows whose it is.
     */
    public function record(string $conversationId, string $author, string $text, int $now, string $authorId = ''): void
    {
        $text = \trim($text);
        if ($text === '') {
            return;
        }
        if (\mb_strlen($text, 'UTF-8') > $this->maxChars) {
            $text = \mb_substr($text, 0, $this->maxChars, 'UTF-8') . '...';
        }

        $list = $this->fresh($conversationId, $now);
        $list[] = ['id' => $this->nextId++, 'author' => $author, 'authorId' => $authorId, 'text' => $text, 'at' => $now];
        while (\count($list) > $this->maxMessages) {
            \array_shift($list);
        }

        // Re-insert so the array's key order tracks recency for eviction below.
        unset($this->rows[$conversationId]);
        $this->rows[$conversationId] = $list;
        while (\count($this->rows) > $this->maxConversations) {
            unset($this->rows[\array_key_first($this->rows)]);
        }
    }

    /**
     * The live entries for one conversation, oldest first. Expired entries are
     * dropped as a side effect, so a quiet conversation empties itself.
     *
     * @return list<array{id: int, author: string, authorId: string, text: string}>
     */
    public function snapshot(string $conversationId, int $now): array
    {
        $list = $this->fresh($conversationId, $now);
        if ($list === []) {
            unset($this->rows[$conversationId]);

            return [];
        }
        $this->rows[$conversationId] = $list;

        return \array_map(
            static fn (array $row): array => ['id' => $row['id'], 'author' => $row['author'], 'authorId' => $row['authorId'], 'text' => $row['text']],
            $list,
        );
    }

    /** The id of the newest entry of all, 0 before the first. */
    public function lastId(): int
    {
        return $this->nextId - 1;
    }

    /** Clear exactly the entries a turn was handed; anything else stays. */
    public function release(string $conversationId, array $ids): void
    {
        if (!isset($this->rows[$conversationId])) {
            return;
        }
        $sent = \array_flip(\array_map('intval', $ids));
        $kept = \array_values(\array_filter(
            $this->rows[$conversationId],
            static fn (array $row): bool => !isset($sent[$row['id']]),
        ));
        if ($kept === []) {
            unset($this->rows[$conversationId]);

            return;
        }
        $this->rows[$conversationId] = $kept;
    }

    /** @return list<array{id: int, author: string, authorId: string, text: string, at: int}> */
    private function fresh(string $conversationId, int $now): array
    {
        return \array_values(\array_filter(
            $this->rows[$conversationId] ?? [],
            fn (array $row): bool => $now - $row['at'] < $this->maxAgeSeconds,
        ));
    }
}
