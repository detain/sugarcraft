<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol;

/**
 * A client that follows a session, apart from the {@see SessionFeed} it hears it through:
 * a feed ends with the session's host, and following a session does not.
 */
final class SessionFollower
{
    /** @param int $heardSeq the last numbered event it was sent */
    public function __construct(
        public readonly Client $client,
        public readonly string $mode,
        public readonly int $heardSeq,
    ) {
    }
}
