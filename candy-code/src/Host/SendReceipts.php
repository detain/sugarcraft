<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

/**
 * Where the messages a session was sent under a key are between their arrival
 * and the save that takes them into the transcript with that key
 * ({@see \SugarCraft\Code\Session\ReceivedSends}).
 *
 * One submission at a time is on its way: while it waits for a forked hook or
 * expansion it holds the session, and what comes meanwhile waits in the queue
 * with its key. Mutable, like the {@see SessionHost} it belongs to.
 */
final class SendReceipts
{
    private ?string $arriving = null;

    /** @var list<string> */
    private array $unsaved = [];

    private function __construct()
    {
    }

    public static function new(): self
    {
        return new self();
    }

    /** A submission is being judged; it may still be refused. */
    public function arrive(?string $key): void
    {
        $this->arriving = $key;
    }

    /** The submission on its way is in the history: the next save takes its key along. */
    public function arrived(): void
    {
        $this->took($this->arriving);
        $this->arriving = null;
    }

    /** What was sent under $key acts from now on: the next save takes the key along. */
    public function took(?string $key): void
    {
        if ($key !== null) {
            $this->unsaved[] = $key;
        }
    }

    /** @return list<string> */
    public function unsaved(): array
    {
        return $this->unsaved;
    }

    public function saved(): void
    {
        $this->unsaved = [];
    }

    /** @param bool $busy whether the session is held, without which nothing is being judged any more */
    public function holds(string $key, bool $busy): bool
    {
        return ($busy && $this->arriving === $key) || \in_array($key, $this->unsaved, true);
    }
}
