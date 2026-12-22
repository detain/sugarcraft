<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

use SugarCraft\Code\Chat;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Msg;

/**
 * A session was renamed from a window that does not run it: the session
 * picker can rename any stored session, one open in another tab included.
 * {@see App} passes the name to every open tab on that session, whose own
 * Chat is the name's source ({@see \SugarCraft\Code\Tui\SessionName}).
 */
final class SessionRenamedMsg implements Msg
{
    /** @param string|null $name the new name, or null when the name was cleared */
    public function __construct(
        public readonly string $sessionId,
        public readonly ?string $name,
    ) {
    }

    /**
     * The Cmd that tells the other tabs, or null when there is nobody to
     * tell: no deck, or the renamed session is the sender's own.
     */
    public static function tell(Chat $from, string $sessionId, ?string $name): ?\Closure
    {
        return $from->isTabHosted() && $sessionId !== $from->currentSessionId()
            ? Cmd::send(new self($sessionId, $name))
            : null;
    }
}
